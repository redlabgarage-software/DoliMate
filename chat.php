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
 * \file    dolimate/chat.php
 * \ingroup dolimate
 * \brief   DoliMate AI Assistant chat interface page.
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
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
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once __DIR__.'/lib/dolimate.lib.php';
require_once __DIR__.'/class/aiservice.class.php';

/**
 * @var Conf      $conf
 * @var DoliDB    $db
 * @var Translate $langs
 * @var User      $user
 */

// Load translations
$langs->loadLangs(array('dolimate@dolimate'));

// Security checks: module enabled, internal user, and module permissions
if (!isModEnabled('dolimate')) {
	accessforbidden($langs->trans('DolimateChatErrorModuleDisabled'));
}
if (!empty($user->socid)) {
	accessforbidden();
}
if (!$user->admin && !$user->hasRight('dolimate', 'chat', 'read')) {
	accessforbidden();
}

$aiService = new AIService($db, $langs);
$isConfigured = $aiService->isConfigured();
$providerKey = $aiService->getProvider();
$providerLabel = ($providerKey === AIService::PROVIDER_OPENAI)
	? $langs->transnoentitiesnoconv('DolimateProviderOpenAI')
	: $langs->transnoentitiesnoconv('DolimateProviderGemini');
$modelName = $aiService->getModel();

$csrfToken = newToken();
$ajaxUrl = dol_buildpath('/dolimate/ajax/chat.php', 1);
$chatUrl = dol_buildpath('/dolimate/chat.php', 1);
$historyUrl = dol_buildpath('/dolimate/history.php', 1);
$setupUrl = dol_buildpath('/dolimate/admin/setup.php', 1);
$manifestUrl = dol_buildpath('/dolimate/manifest.php', 1);
$swUrl = dol_buildpath('/dolimate/sw.js', 1);
$swScope = rtrim(dol_buildpath('/dolimate/', 1), '/').'/';
$appleTouchIconUrl = dol_buildpath('/dolimate/img/apple-touch-icon.png', 1);
$icon192Url = dol_buildpath('/dolimate/img/icon-192.png', 1);

$isEmbedMode = ((int) GETPOST('embed', 'int') === 1);
$pwaParamRaw = (string) GETPOST('pwa', 'alpha');
$isPwaForced = (!$isEmbedMode && $pwaParamRaw === '1');
$isPwaDisabled = ($pwaParamRaw === '0');
$pwaParamValue = $isPwaForced ? '1' : ($isPwaDisabled ? '0' : '');

$entityId = !empty($conf->entity) ? (int) $conf->entity : 1;
$userId = (int) $user->id;
$isNewChat = (GETPOSTINT('new') === 1);
$requestedConvId = dolimateSanitizeConversationId((string) GETPOST('conv_id', 'alphanohtml'));
$activeConvId = '';
$activeConvTitle = '';
$convNotFound = false;

if (!$isNewChat) {
	if ($requestedConvId !== '') {
		$conv = dolimateGetConversation($db, $entityId, $userId, $requestedConvId, $langs);
		if ($conv !== null) {
			$activeConvId = (string) $conv['conversation_id'];
			$activeConvTitle = (string) $conv['title'];
		} else {
			$convNotFound = true;
		}
	} else {
		$latestConv = dolimateGetLatestConversation($db, $entityId, $userId, $langs);
		if ($latestConv !== null) {
			$activeConvId = (string) $latestConv['conversation_id'];
			$activeConvTitle = (string) $latestConv['title'];
		}
	}
}

$historyPwaUrl = $historyUrl.'?pwa=1';
$fullDolibarrUrl = $chatUrl.'?pwa=0'.($activeConvId !== '' ? '&conv_id='.urlencode($activeConvId) : '');

