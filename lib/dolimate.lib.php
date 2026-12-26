<?php
/* Copyright (C) 2026		Elias Kortesalmi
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
 * \file    dolimate/lib/dolimate.lib.php
 * \ingroup dolimate
 * \brief   Library files with common functions for Dolimate
 */

/**
 * Prepare admin pages header
 *
 * @return array<array{string,string,string}>
 */
function dolimateAdminPrepareHead()
{
	global $langs, $conf;

	// global $db;
	// $extrafields = new ExtraFields($db);
	// $extrafields->fetch_name_optionals_label('myobject');

	$langs->load("dolimate@dolimate");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/dolimate/admin/setup.php", 1);
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;

	/*
	$head[$h][0] = dol_buildpath("/dolimate/admin/myobject_extrafields.php", 1);
	$head[$h][1] = $langs->trans("ExtraFields");
	$nbExtrafields = (isset($extrafields->attributes['myobject']['label']) && is_countable($extrafields->attributes['myobject']['label'])) ? count($extrafields->attributes['myobject']['label']) : 0;
	if ($nbExtrafields > 0) {
		$head[$h][1] .= '<span class="badge marginleftonlyshort">' . $nbExtrafields . '</span>';
	}
	$head[$h][2] = 'myobject_extrafields';
	$h++;

	$head[$h][0] = dol_buildpath("/dolimate/admin/myobjectline_extrafields.php", 1);
	$head[$h][1] = $langs->trans("ExtraFieldsLines");
	$nbExtrafields = (isset($extrafields->attributes['myobjectline']['label']) && is_countable($extrafields->attributes['myobjectline']['label'])) ? count($extrafields->attributes['myobject']['label']) : 0;
	if ($nbExtrafields > 0) {
		$head[$h][1] .= '<span class="badge marginleftonlyshort">' . $nbExtrafields . '</span>';
	}
	$head[$h][2] = 'myobject_extrafieldsline';
	$h++;
	*/

	$head[$h][0] = dol_buildpath("/dolimate/admin/about.php", 1);
	$head[$h][1] = $langs->trans("About");
	$head[$h][2] = 'about';
	$h++;

	// Show more tabs from modules
	// Entries must be declared in modules descriptor with line
	//$this->tabs = array(
	//	'entity:+tabname:Title:@dolimate:/dolimate/mypage.php?id=__ID__'
	//); // to add new tab
	//$this->tabs = array(
	//	'entity:-tabname:Title:@dolimate:/dolimate/mypage.php?id=__ID__'
	//); // to remove a tab
	complete_head_from_modules($conf, $langs, null, $head, $h, 'dolimate@dolimate');

	complete_head_from_modules($conf, $langs, null, $head, $h, 'dolimate@dolimate', 'remove');

	return $head;
}

/**
 * Validate and sanitize a conversation identifier.
 *
 * @param string $convId Raw conversation identifier
 * @return string Sanitized identifier, or empty string if invalid
 */
function dolimateSanitizeConversationId(string $convId): string
{
	$clean = trim($convId);
	if ($clean === '' || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $clean)) {
		return '';
	}

	return $clean;
}

/**
 * Generate a new random conversation identifier (32 lowercase hex characters).
 *
 * @return string
 */
function dolimateGenerateConversationId(): string
{
	try {
		return bin2hex(random_bytes(16));
	} catch (\Throwable $e) {
		return md5(uniqid('dolimate_', true).mt_rand());
	}
}

/**
 * Build a short conversation title (max 60 characters) from the first user message or attachment.
 *
 * @param string                           $message     First user message text
 * @param array<int, array<string, mixed>> $attachments Optional attachment metadata list
 * @param Translate|null                   $langs       Optional translator for fallback label
 * @return string
 */
