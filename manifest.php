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
 * \file    dolimate/manifest.php
 * \ingroup dolimate
 * \brief   Dynamic Web App Manifest (PWA) for DoliMate.
 */

ob_start();

if (!defined('NOLOGIN')) {
	define('NOLOGIN', 1);
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', 1);
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', 1);
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', 1);
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', 1);
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', 1);
}
if (!defined('NOREQUIRESOC')) {
	define('NOREQUIRESOC', 1);
}
if (!defined('NOREQUIRETRAN')) {
	define('NOREQUIRETRAN', 1);
}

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
	http_response_code(500);
	exit;
}

$basePath = rtrim(dol_buildpath('/dolimate/', 1), '/').'/';
$startUrl = dol_buildpath('/dolimate/chat.php?pwa=1', 1);
$scopeUrl = rtrim(dol_buildpath('/', 1), '/').'/';

$manifest = array(
	'id' => $startUrl,
	'name' => 'DoliMate',
	'short_name' => 'DoliMate',
	'description' => 'DoliMate AI Assistant for Dolibarr ERP',
	'start_url' => $startUrl,
	'scope' => $scopeUrl,
	'display' => 'standalone',
	'orientation' => 'any',
	'theme_color' => '#263c5c',
	'background_color' => '#ffffff',
	'icons' => array(
		array(
			'src' => $basePath.'img/icon-192.png',
			'sizes' => '192x192',
			'type' => 'image/png',
			'purpose' => 'any',
		),
		array(
			'src' => $basePath.'img/icon-512.png',
			'sizes' => '512x512',
			'type' => 'image/png',
			'purpose' => 'any',
		),
		array(
			'src' => $basePath.'img/icon-512.png',
			'sizes' => '512x512',
			'type' => 'image/png',
			'purpose' => 'maskable',
		),
		array(
			'src' => $basePath.'img/icon.svg',
			'sizes' => 'any',
			'type' => 'image/svg+xml',
			'purpose' => 'any',
		),
	),
);

while (ob_get_level() > 0) {
	ob_end_clean();
}

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$encoded = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
echo is_string($encoded) ? $encoded : '{}';

if (isset($db) && is_object($db) && method_exists($db, 'close')) {
	$db->close();
}
exit;
