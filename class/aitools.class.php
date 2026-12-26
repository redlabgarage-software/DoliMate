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
 * \file    dolimate/class/aitools.class.php
 * \ingroup dolimate
 * \brief   Core native-PHP Dolibarr ERP tools for DoliMate AI tool calling.
 */

declare(strict_types=1);

if (defined('DOL_DOCUMENT_ROOT')) {
	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
	require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
	require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
	require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
	require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
}

require_once __DIR__.'/aiservice.class.php';
require_once __DIR__.'/registry.class.php';

/**
 * Provides JSON-Schema tool definitions and native Dolibarr ERP tool execution
 * with strict user permission checks ($user->hasRight(...)).
 */
class AITools
{
	public const SEARCH_LIMIT = 5;
	public const PRODUCT_SEARCH_LIMIT = 10;
	public const INVOICE_SEARCH_DEFAULT_LIMIT = 10;
	public const INVOICE_SEARCH_MAX_LIMIT = 50;
	public const ACCOUNTING_SEARCH_DEFAULT_LIMIT = 100;
	public const ACCOUNTING_SEARCH_MAX_LIMIT = 100;
	public const MAX_IMAGE_DIMENSION = 2048;
	public const JPEG_QUALITY = 80;
	public const MAX_PHONE_LENGTH = 20;

	/** @var DoliDB */
	private DoliDB $db;

	/** @var User */
	private User $user;

	/** @var Conf */
	private Conf $conf;

	/** @var Translate */
	private Translate $langs;

	/** @var AIService|null */
	private ?AIService $aiService;

	/**
	 * Constructor.
	 *
	 * @param DoliDB         $db        Dolibarr database handler
	 * @param User           $user      Logged-in Dolibarr user (used for permission checks and object creation)
	 * @param Conf|null      $conf      Dolibarr configuration object (defaults to global $conf)
	 * @param Translate|null $langs     Dolibarr translation object (defaults to global $langs)
	 * @param AIService|null $aiService Optional AIService instance for Gemini grounded lookups
	 */
	public function __construct(DoliDB $db, User $user, ?Conf $conf = null, ?Translate $langs = null, ?AIService $aiService = null)
	{
		$this->db = $db;
		$this->user = $user;
		$this->aiService = $aiService;

		if ($conf !== null) {
			$this->conf = $conf;
		} else {
			$this->conf = $GLOBALS['conf'];
		}

		if ($langs !== null) {
			$this->langs = $langs;
		} else {
			$this->langs = $GLOBALS['langs'];
		}

		$this->langs->loadLangs(array('errors', 'companies', 'bills', 'products', 'propal', 'dolimate@dolimate'));
	}

	/**
	 * Update the database handler reference (e.g. after reconnecting a timed-out DB connection).
	 *
	 * @param DoliDB $db Active Dolibarr database handler
	 * @return void
	 */
	public function setDb(DoliDB $db): void
	{
		$this->db = $db;
	}

	/**
	 * Check whether the current user can create or update third parties.
	 * Explicitly loads societe rights because AJAX endpoints may not preload module rights.
	 *
	 * @return bool
	 */
	public function canWriteThirdparties(): bool
	{
		if (!isModEnabled('societe')) {
			return false;
		}

		if (method_exists($this->user, 'loadRights')) {
			$this->user->loadRights('societe');
		}

		return (bool) $this->user->hasRight('societe', 'creer');
	}

	/**
	 * Check whether the current user can search the chart of accounts and bind supplier invoice lines.
	 * Explicitly loads accounting rights because AJAX endpoints may not preload module rights.
	 *
	 * @return bool
	 */
	public function canUseAccountingBinding(): bool
	{
		if (!isModEnabled('accounting')) {
			return false;
		}

		if (method_exists($this->user, 'loadRights')) {
			$this->user->loadRights('accounting');
		}

		return !empty($this->user->admin) || (bool) $this->user->hasRight('accounting', 'bind', 'write');
	}

	/**
	 * Check whether the current user can read supplier invoices.
	 * Explicitly loads fournisseur/supplier_invoice rights for AJAX contexts.
	 *
	 * @return bool
	 */
	public function canReadSupplierInvoices(): bool
	{
		if (!isModEnabled('fournisseur') && !isModEnabled('supplier_invoice')) {
			return false;
		}

		if (method_exists($this->user, 'loadRights')) {
			$this->user->loadRights('fournisseur');
			$this->user->loadRights('supplier_invoice');
		}

		return (bool) $this->user->hasRight('fournisseur', 'facture', 'lire')
			|| (bool) $this->user->hasRight('supplier_invoice', 'lire');
	}

	/**
	 * Check whether the current user can create or modify draft supplier invoices.
	 * Explicitly loads fournisseur/supplier_invoice rights for AJAX contexts.
	 *
	 * @return bool
	 */
	public function canWriteSupplierInvoices(): bool
	{
		if (!isModEnabled('fournisseur') && !isModEnabled('supplier_invoice')) {
			return false;
		}

		if (method_exists($this->user, 'loadRights')) {
			$this->user->loadRights('fournisseur');
			$this->user->loadRights('supplier_invoice');
		}

		return (bool) $this->user->hasRight('fournisseur', 'facture', 'creer')
			|| (bool) $this->user->hasRight('supplier_invoice', 'creer');
	}

	/**
	 * Check whether the current user has Dolibarr's native permission to validate supplier invoices.
	 * Respects MAIN_USE_ADVANCED_PERMS when enabled.
	 *
	 * @return bool
	 */
	public function canValidateSupplierInvoices(): bool
	{
		if (!isModEnabled('fournisseur') && !isModEnabled('supplier_invoice')) {
			return false;
		}

		if (method_exists($this->user, 'loadRights')) {
			$this->user->loadRights('fournisseur');
			$this->user->loadRights('supplier_invoice');
		}

		if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
			return (bool) $this->user->hasRight('fournisseur', 'supplier_invoice_advance', 'validate')
				|| (bool) $this->user->hasRight('supplier_invoice', 'supplier_invoice_advance', 'validate');
		}

