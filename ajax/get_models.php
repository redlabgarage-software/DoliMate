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
 * \file    dolimate/ajax/get_models.php
 * \ingroup dolimate
 * \brief   AJAX endpoint to fetch available AI models from the selected provider.
 */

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
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	http_response_code(500);
	header('Content-Type: application/json; charset=UTF-8');
	echo json_encode(array('ok' => false, 'error' => 'Include of main fails', 'models' => array()));
	exit;
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

header('Content-Type: application/json; charset=UTF-8');

$langs->loadLangs(array('admin', 'dolimate@dolimate'));

// Access control: administrators only
if (empty($user->admin)) {
	http_response_code(403);
	echo json_encode(array(
		'ok' => false,
		'error' => $langs->transnoentitiesnoconv('NotEnoughPermissions'),
		'models' => array(),
	));
	exit;
}

// Require POST so CSRF token is validated by main.inc.php and API keys are never passed in URLs
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	http_response_code(405);
	echo json_encode(array(
		'ok' => false,
		'error' => 'Method Not Allowed',
		'models' => array(),
	));
	exit;
}

if (!function_exists('curl_init')) {
	echo json_encode(array(
		'ok' => false,
		'error' => $langs->transnoentitiesnoconv('DolimateErrorCurlMissing'),
		'models' => array(),
	));
	exit;
}

$provider = GETPOST('provider', 'aZ09');
if (!in_array($provider, array('gemini', 'openai'), true)) {
	$provider = 'gemini';
}

// Prefer API key typed in the form; fall back to saved encrypted key
$apiKey = trim(GETPOST('api_key', 'none'));
if ($apiKey === '') {
	$encryptedApiKey = getDolGlobalString('DOLIMATE_AI_API_KEY');
	if ($encryptedApiKey !== '') {
		$apiKey = trim(dolDecrypt($encryptedApiKey));
	}
}

if ($apiKey === '') {
	echo json_encode(array(
		'ok' => false,
		'error' => $langs->transnoentitiesnoconv('DolimateErrorApiKeyMissingForModels'),
		'models' => array(),
	));
	exit;
}

$headers = array('Accept: application/json');
if ($provider === 'openai') {
	$url = 'https://api.openai.com/v1/models';
	$headers[] = 'Authorization: Bearer '.$apiKey;
} else {
	$url = 'https://generativelanguage.googleapis.com/v1beta/models?key='.rawurlencode($apiKey);
}

$ch = curl_init($url);
if ($ch === false) {
	echo json_encode(array(
		'ok' => false,
		'error' => $langs->transnoentitiesnoconv('DolimateErrorUnknown'),
		'models' => array(),
	));
	exit;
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
	echo json_encode(array(
		'ok' => false,
		'error' => $langs->transnoentitiesnoconv('DolimateModelsFetchError', (string) $httpCode, $curlError),
		'models' => array(),
	));
	exit;
}

$decoded = is_string($responseBody) ? json_decode($responseBody, true) : null;

if ($httpCode < 200 || $httpCode >= 300) {
	$detail = '';
	if (is_array($decoded) && !empty($decoded['error']['message'])) {
		$detail = (string) $decoded['error']['message'];
	} else {
		$detail = $langs->transnoentitiesnoconv('DolimateErrorUnknown');
	}
	echo json_encode(array(
		'ok' => false,
		'error' => $langs->transnoentitiesnoconv('DolimateModelsFetchError', (string) $httpCode, $detail),
		'models' => array(),
	));
	exit;
}

$models = array();

if ($provider === 'gemini') {
	if (is_array($decoded) && !empty($decoded['models']) && is_array($decoded['models'])) {
		foreach ($decoded['models'] as $modelItem) {
			if (!is_array($modelItem) || empty($modelItem['name'])) {
				continue;
			}
			$methods = !empty($modelItem['supportedGenerationMethods']) && is_array($modelItem['supportedGenerationMethods'])
				? $modelItem['supportedGenerationMethods']
				: array();
			if (!in_array('generateContent', $methods, true)) {
				continue;
			}
			$modelId = preg_replace('/^models\//', '', (string) $modelItem['name']);
			if ($modelId !== '') {
				$models[] = $modelId;
			}
		}
	}
} else {
	// OpenAI: keep relevant text/chat models and exclude audio/realtime/tts/whisper/embedding/image models
	if (is_array($decoded) && !empty($decoded['data']) && is_array($decoded['data'])) {
		foreach ($decoded['data'] as $modelItem) {
			if (!is_array($modelItem) || empty($modelItem['id'])) {
				continue;
			}
			$modelId = (string) $modelItem['id'];
			if (!preg_match('/^(gpt-|o1|o3|o4)/i', $modelId)) {
				continue;
			}
			if (preg_match('/(audio|realtime|tts|whisper|embedding|image|transcribe|dall-e)/i', $modelId)) {
				continue;
			}
			$models[] = $modelId;
		}
	}
}

$models = array_values(array_unique($models));
sort($models, SORT_NATURAL | SORT_FLAG_CASE);

echo json_encode(array(
	'ok' => true,
	'models' => $models,
	'count' => count($models),
));
exit;