function dolimateBuildConversationTitle(string $message, array $attachments = array(), ?Translate $langs = null): string
{
	$collapsed = preg_replace('/\s+/u', ' ', trim($message));
	$title = is_string($collapsed) ? trim($collapsed) : trim($message);

	if ($title === '' && !empty($attachments)) {
		$names = array();
		foreach ($attachments as $att) {
			if (is_array($att)) {
				$name = trim((string) ($att['name'] ?? ($att['filename'] ?? '')));
				if ($name !== '') {
					$names[] = $name;
				}
			} elseif (is_string($att) && trim($att) !== '') {
				$names[] = trim($att);
			}
		}
		if (!empty($names)) {
			$title = $names[0];
			$extraCount = count($names) - 1;
			if ($extraCount > 0) {
				$title .= ' (+'.$extraCount.')';
			}
		}
	}

	if ($title === '') {
		$title = ($langs !== null)
			? $langs->transnoentitiesnoconv('DolimateHistoryUntitledConversation')
			: 'Untitled conversation';
	}

	if (function_exists('mb_strlen') && function_exists('mb_substr')) {
		if (mb_strlen($title, 'UTF-8') > 60) {
			return rtrim(mb_substr($title, 0, 57, 'UTF-8')).'...';
		}
		return $title;
	}

	if (strlen($title) > 60) {
		return rtrim(substr($title, 0, 57)).'...';
	}

	return $title;
}

/**
 * Derive a fallback conversation title from the first user message stored in llx_dolimate_message.
 *
 * @param DoliDB         $db             Dolibarr database handler
 * @param int            $entity         Current entity ID
 * @param int            $userId         Current user ID
 * @param string         $conversationId Conversation identifier
 * @param Translate|null $langs          Optional translator for fallback label
 * @return string
 */
function dolimateGetFirstUserMessageTitle(DoliDB $db, int $entity, int $userId, string $conversationId, ?Translate $langs = null): string
{
	$sql = 'SELECT content, attachments_json'
		.' FROM '.$db->prefix().'dolimate_message'
		.' WHERE entity = '.((int) $entity)
		.' AND fk_user = '.((int) $userId)
		." AND conversation_id = '".$db->escape($conversationId)."'"
		." AND role = 'user'"
		.' ORDER BY rowid ASC'
		.$db->plimit(1);

	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog('DoliMate dolimateGetFirstUserMessageTitle failed: '.$db->lasterror(), LOG_ERR);
		return dolimateBuildConversationTitle('', array(), $langs);
	}

	$content = '';
	$attachments = array();
	if ($obj = $db->fetch_object($resql)) {
		$content = (string) $obj->content;
		if (!empty($obj->attachments_json)) {
			$decoded = json_decode((string) $obj->attachments_json, true);
			if (is_array($decoded)) {
				$attachments = $decoded;
			}
		}
	}
	$db->free($resql);

	return dolimateBuildConversationTitle($content, $attachments, $langs);
}

/**
 * Fetch metadata for a single conversation owned by the current user and entity.
 *
 * @param DoliDB         $db             Dolibarr database handler
 * @param int            $entity         Current entity ID
 * @param int            $userId         Current user ID
 * @param string         $conversationId Conversation identifier
 * @param Translate|null $langs          Optional translator for fallback title
 * @return array<string, mixed>|null Conversation metadata or null if not found
 */
function dolimateGetConversation(DoliDB $db, int $entity, int $userId, string $conversationId, ?Translate $langs = null): ?array
{
	$cleanId = dolimateSanitizeConversationId($conversationId);
	if ($cleanId === '') {
		return null;
	}

	$sql = 'SELECT conversation_id, title, date_creation, date_updated'
		.' FROM '.$db->prefix().'dolimate_conversation'
		.' WHERE entity = '.((int) $entity)
		.' AND fk_user = '.((int) $userId)
		." AND conversation_id = '".$db->escape($cleanId)."'"
		.$db->plimit(1);

	$resql = $db->query($sql);
	if ($resql) {
		$obj = $db->fetch_object($resql);
		$db->free($resql);
		if ($obj) {
			$title = trim((string) $obj->title);
			if ($title === '') {
				$title = dolimateGetFirstUserMessageTitle($db, $entity, $userId, $cleanId, $langs);
			}
			return array(
				'conversation_id' => (string) $obj->conversation_id,
				'title' => $title,
				'date_creation' => (string) $obj->date_creation,
				'date_updated' => (string) $obj->date_updated,
			);
		}
	} else {
		dol_syslog('DoliMate dolimateGetConversation failed: '.$db->lasterror(), LOG_ERR);
	}

	// Fallback for legacy Step 6 messages (e.g. conversation_id = 'default') without a conversation row
	$sqlMsg = 'SELECT COUNT(rowid) AS nb, MIN(date_creation) AS first_date, MAX(date_creation) AS last_date'
		.' FROM '.$db->prefix().'dolimate_message'
		.' WHERE entity = '.((int) $entity)
		.' AND fk_user = '.((int) $userId)
		." AND conversation_id = '".$db->escape($cleanId)."'";

	$resMsg = $db->query($sqlMsg);
	if (!$resMsg) {
		dol_syslog('DoliMate dolimateGetConversation fallback failed: '.$db->lasterror(), LOG_ERR);
		return null;
	}

	$objMsg = $db->fetch_object($resMsg);
	$db->free($resMsg);
	if (!$objMsg || ((int) $objMsg->nb) <= 0) {
		return null;
	}

	return array(
		'conversation_id' => $cleanId,
		'title' => dolimateGetFirstUserMessageTitle($db, $entity, $userId, $cleanId, $langs),
		'date_creation' => (string) $objMsg->first_date,
		'date_updated' => (string) $objMsg->last_date,
	);
}