		return (bool) $this->user->hasRight('fournisseur', 'facture', 'valider')
			|| (bool) $this->user->hasRight('fournisseur', 'facture', 'creer')
			|| (bool) $this->user->hasRight('supplier_invoice', 'creer');
	}

	/**
	 * Check whether the current user can read customer invoices.
	 * Explicitly loads facture rights for AJAX contexts.
	 *
	 * @return bool
	 */
	public function canReadCustomerInvoices(): bool
	{
		if (!isModEnabled('facture') && !isModEnabled('invoice')) {
			return false;
		}

		if (method_exists($this->user, 'loadRights')) {
			$this->user->loadRights('facture');
		}

		return (bool) $this->user->hasRight('facture', 'lire');
	}

	/**
	 * Check whether the current user can create or modify draft customer invoices.
	 * Explicitly loads facture rights for AJAX contexts.
	 *
	 * @return bool
	 */
	public function canWriteCustomerInvoices(): bool
	{
		if (!isModEnabled('facture') && !isModEnabled('invoice')) {
			return false;
		}

		if (method_exists($this->user, 'loadRights')) {
			$this->user->loadRights('facture');
		}

		return (bool) $this->user->hasRight('facture', 'creer');
	}

	/**
	 * Check whether the current user has Dolibarr's native permission to validate customer invoices.
	 * Respects MAIN_USE_ADVANCED_PERMS when enabled.
	 *
	 * @return bool
	 */
	public function canValidateCustomerInvoices(): bool
	{
		if (!isModEnabled('facture') && !isModEnabled('invoice')) {
			return false;
		}

		if (method_exists($this->user, 'loadRights')) {
			$this->user->loadRights('facture');
		}

		if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
			return (bool) $this->user->hasRight('facture', 'invoice_advance', 'validate');
		}

		return (bool) $this->user->hasRight('facture', 'valider')
			|| (bool) $this->user->hasRight('facture', 'creer');
	}

	/**
	 * Check whether the current user can read commercial proposals.
	 * Explicitly loads propal rights for AJAX contexts.
	 *
	 * @return bool
	 */
	public function canReadProposals(): bool
	{
		if (!isModEnabled('propal')) {
			return false;
		}

		if (method_exists($this->user, 'loadRights')) {
			$this->user->loadRights('propal');
		}

		return (bool) $this->user->hasRight('propal', 'lire');
	}

	/**
	 * Check whether the current user can create or modify draft commercial proposals.
	 * Explicitly loads propal rights for AJAX contexts.
	 *
	 * @return bool
	 */
	public function canWriteProposals(): bool
	{
		if (!isModEnabled('propal')) {
			return false;
		}

		if (method_exists($this->user, 'loadRights')) {
			$this->user->loadRights('propal');
		}

		return (bool) $this->user->hasRight('propal', 'creer');
	}

	/**
	 * Check whether the current user has Dolibarr's native permission to validate commercial proposals.
	 * Respects MAIN_USE_ADVANCED_PERMS when enabled.
	 *
	 * @return bool
	 */
	public function canValidateProposals(): bool
	{
		if (!isModEnabled('propal')) {
			return false;
		}

		if (method_exists($this->user, 'loadRights')) {
			$this->user->loadRights('propal');
		}

		if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
			return (bool) $this->user->hasRight('propal', 'propal_advance', 'validate');
		}

		return (bool) $this->user->hasRight('propal', 'valider')
			|| (bool) $this->user->hasRight('propal', 'creer');
	}

	/**
	 * Check whether the current user can revert at least one supported document type back to draft.
	 *
	 * @return bool
	 */
	public function canReopenAnyDocument(): bool
	{
		return $this->canWriteSupplierInvoices()
			|| $this->canWriteCustomerInvoices()
			|| $this->canWriteProposals();
	}

	/**
	 * Return tool definitions in the unified flat format accepted by AIService::chat().
	 * Compatible with both Google Gemini v1beta and OpenAI Chat Completions schemas.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function getToolDefinitions(): array
	{
		$tools = array(
			array(
				'name' => 'search_thirdparty',
				'description' => 'Search existing Dolibarr companies, suppliers, or customers by company name, alias, business ID (Y-tunnus / idprof1), or VAT number. Returns up to 5 matching third parties with contact details, tax/VAT IDs, customer/supplier codes, roles, and card_url.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'query' => array(
							'type' => 'string',
							'description' => 'Search text: company/supplier name, alias, business ID (idprof1), or VAT number.',
						),
						'type' => array(
							'type' => 'string',
							'enum' => array('all', 'supplier', 'customer'),
							'description' => 'Optional filter to narrow results to suppliers, customers, or all third parties (default: all).',
						),
					),
					'required' => array('query'),
				),
			),
			array(
				'name' => 'lookup_company_registry',
				'description' => 'Look up official company details from external public business registries (Finland PRH/YTJ by company name or Business ID / Y-tunnus, and EU VIES by EU VAT number). Returns up to 5 matching companies (prioritizing active companies and closer name matches) with official name, business ID (idprof1), EU VAT ID (tva_intra), street address, zip, town/municipality, country code, active status, main business line, and VAT validity status to verify company details or prefill create_thirdparty. IMPORTANT: When searching by company name and the city/municipality is known, pass ONLY the company name in "query" and pass the city/municipality separately in "location" (NEVER append the city name to "query", e.g. use query="Koneistus Ojala" and location="Alajärvi", not query="Koneistus Ojala, Alajärvi").',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'query' => array(
							'type' => 'string',
							'description' => 'Company name ONLY (never include city/municipality here), Finnish Business ID (Y-tunnus, e.g. 1234567-8), or EU VAT number (e.g. FI12345678, EE100012345, DE123456789).',
						),
						'location' => array(
							'type' => 'string',
							'description' => 'Optional city or municipality (e.g. "Alajärvi", "Helsinki") to filter Finnish YTJ company name searches. Always pass the city here instead of appending it to query.',
						),
						'registry' => array(
							'type' => 'string',
							'enum' => array('auto', 'fi_ytj', 'eu_vies'),
							'description' => 'Optional registry selector: "auto" (default: checks EU VIES for EU VAT numbers and enriches FI VAT numbers from YTJ; otherwise uses the home country registry), "fi_ytj" (Finland PRH/YTJ), or "eu_vies" (EU VIES VAT check).',
						),
					),
					'required' => array('query'),
				),
			),
			array(
				'name' => 'lookup_company_contacts',
				'description' => 'Look up verified, publicly listed company contact details (general company email, main phone number, and official website URL) via Google Search grounding. Use alongside lookup_company_registry (since official registries do not provide email, phone, or website) or when the user asks to find missing contact details for a company.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'company_name' => array(
							'type' => 'string',
							'description' => 'Official or known company name to search for.',
						),
						'town' => array(
							'type' => 'string',
							'description' => 'Optional city or town where the company is located, to help disambiguate common company names.',
						),
						'country_code' => array(
							'type' => 'string',
							'description' => 'Optional ISO 3166-1 alpha-2 country code (e.g. FI, SE, DE).',
						),
						'business_id' => array(
							'type' => 'string',
							'description' => 'Optional business ID or VAT number (e.g. 1234567-8 or FI12345678) to verify the exact company.',
						),
					),
					'required' => array('company_name'),
				),
			),
			array(
				'name' => 'create_thirdparty',
				'description' => 'Create a new third party (supplier and/or customer) in Dolibarr when search_thirdparty returns no match.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'name' => array(
							'type' => 'string',
							'description' => 'Official company or supplier name.',
						),
						'fournisseur' => array(
							'type' => 'integer',
							'description' => 'Set to 1 if this third party is a supplier, 0 otherwise. Defaults to 1 if neither client nor fournisseur is specified.',
						),
						'client' => array(
							'type' => 'integer',
							'description' => 'Customer status: 0 = not a customer, 1 = customer, 2 = prospect, 3 = prospect/customer. Defaults to 0.',
						),
						'idprof1' => array(
							'type' => 'string',
							'description' => 'Business ID / tax registration ID (e.g. Finnish Y-tunnus such as 1234567-8).',
						),
						'tva_intra' => array(
							'type' => 'string',
							'description' => 'Intra-community VAT number (e.g. FI12345678).',
						),
						'address' => array(
							'type' => 'string',
							'description' => 'Street address.',
						),
						'zip' => array(
							'type' => 'string',
							'description' => 'Postal / ZIP code.',
						),
						'town' => array(
							'type' => 'string',
							'description' => 'City or town.',
						),
						'country_code' => array(
							'type' => 'string',
							'description' => 'ISO 3166-1 alpha-2 country code (e.g. FI, SE, DE).',
						),
						'phone' => array(
							'type' => 'string',
							'description' => 'Phone number (automatically truncated to max 20 characters).',
						),
						'email' => array(
							'type' => 'string',
							'description' => 'Email address.',
						),
						'url' => array(
							'type' => 'string',
							'description' => 'Website URL.',
						),
					),
					'required' => array('name'),
				),
			),
			array(
				'name' => 'create_supplier_invoice',
				'description' => 'Create a Draft supplier invoice in Dolibarr from extracted receipt or invoice data, with accurate VAT conversion and automatic permanent attachment of uploaded receipt file(s).',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'socid' => array(
							'type' => 'integer',
							'description' => 'Existing Dolibarr third party ID (socid) of the supplier.',
						),
						'ref_supplier' => array(
							'type' => 'string',
							'description' => 'Supplier invoice number or receipt number.',
						),
						'label' => array(
							'type' => 'string',
							'description' => 'Short 1-2 word general expense category title (e.g. "Fuel", "Tools", "Office supplies").',
						),
						'date' => array(
							'type' => 'string',
							'description' => 'Invoice or receipt date in YYYY-MM-DD format.',
						),
						'date_lim_reglement' => array(
							'type' => 'string',
							'description' => 'Optional payment due date in YYYY-MM-DD format.',
						),
						'note_private' => array(
							'type' => 'string',
							'description' => 'Optional private/internal note containing a brief content summary of the receipt or invoice. Append "- Payer: [Name]" (localized to the user\'s language, e.g. "- Maksaja: [Nimi]" in Finnish) ONLY if a payer name is handwritten on the receipt/document or explicitly mentioned by the user in text or voice. Never guess or invent a payer name.',
						),
						'lines' => array(
							'type' => 'array',
							'description' => 'List of invoice/receipt lines. Provide pu_ttc (tax-inclusive unit price) for receipts; use pu_ht only if the document lists strictly tax-exclusive prices.',
							'items' => array(
								'type' => 'object',
								'properties' => array(
									'description' => array(
										'type' => 'string',
										'description' => 'Line item or VAT group description.',
									),
									'qty' => array(
										'type' => 'number',
										'description' => 'Quantity (e.g. 1).',
									),
									'pu_ttc' => array(
										'type' => 'number',
										'description' => 'Tax-inclusive unit price (preferred for receipts).',
									),
									'pu_ht' => array(
										'type' => 'number',
										'description' => 'Tax-exclusive unit price (only when TTC price is not shown).',
									),
									'vat_rate' => array(
										'type' => 'number',
										'description' => 'VAT rate percentage (e.g. 25.5, 14, 10, 0).',
									),
									'type' => array(
										'type' => 'integer',
										'description' => 'Line type: 0 = product (default), 1 = service.',
									),
								),
								'required' => array('description', 'qty', 'vat_rate'),
							),
						),
					),
					'required' => array('socid', 'ref_supplier', 'label', 'date', 'lines'),
				),
			),
			array(
				'name' => 'search_products',
				'description' => 'Search Dolibarr products and services by reference (ref) or label. Returns up to 10 matches with HT/TTC pricing, VAT rate, and real stock.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'query' => array(
							'type' => 'string',
							'description' => 'Search text matching product or service reference (ref) or label.',
						),
					),
					'required' => array('query'),
				),
			),
			array(
				'name' => 'search_invoices',
				'description' => 'Search customer invoices or supplier invoices in Dolibarr with optional status, third party name, and limit filters.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'type' => array(
							'type' => 'string',
							'enum' => array('customer', 'supplier'),
							'description' => 'Invoice type: "customer" for customer invoices or "supplier" for supplier invoices.',
						),
						'status' => array(
							'type' => 'string',
							'enum' => array('all', 'draft', 'unpaid', 'paid'),
							'description' => 'Optional invoice status filter (default: all).',
						),
						'thirdparty_name' => array(
							'type' => 'string',
							'description' => 'Optional third party name or alias to filter invoices by.',
						),
						'limit' => array(
							'type' => 'integer',
							'description' => 'Optional maximum number of invoices to return (default: 10, max: 50).',
						),
					),
					'required' => array('type'),
				),
			),
			array(
				'name' => 'create_customer_invoice',
				'description' => 'Create a Draft customer invoice in Dolibarr using the native Facture class.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'socid' => array(
							'type' => 'integer',
							'description' => 'Existing Dolibarr third party ID (socid) of the customer.',
						),
						'date' => array(
							'type' => 'string',
							'description' => 'Invoice date in YYYY-MM-DD format.',
						),
						'date_lim_reglement' => array(
							'type' => 'string',
							'description' => 'Optional payment due date in YYYY-MM-DD format.',
						),
						'note_public' => array(
							'type' => 'string',
							'description' => 'Optional public note displayed on the invoice.',
						),
						'lines' => array(
							'type' => 'array',
							'description' => 'List of customer invoice line items. Provide pu_ht (tax-exclusive unit price) or pu_ttc (tax-inclusive unit price, automatically converted to 6-decimal HT).',
							'items' => array(
								'type' => 'object',
								'properties' => array(
									'desc' => array(
										'type' => 'string',
										'description' => 'Line item description (falls back to product label if product_id is provided).',
									),
									'qty' => array(
										'type' => 'number',
										'description' => 'Quantity (e.g. 1).',
									),
									'pu_ht' => array(
										'type' => 'number',
										'description' => 'Tax-exclusive unit price (HT).',
									),
									'pu_ttc' => array(
										'type' => 'number',
										'description' => 'Tax-inclusive unit price (TTC); converted to 6-decimal HT using vat_rate.',
									),
									'vat_rate' => array(
										'type' => 'number',
										'description' => 'VAT rate percentage (e.g. 25.5, 14, 10, 0).',
									),
									'product_id' => array(
										'type' => 'integer',
										'description' => 'Optional Dolibarr product or service ID from search_products.',
									),
									'type' => array(
										'type' => 'integer',
										'description' => 'Optional line type: 0 = product, 1 = service (auto-detected from product if product_id is provided).',
									),
								),
								'required' => array('desc', 'qty', 'vat_rate'),
							),
						),
					),
					'required' => array('socid', 'date', 'lines'),
				),
			),
		);

		if ($this->canWriteThirdparties()) {
			$tools[] = array(
				'name' => 'update_thirdparty',
				'description' => 'Update fields on an existing third party (customer or supplier) in Dolibarr. Only fields explicitly provided (non-null) are modified; all omitted fields preserve their existing values.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'thirdparty_id' => array(
							'type' => 'integer',
							'description' => 'Dolibarr third party ID (llx_societe.rowid) to update.',
						),
						'name' => array(
							'type' => 'string',
							'description' => 'Official company or third party name.',
						),
						'name_alias' => array(
							'type' => 'string',
							'description' => 'Alternative or trade name alias.',
						),
						'address' => array(
							'type' => 'string',
							'description' => 'Street address.',
						),
						'zip' => array(
							'type' => 'string',
							'description' => 'Postal / ZIP code.',
						),
						'town' => array(
							'type' => 'string',
							'description' => 'City or town.',
						),
						'country_code' => array(
							'type' => 'string',
							'description' => 'ISO 3166-1 alpha-2 country code (e.g. FI, SE, DE).',
						),
						'idprof1' => array(
							'type' => 'string',
							'description' => 'Business ID / tax registration ID (e.g. Finnish Y-tunnus such as 1234567-8).',
						),
						'tva_intra' => array(
							'type' => 'string',
							'description' => 'Intra-community EU VAT number (e.g. FI07756353).',
						),
						'email' => array(
							'type' => 'string',
							'description' => 'Email address.',
						),
						'phone' => array(
							'type' => 'string',
							'description' => 'Phone number (automatically truncated to max 20 characters).',
						),
						'url' => array(
							'type' => 'string',
							'description' => 'Website URL.',
						),
						'note_private' => array(
							'type' => 'string',
							'description' => 'Private / internal note.',
						),
						'note_public' => array(
							'type' => 'string',
							'description' => 'Public note.',
						),
					),
					'required' => array('thirdparty_id'),
				),
			);
		}

		if ($this->canUseAccountingBinding()) {
			$tools[] = array(
				'name' => 'search_accounting_accounts',
				'description' => 'Search active general ledger accounts in Dolibarr\'s active Chart of Accounts (CHARTOFACCOUNTS) by account number or label. Pass an empty query ("") to list up to 100 active accounts from the active chart of accounts.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'query' => array(
							'type' => 'string',
							'description' => 'Optional search text matching account_number or account label. Pass "" (empty string) to return up to 100 active accounts.',
						),
						'limit' => array(
							'type' => 'integer',
							'description' => 'Optional maximum number of accounts to return (default: 100, max: 100).',
						),
					),
				),
			);

			$tools[] = array(
				'name' => 'bind_supplier_invoice_accounts',
				'description' => 'Bind accounting accounts to lines of a draft or validated supplier invoice (before it is transferred to the general ledger). To bind ALL lines of a supplier invoice to one account, pass ONLY invoice_id and all_lines_account_number (or all_lines_account_id) — NO line_ids or line_bindings are required. For different accounts per line, pass line_bindings with line_id and account_number (or account_id). Always confirm suggested accounts with the user before calling this tool.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'invoice_id' => array(
							'type' => 'integer',
							'description' => 'Dolibarr supplier invoice ID (rowid).',
						),
						'all_lines_account_number' => array(
							'type' => 'string',
							'description' => 'Accounting account number from search_accounting_accounts to apply to ALL lines of this supplier invoice (no line_id or line_bindings required).',
						),
						'all_lines_account_id' => array(
							'type' => 'integer',
							'description' => 'Accounting account rowid from search_accounting_accounts to apply to ALL lines of this supplier invoice (use 0 to unbind all lines; alternative to all_lines_account_number; no line_id or line_bindings required).',
						),
						'line_bindings' => array(
							'type' => 'array',
							'description' => 'Optional per-line list of line-to-account bindings when assigning specific accounts to individual lines. Omit when using all_lines_account_number or all_lines_account_id.',
							'items' => array(
								'type' => 'object',
								'properties' => array(
									'line_id' => array(
										'type' => 'integer',
										'description' => 'Supplier invoice line ID (rowid from facture_fourn_det).',
									),
									'account_id' => array(
										'type' => 'integer',
										'description' => 'Accounting account rowid from search_accounting_accounts (use 0 to unbind).',
									),
									'account_number' => array(
										'type' => 'string',
										'description' => 'Accounting account number from search_accounting_accounts (alternative to account_id).',
									),
								),
								'required' => array('line_id'),
							),
						),
					),
					'required' => array('invoice_id'),
				),
			);
		}

		if ($this->canReadSupplierInvoices()) {
			$tools[] = array(
				'name' => 'get_supplier_invoice',
				'description' => 'Fetch a single supplier invoice by invoice_id or ref, returning header details (including status and is_booked) and all invoice lines with their line_ids and current accounting account bindings.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'invoice_id' => array(
							'type' => 'integer',
							'description' => 'Optional Dolibarr supplier invoice ID (rowid). Provide either invoice_id or ref.',
						),
						'ref' => array(
							'type' => 'string',
							'description' => 'Optional Dolibarr supplier invoice reference (e.g. (PROV123) or SI2612-0001). Provide either invoice_id or ref.',
						),
					),
				),
			);
		}

		if ($this->canWriteSupplierInvoices()) {
			$tools[] = array(
				'name' => 'manage_supplier_invoice_line',
				'description' => 'Add, update, or delete a line item on an existing DRAFT supplier invoice (status 0 only). For "update", omit any field you do not want to change and its existing value will be preserved. Accepts pu_ht or pu_ttc (converted to 6-decimal HT using tva_tx).',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'invoice_id' => array(
							'type' => 'integer',
							'description' => 'Dolibarr supplier invoice ID (rowid) of the draft supplier invoice.',
						),
						'action' => array(
							'type' => 'string',
							'enum' => array('add', 'update', 'delete'),
							'description' => 'Operation to perform on the draft supplier invoice line.',
						),
						'line_id' => array(
							'type' => 'integer',
							'description' => 'Supplier invoice line ID (rowid from facture_fourn_det). Required for "update" and "delete".',
						),
						'description' => array(
							'type' => 'string',
							'description' => 'Line item description. Required for "add"; optional for "update" (preserves existing if omitted).',
						),
						'qty' => array(
							'type' => 'number',
							'description' => 'Line quantity. Required for "add"; optional for "update" (preserves existing if omitted).',
						),
						'pu_ht' => array(
							'type' => 'number',
							'description' => 'Tax-exclusive unit price (HT). Optional on "add" if pu_ttc is provided; optional on "update" (preserves existing if omitted).',
						),
						'pu_ttc' => array(
							'type' => 'number',
							'description' => 'Tax-inclusive unit price (TTC). If provided instead of pu_ht, automatically converted to 6-decimal HT using tva_tx.',
						),
						'tva_tx' => array(
							'type' => 'number',
							'description' => 'VAT rate percentage (e.g. 25.5, 14, 10, 0). Required for "add"; optional for "update" (preserves existing if omitted).',
						),
						'product_type' => array(
							'type' => 'integer',
							'description' => 'Optional line type: 0 = product (default on add), 1 = service. Preserves existing value on update if omitted.',
						),
					),
					'required' => array('invoice_id', 'action'),
				),
			);
		}

		if ($this->canValidateSupplierInvoices()) {
			$tools[] = array(
				'name' => 'validate_supplier_invoice',
				'description' => 'Validate (approve) a DRAFT supplier invoice in Dolibarr. Call this ONLY when the user explicitly asks to validate or approve the supplier invoice — never automatically after creating a draft.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'invoice_id' => array(
							'type' => 'integer',
							'description' => 'Dolibarr supplier invoice ID (rowid) of the draft supplier invoice to validate.',
						),
					),
					'required' => array('invoice_id'),
				),
			);
		}

		if ($this->canReadCustomerInvoices()) {
			$tools[] = array(
				'name' => 'get_customer_invoice',
				'description' => 'Fetch a single customer invoice by invoice_id or ref, returning header details (status, totals, dates) and all invoice lines with their line_ids.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'invoice_id' => array(
							'type' => 'integer',
							'description' => 'Optional Dolibarr customer invoice ID (rowid). Provide either invoice_id or ref.',
						),
						'ref' => array(
							'type' => 'string',
							'description' => 'Optional Dolibarr customer invoice reference (e.g. (PROV123) or FA2612-0001). Provide either invoice_id or ref.',
						),
					),
				),
			);
		}

		if ($this->canWriteCustomerInvoices()) {
			$tools[] = array(
				'name' => 'manage_customer_invoice_line',
				'description' => 'Add, update, or delete a line item on an existing DRAFT customer invoice (status 0 only). For "update", omit any field you do not want to change and its existing value will be preserved.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'invoice_id' => array(
							'type' => 'integer',
							'description' => 'Dolibarr customer invoice ID (rowid) of the draft customer invoice.',
						),
						'action' => array(
							'type' => 'string',
							'enum' => array('add', 'update', 'delete'),
							'description' => 'Operation to perform on the draft customer invoice line.',
						),
						'line_id' => array(
							'type' => 'integer',
							'description' => 'Customer invoice line ID (rowid from facturedet). Required for "update" and "delete".',
						),
						'description' => array(
							'type' => 'string',
							'description' => 'Line item description. Required for "add"; optional for "update" (preserves existing if omitted).',
						),
						'qty' => array(
							'type' => 'number',
							'description' => 'Line quantity. Required for "add"; optional for "update" (preserves existing if omitted).',
						),
						'pu_ht' => array(
							'type' => 'number',
							'description' => 'B2B tax-exclusive unit price (HT). Required for "add"; optional for "update" (preserves existing if omitted).',
						),
						'tva_tx' => array(
							'type' => 'number',
							'description' => 'VAT rate percentage (e.g. 25.5, 14, 10, 0). Required for "add"; optional for "update" (preserves existing if omitted).',
						),
						'product_type' => array(
							'type' => 'integer',
							'description' => 'Optional line type: 0 = product (default on add), 1 = service. Preserves existing value on update if omitted.',
						),
					),
					'required' => array('invoice_id', 'action'),
				),
			);
		}

		if ($this->canValidateCustomerInvoices()) {
			$tools[] = array(
				'name' => 'validate_customer_invoice',
				'description' => 'Validate (approve) a DRAFT customer invoice in Dolibarr. Call this ONLY when the user explicitly asks to validate or approve the customer invoice — never automatically after creating a draft.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'invoice_id' => array(
							'type' => 'integer',
							'description' => 'Dolibarr customer invoice ID (rowid) of the draft customer invoice to validate.',
						),
					),
					'required' => array('invoice_id'),
				),
			);
		}

		if ($this->canWriteProposals()) {
			$tools[] = array(
				'name' => 'create_proposal',
				'description' => 'Create a Draft customer commercial proposal (quote) in Dolibarr using the native Propal class.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'socid' => array(
							'type' => 'integer',
							'description' => 'Existing Dolibarr third party ID (socid) of the customer.',
						),
						'ref_client' => array(
							'type' => 'string',
							'description' => 'Optional customer reference.',
						),
						'date' => array(
							'type' => 'string',
							'description' => 'Optional proposal date in YYYY-MM-DD format (defaults to today).',
						),
						'validity_days' => array(
							'type' => 'integer',
							'description' => 'Optional proposal validity duration in days (default: 30).',
						),
						'fin_validite' => array(
							'type' => 'string',
							'description' => 'Optional explicit proposal validity end date in YYYY-MM-DD format (overrides validity_days if provided).',
						),
						'note_public' => array(
							'type' => 'string',
							'description' => 'Optional public note displayed on the proposal.',
						),
						'note_private' => array(
							'type' => 'string',
							'description' => 'Optional private/internal note on the proposal.',
						),
						'lines' => array(
							'type' => 'array',
							'description' => 'List of proposal line items. Provide pu_ht (tax-exclusive unit price) or pu_ttc (tax-inclusive unit price, automatically converted to 6-decimal HT).',
							'items' => array(
								'type' => 'object',
								'properties' => array(
									'description' => array(
										'type' => 'string',
										'description' => 'Line item description (falls back to product label if product_id is provided).',
									),
									'qty' => array(
										'type' => 'number',
										'description' => 'Quantity (e.g. 1).',
									),
									'pu_ht' => array(
										'type' => 'number',
										'description' => 'Tax-exclusive unit price (HT).',
									),
									'pu_ttc' => array(
										'type' => 'number',
										'description' => 'Tax-inclusive unit price (TTC); converted to 6-decimal HT using tva_tx.',
									),
									'tva_tx' => array(
										'type' => 'number',
										'description' => 'VAT rate percentage (e.g. 25.5, 14, 10, 0).',
									),
									'product_type' => array(
										'type' => 'integer',
										'description' => 'Optional line type: 0 = product (default), 1 = service (auto-detected from product if product_id is provided).',
									),
									'product_id' => array(
										'type' => 'integer',
										'description' => 'Optional Dolibarr product or service ID from search_products.',
									),
								),
								'required' => array('description', 'qty', 'tva_tx'),
							),
						),
					),
					'required' => array('socid', 'lines'),
				),
			);
		}

		if ($this->canReadProposals()) {
			$tools[] = array(
				'name' => 'get_proposal',
				'description' => 'Fetch a single commercial proposal (quote) by proposal_id or ref, returning header details (status, totals, dates) and all proposal lines with their line_ids.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'proposal_id' => array(
							'type' => 'integer',
							'description' => 'Optional Dolibarr proposal ID (rowid). Provide either proposal_id or ref.',
						),
						'ref' => array(
							'type' => 'string',
							'description' => 'Optional Dolibarr proposal reference (e.g. (PROV123) or PR2612-0001). Provide either proposal_id or ref.',
						),
					),
				),
			);
		}

		if ($this->canWriteProposals()) {
			$tools[] = array(
				'name' => 'manage_proposal_line',
				'description' => 'Add, update, or delete a line item on an existing DRAFT commercial proposal (status 0 only). For "update", omit any field you do not want to change and its existing value will be preserved.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'proposal_id' => array(
							'type' => 'integer',
							'description' => 'Dolibarr commercial proposal ID (rowid) of the draft proposal.',
						),
						'action' => array(
							'type' => 'string',
							'enum' => array('add', 'update', 'delete'),
							'description' => 'Operation to perform on the draft proposal line.',
						),
						'line_id' => array(
							'type' => 'integer',
							'description' => 'Proposal line ID (rowid from propaldet). Required for "update" and "delete".',
						),
						'description' => array(
							'type' => 'string',
							'description' => 'Line item description. Required for "add"; optional for "update" (preserves existing if omitted).',
						),
						'qty' => array(
							'type' => 'number',
							'description' => 'Line quantity. Required for "add"; optional for "update" (preserves existing if omitted).',
						),
						'pu_ht' => array(
							'type' => 'number',
							'description' => 'Tax-exclusive unit price (HT). Required for "add"; optional for "update" (preserves existing if omitted).',
						),
						'tva_tx' => array(
							'type' => 'number',
							'description' => 'VAT rate percentage (e.g. 25.5, 14, 10, 0). Required for "add"; optional for "update" (preserves existing if omitted).',
						),
						'product_type' => array(
							'type' => 'integer',
							'description' => 'Optional line type: 0 = product (default on add), 1 = service. Preserves existing value on update if omitted.',
						),
					),
					'required' => array('proposal_id', 'action'),
				),
			);
		}

		if ($this->canValidateProposals()) {
			$tools[] = array(
				'name' => 'validate_proposal',
				'description' => 'Validate (approve) a DRAFT commercial proposal in Dolibarr. Call this ONLY when the user explicitly asks to validate or approve the proposal — never automatically after creating a draft.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'proposal_id' => array(
							'type' => 'integer',
							'description' => 'Dolibarr commercial proposal ID (rowid) of the draft proposal to validate.',
						),
					),
					'required' => array('proposal_id'),
				),
			);
		}

		if ($this->canReopenAnyDocument()) {
			$tools[] = array(
				'name' => 'reopen_to_draft',
				'description' => 'Revert a VALIDATED (unpaid, unbooked) supplier invoice, customer invoice, or commercial proposal back to DRAFT status (status 0). Call this ONLY when the user explicitly asks to reopen/revert a validated document to draft or explicitly gives permission to edit a validated document.',
				'parameters' => array(
					'type' => 'object',
					'properties' => array(
						'element' => array(
							'type' => 'string',
							'enum' => array('supplier_invoice', 'customer_invoice', 'proposal'),
							'description' => 'Type of validated document to revert to draft.',
						),
						'id' => array(
							'type' => 'integer',
							'description' => 'Dolibarr record ID (rowid) of the validated document.',
						),
					),
					'required' => array('element', 'id'),
				),
			);
		}

		return $tools;
	}

	/**
	 * Execute a named ERP tool with the given arguments and optional uploaded files from the current chat turn.
	 *
	 * @param string                           $name          Tool name
	 * @param array<string, mixed>             $args          Decoded tool arguments
	 * @param array<int, array<string, mixed>> $uploadedFiles Uploaded files from the current turn
	 * @return array<string, mixed>
	 */
	public function executeTool(string $name, array $args, array $uploadedFiles = array()): array
	{
		$toolName = trim($name);

		try {
			switch ($toolName) {
				case 'search_thirdparty':
					return $this->searchThirdparty($args);

				case 'lookup_company_registry':
					return $this->lookupCompanyRegistry($args);

				case 'lookup_company_contacts':
					return $this->lookupCompanyContacts($args);

				case 'create_thirdparty':
					return $this->createThirdparty($args);

				case 'update_thirdparty':
					return $this->updateThirdparty($args);

				case 'create_supplier_invoice':
					return $this->createSupplierInvoice($args, $uploadedFiles);

				case 'search_products':
					return $this->searchProducts($args);

				case 'search_invoices':
					return $this->searchInvoices($args);

				case 'create_proposal':
					return $this->createProposal($args);

				case 'create_customer_invoice':
					return $this->createCustomerInvoice($args);

				case 'search_accounting_accounts':
					return $this->searchAccountingAccounts($args);

				case 'bind_supplier_invoice_accounts':
					return $this->bindSupplierInvoiceAccounts($args);

				case 'get_supplier_invoice':
					return $this->getSupplierInvoice($args);

				case 'manage_supplier_invoice_line':
					return $this->manageSupplierInvoiceLine($args);

				case 'validate_supplier_invoice':
					return $this->validateSupplierInvoice($args);

				case 'get_customer_invoice':
					return $this->getCustomerInvoice($args);

				case 'manage_customer_invoice_line':
					return $this->manageCustomerInvoiceLine($args);

				case 'validate_customer_invoice':
					return $this->validateCustomerInvoice($args);

				case 'get_proposal':
					return $this->getProposal($args);

				case 'manage_proposal_line':
					return $this->manageProposalLine($args);

				case 'validate_proposal':
					return $this->validateProposal($args);

				case 'reopen_to_draft':
					return $this->reopenToDraft($args);

				default:
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorUnknownTool', $toolName),
					);
			}
		} catch (\Throwable $e) {
			dol_syslog('DoliMate AITools::executeTool('.$toolName.') error: '.$e->getMessage(), LOG_ERR);
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorUnexpected', $toolName),
			);
		}
	}

	/**
	 * Tool 1: Search existing third parties by name, alias, business ID (idprof1/siren), or VAT number.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function searchThirdparty(array $args): array
	{
		if (!isModEnabled('societe')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'societe'),
			);
		}

		if (!$this->user->hasRight('societe', 'lire')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionThirdpartyRead'),
			);
		}

		$query = trim((string) ($args['query'] ?? ''));
		if ($query === '') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'query'),
			);
		}

		$type = strtolower(trim((string) ($args['type'] ?? 'all')));
		$escapedLike = $this->escapeForLike($query);

		$whereConditions = array(
			"s.nom LIKE '%".$escapedLike."%'",
			"s.name_alias LIKE '%".$escapedLike."%'",
			"s.siren LIKE '%".$escapedLike."%'",
			"s.tva_intra LIKE '%".$escapedLike."%'",
		);

		// Also match normalized tax/business IDs (e.g. Finnish Y-tunnus 1234567-8 vs VAT FI12345678)
		$digitsOnly = preg_replace('/\D+/', '', $query);
		if (is_string($digitsOnly) && strlen($digitsOnly) >= 5) {
			$escapedDigits = $this->escapeForLike($digitsOnly);
			$whereConditions[] = "REPLACE(REPLACE(s.siren, '-', ''), ' ', '') LIKE '%".$escapedDigits."%'";
			$whereConditions[] = "REPLACE(REPLACE(s.tva_intra, '-', ''), ' ', '') LIKE '%".$escapedDigits."%'";
		}

		$sql = 'SELECT s.rowid';
		$sql .= ' FROM '.$this->db->prefix().'societe AS s';
		if (!$this->user->hasRight('societe', 'client', 'voir') && empty($this->user->socid)) {
			$sql .= ' INNER JOIN '.$this->db->prefix().'societe_commerciaux AS sc ON s.rowid = sc.fk_soc AND sc.fk_user = '.((int) $this->user->id);
		}
		$sql .= ' WHERE s.entity IN ('.getEntity('societe').')';
		if (!empty($this->user->socid)) {
			$sql .= ' AND s.rowid = '.((int) $this->user->socid);
		}
		$sql .= ' AND ('.implode(' OR ', $whereConditions).')';

		if ($type === 'supplier') {
			$sql .= ' AND s.fournisseur = 1';
		} elseif ($type === 'customer') {
			$sql .= ' AND s.client IN (1, 2, 3)';
		}

		$sql .= ' ORDER BY s.status DESC, s.nom ASC';
		$sql .= $this->db->plimit(self::SEARCH_LIMIT);

		$resql = $this->db->query($sql);
		if (!$resql) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorDbQuery', (string) $this->db->lasterror()),
			);
		}

		$results = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$soc = new Societe($this->db);
			if ($soc->fetch((int) $obj->rowid) > 0) {
				$results[] = array(
					'id' => (int) $soc->id,
					'name' => (string) $soc->name,
					'idprof1' => (string) $soc->idprof1,
					'tva_intra' => (string) $soc->tva_intra,
					'address' => (string) $soc->address,
					'zip' => (string) $soc->zip,
					'town' => (string) $soc->town,
					'phone' => (string) $soc->phone,
					'email' => (string) $soc->email,
					'url' => (string) $soc->url,
					'code_client' => (string) $soc->code_client,
					'code_fournisseur' => (string) $soc->code_fournisseur,
					'client' => (int) $soc->client,
					'fournisseur' => (int) $soc->fournisseur,
					'card_url' => (string) dol_buildpath('/societe/card.php?socid='.(int) $soc->id, 1),
				);
			}
		}
		$this->db->free($resql);

		return array(
			'success' => true,
			'count' => count($results),
			'thirdparties' => $results,
		);
	}

	/**
	 * Tool 1b: Look up official company details from external public registries (Finland YTJ / EU VIES).
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function lookupCompanyRegistry(array $args): array
	{
		if (!isModEnabled('societe')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'societe'),
			);
		}

		if (!$this->user->hasRight('societe', 'lire')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionThirdpartyRead'),
			);
		}

		$query = trim((string) ($args['query'] ?? ''));
		if ($query === '') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'query'),
			);
		}

		$registry = strtolower(trim((string) ($args['registry'] ?? CompanyRegistryService::REGISTRY_AUTO)));
		if ($registry === '') {
			$registry = CompanyRegistryService::REGISTRY_AUTO;
		}
		if (!in_array($registry, array(CompanyRegistryService::REGISTRY_AUTO, CompanyRegistryService::REGISTRY_FI_YTJ, CompanyRegistryService::REGISTRY_EU_VIES), true)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorInvalidParam', 'registry'),
			);
		}

		$location = trim((string) ($args['location'] ?? ''));

		$homeCountryCode = !empty($GLOBALS['mysoc']->country_code)
			? (string) $GLOBALS['mysoc']->country_code
			: '';

		$registryService = new CompanyRegistryService($this->langs, $this->aiService, $this->db);
		return $registryService->lookup($query, $registry, $homeCountryCode, AbstractCompanyRegistryAdapter::DEFAULT_SEARCH_LIMIT, $location);
	}

	/**
	 * Tool 1c: Look up verified publicly listed company contact details (email, phone, website)
	 * using Gemini Google Search Grounding.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function lookupCompanyContacts(array $args): array
	{
		if (!isModEnabled('societe')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'societe'),
			);
		}

		if (!$this->user->hasRight('societe', 'lire')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionThirdpartyRead'),
			);
		}

		$companyName = trim((string) ($args['company_name'] ?? ''));
		if ($companyName === '') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'company_name'),
			);
		}

		$town = trim((string) ($args['town'] ?? ''));
		$countryCode = strtoupper(trim((string) ($args['country_code'] ?? '')));
		$businessId = trim((string) ($args['business_id'] ?? ''));

		$registryService = new CompanyRegistryService($this->langs, $this->aiService, $this->db);
		return $registryService->lookupPublicContacts($companyName, $town, $countryCode, $businessId);
	}

	/**
	 * Tool 2: Create a new third party using Dolibarr's native Societe class.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function createThirdparty(array $args): array
	{
		if (!isModEnabled('societe')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'societe'),
			);
		}

		if (!$this->user->hasRight('societe', 'creer')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionThirdpartyCreate'),
			);
		}

		$name = trim((string) ($args['name'] ?? ''));
		if ($name === '') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'name'),
			);
		}

		$hasClientArg = array_key_exists('client', $args);
		$hasFournArg = array_key_exists('fournisseur', $args);

		$client = $hasClientArg ? max(0, min(3, (int) $args['client'])) : 0;
		$fournisseur = $hasFournArg ? (((int) $args['fournisseur']) > 0 ? 1 : 0) : ($hasClientArg ? 0 : 1);

		$soc = new Societe($this->db);
		$soc->name = $name;
		$soc->client = $client;
		$soc->fournisseur = $fournisseur;
		$soc->tva_assuj = 1;
		$soc->status = 1;

		if ($client > 0) {
			$soc->code_client = -1;
		}
		if ($fournisseur > 0) {
			$soc->code_fournisseur = -1;
		}

		$soc->idprof1 = trim((string) ($args['idprof1'] ?? ''));
		$soc->tva_intra = trim((string) ($args['tva_intra'] ?? ''));
		$soc->address = trim((string) ($args['address'] ?? ''));
		$soc->zip = trim((string) ($args['zip'] ?? ''));
		$soc->town = trim((string) ($args['town'] ?? ''));
		$soc->email = trim((string) ($args['email'] ?? ''));
		$soc->url = trim((string) ($args['url'] ?? ''));

		// Truncate phone number to max 20 characters
		$phone = trim((string) ($args['phone'] ?? ''));
		if ($phone !== '') {
			$phone = function_exists('mb_substr')
				? mb_substr($phone, 0, self::MAX_PHONE_LENGTH, 'UTF-8')
				: substr($phone, 0, self::MAX_PHONE_LENGTH);
		}
		$soc->phone = $phone;

		// Resolve country ID from ISO code or default to company's country
		$countryCode = strtoupper(trim((string) ($args['country_code'] ?? '')));
		if ($countryCode !== '') {
			$countryId = $this->findCountryIdByCode($countryCode);
			if ($countryId > 0) {
				$soc->country_id = $countryId;
			}
		} elseif (!empty($GLOBALS['mysoc']->country_id)) {
			$soc->country_id = (int) $GLOBALS['mysoc']->country_id;
		}

		$socId = (int) $soc->create($this->user);
		if ($socId <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorThirdpartyCreateFailed', $this->extractObjectError($soc)),
			);
		}

		$soc->fetch($socId);

		return array(
			'success' => true,
			'id' => (int) $soc->id,
			'name' => (string) $soc->name,
			'idprof1' => (string) $soc->idprof1,
			'tva_intra' => (string) $soc->tva_intra,
			'address' => (string) $soc->address,
			'zip' => (string) $soc->zip,
			'town' => (string) $soc->town,
			'country_code' => (string) $soc->country_code,
			'phone' => (string) $soc->phone,
			'email' => (string) $soc->email,
			'website' => (string) $soc->url,
			'code_client' => (string) $soc->code_client,
			'code_fournisseur' => (string) $soc->code_fournisseur,
			'client' => (int) $soc->client,
			'fournisseur' => (int) $soc->fournisseur,
			'url' => $this->buildCardUrl('/societe/card.php', array('socid' => (int) $soc->id)),
		);
	}

	/**
	 * Tool 2b: Update an existing third party using Dolibarr's native Societe class.
	 * Updates only explicitly provided (non-null) fields and preserves all other values.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function updateThirdparty(array $args): array
	{
		if (!isModEnabled('societe')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'societe'),
			);
		}

		if (!$this->canWriteThirdparties()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionThirdpartyEdit'),
			);
		}

		$thirdpartyId = isset($args['thirdparty_id']) && is_numeric($args['thirdparty_id'])
			? (int) $args['thirdparty_id']
			: 0;
		if ($thirdpartyId <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'thirdparty_id'),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== $thirdpartyId) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionThirdpartyEdit'),
			);
		}

		$soc = new Societe($this->db);
		if ($soc->fetch($thirdpartyId) <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorThirdpartyNotFound', (string) $thirdpartyId),
			);
		}

		if (!empty($soc->entity)) {
			$allowedEntities = array_map('intval', explode(',', (string) getEntity('societe')));
			if (!in_array((int) $soc->entity, $allowedEntities, true)) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorThirdpartyNotFound', (string) $thirdpartyId),
				);
			}
		}

		if (!$this->user->hasRight('societe', 'client', 'voir') && empty($this->user->socid)) {
			$sqlSalesRep = 'SELECT fk_soc FROM '.$this->db->prefix().'societe_commerciaux'
				.' WHERE fk_soc = '.((int) $thirdpartyId)
				.' AND fk_user = '.((int) $this->user->id)
				.$this->db->plimit(1);
			$resSalesRep = $this->db->query($sqlSalesRep);
			if (!$resSalesRep) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorDbQuery', (string) $this->db->lasterror()),
				);
			}
			$hasSalesRepAccess = ($this->db->num_rows($resSalesRep) > 0);
			$this->db->free($resSalesRep);
			if (!$hasSalesRepAccess) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorNoPermissionThirdpartyEdit'),
				);
			}
		}

		$updatedFields = array();
		$notesToUpdate = array();

		if (array_key_exists('name', $args) && $args['name'] !== null) {
			if (!is_scalar($args['name'])) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidParam', 'name'),
				);
			}
			$name = trim((string) $args['name']);
			if ($name === '') {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidParam', 'name'),
				);
			}
			$soc->name = $name;
			$updatedFields[] = 'name';
		}

		$directStringFields = array(
			'name_alias',
			'address',
			'zip',
			'town',
			'idprof1',
			'tva_intra',
			'email',
			'url',
		);
		foreach ($directStringFields as $field) {
			if (array_key_exists($field, $args) && $args[$field] !== null) {
				if (!is_scalar($args[$field])) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorInvalidParam', $field),
					);
				}
				$soc->$field = trim((string) $args[$field]);
				$updatedFields[] = $field;
			}
		}

		if (array_key_exists('phone', $args) && $args['phone'] !== null) {
			if (!is_scalar($args['phone'])) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidParam', 'phone'),
				);
			}
			$phone = trim((string) $args['phone']);
			if ($phone !== '') {
				$phone = function_exists('mb_substr')
					? mb_substr($phone, 0, self::MAX_PHONE_LENGTH, 'UTF-8')
					: substr($phone, 0, self::MAX_PHONE_LENGTH);
			}
			$soc->phone = $phone;
			$updatedFields[] = 'phone';
		}

		if (array_key_exists('country_code', $args) && $args['country_code'] !== null) {
			if (!is_scalar($args['country_code'])) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidParam', 'country_code'),
				);
			}
			$countryCode = strtoupper(trim((string) $args['country_code']));
			$countryId = ($countryCode !== '') ? $this->findCountryIdByCode($countryCode) : 0;
			if ($countryId <= 0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidParam', 'country_code'),
				);
			}
			$soc->country_id = $countryId;
			$soc->country_code = $countryCode;
			$updatedFields[] = 'country_code';
		}

		if (array_key_exists('note_private', $args) && $args['note_private'] !== null) {
			if (!is_scalar($args['note_private'])) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidParam', 'note_private'),
				);
			}
			$notePrivate = trim(str_replace(array("\r\n", "\r"), "\n", (string) $args['note_private']));
			$soc->note_private = $notePrivate;
			$notesToUpdate['_private'] = $notePrivate;
			$updatedFields[] = 'note_private';
		}

		if (array_key_exists('note_public', $args) && $args['note_public'] !== null) {
			if (!is_scalar($args['note_public'])) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidParam', 'note_public'),
				);
			}
			$notePublic = trim(str_replace(array("\r\n", "\r"), "\n", (string) $args['note_public']));
			$soc->note_public = $notePublic;
			$notesToUpdate['_public'] = $notePublic;
			$updatedFields[] = 'note_public';
		}

		if (empty($updatedFields)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorThirdpartyNoFieldsToUpdate'),
			);
		}

		$this->db->begin();

		$updateRes = (int) $soc->update($thirdpartyId, $this->user);
		if ($updateRes <= 0) {
			$this->db->rollback();
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorThirdpartyUpdateFailed', $this->extractObjectError($soc)),
			);
		}

		// Persist private/public notes explicitly since Societe::update() does not always write note columns
		if (!empty($notesToUpdate) && method_exists($soc, 'update_note')) {
			foreach ($notesToUpdate as $noteSuffix => $noteValue) {
				$noteRes = (int) $soc->update_note($noteValue, $noteSuffix);
				if ($noteRes < 0) {
					$this->db->rollback();
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorThirdpartyUpdateFailed', $this->extractObjectError($soc)),
					);
				}
			}
		}

		$this->db->commit();

		$soc->fetch($thirdpartyId);

		return array(
			'success' => true,
			'id' => (int) $soc->id,
			'name' => (string) $soc->name,
			'name_alias' => (string) $soc->name_alias,
			'idprof1' => (string) $soc->idprof1,
			'tva_intra' => (string) $soc->tva_intra,
			'address' => (string) $soc->address,
			'zip' => (string) $soc->zip,
			'town' => (string) $soc->town,
			'country_code' => (string) $soc->country_code,
			'email' => (string) $soc->email,
			'phone' => (string) $soc->phone,
			'url' => (string) $soc->url,
			'note_private' => (string) $soc->note_private,
			'note_public' => (string) $soc->note_public,
			'updated_fields' => $updatedFields,
			'url_card' => $this->buildCardUrl('/societe/card.php', array('socid' => (int) $soc->id)),
		);
	}

	/**
	 * Tool 3: Create a Draft supplier invoice using FactureFournisseur, with exact HT conversion
	 * from tax-inclusive receipt prices and permanent attachment of uploaded receipt file(s).
	 *
	 * @param array<string, mixed>             $args          Tool arguments
	 * @param array<int, array<string, mixed>> $uploadedFiles Uploaded files from the current chat turn
	 * @return array<string, mixed>
	 */
	private function createSupplierInvoice(array $args, array $uploadedFiles = array()): array
	{
		if (!isModEnabled('fournisseur') && !isModEnabled('supplier_invoice')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'fournisseur'),
			);
		}

		if (!$this->canWriteSupplierInvoices()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionSupplierInvoiceCreate'),
			);
		}

		$socid = isset($args['socid']) && is_numeric($args['socid']) ? (int) $args['socid'] : 0;
		if ($socid <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'socid'),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== $socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionSupplierInvoiceCreate'),
			);
		}

		$supplier = new Societe($this->db);
		if ($supplier->fetch($socid) <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorThirdpartyNotFound', (string) $socid),
			);
		}

		$refSupplier = trim((string) ($args['ref_supplier'] ?? ''));
		if ($refSupplier === '') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'ref_supplier'),
			);
		}

		$label = trim((string) ($args['label'] ?? ''));
		if ($label === '') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'label'),
			);
		}

		$dateRaw = trim((string) ($args['date'] ?? ''));
		$dateTs = $this->parseDateToTimestamp($dateRaw);
		if ($dateTs === null) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorInvalidDate', 'date'),
			);
		}

		$dueDateRaw = trim((string) ($args['date_lim_reglement'] ?? ''));
		$dueDateTs = null;
		if ($dueDateRaw !== '') {
			$dueDateTs = $this->parseDateToTimestamp($dueDateRaw);
			if ($dueDateTs === null) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidDate', 'date_lim_reglement'),
				);
			}
		}

		$notePrivate = trim(str_replace(array("\r\n", "\r"), "\n", (string) ($args['note_private'] ?? '')));

		$rawLines = $args['lines'] ?? null;
		if (!is_array($rawLines) || empty($rawLines)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'lines'),
			);
		}

		// Pre-validate and convert all lines before opening DB transaction
		$preparedLines = array();
		foreach (array_values($rawLines) as $idx => $line) {
			$lineIndex = (string) ($idx + 1);
			if (!is_array($line)) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidLine', $lineIndex, 'line must be an object'),
				);
			}

			$desc = trim((string) ($line['description'] ?? ''));
			if ($desc === '') {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidLine', $lineIndex, $this->translate('DolimateToolErrorMissingParam', 'description')),
				);
			}

			$qty = $this->parseNumeric($line['qty'] ?? null);
			if ($qty === null || $qty == 0.0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidLine', $lineIndex, $this->translate('DolimateToolErrorMissingParam', 'qty')),
				);
			}

			$vatRate = $this->parseNumeric($line['vat_rate'] ?? null);
			if ($vatRate === null || $vatRate < 0.0 || $vatRate > 100.0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidLine', $lineIndex, $this->translate('DolimateToolErrorInvalidVatRate')),
				);
			}

			$puTtc = $this->parseNumeric($line['pu_ttc'] ?? null);
			$puHtRaw = $this->parseNumeric($line['pu_ht'] ?? null);

			if ($puTtc !== null) {
				// Convert tax-inclusive receipt unit price to 6-decimal tax-exclusive unit price
				$puHt = round($puTtc / (1.0 + ($vatRate / 100.0)), 6);
			} elseif ($puHtRaw !== null) {
				$puHt = round($puHtRaw, 6);
			} else {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidLine', $lineIndex, $this->translate('DolimateToolErrorMissingParam', 'pu_ttc')),
				);
			}

			$productType = (isset($line['type']) && (int) $line['type'] === 1) ? 1 : 0;

			$preparedLines[] = array(
				'description' => $desc,
				'qty' => $qty,
				'vat_rate' => $vatRate,
				'pu_ht' => $puHt,
				'type' => $productType,
			);
		}

		// Create draft invoice and lines atomically
		$this->db->begin();

		$invoice = new FactureFournisseur($this->db);
		$invoice->socid = $socid;
		$invoice->ref_supplier = $refSupplier;
		$invoice->label = $label;
		$invoice->type = FactureFournisseur::TYPE_STANDARD;
		$invoice->date = $dateTs;
		if ($dueDateTs !== null) {
			$invoice->date_echeance = $dueDateTs;
		}
		if ($notePrivate !== '') {
			$invoice->note_private = $notePrivate;
		}
		$tagAiRecord = getDolGlobalInt('DOLIMATE_TAG_AI_RECORDS', 1) > 0;
		if ($tagAiRecord) {
			$invoice->array_options['options_dolimate_ai'] = 1;
		}

		$invoiceId = (int) $invoice->create($this->user);
		if ($invoiceId <= 0) {
			$this->db->rollback();
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorSupplierInvoiceCreateFailed', $this->extractObjectError($invoice)),
			);
		}

		if ($tagAiRecord && !$this->ensureAiExtraFieldPersisted($invoice)) {
			$this->db->rollback();
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorExtraFieldSaveFailed', $this->extractObjectError($invoice)),
			);
		}

		foreach ($preparedLines as $lineData) {
			$lineResult = $invoice->addline(
				$lineData['description'],
				$lineData['pu_ht'],
				$lineData['vat_rate'],
				0.0,
				0.0,
				$lineData['qty'],
				0,
				0.0,
				'',
				'',
				0,
				0,
				'HT',
				$lineData['type']
			);

			if ((int) $lineResult <= 0) {
				$this->db->rollback();
				return array(
					'success' => false,
					'error' => $this->translate(
						'DolimateToolErrorSupplierInvoiceLineFailed',
						$lineData['description'],
						$this->extractObjectError($invoice)
					),
				);
			}
		}

		$this->db->commit();

		// Reload invoice to get finalized draft ref and computed totals
		$invoice->fetch($invoiceId);
		if (empty($invoice->lines) && method_exists($invoice, 'fetch_lines')) {
			$invoice->fetch_lines();
		}

		// Permanently attach uploaded receipt file(s) from the current turn
		$attachmentResult = $this->attachFilesToSupplierInvoice($invoice, $uploadedFiles);

		$invoiceUrl = dol_buildpath('/fourn/facture/card.php?id='.(int) $invoice->id, 1);
		$currency = !empty($invoice->multicurrency_code)
			? (string) $invoice->multicurrency_code
			: (string) ($this->conf->currency ?? '');
		$dateOut = !empty($invoice->date)
			? (string) dol_print_date($invoice->date, 'day')
			: (string) dol_print_date($dateTs, 'day');
		$dueDateOut = !empty($invoice->date_echeance)
			? (string) dol_print_date($invoice->date_echeance, 'day')
			: ($dueDateTs !== null ? (string) dol_print_date($dueDateTs, 'day') : '');

		$linesOut = array();
		if (!empty($invoice->lines) && is_array($invoice->lines)) {
			foreach ($invoice->lines as $invLine) {
				$lineId = !empty($invLine->rowid) ? (int) $invLine->rowid : (!empty($invLine->id) ? (int) $invLine->id : 0);
				if ($lineId <= 0) {
					continue;
				}
				$lineDesc = !empty($invLine->description)
					? (string) $invLine->description
					: (!empty($invLine->desc) ? (string) $invLine->desc : (string) ($invLine->label ?? ''));
				$linesOut[] = array(
					'line_id' => $lineId,
					'description' => $lineDesc,
					'qty' => (float) ($invLine->qty ?? 0),
					'vat_rate' => (float) ($invLine->tva_tx ?? 0),
					'total_ht' => (float) ($invLine->total_ht ?? 0),
					'total_ttc' => (float) ($invLine->total_ttc ?? 0),
				);
			}
		}

		$response = array(
			'success' => true,
			'id' => (int) $invoice->id,
			'ref' => (string) $invoice->ref,
			'ref_supplier' => (string) $invoice->ref_supplier,
			'label' => (string) $invoice->label,
			'note_private' => (string) $invoice->note_private,
			'socid' => (int) $invoice->socid,
			'supplier_name' => (string) $supplier->name,
			'date' => $dateOut,
			'due_date' => $dueDateOut,
			'total_ht' => (float) $invoice->total_ht,
			'total_tva' => (float) $invoice->total_tva,
			'total_ttc' => (float) $invoice->total_ttc,
			'currency' => $currency,
			'status' => 'draft',
			'url' => $invoiceUrl,
			'lines' => $linesOut,
			'attachments_saved' => $attachmentResult['saved'],
			'attachment_warnings' => $attachmentResult['warnings'],
		);

		if ($this->canUseAccountingBinding()) {
			$response['accounting_next_step'] = 'REQUIRED: Call search_accounting_accounts (use empty query if needed to see active accounts) and suggest the matching account_number + label for each line in your reply, asking the user to confirm before binding.';
		}

		return $response;
	}

	/**
	 * Tool 4: Search products and services by reference (ref) or label.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function searchProducts(array $args): array
	{
		if (!isModEnabled('product') && !isModEnabled('service')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'product'),
			);
		}

		$canReadProduct = isModEnabled('product') && $this->user->hasRight('produit', 'lire');
		$canReadService = isModEnabled('service') && $this->user->hasRight('service', 'lire');
		if (!$canReadProduct && !$canReadService) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionProductRead'),
			);
		}

		$query = trim((string) ($args['query'] ?? ''));
		if ($query === '') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'query'),
			);
		}

		$escapedLike = $this->escapeForLike($query);

		$sql = 'SELECT p.rowid';
		$sql .= ' FROM '.$this->db->prefix().'product AS p';
		$sql .= ' WHERE p.entity IN ('.getEntity('product').')';
		$sql .= " AND (p.ref LIKE '%".$escapedLike."%' OR p.label LIKE '%".$escapedLike."%')";
		if ($canReadProduct && !$canReadService) {
			$sql .= ' AND p.fk_product_type = 0';
		} elseif (!$canReadProduct && $canReadService) {
			$sql .= ' AND p.fk_product_type = 1';
		}
		$sql .= ' ORDER BY p.tosell DESC, p.ref ASC';
		$sql .= $this->db->plimit(self::PRODUCT_SEARCH_LIMIT);

		$resql = $this->db->query($sql);
		if (!$resql) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorDbQuery', (string) $this->db->lasterror()),
			);
		}

		$results = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$product = new Product($this->db);
			if ($product->fetch((int) $obj->rowid) > 0) {
				if (isModEnabled('stock') && (int) $product->type === 0 && method_exists($product, 'load_stock')) {
					$product->load_stock('nobatch');
				}
				$results[] = array(
					'id' => (int) $product->id,
					'ref' => (string) $product->ref,
					'label' => (string) $product->label,
					'type' => (int) $product->type,
					'price' => (float) $product->price,
					'price_ttc' => (float) $product->price_ttc,
					'tva_tx' => (float) $product->tva_tx,
					'stock_reel' => is_numeric($product->stock_reel) ? (float) $product->stock_reel : 0.0,
					'url' => $this->buildCardUrl('/product/card.php', array('id' => (int) $product->id)),
				);
			}
		}
		$this->db->free($resql);

		return array(
			'success' => true,
			'count' => count($results),
			'products' => $results,
		);
	}

	/**
	 * Tool 5: Search customer invoices (Facture) or supplier invoices (FactureFournisseur).
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function searchInvoices(array $args): array
	{
		$type = strtolower(trim((string) ($args['type'] ?? '')));
		if ($type !== 'customer' && $type !== 'supplier') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorInvalidParam', 'type'),
			);
		}

		$status = strtolower(trim((string) ($args['status'] ?? 'all')));
		if ($status === '') {
			$status = 'all';
		}
		if (!in_array($status, array('all', 'draft', 'unpaid', 'paid'), true)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorInvalidParam', 'status'),
			);
		}

		$limit = self::INVOICE_SEARCH_DEFAULT_LIMIT;
		if (isset($args['limit']) && is_numeric($args['limit'])) {
			$limit = max(1, min(self::INVOICE_SEARCH_MAX_LIMIT, (int) $args['limit']));
		}

		$thirdpartyName = trim((string) ($args['thirdparty_name'] ?? ''));

		if ($type === 'customer') {
			if (!isModEnabled('facture') && !isModEnabled('invoice')) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorModuleDisabled', 'facture'),
				);
			}
			if (!$this->user->hasRight('facture', 'lire')) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorNoPermissionCustomerInvoiceRead'),
				);
			}
			$tableName = 'facture';
			$entityFilter = getEntity('invoice');
		} else {
			if (!isModEnabled('fournisseur') && !isModEnabled('supplier_invoice')) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorModuleDisabled', 'fournisseur'),
				);
			}
			$canReadSupplier = $this->user->hasRight('fournisseur', 'facture', 'lire')
				|| $this->user->hasRight('supplier_invoice', 'lire');
			if (!$canReadSupplier) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorNoPermissionSupplierInvoiceRead'),
				);
			}
			$tableName = 'facture_fourn';
			$entityFilter = getEntity('facture_fourn');
		}

		$sql = 'SELECT f.rowid, s.nom AS thirdparty_name';
		$sql .= ' FROM '.$this->db->prefix().$tableName.' AS f';
		$sql .= ' LEFT JOIN '.$this->db->prefix().'societe AS s ON f.fk_soc = s.rowid';
		if (!$this->user->hasRight('societe', 'client', 'voir') && empty($this->user->socid)) {
			$sql .= ' INNER JOIN '.$this->db->prefix().'societe_commerciaux AS sc ON f.fk_soc = sc.fk_soc AND sc.fk_user = '.((int) $this->user->id);
		}
		$sql .= ' WHERE f.entity IN ('.$entityFilter.')';
		if (!empty($this->user->socid)) {
			$sql .= ' AND f.fk_soc = '.((int) $this->user->socid);
		}

		if ($status === 'draft') {
			$sql .= ' AND f.fk_statut = 0';
		} elseif ($status === 'unpaid') {
			$sql .= ' AND f.fk_statut = 1 AND f.paye = 0';
		} elseif ($status === 'paid') {
			$sql .= ' AND f.paye = 1';
		}

		if ($thirdpartyName !== '') {
			$escapedSoc = $this->escapeForLike($thirdpartyName);
			$sql .= " AND (s.nom LIKE '%".$escapedSoc."%' OR s.name_alias LIKE '%".$escapedSoc."%')";
		}

		$sql .= ' ORDER BY f.datef DESC, f.rowid DESC';
		$sql .= $this->db->plimit($limit);

		$resql = $this->db->query($sql);
		if (!$resql) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorDbQuery', (string) $this->db->lasterror()),
			);
		}

		$results = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$invoice = ($type === 'customer')
				? new Facture($this->db)
				: new FactureFournisseur($this->db);

			if ($invoice->fetch((int) $obj->rowid) <= 0) {
				continue;
			}

			$tpName = trim((string) ($obj->thirdparty_name ?? ''));
			if ($tpName === '' && !empty($invoice->socid)) {
				$soc = new Societe($this->db);
				if ($soc->fetch((int) $invoice->socid) > 0) {
					$tpName = (string) $soc->name;
				}
			}

			$dateStr = !empty($invoice->date) ? (string) dol_print_date($invoice->date, 'day') : '';
			$dueTs = ($type === 'customer') ? ($invoice->date_lim_reglement ?? 0) : ($invoice->date_echeance ?? 0);
			$dueDateStr = !empty($dueTs) ? (string) dol_print_date($dueTs, 'day') : '';
			$statusLabel = trim(html_entity_decode(strip_tags((string) $invoice->getLibStatut(0)), ENT_QUOTES, 'UTF-8'));
			$url = ($type === 'customer')
				? $this->buildCardUrl('/compta/facture/card.php', array('id' => (int) $invoice->id))
				: $this->buildCardUrl('/fourn/facture/card.php', array('id' => (int) $invoice->id));
			$currency = !empty($invoice->multicurrency_code)
				? (string) $invoice->multicurrency_code
				: (string) ($this->conf->currency ?? '');

			$item = array(
				'id' => (int) $invoice->id,
				'ref' => (string) $invoice->ref,
				'thirdparty_name' => $tpName,
				'date' => $dateStr,
				'due_date' => $dueDateStr,
				'total_ttc' => (float) $invoice->total_ttc,
				'currency' => $currency,
				'status_label' => $statusLabel,
				'url' => $url,
			);
			if ($type === 'supplier') {
				$item['ref_supplier'] = (string) $invoice->ref_supplier;
			}

			$results[] = $item;
		}
		$this->db->free($resql);

		return array(
			'success' => true,
			'type' => $type,
			'status' => $status,
			'count' => count($results),
			'invoices' => $results,
		);
	}

	/**
	 * Tool 6: Create a Draft customer commercial proposal using Dolibarr's native Propal class.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function createProposal(array $args): array
	{
		if (!isModEnabled('propal')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'propal'),
			);
		}

		if (!$this->canWriteProposals()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionProposalCreate'),
			);
		}

		$socid = isset($args['socid']) && is_numeric($args['socid']) ? (int) $args['socid'] : 0;
		if ($socid <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'socid'),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== $socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionProposalCreate'),
			);
		}

		$customer = new Societe($this->db);
		if ($customer->fetch($socid) <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorThirdpartyNotFound', (string) $socid),
			);
		}

		$refClient = trim((string) ($args['ref_client'] ?? ''));

		$dateRaw = trim((string) ($args['date'] ?? ''));
		if ($dateRaw !== '') {
			$dateTs = $this->parseDateToTimestamp($dateRaw);
			if ($dateTs === null) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidDate', 'date'),
				);
			}
		} else {
			$todayIso = (string) dol_print_date(dol_now(), '%Y-%m-%d');
			$dateTs = $this->parseDateToTimestamp($todayIso) ?? dol_now();
		}

		$finValiditeRaw = trim((string) ($args['fin_validite'] ?? ''));
		$finValiditeTs = null;
		$validityDays = 30;
		if ($finValiditeRaw !== '') {
			$finValiditeTs = $this->parseDateToTimestamp($finValiditeRaw);
			if ($finValiditeTs === null) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidDate', 'fin_validite'),
				);
			}
			$validityDays = max(0, (int) round(($finValiditeTs - $dateTs) / 86400));
		} else {
			if (array_key_exists('validity_days', $args) && $args['validity_days'] !== null && $args['validity_days'] !== '') {
				if (!is_numeric($args['validity_days']) || (int) $args['validity_days'] < 0) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorInvalidParam', 'validity_days'),
					);
				}
				$validityDays = (int) $args['validity_days'];
			}
			$finValiditeTs = $dateTs + ($validityDays * 86400);
		}

		$notePublic = trim(str_replace(array("\r\n", "\r"), "\n", (string) ($args['note_public'] ?? '')));
		$notePrivate = trim(str_replace(array("\r\n", "\r"), "\n", (string) ($args['note_private'] ?? '')));

		$prepared = $this->prepareSalesLines($args['lines'] ?? null, 'DolimateToolErrorInvalidProposalLine');
		if (empty($prepared['success'])) {
			return $prepared;
		}
		$preparedLines = $prepared['lines'];

		$this->db->begin();

		$propal = new Propal($this->db);
		$propal->socid = $socid;
		$propal->date = $dateTs;
		$propal->duree_validite = $validityDays;
		$propal->fin_validite = $finValiditeTs;
		if ($refClient !== '') {
			$propal->ref_client = $refClient;
		}
		if ($notePublic !== '') {
			$propal->note_public = $notePublic;
		}
		if ($notePrivate !== '') {
			$propal->note_private = $notePrivate;
		}

		$propalId = (int) $propal->create($this->user);
		if ($propalId <= 0) {
			$this->db->rollback();
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalCreateFailed', $this->extractObjectError($propal)),
			);
		}

		// Explicitly persist fin_validite so default PROPALE_VALIDITY_DURATION does not override it
		if ($finValiditeTs !== null && method_exists($propal, 'set_echeance')) {
			$echeanceResult = $propal->set_echeance($this->user, $finValiditeTs);
			if ((int) $echeanceResult < 0) {
				$this->db->rollback();
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorProposalCreateFailed', $this->extractObjectError($propal)),
				);
			}
		}

		foreach ($preparedLines as $lineData) {
			$lineResult = $propal->addline(
				$lineData['desc'],
				$lineData['pu_ht'],
				$lineData['qty'],
				$lineData['vat_rate'],
				0.0,
				0.0,
				$lineData['product_id'],
				0.0,
				'HT',
				0.0,
				0,
				$lineData['type']
			);

			if ((int) $lineResult <= 0) {
				$this->db->rollback();
				return array(
					'success' => false,
					'error' => $this->translate(
						'DolimateToolErrorProposalLineFailed',
						$lineData['desc'],
						$this->extractObjectError($propal)
					),
				);
			}
		}

		$this->db->commit();

		$propal->fetch($propalId);
		if (empty($propal->lines) && method_exists($propal, 'fetch_lines')) {
			$propal->fetch_lines();
		}

		$propalUrl = $this->buildCardUrl('/comm/propal/card.php', array('id' => (int) $propal->id));
		$currency = !empty($propal->multicurrency_code)
			? (string) $propal->multicurrency_code
			: (string) ($this->conf->currency ?? '');
		$dateOut = !empty($propal->date)
			? (string) dol_print_date($propal->date, 'day')
			: (string) dol_print_date($dateTs, 'day');
		$finValiditeOut = !empty($propal->fin_validite)
			? (string) dol_print_date($propal->fin_validite, 'day')
			: ($finValiditeTs !== null ? (string) dol_print_date($finValiditeTs, 'day') : '');

		return array(
			'success' => true,
			'id' => (int) $propal->id,
			'ref' => (string) $propal->ref,
			'ref_client' => (string) ($propal->ref_client ?? ''),
			'socid' => (int) $propal->socid,
			'customer_name' => (string) $customer->name,
			'date' => $dateOut,
			'fin_validite' => $finValiditeOut,
			'total_ht' => (float) $propal->total_ht,
			'total_tva' => (float) $propal->total_tva,
			'total_ttc' => (float) $propal->total_ttc,
			'currency' => $currency,
			'status' => 'draft',
			'url' => $propalUrl,
			'lines' => $this->formatProposalLines($propal),
		);
	}

	/**
	 * Tool 7: Create a Draft customer invoice using Dolibarr's native Facture class.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function createCustomerInvoice(array $args): array
	{
		if (!isModEnabled('facture') && !isModEnabled('invoice')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'facture'),
			);
		}

		if (!$this->user->hasRight('facture', 'creer')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionCustomerInvoiceCreate'),
			);
		}

		$socid = isset($args['socid']) && is_numeric($args['socid']) ? (int) $args['socid'] : 0;
		if ($socid <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'socid'),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== $socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionCustomerInvoiceCreate'),
			);
		}

		$customer = new Societe($this->db);
		if ($customer->fetch($socid) <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorThirdpartyNotFound', (string) $socid),
			);
		}

		$dateRaw = trim((string) ($args['date'] ?? ''));
		$dateTs = $this->parseDateToTimestamp($dateRaw);
		if ($dateTs === null) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorInvalidDate', 'date'),
			);
		}

		$dueDateRaw = trim((string) ($args['date_lim_reglement'] ?? ''));
		$dueDateTs = null;
		if ($dueDateRaw !== '') {
			$dueDateTs = $this->parseDateToTimestamp($dueDateRaw);
			if ($dueDateTs === null) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidDate', 'date_lim_reglement'),
				);
			}
		}

		$notePublic = trim((string) ($args['note_public'] ?? ''));

		$prepared = $this->prepareSalesLines($args['lines'] ?? null, 'DolimateToolErrorInvalidLine');
		if (empty($prepared['success'])) {
			return $prepared;
		}
		$preparedLines = $prepared['lines'];

		$this->db->begin();

		$invoice = new Facture($this->db);
		$invoice->socid = $socid;
		$invoice->type = Facture::TYPE_STANDARD;
		$invoice->date = $dateTs;
		if ($dueDateTs !== null) {
			$invoice->date_lim_reglement = $dueDateTs;
		}
		if ($notePublic !== '') {
			$invoice->note_public = $notePublic;
		}
		$tagAiRecord = getDolGlobalInt('DOLIMATE_TAG_AI_RECORDS', 1) > 0;
		if ($tagAiRecord) {
			$invoice->array_options['options_dolimate_ai'] = 1;
		}

		$invoiceId = (int) $invoice->create($this->user, 0, $dueDateTs ?? 0);
		if ($invoiceId <= 0) {
			$this->db->rollback();
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorCustomerInvoiceCreateFailed', $this->extractObjectError($invoice)),
			);
		}

		if ($tagAiRecord && !$this->ensureAiExtraFieldPersisted($invoice)) {
			$this->db->rollback();
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorExtraFieldSaveFailed', $this->extractObjectError($invoice)),
			);
		}

		foreach ($preparedLines as $lineData) {
			$lineResult = $invoice->addline(
				$lineData['desc'],
				$lineData['pu_ht'],
				$lineData['qty'],
				$lineData['vat_rate'],
				0.0,
				0.0,
				$lineData['product_id'],
				0.0,
				'',
				'',
				0,
				0,
				'',
				'HT',
				0.0,
				$lineData['type']
			);

			if ((int) $lineResult <= 0) {
				$this->db->rollback();
				return array(
					'success' => false,
					'error' => $this->translate(
						'DolimateToolErrorCustomerInvoiceLineFailed',
						$lineData['desc'],
						$this->extractObjectError($invoice)
					),
				);
			}
		}

		$this->db->commit();

		$invoice->fetch($invoiceId);
		if (empty($invoice->lines) && method_exists($invoice, 'fetch_lines')) {
			$invoice->fetch_lines();
		}

		$invoiceUrl = $this->buildCardUrl('/compta/facture/card.php', array('id' => (int) $invoice->id));
		$currency = !empty($invoice->multicurrency_code)
			? (string) $invoice->multicurrency_code
			: (string) ($this->conf->currency ?? '');
		$dateOut = !empty($invoice->date)
			? (string) dol_print_date($invoice->date, 'day')
			: (string) dol_print_date($dateTs, 'day');
		$dueDateOut = !empty($invoice->date_lim_reglement)
			? (string) dol_print_date($invoice->date_lim_reglement, 'day')
			: ($dueDateTs !== null ? (string) dol_print_date($dueDateTs, 'day') : '');

		return array(
			'success' => true,
			'id' => (int) $invoice->id,
			'ref' => (string) $invoice->ref,
			'socid' => (int) $invoice->socid,
			'customer_name' => (string) $customer->name,
			'date' => $dateOut,
			'due_date' => $dueDateOut,
			'total_ht' => (float) $invoice->total_ht,
			'total_tva' => (float) $invoice->total_tva,
			'total_ttc' => (float) $invoice->total_ttc,
			'currency' => $currency,
			'status' => 'draft',
			'url' => $invoiceUrl,
			'lines' => $this->formatCustomerInvoiceLines($invoice),
		);
	}

	/**
	 * Tool 8: Search active general ledger accounts in Dolibarr's active Chart of Accounts.
	 * Allows an empty query ("") to return up to 100 active accounts.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function searchAccountingAccounts(array $args): array
	{
		if (!isModEnabled('accounting')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'accounting'),
			);
		}

		if (!$this->canUseAccountingBinding()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateAccountingErrorNoPermission'),
			);
		}

		$query = trim((string) ($args['query'] ?? ''));
		$limit = self::ACCOUNTING_SEARCH_DEFAULT_LIMIT;
		if (isset($args['limit']) && is_numeric($args['limit'])) {
			$limit = max(1, min(self::ACCOUNTING_SEARCH_MAX_LIMIT, (int) $args['limit']));
		}

		$entity = !empty($this->conf->entity) ? (int) $this->conf->entity : 1;
		$pcgVersion = $this->getActiveChartPcgVersion();

		$sql = 'SELECT aa.rowid, aa.account_number, aa.label, aa.labelshort';
		$sql .= ' FROM '.$this->db->prefix().'accounting_account AS aa';
		$sql .= ' WHERE aa.entity = '.((int) $entity);
		$sql .= ' AND aa.active = 1';
		if ($pcgVersion !== '') {
			$sql .= " AND aa.fk_pcg_version = '".$this->db->escape($pcgVersion)."'";
		}
		if ($query !== '') {
			$escapedLike = $this->escapeForLike($query);
			$sql .= " AND (aa.account_number LIKE '%".$escapedLike."%' OR aa.label LIKE '%".$escapedLike."%' OR aa.labelshort LIKE '%".$escapedLike."%')";
		}
		$sql .= ' ORDER BY aa.account_number ASC';
		$sql .= $this->db->plimit($limit);

		$resql = $this->db->query($sql);
		if (!$resql) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorDbQuery', (string) $this->db->lasterror()),
			);
		}

		$accounts = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$accounts[] = array(
				'id' => (int) $obj->rowid,
				'account_number' => (string) $obj->account_number,
				'label' => (string) $obj->label,
			);
		}
		$this->db->free($resql);

		return array(
			'success' => true,
			'count' => count($accounts),
			'accounts' => $accounts,
		);
	}

	/**
	 * Tool 9: Bind accounting accounts to lines of a draft or validated supplier invoice
	 * before it is transferred to the general ledger. Supports binding all lines via
	 * all_lines_account_number / all_lines_account_id and/or per-line line_bindings.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function bindSupplierInvoiceAccounts(array $args): array
	{
		if (!isModEnabled('accounting')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'accounting'),
			);
		}

		if (!$this->canUseAccountingBinding()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateAccountingErrorNoPermission'),
			);
		}

		$invoiceId = isset($args['invoice_id']) && is_numeric($args['invoice_id']) ? (int) $args['invoice_id'] : 0;
		if ($invoiceId <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'invoice_id'),
			);
		}

		$hasAllAccountId = array_key_exists('all_lines_account_id', $args)
			&& $args['all_lines_account_id'] !== null
			&& $args['all_lines_account_id'] !== '';
		$allAccountNumber = trim((string) ($args['all_lines_account_number'] ?? ''));
		$hasBulk = $hasAllAccountId || $allAccountNumber !== '';

		$rawBindings = $args['line_bindings'] ?? ($args['bindings'] ?? null);
		$hasLineBindings = is_array($rawBindings) && !empty($rawBindings);

		if (!$hasBulk && !$hasLineBindings) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'all_lines_account_number / line_bindings'),
			);
		}

		$invoice = new FactureFournisseur($this->db);
		if ($invoice->fetch($invoiceId) <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorSupplierInvoiceNotFound', (string) $invoiceId),
			);
		}

		if (!$this->isInvoiceInAllowedEntity($invoice, 'facture_fourn')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorSupplierInvoiceNotFound', (string) $invoiceId),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $invoice->socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateAccountingErrorNoPermission'),
			);
		}

		$status = isset($invoice->statut) ? (int) $invoice->statut : (isset($invoice->status) ? (int) $invoice->status : 0);
		if ($status < FactureFournisseur::STATUS_DRAFT) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateAccountingErrorNotValidated'),
			);
		}

		$entity = !empty($this->conf->entity) ? (int) $this->conf->entity : 1;
		if ($this->isSupplierInvoiceBooked($invoiceId, $entity)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateAccountingErrorAlreadyBooked'),
			);
		}

		// Load all valid line IDs belonging strictly to this supplier invoice
		$validLineIds = array();
		$billableLineIds = array();
		$sqlLines = 'SELECT rowid, product_type FROM '.$this->db->prefix().'facture_fourn_det'
			.' WHERE fk_facture_fourn = '.((int) $invoiceId)
			.' ORDER BY rang ASC, rowid ASC';
		$resLines = $this->db->query($sqlLines);
		if (!$resLines) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorDbQuery', (string) $this->db->lasterror()),
			);
		}
		while ($lineObj = $this->db->fetch_object($resLines)) {
			$rowid = (int) $lineObj->rowid;
			$validLineIds[$rowid] = true;
			if (!isset($lineObj->product_type) || (int) $lineObj->product_type !== 9) {
				$billableLineIds[] = $rowid;
			}
		}
		$this->db->free($resLines);

		$pcgVersion = $this->getActiveChartPcgVersion();
		$updates = array();
		$resolvedAccounts = array();

		if ($hasBulk) {
			if (empty($billableLineIds)) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateAccountingNoLines'),
				);
			}

			$resolvedBulk = $this->resolveAccountingAccount(
				$entity,
				$pcgVersion,
				$hasAllAccountId ? $args['all_lines_account_id'] : null,
				$allAccountNumber,
				$resolvedAccounts
			);
			if (empty($resolvedBulk['success'])) {
				return $resolvedBulk;
			}

			$bulkAccountId = (int) $resolvedBulk['account_id'];
			foreach ($billableLineIds as $lineId) {
				$updates[$lineId] = $bulkAccountId;
			}
		}

		if ($hasLineBindings) {
			foreach ($rawBindings as $binding) {
				if (!is_array($binding)) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateAccountingErrorInvalidLine'),
					);
				}

				$lineId = isset($binding['line_id']) && is_numeric($binding['line_id']) ? (int) $binding['line_id'] : 0;
				if ($lineId <= 0 || !isset($validLineIds[$lineId])) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateAccountingErrorInvalidLine'),
					);
				}

				$hasAccountId = array_key_exists('account_id', $binding)
					&& $binding['account_id'] !== null
					&& $binding['account_id'] !== '';
				$accountNumber = trim((string) ($binding['account_number'] ?? ''));

				$resolvedLine = $this->resolveAccountingAccount(
					$entity,
					$pcgVersion,
					$hasAccountId ? $binding['account_id'] : null,
					$accountNumber,
					$resolvedAccounts
				);
				if (empty($resolvedLine['success'])) {
					return $resolvedLine;
				}

				$updates[$lineId] = (int) $resolvedLine['account_id'];
			}
		}

		// Persist all line bindings atomically
		$this->db->begin();
		foreach ($updates as $lineId => $accountId) {
			$sqlUpdate = 'UPDATE '.$this->db->prefix().'facture_fourn_det'
				.' SET fk_code_ventilation = '.((int) $accountId)
				.' WHERE rowid = '.((int) $lineId)
				.' AND fk_facture_fourn = '.((int) $invoiceId);
			if (!$this->db->query($sqlUpdate)) {
				$err = (string) $this->db->lasterror();
				$this->db->rollback();
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorDbQuery', $err),
				);
			}
		}
		$this->db->commit();

		$updatedLines = array();
		foreach ($updates as $lineId => $accountId) {
			$updatedLines[] = array(
				'line_id' => $lineId,
				'account_id' => $accountId,
				'account_number' => ($accountId > 0 && isset($resolvedAccounts[$accountId])) ? $resolvedAccounts[$accountId]['account_number'] : '',
				'account_label' => ($accountId > 0 && isset($resolvedAccounts[$accountId])) ? $resolvedAccounts[$accountId]['label'] : '',
			);
		}

		return array(
			'success' => true,
			'invoice_id' => (int) $invoice->id,
			'ref' => (string) $invoice->ref,
			'updated_count' => count($updatedLines),
			'updated_lines' => $updatedLines,
			'url' => $this->buildCardUrl('/fourn/facture/card.php', array('id' => (int) $invoice->id)),
		);
	}

	/**
	 * Tool 10: Fetch a single supplier invoice by ID or ref, including header details,
	 * general ledger booking status, and lines with current accounting bindings.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function getSupplierInvoice(array $args): array
	{
		if (!isModEnabled('fournisseur') && !isModEnabled('supplier_invoice')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'fournisseur'),
			);
		}

		if (!$this->canReadSupplierInvoices()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionSupplierInvoiceRead'),
			);
		}

		$invoiceId = isset($args['invoice_id']) && is_numeric($args['invoice_id']) ? (int) $args['invoice_id'] : 0;
		$ref = trim((string) ($args['ref'] ?? ''));

		if ($invoiceId <= 0 && $ref === '') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'invoice_id / ref'),
			);
		}

		$invoice = new FactureFournisseur($this->db);
		$fetched = ($invoiceId > 0) ? (int) $invoice->fetch($invoiceId) : (int) $invoice->fetch(0, $ref);
		if ($fetched <= 0) {
			return array(
				'success' => false,
				'error' => ($invoiceId > 0)
					? $this->translate('DolimateToolErrorSupplierInvoiceNotFound', (string) $invoiceId)
					: $this->translate('DolimateToolErrorSupplierInvoiceRefNotFound', $ref),
			);
		}

		if (!$this->isInvoiceInAllowedEntity($invoice, 'facture_fourn')) {
			return array(
				'success' => false,
				'error' => ($invoiceId > 0)
					? $this->translate('DolimateToolErrorSupplierInvoiceNotFound', (string) $invoiceId)
					: $this->translate('DolimateToolErrorSupplierInvoiceRefNotFound', $ref),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $invoice->socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionSupplierInvoiceRead'),
			);
		}

		if (empty($invoice->lines) && method_exists($invoice, 'fetch_lines')) {
			$invoice->fetch_lines();
		}

		$entity = !empty($this->conf->entity) ? (int) $this->conf->entity : 1;
		$isBooked = isModEnabled('accounting') ? $this->isSupplierInvoiceBooked((int) $invoice->id, $entity) : false;
		$linesOut = $this->formatSupplierInvoiceLines($invoice, $entity);

		$supplierName = '';
		if (!empty($invoice->socid)) {
			$supplier = new Societe($this->db);
			if ($supplier->fetch((int) $invoice->socid) > 0) {
				$supplierName = (string) $supplier->name;
			}
		}

		$statusCode = isset($invoice->statut) ? (int) $invoice->statut : (isset($invoice->status) ? (int) $invoice->status : 0);
		$statusLabel = trim(html_entity_decode(strip_tags((string) $invoice->getLibStatut(0)), ENT_QUOTES, 'UTF-8'));
		$currency = !empty($invoice->multicurrency_code)
			? (string) $invoice->multicurrency_code
			: (string) ($this->conf->currency ?? '');
		$dateOut = !empty($invoice->date) ? (string) dol_print_date($invoice->date, 'day') : '';
		$dueDateOut = !empty($invoice->date_echeance) ? (string) dol_print_date($invoice->date_echeance, 'day') : '';

		return array(
			'success' => true,
			'id' => (int) $invoice->id,
			'ref' => (string) $invoice->ref,
			'ref_supplier' => (string) $invoice->ref_supplier,
			'status' => $this->normalizeInvoiceStatus($statusCode),
			'status_code' => $statusCode,
			'status_label' => $statusLabel,
			'socid' => (int) $invoice->socid,
			'supplier_name' => $supplierName,
			'date' => $dateOut,
			'due_date' => $dueDateOut,
			'total_ht' => (float) $invoice->total_ht,
			'total_tva' => (float) $invoice->total_tva,
			'total_ttc' => (float) $invoice->total_ttc,
			'currency' => $currency,
			'is_booked' => $isBooked,
			'url' => $this->buildCardUrl('/fourn/facture/card.php', array('id' => (int) $invoice->id)),
			'lines' => $linesOut,
		);
	}

	/**
	 * Tool 10b: Add, update, or delete a line item on an existing DRAFT supplier invoice.
	 * Strictly enforces FactureFournisseur::STATUS_DRAFT (0) and line ownership.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function manageSupplierInvoiceLine(array $args): array
	{
		if (!isModEnabled('fournisseur') && !isModEnabled('supplier_invoice')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'fournisseur'),
			);
		}

		if (!$this->canWriteSupplierInvoices()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionSupplierInvoiceEdit'),
			);
		}

		$invoiceId = isset($args['invoice_id']) && is_numeric($args['invoice_id']) ? (int) $args['invoice_id'] : 0;
		if ($invoiceId <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'invoice_id'),
			);
		}

		$action = strtolower(trim((string) ($args['action'] ?? '')));
		if (!in_array($action, array('add', 'update', 'delete'), true)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorInvalidParam', 'action'),
			);
		}

		$invoice = new FactureFournisseur($this->db);
		if ($invoice->fetch($invoiceId) <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorSupplierInvoiceNotFound', (string) $invoiceId),
			);
		}

		if (!$this->isInvoiceInAllowedEntity($invoice, 'facture_fourn')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorSupplierInvoiceNotFound', (string) $invoiceId),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $invoice->socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionSupplierInvoiceEdit'),
			);
		}

		// Strictly allow line modifications on DRAFT supplier invoices only
		$status = isset($invoice->statut) ? (int) $invoice->statut : (isset($invoice->status) ? (int) $invoice->status : -1);
		if ($status !== FactureFournisseur::STATUS_DRAFT) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorSupplierInvoiceNotDraft'),
			);
		}

		if (empty($invoice->lines) && method_exists($invoice, 'fetch_lines')) {
			$invoice->fetch_lines();
		}

		if ($action === 'add') {
			$desc = trim((string) ($args['description'] ?? ($args['desc'] ?? '')));
			if ($desc === '') {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'description'),
				);
			}

			$qty = $this->parseNumeric($args['qty'] ?? null);
			if ($qty === null || $qty == 0.0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'qty'),
				);
			}

			$tvaTx = $this->parseNumeric($args['tva_tx'] ?? ($args['vat_rate'] ?? null));
			if ($tvaTx === null || $tvaTx < 0.0 || $tvaTx > 100.0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidVatRate'),
				);
			}

			$hasPuHt = array_key_exists('pu_ht', $args) && $args['pu_ht'] !== null && $args['pu_ht'] !== '';
			$hasPuTtc = array_key_exists('pu_ttc', $args) && $args['pu_ttc'] !== null && $args['pu_ttc'] !== '';

			if ($hasPuHt) {
				$puHtParsed = $this->parseNumeric($args['pu_ht']);
				if ($puHtParsed === null) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorInvalidParam', 'pu_ht'),
					);
				}
				$puHt = round($puHtParsed, 6);
			} elseif ($hasPuTtc) {
				$puTtcParsed = $this->parseNumeric($args['pu_ttc']);
				if ($puTtcParsed === null) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorInvalidParam', 'pu_ttc'),
					);
				}
				$puHt = round($puTtcParsed / (1.0 + ($tvaTx / 100.0)), 6);
			} else {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'pu_ht / pu_ttc'),
				);
			}

			$productType = 0;
			if (array_key_exists('product_type', $args) && $args['product_type'] !== null && $args['product_type'] !== '') {
				if (!is_numeric($args['product_type']) || !in_array((int) $args['product_type'], array(0, 1), true)) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorInvalidParam', 'product_type'),
					);
				}
				$productType = (int) $args['product_type'];
			}

			$addRes = (int) $invoice->addline(
				$desc,
				$puHt,
				$tvaTx,
				0.0,
				0.0,
				$qty,
				0,
				0.0,
				'',
				'',
				0,
				0,
				'HT',
				$productType
			);

			if ($addRes <= 0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorSupplierInvoiceLineFailed', $desc, $this->extractObjectError($invoice)),
				);
			}
		} else {
			$lineId = isset($args['line_id']) && is_numeric($args['line_id']) ? (int) $args['line_id'] : 0;
			if ($lineId <= 0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'line_id'),
				);
			}

			// Verify strictly that line_id belongs to this supplier invoice
			$existingLine = null;
			if (!empty($invoice->lines) && is_array($invoice->lines)) {
				foreach ($invoice->lines as $candidate) {
					$candidateId = !empty($candidate->rowid) ? (int) $candidate->rowid : (!empty($candidate->id) ? (int) $candidate->id : 0);
					if ($candidateId === $lineId) {
						$parentId = isset($candidate->fk_facture_fourn) ? (int) $candidate->fk_facture_fourn : (int) $invoice->id;
						if ($parentId === (int) $invoice->id) {
							$existingLine = $candidate;
						}
						break;
					}
				}
			}

			if ($existingLine === null) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorSupplierInvoiceInvalidLine'),
				);
			}

			if ($action === 'update') {
				$existingDesc = !empty($existingLine->description)
					? (string) $existingLine->description
					: (!empty($existingLine->desc) ? (string) $existingLine->desc : (string) ($existingLine->label ?? ''));

				if (array_key_exists('description', $args) && $args['description'] !== null) {
					$desc = trim((string) $args['description']);
					if ($desc === '') {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'description'),
						);
					}
				} else {
					$desc = $existingDesc;
				}

				if (array_key_exists('qty', $args) && $args['qty'] !== null && $args['qty'] !== '') {
					$qty = $this->parseNumeric($args['qty']);
					if ($qty === null || $qty == 0.0) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'qty'),
						);
					}
				} else {
					$qty = (float) ($existingLine->qty ?? 1);
				}

				// Resolve tva_tx before any pu_ttc conversion so updated VAT rates apply accurately
				$hasTvaTx = array_key_exists('tva_tx', $args) && $args['tva_tx'] !== null && $args['tva_tx'] !== '';
				$hasVatRate = array_key_exists('vat_rate', $args) && $args['vat_rate'] !== null && $args['vat_rate'] !== '';
				if ($hasTvaTx || $hasVatRate) {
					$tvaTx = $this->parseNumeric($hasTvaTx ? $args['tva_tx'] : $args['vat_rate']);
					if ($tvaTx === null || $tvaTx < 0.0 || $tvaTx > 100.0) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidVatRate'),
						);
					}
				} else {
					$tvaTx = (float) ($existingLine->tva_tx ?? 0);
				}

				$hasPuHt = array_key_exists('pu_ht', $args) && $args['pu_ht'] !== null && $args['pu_ht'] !== '';
				$hasPuTtc = array_key_exists('pu_ttc', $args) && $args['pu_ttc'] !== null && $args['pu_ttc'] !== '';
				if ($hasPuHt) {
					$puHtParsed = $this->parseNumeric($args['pu_ht']);
					if ($puHtParsed === null) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'pu_ht'),
						);
					}
					$puHt = round($puHtParsed, 6);
				} elseif ($hasPuTtc) {
					$puTtcParsed = $this->parseNumeric($args['pu_ttc']);
					if ($puTtcParsed === null) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'pu_ttc'),
						);
					}
					$puHt = round($puTtcParsed / (1.0 + ($tvaTx / 100.0)), 6);
				} else {
					$puHt = (float) ($existingLine->pu_ht ?? ($existingLine->subprice ?? 0));
				}

				if (array_key_exists('product_type', $args) && $args['product_type'] !== null && $args['product_type'] !== '') {
					if (!is_numeric($args['product_type']) || !in_array((int) $args['product_type'], array(0, 1), true)) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'product_type'),
						);
					}
					$productType = (int) $args['product_type'];
				} else {
					$productType = (int) ($existingLine->product_type ?? 0);
				}

				$localtax1Tx = (float) ($existingLine->localtax1_tx ?? 0);
				$localtax2Tx = (float) ($existingLine->localtax2_tx ?? 0);
				$fkProduct = (int) ($existingLine->fk_product ?? 0);
				$infoBits = (int) ($existingLine->info_bits ?? 0);
				$remisePercent = (float) ($existingLine->remise_percent ?? 0);
				$dateStart = !empty($existingLine->date_start) ? $existingLine->date_start : '';
				$dateEnd = !empty($existingLine->date_end) ? $existingLine->date_end : '';
				$arrayOptions = (isset($existingLine->array_options) && is_array($existingLine->array_options)) ? $existingLine->array_options : array();
				$fkUnit = isset($existingLine->fk_unit) ? $existingLine->fk_unit : null;
				$puHtDevise = (float) ($existingLine->multicurrency_subprice ?? 0);
				$refSupplier = (string) ($existingLine->ref_supplier ?? '');
				$rang = (int) ($existingLine->rang ?? 0);

				$updateRes = (int) $invoice->updateline(
					$lineId,
					$desc,
					$puHt,
					$tvaTx,
					$localtax1Tx,
					$localtax2Tx,
					$qty,
					$fkProduct,
					'HT',
					$infoBits,
					$productType,
					$remisePercent,
					0,
					$dateStart,
					$dateEnd,
					$arrayOptions,
					$fkUnit,
					$puHtDevise,
					$refSupplier,
					$rang
				);

				if ($updateRes < 0) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorSupplierInvoiceLineUpdateFailed', $this->extractObjectError($invoice)),
					);
				}
			} elseif ($action === 'delete') {
				$deleteRes = (int) $invoice->deleteLine($lineId);
				if ($deleteRes < 0) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorSupplierInvoiceLineDeleteFailed', $this->extractObjectError($invoice)),
					);
				}
			}
		}

		// Re-fetch supplier invoice totals and lines fresh from the database
		$reloaded = new FactureFournisseur($this->db);
		$reloaded->fetch($invoiceId);
		if (method_exists($reloaded, 'fetch_lines')) {
			$reloaded->fetch_lines();
		}

		$entity = !empty($this->conf->entity) ? (int) $this->conf->entity : 1;
		$currency = !empty($reloaded->multicurrency_code)
			? (string) $reloaded->multicurrency_code
			: (string) ($this->conf->currency ?? '');

		return array(
			'success' => true,
			'action' => $action,
			'invoice_id' => (int) $reloaded->id,
			'ref' => (string) $reloaded->ref,
			'total_ht' => (float) $reloaded->total_ht,
			'total_tva' => (float) $reloaded->total_tva,
			'total_ttc' => (float) $reloaded->total_ttc,
			'currency' => $currency,
			'lines' => $this->formatSupplierInvoiceLines($reloaded, $entity),
			'url' => $this->buildCardUrl('/fourn/facture/card.php', array('id' => (int) $reloaded->id)),
		);
	}

	/**
	 * Tool 11: Validate a draft supplier invoice using Dolibarr's native FactureFournisseur::validate().
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function validateSupplierInvoice(array $args): array
	{
		if (!isModEnabled('fournisseur') && !isModEnabled('supplier_invoice')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'fournisseur'),
			);
		}

		if (!$this->canValidateSupplierInvoices()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionSupplierInvoiceValidate'),
			);
		}

		$invoiceId = isset($args['invoice_id']) && is_numeric($args['invoice_id']) ? (int) $args['invoice_id'] : 0;
		if ($invoiceId <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'invoice_id'),
			);
		}

		$invoice = new FactureFournisseur($this->db);
		if ($invoice->fetch($invoiceId) <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorSupplierInvoiceNotFound', (string) $invoiceId),
			);
		}

		if (!$this->isInvoiceInAllowedEntity($invoice, 'facture_fourn')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorSupplierInvoiceNotFound', (string) $invoiceId),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $invoice->socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionSupplierInvoiceValidate'),
			);
		}

		$status = isset($invoice->statut) ? (int) $invoice->statut : (isset($invoice->status) ? (int) $invoice->status : -1);
		if ($status !== FactureFournisseur::STATUS_DRAFT) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorSupplierInvoiceNotDraft'),
			);
		}

		if (empty($invoice->lines) && method_exists($invoice, 'fetch_lines')) {
			$invoice->fetch_lines();
		}

		if (empty($invoice->lines) || !is_array($invoice->lines)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorSupplierInvoiceNoLines'),
			);
		}

		$valRes = (int) $invoice->validate($this->user);
		if ($valRes <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorSupplierInvoiceValidateFailed', $this->extractObjectError($invoice)),
			);
		}

		$invoice->fetch($invoiceId);

		$newStatus = isset($invoice->statut) ? (int) $invoice->statut : (isset($invoice->status) ? (int) $invoice->status : FactureFournisseur::STATUS_VALIDATED);
		$statusLabel = trim(html_entity_decode(strip_tags((string) $invoice->getLibStatut(0)), ENT_QUOTES, 'UTF-8'));
		$currency = !empty($invoice->multicurrency_code)
			? (string) $invoice->multicurrency_code
			: (string) ($this->conf->currency ?? '');

		return array(
			'success' => true,
			'id' => (int) $invoice->id,
			'ref' => (string) $invoice->ref,
			'ref_supplier' => (string) $invoice->ref_supplier,
			'status' => $this->normalizeInvoiceStatus($newStatus),
			'status_code' => $newStatus,
			'status_label' => $statusLabel,
			'total_ttc' => (float) $invoice->total_ttc,
			'currency' => $currency,
			'url' => $this->buildCardUrl('/fourn/facture/card.php', array('id' => (int) $invoice->id)),
		);
	}

	/**
	 * Tool 12: Fetch a single customer invoice by ID or ref, including header details and all lines.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function getCustomerInvoice(array $args): array
	{
		if (!isModEnabled('facture') && !isModEnabled('invoice')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'facture'),
			);
		}

		if (!$this->canReadCustomerInvoices()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionCustomerInvoiceRead'),
			);
		}

		$invoiceId = isset($args['invoice_id']) && is_numeric($args['invoice_id']) ? (int) $args['invoice_id'] : 0;
		$ref = trim((string) ($args['ref'] ?? ''));

		if ($invoiceId <= 0 && $ref === '') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'invoice_id / ref'),
			);
		}

		$invoice = new Facture($this->db);
		$fetched = ($invoiceId > 0) ? (int) $invoice->fetch($invoiceId) : (int) $invoice->fetch(0, $ref);
		if ($fetched <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorCustomerInvoiceNotFound', $invoiceId > 0 ? (string) $invoiceId : $ref),
			);
		}

		if (!$this->isInvoiceInAllowedEntity($invoice, 'invoice')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorCustomerInvoiceNotFound', $invoiceId > 0 ? (string) $invoiceId : $ref),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $invoice->socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionCustomerInvoiceRead'),
			);
		}

		if (empty($invoice->lines) && method_exists($invoice, 'fetch_lines')) {
			$invoice->fetch_lines();
		}

		$customerName = '';
		if (!empty($invoice->socid)) {
			$customer = new Societe($this->db);
			if ($customer->fetch((int) $invoice->socid) > 0) {
				$customerName = (string) $customer->name;
			}
		}

		$statusCode = isset($invoice->statut) ? (int) $invoice->statut : (isset($invoice->status) ? (int) $invoice->status : 0);
		$statusLabel = trim(html_entity_decode(strip_tags((string) $invoice->getLibStatut(0)), ENT_QUOTES, 'UTF-8'));
		$currency = !empty($invoice->multicurrency_code)
			? (string) $invoice->multicurrency_code
			: (string) ($this->conf->currency ?? '');
		$dateOut = !empty($invoice->date) ? (string) dol_print_date($invoice->date, 'day') : '';
		$dueDateOut = !empty($invoice->date_lim_reglement) ? (string) dol_print_date($invoice->date_lim_reglement, 'day') : '';

		return array(
			'success' => true,
			'id' => (int) $invoice->id,
			'ref' => (string) $invoice->ref,
			'ref_client' => (string) ($invoice->ref_client ?? ''),
			'status' => $this->normalizeInvoiceStatus($statusCode),
			'status_code' => $statusCode,
			'status_label' => $statusLabel,
			'socid' => (int) $invoice->socid,
			'customer_name' => $customerName,
			'total_ht' => (float) $invoice->total_ht,
			'total_tva' => (float) $invoice->total_tva,
			'total_ttc' => (float) $invoice->total_ttc,
			'currency' => $currency,
			'date' => $dateOut,
			'date_lim_reglement' => $dueDateOut,
			'url' => $this->buildCardUrl('/compta/facture/card.php', array('id' => (int) $invoice->id)),
			'lines' => $this->formatCustomerInvoiceLines($invoice),
		);
	}

	/**
	 * Tool 13: Add, update, or delete a line item on an existing DRAFT customer invoice.
	 * Strictly enforces Facture::STATUS_DRAFT (0) and line ownership.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function manageCustomerInvoiceLine(array $args): array
	{
		if (!isModEnabled('facture') && !isModEnabled('invoice')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'facture'),
			);
		}

		if (!$this->canWriteCustomerInvoices()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionCustomerInvoiceEdit'),
			);
		}

		$invoiceId = isset($args['invoice_id']) && is_numeric($args['invoice_id']) ? (int) $args['invoice_id'] : 0;
		if ($invoiceId <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'invoice_id'),
			);
		}

		$action = strtolower(trim((string) ($args['action'] ?? '')));
		if (!in_array($action, array('add', 'update', 'delete'), true)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorInvalidParam', 'action'),
			);
		}

		$invoice = new Facture($this->db);
		if ($invoice->fetch($invoiceId) <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorCustomerInvoiceNotFound', (string) $invoiceId),
			);
		}

		if (!$this->isInvoiceInAllowedEntity($invoice, 'invoice')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorCustomerInvoiceNotFound', (string) $invoiceId),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $invoice->socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionCustomerInvoiceEdit'),
			);
		}

		// Strictly allow line modifications on DRAFT customer invoices only
		$status = isset($invoice->statut) ? (int) $invoice->statut : (isset($invoice->status) ? (int) $invoice->status : -1);
		if ($status !== Facture::STATUS_DRAFT) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorCustomerInvoiceNotDraft'),
			);
		}

		if (empty($invoice->lines) && method_exists($invoice, 'fetch_lines')) {
			$invoice->fetch_lines();
		}

		if ($action === 'add') {
			$desc = trim((string) ($args['description'] ?? ($args['desc'] ?? '')));
			if ($desc === '') {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'description'),
				);
			}

			$qty = $this->parseNumeric($args['qty'] ?? null);
			if ($qty === null || $qty == 0.0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'qty'),
				);
			}

			$puHtRaw = $this->parseNumeric($args['pu_ht'] ?? null);
			if ($puHtRaw === null) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'pu_ht'),
				);
			}
			$puHt = round($puHtRaw, 6);

			$tvaTx = $this->parseNumeric($args['tva_tx'] ?? ($args['vat_rate'] ?? null));
			if ($tvaTx === null || $tvaTx < 0.0 || $tvaTx > 100.0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidVatRate'),
				);
			}

			$productType = 0;
			if (array_key_exists('product_type', $args) && $args['product_type'] !== null && $args['product_type'] !== '') {
				if (!is_numeric($args['product_type']) || !in_array((int) $args['product_type'], array(0, 1), true)) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorInvalidParam', 'product_type'),
					);
				}
				$productType = (int) $args['product_type'];
			}

			$addRes = (int) $invoice->addline(
				$desc,
				$puHt,
				$qty,
				$tvaTx,
				0.0,
				0.0,
				0,
				0.0,
				'',
				'',
				0,
				0,
				'',
				'HT',
				0.0,
				$productType
			);

			if ($addRes <= 0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorCustomerInvoiceLineFailed', $desc, $this->extractObjectError($invoice)),
				);
			}
		} else {
			$lineId = isset($args['line_id']) && is_numeric($args['line_id']) ? (int) $args['line_id'] : 0;
			if ($lineId <= 0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'line_id'),
				);
			}

			// Verify strictly that line_id belongs to this customer invoice
			$existingLine = null;
			if (!empty($invoice->lines) && is_array($invoice->lines)) {
				foreach ($invoice->lines as $candidate) {
					$candidateId = !empty($candidate->rowid) ? (int) $candidate->rowid : (!empty($candidate->id) ? (int) $candidate->id : 0);
					if ($candidateId === $lineId) {
						$parentId = isset($candidate->fk_facture) ? (int) $candidate->fk_facture : (int) $invoice->id;
						if ($parentId === (int) $invoice->id) {
							$existingLine = $candidate;
						}
						break;
					}
				}
			}

			if ($existingLine === null) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorCustomerInvoiceInvalidLine'),
				);
			}

			if ($action === 'update') {
				$existingDesc = !empty($existingLine->desc)
					? (string) $existingLine->desc
					: (!empty($existingLine->description) ? (string) $existingLine->description : (string) ($existingLine->label ?? ''));

				if (array_key_exists('description', $args) && $args['description'] !== null) {
					$desc = trim((string) $args['description']);
					if ($desc === '') {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'description'),
						);
					}
				} else {
					$desc = $existingDesc;
				}

				if (array_key_exists('qty', $args) && $args['qty'] !== null && $args['qty'] !== '') {
					$qty = $this->parseNumeric($args['qty']);
					if ($qty === null || $qty == 0.0) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'qty'),
						);
					}
				} else {
					$qty = (float) ($existingLine->qty ?? 1);
				}

				if (array_key_exists('pu_ht', $args) && $args['pu_ht'] !== null && $args['pu_ht'] !== '') {
					$puHtParsed = $this->parseNumeric($args['pu_ht']);
					if ($puHtParsed === null) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'pu_ht'),
						);
					}
					$puHt = round($puHtParsed, 6);
				} else {
					$puHt = (float) ($existingLine->subprice ?? ($existingLine->pu_ht ?? 0));
				}

				if (array_key_exists('tva_tx', $args) && $args['tva_tx'] !== null && $args['tva_tx'] !== '') {
					$tvaTx = $this->parseNumeric($args['tva_tx']);
					if ($tvaTx === null || $tvaTx < 0.0 || $tvaTx > 100.0) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidVatRate'),
						);
					}
				} else {
					$tvaTx = (float) ($existingLine->tva_tx ?? 0);
				}

				if (array_key_exists('product_type', $args) && $args['product_type'] !== null && $args['product_type'] !== '') {
					if (!is_numeric($args['product_type']) || !in_array((int) $args['product_type'], array(0, 1), true)) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'product_type'),
						);
					}
					$productType = (int) $args['product_type'];
				} else {
					$productType = (int) ($existingLine->product_type ?? 0);
				}

				$remisePercent = (float) ($existingLine->remise_percent ?? 0);
				$dateStart = !empty($existingLine->date_start) ? $existingLine->date_start : '';
				$dateEnd = !empty($existingLine->date_end) ? $existingLine->date_end : '';
				$localtax1Tx = (float) ($existingLine->localtax1_tx ?? 0);
				$localtax2Tx = (float) ($existingLine->localtax2_tx ?? 0);
				$infoBits = (int) ($existingLine->info_bits ?? 0);
				$fkParentLine = (int) ($existingLine->fk_parent_line ?? 0);
				$fkFournPrice = isset($existingLine->fk_fournprice) ? $existingLine->fk_fournprice : null;
				$paHt = (float) ($existingLine->pa_ht ?? 0);
				$label = (string) ($existingLine->label ?? '');
				$specialCode = (int) ($existingLine->special_code ?? 0);
				$arrayOptions = (isset($existingLine->array_options) && is_array($existingLine->array_options)) ? $existingLine->array_options : array();
				$situationPercent = isset($existingLine->situation_percent) ? (float) $existingLine->situation_percent : 100;
				$fkUnit = isset($existingLine->fk_unit) ? $existingLine->fk_unit : null;

				$updateRes = (int) $invoice->updateline(
					$lineId,
					$desc,
					$puHt,
					$qty,
					$remisePercent,
					$dateStart,
					$dateEnd,
					$tvaTx,
					$localtax1Tx,
					$localtax2Tx,
					'HT',
					$infoBits,
					$productType,
					$fkParentLine,
					0,
					$fkFournPrice,
					$paHt,
					$label,
					$specialCode,
					$arrayOptions,
					$situationPercent,
					$fkUnit
				);

				if ($updateRes < 0) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorCustomerInvoiceLineUpdateFailed', $this->extractObjectError($invoice)),
					);
				}
			} elseif ($action === 'delete') {
				$deleteRes = (int) $invoice->deleteline($lineId);
				if ($deleteRes < 0) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorCustomerInvoiceLineDeleteFailed', $this->extractObjectError($invoice)),
					);
				}
			}
		}

		// Re-fetch invoice totals and lines fresh from the database
		$reloaded = new Facture($this->db);
		$reloaded->fetch($invoiceId);
		if (method_exists($reloaded, 'fetch_lines')) {
			$reloaded->fetch_lines();
		}

		$currency = !empty($reloaded->multicurrency_code)
			? (string) $reloaded->multicurrency_code
			: (string) ($this->conf->currency ?? '');

		return array(
			'success' => true,
			'action' => $action,
			'invoice_id' => (int) $reloaded->id,
			'ref' => (string) $reloaded->ref,
			'total_ht' => (float) $reloaded->total_ht,
			'total_tva' => (float) $reloaded->total_tva,
			'total_ttc' => (float) $reloaded->total_ttc,
			'currency' => $currency,
			'lines' => $this->formatCustomerInvoiceLines($reloaded),
			'url' => $this->buildCardUrl('/compta/facture/card.php', array('id' => (int) $reloaded->id)),
		);
	}

	/**
	 * Tool 14: Validate a draft customer invoice using Dolibarr's native Facture::validate().
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function validateCustomerInvoice(array $args): array
	{
		if (!isModEnabled('facture') && !isModEnabled('invoice')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'facture'),
			);
		}

		if (!$this->canValidateCustomerInvoices()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionCustomerInvoiceValidate'),
			);
		}

		$invoiceId = isset($args['invoice_id']) && is_numeric($args['invoice_id']) ? (int) $args['invoice_id'] : 0;
		if ($invoiceId <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'invoice_id'),
			);
		}

		$invoice = new Facture($this->db);
		if ($invoice->fetch($invoiceId) <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorCustomerInvoiceNotFound', (string) $invoiceId),
			);
		}

		if (!$this->isInvoiceInAllowedEntity($invoice, 'invoice')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorCustomerInvoiceNotFound', (string) $invoiceId),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $invoice->socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionCustomerInvoiceValidate'),
			);
		}

		$status = isset($invoice->statut) ? (int) $invoice->statut : (isset($invoice->status) ? (int) $invoice->status : -1);
		if ($status !== Facture::STATUS_DRAFT) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorCustomerInvoiceNotDraft'),
			);
		}

		if (empty($invoice->lines) && method_exists($invoice, 'fetch_lines')) {
			$invoice->fetch_lines();
		}

		if (empty($invoice->lines) || !is_array($invoice->lines)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorCustomerInvoiceNoLines'),
			);
		}

		$valRes = (int) $invoice->validate($this->user);
		if ($valRes <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorCustomerInvoiceValidateFailed', $this->extractObjectError($invoice)),
			);
		}

		$invoice->fetch($invoiceId);

		$newStatus = isset($invoice->statut) ? (int) $invoice->statut : (isset($invoice->status) ? (int) $invoice->status : Facture::STATUS_VALIDATED);
		$statusLabel = trim(html_entity_decode(strip_tags((string) $invoice->getLibStatut(0)), ENT_QUOTES, 'UTF-8'));
		$currency = !empty($invoice->multicurrency_code)
			? (string) $invoice->multicurrency_code
			: (string) ($this->conf->currency ?? '');

		return array(
			'success' => true,
			'id' => (int) $invoice->id,
			'ref' => (string) $invoice->ref,
			'status' => $this->normalizeInvoiceStatus($newStatus),
			'status_code' => $newStatus,
			'status_label' => $statusLabel,
			'total_ttc' => (float) $invoice->total_ttc,
			'currency' => $currency,
			'url' => $this->buildCardUrl('/compta/facture/card.php', array('id' => (int) $invoice->id)),
		);
	}

	/**
	 * Tool 15: Fetch a single commercial proposal by ID or ref, including header details and all lines.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function getProposal(array $args): array
	{
		if (!isModEnabled('propal')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'propal'),
			);
		}

		if (!$this->canReadProposals()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionProposalRead'),
			);
		}

		$proposalId = isset($args['proposal_id']) && is_numeric($args['proposal_id']) ? (int) $args['proposal_id'] : 0;
		$ref = trim((string) ($args['ref'] ?? ''));

		if ($proposalId <= 0 && $ref === '') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'proposal_id / ref'),
			);
		}

		$propal = new Propal($this->db);
		$fetched = ($proposalId > 0) ? (int) $propal->fetch($proposalId) : (int) $propal->fetch(0, $ref);
		if ($fetched <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalNotFound', $proposalId > 0 ? (string) $proposalId : $ref),
			);
		}

		if (!$this->isInvoiceInAllowedEntity($propal, 'propal')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalNotFound', $proposalId > 0 ? (string) $proposalId : $ref),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $propal->socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionProposalRead'),
			);
		}

		if (empty($propal->lines) && method_exists($propal, 'fetch_lines')) {
			$propal->fetch_lines();
		}

		$customerName = '';
		if (!empty($propal->socid)) {
			$customer = new Societe($this->db);
			if ($customer->fetch((int) $propal->socid) > 0) {
				$customerName = (string) $customer->name;
			}
		}

		$statusCode = isset($propal->statut) ? (int) $propal->statut : (isset($propal->status) ? (int) $propal->status : 0);
		$statusLabel = trim(html_entity_decode(strip_tags((string) $propal->getLibStatut(0)), ENT_QUOTES, 'UTF-8'));
		$currency = !empty($propal->multicurrency_code)
			? (string) $propal->multicurrency_code
			: (string) ($this->conf->currency ?? '');
		$dateOut = !empty($propal->date) ? (string) dol_print_date($propal->date, 'day') : '';
		$finValiditeOut = !empty($propal->fin_validite) ? (string) dol_print_date($propal->fin_validite, 'day') : '';

		return array(
			'success' => true,
			'id' => (int) $propal->id,
			'ref' => (string) $propal->ref,
			'ref_client' => (string) ($propal->ref_client ?? ''),
			'status' => $this->normalizeProposalStatus($statusCode),
			'status_code' => $statusCode,
			'status_label' => $statusLabel,
			'socid' => (int) $propal->socid,
			'customer_name' => $customerName,
			'total_ht' => (float) $propal->total_ht,
			'total_tva' => (float) $propal->total_tva,
			'total_ttc' => (float) $propal->total_ttc,
			'currency' => $currency,
			'date' => $dateOut,
			'fin_validite' => $finValiditeOut,
			'url' => $this->buildCardUrl('/comm/propal/card.php', array('id' => (int) $propal->id)),
			'lines' => $this->formatProposalLines($propal),
		);
	}

	/**
	 * Tool 16: Add, update, or delete a line item on an existing DRAFT commercial proposal.
	 * Strictly enforces Propal::STATUS_DRAFT (0) and line ownership.
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function manageProposalLine(array $args): array
	{
		if (!isModEnabled('propal')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'propal'),
			);
		}

		if (!$this->canWriteProposals()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionProposalEdit'),
			);
		}

		$proposalId = isset($args['proposal_id']) && is_numeric($args['proposal_id']) ? (int) $args['proposal_id'] : 0;
		if ($proposalId <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'proposal_id'),
			);
		}

		$action = strtolower(trim((string) ($args['action'] ?? '')));
		if (!in_array($action, array('add', 'update', 'delete'), true)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorInvalidParam', 'action'),
			);
		}

		$propal = new Propal($this->db);
		if ($propal->fetch($proposalId) <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalNotFound', (string) $proposalId),
			);
		}

		if (!$this->isInvoiceInAllowedEntity($propal, 'propal')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalNotFound', (string) $proposalId),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $propal->socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionProposalEdit'),
			);
		}

		// Strictly allow line modifications on DRAFT proposals only
		$status = isset($propal->statut) ? (int) $propal->statut : (isset($propal->status) ? (int) $propal->status : -1);
		if ($status !== Propal::STATUS_DRAFT) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalNotDraft'),
			);
		}

		if (empty($propal->lines) && method_exists($propal, 'fetch_lines')) {
			$propal->fetch_lines();
		}

		if ($action === 'add') {
			$desc = trim((string) ($args['description'] ?? ($args['desc'] ?? '')));
			if ($desc === '') {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'description'),
				);
			}

			$qty = $this->parseNumeric($args['qty'] ?? null);
			if ($qty === null || $qty == 0.0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'qty'),
				);
			}

			$puHtRaw = $this->parseNumeric($args['pu_ht'] ?? null);
			if ($puHtRaw === null) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'pu_ht'),
				);
			}
			$puHt = round($puHtRaw, 6);

			$tvaTx = $this->parseNumeric($args['tva_tx'] ?? ($args['vat_rate'] ?? null));
			if ($tvaTx === null || $tvaTx < 0.0 || $tvaTx > 100.0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorInvalidVatRate'),
				);
			}

			$productType = 0;
			if (array_key_exists('product_type', $args) && $args['product_type'] !== null && $args['product_type'] !== '') {
				if (!is_numeric($args['product_type']) || !in_array((int) $args['product_type'], array(0, 1), true)) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorInvalidParam', 'product_type'),
					);
				}
				$productType = (int) $args['product_type'];
			}

			$addRes = (int) $propal->addline(
				$desc,
				$puHt,
				$qty,
				$tvaTx,
				0.0,
				0.0,
				0,
				0.0,
				'HT',
				0.0,
				0,
				$productType
			);

			if ($addRes <= 0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorProposalLineFailed', $desc, $this->extractObjectError($propal)),
				);
			}
		} else {
			$lineId = isset($args['line_id']) && is_numeric($args['line_id']) ? (int) $args['line_id'] : 0;
			if ($lineId <= 0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorMissingParam', 'line_id'),
				);
			}

			// Verify strictly that line_id belongs to this proposal
			$existingLine = null;
			if (!empty($propal->lines) && is_array($propal->lines)) {
				foreach ($propal->lines as $candidate) {
					$candidateId = !empty($candidate->rowid) ? (int) $candidate->rowid : (!empty($candidate->id) ? (int) $candidate->id : 0);
					if ($candidateId === $lineId) {
						$parentId = isset($candidate->fk_propal) ? (int) $candidate->fk_propal : (int) $propal->id;
						if ($parentId === (int) $propal->id) {
							$existingLine = $candidate;
						}
						break;
					}
				}
			}

			if ($existingLine === null) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorProposalInvalidLine'),
				);
			}

			if ($action === 'update') {
				$existingDesc = !empty($existingLine->desc)
					? (string) $existingLine->desc
					: (!empty($existingLine->description) ? (string) $existingLine->description : (string) ($existingLine->label ?? ''));

				if (array_key_exists('description', $args) && $args['description'] !== null) {
					$desc = trim((string) $args['description']);
					if ($desc === '') {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'description'),
						);
					}
				} else {
					$desc = $existingDesc;
				}

				if (array_key_exists('qty', $args) && $args['qty'] !== null && $args['qty'] !== '') {
					$qty = $this->parseNumeric($args['qty']);
					if ($qty === null || $qty == 0.0) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'qty'),
						);
					}
				} else {
					$qty = (float) ($existingLine->qty ?? 1);
				}

				if (array_key_exists('pu_ht', $args) && $args['pu_ht'] !== null && $args['pu_ht'] !== '') {
					$puHtParsed = $this->parseNumeric($args['pu_ht']);
					if ($puHtParsed === null) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'pu_ht'),
						);
					}
					$puHt = round($puHtParsed, 6);
				} else {
					$puHt = (float) ($existingLine->subprice ?? ($existingLine->pu_ht ?? 0));
				}

				$hasTvaTx = array_key_exists('tva_tx', $args) && $args['tva_tx'] !== null && $args['tva_tx'] !== '';
				$hasVatRate = array_key_exists('vat_rate', $args) && $args['vat_rate'] !== null && $args['vat_rate'] !== '';
				if ($hasTvaTx || $hasVatRate) {
					$tvaTx = $this->parseNumeric($hasTvaTx ? $args['tva_tx'] : $args['vat_rate']);
					if ($tvaTx === null || $tvaTx < 0.0 || $tvaTx > 100.0) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidVatRate'),
						);
					}
				} else {
					$tvaTx = (float) ($existingLine->tva_tx ?? 0);
				}

				if (array_key_exists('product_type', $args) && $args['product_type'] !== null && $args['product_type'] !== '') {
					if (!is_numeric($args['product_type']) || !in_array((int) $args['product_type'], array(0, 1), true)) {
						return array(
							'success' => false,
							'error' => $this->translate('DolimateToolErrorInvalidParam', 'product_type'),
						);
					}
					$productType = (int) $args['product_type'];
				} else {
					$productType = (int) ($existingLine->product_type ?? 0);
				}

				$remisePercent = (float) ($existingLine->remise_percent ?? 0);
				$localtax1Tx = (float) ($existingLine->localtax1_tx ?? 0);
				$localtax2Tx = (float) ($existingLine->localtax2_tx ?? 0);
				$infoBits = (int) ($existingLine->info_bits ?? 0);
				$specialCode = (int) ($existingLine->special_code ?? 0);
				$fkParentLine = (int) ($existingLine->fk_parent_line ?? 0);
				$fkFournPrice = isset($existingLine->fk_fournprice) ? (int) $existingLine->fk_fournprice : 0;
				$paHt = (float) ($existingLine->pa_ht ?? 0);
				$label = (string) ($existingLine->label ?? '');
				$dateStart = !empty($existingLine->date_start) ? $existingLine->date_start : '';
				$dateEnd = !empty($existingLine->date_end) ? $existingLine->date_end : '';
				$arrayOptions = (isset($existingLine->array_options) && is_array($existingLine->array_options)) ? $existingLine->array_options : array();
				$fkUnit = isset($existingLine->fk_unit) ? $existingLine->fk_unit : null;
				$puHtDevise = (float) ($existingLine->multicurrency_subprice ?? 0);
				$rang = (int) ($existingLine->rang ?? 0);

				$updateRes = (int) $propal->updateline(
					$lineId,
					$puHt,
					$qty,
					$remisePercent,
					$tvaTx,
					$localtax1Tx,
					$localtax2Tx,
					$desc,
					'HT',
					$infoBits,
					$specialCode,
					$fkParentLine,
					0,
					$fkFournPrice,
					$paHt,
					$label,
					$productType,
					$dateStart,
					$dateEnd,
					$arrayOptions,
					$fkUnit,
					$puHtDevise,
					0,
					$rang
				);

				if ($updateRes < 0) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorProposalLineUpdateFailed', $this->extractObjectError($propal)),
					);
				}
			} elseif ($action === 'delete') {
				$deleteRes = (int) $propal->deleteLine($lineId);
				if ($deleteRes < 0) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorProposalLineDeleteFailed', $this->extractObjectError($propal)),
					);
				}
			}
		}

		// Re-fetch proposal totals and lines fresh from the database
		$reloaded = new Propal($this->db);
		$reloaded->fetch($proposalId);
		if (method_exists($reloaded, 'fetch_lines')) {
			$reloaded->fetch_lines();
		}

		$currency = !empty($reloaded->multicurrency_code)
			? (string) $reloaded->multicurrency_code
			: (string) ($this->conf->currency ?? '');

		return array(
			'success' => true,
			'action' => $action,
			'proposal_id' => (int) $reloaded->id,
			'ref' => (string) $reloaded->ref,
			'total_ht' => (float) $reloaded->total_ht,
			'total_tva' => (float) $reloaded->total_tva,
			'total_ttc' => (float) $reloaded->total_ttc,
			'currency' => $currency,
			'lines' => $this->formatProposalLines($reloaded),
			'url' => $this->buildCardUrl('/comm/propal/card.php', array('id' => (int) $reloaded->id)),
		);
	}

	/**
	 * Tool 17: Validate a draft commercial proposal using Dolibarr's native Propal::valid().
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function validateProposal(array $args): array
	{
		if (!isModEnabled('propal')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'propal'),
			);
		}

		if (!$this->canValidateProposals()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionProposalValidate'),
			);
		}

		$proposalId = isset($args['proposal_id']) && is_numeric($args['proposal_id']) ? (int) $args['proposal_id'] : 0;
		if ($proposalId <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'proposal_id'),
			);
		}

		$propal = new Propal($this->db);
		if ($propal->fetch($proposalId) <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalNotFound', (string) $proposalId),
			);
		}

		if (!$this->isInvoiceInAllowedEntity($propal, 'propal')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalNotFound', (string) $proposalId),
			);
		}

		if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $propal->socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionProposalValidate'),
			);
		}

		$status = isset($propal->statut) ? (int) $propal->statut : (isset($propal->status) ? (int) $propal->status : -1);
		if ($status !== Propal::STATUS_DRAFT) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalNotDraft'),
			);
		}

		if (empty($propal->lines) && method_exists($propal, 'fetch_lines')) {
			$propal->fetch_lines();
		}

		if (empty($propal->lines) || !is_array($propal->lines)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalNoLines'),
			);
		}

		$valRes = (int) $propal->valid($this->user);
		if ($valRes <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalValidateFailed', $this->extractObjectError($propal)),
			);
		}

		$propal->fetch($proposalId);

		$newStatus = isset($propal->statut) ? (int) $propal->statut : (isset($propal->status) ? (int) $propal->status : Propal::STATUS_VALIDATED);
		$statusLabel = trim(html_entity_decode(strip_tags((string) $propal->getLibStatut(0)), ENT_QUOTES, 'UTF-8'));
		$currency = !empty($propal->multicurrency_code)
			? (string) $propal->multicurrency_code
			: (string) ($this->conf->currency ?? '');

		return array(
			'success' => true,
			'id' => (int) $propal->id,
			'ref' => (string) $propal->ref,
			'status' => $this->normalizeProposalStatus($newStatus),
			'status_code' => $newStatus,
			'status_label' => $statusLabel,
			'total_ttc' => (float) $propal->total_ttc,
			'currency' => $currency,
			'url' => $this->buildCardUrl('/comm/propal/card.php', array('id' => (int) $propal->id)),
		);
	}

	/**
	 * Tool 18: Revert a validated (unpaid, unbooked) supplier invoice, customer invoice,
	 * or commercial proposal back to draft status using Dolibarr's native setDraft($user).
	 *
	 * @param array<string, mixed> $args Tool arguments
	 * @return array<string, mixed>
	 */
	private function reopenToDraft(array $args): array
	{
		$element = strtolower(trim((string) ($args['element'] ?? '')));
		if (!in_array($element, array('supplier_invoice', 'customer_invoice', 'proposal'), true)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorInvalidParam', 'element'),
			);
		}

		$id = isset($args['id']) && is_numeric($args['id']) ? (int) $args['id'] : 0;
		if ($id <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'id'),
			);
		}

		$entity = !empty($this->conf->entity) ? (int) $this->conf->entity : 1;

		if ($element === 'supplier_invoice') {
			if (!isModEnabled('fournisseur') && !isModEnabled('supplier_invoice')) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorModuleDisabled', 'fournisseur'),
				);
			}
			if (!$this->canWriteSupplierInvoices()) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorNoPermissionSupplierInvoiceEdit'),
				);
			}

			$object = new FactureFournisseur($this->db);
			if ($object->fetch($id) <= 0 || !$this->isInvoiceInAllowedEntity($object, 'facture_fourn')) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorSupplierInvoiceNotFound', (string) $id),
				);
			}
			if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $object->socid) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorNoPermissionSupplierInvoiceEdit'),
				);
			}

			$status = isset($object->statut) ? (int) $object->statut : (isset($object->status) ? (int) $object->status : -1);
			if ($status !== FactureFournisseur::STATUS_VALIDATED) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorReopenNotValidated'),
				);
			}
			if (!empty($object->paye)) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorReopenAlreadyPaid'),
				);
			}
			if (isModEnabled('accounting') && $this->isDocumentBooked('supplier_invoice', $id, $entity)) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorReopenAlreadyBooked'),
				);
			}

			$res = (int) $object->setDraft($this->user);
			if ($res <= 0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorReopenFailed', $this->extractObjectError($object)),
				);
			}

			$object->fetch($id);
			$newStatus = isset($object->statut) ? (int) $object->statut : (isset($object->status) ? (int) $object->status : FactureFournisseur::STATUS_DRAFT);
			$statusLabel = trim(html_entity_decode(strip_tags((string) $object->getLibStatut(0)), ENT_QUOTES, 'UTF-8'));

			return array(
				'success' => true,
				'element' => $element,
				'id' => (int) $object->id,
				'ref' => (string) $object->ref,
				'status' => $this->normalizeInvoiceStatus($newStatus),
				'status_code' => $newStatus,
				'status_label' => $statusLabel,
				'url' => $this->buildCardUrl('/fourn/facture/card.php', array('id' => (int) $object->id)),
			);
		}

		if ($element === 'customer_invoice') {
			if (!isModEnabled('facture') && !isModEnabled('invoice')) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorModuleDisabled', 'facture'),
				);
			}
			if (!$this->canWriteCustomerInvoices()) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorNoPermissionCustomerInvoiceEdit'),
				);
			}

			$object = new Facture($this->db);
			if ($object->fetch($id) <= 0 || !$this->isInvoiceInAllowedEntity($object, 'invoice')) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorCustomerInvoiceNotFound', (string) $id),
				);
			}
			if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $object->socid) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorNoPermissionCustomerInvoiceEdit'),
				);
			}

			$status = isset($object->statut) ? (int) $object->statut : (isset($object->status) ? (int) $object->status : -1);
			if ($status !== Facture::STATUS_VALIDATED) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorReopenNotValidated'),
				);
			}
			if (!empty($object->paye)) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorReopenAlreadyPaid'),
				);
			}
			if (isModEnabled('accounting') && $this->isDocumentBooked('customer_invoice', $id, $entity)) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorReopenAlreadyBooked'),
				);
			}

			$res = (int) $object->setDraft($this->user);
			if ($res <= 0) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorReopenFailed', $this->extractObjectError($object)),
				);
			}

			$object->fetch($id);
			$newStatus = isset($object->statut) ? (int) $object->statut : (isset($object->status) ? (int) $object->status : Facture::STATUS_DRAFT);
			$statusLabel = trim(html_entity_decode(strip_tags((string) $object->getLibStatut(0)), ENT_QUOTES, 'UTF-8'));

			return array(
				'success' => true,
				'element' => $element,
				'id' => (int) $object->id,
				'ref' => (string) $object->ref,
				'status' => $this->normalizeInvoiceStatus($newStatus),
				'status_code' => $newStatus,
				'status_label' => $statusLabel,
				'url' => $this->buildCardUrl('/compta/facture/card.php', array('id' => (int) $object->id)),
			);
		}

		// Proposal ('proposal')
		if (!isModEnabled('propal')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorModuleDisabled', 'propal'),
			);
		}
		if (!$this->canWriteProposals()) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionProposalEdit'),
			);
		}

		$object = new Propal($this->db);
		if ($object->fetch($id) <= 0 || !$this->isInvoiceInAllowedEntity($object, 'propal')) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorProposalNotFound', (string) $id),
			);
		}
		if (!empty($this->user->socid) && (int) $this->user->socid !== (int) $object->socid) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorNoPermissionProposalEdit'),
			);
		}

		$status = isset($object->statut) ? (int) $object->statut : (isset($object->status) ? (int) $object->status : -1);
		if ($status !== Propal::STATUS_VALIDATED) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorReopenNotValidated'),
			);
		}

		$res = (int) $object->setDraft($this->user);
		if ($res <= 0) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorReopenFailed', $this->extractObjectError($object)),
			);
		}

		$object->fetch($id);
		$newStatus = isset($object->statut) ? (int) $object->statut : (isset($object->status) ? (int) $object->status : Propal::STATUS_DRAFT);
		$statusLabel = trim(html_entity_decode(strip_tags((string) $object->getLibStatut(0)), ENT_QUOTES, 'UTF-8'));

		return array(
			'success' => true,
			'element' => $element,
			'id' => (int) $object->id,
			'ref' => (string) $object->ref,
			'status' => $this->normalizeProposalStatus($newStatus),
			'status_code' => $newStatus,
			'status_label' => $statusLabel,
			'url' => $this->buildCardUrl('/comm/propal/card.php', array('id' => (int) $object->id)),
		);
	}

	/**
	 * Resolve and validate an accounting account from either an account ID (0 to unbind)
	 * or an account number in the active Chart of Accounts.
	 *
	 * @param int                                                         $entity           Current Dolibarr entity ID
	 * @param string                                                      $pcgVersion       Active chart pcg_version (may be empty)
	 * @param mixed                                                       $rawAccountId     Optional account_id value
	 * @param string                                                      $accountNumber    Optional account_number string
	 * @param array<int, array{account_number: string, label: string}>    $resolvedAccounts Cache of verified accounts keyed by rowid
	 * @return array<string, mixed>
	 */
	private function resolveAccountingAccount(
		int $entity,
		string $pcgVersion,
		mixed $rawAccountId,
		string $accountNumber,
		array &$resolvedAccounts
	): array {
		$accountId = 0;

		if ($rawAccountId !== null && $rawAccountId !== '') {
			if (!is_numeric($rawAccountId)) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateAccountingErrorInvalidAccount'),
				);
			}
			$accountId = (int) $rawAccountId;
			if ($accountId < 0) {
				$accountId = 0;
			}
		} elseif ($accountNumber !== '') {
			$sqlLookup = 'SELECT rowid, account_number, label FROM '.$this->db->prefix().'accounting_account'
				.' WHERE entity = '.((int) $entity)
				.' AND active = 1'
				." AND account_number = '".$this->db->escape($accountNumber)."'";
			if ($pcgVersion !== '') {
				$sqlLookup .= " AND fk_pcg_version = '".$this->db->escape($pcgVersion)."'";
			}
			$sqlLookup .= $this->db->plimit(1);
			$resLookup = $this->db->query($sqlLookup);
			if (!$resLookup) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorDbQuery', (string) $this->db->lasterror()),
				);
			}
			$accObj = $this->db->fetch_object($resLookup);
			$this->db->free($resLookup);
			if (!$accObj) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateAccountingErrorInvalidAccount'),
				);
			}
			$accountId = (int) $accObj->rowid;
			$resolvedAccounts[$accountId] = array(
				'account_number' => (string) $accObj->account_number,
				'label' => (string) $accObj->label,
			);
		} else {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateAccountingErrorInvalidAccount'),
			);
		}

		if ($accountId > 0 && !isset($resolvedAccounts[$accountId])) {
			$sqlVerify = 'SELECT rowid, account_number, label FROM '.$this->db->prefix().'accounting_account'
				.' WHERE rowid = '.((int) $accountId)
				.' AND active = 1'
				.' AND entity = '.((int) $entity)
				.$this->db->plimit(1);
			$resVerify = $this->db->query($sqlVerify);
			if (!$resVerify) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateToolErrorDbQuery', (string) $this->db->lasterror()),
				);
			}
			$accObj = $this->db->fetch_object($resVerify);
			$this->db->free($resVerify);
			if (!$accObj) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateAccountingErrorInvalidAccount'),
				);
			}
			$resolvedAccounts[$accountId] = array(
				'account_number' => (string) $accObj->account_number,
				'label' => (string) $accObj->label,
			);
		}

		return array(
			'success' => true,
			'account_id' => $accountId,
		);
	}

	/**
	 * Check whether a fetched invoice belongs to the current user's allowed Dolibarr entities.
	 *
	 * @param object $invoice Dolibarr invoice object (Facture or FactureFournisseur)
	 * @param string $element Entity element name ('invoice' or 'facture_fourn')
	 * @return bool
	 */
	private function isInvoiceInAllowedEntity(object $invoice, string $element): bool
	{
		if (empty($invoice->entity)) {
			return true;
		}

		$allowedEntities = array_map('intval', explode(',', (string) getEntity($element)));
		return in_array((int) $invoice->entity, $allowedEntities, true);
	}

	/**
	 * Convert a Dolibarr numeric invoice status code into a normalized status label.
	 *
	 * @param int $statusCode Numeric Dolibarr invoice status
	 * @return string
	 */
	private function normalizeInvoiceStatus(int $statusCode): string
	{
		switch ($statusCode) {
			case 0:
				return 'draft';
			case 1:
				return 'validated';
			case 2:
				return 'paid';
			case 3:
				return 'abandoned';
			default:
				return (string) $statusCode;
		}
	}

	/**
	 * Convert a Dolibarr numeric proposal status code into a normalized status label.
	 *
	 * @param int $statusCode Numeric Dolibarr proposal status
	 * @return string
	 */
	private function normalizeProposalStatus(int $statusCode): string
	{
		switch ($statusCode) {
			case 0:
				return 'draft';
			case 1:
				return 'validated';
			case 2:
				return 'signed';
			case 3:
				return 'not_signed';
			case 4:
				return 'billed';
			default:
				return (string) $statusCode;
		}
	}

	/**
	 * Format supplier invoice lines (with accounting bindings when accounting is enabled)
	 * into a clean array for AI tool responses.
	 *
	 * @param FactureFournisseur $invoice Loaded supplier invoice object
	 * @param int                $entity  Current Dolibarr entity ID
	 * @return array<int, array<string, mixed>>
	 */
	private function formatSupplierInvoiceLines(FactureFournisseur $invoice, int $entity): array
	{
		$lineAccountMap = array();
		if (isModEnabled('accounting') && !empty($invoice->id)) {
			$sqlBindings = 'SELECT d.rowid, d.fk_code_ventilation, aa.account_number, aa.label AS account_label'
				.' FROM '.$this->db->prefix().'facture_fourn_det AS d'
				.' LEFT JOIN '.$this->db->prefix().'accounting_account AS aa'
				.' ON aa.rowid = d.fk_code_ventilation AND aa.entity = '.((int) $entity)
				.' WHERE d.fk_facture_fourn = '.((int) $invoice->id);
			$resBindings = $this->db->query($sqlBindings);
			if ($resBindings) {
				while ($row = $this->db->fetch_object($resBindings)) {
					$lineAccountMap[(int) $row->rowid] = array(
						'account_id' => (int) $row->fk_code_ventilation,
						'account_number' => ($row->account_number !== null) ? (string) $row->account_number : '',
						'account_label' => ($row->account_label !== null) ? (string) $row->account_label : '',
					);
				}
				$this->db->free($resBindings);
			}
		}

		$linesOut = array();
		if (empty($invoice->lines) || !is_array($invoice->lines)) {
			return $linesOut;
		}

		foreach ($invoice->lines as $line) {
			$lineId = !empty($line->rowid) ? (int) $line->rowid : (!empty($line->id) ? (int) $line->id : 0);
			if ($lineId <= 0) {
				continue;
			}
			if (isset($line->product_type) && (int) $line->product_type === 9) {
				continue;
			}

			$lineDesc = !empty($line->description)
				? (string) $line->description
				: (!empty($line->desc)
					? (string) $line->desc
					: (!empty($line->label) ? (string) $line->label : (string) ($line->product_label ?? '')));
			$accInfo = $lineAccountMap[$lineId] ?? array(
				'account_id' => (int) ($line->fk_code_ventilation ?? 0),
				'account_number' => '',
				'account_label' => '',
			);

			$linesOut[] = array(
				'line_id' => $lineId,
				'description' => $lineDesc,
				'qty' => (float) ($line->qty ?? 0),
				'pu_ht' => (float) ($line->pu_ht ?? ($line->subprice ?? 0)),
				'tva_tx' => (float) ($line->tva_tx ?? 0),
				'total_ht' => (float) ($line->total_ht ?? 0),
				'total_ttc' => (float) ($line->total_ttc ?? 0),
				'product_type' => (int) ($line->product_type ?? 0),
				'account_id' => (int) $accInfo['account_id'],
				'account_number' => (string) $accInfo['account_number'],
				'account_label' => (string) $accInfo['account_label'],
			);
		}

		return $linesOut;
	}

	/**
	 * Format commercial proposal lines into a clean array for AI tool responses.
	 *
	 * @param Propal $propal Loaded commercial proposal object
	 * @return array<int, array<string, mixed>>
	 */
	private function formatProposalLines(Propal $propal): array
	{
		$linesOut = array();
		if (empty($propal->lines) || !is_array($propal->lines)) {
			return $linesOut;
		}

		foreach ($propal->lines as $line) {
			$lineId = !empty($line->rowid) ? (int) $line->rowid : (!empty($line->id) ? (int) $line->id : 0);
			if ($lineId <= 0) {
				continue;
			}

			$lineDesc = !empty($line->desc)
				? (string) $line->desc
				: (!empty($line->description)
					? (string) $line->description
					: (!empty($line->label) ? (string) $line->label : (string) ($line->product_label ?? '')));

			$linesOut[] = array(
				'line_id' => $lineId,
				'description' => $lineDesc,
				'qty' => (float) ($line->qty ?? 0),
				'pu_ht' => (float) ($line->subprice ?? ($line->pu_ht ?? 0)),
				'tva_tx' => (float) ($line->tva_tx ?? 0),
				'total_ht' => (float) ($line->total_ht ?? 0),
				'total_ttc' => (float) ($line->total_ttc ?? 0),
				'product_type' => (int) ($line->product_type ?? 0),
			);
		}

		return $linesOut;
	}

	/**
	 * Format customer invoice lines into a clean array for AI tool responses.
	 *
	 * @param Facture $invoice Loaded customer invoice object
	 * @return array<int, array<string, mixed>>
	 */
	private function formatCustomerInvoiceLines(Facture $invoice): array
	{
		$linesOut = array();
		if (empty($invoice->lines) || !is_array($invoice->lines)) {
			return $linesOut;
		}

		foreach ($invoice->lines as $line) {
			$lineId = !empty($line->rowid) ? (int) $line->rowid : (!empty($line->id) ? (int) $line->id : 0);
			if ($lineId <= 0) {
				continue;
			}

			$lineDesc = !empty($line->desc)
				? (string) $line->desc
				: (!empty($line->description)
					? (string) $line->description
					: (!empty($line->label) ? (string) $line->label : (string) ($line->product_label ?? '')));

			$linesOut[] = array(
				'line_id' => $lineId,
				'description' => $lineDesc,
				'qty' => (float) ($line->qty ?? 0),
				'pu_ht' => (float) ($line->subprice ?? ($line->pu_ht ?? 0)),
				'tva_tx' => (float) ($line->tva_tx ?? 0),
				'total_ht' => (float) ($line->total_ht ?? 0),
				'total_ttc' => (float) ($line->total_ttc ?? 0),
				'product_type' => (int) ($line->product_type ?? 0),
			);
		}

		return $linesOut;
	}

	/**
	 * Resolve the active Chart of Accounts pcg_version from Dolibarr's CHARTOFACCOUNTS setting.
	 *
	 * @return string Active pcg_version, or empty string if not configured
	 */
	private function getActiveChartPcgVersion(): string
	{
		$chartId = getDolGlobalInt('CHARTOFACCOUNTS', 0);
		if ($chartId <= 0) {
			return '';
		}

		$sql = 'SELECT pcg_version FROM '.$this->db->prefix().'accounting_system'
			.' WHERE rowid = '.((int) $chartId)
			.$this->db->plimit(1);
		$resql = $this->db->query($sql);
		if (!$resql) {
			return '';
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return ($obj && !empty($obj->pcg_version)) ? (string) $obj->pcg_version : '';
	}

	/**
	 * Check whether a financial document has already been transferred to the general ledger.
	 * Fails closed (returns true) on database error.
	 *
	 * @param string $docType Bookkeeping doc_type ('supplier_invoice' or 'customer_invoice')
	 * @param int    $docId   Document rowid
	 * @param int    $entity  Current Dolibarr entity ID
	 * @return bool
	 */
	private function isDocumentBooked(string $docType, int $docId, int $entity): bool
	{
		$sql = 'SELECT rowid FROM '.$this->db->prefix().'accounting_bookkeeping'
			." WHERE doc_type = '".$this->db->escape($docType)."'"
			.' AND fk_doc = '.((int) $docId)
			.' AND entity = '.((int) $entity)
			.$this->db->plimit(1);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('DoliMate AITools::isDocumentBooked('.$docType.') SQL error: '.$this->db->lasterror(), LOG_ERR);
			return true;
		}

		$isBooked = ($this->db->num_rows($resql) > 0);
		$this->db->free($resql);

		return $isBooked;
	}

	/**
	 * Check whether a supplier invoice has already been transferred to the general ledger.
	 * Fails closed (returns true) on database error.
	 *
	 * @param int $invoiceId Supplier invoice rowid
	 * @param int $entity    Current Dolibarr entity ID
	 * @return bool
	 */
	private function isSupplierInvoiceBooked(int $invoiceId, int $entity): bool
	{
		return $this->isDocumentBooked('supplier_invoice', $invoiceId, $entity);
	}

	/**
	 * Ensure the dolimate_ai ExtraField is persisted on a newly created financial document
	 * without overwriting any other extrafields written by triggers during create().
	 *
	 * @param object $object Newly created Dolibarr invoice object (FactureFournisseur or Facture)
	 * @return bool True on success (or if no extrafields are registered), false on DB error
	 */
	private function ensureAiExtraFieldPersisted(object $object): bool
	{
		if (method_exists($object, 'fetch_optionals')) {
			$object->fetch_optionals();
		}

		if (empty($object->array_options['options_dolimate_ai'])) {
			$object->array_options['options_dolimate_ai'] = 1;
			if (method_exists($object, 'insertExtraFields')) {
				$extraRes = (int) $object->insertExtraFields();
				if ($extraRes < 0) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Validate and normalize sales document lines (for proposals and customer invoices),
	 * applying the 6-decimal HT conversion rule when tax-inclusive unit prices are provided.
	 *
	 * @param mixed  $rawLines       Raw lines argument from tool call
	 * @param string $invalidLineKey Translation key for line validation errors
	 * @return array<string, mixed>
	 */
	private function prepareSalesLines(mixed $rawLines, string $invalidLineKey): array
	{
		if (!is_array($rawLines) || empty($rawLines)) {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'lines'),
			);
		}

		$preparedLines = array();
		foreach (array_values($rawLines) as $idx => $line) {
			$lineIndex = (string) ($idx + 1);
			if (!is_array($line)) {
				return array(
					'success' => false,
					'error' => $this->translate($invalidLineKey, $lineIndex, $this->translate('DolimateToolErrorLineMustBeObject')),
				);
			}

			$productId = 0;
			$product = null;
			if (isset($line['product_id']) && is_numeric($line['product_id']) && (int) $line['product_id'] > 0) {
				$productId = (int) $line['product_id'];
				$product = new Product($this->db);
				if ($product->fetch($productId) <= 0) {
					return array(
						'success' => false,
						'error' => $this->translate('DolimateToolErrorProductNotFound', (string) $productId),
					);
				}
			}

			$desc = trim((string) ($line['desc'] ?? $line['description'] ?? ''));
			if ($desc === '' && $product !== null) {
				$desc = trim((string) (!empty($product->label) ? $product->label : $product->description));
			}
			if ($desc === '') {
				return array(
					'success' => false,
					'error' => $this->translate($invalidLineKey, $lineIndex, $this->translate('DolimateToolErrorMissingParam', 'desc')),
				);
			}

			$qty = $this->parseNumeric($line['qty'] ?? null);
			if ($qty === null || $qty == 0.0) {
				return array(
					'success' => false,
					'error' => $this->translate($invalidLineKey, $lineIndex, $this->translate('DolimateToolErrorMissingParam', 'qty')),
				);
			}

			$vatRate = $this->parseNumeric($line['tva_tx'] ?? ($line['vat_rate'] ?? null));
			if ($vatRate === null && $product !== null) {
				$vatRate = (float) $product->tva_tx;
			}
			if ($vatRate === null || $vatRate < 0.0 || $vatRate > 100.0) {
				return array(
					'success' => false,
					'error' => $this->translate($invalidLineKey, $lineIndex, $this->translate('DolimateToolErrorInvalidVatRate')),
				);
			}

			$puHtRaw = $this->parseNumeric($line['pu_ht'] ?? null);
			$puTtc = $this->parseNumeric($line['pu_ttc'] ?? null);

			if ($puHtRaw !== null && !($puHtRaw == 0.0 && $puTtc !== null && $puTtc != 0.0)) {
				$puHt = round($puHtRaw, 6);
			} elseif ($puTtc !== null) {
				// Convert tax-inclusive unit price to 6-decimal tax-exclusive unit price
				$puHt = round($puTtc / (1.0 + ($vatRate / 100.0)), 6);
			} elseif ($product !== null) {
				$puHt = round((float) $product->price, 6);
			} else {
				return array(
					'success' => false,
					'error' => $this->translate($invalidLineKey, $lineIndex, $this->translate('DolimateToolErrorMissingParam', 'pu_ht')),
				);
			}

			if (array_key_exists('product_type', $line) && $line['product_type'] !== null && $line['product_type'] !== '') {
				$productType = ((int) $line['product_type'] === 1) ? 1 : 0;
			} elseif (isset($line['type'])) {
				$productType = ((int) $line['type'] === 1) ? 1 : 0;
			} elseif ($product !== null) {
				$productType = ((int) $product->type === 1) ? 1 : 0;
			} else {
				$productType = 0;
			}

			$preparedLines[] = array(
				'desc' => $desc,
				'qty' => $qty,
				'vat_rate' => $vatRate,
				'pu_ht' => $puHt,
				'product_id' => $productId,
				'type' => $productType,
			);
		}

		return array(
			'success' => true,
			'lines' => $preparedLines,
		);
	}

	/**
	 * Permanently save uploaded receipt file(s) into the supplier invoice's Dolibarr Documents directory
	 * and register them in Dolibarr's ECM file index.
	 *
	 * @param FactureFournisseur               $invoice       Created draft supplier invoice
	 * @param array<int, array<string, mixed>> $uploadedFiles Uploaded files from current turn
	 * @return array{saved: array<int, string>, warnings: array<int, string>}
	 */
	private function attachFilesToSupplierInvoice(FactureFournisseur $invoice, array $uploadedFiles): array
	{
		$saved = array();
		$warnings = array();

		if (empty($uploadedFiles)) {
			return array('saved' => $saved, 'warnings' => $warnings);
		}

		$entity = !empty($invoice->entity) ? (int) $invoice->entity : (int) $this->conf->entity;
		$baseDir = '';
		if (!empty($this->conf->fournisseur->facture->multidir_output[$entity])) {
			$baseDir = (string) $this->conf->fournisseur->facture->multidir_output[$entity];
		} elseif (!empty($this->conf->fournisseur->facture->dir_output)) {
			$baseDir = (string) $this->conf->fournisseur->facture->dir_output;
		}

		if ($baseDir === '') {
			$warnings[] = $this->translate('DolimateToolErrorAttachmentDirFailed');
			return array('saved' => $saved, 'warnings' => $warnings);
		}

		$exdir = get_exdir((int) $invoice->id, 2, 0, 0, $invoice, 'invoice_supplier');
		$refDir = dol_sanitizeFileName((string) $invoice->ref);
		$uploadDir = rtrim($baseDir, '/').'/'.$exdir.$refDir;

		if (!is_dir($uploadDir) && dol_mkdir($uploadDir) < 0) {
			$warnings[] = $this->translate('DolimateToolErrorAttachmentDirFailed');
			return array('saved' => $saved, 'warnings' => $warnings);
		}

		if (!is_dir($uploadDir)) {
			$warnings[] = $this->translate('DolimateToolErrorAttachmentDirFailed');
			return array('saved' => $saved, 'warnings' => $warnings);
		}

		foreach ($uploadedFiles as $file) {
			if (!is_array($file)) {
				continue;
			}

			$rawMime = (string) ($file['mime_type'] ?? '');
			$mimeType = class_exists('AIService')
				? AIService::normalizeMimeType($rawMime)
				: strtolower(trim((string) (explode(';', $rawMime, 2)[0] ?? '')));
			if ($mimeType === 'image/jpg') {
				$mimeType = 'image/jpeg';
			}

			// Skip audio clips (voice instructions are not invoice document attachments)
			if (str_starts_with($mimeType, 'audio/')) {
				continue;
			}

			$rawBytes = '';
			if (isset($file['bytes']) && is_string($file['bytes']) && $file['bytes'] !== '') {
				$rawBytes = $file['bytes'];
			} elseif (isset($file['data']) && is_string($file['data']) && $file['data'] !== '') {
				$decoded = base64_decode($file['data'], true);
				if (is_string($decoded)) {
					$rawBytes = $decoded;
				}
			} elseif (isset($file['tmp_path']) && is_string($file['tmp_path']) && is_readable($file['tmp_path'])) {
				$read = file_get_contents($file['tmp_path']);
				if (is_string($read)) {
					$rawBytes = $read;
				}
			}

			if ($rawBytes === '') {
				continue;
			}

			$originalName = trim((string) ($file['original_name'] ?? $file['filename'] ?? ''));
			$safeFilename = dol_sanitizeFileName(basename((string) ($file['filename'] ?? $originalName)));
			if ($safeFilename === '') {
				if ($mimeType === 'application/pdf') {
					$ext = 'pdf';
				} elseif ($mimeType === 'image/png') {
					$ext = 'png';
				} elseif ($mimeType === 'image/webp') {
					$ext = 'webp';
				} else {
					$ext = 'jpg';
				}
				$safeFilename = 'receipt.'.$ext;
			}

			$bytesToWrite = $rawBytes;

			// Resize oversized images down to max 2048px (JPEG quality 80) when PHP GD is available; keep PDFs untouched
			if ($mimeType === 'image/jpeg' || $mimeType === 'image/png' || $mimeType === 'image/webp') {
				$processed = $this->processImageForStorage($rawBytes, $mimeType);
				$bytesToWrite = $processed['bytes'];
				if ($processed['converted_to_jpeg']) {
					$safeFilename = preg_replace('/\.(png|webp)$/i', '.jpg', $safeFilename);
					if (!is_string($safeFilename) || $safeFilename === '') {
						$safeFilename = 'receipt.jpg';
					} elseif (!preg_match('/\.jpe?g$/i', $safeFilename)) {
						$safeFilename .= '.jpg';
					}
				}
			}

			$destFilename = $this->resolveUniqueFilename($uploadDir, $safeFilename);
			$destPath = $uploadDir.'/'.$destFilename;

			$written = file_put_contents($destPath, $bytesToWrite);
			if ($written === false) {
				$warnings[] = $this->translate('DolimateToolErrorAttachmentWriteFailed', $destFilename);
				continue;
			}

			if (function_exists('dolChmod')) {
				dolChmod($destPath);
			}

			// Register in Dolibarr ECM database index
			if (function_exists('addFileIntoDatabaseIndex')) {
				$relDir = $uploadDir;
				if (defined('DOL_DATA_ROOT') && DOL_DATA_ROOT !== '') {
					$relDir = (string) preg_replace('/^'.preg_quote(rtrim(DOL_DATA_ROOT, '/'), '/').'/', '', $relDir);
				}
				$relDir = ltrim($relDir, '/\\');
				if ($entity > 1) {
					$relDir = (string) preg_replace('/^'.preg_quote($entity.'/', '/').'/', '', $relDir);
				}
				addFileIntoDatabaseIndex($relDir, $destFilename, $originalName !== '' ? $originalName : $destFilename, 'uploaded', 0, $invoice);
			}

			$saved[] = $destFilename;
		}

		return array('saved' => $saved, 'warnings' => $warnings);
	}

	/**
	 * Resize a large JPG/PNG image down to max 1800px (JPEG quality 80) if PHP GD is available.
	 *
	 * @param string $rawBytes Raw image bytes
	 * @param string $mimeType Normalized MIME type ('image/jpeg' or 'image/png')
	 * @return array{bytes: string, converted_to_jpeg: bool}
	 */
	private function processImageForStorage(string $rawBytes, string $mimeType): array
	{
		$gdAvailable = function_exists('imagecreatefromstring')
			&& function_exists('imagecreatetruecolor')
			&& function_exists('imagecopyresampled')
			&& function_exists('imagejpeg')
			&& function_exists('imagesx')
			&& function_exists('imagesy');

		if (!$gdAvailable) {
			return array('bytes' => $rawBytes, 'converted_to_jpeg' => false);
		}

		$srcImage = @imagecreatefromstring($rawBytes);
		if ($srcImage === false) {
			return array('bytes' => $rawBytes, 'converted_to_jpeg' => false);
		}

		// Apply EXIF orientation for camera JPEGs before resizing
		if ($mimeType === 'image/jpeg' && function_exists('exif_read_data') && function_exists('imagerotate')) {
			$stream = @fopen('php://memory', 'r+b');
			if ($stream !== false) {
				fwrite($stream, $rawBytes);
				rewind($stream);
				$exif = @exif_read_data($stream);
				fclose($stream);
				if (is_array($exif) && !empty($exif['Orientation'])) {
					$orientation = (int) $exif['Orientation'];
					$rotated = false;
					if ($orientation === 3) {
						$rotated = @imagerotate($srcImage, 180, 0);
					} elseif ($orientation === 6) {
						$rotated = @imagerotate($srcImage, -90, 0);
					} elseif ($orientation === 8) {
						$rotated = @imagerotate($srcImage, 90, 0);
					}
					if ($rotated !== false) {
						$srcImage = $rotated;
					}
				}
			}
		}

		$width = imagesx($srcImage);
		$height = imagesy($srcImage);

		if ($width <= self::MAX_IMAGE_DIMENSION && $height <= self::MAX_IMAGE_DIMENSION) {
			$srcImage = null;
			return array('bytes' => $rawBytes, 'converted_to_jpeg' => false);
		}

		$ratio = min(self::MAX_IMAGE_DIMENSION / $width, self::MAX_IMAGE_DIMENSION / $height);
		$newWidth = max(1, (int) round($width * $ratio));
		$newHeight = max(1, (int) round($height * $ratio));

		$dstImage = imagecreatetruecolor($newWidth, $newHeight);
		if ($dstImage === false) {
			$srcImage = null;
			return array('bytes' => $rawBytes, 'converted_to_jpeg' => false);
		}

		// Fill white background so transparent PNGs convert cleanly to JPEG
		$white = imagecolorallocate($dstImage, 255, 255, 255);
		if ($white !== false) {
			imagefill($dstImage, 0, 0, $white);
		}

		$resampled = imagecopyresampled($dstImage, $srcImage, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
		$srcImage = null;

		if (!$resampled) {
			$dstImage = null;
			return array('bytes' => $rawBytes, 'converted_to_jpeg' => false);
		}

		ob_start();
		$encodedOk = imagejpeg($dstImage, null, self::JPEG_QUALITY);
		$jpegBytes = ob_get_clean();
		$dstImage = null;

		if (!$encodedOk || !is_string($jpegBytes) || $jpegBytes === '') {
			return array('bytes' => $rawBytes, 'converted_to_jpeg' => false);
		}

		return array('bytes' => $jpegBytes, 'converted_to_jpeg' => true);
	}

	/**
	 * Ensure filename does not overwrite an existing file in the target directory.
	 *
	 * @param string $dir      Target directory
	 * @param string $filename Desired sanitized filename
	 * @return string
	 */
	private function resolveUniqueFilename(string $dir, string $filename): string
	{
		if (!file_exists($dir.'/'.$filename)) {
			return $filename;
		}

		$pathInfo = pathinfo($filename);
		$base = (string) ($pathInfo['filename'] ?? 'receipt');
		$ext = isset($pathInfo['extension']) && $pathInfo['extension'] !== ''
			? '.'.$pathInfo['extension']
			: '';

		$counter = 1;
		while (file_exists($dir.'/'.$base.'_'.$counter.$ext)) {
			$counter++;
		}

		return $base.'_'.$counter.$ext;
	}

	/**
	 * Build a relative clickable Dolibarr URL to an object card page.
	 *
	 * @param string               $relativePath Path relative to Dolibarr web root (e.g. '/societe/card.php')
	 * @param array<string, mixed> $params       Query string parameters
	 * @return string
	 */
	private function buildCardUrl(string $relativePath, array $params = array()): string
	{
		$pathWithQuery = empty($params)
			? $relativePath
			: $relativePath.'?'.http_build_query($params);

		return (string) dol_buildpath($pathWithQuery, 1);
	}

	/**
	 * Look up a Dolibarr country rowid from its 2-letter ISO code.
	 *
	 * @param string $countryCode ISO alpha-2 country code (e.g. 'FI')
	 * @return int Country rowid or 0 if not found
	 */
	private function findCountryIdByCode(string $countryCode): int
	{
		$sql = 'SELECT rowid FROM '.$this->db->prefix()."c_country WHERE code = '".$this->db->escape($countryCode)."' AND active = 1";
		$sql .= $this->db->plimit(1);
		$resql = $this->db->query($sql);
		if (!$resql) {
			return 0;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return $obj ? (int) $obj->rowid : 0;
	}

	/**
	 * Parse a YYYY-MM-DD date string into a Dolibarr noon Unix timestamp.
	 *
	 * @param string $dateString Date string in YYYY-MM-DD format
	 * @return int|null Unix timestamp or null if invalid
	 */
	private function parseDateToTimestamp(string $dateString): ?int
	{
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateString, $matches) !== 1) {
			return null;
		}

		$year = (int) $matches[1];
		$month = (int) $matches[2];
		$day = (int) $matches[3];

		if (!checkdate($month, $day, $year)) {
			return null;
		}

		$ts = dol_mktime(12, 0, 0, $month, $day, $year);
		return is_int($ts) ? $ts : null;
	}

	/**
	 * Parse a numeric input defensively (accepts float/int or string with dot or comma decimal).
	 *
	 * @param mixed $value Raw value
	 * @return float|null
	 */
	private function parseNumeric(mixed $value): ?float
	{
		if (is_int($value) || is_float($value)) {
			return (float) $value;
		}
		if (is_string($value)) {
			$normalized = str_replace(array(' ', ','), array('', '.'), trim($value));
			if ($normalized !== '' && is_numeric($normalized)) {
				return (float) $normalized;
			}
		}
		return null;
	}

	/**
	 * Escape a string for safe use inside a SQL LIKE pattern.
	 *
	 * @param string $value Raw search term
	 * @return string
	 */
	private function escapeForLike(string $value): string
	{
		if (method_exists($this->db, 'escapeforlike')) {
			return (string) $this->db->escape($this->db->escapeforlike($value));
		}
		return (string) $this->db->escape($value);
	}

	/**
	 * Extract a readable error string from a Dolibarr CommonObject instance.
	 *
	 * @param object $object Dolibarr object (Societe, FactureFournisseur, etc.)
	 * @return string
	 */
	private function extractObjectError(object $object): string
	{
		$messages = array();
		if (!empty($object->error) && is_string($object->error)) {
			$messages[] = trim($object->error);
		}
		if (!empty($object->errors) && is_array($object->errors)) {
			foreach ($object->errors as $err) {
				if (is_string($err) && trim($err) !== '' && !in_array(trim($err), $messages, true)) {
					$messages[] = trim($err);
				}
			}
		}

		if (empty($messages)) {
			return $this->translate('DolimateErrorUnknown');
		}

		return implode('; ', $messages);
	}

	/**
	 * Translate a language key without HTML entity encoding (safe for JSON tool responses).
	 *
	 * @param string $key     Translation key
	 * @param string ...$args Optional format arguments
	 * @return string
	 */
	private function translate(string $key, string ...$args): string
	{
		return $this->langs->transnoentitiesnoconv($key, ...$args);
	}
}