$clientConfig = array(
	'ajaxUrl' => $ajaxUrl,
	'chatUrl' => $chatUrl,
	'historyUrl' => $historyUrl,
	'swUrl' => $swUrl,
	'swScope' => $swScope,
	'pwaParam' => $pwaParamValue,
	'isEmbed' => $isEmbedMode,
	'token' => $csrfToken,
	'conversationId' => $activeConvId,
	'conversationTitle' => $activeConvTitle,
	'maxFileSize' => 10 * 1024 * 1024,
	'maxTotalUploadSize' => 20 * 1024 * 1024,
	'maxFiles' => 10,
	'maxPreCompressionImageSize' => 50 * 1024 * 1024,
	'isConfigured' => $isConfigured,
	'i18n' => array(
		'chatTitle' => $langs->transnoentitiesnoconv('DolimateChatTitle'),
		'senderUser' => $langs->transnoentitiesnoconv('DolimateChatSenderUser'),
		'senderAssistant' => $langs->transnoentitiesnoconv('ModuleDolimateName'),
		'thinking' => $langs->transnoentitiesnoconv('DolimateChatThinking'),
		'loadingHistory' => $langs->transnoentitiesnoconv('DolimateChatLoadingHistory'),
		'confirmClearChat' => $langs->transnoentitiesnoconv('DolimateChatClearConfirm'),
		'errorEmptyMessage' => $langs->transnoentitiesnoconv('DolimateChatErrorEmptyMessage'),
		'errorInvalidFileType' => $langs->transnoentitiesnoconv('DolimateChatErrorInvalidFileType'),
		'errorFileEmpty' => $langs->transnoentitiesnoconv('DolimateChatErrorFileEmpty'),
		'errorFileTooLarge' => $langs->transnoentitiesnoconv('DolimateChatErrorFileTooLarge', '10 MB'),
		'errorTooManyFiles' => $langs->transnoentitiesnoconv('DolimateChatErrorTooManyFiles', '10'),
		'errorTotalSizeTooLarge' => $langs->transnoentitiesnoconv('DolimateChatErrorTotalSizeTooLarge', '20 MB'),
		'errorCompressionFailed' => $langs->transnoentitiesnoconv('DolimateChatErrorCompressionFailed', '%s'),
		'errorMicUnsupported' => $langs->transnoentitiesnoconv('DolimateChatErrorMicUnsupported'),
		'errorMicPermissionDenied' => $langs->transnoentitiesnoconv('DolimateChatErrorMicPermissionDenied'),
		'errorMicNotFound' => $langs->transnoentitiesnoconv('DolimateChatErrorMicNotFound'),
		'errorMicStartFailed' => $langs->transnoentitiesnoconv('DolimateChatErrorMicStartFailed'),
		'errorMicEmpty' => $langs->transnoentitiesnoconv('DolimateChatErrorMicEmpty'),
		'errorNetwork' => $langs->transnoentitiesnoconv('DolimateChatErrorNetwork'),
		'errorOffline' => $langs->transnoentitiesnoconv('DolimateChatErrorOffline'),
		'errorTimeout' => $langs->transnoentitiesnoconv('DolimateChatErrorTimeout'),
		'errorServer' => $langs->transnoentitiesnoconv('DolimateChatErrorServer', '%s'),
		'errorInvalidResponse' => $langs->transnoentitiesnoconv('DolimateChatErrorInvalidResponse'),
		'errorUnexpected' => $langs->transnoentitiesnoconv('DolimateChatErrorUnexpected'),
		'errorHistoryLoad' => $langs->transnoentitiesnoconv('DolimateChatErrorHistoryLoad'),
		'errorClearChat' => $langs->transnoentitiesnoconv('DolimateChatErrorClearFailed'),
		'removeAttachment' => $langs->transnoentitiesnoconv('DolimateChatRemoveAttachment'),
		'previewAttachment' => $langs->transnoentitiesnoconv('DolimateChatPreviewAttachment'),
		'previewAudio' => $langs->transnoentitiesnoconv('DolimateChatPreviewAudio'),
		'closePreview' => $langs->transnoentitiesnoconv('DolimateChatClosePreview'),
		'openInNewTab' => $langs->transnoentitiesnoconv('DolimateChatOpenInNewTab'),
		'compressing' => $langs->transnoentitiesnoconv('DolimateChatCompressing'),
		'recordVoice' => $langs->transnoentitiesnoconv('DolimateChatRecordVoice'),
		'recording' => $langs->transnoentitiesnoconv('DolimateChatRecording'),
		'stopRecording' => $langs->transnoentitiesnoconv('DolimateChatStopRecording'),
		'cancelRecording' => $langs->transnoentitiesnoconv('DolimateChatCancelRecording'),
		'takePhoto' => $langs->transnoentitiesnoconv('DolimateChatTakePhoto'),
		'takePhotoTooltip' => $langs->transnoentitiesnoconv('DolimateChatTakePhotoTooltip'),
		'contextDetach' => $langs->transnoentitiesnoconv('DolimateContextDetach'),
		'contextCurrentPage' => $langs->transnoentitiesnoconv('DolimateContextCurrentPage'),
		'contextListSuffix' => $langs->transnoentitiesnoconv('DolimateContextListSuffix'),
		'contextGenericList' => $langs->transnoentitiesnoconv('DolimateContextGenericList'),
		'contextElements' => array(
			'invoice_supplier' => $langs->transnoentitiesnoconv('DolimateContextElementInvoiceSupplier'),
			'facture' => $langs->transnoentitiesnoconv('DolimateContextElementCustomerInvoice'),
			'societe' => $langs->transnoentitiesnoconv('DolimateContextElementThirdparty'),
			'propal' => $langs->transnoentitiesnoconv('DolimateContextElementProposal'),
			'commande' => $langs->transnoentitiesnoconv('DolimateContextElementOrder'),
			'order_supplier' => $langs->transnoentitiesnoconv('DolimateContextElementSupplierOrder'),
			'product' => $langs->transnoentitiesnoconv('DolimateContextElementProduct'),
			'project' => $langs->transnoentitiesnoconv('DolimateContextElementProject'),
			'contact' => $langs->transnoentitiesnoconv('DolimateContextElementContact'),
			'contrat' => $langs->transnoentitiesnoconv('DolimateContextElementContract'),
			'expensereport' => $langs->transnoentitiesnoconv('DolimateContextElementExpenseReport'),
			'bank_account' => $langs->transnoentitiesnoconv('DolimateContextElementBankAccount'),
			'accounting' => $langs->transnoentitiesnoconv('DolimateContextElementAccounting'),
			'ticket' => $langs->transnoentitiesnoconv('DolimateContextElementTicket'),
		),
		'contextListElements' => array(
			'invoice_supplier' => $langs->transnoentitiesnoconv('DolimateContextListInvoiceSupplier'),
			'facture' => $langs->transnoentitiesnoconv('DolimateContextListCustomerInvoice'),
			'societe' => $langs->transnoentitiesnoconv('DolimateContextListThirdparty'),
			'propal' => $langs->transnoentitiesnoconv('DolimateContextListProposal'),
			'commande' => $langs->transnoentitiesnoconv('DolimateContextListOrder'),
			'order_supplier' => $langs->transnoentitiesnoconv('DolimateContextListSupplierOrder'),
			'product' => $langs->transnoentitiesnoconv('DolimateContextListProduct'),
			'project' => $langs->transnoentitiesnoconv('DolimateContextListProject'),
			'contact' => $langs->transnoentitiesnoconv('DolimateContextListContact'),
			'contrat' => $langs->transnoentitiesnoconv('DolimateContextListContract'),
			'expensereport' => $langs->transnoentitiesnoconv('DolimateContextListExpenseReport'),
			'bank_account' => $langs->transnoentitiesnoconv('DolimateContextListBankAccount'),
			'accounting' => $langs->transnoentitiesnoconv('DolimateContextListAccounting'),
			'ticket' => $langs->transnoentitiesnoconv('DolimateContextListTicket'),
		),
	),
);

