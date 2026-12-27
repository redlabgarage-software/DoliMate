<?php
/* Copyright (C) 2004-2017  Laurent Destailleur     <eldy@users.sourceforge.net>
 * Copyright (C) 2024       Frédéric France         <frederic.france@free.fr>
 * Copyright (C) 2026       Elias Kortesalmi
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
 * \file    dolimate/admin/setup.php
 * \ingroup dolimate
 * \brief   DoliMate module setup page.
 */

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

// Libraries
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
require_once '../lib/dolimate.lib.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */

// Translations
$langs->loadLangs(array('admin', 'dolimate@dolimate'));

// Access control
if (!$user->admin) {
	accessforbidden();
}

// Initialize hooks
$hookmanager->initHooks(array('dolimatesetup', 'globalsetup'));

// Parameters
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');

$defaultProvider = 'gemini';
$defaultModel = 'gemini-2.5-flash';
$allowedProviders = array(
	'gemini' => $langs->transnoentitiesnoconv('DolimateProviderGemini'),
	'openai' => $langs->transnoentitiesnoconv('DolimateProviderOpenAI'),
);

/**
 * Test connectivity to the configured AI provider using native PHP cURL.
 *
 * @param string $provider Provider identifier ('gemini' or 'openai')
 * @param string $apiKey   Decrypted API key
 * @param string $model    Model name
 * @return array{ok:bool, http_code:int, error:string}
 */
function dolimateTestProviderConnection($provider, $apiKey, $model)
{
	if (!function_exists('curl_init')) {
		return array(
			'ok' => false,
			'http_code' => 0,
			'error' => 'CURL_MISSING',
		);
	}

	$headers = array('Accept: application/json');
	if ($provider === 'openai') {
		$url = 'https://api.openai.com/v1/models/'.rawurlencode($model);
		$headers[] = 'Authorization: Bearer '.$apiKey;
	} else {
		$url = 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model);
		$headers[] = 'x-goog-api-key: '.$apiKey;
	}

	$ch = curl_init($url);
	if ($ch === false) {
		return array(
			'ok' => false,
			'http_code' => 0,
			'error' => 'Unable to initialize cURL session.',
		);
	}

	curl_setopt_array($ch, array(
		CURLOPT_HTTPGET => true,
		CURLOPT_HTTPHEADER => $headers,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT => 15,
		CURLOPT_SSL_VERIFYPEER => true,
	));

	$responseBody = curl_exec($ch);
	$curlErrno = curl_errno($ch);
	$curlError = curl_error($ch);
	$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);

	if ($curlErrno !== 0) {
		return array(
			'ok' => false,
			'http_code' => $httpCode,
			'error' => $curlError,
		);
	}

	if ($httpCode >= 200 && $httpCode < 300) {
		return array(
			'ok' => true,
			'http_code' => $httpCode,
			'error' => '',
		);
	}

	$errorDetail = '';
	if (is_string($responseBody) && $responseBody !== '') {
		$decoded = json_decode($responseBody, true);
		if (is_array($decoded) && !empty($decoded['error']['message'])) {
			$errorDetail = (string) $decoded['error']['message'];
		}
	}

	return array(
		'ok' => false,
		'http_code' => $httpCode,
		'error' => $errorDetail,
	);
}


