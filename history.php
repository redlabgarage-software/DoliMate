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
 * \file    dolimate/history.php
 * \ingroup dolimate
 * \brief   DoliMate AI Assistant conversation history page.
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

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once __DIR__.'/lib/dolimate.lib.php';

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

$entityId = !empty($conf->entity) ? (int) $conf->entity : 1;
$userId = (int) $user->id;
$action = (string) GETPOST('action', 'aZ09');
$confirm = (string) GETPOST('confirm', 'alpha');
$convId = dolimateSanitizeConversationId((string) GETPOST('conv_id', 'alphanohtml'));
$pwaParamRaw = (string) GETPOST('pwa', 'alpha');
$isPwaForced = ($pwaParamRaw === '1');
$pwaQuery = $isPwaForced ? '?pwa=1' : '';
$pwaQueryAmp = $isPwaForced ? '&pwa=1' : '';

/*
 * Actions
 */

// Confirmed CSRF-protected POST deletion (main.inc.php enforces CSRF token on POST)
if ($action === 'confirm_delete' && $confirm === 'yes' && (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') && $convId !== '') {
	$deleted = dolimateDeleteConversation($db, $entityId, $userId, $convId);
	if ($deleted) {
		setEventMessages($langs->trans('DolimateHistoryDeleteSuccess'), null, 'mesgs');
	} else {
		setEventMessages($langs->trans('DolimateHistoryDeleteError'), null, 'errors');
	}

	header('Location: '.$_SERVER['PHP_SELF'].$pwaQuery);
	exit;
}

/*
 * View
 */

$form = new Form($db);
$chatUrl = dol_buildpath('/dolimate/chat.php', 1);
$chatPwaUrl = $chatUrl.'?pwa=1';
$newChatUrl = $chatUrl.'?new=1'.$pwaQueryAmp;
$fullDolibarrUrl = $_SERVER['PHP_SELF'].'?pwa=0';
$manifestUrl = dol_buildpath('/dolimate/manifest.php', 1);
$appleTouchIconUrl = dol_buildpath('/dolimate/img/apple-touch-icon.png', 1);
$icon192Url = dol_buildpath('/dolimate/img/icon-192.png', 1);
$csrfToken = newToken();

if ($isPwaForced) {
	$conf->dol_hide_topmenu = 1;
	$conf->dol_hide_leftmenu = 1;
}

$cssVersion = (int) @filemtime(__DIR__.'/css/chat.css');
$cssHref = dol_buildpath('/dolimate/css/chat.css', 1).'?v='.$cssVersion;
$head = '<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">'."\n"
	.'<link rel="manifest" href="'.dol_escape_htmltag($manifestUrl).'">'."\n"
	.'<link rel="apple-touch-icon" sizes="180x180" href="'.dol_escape_htmltag($appleTouchIconUrl).'">'."\n"
	.'<link rel="icon" type="image/png" sizes="192x192" href="'.dol_escape_htmltag($icon192Url).'">'."\n"
	.'<meta name="apple-mobile-web-app-capable" content="yes">'."\n"
	.'<meta name="mobile-web-app-capable" content="yes">'."\n"
	.'<meta name="apple-mobile-web-app-status-bar-style" content="default">'."\n"
	.'<meta name="apple-mobile-web-app-title" content="DoliMate">'."\n"
	.'<meta name="theme-color" content="#263c5c">'."\n"
	.'<link rel="stylesheet" type="text/css" href="'.dol_escape_htmltag($cssHref).'">'."\n";

$bodyClasses = 'mod-dolimate page-history'.($isPwaForced ? ' dolimate-pwa-mode' : '');
llxHeader($head, $langs->trans('DolimateHistoryTitle'), '', '', 0, 0, array(), array(), '', $bodyClasses);

if ($isPwaForced) {
	print '<div class="dolimate-history-pwa-shell">';
	print '<div class="dolimate-pwa-topbar">';
	print '<div class="dolimate-pwa-topbar-left">';
	print '<span class="dolimate-pwa-brand-icon" aria-hidden="true"><span class="fas fa-history"></span></span>';
	print '<span class="dolimate-pwa-title">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateHistoryTitle')).'</span>';
	print '</div>';
	print '<nav class="dolimate-pwa-actions" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaNavLabel')).'">';
	print '<a href="'.dol_escape_htmltag($chatPwaUrl).'" class="dolimate-pwa-action-btn" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaBackToChatTooltip')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaBackToChat')).'">';
	print '<span class="fas fa-comments" aria-hidden="true"></span>';
	print '<span class="dolimate-pwa-action-label">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaBackToChat')).'</span>';
	print '</a>';
	print '<a href="'.dol_escape_htmltag($newChatUrl).'" class="dolimate-pwa-action-btn" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatNewChatTooltip')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatNewChat')).'">';
	print '<span class="fas fa-plus" aria-hidden="true"></span>';
	print '<span class="dolimate-pwa-action-label">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateChatNewChat')).'</span>';
	print '</a>';
	print '<a href="'.dol_escape_htmltag($fullDolibarrUrl).'" class="dolimate-pwa-action-btn dolimate-pwa-action-erp" title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaFullDolibarrTooltip')).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaFullDolibarr')).'">';
	print '<span class="fas fa-th-large" aria-hidden="true"></span>';
	print '<span class="dolimate-pwa-action-label">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimatePwaFullDolibarr')).'</span>';
	print '</a>';
	print '</nav>';
	print '</div>';
	print '<div class="dolimate-history-pwa-body">';
} else {
	$newChatButton = dolGetButtonTitle($langs->trans('DolimateChatNewChat'), '', 'fa fa-plus-circle', $newChatUrl);
	print load_fiche_titre($langs->trans('DolimateHistoryTitle'), $newChatButton, 'fa-history');
}