/*
 * View
 */

if ($isPwaForced || $isEmbedMode) {
	$conf->dol_hide_topmenu = 1;
	$conf->dol_hide_leftmenu = 1;
}

$cssVersion = (int) @filemtime(__DIR__.'/css/chat.css');
$jsVersion = (int) @filemtime(__DIR__.'/js/chat.js');
$cssHref = dol_buildpath('/dolimate/css/chat.css', 1).'?v='.$cssVersion;
$jsSrc = dol_buildpath('/dolimate/js/chat.js', 1).'?v='.$jsVersion;
$head = '<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">'."\n"
	.'<link rel="icon" type="image/png" sizes="192x192" href="'.dol_escape_htmltag($icon192Url).'">'."\n"
	.'<meta name="apple-mobile-web-app-capable" content="yes">'."\n"
	.'<meta name="mobile-web-app-capable" content="yes">'."\n"
	.'<meta name="apple-mobile-web-app-status-bar-style" content="default">'."\n"
	.'<meta name="theme-color" content="#263c5c">'."\n"
	.'<link rel="stylesheet" type="text/css" href="'.dol_escape_htmltag($cssHref).'">'."\n"
	.'<script defer src="'.dol_escape_htmltag($jsSrc).'"></script>'."\n";

$bodyClasses = 'mod-dolimate page-chat'.($isEmbedMode ? ' dolimate-embed-mode' : ($isPwaForced ? ' dolimate-pwa-mode' : ''));

ob_start();
llxHeader($head, $langs->trans('DolimateChatTitle'), '', '', 0, 0, array(), array(), '', $bodyClasses);
$headerHtml = ob_get_clean();