/*
 * Actions
 */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	if ($action === 'save') {
		$error = 0;

		$provider = GETPOST('dolimate_ai_provider', 'aZ09');
		if (!array_key_exists($provider, $allowedProviders)) {
			$provider = $defaultProvider;
		}

		$model = trim(GETPOST('dolimate_ai_model', 'alphanohtml'));
		if ($model === '') {
			$model = $defaultModel;
		}

		$rawApiKey = trim(GETPOST('dolimate_ai_api_key', 'none'));
		$tagAiRecords = (GETPOSTISSET('dolimate_tag_ai_records') && (int) GETPOST('dolimate_tag_ai_records', 'int') === 0) ? 0 : 1;
		$supplierInvoiceAccounting = (GETPOSTISSET('dolimate_supplier_invoice_accounting') && (int) GETPOST('dolimate_supplier_invoice_accounting', 'int') > 0) ? 1 : 0;
		$floatingWidget = (GETPOSTISSET('dolimate_floating_widget') && (int) GETPOST('dolimate_floating_widget', 'int') === 0) ? 0 : 1;

		$resProvider = dolibarr_set_const($db, 'DOLIMATE_AI_PROVIDER', $provider, 'chaine', 0, '', $conf->entity);
		if (!($resProvider > 0)) {
			$error++;
		}

		$resModel = dolibarr_set_const($db, 'DOLIMATE_AI_MODEL', $model, 'chaine', 0, '', $conf->entity);
		if (!($resModel > 0)) {
			$error++;
		}

		$resTagAi = dolibarr_set_const($db, 'DOLIMATE_TAG_AI_RECORDS', (string) $tagAiRecords, 'chaine', 0, '', $conf->entity);
		if (!($resTagAi > 0)) {
			$error++;
		}

		$resSupplierInvoiceAccounting = dolibarr_set_const($db, 'DOLIMATE_SUPPLIER_INVOICE_ACCOUNTING', (string) $supplierInvoiceAccounting, 'chaine', 0, '', $conf->entity);
		if (!($resSupplierInvoiceAccounting > 0)) {
			$error++;
		}

		$resFloatingWidget = dolibarr_set_const($db, 'DOLIMATE_FLOATING_WIDGET', (string) $floatingWidget, 'chaine', 0, '', $conf->entity);
		if (!($resFloatingWidget > 0)) {
			$error++;
		}

		if ($rawApiKey !== '') {
			$encryptedKey = dolEncrypt($rawApiKey);
			$resKey = dolibarr_set_const($db, 'DOLIMATE_AI_API_KEY', $encryptedKey, 'chaine', 0, '', $conf->entity);
			if (!($resKey > 0)) {
				$error++;
			}
		}

		if (!$error) {
			setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
		} else {
			setEventMessages($langs->trans('Error'), null, 'errors');
		}
	} elseif ($action === 'test_connection') {
		$savedProvider = getDolGlobalString('DOLIMATE_AI_PROVIDER', $defaultProvider);
		if (!array_key_exists($savedProvider, $allowedProviders)) {
			$savedProvider = $defaultProvider;
		}

		$savedModel = getDolGlobalString('DOLIMATE_AI_MODEL', $defaultModel);
		if ($savedModel === '') {
			$savedModel = $defaultModel;
		}

		$encryptedApiKey = getDolGlobalString('DOLIMATE_AI_API_KEY');
		$decryptedApiKey = $encryptedApiKey !== '' ? trim(dolDecrypt($encryptedApiKey)) : '';

		if ($decryptedApiKey === '') {
			setEventMessages($langs->trans('DolimateErrorApiKeyMissing'), null, 'errors');
		} else {
			$testResult = dolimateTestProviderConnection($savedProvider, $decryptedApiKey, $savedModel);
			$providerLabel = $allowedProviders[$savedProvider];

			if ($testResult['ok']) {
				setEventMessages(
					$langs->trans('DolimateTestConnectionSuccess', $providerLabel, $savedModel),
					null,
					'mesgs'
				);
			} elseif ($testResult['error'] === 'CURL_MISSING') {
				setEventMessages($langs->trans('DolimateErrorCurlMissing'), null, 'errors');
			} else {
				$detail = $testResult['error'] !== '' ? $testResult['error'] : $langs->transnoentitiesnoconv('DolimateErrorUnknown');
				setEventMessages(
					$langs->trans('DolimateTestConnectionError', $providerLabel, (string) $testResult['http_code'], $detail),
					null,
					'errors'
				);
			}
		}
	}
}


/*
 * View
 */

$form = new Form($db);