/**
 * List conversations for the current user and entity, ordered newest first.
 *
 * @param DoliDB         $db     Dolibarr database handler
 * @param int            $entity Current entity ID
 * @param int            $userId Current user ID
 * @param int            $limit  Maximum number of conversations to return
 * @param Translate|null $langs  Optional translator for fallback titles
 * @return array<int, array<string, mixed>>|null Array of conversation summaries, or null on DB error
 */
function dolimateListConversations(DoliDB $db, int $entity, int $userId, int $limit = 100, ?Translate $langs = null): ?array
{
	$sql = 'SELECT m.conversation_id,'
		.' COUNT(m.rowid) AS message_count,'
		.' MIN(m.date_creation) AS first_message_date,'
		.' MAX(m.date_creation) AS last_message_date,'
		.' MAX(c.title) AS title,'
		.' MAX(c.date_updated) AS conv_date_updated'
		.' FROM '.$db->prefix().'dolimate_message AS m'
		.' LEFT JOIN '.$db->prefix().'dolimate_conversation AS c'
		.' ON c.entity = m.entity'
		.' AND c.fk_user = m.fk_user'
		.' AND c.conversation_id = m.conversation_id'
		.' WHERE m.entity = '.((int) $entity)
		.' AND m.fk_user = '.((int) $userId)
		.' GROUP BY m.conversation_id'
		.' ORDER BY COALESCE(MAX(c.date_updated), MAX(m.date_creation)) DESC, MAX(m.rowid) DESC'
		.$db->plimit((int) $limit);

	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog('DoliMate dolimateListConversations failed: '.$db->lasterror(), LOG_ERR);
		return null;
	}

	$conversations = array();
	while ($obj = $db->fetch_object($resql)) {
		$convId = (string) $obj->conversation_id;
		$title = trim((string) $obj->title);
		$dateUpdated = !empty($obj->conv_date_updated)
			? (string) $obj->conv_date_updated
			: (string) $obj->last_message_date;

		$conversations[] = array(
			'conversation_id' => $convId,
			'title' => $title,
			'message_count' => (int) $obj->message_count,
			'date_creation' => (string) $obj->first_message_date,
			'date_updated' => $dateUpdated,
		);
	}
	$db->free($resql);

	// Resolve fallback titles for any legacy conversations lacking a title row
	foreach ($conversations as $idx => $conv) {
		if ($conv['title'] === '') {
			$conversations[$idx]['title'] = dolimateGetFirstUserMessageTitle($db, $entity, $userId, $conv['conversation_id'], $langs);
		}
	}

	return $conversations;
}

/**
 * Fetch the most recently updated conversation for the current user and entity.
 *
 * @param DoliDB         $db     Dolibarr database handler
 * @param int            $entity Current entity ID
 * @param int            $userId Current user ID
 * @param Translate|null $langs  Optional translator for fallback title
 * @return array<string, mixed>|null Latest conversation summary or null if none exists
 */
function dolimateGetLatestConversation(DoliDB $db, int $entity, int $userId, ?Translate $langs = null): ?array
{
	$list = dolimateListConversations($db, $entity, $userId, 1, $langs);
	if (empty($list)) {
		return null;
	}

	return $list[0];
}