if (is_string($headerHtml)) {
	// Remove Dolibarr core manifest and Apple PWA tags so DoliMate's tags are the only ones in <head>
	$cleanedHeaderHtml = preg_replace(
		array(
			'/<link\b[^>]*\brel=["\']manifest["\'][^>]*>\s*/i',
			'/<link\b[^>]*\brel=["\']apple-touch-icon(?:-precomposed)?["\'][^>]*>\s*/i',
			'/<meta\b[^>]*\bname=["\']apple-mobile-web-app-title["\'][^>]*>\s*/i',
		),
		'',
		$headerHtml
	);
	if (is_string($cleanedHeaderHtml)) {
		$headerHtml = $cleanedHeaderHtml;
	}

	$pwaHeadTags = '<link rel="manifest" href="'.dol_escape_htmltag($manifestUrl).'">'."\n"
		.'<link rel="apple-touch-icon" sizes="180x180" href="'.dol_escape_htmltag($appleTouchIconUrl).'">'."\n"
		.'<meta name="apple-mobile-web-app-title" content="DoliMate">'."\n";

	$injectCount = 0;
	$updatedHeaderHtml = preg_replace_callback(
		'/<\/head>/i',
		static function ($matches) use ($pwaHeadTags) {
			return $pwaHeadTags.$matches[0];
		},
		$headerHtml,
		1,
		$injectCount
	);
	if (is_string($updatedHeaderHtml) && $injectCount > 0) {
		$headerHtml = $updatedHeaderHtml;
	}

	echo $headerHtml;
}

print '<div class="dolimate-chat-wrapper" id="dolimate-chat-app">';

if (!$isConfigured) {
	print '<div class="warning dolimate-chat-config-warning">';
	print dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateAIErrorNotConfigured'));
	if ($user->admin) {
		$setupTargetAttr = $isEmbedMode ? ' target="_top"' : '';
		print ' <a href="'.dol_escape_htmltag($setupUrl).'"'.$setupTargetAttr.'>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatOpenSetup')).'</a>';
	}
	print '</div>';
}

if ($convNotFound) {
	print '<div class="warning dolimate-chat-config-warning">';
	print dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatConversationNotFound'));
	print '</div>';
}

$headerDisplayTitle = ($activeConvTitle !== '') ? $activeConvTitle : $langs->transnoentitiesnoconv('DolimateChatTitle');

print '<div class="dolimate-chat-card">';

// Compact mobile top bar (visible only in PWA standalone mode)
print '<div class="dolimate-pwa-topbar" id="dolimate-pwa-topbar">';
print '<div class="dolimate-pwa-topbar-left">';
print '<span class="dolimate-pwa-brand-icon" aria-hidden="true"><span class="fas fa-robot"></span></span>';
print '<span class="dolimate-pwa-title" id="dolimate-pwa-header-title">'.dol_escape_htmltag($headerDisplayTitle).'</span>';
print '</div>';
print '<nav class="dolimate-pwa-actions" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaNavLabel')).'">';
print '<button type="button" id="dolimate-pwa-new-chat-btn" class="dolimate-pwa-action-btn" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatNewChatTooltip')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatNewChat')).'">';
print '<span class="fas fa-plus" aria-hidden="true"></span>';
print '<span class="dolimate-pwa-action-label">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatNewChat')).'</span>';
print '</button>';
print '<a href="'.dol_escape_htmltag($historyPwaUrl).'" id="dolimate-pwa-history-link" class="dolimate-pwa-action-btn" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaHistoryTooltip')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaHistory')).'">';
print '<span class="fas fa-history" aria-hidden="true"></span>';
print '<span class="dolimate-pwa-action-label">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaHistory')).'</span>';
print '</a>';
print '<a href="'.dol_escape_htmltag($fullDolibarrUrl).'" id="dolimate-pwa-full-erp-link" class="dolimate-pwa-action-btn dolimate-pwa-action-erp" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaFullDolibarrTooltip')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaFullDolibarr')).'">';
print '<span class="fas fa-th-large" aria-hidden="true"></span>';
print '<span class="dolimate-pwa-action-label">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaFullDolibarr')).'</span>';
print '</a>';
print '</nav>';
print '</div>';