$currentProvider = getDolGlobalString('DOLIMATE_AI_PROVIDER', $defaultProvider);
if (!array_key_exists($currentProvider, $allowedProviders)) {
	$currentProvider = $defaultProvider;
}
$currentModel = getDolGlobalString('DOLIMATE_AI_MODEL', $defaultModel);
if ($currentModel === '') {
	$currentModel = $defaultModel;
}
$hasSavedApiKey = getDolGlobalString('DOLIMATE_AI_API_KEY') !== '';
$currentTagAiRecords = getDolGlobalInt('DOLIMATE_TAG_AI_RECORDS', 1) ? 1 : 0;
$currentSupplierInvoiceAccounting = getDolGlobalInt('DOLIMATE_SUPPLIER_INVOICE_ACCOUNTING', 0) ? 1 : 0;
$currentFloatingWidget = getDolGlobalInt('DOLIMATE_FLOATING_WIDGET', 1) ? 1 : 0;

$fallbackModelsByProvider = array(
	'gemini' => array(
		'gemini-2.5-flash',
		'gemini-2.5-pro',
		'gemini-2.0-flash',
	),
	'openai' => array(
		'gpt-4o-mini',
		'gpt-4o',
		'o3-mini',
	),
);

$initialModels = isset($fallbackModelsByProvider[$currentProvider]) ? $fallbackModelsByProvider[$currentProvider] : array($defaultModel);
if (!in_array($currentModel, $initialModels, true)) {
	array_unshift($initialModels, $currentModel);
}

$help_url = '';
$title = 'DolimateSetup';

llxHeader('', $langs->trans($title), $help_url, '', 0, 0, '', '', '', 'mod-dolimate page-admin');

// Subheader
$linkback = '<a href="'.($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($langs->trans($title), $linkback, 'title_setup');

// Configuration header
$head = dolimateAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans($title), -1, 'dolimate@dolimate');

print '<span class="opacitymedium">'.$langs->trans('DolimateSetupPage').'</span><br><br>';

// Collapsible Quick Start & API Key Guide (expanded automatically until an API key is configured)
$geminiKeyLink = '<a href="https://aistudio.google.com/apikey" target="_blank" rel="noopener noreferrer">aistudio.google.com/apikey</a>';
$openaiKeyLink = '<a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer">platform.openai.com/api-keys</a>';
print '<style>'
	.'.dolimate-setup-guide{margin:0 0 18px 0;padding:12px 16px;border:1px solid rgba(38,60,92,0.22);border-left:4px solid var(--colortextlink, #263c5c);border-radius:4px;background:rgba(38,60,92,0.03);}'
	.'.dolimate-setup-guide summary{cursor:pointer;font-weight:600;list-style:revert;padding:2px 0;}'
	.'.dolimate-setup-guide-body{margin-top:10px;line-height:1.55;}'
	.'.dolimate-setup-guide-body p{margin:0 0 8px 0;}'
	.'.dolimate-setup-guide-body ol{margin:6px 0 0 20px;padding:0;}'
	.'.dolimate-setup-guide-body li{margin-bottom:8px;}'
	.'.dolimate-setup-guide-body ul{margin:6px 0 0 18px;padding:0;list-style-type:disc;}'
	.'.dolimate-setup-guide-body ul li{margin-bottom:4px;}'
	.'.dolimate-setup-guide-note{margin:10px 0 0 0;padding:8px 12px;border-radius:4px;background:rgba(38,60,92,0.05);border:1px solid rgba(38,60,92,0.12);}'
	.'</style>';
print '<details class="dolimate-setup-guide"'.(!$hasSavedApiKey ? ' open' : '').'>';
print '<summary><span class="fa fa-info-circle paddingright"></span>'.$langs->trans('DolimateSetupGuideTitle').'</summary>';
print '<div class="dolimate-setup-guide-body">';
print '<p class="opacitymedium">'.$langs->trans('DolimateSetupGuideIntro').'</p>';
print '<ol>';
print '<li><strong>'.$langs->trans('DolimateSetupGuideStepGeminiTitle').'</strong> — '.$langs->trans('DolimateSetupGuideStepGeminiDesc', $geminiKeyLink).'</li>';
print '<li><strong>'.$langs->trans('DolimateSetupGuideStepOpenAITitle').'</strong> — '.$langs->trans('DolimateSetupGuideStepOpenAIDesc', $openaiKeyLink).'</li>';
print '<li><strong>'.$langs->trans('DolimateSetupGuideStepActivateTitle').'</strong>';
print '<ul>';
print '<li>'.$langs->trans('DolimateSetupGuideStepActivateSave', $langs->transnoentitiesnoconv('Save'), $langs->transnoentitiesnoconv('DolimateRefreshModels'), $langs->transnoentitiesnoconv('DolimateTestConnection')).'</li>';
print '<li>'.$langs->trans('DolimateSetupGuideStepActivatePerms', $langs->transnoentitiesnoconv('DolimatePermChatRead')).'</li>';
print '<li>'.$langs->trans('DolimateSetupGuideStepActivatePwa').'</li>';
print '</ul>';
print '</li>';
print '</ol>';
print '<div class="dolimate-setup-guide-note">';
print '<strong><span class="fa fa-check-circle paddingright"></span>'.$langs->trans('DolimateSetupGuideRecommendedModelTitle').'</strong> — '.$langs->trans('DolimateSetupGuideRecommendedModelDesc', $langs->transnoentitiesnoconv('DolimateRefreshModels'));
print '</div>';
print '</div>';
print '</details>';