/**
 * Ensure the Dolibarr database connection is alive, reconnecting cleanly if it timed out
 * during long-running external API calls (such as YTJ, VIES, or Gemini Search Grounding).
 *
 * @param DoliDB $db Dolibarr database handler (passed by reference and replaced on reconnect)
 * @return bool True if the database connection is alive or was reconnected, false otherwise
 */
function dolimateEnsureDbConnection(DoliDB &$db): bool
{
	$probeOk = false;
	try {
		$res = @$db->query('SELECT 1');
		if ($res) {
			$db->free($res);
			$probeOk = true;
		}
	} catch (\Throwable $e) {
		$probeOk = false;
	}

	if ($probeOk) {
		return true;
	}

	dol_syslog(__FILE__.' DB connection lost; attempting reconnect. Last error: '.$db->lasterror(), LOG_WARNING);

	if (!function_exists('getDoliDBInstance')
		|| empty($GLOBALS['dolibarr_main_db_type'])
		|| empty($GLOBALS['dolibarr_main_db_host'])
	) {
		dol_syslog(__FILE__.' DB error: reconnect unavailable (missing Dolibarr DB configuration globals)', LOG_ERR);
		return false;
	}

	try {
		@$db->close();
	} catch (\Throwable $e) {
		// Ignore close errors on an already dropped socket
	}

	try {
		$newDb = getDoliDBInstance(
			(string) $GLOBALS['dolibarr_main_db_type'],
			(string) $GLOBALS['dolibarr_main_db_host'],
			(string) ($GLOBALS['dolibarr_main_db_user'] ?? ''),
			(string) ($GLOBALS['dolibarr_main_db_pass'] ?? ''),
			(string) ($GLOBALS['dolibarr_main_db_name'] ?? ''),
			(int) ($GLOBALS['dolibarr_main_db_port'] ?? 0)
		);
	} catch (\Throwable $e) {
		dol_syslog(__FILE__.' DB error: reconnect exception: '.$e->getMessage(), LOG_ERR);
		return false;
	}

	if ($newDb && !empty($newDb->connected) && !empty($newDb->database_selected)) {
		$db = $newDb;
		$GLOBALS['db'] = $newDb;
		return true;
	}

	dol_syslog(__FILE__.' DB error: reconnect failed', LOG_ERR);
	return false;
}

/**
 * Detect whether a Dolibarr database table column supports 4-byte UTF-8 (utf8mb4).
 *
 * @param DoliDB $db          Dolibarr database handler
 * @param string $tableSuffix Table name without prefix (e.g. 'dolimate_message')
 * @param string $columnName  Column name (e.g. 'content')
 * @return bool True if 4-byte UTF-8 is supported, false if 3-byte utf8 (or unknown)
 */
function dolimateTableColumnSupportsUtf8mb4(DoliDB $db, string $tableSuffix, string $columnName): bool
{
	static $cache = array();

	$cacheKey = $tableSuffix.'.'.$columnName;
	if (array_key_exists($cacheKey, $cache)) {
		return $cache[$cacheKey];
	}

	// PostgreSQL UTF8 natively supports 4-byte characters
	if (stripos((string) $db->type, 'pgsql') !== false) {
		$cache[$cacheKey] = true;
		return true;
	}

	// Check connection character set first
	$connCharset = '';
	if (!empty($GLOBALS['dolibarr_main_db_character_set'])) {
		$connCharset = (string) $GLOBALS['dolibarr_main_db_character_set'];
	} elseif (!empty($db->forcecharset)) {
		$connCharset = (string) $db->forcecharset;
	}

	if ($connCharset !== '' && stripos($connCharset, 'utf8mb4') === false) {
		$cache[$cacheKey] = false;
		return false;
	}

	// Inspect the actual table column collation on MySQL/MariaDB
	$supports = false;
	try {
		$sql = 'SHOW FULL COLUMNS FROM '.$db->prefix().$tableSuffix." LIKE '".$db->escape($columnName)."'";
		$resql = $db->query($sql);
		if ($resql) {
			$obj = $db->fetch_object($resql);
			$db->free($resql);
			if ($obj && isset($obj->Collation) && stripos((string) $obj->Collation, 'utf8mb4') === 0) {
				$supports = true;
			}
		}
	} catch (\Throwable $e) {
		$supports = false;
	}

	$cache[$cacheKey] = $supports;
	return $supports;
}