// Header bar
print '<div class="dolimate-chat-header">';
print '<div class="dolimate-chat-header-left">';
print '<span class="dolimate-chat-header-icon" aria-hidden="true"><span class="fas fa-robot"></span></span>';
print '<div class="dolimate-chat-header-meta">';
print '<h2 class="dolimate-chat-header-title" id="dolimate-chat-header-title">'.dol_escape_htmltag($headerDisplayTitle).'</h2>';
print '<span class="dolimate-chat-header-badge">'.dol_escape_htmltag($providerLabel.' · '.$modelName).'</span>';
print '</div>';
print '</div>';
print '<div class="dolimate-chat-header-actions">';
print '<button type="button" id="dolimate-new-chat-btn" class="dolimate-btn-new-chat" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatNewChatTooltip')).'">';
print '<span class="fas fa-plus" aria-hidden="true"></span>';
print '<span>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatNewChat')).'</span>';
print '</button>';
print '<button type="button" id="dolimate-clear-chat-btn" class="dolimate-btn-clear-chat" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatClearChatTooltip')).'"'.($activeConvId === '' ? ' disabled' : '').'>';
print '<span class="fas fa-trash-alt" aria-hidden="true"></span>';
print '<span>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatClearChat')).'</span>';
print '</button>';
print '</div>';
print '</div>';

// Messages container
print '<div class="dolimate-chat-messages" id="dolimate-chat-messages" role="log" aria-live="polite">';

print '<div class="dolimate-chat-empty dolimate-hidden" id="dolimate-chat-empty">';
print '<div class="dolimate-chat-empty-icon" aria-hidden="true"><span class="fas fa-comments"></span></div>';
print '<h3>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatWelcomeTitle')).'</h3>';
print '<p>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatWelcomeDesc')).'</p>';
print '</div>';

// Loading indicator (hidden by default)
print '<div class="dolimate-chat-loading dolimate-hidden" id="dolimate-chat-loading" role="status">';
print '<span class="dolimate-typing-dots" aria-hidden="true"><span></span><span></span><span></span></span>';
print '<span id="dolimate-chat-loading-text">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatThinking')).'</span>';
print '</div>';

print '</div>'; // .dolimate-chat-messages

// Error alert bar (hidden by default)
print '<div class="dolimate-chat-error dolimate-hidden" id="dolimate-chat-error" role="alert">';
print '<div class="dolimate-chat-error-content">';
print '<span class="fas fa-exclamation-circle" aria-hidden="true"></span>';
print '<span id="dolimate-chat-error-text"></span>';
print '</div>';
print '<button type="button" class="dolimate-chat-error-close" id="dolimate-chat-error-close" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatDismissError')).'">&times;</button>';
print '</div>';

// Composer form
print '<form id="dolimate-chat-form" class="dolimate-chat-composer" enctype="multipart/form-data">';
print '<input type="hidden" name="token" value="'.dol_escape_htmltag($csrfToken).'">';

// Active page context pill (shown in embed mode when parent page context is available)
print '<div class="dolimate-context-pill dolimate-hidden" id="dolimate-context-pill" role="status">';
print '<span class="dolimate-context-pill-icon" aria-hidden="true"><span class="fas fa-compass"></span></span>';
print '<span class="dolimate-context-pill-text" id="dolimate-context-pill-text"></span>';
print '<button type="button" class="dolimate-context-pill-close" id="dolimate-context-pill-close" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateContextDetach')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateContextDetach')).'">&times;</button>';
print '</div>';

// Active voice recording indicator bar (hidden unless recording)
print '<div class="dolimate-recording-bar dolimate-hidden" id="dolimate-recording-bar" role="status" aria-live="polite">';
print '<div class="dolimate-recording-status">';
print '<span class="dolimate-recording-dot" aria-hidden="true"></span>';
print '<span class="dolimate-recording-label">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatRecording')).'</span>';
print '<span class="dolimate-recording-timer" id="dolimate-recording-timer">00:00</span>';
print '</div>';
print '<div class="dolimate-recording-actions">';
print '<button type="button" id="dolimate-recording-stop" class="dolimate-btn-rec-stop" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatStopRecording')).'">';
print '<span class="fas fa-stop" aria-hidden="true"></span>';
print '<span>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatStopRecording')).'</span>';
print '</button>';
print '<button type="button" id="dolimate-recording-cancel" class="dolimate-btn-rec-cancel" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatCancelRecording')).'">';
print '<span class="fas fa-times" aria-hidden="true"></span>';
print '<span>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatCancelRecording')).'</span>';
print '</button>';
print '</div>';
print '</div>';

// Image compression status indicator (hidden unless compressing)
print '<div class="dolimate-compressing-status dolimate-hidden" id="dolimate-compressing-status" role="status" aria-live="polite">';
print '<span class="fas fa-spinner fa-spin" aria-hidden="true"></span>';
print '<span>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatCompressing')).'</span>';
print '</div>';