// Settings form
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
if (!empty($backtopage)) {
	print '<input type="hidden" name="backtopage" value="'.dol_escape_htmltag($backtopage).'">';
}

print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td class="titlefield">'.$langs->trans('Parameter').'</td>';
print '<td>'.$langs->trans('Value').'</td>';
print '</tr>';

// AI Provider
print '<tr class="oddeven">';
print '<td>';
print $form->textwithpicto($langs->trans('DolimateAIProvider'), $langs->trans('DolimateAIProviderTooltip'));
print '</td>';
print '<td>';
print $form->selectarray('dolimate_ai_provider', $allowedProviders, $currentProvider, 0, 0, 0, '', 0, 0, 0, '', 'minwidth200');
print '</td>';
print '</tr>';

// Encrypted API Key (never display the raw saved key)
print '<tr class="oddeven">';
print '<td>';
print $form->textwithpicto($langs->trans('DolimateAIApiKey'), $langs->trans('DolimateAIApiKeyTooltip'));
print '</td>';
print '<td>';
print '<input type="password" name="dolimate_ai_api_key" id="dolimate_ai_api_key" class="minwidth300" value="" autocomplete="new-password" placeholder="'.dol_escape_htmltag($langs->transnoentitiesnoconv($hasSavedApiKey ? 'DolimateAIApiKeyPlaceholderSaved' : 'DolimateAIApiKeyPlaceholderEmpty')).'">';
print '<br><span class="opacitymedium small">';
print $langs->trans($hasSavedApiKey ? 'DolimateAIApiKeyConfigured' : 'DolimateAIApiKeyNotConfigured');
print '</span>';
print '</td>';
print '</tr>';

// Model Name
print '<tr class="oddeven">';
print '<td>';
print $form->textwithpicto($langs->trans('DolimateAIModel'), $langs->trans('DolimateAIModelTooltip'));
print '</td>';
print '<td>';
print '<select name="dolimate_ai_model" id="dolimate_ai_model" class="flat minwidth300">';
foreach ($initialModels as $modelOption) {
	$selectedAttr = ($modelOption === $currentModel) ? ' selected="selected"' : '';
	print '<option value="'.dol_escape_htmltag($modelOption).'"'.$selectedAttr.'>'.dol_escape_htmltag($modelOption).'</option>';
}
print '</select>';
print ' <button type="button" id="dolimate_refresh_models" class="button smallpaddingimp">'.$langs->trans('DolimateRefreshModels').'</button>';
print '<br><span id="dolimate_models_status" class="opacitymedium small"></span>';
print '</td>';
print '</tr>';

// Tag AI-created financial records
print '<tr class="oddeven">';
print '<td>';
print $form->textwithpicto($langs->trans('DolimateTagAiRecords'), $langs->trans('DolimateTagAiRecordsTooltip'));
print '</td>';
print '<td>';
print $form->selectyesno('dolimate_tag_ai_records', $currentTagAiRecords, 1);
print '<br><span class="opacitymedium small">';
print $langs->trans('DolimateTagAiRecordsHelp');
print '</span>';
print '</td>';
print '</tr>';

