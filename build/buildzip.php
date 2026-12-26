#!/usr/bin/env php
<?php
/**
 * buildzip.php
 *
 * Copyright (c) 2023-2025 Eric Seigne <eric.seigne@cap-rel.fr>
 * Copyright (c) 2026      Red Lab Garage Oy (Elias Kortesalmi)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/*
 * CLI script to build a clean, Dolistore-compliant ZIP package
 * (`build/module_dolimate-<version>.zip`) with `dolimate/` as the root folder.
 */

ini_set('memory_limit', '256M');

// ============================================= configuration

/**
 * Explicit whitelist of module directories and root files to include in the release archive.
 *
 * @var string[]
 */
$listOfModuleContent = [
	'admin',
	'ajax',
	'class',
	'core',
	'css',
	'img',
	'js',
	'langs',
	'lib',
	'sql',
	'COPYING',
	'ChangeLog.md',
	'README.md',
	'sw.js',
	'*.php',
];

/**
 * Regex patterns matched against both file/directory basenames and module-relative paths.
 * Any matching file or directory is strictly excluded from the release ZIP.
 *
 * @var string[]
 */
$exclude_list = [
	'/^\.git$/i',
	'/^\.gitignore$/i',
	'/^\.gitattributes$/i',
	'/^\.vscode$/i',
	'/^\.tx$/i',
	'/^\.idea$/i',
	'/^\.env($|\.)/i',
	'/^\.DS_Store$/i',
	'/^Thumbs\.db$/i',
	'/^_reference$/i',
	'/^node_modules$/i',
	'/^PLAN\.MD$/i',
	'/^DEV\.md$/i',
	'/^modulebuilder\.txt$/i',
	'/^build$/i',
	'/^test$/i',
	'/^img\/README\.md$/i',
	'/\.zip$/i',
	'/\.log$/i',
	'/\.tmp$/i',
	'/\.bak$/i',
	'/\.swp$/i',
	'/~$/',
	'/\.js\.map$/i',
];

// ============================================= end of configuration

/**
 * Auto-detect module name and version from core/modules/mod*.class.php.
 *
 * @param string $moduleRoot Absolute path to the module root directory
 * @return array{0: string, 1: string} [moduleName, moduleVersion]
 */
function detectModule(string $moduleRoot): array
{
	$name = '';
	$version = '';
	$tab = glob($moduleRoot . '/core/modules/mod*.class.php');
	if ($tab === false || count($tab) === 0) {
		fwrite(STDERR, "[fail] Error on auto detect: no mod*.class.php file found in core/modules\n");
		exit(1);
	}
	if (count($tab) > 1) {
		fwrite(STDERR, "[fail] Error: more than one mod*.class.php file found in core/modules\n");
		exit(3);
	}

	$file = $tab[0];
	if (preg_match('/mod(?<mod>[A-Za-z0-9_]+)\.class\.php$/', basename($file), $matches)) {
		$name = strtolower($matches['mod']);
	}

	echo "Extract metadata from " . basename($file) . "\n";
	if (!file_exists($file) || $name === '') {
		fwrite(STDERR, "[fail] Error detecting module name from $file\n");
		exit(2);
	}

	$contents = file_get_contents($file);
	if ($contents === false) {
		fwrite(STDERR, "[fail] Error reading $file\n");
		exit(4);
	}

	$pattern = "/^.*\\\$this->version\\s*=\\s*'(?<version>[^']+)'\\s*;.*\$/m";
	if (preg_match($pattern, $contents, $matches)) {
		$version = trim($matches['version']);
	}

	if ($version === '' || version_compare($version, '0.0.1', '<')) {
		fwrite(STDERR, "[fail] Error auto-extracting module version from $file\n");
		exit(4);
	}

	echo "Module name = $name, version = $version\n";
	return [$name, $version];
}

/**
 * Delete a directory recursively.
 *
 * @param string $dir Directory path to delete
 * @return bool True on success
 */
function delTree(string $dir): bool
{
	if (!is_dir($dir)) {
		return true;
	}
	$entries = scandir($dir);
	if ($entries === false) {
		return false;
	}
	foreach (array_diff($entries, ['.', '..']) as $file) {
		$path = $dir . '/' . $file;
		if (is_dir($path) && !is_link($path)) {
			delTree($path);
		} else {
			secureUnlink($path);
		}
	}
	return rmdir($dir);
}

/**
 * Remove a file with verification.
 *
 * @param string $path Full file path to delete
 * @return bool True on success
 */
function secureUnlink(string $path): bool
{
	if (file_exists($path) || is_link($path)) {
		if (unlink($path)) {
			clearstatcache(true, $path);
			if (file_exists($path)) {
				fwrite(STDERR, "[fail] unlink of $path failed!\n");
				exit(5);
			}
		} else {
			fwrite(STDERR, "[fail] unlink of $path failed!\n");
			exit(6);
		}
	}
	return true;
}

/**
 * Create a directory and verify it exists.
 *
 * @param string $path Directory path to create
 * @return bool True on success
 */
function mkdirAndCheck(string $path): bool
{
	if (is_dir($path)) {
		return true;
	}
	if (mkdir($path, 0755, true)) {
		clearstatcache(true, $path);
		if (is_dir($path)) {
			return true;
		}
	}
	fwrite(STDERR, "[fail] Error creating directory: $path\n");
	exit(7);
}

/**
 * Check whether a file or directory matches any exclusion pattern.
 *
 * @param string $basename     File or directory name
 * @param string $relativePath Path relative to the module root (using forward slashes)
 * @return bool True if excluded
 */