/**
 * Sanitize a UTF-8 string for safe database storage, removing NUL bytes, repairing malformed
 * UTF-8 sequences, and optionally stripping 4-byte UTF-8 characters (e.g. emojis) for 3-byte utf8 tables.
 *
 * @param string $value             Raw string value
 * @param bool   $stripFourByteUtf8 Whether to strip 4-byte UTF-8 characters (U+10000..U+10FFFF)
 * @return string
 */
function dolimateSanitizeStringForDb(string $value, bool $stripFourByteUtf8 = false): string
{
	$clean = str_replace("\0", '', $value);

	if (function_exists('iconv')) {
		$converted = @iconv('UTF-8', 'UTF-8//IGNORE', $clean);
		if (is_string($converted)) {
			$clean = $converted;
		}
	} elseif (function_exists('mb_convert_encoding')) {
		$converted = @mb_convert_encoding($clean, 'UTF-8', 'UTF-8');
		if (is_string($converted)) {
			$clean = $converted;
		}
	}

	if ($stripFourByteUtf8) {
		$stripped = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $clean);
		if (is_string($stripped)) {
			$clean = $stripped;
		} else {
			$byteStripped = preg_replace('/[\xF0-\xF7][\x80-\xBF]{3}/', '', $clean);
			if (is_string($byteStripped)) {
				$clean = $byteStripped;
			}
		}
	}

	return $clean;
}

/**
 * Check whether the last database error was caused by an unsupported character encoding
 * (e.g. MySQL error 1366 "Incorrect string value" on 3-byte utf8 columns).
 *
 * @param DoliDB $db Dolibarr database handler
 * @return bool
 */
function dolimateIsCharsetDbError(DoliDB $db): bool
{
	$errno = (string) $db->lasterrno();
	$error = (string) $db->lasterror();

	if (strpos($errno, '1366') !== false) {
		return true;
	}

	return preg_match('/incorrect string value|invalid byte sequence/i', $error) === 1;
}

/**
 * Create or update a conversation metadata row in llx_dolimate_conversation.
 *
 * @param DoliDB $db             Dolibarr database handler
 * @param int    $entity         Current entity ID
 * @param int    $userId         Current user ID
 * @param string $conversationId Conversation identifier
 * @param string $titleIfNew     Title to assign if creating a new row or if existing title is empty
 * @param int    $nowTs          Unix timestamp for creation/update
 * @return string|null Saved conversation title on success, or null on DB error
 */