// Multi-file attachments preview strip (hidden until files are added)
print '<div class="dolimate-attachments-strip dolimate-hidden" id="dolimate-attachments-strip" role="list"></div>';

print '<div class="dolimate-composer-row">';
print '<input type="file" id="dolimate-file-input" name="attachments[]" multiple class="dolimate-file-input" accept=".jpg,.jpeg,.png,.webp,.pdf,.m4a,.mp4,.webm,.ogg,.oga,.mp3,.wav,.aac,.flac,image/jpeg,image/png,image/webp,application/pdf,audio/*">';
print '<input type="file" id="dolimate-camera-input" class="dolimate-file-input" accept="image/*" capture="environment">';
print '<button type="button" id="dolimate-attach-btn" class="dolimate-btn-attach" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatAttachFile')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatAttachFile')).'">';
print '<span class="fas fa-paperclip" aria-hidden="true"></span>';
print '</button>';
print '<button type="button" id="dolimate-camera-btn" class="dolimate-btn-camera" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatTakePhotoTooltip')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatTakePhoto')).'">';
print '<span class="fas fa-camera" aria-hidden="true"></span>';
print '</button>';
print '<button type="button" id="dolimate-mic-btn" class="dolimate-btn-mic" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatRecordVoice')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatRecordVoice')).'">';
print '<span class="fas fa-microphone" aria-hidden="true"></span>';
print '</button>';
print '<textarea id="dolimate-message-input" name="message" class="dolimate-message-input" rows="1" placeholder="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatPlaceholder')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatPlaceholder')).'"></textarea>';
print '<button type="submit" id="dolimate-send-btn" class="dolimate-btn-send" disabled>';
print '<span class="fas fa-paper-plane" aria-hidden="true"></span>';
print '<span class="dolimate-btn-send-label">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatSend')).'</span>';
print '</button>';
print '</div>';

print '<div class="dolimate-composer-footer">';
print '<div class="dolimate-composer-hint">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatInputHint')).'</div>';
print '<div class="dolimate-quality-control" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatQualityTooltip')).'">';
print '<label for="dolimate-quality-select" class="dolimate-quality-label">';
print '<span class="fas fa-compress-arrows-alt" aria-hidden="true"></span>';
print '<span>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatQualityLabel')).':</span>';
print '</label>';
print '<select id="dolimate-quality-select" class="dolimate-quality-select" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatQualityLabel')).'">';
print '<option value="receipt" selected>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatQualityReceipt')).'</option>';
print '<option value="high">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatQualityHigh')).'</option>';
print '</select>';
print '</div>';
print '</div>';
print '</form>';

print '</div>'; // .dolimate-chat-card
print '</div>'; // .dolimate-chat-wrapper

// Attachment & internal link preview modal overlay (hidden by default)
print '<div class="dolimate-preview-modal dolimate-hidden" id="dolimate-preview-modal" role="dialog" aria-modal="true" aria-labelledby="dolimate-preview-modal-title">';
print '<div class="dolimate-preview-dialog" id="dolimate-preview-modal-dialog">';
print '<div class="dolimate-preview-header">';
print '<span class="dolimate-preview-title" id="dolimate-preview-modal-title"></span>';
print '<div class="dolimate-preview-actions">';
print '<a href="#" target="_blank" rel="noopener noreferrer" class="dolimate-preview-open-tab dolimate-hidden" id="dolimate-preview-modal-open-tab" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatOpenInNewTab')).'">';
print '<span class="fas fa-external-link-alt" aria-hidden="true"></span>';
print '<span>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatOpenInNewTab')).'</span>';
print '</a>';
print '<button type="button" class="dolimate-preview-close" id="dolimate-preview-modal-close" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatClosePreview')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatClosePreview')).'">';
print '<span class="fas fa-times" aria-hidden="true"></span>';
print '<span>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatClosePreview')).'</span>';
print '</button>';
print '</div>';
print '</div>';
print '<div class="dolimate-preview-body" id="dolimate-preview-modal-body"></div>';
print '</div>';
print '</div>';

// Non-executable JSON config for chat.js (CSP-friendly)
$encodedConfig = json_encode($clientConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
print '<script type="application/json" id="dolimate-chat-config">'.(is_string($encodedConfig) ? $encodedConfig : '{}').'</script>';

// End of page
llxFooter();
$db->close();