// Inline supplier invoice accounting binding
print '<tr class="oddeven">';
print '<td>';
print $form->textwithpicto($langs->trans('DolimateSupplierInvoiceAccounting'), $langs->trans('DolimateSupplierInvoiceAccountingTooltip'));
print '</td>';
print '<td>';
print $form->selectyesno('dolimate_supplier_invoice_accounting', $currentSupplierInvoiceAccounting, 1);
print '<br><span class="opacitymedium small">';
print $langs->trans('DolimateSupplierInvoiceAccountingHelp');
print '</span>';
print '</td>';
print '</tr>';

// Global floating widget side panel
print '<tr class="oddeven">';
print '<td>';
print $form->textwithpicto($langs->trans('DolimateFloatingWidget'), $langs->trans('DolimateFloatingWidgetTooltip'));
print '</td>';
print '<td>';
print $form->selectyesno('dolimate_floating_widget', $currentFloatingWidget, 1);
print '<br><span class="opacitymedium small">';
print $langs->trans('DolimateFloatingWidgetHelp');
print '</span>';
print '</td>';
print '</tr>';

print '</table>';
print '</div>';

print '<div class="tabsAction">';
print '<input type="submit" class="button button-save" value="'.$langs->trans('Save').'">';
print '</div>';
print '</form>';

// Test Connection form
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="test_connection">';
if (!empty($backtopage)) {
	print '<input type="hidden" name="backtopage" value="'.dol_escape_htmltag($backtopage).'">';
}
print '<div class="tabsAction">';
print '<input type="submit" class="butAction" value="'.$langs->trans('DolimateTestConnection').'">';
print '</div>';
print '</form>';

// Page end
print dol_get_fiche_end();

// Client-side dynamic model loader
$ajaxModelsUrl = dol_buildpath('/dolimate/ajax/get_models.php', 1);
$jsConfig = array(
	'ajaxUrl' => $ajaxModelsUrl,
	'token' => newToken(),
	'hasSavedApiKey' => $hasSavedApiKey,
	'savedModel' => $currentModel,
	'fallbackModels' => $fallbackModelsByProvider,
	'i18n' => array(
		'loading' => $langs->transnoentitiesnoconv('DolimateModelsLoading'),
		'loaded' => $langs->transnoentitiesnoconv('DolimateModelsLoaded'),
		'empty' => $langs->transnoentitiesnoconv('DolimateModelsEmpty'),
		'error' => $langs->transnoentitiesnoconv('DolimateErrorUnknown'),
	),
);

