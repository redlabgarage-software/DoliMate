<?php
/* Copyright (C) 2026       Elias Kortesalmi
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    dolimate/class/actions_dolimate.class.php
 * \ingroup dolimate
 * \brief   Dolibarr hook actions for DoliMate (inline supplier invoice accounting binding and global floating assistant drawer).
 */

/**
 * Hook handler class for DoliMate.
 *
 * Provides inline accounting account binding on draft and validated supplier invoice cards
 * and a global collapsible floating assistant side panel with page context awareness.
 */
class ActionsDoliMate
{
	/**
	 * @var DoliDB Database handler
	 */
	public $db;

	/**
	 * @var string Error message
	 */
	public $error = '';

	/**
	 * @var array<int, string> Error messages
	 */
	public $errors = array();

	/**
	 * @var array<string, mixed> Hook results propagated to $hookmanager->resArray
	 */
	public $results = array();

	/**
	 * @var string Output string propagated to $hookmanager->resPrint
	 */
	public $resprints = '';

	/**
	 * @var FactureFournisseur|null Captured supplier invoice object from addMoreActionsButtons
	 */
	private $targetInvoice = null;

	/**
	 * @var bool Prevent rendering the inline panel more than once per request
	 */
	private $panelRendered = false;

	/**
	 * @var bool Prevent rendering the floating widget more than once per request
	 */
	private $widgetRendered = false;

	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Check whether the active hook context includes 'invoicesuppliercard'.
	 *
	 * @param array<string, mixed> $parameters  Hook parameters
	 * @param HookManager|null     $hookmanager Hook manager instance
	 * @return bool
	 */
	private function hasSupplierInvoiceContext($parameters, $hookmanager): bool
	{
		$contexts = array();

		if (is_array($parameters)) {
			if (!empty($parameters['context'])) {
				$contexts = array_merge($contexts, explode(':', (string) $parameters['context']));
			}
			if (!empty($parameters['currentcontext'])) {
				$contexts[] = (string) $parameters['currentcontext'];
			}
		}

		if (is_object($hookmanager) && !empty($hookmanager->contextarray) && is_array($hookmanager->contextarray)) {
			$contexts = array_merge($contexts, $hookmanager->contextarray);
		}

		return in_array('invoicesuppliercard', $contexts, true);
	}

	/**
	 * Check whether the inline supplier invoice accounting feature and Dolibarr's accounting module are active.
	 *
	 * @return bool
	 */
	private function isFeatureActive(): bool
	{
		return (getDolGlobalInt('DOLIMATE_SUPPLIER_INVOICE_ACCOUNTING', 0) > 0) && isModEnabled('accounting');
	}

	/**
	 * Check whether the given object is a saved draft or validated FactureFournisseur.
	 *
	 * @param mixed $object Candidate Dolibarr object
	 * @return bool
	 */
	private function isBindableSupplierInvoice($object): bool
	{
		if (!is_object($object) || !class_exists('FactureFournisseur') || !($object instanceof FactureFournisseur)) {
			return false;
		}

		if ((int) $object->id <= 0) {
			return false;
		}

		$status = isset($object->statut) ? (int) $object->statut : (isset($object->status) ? (int) $object->status : 0);

		return ($status >= FactureFournisseur::STATUS_DRAFT);
	}

	/**
	 * Check whether a supplier invoice has already been transferred to the general ledger.
	 *
	 * Fails closed (returns true) on database error to avoid modifying potentially booked invoices.
	 *
	 * @param int $invoiceId Supplier invoice rowid
	 * @param int $entity    Current Dolibarr entity ID
	 * @return bool
	 */
	private function isSupplierInvoiceBooked(int $invoiceId, int $entity): bool
	{
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."accounting_bookkeeping"
			." WHERE doc_type = 'supplier_invoice'"
			." AND fk_doc = ".((int) $invoiceId)
			." AND entity = ".((int) $entity)
			.$this->db->plimit(1);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('DoliMate ActionsDoliMate::isSupplierInvoiceBooked SQL error: '.$this->db->lasterror(), LOG_ERR);
			return true;
		}

		$isBooked = ($this->db->num_rows($resql) > 0);
		$this->db->free($resql);