function dolimateUpsertConversation(DoliDB $db, int $entity, int $userId, string $conversationId, string $titleIfNew, int $nowTs): ?string
{
	$nowSql = "'".$db->idate($nowTs)."'";
	$supportsUtf8mb4 = dolimateTableColumnSupportsUtf8mb4($db, 'dolimate_conversation', 'title');

	$sanitizeTitle = static function (string $rawTitle, bool $stripFourByte): string {
		$sanitized = dolimateSanitizeStringForDb($rawTitle, $stripFourByte);
		if (function_exists('mb_strlen') && function_exists('mb_substr')) {
			if (mb_strlen($sanitized, 'UTF-8') > 250) {
				$sanitized = mb_substr($sanitized, 0, 250, 'UTF-8');
			}
		} elseif (strlen($sanitized) > 250) {
			$sanitized = substr($sanitized, 0, 250);
		}
		return $sanitized;
	};

	$cleanTitleIfNew = $sanitizeTitle($titleIfNew, !$supportsUtf8mb4);

	$sqlCheck = 'SELECT rowid, title'
		.' FROM '.$db->prefix().'dolimate_conversation'
		.' WHERE entity = '.((int) $entity)
		.' AND fk_user = '.((int) $userId)
		." AND conversation_id = '".$db->escape($conversationId)."'"
		.$db->plimit(1);

	$resCheck = $db->query($sqlCheck);
	if (!$resCheck) {
		dol_syslog(__FILE__.' DB error: '.$db->lasterror(), LOG_ERR);
		return null;
	}

	$existing = $db->fetch_object($resCheck);
	$db->free($resCheck);

	if ($existing) {
		$rawFinalTitle = (trim((string) $existing->title) !== '') ? (string) $existing->title : $cleanTitleIfNew;
		$finalTitle = $sanitizeTitle($rawFinalTitle, !$supportsUtf8mb4);

		$sqlUpdate = 'UPDATE '.$db->prefix().'dolimate_conversation'
			." SET title = '".$db->escape($finalTitle)."',"
			.' date_updated = '.$nowSql
			.' WHERE rowid = '.((int) $existing->rowid)
			.' AND entity = '.((int) $entity)
			.' AND fk_user = '.((int) $userId);

		if (!$db->query($sqlUpdate)) {
			if ($supportsUtf8mb4 && dolimateIsCharsetDbError($db)) {
				$finalTitle = $sanitizeTitle($rawFinalTitle, true);
				$sqlRetry = 'UPDATE '.$db->prefix().'dolimate_conversation'
					." SET title = '".$db->escape($finalTitle)."',"
					.' date_updated = '.$nowSql
					.' WHERE rowid = '.((int) $existing->rowid)
					.' AND entity = '.((int) $entity)
					.' AND fk_user = '.((int) $userId);
				if ($db->query($sqlRetry)) {
					return $finalTitle;
				}
			}
			dol_syslog(__FILE__.' DB error: '.$db->lasterror(), LOG_ERR);
			return null;
		}

		return $finalTitle;
	}

	$sqlInsert = 'INSERT INTO '.$db->prefix().'dolimate_conversation'
		.' (conversation_id, entity, fk_user, title, date_creation, date_updated)'
		.' VALUES ('
		."'".$db->escape($conversationId)."', "
		.((int) $entity).', '
		.((int) $userId).', '
		."'".$db->escape($cleanTitleIfNew)."', "
		.$nowSql.', '
		.$nowSql
		.')';

	if (!$db->query($sqlInsert)) {
		if ($supportsUtf8mb4 && dolimateIsCharsetDbError($db)) {
			$cleanTitleIfNew = $sanitizeTitle($titleIfNew, true);
			$sqlRetry = 'INSERT INTO '.$db->prefix().'dolimate_conversation'
				.' (conversation_id, entity, fk_user, title, date_creation, date_updated)'
				.' VALUES ('
				."'".$db->escape($conversationId)."', "
				.((int) $entity).', '
				.((int) $userId).', '
				."'".$db->escape($cleanTitleIfNew)."', "
				.$nowSql.', '
				.$nowSql
				.')';
			if ($db->query($sqlRetry)) {
				return $cleanTitleIfNew;
			}
		}
		dol_syslog(__FILE__.' DB error: '.$db->lasterror(), LOG_ERR);
		return null;
	}

	return $cleanTitleIfNew;
}

/**
 * Delete a single conversation and all its messages for the current user and entity.
 *
 * @param DoliDB $db             Dolibarr database handler
 * @param int    $entity         Current entity ID
 * @param int    $userId         Current user ID
 * @param string $conversationId Conversation identifier
 * @return bool True on success, false on DB error
 */
function dolimateDeleteConversation(DoliDB $db, int $entity, int $userId, string $conversationId): bool
{
	$cleanId = dolimateSanitizeConversationId($conversationId);
	if ($cleanId === '') {
		return false;
	}

	$db->begin();

	$sqlMsg = 'DELETE FROM '.$db->prefix().'dolimate_message'
		.' WHERE entity = '.((int) $entity)
		.' AND fk_user = '.((int) $userId)
		." AND conversation_id = '".$db->escape($cleanId)."'";

	if (!$db->query($sqlMsg)) {
		dol_syslog('DoliMate dolimateDeleteConversation failed to delete messages: '.$db->lasterror(), LOG_ERR);
		$db->rollback();
		return false;
	}

	$sqlConv = 'DELETE FROM '.$db->prefix().'dolimate_conversation'
		.' WHERE entity = '.((int) $entity)
		.' AND fk_user = '.((int) $userId)
		." AND conversation_id = '".$db->escape($cleanId)."'";

	if (!$db->query($sqlConv)) {
		dol_syslog('DoliMate dolimateDeleteConversation failed to delete conversation: '.$db->lasterror(), LOG_ERR);
		$db->rollback();
		return false;
	}

	$db->commit();
	return true;
}
