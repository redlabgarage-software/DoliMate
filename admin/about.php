<?php
/* Copyright (C) 2004-2017 Laurent Destailleur  <eldy@users.sourceforge.net>
 * Copyright (C) 2026		Elias Kortesalmi
 * Copyright (C) 2024       Frédéric France         <frederic.france@free.fr>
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
 * \file    dolimate/admin/about.php
 * \ingroup dolimate
 * \brief   About page of module Dolimate.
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
require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
require_once '../lib/dolimate.lib.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */

// Translations
$langs->loadLangs(array("errors", "admin", "dolimate@dolimate"));

// Access control
if (!$user->admin) {
	accessforbidden();
}

// Parameters
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');


/*
 * Actions
 */

// None


/*
 * View
 */

$form = new Form($db);

$help_url = '';
$title = "DolimateSetup";

llxHeader('', $langs->trans($title), $help_url, '', 0, 0, '', '', '', 'mod-dolimate page-admin_about');

// Subheader
$linkback = '<a href="'.($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.$langs->trans("BackToModuleList").'</a>';

print load_fiche_titre($langs->trans($title), $linkback, 'title_setup');

// Configuration header
$head = dolimateAdminPrepareHead();
print dol_get_fiche_head($head, 'about', $langs->trans($title), 0, 'dolimate@dolimate');

dol_include_once('/dolimate/core/modules/modDolimate.class.php');
$tmpmodule = new modDolimate($db);

$editorUrl = trim((string) $tmpmodule->editor_url);
if ($editorUrl !== '' && !preg_match('#^https?://#i', $editorUrl)) {
	$editorUrl = 'https://'.$editorUrl;
}
$editorUrlLink = $editorUrl !== ''
	? '<a href="'.dol_escape_htmltag($editorUrl).'" target="_blank" rel="noopener noreferrer">'.dol_escape_htmltag($editorUrl).'</a>'
	: '';
$supportEmail = 'software@redlabgarage.fi';
$supportEmailLink = '<a href="mailto:'.dol_escape_htmltag($supportEmail).'">'.dol_escape_htmltag($supportEmail).'</a>';
$issueTrackerUrl = 'https://github.com/redlabgarage-software/DoliMate/issues';
$issueTrackerLink = '<a href="'.dol_escape_htmltag($issueTrackerUrl).'" target="_blank" rel="noopener noreferrer">'.dol_escape_htmltag($issueTrackerUrl).'</a>';
$gplLink = '<a href="https://www.gnu.org/licenses/gpl-3.0.html" target="_blank" rel="noopener noreferrer">GNU GPLv3+</a>';

$setupUrl = dol_buildpath('/dolimate/admin/setup.php', 1);
$chatUrl = dol_buildpath('/dolimate/chat.php', 1);

print '<style>'
	.'.dolimate-about-readme{margin-top:16px;padding:12px 16px;border:1px solid rgba(38,60,92,0.18);border-radius:4px;}'
	.'.dolimate-about-readme summary{cursor:pointer;font-weight:600;list-style:revert;padding:2px 0;}'
	.'.dolimate-about-readme-body{margin-top:12px;}'
	.'</style>';

// Module information table
print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td class="titlefield">'.$langs->trans('DolimateAboutModuleInfo').'</td>';
print '<td></td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans('DolimateAboutFieldModule').'</td>';
print '<td><strong>'.$langs->trans('ModuleDolimateName').'</strong> — '.$langs->trans('ModuleDolimateDesc').'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans('DolimateAboutFieldVersion').'</td>';
print '<td><span class="badge badge-status4">'.dol_escape_htmltag((string) $tmpmodule->version).'</span></td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans('DolimateAboutFieldAuthor').'</td>';
print '<td>'.dol_escape_htmltag((string) $tmpmodule->editor_name).' (Red Lab Garage Oy)'.($editorUrlLink !== '' ? ' &mdash; '.$editorUrlLink : '').'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans('DolimateAboutFieldSupport').'</td>';
print '<td>'.$supportEmailLink.'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans('DolimateAboutFieldIssueTracker').'</td>';
print '<td>'.$issueTrackerLink.'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans('DolimateAboutFieldLicense').'</td>';
print '<td>'.$langs->trans('DolimateAboutLicenseValue', $gplLink).'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans('DolimateAboutFieldRequirements').'</td>';
print '<td>'.$langs->trans('DolimateAboutRequirementsValue').'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans('DolimateAboutFieldPricingModel').'</td>';
print '<td>'.$langs->trans('DolimateAboutPricingModelValue').'</td>';
print '</tr>';

print '</table>';
print '</div>';

// Quick links
print '<div class="tabsAction">';
print '<a class="butAction" href="'.dol_escape_htmltag($setupUrl).'">'.$langs->trans('DolimateAboutLinkSetup').'</a>';
print '<a class="butAction" href="'.dol_escape_htmltag($chatUrl).'">'.$langs->trans('DolimateAboutLinkChat').'</a>';
print '<a class="butAction" href="#dolimate-about-readme" onclick="var d=document.getElementById(\'dolimate-about-readme\');if(d){d.open=true;}">'.$langs->trans('DolimateAboutLinkDocs').'</a>';
print '</div>';

// Key features overview
$features = array(
	array('fa-columns', 'DolimateAboutFeatureSidePanelTitle', 'DolimateAboutFeatureSidePanelDesc'),
	array('fa-receipt', 'DolimateAboutFeatureOcrTitle', 'DolimateAboutFeatureOcrDesc'),
	array('fa-balance-scale', 'DolimateAboutFeatureAccountingTitle', 'DolimateAboutFeatureAccountingDesc'),
	array('fa-file-invoice', 'DolimateAboutFeatureSalesTitle', 'DolimateAboutFeatureSalesDesc'),
	array('fa-building', 'DolimateAboutFeatureRegistryTitle', 'DolimateAboutFeatureRegistryDesc'),
	array('fa-mobile-alt', 'DolimateAboutFeaturePwaTitle', 'DolimateAboutFeaturePwaDesc'),
);

print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td class="titlefield">'.$langs->trans('DolimateAboutFeaturesTitle').'</td>';
print '<td></td>';
print '</tr>';
foreach ($features as $feature) {
	print '<tr class="oddeven">';
	print '<td><span class="fa '.dol_escape_htmltag($feature[0]).' pictofixedwidth paddingright"></span><strong>'.$langs->trans($feature[1]).'</strong></td>';
	print '<td>'.$langs->trans($feature[2]).'</td>';
	print '</tr>';
}
print '</table>';
print '</div>';

// Full README documentation
print '<details id="dolimate-about-readme" class="dolimate-about-readme">';
print '<summary><span class="fa fa-book paddingright"></span>'.$langs->trans('DolimateAboutReadmeTitle').'</summary>';
print '<div class="dolimate-about-readme-body">';
print $tmpmodule->getDescLong();
print '</div>';
print '</details>';

// Page end
print dol_get_fiche_end();
llxFooter();
$db->close();