		return $isBooked;
	}

	/**
	 * Build a clean redirect URL back to the supplier invoice card, preserving iframe modal chrome flags.
	 *
	 * @param int $invoiceId Supplier invoice rowid
	 * @return string
	 */
	private function buildRedirectUrl(int $invoiceId): string
	{
		$url = $_SERVER['PHP_SELF'].'?id='.((int) $invoiceId);

		if ((int) GETPOST('dol_hide_topmenu', 'int') > 0) {
			$url .= '&dol_hide_topmenu=1';
		}
		if ((int) GETPOST('dol_hide_leftmenu', 'int') > 0) {
			$url .= '&dol_hide_leftmenu=1';
		}

		return $url;
	}

	/**
	 * Redirect cleanly back to the supplier invoice card to prevent POST resubmission.
	 *
	 * @param int $invoiceId Supplier invoice rowid
	 * @return void
	 */
	private function redirectToInvoice(int $invoiceId): void
	{
		header('Location: '.$this->buildRedirectUrl($invoiceId));
		exit;
	}

	/**
	 * Format a readable, XSS-safe display label for a supplier invoice line.
	 *
	 * @param object $line Supplier invoice line object
	 * @return string Escaped HTML string
	 */
	private function formatLineLabel($line): string
	{
		$parts = array();

		$productRef = !empty($line->product_ref) ? trim((string) $line->product_ref) : '';
		$productLabel = !empty($line->product_label) ? trim((string) $line->product_label) : '';

		if (!empty($line->fk_product) && ($productRef !== '' || $productLabel !== '')) {
			$productText = $productRef;
			if ($productLabel !== '') {
				$productText .= ($productText !== '' ? ' - ' : '').$productLabel;
			}
			$parts[] = '<strong>'.dol_escape_htmltag($productText).'</strong>';
		}

		$rawDesc = '';
		if (!empty($line->description)) {
			$rawDesc = (string) $line->description;
		} elseif (!empty($line->desc)) {
			$rawDesc = (string) $line->desc;
		} elseif (!empty($line->label)) {
			$rawDesc = (string) $line->label;
		}

		$plainDesc = trim(dol_string_nohtmltag($rawDesc));
		if ($plainDesc !== '' && $plainDesc !== $productLabel) {
			$parts[] = dol_escape_htmltag(dol_trunc($plainDesc, 160));
		}

		if (empty($parts)) {
			return '<span class="opacitymedium">-</span>';
		}

		return implode('<br>', $parts);
	}

	/**
	 * Format an accounting account number and label for read-only display.
	 *
	 * @param string $accountNumber Accounting account number
	 * @param string $accountLabel  Accounting account label
	 * @return string Escaped HTML string
	 */
	private function formatAccountingLabel(string $accountNumber, string $accountLabel): string
	{
		$formattedNumber = function_exists('length_accountg') ? length_accountg($accountNumber) : $accountNumber;
		$out = '<strong>'.dol_escape_htmltag((string) $formattedNumber).'</strong>';
		if (trim($accountLabel) !== '') {
			$out .= ' - '.dol_escape_htmltag(trim($accountLabel));
		}

		return $out;
	}

	/**
	 * Handle POST save action for inline supplier invoice accounting bindings.
	 *
	 * @param array<string, mixed> $parameters  Hook parameters
	 * @param CommonObject         $object      Current Dolibarr object
	 * @param string               $action      Current action string
	 * @param HookManager          $hookmanager Hook manager instance
	 * @return int                              0 on standard flow, <0 on error
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $langs, $user;

		if ($action !== 'dolimate_save_accounting') {
			return 0;
		}

		if (empty($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
			return 0;
		}

		if (!$this->hasSupplierInvoiceContext($parameters, $hookmanager) || !$this->isFeatureActive()) {
			return 0;
		}

		if (!is_object($object) || !class_exists('FactureFournisseur') || !($object instanceof FactureFournisseur) || (int) $object->id <= 0) {
			return 0;
		}

		$invoiceId = (int) $object->id;
		$entity = (int) $conf->entity;
		$langs->load('dolimate@dolimate');

		// Re-verify permission, invoice status, and general ledger lock server-side
		if (!$user->hasRight('accounting', 'bind', 'write')) {
			setEventMessages($langs->trans('DolimateAccountingErrorNoPermission'), null, 'errors');
			$this->redirectToInvoice($invoiceId);
		}

		if (!$this->isBindableSupplierInvoice($object)) {
			setEventMessages($langs->trans('DolimateAccountingErrorNotValidated'), null, 'errors');
			$this->redirectToInvoice($invoiceId);
		}

		if ($this->isSupplierInvoiceBooked($invoiceId, $entity)) {
			setEventMessages($langs->trans('DolimateAccountingErrorAlreadyBooked'), null, 'errors');
			$this->redirectToInvoice($invoiceId);
		}

		$submittedAccounts = GETPOST('dolimate_account', 'array');
		if (!is_array($submittedAccounts) || empty($submittedAccounts)) {
			setEventMessages($langs->trans('DolimateAccountingErrorNoLinesSubmitted'), null, 'warnings');
			$this->redirectToInvoice($invoiceId);
		}

		// Load all valid line IDs belonging strictly to this supplier invoice
		$validLineIds = array();
		$sqlLines = "SELECT rowid FROM ".MAIN_DB_PREFIX."facture_fourn_det"
			." WHERE fk_facture_fourn = ".((int) $invoiceId);
		$resLines = $this->db->query($sqlLines);
		if (!$resLines) {
			dol_syslog('DoliMate ActionsDoliMate::doActions failed to load invoice lines: '.$this->db->lasterror(), LOG_ERR);
			setEventMessages($langs->trans('DolimateAccountingSaveError'), null, 'errors');
			$this->redirectToInvoice($invoiceId);
		}
		while ($lineObj = $this->db->fetch_object($resLines)) {
			$validLineIds[(int) $lineObj->rowid] = true;
		}
		$this->db->free($resLines);

		$updates = array();
		$nonZeroAccountIds = array();

		foreach ($submittedAccounts as $rawLineId => $rawAccountId) {
			$lineIdStr = (string) $rawLineId;
			if (!ctype_digit($lineIdStr) || (int) $lineIdStr <= 0 || !isset($validLineIds[(int) $lineIdStr])) {
				setEventMessages($langs->trans('DolimateAccountingErrorInvalidLine'), null, 'errors');
				$this->redirectToInvoice($invoiceId);
			}
			$lineId = (int) $lineIdStr;

			if (!is_scalar($rawAccountId) && $rawAccountId !== null) {
				setEventMessages($langs->trans('DolimateAccountingErrorInvalidAccount'), null, 'errors');
				$this->redirectToInvoice($invoiceId);
			}

			$accountVal = trim((string) $rawAccountId);
			if ($accountVal === '' || $accountVal === '0' || $accountVal === '-1') {
				$accountId = 0;
			} elseif (ctype_digit($accountVal) && (int) $accountVal > 0) {
				$accountId = (int) $accountVal;
				$nonZeroAccountIds[$accountId] = $accountId;
			} else {
				setEventMessages($langs->trans('DolimateAccountingErrorInvalidAccount'), null, 'errors');
				$this->redirectToInvoice($invoiceId);
			}

			$updates[$lineId] = $accountId;
		}

		// Verify every non-zero account ID exists and is active in the current entity
		if (!empty($nonZeroAccountIds)) {
			$idList = implode(',', array_map('intval', array_values($nonZeroAccountIds)));
			$sqlAccounts = "SELECT rowid FROM ".MAIN_DB_PREFIX."accounting_account"
				." WHERE rowid IN (".$idList.")"
				." AND active = 1"
				." AND entity = ".((int) $entity);
			$resAccounts = $this->db->query($sqlAccounts);
			if (!$resAccounts) {
				dol_syslog('DoliMate ActionsDoliMate::doActions failed to validate accounts: '.$this->db->lasterror(), LOG_ERR);
				setEventMessages($langs->trans('DolimateAccountingSaveError'), null, 'errors');
				$this->redirectToInvoice($invoiceId);
			}

			$validAccountIds = array();
			while ($accObj = $this->db->fetch_object($resAccounts)) {
				$validAccountIds[(int) $accObj->rowid] = true;
			}
			$this->db->free($resAccounts);

			foreach ($nonZeroAccountIds as $accId) {
				if (!isset($validAccountIds[$accId])) {
					setEventMessages($langs->trans('DolimateAccountingErrorInvalidAccount'), null, 'errors');
					$this->redirectToInvoice($invoiceId);
				}
			}
		}

		// Persist all line bindings atomically
		$this->db->begin();
		$dbError = false;

		foreach ($updates as $lineId => $accountId) {
			$sqlUpdate = "UPDATE ".MAIN_DB_PREFIX."facture_fourn_det"
				." SET fk_code_ventilation = ".((int) $accountId)
				." WHERE rowid = ".((int) $lineId)
				." AND fk_facture_fourn = ".((int) $invoiceId);
			if (!$this->db->query($sqlUpdate)) {
				$dbError = true;
				dol_syslog('DoliMate ActionsDoliMate::doActions UPDATE error: '.$this->db->lasterror(), LOG_ERR);
				break;
			}
		}

		if ($dbError) {
			$this->db->rollback();
			setEventMessages($langs->trans('DolimateAccountingSaveError'), null, 'errors');
		} else {
			$this->db->commit();
			setEventMessages($langs->trans('DolimateAccountingSaveSuccess'), null, 'mesgs');
		}

		$this->redirectToInvoice($invoiceId);

		return 0;
	}

	/**
	 * Capture the active FactureFournisseur during card rendering without altering .tabsAction layout.
	 *
	 * @param array<string, mixed> $parameters  Hook parameters
	 * @param CommonObject         $object      Current Dolibarr object
	 * @param string               $action      Current action string
	 * @param HookManager          $hookmanager Hook manager instance
	 * @return int                              0 to keep standard action buttons
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $user;

		if (GETPOST('optioncss', 'aZ09') === 'print') {
			return 0;
		}

		if (
			$this->hasSupplierInvoiceContext($parameters, $hookmanager)
			&& $this->isFeatureActive()
			&& $this->isBindableSupplierInvoice($object)
			&& $user->hasRight('accounting', 'bind', 'write')
		) {
			$this->targetInvoice = $object;
		}

		return 0;
	}

	/**
	 * Check whether the current page is one of DoliMate's own chat or history pages where the floating drawer must not render.
	 *
	 * @return bool
	 */
	private function isExcludedFloatingWidgetPage(): bool
	{
		$phpSelf = isset($_SERVER['PHP_SELF']) ? (string) $_SERVER['PHP_SELF'] : '';
		if ($phpSelf !== '' && preg_match('#/dolimate/(?:chat|history)\.php$#i', $phpSelf)) {
			return true;
		}

		$requestUri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
		if ($requestUri !== '') {
			$uriPath = parse_url($requestUri, PHP_URL_PATH);
			if (is_string($uriPath) && preg_match('#/dolimate/(?:chat|history)\.php$#i', $uriPath)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Infer a canonical Dolibarr element name from a page URL path when no loaded object provides one.
	 *
	 * @param string $path URL path (e.g. PHP_SELF or REQUEST_URI path)
	 * @return string
	 */
	private function inferElementFromPath(string $path): string
	{
		$normalized = strtolower(str_replace('\\', '/', $path));
		if ($normalized === '') {
			return '';
		}

		$pathMap = array(
			'/fourn/facture/' => 'invoice_supplier',
			'/compta/facture/' => 'facture',
			'/societe/' => 'societe',
			'/comm/propal/' => 'propal',
			'/fourn/commande/' => 'order_supplier',
			'/commande/' => 'commande',
			'/product/' => 'product',
			'/projet/' => 'project',
			'/contact/' => 'contact',
			'/contrat/' => 'contrat',
			'/expensereport/' => 'expensereport',
			'/compta/bank/' => 'bank_account',
			'/accountancy/' => 'accounting',
			'/ticket/' => 'ticket',
		);

		foreach ($pathMap as $needle => $elementName) {
			if (strpos($normalized, $needle) !== false) {
				return $elementName;
			}
		}

		return '';
	}

	/**
	 * Extract safe, non-sensitive page and record context metadata on the server side.
	 *
	 * @param mixed $object Current Dolibarr object (may be null)
	 * @return array<string, int|string>
	 */
	private function extractPageContext($object): array
	{
		$phpSelf = isset($_SERVER['PHP_SELF']) ? (string) $_SERVER['PHP_SELF'] : '';
		$requestUri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : $phpSelf;

		// Normalize page_url to a clean relative path + query
		$pageUrl = trim($requestUri);
		if ($pageUrl !== '' && preg_match('#^https?://#i', $pageUrl)) {
			$parsedPath = parse_url($pageUrl, PHP_URL_PATH);
			$parsedQuery = parse_url($pageUrl, PHP_URL_QUERY);
			$pageUrl = (is_string($parsedPath) ? $parsedPath : '')
				.((is_string($parsedQuery) && $parsedQuery !== '') ? '?'.$parsedQuery : '');
		}
		if ($pageUrl !== '') {
			$cleanedUrl = preg_replace('/[\x00-\x1F\x7F]+/', '', $pageUrl);
			$pageUrl = is_string($cleanedUrl) ? trim($cleanedUrl) : '';
			if (strlen($pageUrl) > 500) {
				$pageUrl = substr($pageUrl, 0, 500);
			}
		}

		$pathForInference = $phpSelf !== '' ? $phpSelf : (string) (parse_url($pageUrl, PHP_URL_PATH) ?: '');
		$normalizedPath = strtolower(str_replace('\\', '/', $pathForInference));

		$isListPhp = ($normalizedPath !== '' && (bool) preg_match('#/list\.php$#', $normalizedPath));
		$isIndexPhp = ($normalizedPath !== '' && (bool) preg_match('#/index\.php$#', $normalizedPath));

		$getId = (int) GETPOST('id', 'int');
		$getSocId = (int) GETPOST('socid', 'int');
		$getFacId = (int) GETPOST('facid', 'int');
		$getRef = trim((string) GETPOST('ref', 'alpha'));
		$hasExplicitRecordId = ($getId > 0 || $getSocId > 0 || $getFacId > 0 || $getRef !== '');

		// Detect list/index/non-record pages BEFORE trusting $object (in Dolibarr list views,
		// $object is reused in the table loop and ends up holding the last displayed row).
		if ($isListPhp || $isIndexPhp || !$hasExplicitRecordId) {
			$inferredElement = $this->inferElementFromPath($pathForInference);
			$context = array(
				'page_type' => $isListPhp ? 'list' : 'page',
				'id' => 0,
				'ref' => '',
				'label' => '',
			);
			if ($inferredElement !== '') {
				$context['element'] = $inferredElement;
			}
			if ($pageUrl !== '') {
				$context['page_url'] = $pageUrl;
			}

			return $context;
		}

		$activeObject = null;
		if (is_object($object) && isset($object->id) && (int) $object->id > 0) {
			$activeObject = $object;
		} elseif (isset($GLOBALS['object']) && is_object($GLOBALS['object']) && isset($GLOBALS['object']->id) && (int) $GLOBALS['object']->id > 0) {
			$activeObject = $GLOBALS['object'];
		}

		$element = '';
		if ($activeObject !== null && isset($activeObject->element) && is_string($activeObject->element)) {
			$element = trim($activeObject->element);
		}
		if ($element === '') {
			$element = $this->inferElementFromPath($pathForInference);
		}

		$recordId = 0;
		if ($activeObject !== null && isset($activeObject->id) && (int) $activeObject->id > 0) {
			$recordId = (int) $activeObject->id;
		} elseif ($getId > 0) {
			$recordId = $getId;
		} elseif ($getFacId > 0) {
			$recordId = $getFacId;
		} elseif ($getSocId > 0 && ($element === 'societe' || $element === '')) {
			$recordId = $getSocId;
			if ($element === '') {
				$element = 'societe';
			}
		}

		$ref = '';
		if ($activeObject !== null && isset($activeObject->ref) && is_scalar($activeObject->ref)) {
			$ref = trim((string) $activeObject->ref);
		} elseif ($getRef !== '') {
			$ref = $getRef;
		}
		if (strlen($ref) > 128) {
			$ref = substr($ref, 0, 128);
		}

		$label = '';
		if ($activeObject !== null) {
			$labelFields = array('nom', 'name', 'label', 'ref_supplier');
			foreach ($labelFields as $field) {
				if (isset($activeObject->$field) && is_scalar($activeObject->$field)) {
					$candidate = trim(dol_string_nohtmltag((string) $activeObject->$field));
					if ($candidate !== '') {
						$label = dol_trunc($candidate, 160);
						break;
					}
				}
			}
		}

		$status = null;
		if ($activeObject !== null) {
			if (isset($activeObject->statut) && is_scalar($activeObject->statut)) {
				$rawStatus = trim((string) $activeObject->statut);
				if ($rawStatus !== '') {
					$status = $rawStatus;
				}
			} elseif (isset($activeObject->status) && is_scalar($activeObject->status)) {
				$rawStatus = trim((string) $activeObject->status);
				if ($rawStatus !== '') {
					$status = $rawStatus;
				}
			}
		}

		// Only classify as a record card when a valid record ID or reference is resolved
		if ($recordId <= 0 && $ref === '') {
			$context = array(
				'page_type' => 'page',
				'id' => 0,
				'ref' => '',
				'label' => '',
			);
			if ($element !== '') {
				$context['element'] = $element;
			}
			if ($pageUrl !== '') {
				$context['page_url'] = $pageUrl;
			}

			return $context;
		}

		$context = array(
			'page_type' => 'card',
		);
		if ($element !== '') {
			$context['element'] = $element;
		}
		if ($recordId > 0) {
			$context['id'] = $recordId;
		}
		if ($ref !== '') {
			$context['ref'] = $ref;
		}
		if ($label !== '') {
			$context['label'] = $label;
		}
		if ($status !== null) {
			$context['status'] = $status;
		}
		if ($pageUrl !== '') {
			$context['page_url'] = $pageUrl;
		}

		return $context;
	}

	/**
	 * Render Dolibarr footer hooks: inline supplier invoice accounting panel and global floating assistant drawer.
	 *
	 * @param array<string, mixed> $parameters  Hook parameters
	 * @param CommonObject|null    $object      Current Dolibarr object (may be null in llxFooter)
	 * @param string               $action      Current action string
	 * @param HookManager          $hookmanager Hook manager instance
	 * @return int                              0 on standard flow
	 */
	public function printCommonFooter($parameters, &$object, &$action, $hookmanager)
	{
		$this->resprints = '';

		$this->renderSupplierInvoiceAccountingPanel($parameters, $object, $action, $hookmanager);
		$this->renderFloatingWidget($parameters, $object, $action, $hookmanager);

		return 0;
	}

	/**
	 * Render the full-width inline supplier invoice accounting binding panel and move it below .tabsAction.
	 *
	 * @param array<string, mixed> $parameters  Hook parameters
	 * @param CommonObject|null    $object      Current Dolibarr object (may be null in llxFooter)
	 * @param string               $action      Current action string
	 * @param HookManager          $hookmanager Hook manager instance
	 * @return void
	 */
	private function renderSupplierInvoiceAccountingPanel($parameters, &$object, &$action, $hookmanager): void
	{
		global $conf, $langs, $user;

		if ($this->panelRendered || GETPOST('optioncss', 'aZ09') === 'print' || $action === 'presend') {
			return;
		}

		if (!$this->hasSupplierInvoiceContext($parameters, $hookmanager) || !$this->isFeatureActive()) {
			return;
		}

		if (!$user->hasRight('accounting', 'bind', 'write')) {
			return;
		}

		// Resolve FactureFournisseur instance reliably across Dolibarr versions
		$invoice = null;
		if ($this->isBindableSupplierInvoice($this->targetInvoice)) {
			$invoice = $this->targetInvoice;
		} elseif ($this->isBindableSupplierInvoice($object)) {
			$invoice = $object;
		} elseif (isset($GLOBALS['object']) && $this->isBindableSupplierInvoice($GLOBALS['object'])) {
			$invoice = $GLOBALS['object'];
		}

		if ($invoice === null) {
			return;
		}

		$langs->loadLangs(array('dolimate@dolimate', 'accountancy', 'bills'));

		require_once DOL_DOCUMENT_ROOT.'/core/class/html.formaccounting.class.php';
		if (file_exists(DOL_DOCUMENT_ROOT.'/core/lib/accounting.lib.php')) {
			require_once DOL_DOCUMENT_ROOT.'/core/lib/accounting.lib.php';
		}

		$invoiceId = (int) $invoice->id;
		$entity = (int) $conf->entity;
		$isBooked = $this->isSupplierInvoiceBooked($invoiceId, $entity);

		// Ensure invoice lines are loaded
		if (empty($invoice->lines) && method_exists($invoice, 'fetch_lines')) {
			$invoice->fetch_lines();
		}

		// Fetch current accounting bindings and account labels for all lines of this invoice
		$lineAccountMap = array();
		$sqlBindings = "SELECT d.rowid, d.fk_code_ventilation, aa.account_number, aa.label AS account_label, aa.active AS account_active"
			." FROM ".MAIN_DB_PREFIX."facture_fourn_det AS d"
			." LEFT JOIN ".MAIN_DB_PREFIX."accounting_account AS aa"
			." ON aa.rowid = d.fk_code_ventilation AND aa.entity = ".((int) $entity)
			." WHERE d.fk_facture_fourn = ".((int) $invoiceId);
		$resBindings = $this->db->query($sqlBindings);
		if ($resBindings) {
			while ($row = $this->db->fetch_object($resBindings)) {
				$lineAccountMap[(int) $row->rowid] = array(
					'fk_code_ventilation' => (int) $row->fk_code_ventilation,
					'account_number' => ($row->account_number !== null) ? (string) $row->account_number : '',
					'account_label' => ($row->account_label !== null) ? (string) $row->account_label : '',
					'account_active' => ($row->account_active !== null) ? (int) $row->account_active : null,
				);
			}
			$this->db->free($resBindings);
		} else {
			dol_syslog('DoliMate ActionsDoliMate::printCommonFooter failed to load line bindings: '.$this->db->lasterror(), LOG_ERR);
		}

		// Filter to billable lines (skip subtotal/title lines with product_type == 9)
		$displayLines = array();
		$boundCount = 0;
		if (!empty($invoice->lines) && is_array($invoice->lines)) {
			foreach ($invoice->lines as $line) {
				$lineId = !empty($line->rowid) ? (int) $line->rowid : (!empty($line->id) ? (int) $line->id : 0);
				if ($lineId <= 0) {
					continue;
				}
				if (isset($line->product_type) && (int) $line->product_type === 9) {
					continue;
				}
				$displayLines[] = $line;
				$currentAccId = isset($lineAccountMap[$lineId]) ? (int) $lineAccountMap[$lineId]['fk_code_ventilation'] : (int) ($line->fk_code_ventilation ?? 0);
				if ($currentAccId > 0) {
					$boundCount++;
				}
			}
		}

		$totalLines = count($displayLines);
		if ($isBooked) {
			$statusBadge = '<span class="badge badge-status4 badge-status"><span class="fas fa-lock paddingright"></span>'.$langs->trans('DolimateAccountingStatusBooked').'</span>';
		} elseif ($totalLines > 0 && $boundCount === $totalLines) {
			$statusBadge = '<span class="badge badge-status4 badge-status">'.$langs->trans('DolimateAccountingStatusAllBound', (string) $boundCount, (string) $totalLines).'</span>';
		} else {
			$statusBadge = '<span class="badge badge-status1 badge-status">'.$langs->trans('DolimateAccountingStatusPartialBound', (string) $boundCount, (string) $totalLines).'</span>';
		}

		$formaccounting = new FormAccounting($this->db);

		$out = "\n";
		$out .= '<div id="dolimate-supplier-accounting-panel" class="dolimate-accounting-panel" style="margin-top: 16px; margin-bottom: 16px; clear: both;">'."\n";
		$out .= load_fiche_titre($langs->trans('DolimateAccountingPanelTitle'), $statusBadge, 'accounting');

		if ($isBooked) {
			$out .= '<div class="info" style="margin-bottom: 10px;">';
			$out .= '<span class="fas fa-lock paddingright"></span>';
			$out .= $langs->trans('DolimateAccountingBookedNotice');
			$out .= '</div>'."\n";
		}

		$isEditable = (!$isBooked && $totalLines > 0);

		if ($isEditable) {
			$formAction = $_SERVER['PHP_SELF'].'?id='.$invoiceId;
			$out .= '<form method="POST" action="'.dol_escape_htmltag($formAction).'" id="dolimate-accounting-form">'."\n";
			$out .= '<input type="hidden" name="token" value="'.newToken().'">'."\n";
			$out .= '<input type="hidden" name="action" value="dolimate_save_accounting">'."\n";
			$out .= '<input type="hidden" name="id" value="'.$invoiceId.'">'."\n";
			if ((int) GETPOST('dol_hide_topmenu', 'int') > 0) {
				$out .= '<input type="hidden" name="dol_hide_topmenu" value="1">'."\n";
			}
			if ((int) GETPOST('dol_hide_leftmenu', 'int') > 0) {
				$out .= '<input type="hidden" name="dol_hide_leftmenu" value="1">'."\n";
			}

			// Bulk account selector toolbar
			$out .= '<div class="dolimate-accounting-bulk" style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 10px;">';
			$out .= '<label for="dolimate_bulk_account" class="opacitymedium">'.$langs->trans('DolimateAccountingBulkLabel').'</label>';
			$out .= $formaccounting->select_account(
				'',
				'dolimate_bulk_account',
				1,
				array(),
				0,
				0,
				'minwidth200 maxwidth350 maxwidthonsmartphone',
				'cachewithshowemptyone'
			);
			$out .= '<button type="button" id="dolimate-apply-all-accounts" class="button smallpaddingimp">'.$langs->trans('DolimateAccountingApplyAll').'</button>';
			$out .= '</div>'."\n";
		}

		$out .= '<div class="div-table-responsive-no-min">';
		$out .= '<table class="noborder centpercent">';
		$out .= '<tr class="liste_titre">';
		$out .= '<th>'.$langs->trans('DolimateAccountingColLine').'</th>';
		$out .= '<th class="right nowraponall">'.$langs->trans('DolimateAccountingColAmountHT').'</th>';
		$out .= '<th class="right nowraponall">'.$langs->trans('DolimateAccountingColVatRate').'</th>';
		$out .= '<th class="minwidth250">'.$langs->trans('DolimateAccountingColAccount').'</th>';
		$out .= '</tr>';

		if ($totalLines === 0) {
			$out .= '<tr class="oddeven">';
			$out .= '<td colspan="4" class="opacitymedium">'.$langs->trans('DolimateAccountingNoLines').'</td>';
			$out .= '</tr>';
		} else {
			foreach ($displayLines as $line) {
				$lineId = !empty($line->rowid) ? (int) $line->rowid : (int) $line->id;
				$binding = isset($lineAccountMap[$lineId]) ? $lineAccountMap[$lineId] : array(
					'fk_code_ventilation' => (int) ($line->fk_code_ventilation ?? 0),
					'account_number' => '',
					'account_label' => '',
					'account_active' => null,
				);

				$currentAccountId = (int) $binding['fk_code_ventilation'];
				$vatRateRaw = $line->tva_tx.(!empty($line->vat_src_code) ? ' ('.$line->vat_src_code.')' : '');

				$out .= '<tr class="oddeven">';
				$out .= '<td>'.$this->formatLineLabel($line).'</td>';
				$out .= '<td class="right nowraponall">'.price($line->total_ht, 0, $langs, 1, -1, -1, $conf->currency).'</td>';
				$out .= '<td class="right nowraponall">'.vatrate($vatRateRaw, true).'</td>';
				$out .= '<td>';

				if ($isBooked) {
					if ($currentAccountId > 0 && $binding['account_number'] !== '') {
						$out .= $this->formatAccountingLabel($binding['account_number'], $binding['account_label']);
					} elseif ($currentAccountId > 0) {
						$out .= '<span>#'.$currentAccountId.'</span>';
					} else {
						$out .= '<span class="opacitymedium">'.$langs->trans('DolimateAccountingNotBound').'</span>';
					}
				} else {
					$domId = 'dolimate_account_'.$lineId;
					$selectHtml = $formaccounting->select_account(
						$currentAccountId > 0 ? (string) $currentAccountId : '',
						$domId,
						1,
						array(),
						0,
						0,
						'dolimate-account-select minwidth200 maxwidth350 maxwidthonsmartphone',
						'cachewithshowemptyone'
					);
					// Keep valid DOM id for Select2/ajax_combobox while submitting as dolimate_account[<line_id>]
					$replacedHtml = preg_replace(
						'/(\bname=["\'])'.preg_quote($domId, '/').'(["\'])/',
						'$1dolimate_account['.$lineId.']$2',
						(string) $selectHtml,
						1
					);
					$out .= ($replacedHtml !== null) ? $replacedHtml : (string) $selectHtml;

					if ($currentAccountId > 0 && $binding['account_active'] === 0 && $binding['account_number'] !== '') {
						$inactiveLabel = (function_exists('length_accountg') ? length_accountg($binding['account_number']) : $binding['account_number'])
							.($binding['account_label'] !== '' ? ' - '.$binding['account_label'] : '');
						$out .= '<br><span class="opacitymedium small">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateAccountingInactiveAccountNote', (string) $inactiveLabel)).'</span>';
					}
				}

				$out .= '</td>';
				$out .= '</tr>';
			}
		}

		$out .= '</table>';
		$out .= '</div>';

		if ($isEditable) {
			$out .= '<div class="right" style="margin-top: 10px;">';
			$out .= '<button type="submit" class="button button-save">'.$langs->trans('DolimateAccountingSaveButton').'</button>';
			$out .= '</div>';
			$out .= '</form>'."\n";
		}

		$out .= '</div>'."\n";

		// Relocate panel immediately below .tabsAction (fallback #tablelines) and wire bulk apply button.
		// Moving the existing wrapper node with jQuery .insertAfter() preserves Select2 event bindings.
		$out .= '<script type="text/javascript">'."\n";
		$out .= '(function() {'."\n";
		$out .= '	function initDoliMateAccountingPanel() {'."\n";
		$out .= '		var panel = document.getElementById("dolimate-supplier-accounting-panel");'."\n";
		$out .= '		if (!panel) { return; }'."\n";
		$out .= '		var anchor = document.querySelector(".tabsAction");'."\n";
		$out .= '		if (!anchor) {'."\n";
		$out .= '			var tableLines = document.getElementById("tablelines");'."\n";
		$out .= '			if (tableLines) {'."\n";
		$out .= '				anchor = (tableLines.closest && tableLines.closest(".div-table-responsive-no-min")) ? tableLines.closest(".div-table-responsive-no-min") : tableLines;'."\n";
		$out .= '			}'."\n";
		$out .= '		}'."\n";
		$out .= '		if (anchor) {'."\n";
		$out .= '			if (window.jQuery) {'."\n";
		$out .= '				window.jQuery(panel).insertAfter(window.jQuery(anchor));'."\n";
		$out .= '			} else if (anchor.parentNode) {'."\n";
		$out .= '				anchor.parentNode.insertBefore(panel, anchor.nextSibling);'."\n";
		$out .= '			}'."\n";
		$out .= '		}'."\n";
		$out .= '		var bulkBtn = document.getElementById("dolimate-apply-all-accounts");'."\n";
		$out .= '		var bulkSelect = document.getElementById("dolimate_bulk_account");'."\n";
		$out .= '		if (bulkBtn && bulkSelect && !bulkBtn.getAttribute("data-dolimate-bound")) {'."\n";
		$out .= '			bulkBtn.setAttribute("data-dolimate-bound", "1");'."\n";
		$out .= '			bulkBtn.addEventListener("click", function() {'."\n";
		$out .= '				var val = bulkSelect.value;'."\n";
		$out .= '				var selects = panel.querySelectorAll("select.dolimate-account-select");'."\n";
		$out .= '				for (var i = 0; i < selects.length; i++) {'."\n";
		$out .= '					selects[i].value = val;'."\n";
		$out .= '					if (window.jQuery) {'."\n";
		$out .= '						window.jQuery(selects[i]).val(val).trigger("change");'."\n";
		$out .= '					} else {'."\n";
		$out .= '						var evt;'."\n";
		$out .= '						if (typeof Event === "function") {'."\n";
		$out .= '							evt = new Event("change", { bubbles: true });'."\n";
		$out .= '						} else {'."\n";
		$out .= '							evt = document.createEvent("Event");'."\n";
		$out .= '							evt.initEvent("change", true, true);'."\n";
		$out .= '						}'."\n";
		$out .= '						selects[i].dispatchEvent(evt);'."\n";
		$out .= '					}'."\n";
		$out .= '				}'."\n";
		$out .= '			});'."\n";
		$out .= '		}'."\n";
		$out .= '	}'."\n";
		$out .= '	if (window.jQuery) {'."\n";
		$out .= '		window.jQuery(initDoliMateAccountingPanel);'."\n";
		$out .= '	} else if (document.readyState === "loading") {'."\n";
		$out .= '		document.addEventListener("DOMContentLoaded", initDoliMateAccountingPanel);'."\n";
		$out .= '	} else {'."\n";
		$out .= '		initDoliMateAccountingPanel();'."\n";
		$out .= '	}'."\n";
		$out .= '})();'."\n";
		$out .= '</script>'."\n";

		// Dolibarr's printCommonFooter() executes this hook without printing $hookmanager->resPrint,
		// so output the panel directly to the page stream.
		print $out;
		$this->resprints = '';
		$this->panelRendered = true;
	}

	/**
	 * Render the global floating DoliMate button and collapsible slide-over side panel.
	 *
	 * @param array<string, mixed> $parameters  Hook parameters
	 * @param CommonObject|null    $object      Current Dolibarr object (may be null in llxFooter)
	 * @param string               $action      Current action string
	 * @param HookManager          $hookmanager Hook manager instance
	 * @return void
	 */
	private function renderFloatingWidget($parameters, &$object, &$action, $hookmanager): void
	{
		global $langs, $user;

		if ($this->widgetRendered) {
			return;
		}

		if (!isModEnabled('dolimate') || getDolGlobalInt('DOLIMATE_FLOATING_WIDGET', 1) <= 0) {
			return;
		}

		// Match exact permission checks from chat.php (plus require authenticated user)
		if (!is_object($user) || empty($user->id) || !empty($user->socid)) {
			return;
		}
		if (empty($user->admin) && !$user->hasRight('dolimate', 'chat', 'read')) {
			return;
		}

		// Never render on print views, embedded views, or DoliMate's own chat/history pages
		if (GETPOST('optioncss', 'aZ09') === 'print' || (int) GETPOST('embed', 'int') === 1) {
			return;
		}
		if ($this->isExcludedFloatingWidgetPage()) {
			return;
		}

		$langs->load('dolimate@dolimate');

		$pageContext = $this->extractPageContext($object);
		$chatFullUrl = dol_buildpath('/dolimate/chat.php', 1);
		$chatEmbedUrl = $chatFullUrl.'?embed=1';

		$widgetConfig = array(
			'embedUrl' => $chatEmbedUrl,
			'fullUrl' => $chatFullUrl,
			'pageContext' => $pageContext,
			'hasRecordContext' => (($pageContext['page_type'] ?? '') === 'card' && (!empty($pageContext['id']) || !empty($pageContext['ref']))),
			'i18n' => array(
				'title' => $langs->transnoentitiesnoconv('DolimateDrawerTitle'),
				'openTooltip' => $langs->transnoentitiesnoconv('DolimateDrawerOpenTooltip'),
				'closeTooltip' => $langs->transnoentitiesnoconv('DolimateDrawerCloseTooltip'),
				'openFullScreen' => $langs->transnoentitiesnoconv('DolimateDrawerOpenFullScreen'),
				'close' => $langs->transnoentitiesnoconv('DolimateDrawerClose'),
				'iframeTitle' => $langs->transnoentitiesnoconv('DolimateDrawerIframeTitle'),
			),
		);

		$encodedConfig = json_encode(
			$widgetConfig,
			JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		if (!is_string($encodedConfig)) {
			return;
		}

		$out = "\n";
		$out .= '<style type="text/css">'."\n";
		$out .= '.dolimate-drawer-fab{'
			.'position:fixed;bottom:20px;right:20px;z-index:9990;'
			.'width:52px;height:52px;border-radius:50%;border:none;padding:0;'
			.'display:inline-flex;align-items:center;justify-content:center;'
			.'background:var(--colorbackhmenu1,#263c5c);color:var(--colortextbackhmenu,#ffffff);'
			.'box-shadow:0 4px 16px rgba(15,23,42,0.24);cursor:pointer;'
			.'transition:transform 0.18s ease,box-shadow 0.18s ease,opacity 0.18s ease;'
			.'touch-action:manipulation;box-sizing:border-box;'
			.'}'."\n";
		$out .= '.dolimate-drawer-fab:hover{'
			.'transform:translateY(-2px) scale(1.03);box-shadow:0 6px 20px rgba(15,23,42,0.3);'
			.'}'."\n";
		$out .= '.dolimate-drawer-fab:focus-visible{'
			.'outline:2px solid var(--colorbackhmenu1,#263c5c);outline-offset:3px;'
			.'}'."\n";
		$out .= '.dolimate-drawer-fab.dolimate-drawer-fab-hidden{'
			.'opacity:0;pointer-events:none;transform:scale(0.85);'
			.'}'."\n";
		$out .= '.dolimate-drawer-fab-icon{width:24px;height:24px;display:block;fill:currentColor;}'."\n";
		$out .= '.dolimate-drawer-fab-dot{'
			.'position:absolute;top:5px;right:5px;width:10px;height:10px;border-radius:50%;'
			.'background:#22c55e;border:2px solid var(--colorbackhmenu1,#263c5c);'
			.'}'."\n";
		$out .= '.dolimate-drawer-panel{'
			.'position:fixed;top:var(--dolimate-top-offset,0px);right:0;z-index:9995;'
			.'width:var(--dolimate-drawer-width,420px);max-width:100vw;height:calc(100vh - var(--dolimate-top-offset,0px));'
			.'display:flex;flex-direction:column;padding-left:6px;'
			.'background:var(--colorbackbody,#ffffff);'
			.'box-shadow:-6px 0 28px rgba(15,23,42,0.18);'
			.'transform:translateX(100%);visibility:hidden;'
			.'transition:transform 0.24s cubic-bezier(0.22,1,0.36,1),visibility 0.24s ease;'
			.'box-sizing:border-box;'
			.'}'."\n";
		$out .= '.dolimate-drawer-panel.dolimate-drawer-open{transform:translateX(0);visibility:visible;}'."\n";
		$out .= '.dolimate-drawer-resizer{'
			.'position:absolute;top:0;left:0;bottom:0;width:6px;z-index:20;'
			.'cursor:col-resize;background:#e2e8f0;border-left:1px solid #cbd5e1;'
			.'box-sizing:border-box;touch-action:none;user-select:none;-webkit-user-select:none;'
			.'transition:background-color 0.15s ease;'
			.'}'."\n";
		$out .= '.dolimate-drawer-resizer::after{'
			.'content:"";position:absolute;top:50%;left:50%;'
			.'width:2px;height:36px;border-radius:1px;'
			.'background:#64748b;transform:translate(-50%,-50%);'
			.'pointer-events:none;transition:background-color 0.15s ease;'
			.'}'."\n";
		$out .= '.dolimate-drawer-resizer:hover,.dolimate-drawer-resizer.dolimate-drawer-resize-active{'
			.'background:#cbd5e1;'
			.'}'."\n";
		$out .= '.dolimate-drawer-resizer:hover::after,.dolimate-drawer-resizer.dolimate-drawer-resize-active::after{'
			.'background:#334155;'
			.'}'."\n";
		$out .= 'html:has(body.dolimate-drawer-pushed),body.dolimate-drawer-pushed{'
			.'overflow:hidden!important;'
			.'height:100vh!important;'
			.'padding-right:0!important;'
			.'}'."\n";
		$out .= 'body.dolimate-drawer-pushed #id-top{'
			.'width:100%!important;'
			.'max-width:none!important;'
			.'}'."\n";
		$out .= 'body.dolimate-drawer-pushed #id-container{'
			.'display:flex!important;'
			.'flex-direction:row!important;'
			.'align-items:flex-start!important;'
			.'width:calc(100vw - var(--dolimate-drawer-width))!important;'
			.'max-width:calc(100vw - var(--dolimate-drawer-width))!important;'
			.'height:calc(100vh - var(--dolimate-top-offset,0px))!important;'
			.'overflow-x:auto!important;'
			.'overflow-y:auto!important;'
			.'box-sizing:border-box!important;'
			.'}'."\n";
		$out .= 'body.dolimate-drawer-pushed #id-left{'
			.'flex:0 0 auto!important;'
			.'}'."\n";
		$out .= 'body.dolimate-drawer-pushed #id-right{'
			.'flex:0 0 calc(100vw - var(--dolimate-left-width,0px))!important;'
			.'min-width:calc(100vw - var(--dolimate-left-width,0px))!important;'
			.'width:calc(100vw - var(--dolimate-left-width,0px))!important;'
			.'overflow-x:visible!important;'
			.'box-sizing:border-box!important;'
			.'}'."\n";
		$out .= 'body.dolimate-drawer-resizing,body.dolimate-drawer-resizing #id-top,body.dolimate-drawer-resizing #id-container,body.dolimate-drawer-resizing .dolimate-drawer-panel{'
			.'transition:none!important;'
			.'}'."\n";
		$out .= 'body.dolimate-drawer-resizing{'
			.'user-select:none!important;-webkit-user-select:none!important;cursor:col-resize!important;'
			.'}'."\n";
		$out .= 'body.dolimate-drawer-resizing .dolimate-drawer-iframe{pointer-events:none!important;}'."\n";
		$out .= '.dolimate-drawer-header{'
			.'display:flex;align-items:center;justify-content:space-between;gap:8px;'
			.'padding:10px 12px;flex-shrink:0;'
			.'background:var(--colorbackhmenu1,#263c5c);color:var(--colortextbackhmenu,#ffffff);'
			.'box-sizing:border-box;'
			.'}'."\n";
		$out .= '.dolimate-drawer-title-group{display:flex;align-items:center;gap:8px;min-width:0;}'."\n";
		$out .= '.dolimate-drawer-title-icon{width:18px;height:18px;display:block;fill:currentColor;flex-shrink:0;}'."\n";
		$out .= '.dolimate-drawer-title{'
			.'font-size:14px;font-weight:600;line-height:1.25;margin:0;'
			.'white-space:nowrap;overflow:hidden;text-overflow:ellipsis;'
			.'}'."\n";
		$out .= '.dolimate-drawer-actions{display:inline-flex;align-items:center;gap:6px;flex-shrink:0;}'."\n";
		$out .= '.dolimate-drawer-fullscreen,.dolimate-drawer-close{'
			.'display:inline-flex;align-items:center;justify-content:center;gap:5px;'
			.'height:30px;padding:0 9px;border-radius:6px;'
			.'border:1px solid rgba(255,255,255,0.24);background:rgba(255,255,255,0.12);'
			.'color:var(--colortextbackhmenu,#ffffff)!important;'
			.'font-family:inherit;font-size:12px;font-weight:500;line-height:1;'
			.'text-decoration:none!important;cursor:pointer;box-sizing:border-box;'
			.'transition:background-color 0.15s ease,border-color 0.15s ease;'
			.'}'."\n";
		$out .= '.dolimate-drawer-close{width:30px;padding:0;font-size:18px;}'."\n";
		$out .= '.dolimate-drawer-fullscreen:hover,.dolimate-drawer-close:hover{'
			.'background:rgba(255,255,255,0.24);border-color:rgba(255,255,255,0.42);'
			.'}'."\n";
		$out .= '.dolimate-drawer-body{flex:1 1 auto;min-height:0;position:relative;background:var(--colorbackbody,#ffffff);}'."\n";
		$out .= '.dolimate-drawer-iframe{display:block;width:100%;height:100%;border:none;background:transparent;}'."\n";
		$out .= '@media print{.dolimate-drawer-fab,.dolimate-drawer-panel{display:none!important;}}'."\n";
		$out .= '</style>'."\n";

		$out .= '<script type="text/javascript">'."\n";
		$out .= '(function(){'."\n";
		$out .= '"use strict";'."\n";
		$out .= 'try{if(window.self!==window.top){return;}}catch(e){return;}'."\n";
		$out .= 'var cfg='.$encodedConfig.';'."\n";
		$out .= 'var STORAGE_KEY="dolimate_drawer_open";'."\n";
		$out .= 'var WIDTH_STORAGE_KEY="dolimate_drawer_width";'."\n";
		$out .= 'var DESKTOP_BREAKPOINT=1100;'."\n";
		$out .= 'var DEFAULT_WIDTH=420;'."\n";
		$out .= 'var MIN_WIDTH=320;'."\n";
		$out .= 'var MAX_WIDTH=720;'."\n";
		$out .= 'function readOpenState(){try{return window.sessionStorage&&window.sessionStorage.getItem(STORAGE_KEY)==="1";}catch(e){return false;}}'."\n";
		$out .= 'function writeOpenState(open){try{if(window.sessionStorage){window.sessionStorage.setItem(STORAGE_KEY,open?"1":"0");}}catch(e){}}'."\n";
		$out .= 'function getMaxWidth(){return Math.max(MIN_WIDTH,Math.min(MAX_WIDTH,Math.floor(window.innerWidth*0.55)));}'."\n";
		$out .= 'function clampWidth(width){var n=Math.round(Number(width));if(!isFinite(n)||n<=0){n=DEFAULT_WIDTH;}return Math.max(MIN_WIDTH,Math.min(getMaxWidth(),n));}'."\n";
		$out .= 'function readStoredWidth(){try{if(window.localStorage){var raw=window.localStorage.getItem(WIDTH_STORAGE_KEY);if(raw!==null&&raw!==""){var parsed=parseInt(raw,10);if(isFinite(parsed)&&parsed>=MIN_WIDTH){return parsed;}}}}catch(e){}return DEFAULT_WIDTH;}'."\n";
		$out .= 'function writeStoredWidth(width){try{if(window.localStorage){window.localStorage.setItem(WIDTH_STORAGE_KEY,String(Math.round(width)));}}catch(e){}}'."\n";
		$out .= 'function buildContextPayload(){'."\n";
		$out .= '	var base=(cfg.pageContext&&typeof cfg.pageContext==="object")?cfg.pageContext:{};'."\n";
		$out .= '	var payload={};'."\n";
		$out .= '	for(var k in base){if(Object.prototype.hasOwnProperty.call(base,k)){payload[k]=base[k];}}'."\n";
		$out .= '	if(document.title){payload.page_title=String(document.title).trim();}'."\n";
		$out .= '	return payload;'."\n";
		$out .= '}'."\n";
		$out .= 'function initDoliMateDrawer(){'."\n";
		$out .= '	if(!document.body||document.getElementById("dolimate-drawer-root")){return;}'."\n";
		$out .= '	var root=document.createElement("div");'."\n";
		$out .= '	root.id="dolimate-drawer-root";'."\n";
		$out .= '	root.className="dolimate-drawer-root";'."\n";
		$out .= '	var fab=document.createElement("button");'."\n";
		$out .= '	fab.type="button";'."\n";
		$out .= '	fab.className="dolimate-drawer-fab";'."\n";
		$out .= '	fab.title=cfg.i18n.openTooltip||"Open DoliMate";'."\n";
		$out .= '	fab.setAttribute("aria-label",cfg.i18n.openTooltip||"Open DoliMate");'."\n";
		$out .= '	fab.setAttribute("aria-expanded","false");'."\n";
		$out .= '	fab.innerHTML=\'<svg class="dolimate-drawer-fab-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a1 1 0 0 1 1 1v1.07A7.002 7.002 0 0 1 19 11v5a3 3 0 0 1-3 3h-1.382l-1.724 2.586a1 1 0 0 1-1.788 0L9.382 19H8a3 3 0 0 1-3-3v-5a7.002 7.002 0 0 1 6-6.93V3a1 1 0 0 1 1-1zm-3 9.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm6 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z"/></svg>\';'."\n";
		$out .= '	if(cfg.hasRecordContext){'."\n";
		$out .= '		var dot=document.createElement("span");'."\n";
		$out .= '		dot.className="dolimate-drawer-fab-dot";'."\n";
		$out .= '		dot.setAttribute("aria-hidden","true");'."\n";
		$out .= '		fab.appendChild(dot);'."\n";
		$out .= '	}'."\n";
		$out .= '	var panel=document.createElement("aside");'."\n";
		$out .= '	panel.className="dolimate-drawer-panel";'."\n";
		$out .= '	panel.setAttribute("role","complementary");'."\n";
		$out .= '	panel.setAttribute("aria-label",cfg.i18n.iframeTitle||"DoliMate");'."\n";
		$out .= '	panel.setAttribute("aria-hidden","true");'."\n";
		$out .= '	var header=document.createElement("div");'."\n";
		$out .= '	header.className="dolimate-drawer-header";'."\n";
		$out .= '	var titleGroup=document.createElement("div");'."\n";
		$out .= '	titleGroup.className="dolimate-drawer-title-group";'."\n";
		$out .= '	titleGroup.innerHTML=\'<svg class="dolimate-drawer-title-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a1 1 0 0 1 1 1v1.07A7.002 7.002 0 0 1 19 11v5a3 3 0 0 1-3 3h-1.382l-1.724 2.586a1 1 0 0 1-1.788 0L9.382 19H8a3 3 0 0 1-3-3v-5a7.002 7.002 0 0 1 6-6.93V3a1 1 0 0 1 1-1zm-3 9.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm6 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z"/></svg>\';'."\n";
		$out .= '	var titleEl=document.createElement("span");'."\n";
		$out .= '	titleEl.className="dolimate-drawer-title";'."\n";
		$out .= '	titleEl.textContent=cfg.i18n.title||"DoliMate";'."\n";
		$out .= '	titleGroup.appendChild(titleEl);'."\n";
		$out .= '	var actions=document.createElement("div");'."\n";
		$out .= '	actions.className="dolimate-drawer-actions";'."\n";
		$out .= '	var fullLink=document.createElement("a");'."\n";
		$out .= '	fullLink.className="dolimate-drawer-fullscreen";'."\n";
		$out .= '	fullLink.href=cfg.fullUrl;'."\n";
		$out .= '	fullLink.title=cfg.i18n.openFullScreen||"Open full screen";'."\n";
		$out .= '	fullLink.textContent=cfg.i18n.openFullScreen||"Open full screen";'."\n";
		$out .= '	var closeBtn=document.createElement("button");'."\n";
		$out .= '	closeBtn.type="button";'."\n";
		$out .= '	closeBtn.className="dolimate-drawer-close";'."\n";
		$out .= '	closeBtn.title=cfg.i18n.closeTooltip||cfg.i18n.close||"Close";'."\n";
		$out .= '	closeBtn.setAttribute("aria-label",cfg.i18n.closeTooltip||cfg.i18n.close||"Close");'."\n";
		$out .= '	closeBtn.innerHTML="&times;";'."\n";
		$out .= '	actions.appendChild(fullLink);'."\n";
		$out .= '	actions.appendChild(closeBtn);'."\n";
		$out .= '	header.appendChild(titleGroup);'."\n";
		$out .= '	header.appendChild(actions);'."\n";
		$out .= '	var body=document.createElement("div");'."\n";
		$out .= '	body.className="dolimate-drawer-body";'."\n";
		$out .= '	var resizeHandle=document.createElement("div");'."\n";
		$out .= '	resizeHandle.id="dolimate-drawer-resizer";'."\n";
		$out .= '	resizeHandle.className="dolimate-drawer-resizer";'."\n";
		$out .= '	resizeHandle.setAttribute("aria-hidden","true");'."\n";
		$out .= '	panel.appendChild(resizeHandle);'."\n";
		$out .= '	panel.appendChild(header);'."\n";
		$out .= '	panel.appendChild(body);'."\n";
		$out .= '	root.appendChild(fab);'."\n";
		$out .= '	root.appendChild(panel);'."\n";
		$out .= '	document.body.appendChild(root);'."\n";
		$out .= '	var iframeEl=null;'."\n";
		$out .= '	var isOpen=false;'."\n";
		$out .= '	var isResizing=false;'."\n";
		$out .= '	var preferredWidth=readStoredWidth();'."\n";
		$out .= '	var currentWidth=clampWidth(preferredWidth);'."\n";
		$out .= '	function applyWidth(width){'."\n";
		$out .= '		currentWidth=clampWidth(width);'."\n";
		$out .= '		document.documentElement.style.setProperty("--dolimate-drawer-width",currentWidth+"px");'."\n";
		$out .= '	}'."\n";
		$out .= '	function updateLayoutVars(){'."\n";
		$out .= '		var isDesktop=window.innerWidth>=DESKTOP_BREAKPOINT;'."\n";
		$out .= '		var topBar=document.getElementById("id-top");'."\n";
		$out .= '		var topOffset=(isDesktop&&topBar)?Math.max(0,Math.round(topBar.getBoundingClientRect().height)):0;'."\n";
		$out .= '		document.documentElement.style.setProperty("--dolimate-top-offset",topOffset+"px");'."\n";
		$out .= '		var leftEl=document.getElementById("id-left");'."\n";
		$out .= '		var leftWidth=(leftEl&&window.getComputedStyle(leftEl).display!=="none")?Math.max(0,Math.round(leftEl.getBoundingClientRect().width)):0;'."\n";
		$out .= '		document.documentElement.style.setProperty("--dolimate-left-width",leftWidth+"px");'."\n";
		$out .= '	}'."\n";
		$out .= '	function updatePushLayout(){'."\n";
		$out .= '		var shouldPush=isOpen&&window.innerWidth>=DESKTOP_BREAKPOINT;'."\n";
		$out .= '		document.body.classList.toggle("dolimate-drawer-pushed",shouldPush);'."\n";
		$out .= '	}'."\n";
		$out .= '	applyWidth(preferredWidth);'."\n";
		$out .= '	updateLayoutVars();'."\n";
		$out .= '	function sendContextToIframe(){'."\n";
		$out .= '		if(!iframeEl||!iframeEl.contentWindow){return;}'."\n";
		$out .= '		try{iframeEl.contentWindow.postMessage({type:"dolimate_page_context",context:buildContextPayload()},window.location.origin);}catch(e){}'."\n";
		$out .= '	}'."\n";
		$out .= '	function ensureIframeLoaded(){'."\n";
		$out .= '		if(iframeEl){return;}'."\n";
		$out .= '		iframeEl=document.createElement("iframe");'."\n";
		$out .= '		iframeEl.className="dolimate-drawer-iframe";'."\n";
		$out .= '		iframeEl.title=cfg.i18n.iframeTitle||"DoliMate";'."\n";
		$out .= '		iframeEl.setAttribute("allow","microphone");'."\n";
		$out .= '		iframeEl.addEventListener("load",sendContextToIframe);'."\n";
		$out .= '		iframeEl.src=cfg.embedUrl;'."\n";
		$out .= '		body.appendChild(iframeEl);'."\n";
		$out .= '	}'."\n";
		$out .= '	function setOpen(nextOpen,persist){'."\n";
		$out .= '		isOpen=Boolean(nextOpen);'."\n";
		$out .= '		if(isOpen){applyWidth(preferredWidth);ensureIframeLoaded();sendContextToIframe();}'."\n";
		$out .= '		panel.classList.toggle("dolimate-drawer-open",isOpen);'."\n";
		$out .= '		panel.setAttribute("aria-hidden",isOpen?"false":"true");'."\n";
		$out .= '		fab.classList.toggle("dolimate-drawer-fab-hidden",isOpen);'."\n";
		$out .= '		fab.setAttribute("aria-expanded",isOpen?"true":"false");'."\n";
		$out .= '		updateLayoutVars();'."\n";
		$out .= '		updatePushLayout();'."\n";
		$out .= '		if(persist!==false){writeOpenState(isOpen);}'."\n";
		$out .= '	}'."\n";
		$out .= '	function onResizeMouseMove(event){'."\n";
		$out .= '		if(!isResizing){return;}'."\n";
		$out .= '		var nextWidth=clampWidth(window.innerWidth-event.clientX);'."\n";
		$out .= '		preferredWidth=nextWidth;'."\n";
		$out .= '		applyWidth(nextWidth);'."\n";
		$out .= '	}'."\n";
		$out .= '	function stopResizing(){'."\n";
		$out .= '		if(!isResizing){return;}'."\n";
		$out .= '		isResizing=false;'."\n";
		$out .= '		document.body.classList.remove("dolimate-drawer-resizing");'."\n";
		$out .= '		resizeHandle.classList.remove("dolimate-drawer-resize-active");'."\n";
		$out .= '		document.removeEventListener("mousemove",onResizeMouseMove);'."\n";
		$out .= '		document.removeEventListener("mouseup",stopResizing);'."\n";
		$out .= '		window.removeEventListener("blur",stopResizing);'."\n";
		$out .= '		writeStoredWidth(currentWidth);'."\n";
		$out .= '	}'."\n";
		$out .= '	resizeHandle.addEventListener("mousedown",function(event){'."\n";
		$out .= '		if(event.button!==0){return;}'."\n";
		$out .= '		event.preventDefault();'."\n";
		$out .= '		event.stopPropagation();'."\n";
		$out .= '		isResizing=true;'."\n";
		$out .= '		document.body.classList.add("dolimate-drawer-resizing");'."\n";
		$out .= '		resizeHandle.classList.add("dolimate-drawer-resize-active");'."\n";
		$out .= '		document.addEventListener("mousemove",onResizeMouseMove);'."\n";
		$out .= '		document.addEventListener("mouseup",stopResizing);'."\n";
		$out .= '		window.addEventListener("blur",stopResizing);'."\n";
		$out .= '	});'."\n";
		$out .= '	window.addEventListener("resize",function(){'."\n";
		$out .= '		applyWidth(preferredWidth);'."\n";
		$out .= '		updateLayoutVars();'."\n";
		$out .= '		updatePushLayout();'."\n";
		$out .= '	});'."\n";
		$out .= '	fab.addEventListener("click",function(){setOpen(!isOpen,true);});'."\n";
		$out .= '	closeBtn.addEventListener("click",function(){setOpen(false,true);});'."\n";
		$out .= '	window.addEventListener("message",function(event){'."\n";
		$out .= '		if(event.origin!==window.location.origin){return;}'."\n";
		$out .= '		if(!iframeEl||event.source!==iframeEl.contentWindow){return;}'."\n";
		$out .= '		if(event.data&&typeof event.data==="object"&&event.data.type==="dolimate_embed_ready"){sendContextToIframe();}'."\n";
		$out .= '	});'."\n";
		$out .= '	document.addEventListener("keydown",function(event){'."\n";
		$out .= '		if(event.key==="Escape"&&isOpen){setOpen(false,true);}'."\n";
		$out .= '	});'."\n";
		$out .= '	if(readOpenState()){setOpen(true,false);}'."\n";
		$out .= '}'."\n";
		$out .= 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",initDoliMateDrawer);}else{initDoliMateDrawer();}'."\n";
		$out .= '})();'."\n";
		$out .= '</script>'."\n";

		print $out;
		$this->resprints = '';
		$this->widgetRendered = true;
	}
}