print '<script type="text/javascript">'."\n";
print '(function() {'."\n";
print '	var cfg = '.json_encode($jsConfig).';'."\n";
print '	var providerEl = document.getElementById("dolimate_ai_provider");'."\n";
print '	var apiKeyEl = document.getElementById("dolimate_ai_api_key");'."\n";
print '	var modelEl = document.getElementById("dolimate_ai_model");'."\n";
print '	var refreshBtn = document.getElementById("dolimate_refresh_models");'."\n";
print '	var statusEl = document.getElementById("dolimate_models_status");'."\n";
print '	if (!providerEl || !modelEl || !refreshBtn || !statusEl) { return; }'."\n";
print ''."\n";
print '	function setStatus(message, isError) {'."\n";
print '		statusEl.textContent = message || "";'."\n";
print '		statusEl.className = isError ? "error small" : "opacitymedium small";'."\n";
print '	}'."\n";
print ''."\n";
print '	function populateSelect(models, preferredValue) {'."\n";
print '		var list = Array.isArray(models) ? models.slice() : [];'."\n";
print '		var target = preferredValue || modelEl.value || cfg.savedModel;'."\n";
print '		if (target && list.indexOf(target) === -1) {'."\n";
print '			list.unshift(target);'."\n";
print '		}'."\n";
print '		modelEl.innerHTML = "";'."\n";
print '		for (var i = 0; i < list.length; i++) {'."\n";
print '			var opt = document.createElement("option");'."\n";
print '			opt.value = list[i];'."\n";
print '			opt.textContent = list[i];'."\n";
print '			if (list[i] === target) {'."\n";
print '				opt.selected = true;'."\n";
print '			}'."\n";
print '			modelEl.appendChild(opt);'."\n";
print '		}'."\n";
print '	}'."\n";
print ''."\n";
print '	function fetchModels(keepCurrentSelection) {'."\n";
print '		var provider = providerEl.value || "gemini";'."\n";
print '		var typedKey = apiKeyEl ? apiKeyEl.value.trim() : "";'."\n";
print '		var currentSelection = keepCurrentSelection ? (modelEl.value || cfg.savedModel) : "";'."\n";
print ''."\n";
print '		refreshBtn.disabled = true;'."\n";
print '		setStatus(cfg.i18n.loading, false);'."\n";
print ''."\n";
print '		var formData = new URLSearchParams();'."\n";
print '		formData.append("token", cfg.token);'."\n";
print '		formData.append("provider", provider);'."\n";
print '		if (typedKey !== "") {'."\n";
print '			formData.append("api_key", typedKey);'."\n";
print '		}'."\n";
print ''."\n";
print '		fetch(cfg.ajaxUrl, {'."\n";
print '			method: "POST",'."\n";
print '			credentials: "same-origin",'."\n";
print '			headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },'."\n";
print '			body: formData.toString()'."\n";
print '		})'."\n";
print '		.then(function(response) { return response.json(); })'."\n";
print '		.then(function(data) {'."\n";
print '			if (!data || !data.ok) {'."\n";
print '				setStatus((data && data.error) ? data.error : cfg.i18n.error, true);'."\n";
print '				return;'."\n";
print '			}'."\n";
print '			if (!data.models || data.models.length === 0) {'."\n";
print '				setStatus(cfg.i18n.empty, true);'."\n";
print '				return;'."\n";
print '			}'."\n";
print '			var preferred = currentSelection;'."\n";
print '			if (!preferred) {'."\n";
print '				var defaults = cfg.fallbackModels[provider] || [];'."\n";
print '				if (cfg.savedModel && data.models.indexOf(cfg.savedModel) !== -1) {'."\n";
print '					preferred = cfg.savedModel;'."\n";
print '				} else if (defaults.length > 0 && data.models.indexOf(defaults[0]) !== -1) {'."\n";
print '					preferred = defaults[0];'."\n";
print '				} else {'."\n";
print '					preferred = data.models[0];'."\n";
print '				}'."\n";
print '			}'."\n";
print '			populateSelect(data.models, preferred);'."\n";
print '			setStatus(cfg.i18n.loaded.replace("%s", String(data.models.length)), false);'."\n";
print '		})'."\n";
print '		.catch(function() {'."\n";
print '			setStatus(cfg.i18n.error, true);'."\n";
print '		})'."\n";
print '		.finally(function() {'."\n";
print '			refreshBtn.disabled = false;'."\n";
print '		});'."\n";
print '	}'."\n";
print ''."\n";
print '	function onProviderChange() {'."\n";
print '		var provider = providerEl.value || "gemini";'."\n";
print '		var defaults = cfg.fallbackModels[provider] || [];'."\n";
print '		var preferred = (cfg.savedModel && defaults.indexOf(cfg.savedModel) !== -1) ? cfg.savedModel : (defaults[0] || cfg.savedModel);'."\n";
print '		populateSelect(defaults, preferred);'."\n";
print '		setStatus("", false);'."\n";
print '		var hasTypedKey = apiKeyEl && apiKeyEl.value.trim() !== "";'."\n";
print '		if (hasTypedKey || cfg.hasSavedApiKey) {'."\n";
print '			fetchModels(false);'."\n";
print '		}'."\n";
print '	}'."\n";
print ''."\n";
print '	refreshBtn.addEventListener("click", function() {'."\n";
print '		fetchModels(true);'."\n";
print '	});'."\n";
print ''."\n";
print '	if (window.jQuery) {'."\n";
print '		window.jQuery(providerEl).on("change", onProviderChange);'."\n";
print '	} else {'."\n";
print '		providerEl.addEventListener("change", onProviderChange);'."\n";
print '	}'."\n";
print '})();'."\n";
print '</script>'."\n";

llxFooter();
$db->close();