if ($action === 'delete' && $convId !== '') {
	print $form->formconfirm(
		$_SERVER['PHP_SELF'].'?conv_id='.urlencode($convId).$pwaQueryAmp,
		$langs->trans('DolimateHistoryDeleteTitle'),
		$langs->trans('DolimateHistoryDeleteConfirm'),
		'confirm_delete',
		'',
		0,
		0
	);
}

$conversations = dolimateListConversations($db, $entityId, $userId, 100, $langs);

if ($conversations === null) {
	print '<div class="error">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateHistoryLoadError')).'</div>';
} else {
	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<th>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateHistoryColTitle')).'</th>';
	print '<th class="nowraponall">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateHistoryColDate')).'</th>';
	print '<th class="center nowraponall">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateHistoryColMessages')).'</th>';
	print '<th class="right nowraponall">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateHistoryColActions')).'</th>';
	print '</tr>';

	if (empty($conversations)) {
		print '<tr class="oddeven">';
		print '<td colspan="4" class="center opacitymedium">';
		print dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateHistoryEmpty'));
		print ' <a href="'.dol_escape_htmltag($newChatUrl).'">'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateHistoryStartChat')).'</a>';
		print '</td>';
		print '</tr>';
	} else {
		foreach ($conversations as $conv) {
			$rowConvId = (string) $conv['conversation_id'];
			$openUrl = $chatUrl.'?conv_id='.urlencode($rowConvId).$pwaQueryAmp;
			$deleteUrl = $_SERVER['PHP_SELF'].'?action=delete&conv_id='.urlencode($rowConvId).'&token='.urlencode($csrfToken).$pwaQueryAmp;
			$dateFormatted = !empty($conv['date_updated'])
				? dol_print_date($db->jdate($conv['date_updated']), 'dayhour')
				: '';

			print '<tr class="oddeven">';
			print '<td>';
			print '<a class="dolimate-history-title-link" href="'.dol_escape_htmltag($openUrl).'">';
			print '<span class="fas fa-comments opacitymedium" aria-hidden="true"></span>';
			print '<span>'.dol_escape_htmltag((string) $conv['title']).'</span>';
			print '</a>';
			print '</td>';
			print '<td class="nowraponall">'.dol_escape_htmltag($dateFormatted).'</td>';
			print '<td class="center nowraponall"><span class="badge">'.((int) $conv['message_count']).'</span></td>';
			print '<td class="right nowraponall">';
			print '<div class="dolimate-history-actions">';
			print '<a class="dolimate-history-btn-open" href="'.dol_escape_htmltag($openUrl).'">';
			print '<span class="fas fa-comments" aria-hidden="true"></span>';
			print '<span>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateHistoryOpen')).'</span>';
			print '</a>';
			print '<a class="dolimate-history-btn-delete" href="'.dol_escape_htmltag($deleteUrl).'">';
			print '<span class="fas fa-trash-alt" aria-hidden="true"></span>';
			print '<span>'.dol_escape_htmltag($langs->transnoentitiesnoconv('DolimateHistoryDelete')).'</span>';
			print '</a>';
			print '</div>';
			print '</td>';
			print '</tr>';
		}
	}

	print '</table>';
	print '</div>';
}

if ($isPwaForced) {
	print '</div>'; // .dolimate-history-pwa-body
	print '</div>'; // .dolimate-history-pwa-shell
}

// End of page
llxFooter();
$db->close();