function is_excluded(string $basename, string $relativePath = ''): bool
{
	global $exclude_list;

	$normalizedRel = ltrim(str_replace('\\', '/', $relativePath), '/');
	foreach ($exclude_list as $pattern) {
		if (preg_match($pattern, $basename) === 1) {
			echo " - exclude $normalizedRel\n";
			return true;
		}
		if ($normalizedRel !== '' && preg_match($pattern, $normalizedRel) === 1) {
			echo " - exclude $normalizedRel\n";
			return true;
		}
	}
	return false;
}

/**
 * Recursively copy allowed module files and directories while enforcing exclusions.
 *
 * @param string $src          Source file or directory path
 * @param string $dst          Destination file or directory path
 * @param string $relativePath Path relative to module root
 * @return bool True on success
 */
function rcopy(string $src, string $dst, string $relativePath): bool
{
	$basename = basename($src);
	if (is_excluded($basename, $relativePath)) {
		return true;
	}

	if (is_dir($src)) {
		mkdirAndCheck($dst);
		$entries = scandir($src);
		if ($entries === false) {
			return false;
		}
		sort($entries, SORT_STRING);
		foreach ($entries as $file) {
			if ($file === '.' || $file === '..') {
				continue;
			}
			$childRel = $relativePath === '' ? $file : $relativePath . '/' . $file;
			if (!rcopy($src . '/' . $file, $dst . '/' . $file, $childRel)) {
				return false;
			}
		}
	} elseif (is_file($src)) {
		if (!copy($src, $dst)) {
			return false;
		}
	}

	return true;
}

/**
 * Add a staging directory recursively into a ZipArchive in deterministic sorted order.
 *
 * @param string     $folder     Directory to add
 * @param ZipArchive $zip        Open ZipArchive instance
 * @param string     $rootPrefix Absolute staging root prefix ending with '/'
 * @param int        $fileCount  Running count of archived files (by reference)
 * @return bool True on success
 */
function zipDir(string $folder, ZipArchive $zip, string $rootPrefix, int &$fileCount): bool
{
	$entries = scandir($folder);
	if ($entries === false) {
		return false;
	}
	sort($entries, SORT_STRING);

	foreach ($entries as $entry) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}
		$src = $folder . '/' . $entry;
		$dst = ltrim(str_replace('\\', '/', substr($src, strlen($rootPrefix))), '/');

		if (is_dir($src)) {
			if (!$zip->addEmptyDir($dst)) {
				return false;
			}
			if (!zipDir($src, $zip, $rootPrefix, $fileCount)) {
				return false;
			}
		} elseif (is_file($src)) {
			if (!$zip->addFile($src, $dst)) {
				return false;
			}
			$fileCount++;
		}
	}

	return true;
}

/**
 * Main build routine
 */
if (!class_exists('ZipArchive')) {
	fwrite(STDERR, "[fail] PHP ZipArchive extension (ext-zip) is required to build the release archive.\n");
	exit(1);
}

$moduleRoot = dirname(__DIR__);
list($mod, $version) = detectModule($moduleRoot);

$outputDir = $moduleRoot . '/build';
mkdirAndCheck($outputDir);
$outzip = $outputDir . '/module_' . $mod . '-' . $version . '.zip';
if (file_exists($outzip)) {
	secureUnlink($outzip);
}

// Create clean temporary staging directory with `<mod>/` as the single top-level folder
$tmpdir = tempnam(sys_get_temp_dir(), $mod . '-module-');
if ($tmpdir === false) {
	fwrite(STDERR, "[fail] Unable to create temporary staging directory.\n");
	exit(8);
}
secureUnlink($tmpdir);
mkdirAndCheck($tmpdir);
$dstRoot = $tmpdir . '/' . $mod;
mkdirAndCheck($dstRoot);

$copiedRoots = [];
foreach ($listOfModuleContent as $pattern) {
	$matches = glob($moduleRoot . '/' . $pattern);
	if ($matches === false) {
		continue;
	}
	sort($matches, SORT_STRING);
	foreach ($matches as $entryPath) {
		$relEntry = basename($entryPath);
		if (isset($copiedRoots[$relEntry])) {
			continue;
		}
		$copiedRoots[$relEntry] = true;

		if (!rcopy($entryPath, $dstRoot . '/' . $relEntry, $relEntry)) {
			delTree($tmpdir);
			fwrite(STDERR, "[fail] Error copying $relEntry to staging directory.\n");
			exit(9);
		}
	}
}

$zip = new ZipArchive();
$openResult = $zip->open($outzip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
if ($openResult !== true) {
	delTree($tmpdir);
	fwrite(STDERR, "[fail] Unable to open archive $outzip (ZipArchive error code: $openResult)\n");
	exit(10);
}

$fileCount = 0;
if (!zipDir($tmpdir, $zip, $tmpdir . '/', $fileCount)) {
	$zip->close();
	delTree($tmpdir);
	fwrite(STDERR, "[fail] Failed to add files to archive $outzip\n");
	exit(11);
}

$zip->close();
delTree($tmpdir);

if (file_exists($outzip)) {
	$sizeKb = round(filesize($outzip) / 1024, 1);
	echo "[success] Module archive is ready: $outzip ($fileCount files, {$sizeKb} KB)\n";
} else {
	fwrite(STDERR, "[fail] Build ZIP archive was not created.\n");
	exit(12);
}
