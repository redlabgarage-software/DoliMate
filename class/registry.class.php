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
 * \file    dolimate/class/registry.class.php
 * \ingroup dolimate
 * \brief   Modular company registry lookup adapters (Finland YTJ PRH v3 + EU VIES).
 */

declare(strict_types=1);

/**
 * Contract for external company registry lookup adapters.
 */
interface CompanyRegistryAdapterInterface
{
	/**
	 * Return the unique machine key of this adapter (e.g. 'fi_ytj', 'eu_vies').
	 *
	 * @return string
	 */
	public function getKey(): string;

	/**
	 * Return the human-readable localized label of this registry.
	 *
	 * @return string
	 */
	public function getLabel(): string;

	/**
	 * Look up company information from the external registry.
	 *
	 * @param string $query    Search query (company name, business ID, or VAT number)
	 * @param int    $limit    Maximum number of matches to return
	 * @param string $location Optional city or municipality filter
	 * @return array<string, mixed>
	 */
	public function lookup(string $query, int $limit = 5, string $location = ''): array;
}

/**
 * Shared pure-PHP cURL HTTP and localization helpers for company registry adapters.
 */
abstract class AbstractCompanyRegistryAdapter implements CompanyRegistryAdapterInterface
{
	public const DEFAULT_CONNECT_TIMEOUT = 5;
	public const DEFAULT_TIMEOUT = 12;
	public const USER_AGENT = 'DoliMate/0.1 (Dolibarr ERP; Company Registry Lookup)';
	public const DEFAULT_SEARCH_LIMIT = 5;

	/** @var Translate|null */
	protected ?Translate $langs;

	/** @var int */
	protected int $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT;

	/** @var int */
	protected int $timeout = self::DEFAULT_TIMEOUT;

	/**
	 * Constructor.
	 *
	 * @param Translate|null $langs          Optional Dolibarr translation object
	 * @param int            $timeout        Total request timeout in seconds
	 * @param int            $connectTimeout Connection timeout in seconds
	 */
	public function __construct(
		?Translate $langs = null,
		int $timeout = self::DEFAULT_TIMEOUT,
		int $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT
	) {
		if ($langs !== null) {
			$this->langs = $langs;
		} elseif (isset($GLOBALS['langs']) && $GLOBALS['langs'] instanceof Translate) {
			$this->langs = $GLOBALS['langs'];
		} else {
			$this->langs = null;
		}

		if ($this->langs !== null) {
			$this->langs->load('dolimate@dolimate');
		}

		$this->timeout = max(2, $timeout);
		$this->connectTimeout = max(1, min($this->timeout, $connectTimeout));
	}

	/**
	 * Execute a GET or POST JSON HTTP request using native PHP cURL.
	 *
	 * @param string                    $method       HTTP method ('GET' or 'POST')
	 * @param string                    $url          Target endpoint URL
	 * @param array<string, mixed>|null $jsonBody     Optional JSON payload for POST requests
	 * @param array<int, string>        $extraHeaders Optional additional HTTP headers
	 * @return array{ok: bool, status: int, data: array<string, mixed>, decoded_valid: bool, error: string, unreachable: bool}
	 */
	protected function httpRequest(
		string $method,
		string $url,
		?array $jsonBody = null,
		array $extraHeaders = array()
	): array {
		if (!function_exists('curl_init')) {
			return array(
				'ok' => false,
				'status' => 0,
				'data' => array(),
				'decoded_valid' => false,
				'error' => $this->translate('DolimateErrorCurlMissing'),
				'unreachable' => true,
			);
		}

		$headers = array_merge(
			array('Accept: application/json'),
			$extraHeaders
		);

		$upperMethod = strtoupper(trim($method));
		$encodedBody = null;
		if ($upperMethod === 'POST' && $jsonBody !== null) {
			$encodedBody = json_encode($jsonBody, JSON_UNESCAPED_UNICODE);
			if (!is_string($encodedBody)) {
				return array(
					'ok' => false,
					'status' => 0,
					'data' => array(),
					'decoded_valid' => false,
					'error' => $this->translate('DolimateAIErrorJsonEncode'),
					'unreachable' => false,
				);
			}
			$headers[] = 'Content-Type: application/json';
		}

		$ch = curl_init($url);
		if ($ch === false) {
			return array(
				'ok' => false,
				'status' => 0,
				'data' => array(),
				'decoded_valid' => false,
				'error' => $this->translate('DolimateAIErrorCurlInit'),
				'unreachable' => true,
			);
		}

		$curlOptions = array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
			CURLOPT_TIMEOUT => $this->timeout,
			CURLOPT_USERAGENT => self::USER_AGENT,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		);

		if ($upperMethod === 'POST') {
			$curlOptions[CURLOPT_POST] = true;
			$curlOptions[CURLOPT_POSTFIELDS] = $encodedBody ?? '';
		}

		curl_setopt_array($ch, $curlOptions);

		$responseBody = curl_exec($ch);
		$curlErrno = curl_errno($ch);
		$curlError = curl_error($ch);
		$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		if ($curlErrno !== 0) {
			$detail = $curlError !== '' ? $curlError : $this->translate('DolimateErrorUnknown');
			if (function_exists('dol_syslog')) {
				dol_syslog('DoliMate Registry('.$this->getKey().') cURL error '.$curlErrno.': '.$detail, LOG_WARNING);
			}
			return array(
				'ok' => false,
				'status' => 0,
				'data' => array(),
				'decoded_valid' => false,
				'error' => $this->translate('DolimateRegistryErrorNetwork', $this->getLabel(), $detail),
				'unreachable' => true,
			);
		}

		$decoded = is_string($responseBody) ? json_decode($responseBody, true) : null;

		return array(
			'ok' => true,
			'status' => $httpCode,
			'data' => is_array($decoded) ? $decoded : array(),
			'decoded_valid' => is_array($decoded),
			'error' => '',
			'unreachable' => false,
		);
	}

	/**
	 * Translate a language key without HTML entity encoding.
	 *
	 * @param string $key     Translation key
	 * @param string ...$args Optional format arguments
	 * @return string
	 */
	protected function translate(string $key, string ...$args): string
	{
		if ($this->langs !== null) {
			return $this->langs->transnoentitiesnoconv($key, ...$args);
		}
		return $key;
	}

	/**
	 * Return the preferred 2-letter language prefix ('fi', 'sv', or 'en') from Dolibarr settings.
	 *
	 * @return string
	 */
	protected function getPreferredLangPrefix(): string
	{
		if ($this->langs !== null && !empty($this->langs->defaultlang)) {
			$prefix = strtolower(substr((string) $this->langs->defaultlang, 0, 2));
			if (in_array($prefix, array('fi', 'sv', 'en'), true)) {
				return $prefix;
			}
		}
		return 'en';
	}
}

/**
 * Finland PRH / YTJ Open Data v3 company registry adapter.
 */
class FinlandYtjAdapter extends AbstractCompanyRegistryAdapter
{
	public const KEY = 'fi_ytj';
	public const API_URL = 'https://avoindata.prh.fi/opendata-ytj-api/v3/companies';

	/**
	 * @inheritDoc
	 */
	public function getKey(): string
	{
		return self::KEY;
	}

	/**
	 * @inheritDoc
	 */
	public function getLabel(): string
	{
		return $this->translate('DolimateRegistryNameFiYtj');
	}

	/**
	 * Extract a normalized Finnish Business ID (Y-tunnus, e.g. 1234567-8) from a query string
	 * when the query is a Finnish Business ID or Finnish EU VAT number (FI12345678).
	 *
	 * @param string $query Raw search query
	 * @return string|null Normalized Y-tunnus (1234567-8) or null if not a Business ID
	 */
	public static function extractFinnishBusinessId(string $query): ?string
	{
		$trimmed = trim($query);
		if ($trimmed === '') {
			return null;
		}

		// Matches "1234567-8", "FI1234567-8", "FI 1234567-8"
		if (preg_match('/^(?:FI[\s\-]*)?(\d{7})-(\d)$/i', $trimmed, $matches) === 1) {
			return $matches[1].'-'.$matches[2];
		}

		// Matches "FI12345678" or "FI 12345678"
		if (preg_match('/^FI[\s\-]*(\d{7})(\d)$/i', $trimmed, $matches) === 1) {
			return $matches[1].'-'.$matches[2];
		}

		return null;
	}

	/**
	 * @inheritDoc
	 */
	public function lookup(string $query, int $limit = self::DEFAULT_SEARCH_LIMIT, string $location = ''): array
	{
		$cleanQuery = trim($query);
		if ($cleanQuery === '') {
			return array(
				'success' => false,
				'registry' => self::KEY,
				'unreachable' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'query'),
			);
		}

		$cleanLocation = trim($location);
		$effectiveLimit = max(1, min(self::DEFAULT_SEARCH_LIMIT, $limit));
		$businessId = self::extractFinnishBusinessId($cleanQuery);

		if ($businessId !== null) {
			$searchType = 'business_id';
			$url = self::API_URL.'?businessId='.rawurlencode($businessId);
		} else {
			$searchType = 'name';
			$url = self::API_URL.'?name='.rawurlencode($cleanQuery);
			if ($cleanLocation !== '') {
				$url .= '&location='.rawurlencode($cleanLocation);
			}
		}

		$searchRes = $this->executeSearchRequest($url);
		$locationFallbackUsed = false;

		// If a location-filtered name search yields 0 results (or HTTP 400 for an unrecognized municipality),
		// fall back cleanly to searching by name alone. Never retry on network/429/5xx errors.
		if ($searchType === 'name' && $cleanLocation !== '') {
			$shouldFallback = ($searchRes['ok'] && empty($searchRes['raw_companies']))
				|| (!$searchRes['ok'] && (int) ($searchRes['status'] ?? 0) === 400);
			if ($shouldFallback) {
				$fallbackUrl = self::API_URL.'?name='.rawurlencode($cleanQuery);
				$searchRes = $this->executeSearchRequest($fallbackUrl);
				$locationFallbackUsed = true;
			}
		}

		if (!$searchRes['ok']) {
			return $searchRes['error_response'];
		}

		$rawCompanies = $searchRes['raw_companies'];
		$totalResults = (int) $searchRes['total_results'];

		$candidates = array();
		$maxToInspect = 100;
		$inspected = 0;
		foreach ($rawCompanies as $index => $rawCompany) {
			if (!is_array($rawCompany)) {
				continue;
			}
			$candidates[] = array(
				'record' => $this->parseCompanyRecord($rawCompany),
				'has_situations' => !empty($rawCompany['companySituations']) && is_array($rawCompany['companySituations']),
				'index' => (int) $index,
			);
			$inspected++;
			if ($inspected >= $maxToInspect) {
				break;
			}
		}

		$ranked = $this->rankCompanies($candidates, $cleanQuery, $cleanLocation);
		$companies = array_slice($ranked, 0, $effectiveLimit);

		$response = array(
			'success' => true,
			'registry' => self::KEY,
			'search_type' => $searchType,
			'count' => count($companies),
			'total_results' => $totalResults,
			'companies' => $companies,
		);

		if ($searchType === 'name' && $cleanLocation !== '') {
			$response['location_filter'] = $cleanLocation;
			$response['location_fallback_used'] = $locationFallbackUsed;
		}

		return $response;
	}

	/**
	 * Execute a single PRH YTJ v3 GET request and normalize its HTTP/JSON outcome.
	 *
	 * @param string $url Target PRH YTJ v3 URL
	 * @return array{ok: bool, status: int, raw_companies: array<int, mixed>, total_results: int, error_response: array<string, mixed>}
	 */
	private function executeSearchRequest(string $url): array
	{
		$res = $this->httpRequest('GET', $url);
		if (!$res['ok']) {
			return array(
				'ok' => false,
				'status' => 0,
				'raw_companies' => array(),
				'total_results' => 0,
				'error_response' => array(
					'success' => false,
					'registry' => self::KEY,
					'unreachable' => (bool) $res['unreachable'],
					'error' => (string) $res['error'],
				),
			);
		}

		$status = (int) $res['status'];
		if ($status === 404) {
			return array(
				'ok' => true,
				'status' => 404,
				'raw_companies' => array(),
				'total_results' => 0,
				'error_response' => array(),
			);
		}

		if ($status === 429 || $status >= 500) {
			return array(
				'ok' => false,
				'status' => $status,
				'raw_companies' => array(),
				'total_results' => 0,
				'error_response' => array(
					'success' => false,
					'registry' => self::KEY,
					'unreachable' => true,
					'error' => $this->translate('DolimateRegistryErrorUnavailable', $this->getLabel()),
				),
			);
		}

		if ($status < 200 || $status >= 300) {
			return array(
				'ok' => false,
				'status' => $status,
				'raw_companies' => array(),
				'total_results' => 0,
				'error_response' => array(
					'success' => false,
					'registry' => self::KEY,
					'unreachable' => false,
					'error' => $this->translate('DolimateRegistryErrorHttp', $this->getLabel(), (string) $status),
				),
			);
		}

		if (!$res['decoded_valid']) {
			return array(
				'ok' => false,
				'status' => $status,
				'raw_companies' => array(),
				'total_results' => 0,
				'error_response' => array(
					'success' => false,
					'registry' => self::KEY,
					'unreachable' => false,
					'error' => $this->translate('DolimateRegistryErrorInvalidResponse', $this->getLabel()),
				),
			);
		}

		$data = $res['data'];
		$rawCompanies = (isset($data['companies']) && is_array($data['companies'])) ? $data['companies'] : array();
		$totalResults = (isset($data['totalResults']) && is_numeric($data['totalResults']))
			? (int) $data['totalResults']
			: count($rawCompanies);

		return array(
			'ok' => true,
			'status' => $status,
			'raw_companies' => $rawCompanies,
			'total_results' => $totalResults,
			'error_response' => array(),
		);
	}

	/**
	 * Rank parsed company candidates prioritizing active companies, closer name matches,
	 * and matching municipality/town.
	 *
	 * @param array<int, array{record: array<string, mixed>, has_situations: bool, index: int}> $entries       Candidate entries
	 * @param string                                                                            $cleanQuery    Search query
	 * @param string                                                                            $cleanLocation Optional city/municipality
	 * @return array<int, array<string, mixed>>
	 */
	private function rankCompanies(array $entries, string $cleanQuery, string $cleanLocation): array
	{
		if (count($entries) <= 1) {
			return array_map(static function (array $entry): array {
				return $entry['record'];
			}, $entries);
		}

		$normQuery = $this->normalizeForComparison($cleanQuery);
		$strippedQuery = $this->stripFinnishLegalSuffix($normQuery);
		$queryWords = $normQuery !== '' ? (preg_split('/\s+/u', $normQuery, -1, PREG_SPLIT_NO_EMPTY) ?: array()) : array();
		$normLocation = $cleanLocation !== '' ? $this->normalizeForComparison($cleanLocation) : '';

		foreach ($entries as &$entry) {
			$record = $entry['record'];
			$score = 0;

			// 1. Prioritize active companies (without special legal situations such as bankruptcy/liquidation)
			if (!empty($record['active'])) {
				$score += $entry['has_situations'] ? 500 : 1000;
			}

			// 2. Name match closeness
			$normName = $this->normalizeForComparison((string) ($record['name'] ?? ''));
			$strippedName = $this->stripFinnishLegalSuffix($normName);
			if ($normQuery !== '' && $normName !== '') {
				if ($normName === $normQuery) {
					$score += 400;
				} elseif ($strippedQuery !== '' && $strippedName === $strippedQuery) {
					$score += 350;
				} elseif ($this->mbStrPos($normName, $normQuery) === 0) {
					$score += 250;
				} elseif ($this->mbStrPos($normName, $normQuery) !== false) {
					$score += 150;
				}

				if (!empty($queryWords)) {
					$matchedWords = 0;
					foreach ($queryWords as $word) {
						if ($this->mbStrPos($normName, $word) !== false) {
							$matchedWords++;
						}
					}
					$score += (int) round(100 * $matchedWords / count($queryWords));
				}

				$nameLen = $this->mbStrLen($normName);
				$queryLen = $this->mbStrLen($normQuery);
				$score -= min(50, abs($nameLen - $queryLen));
			}

			// 3. Location / town match (especially useful during name-only fallback)
			if ($normLocation !== '') {
				$normTown = $this->normalizeForComparison((string) ($record['town'] ?? ''));
				if ($normTown !== '') {
					if ($normTown === $normLocation) {
						$score += 200;
					} elseif ($this->mbStrPos($normTown, $normLocation) !== false || $this->mbStrPos($normLocation, $normTown) !== false) {
						$score += 100;
					}
				}
			}

			$entry['score'] = $score;
		}
		unset($entry);

		usort($entries, static function (array $a, array $b): int {
			if ($a['score'] !== $b['score']) {
				return $b['score'] <=> $a['score'];
			}
			return $a['index'] <=> $b['index'];
		});

		return array_map(static function (array $entry): array {
			return $entry['record'];
		}, $entries);
	}

	/**
	 * Normalize a UTF-8 string to lowercase with collapsed whitespace for comparison.
	 *
	 * @param string $value Input string
	 * @return string
	 */
	private function normalizeForComparison(string $value): string
	{
		$collapsed = (string) preg_replace('/\s+/u', ' ', trim($value));
		return function_exists('mb_strtolower') ? mb_strtolower($collapsed, 'UTF-8') : strtolower($collapsed);
	}

	/**
	 * Strip common trailing Finnish legal form suffixes (Oy, Oyj, Ab, Ky, Tmi, etc.) for name comparison.
	 *
	 * @param string $normalizedLower Lowercase normalized company name
	 * @return string
	 */
	private function stripFinnishLegalSuffix(string $normalizedLower): string
	{
		$stripped = preg_replace('/\s+(?:oyj|oy|abp|ab|ky|ay|tmi|osuuskunta|osk|ry|rf)\.?$/iu', '', $normalizedLower);
		return is_string($stripped) ? trim($stripped) : $normalizedLower;
	}

	/**
	 * UTF-8 safe string position helper.
	 *
	 * @param string $haystack String to search in
	 * @param string $needle   Substring to find
	 * @return int|false
	 */
	private function mbStrPos(string $haystack, string $needle): int|false
	{
		return function_exists('mb_strpos') ? mb_strpos($haystack, $needle, 0, 'UTF-8') : strpos($haystack, $needle);
	}

	/**
	 * UTF-8 safe string length helper.
	 *
	 * @param string $value Input string
	 * @return int
	 */
	private function mbStrLen(string $value): int
	{
		return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
	}

	/**
	 * Determine whether a PRH v3 company record represents an active company.
	 *
	 * @param array<string, mixed> $company Raw PRH v3 company object
	 * @return bool
	 */
	private function isCompanyActive(array $company): bool
	{
		if (!empty($company['endDate'])) {
			return false;
		}

		if (!empty($company['names']) && is_array($company['names'])) {
			$hasAnyName = false;
			$hasActiveName = false;
			foreach ($company['names'] as $entry) {
				if (!is_array($entry) || trim((string) ($entry['name'] ?? '')) === '') {
					continue;
				}
				$hasAnyName = true;
				if (empty($entry['endDate'])) {
					$hasActiveName = true;
					break;
				}
			}
			if ($hasAnyName && !$hasActiveName) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Parse a single PRH YTJ v3 company object into a normalized array.
	 *
	 * @param array<string, mixed> $company Raw PRH v3 company object
	 * @return array<string, mixed>
	 */
	private function parseCompanyRecord(array $company): array
	{
		$businessId = $this->extractBusinessIdField($company);
		$tvaIntra = '';
		$digits = preg_replace('/\D+/', '', $businessId);
		if (is_string($digits) && strlen($digits) === 8) {
			$tvaIntra = 'FI'.$digits;
		}

		$addressData = $this->extractAddressFields($company);
		$isActive = $this->isCompanyActive($company);
		$endDate = trim((string) ($company['endDate'] ?? ''));

		return array(
			'name' => $this->extractOfficialName($company),
			'idprof1' => $businessId,
			'tva_intra' => $tvaIntra,
			'address' => $addressData['address'],
			'zip' => $addressData['zip'],
			'town' => $addressData['town'],
			'country_code' => $addressData['country_code'],
			'main_business_line' => $this->extractMainBusinessLine($company),
			'active' => $isActive,
			'end_date' => $endDate,
			'source' => self::KEY,
		);
	}

	/**
	 * Extract Business ID string from PRH v3 company record.
	 *
	 * @param array<string, mixed> $company Raw PRH v3 company object
	 * @return string
	 */
	private function extractBusinessIdField(array $company): string
	{
		if (!isset($company['businessId'])) {
			return '';
		}
		if (is_string($company['businessId'])) {
			return trim($company['businessId']);
		}
		if (is_array($company['businessId'])) {
			if (!empty($company['businessId']['value']) && is_string($company['businessId']['value'])) {
				return trim($company['businessId']['value']);
			}
			if (!empty($company['businessId']['businessId']) && is_string($company['businessId']['businessId'])) {
				return trim($company['businessId']['businessId']);
			}
		}
		return '';
	}

	/**
	 * Extract the active official primary company name from PRH v3 names array.
	 *
	 * @param array<string, mixed> $company Raw PRH v3 company object
	 * @return string
	 */
	private function extractOfficialName(array $company): string
	{
		if (empty($company['names']) || !is_array($company['names'])) {
			return '';
		}

		$activePrimary = array();
		$activeOther = array();
		$fallback = '';

		foreach ($company['names'] as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$name = trim((string) ($entry['name'] ?? ''));
			if ($name === '') {
				continue;
			}
			if ($fallback === '') {
				$fallback = $name;
			}

			$isActive = empty($entry['endDate']);
			$isPrimary = ((string) ($entry['type'] ?? '')) === '1';
			$version = isset($entry['version']) && is_numeric($entry['version']) ? (int) $entry['version'] : 999;

			if ($isActive && $isPrimary) {
				$activePrimary[] = array('name' => $name, 'version' => $version);
			} elseif ($isActive) {
				$activeOther[] = array('name' => $name, 'version' => $version);
			}
		}

		if (!empty($activePrimary)) {
			usort($activePrimary, static function (array $a, array $b): int {
				return $a['version'] <=> $b['version'];
			});
			return $activePrimary[0]['name'];
		}

		if (!empty($activeOther)) {
			usort($activeOther, static function (array $a, array $b): int {
				return $a['version'] <=> $b['version'];
			});
			return $activeOther[0]['name'];
		}

		return $fallback;
	}

	/**
	 * Extract street address, postal code, town, and country code from PRH v3 addresses array.
	 *
	 * @param array<string, mixed> $company Raw PRH v3 company object
	 * @return array{address: string, zip: string, town: string, country_code: string}
	 */
	private function extractAddressFields(array $company): array
	{
		$empty = array(
			'address' => '',
			'zip' => '',
			'town' => '',
			'country_code' => 'FI',
		);

		if (empty($company['addresses']) || !is_array($company['addresses'])) {
			return $empty;
		}

		$activeStreet = null;
		$activePostal = null;
		$activeOther = null;
		$firstAny = null;

		foreach ($company['addresses'] as $addr) {
			if (!is_array($addr)) {
				continue;
			}
			if ($firstAny === null) {
				$firstAny = $addr;
			}
			if (!empty($addr['endDate'])) {
				continue;
			}

			$addrType = (string) ($addr['type'] ?? '');
			$formattedLine = $this->formatStreetLine($addr);

			if ($addrType === '1' && $activeStreet === null && $formattedLine !== '') {
				$activeStreet = $addr;
			} elseif ($addrType === '2' && $activePostal === null) {
				$activePostal = $addr;
			} elseif ($activeOther === null) {
				$activeOther = $addr;
			}
		}

		$chosen = $activeStreet ?? $activePostal ?? $activeOther ?? $firstAny;
		if (!is_array($chosen)) {
			return $empty;
		}

		$streetLine = $this->formatStreetLine($chosen);
		$zip = trim((string) ($chosen['postCode'] ?? ''));
		$town = $this->extractPostOfficeCity($chosen);
		if ($town === '') {
			foreach (array($activePostal, $activeOther, $firstAny) as $fallbackAddr) {
				if (is_array($fallbackAddr) && $fallbackAddr !== $chosen) {
					$town = $this->extractPostOfficeCity($fallbackAddr);
					if ($town !== '') {
						break;
					}
				}
			}
		}
		$countryCode = strtoupper(trim((string) ($chosen['country'] ?? '')));
		if ($countryCode === '') {
			$countryCode = 'FI';
		}

		return array(
			'address' => $streetLine,
			'zip' => $zip,
			'town' => $town,
			'country_code' => $countryCode,
		);
	}

	/**
	 * Build a single-line street or PO Box address from a PRH v3 address object.
	 *
	 * @param array<string, mixed> $addr PRH v3 address object
	 * @return string
	 */
	private function formatStreetLine(array $addr): string
	{
		$street = trim((string) ($addr['street'] ?? ''));
		if ($street !== '') {
			$parts = array($street);
			foreach (array('buildingNumber', 'entrance', 'apartmentNumber', 'apartmentIdSuffix') as $field) {
				$val = trim((string) ($addr[$field] ?? ''));
				if ($val !== '') {
					$parts[] = $val;
				}
			}
			return implode(' ', $parts);
		}

		$poBox = trim((string) ($addr['postOfficeBox'] ?? ''));
		if ($poBox !== '') {
			return 'PL '.$poBox;
		}

		$freeLine = trim((string) ($addr['freeAddressLine'] ?? ''));
		if ($freeLine !== '') {
			return $freeLine;
		}

		return '';
	}

	/**
	 * Extract the city/town name from a PRH v3 address postOffices list.
	 *
	 * @param array<string, mixed> $addr PRH v3 address object
	 * @return string
	 */
	private function extractPostOfficeCity(array $addr): string
	{
		if (empty($addr['postOffices']) || !is_array($addr['postOffices'])) {
			return '';
		}

		$langPref = $this->getPreferredLangPrefix();
		$preferredCodes = ($langPref === 'sv')
			? array('2', 'SV', '1', 'FI', '3', 'EN')
			: (($langPref === 'en')
				? array('3', 'EN', '1', 'FI', '2', 'SV')
				: array('1', 'FI', '3', 'EN', '2', 'SV'));

		$byLang = array();
		$fallback = '';

		foreach ($addr['postOffices'] as $po) {
			if (!is_array($po)) {
				continue;
			}
			$city = trim((string) ($po['city'] ?? ($po['name'] ?? '')));
			if ($city === '') {
				continue;
			}
			if ($fallback === '') {
				$fallback = $city;
			}
			$langCode = strtoupper(trim((string) ($po['languageCode'] ?? ($po['language'] ?? ''))));
			if ($langCode !== '' && !isset($byLang[$langCode])) {
				$byLang[$langCode] = $city;
			}
		}

		foreach ($preferredCodes as $code) {
			if (isset($byLang[$code])) {
				return $byLang[$code];
			}
		}

		return $fallback;
	}

	/**
	 * Extract the main business line (TOL code + localized description) from PRH v3 company data.
	 *
	 * @param array<string, mixed> $company Raw PRH v3 company object
	 * @return string
	 */
	private function extractMainBusinessLine(array $company): string
	{
		if (empty($company['mainBusinessLine']) || !is_array($company['mainBusinessLine'])) {
			return '';
		}

		$mbl = $company['mainBusinessLine'];
		$code = trim((string) ($mbl['type'] ?? ''));
		$description = '';

		if (!empty($mbl['descriptions']) && is_array($mbl['descriptions'])) {
			$langPref = $this->getPreferredLangPrefix();
			$preferredCodes = ($langPref === 'fi')
				? array('1', 'FI', '3', 'EN', '2', 'SV')
				: (($langPref === 'sv')
					? array('2', 'SV', '1', 'FI', '3', 'EN')
					: array('3', 'EN', '1', 'FI', '2', 'SV'));

			$byLang = array();
			$fallback = '';

			foreach ($mbl['descriptions'] as $descEntry) {
				if (!is_array($descEntry)) {
					continue;
				}
				$text = trim((string) ($descEntry['description'] ?? ($descEntry['name'] ?? '')));
				if ($text === '') {
					continue;
				}
				if ($fallback === '') {
					$fallback = $text;
				}
				$langCode = strtoupper(trim((string) ($descEntry['languageCode'] ?? ($descEntry['language'] ?? ''))));
				if ($langCode !== '' && !isset($byLang[$langCode])) {
					$byLang[$langCode] = $text;
				}
			}

			foreach ($preferredCodes as $prefCode) {
				if (isset($byLang[$prefCode])) {
					$description = $byLang[$prefCode];
					break;
				}
			}
			if ($description === '') {
				$description = $fallback;
			}
		} elseif (!empty($mbl['name']) && is_string($mbl['name'])) {
			$description = trim($mbl['name']);
		}

		if ($code !== '' && $description !== '') {
			return $code.' - '.$description;
		}
		return $description !== '' ? $description : $code;
	}
}

/**
 * European Commission VIES REST API VAT validation adapter.
 */
class EuViesAdapter extends AbstractCompanyRegistryAdapter
{
	public const KEY = 'eu_vies';
	public const API_URL = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';

	/** @var array<int, string> */
	public const EU_VAT_COUNTRY_CODES = array(
		'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES',
		'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT',
		'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'XI',
	);

	/**
	 * @inheritDoc
	 */
	public function getKey(): string
	{
		return self::KEY;
	}

	/**
	 * @inheritDoc
	 */
	public function getLabel(): string
	{
		return $this->translate('DolimateRegistryNameEuVies');
	}

	/**
	 * Parse and validate an EU VAT number string into country code and VAT body.
	 * Returns null if the string does not match an EU VAT number pattern.
	 *
	 * @param string $query Raw query string (e.g. "FI12345678", "DE 123 456 789")
	 * @return array{country_code: string, vat_number: string, tva_intra: string}|null
	 */
	public static function parseEuVatNumber(string $query): ?array
	{
		$trimmed = trim($query);
		if ($trimmed === '') {
			return null;
		}

		// Reject strings with characters that cannot appear in a formatted EU VAT number
		if (preg_match('/^[A-Za-z]{2}[\s\.\-]?[A-Za-z0-9\s\.\-]{5,20}$/', $trimmed) !== 1) {
			return null;
		}

		$normalized = preg_replace('/[\s\.\-]+/', '', strtoupper($trimmed));
		if (!is_string($normalized) || strlen($normalized) < 7 || strlen($normalized) > 16) {
			return null;
		}

		$countryCode = substr($normalized, 0, 2);
		if ($countryCode === 'GR') {
			$countryCode = 'EL';
		}

		if (!in_array($countryCode, self::EU_VAT_COUNTRY_CODES, true)) {
			return null;
		}

		$vatNumber = substr($normalized, 2);
		if (preg_match('/^[A-Z0-9]{5,14}$/', $vatNumber) !== 1) {
			return null;
		}

		// Require at least 5 digits and at most 3 letters to avoid false positives on company names
		$digitCount = preg_match_all('/\d/', $vatNumber);
		$letterCount = preg_match_all('/[A-Z]/', $vatNumber);
		if ($digitCount < 5 || $letterCount > 3) {
			return null;
		}

		return array(
			'country_code' => $countryCode,
			'vat_number' => $vatNumber,
			'tva_intra' => $countryCode.$vatNumber,
		);
	}

	/**
	 * @inheritDoc
	 */
	public function lookup(string $query, int $limit = self::DEFAULT_SEARCH_LIMIT, string $location = ''): array
	{
		$parsed = self::parseEuVatNumber($query);
		if ($parsed === null) {
			return array(
				'success' => false,
				'registry' => self::KEY,
				'unreachable' => false,
				'error' => $this->translate('DolimateRegistryErrorInvalidVatFormat', trim($query)),
			);
		}

		$payload = array(
			'countryCode' => $parsed['country_code'],
			'vatNumber' => $parsed['vat_number'],
		);

		$res = $this->httpRequest('POST', self::API_URL, $payload);
		if (!$res['ok']) {
			return array(
				'success' => false,
				'registry' => self::KEY,
				'unreachable' => (bool) $res['unreachable'],
				'error' => (string) $res['error'],
			);
		}

		$status = (int) $res['status'];
		if ($status === 429 || $status >= 500) {
			return array(
				'success' => false,
				'registry' => self::KEY,
				'unreachable' => true,
				'error' => $this->translate('DolimateRegistryErrorUnavailable', $this->getLabel()),
			);
		}

		if ($status < 200 || $status >= 300) {
			return array(
				'success' => false,
				'registry' => self::KEY,
				'unreachable' => false,
				'error' => $this->translate('DolimateRegistryErrorHttp', $this->getLabel(), (string) $status),
			);
		}

		if (!$res['decoded_valid']) {
			return array(
				'success' => false,
				'registry' => self::KEY,
				'unreachable' => false,
				'error' => $this->translate('DolimateRegistryErrorInvalidResponse', $this->getLabel()),
			);
		}

		$data = $res['data'];

		// VIES can return HTTP 200 with actionSucceed=false and errorWrappers
		if ((isset($data['actionSucceed']) && $data['actionSucceed'] === false)
			|| (!empty($data['errorWrappers']) && is_array($data['errorWrappers']))
		) {
			$errorCode = '';
			if (!empty($data['errorWrappers'][0]) && is_array($data['errorWrappers'][0])) {
				$errorCode = strtoupper(trim((string) ($data['errorWrappers'][0]['error'] ?? '')));
			}

			if ($errorCode === 'INVALID_INPUT') {
				return array(
					'success' => false,
					'registry' => self::KEY,
					'unreachable' => false,
					'error' => $this->translate('DolimateRegistryErrorInvalidVatFormat', trim($query)),
				);
			}

			return array(
				'success' => false,
				'registry' => self::KEY,
				'unreachable' => true,
				'error' => $this->translate('DolimateRegistryErrorUnavailable', $this->getLabel()),
			);
		}

		$valid = !empty($data['valid']);
		$countryCode = strtoupper(trim((string) ($data['countryCode'] ?? $parsed['country_code'])));
		$vatNumber = trim((string) ($data['vatNumber'] ?? $parsed['vat_number']));
		$tvaIntra = $countryCode.$vatNumber;
		$name = $this->cleanViesField((string) ($data['name'] ?? ''));
		$address = $this->cleanViesField((string) ($data['address'] ?? ''));
		$requestDate = trim((string) ($data['requestDate'] ?? ''));

		$companies = array();
		if ($valid) {
			$companies[] = array(
				'name' => $name,
				'tva_intra' => $tvaIntra,
				'address' => $address,
				'country_code' => $countryCode,
				'vat_valid' => true,
				'source' => self::KEY,
			);
		}

		$result = array(
			'success' => true,
			'registry' => self::KEY,
			'valid' => $valid,
			'tva_intra' => $tvaIntra,
			'country_code' => $countryCode,
			'request_date' => $requestDate,
			'count' => count($companies),
			'companies' => $companies,
		);

		if (!$valid) {
			$result['message'] = $this->translate('DolimateRegistryErrorVatNotValid', $tvaIntra);
		}

		return $result;
	}

	/**
	 * Normalize a VIES text field, converting placeholder dashes ("---") to empty string.
	 *
	 * @param string $value Raw VIES string value
	 * @return string
	 */
	private function cleanViesField(string $value): string
	{
		$normalized = str_replace(array("\r\n", "\r"), "\n", trim($value));
		if ($normalized === '' || $normalized === '---') {
			return '';
		}
		return $normalized;
	}
}

/**
 * Modular company registry lookup coordinator.
 * Routes queries automatically to EU VIES and country-specific adapters (e.g. Finland YTJ).
 */
class CompanyRegistryService
{
	public const REGISTRY_AUTO = 'auto';
	public const REGISTRY_FI_YTJ = FinlandYtjAdapter::KEY;
	public const REGISTRY_EU_VIES = EuViesAdapter::KEY;
	public const SOURCE_WEB_SEARCH = 'web_search';

	private const WEB_CONTACT_CONNECT_TIMEOUT = 5;
	private const WEB_CONTACT_TIMEOUT = 15;

	/** @var Translate|null */
	private ?Translate $langs;

	/** @var AIService|null */
	private ?AIService $aiService = null;

	/** @var DoliDB|null */
	private ?DoliDB $db = null;

	/** @var array<string, CompanyRegistryAdapterInterface> */
	private array $adapters = array();

	/** @var array<string, string> Map of ISO alpha-2 country code => adapter key */
	private array $countryDefaultAdapters = array();

	/**
	 * Constructor. Registers built-in adapters (Finland YTJ and EU VIES).
	 *
	 * @param Translate|null $langs     Optional Dolibarr translation object
	 * @param AIService|null $aiService Optional AIService instance for Gemini grounded web contact lookup
	 * @param DoliDB|null    $db        Optional Dolibarr database handler (used to instantiate AIService if needed)
	 */
	public function __construct(?Translate $langs = null, ?AIService $aiService = null, ?DoliDB $db = null)
	{
		if ($langs !== null) {
			$this->langs = $langs;
		} elseif (isset($GLOBALS['langs']) && $GLOBALS['langs'] instanceof Translate) {
			$this->langs = $GLOBALS['langs'];
		} else {
			$this->langs = null;
		}

		if ($this->langs !== null) {
			$this->langs->load('dolimate@dolimate');
		}

		$this->aiService = $aiService;
		if ($db !== null) {
			$this->db = $db;
		} elseif (isset($GLOBALS['db']) && $GLOBALS['db'] instanceof DoliDB) {
			$this->db = $GLOBALS['db'];
		}

		$this->registerAdapter(new FinlandYtjAdapter($this->langs), array('FI'));
		$this->registerAdapter(new EuViesAdapter($this->langs));
	}

	/**
	 * Register a company registry adapter and optional default home country codes for auto mode.
	 *
	 * @param CompanyRegistryAdapterInterface $adapter      Adapter instance
	 * @param array<int, string>              $countryCodes Optional ISO alpha-2 country codes handled by this adapter
	 * @return void
	 */
	public function registerAdapter(CompanyRegistryAdapterInterface $adapter, array $countryCodes = array()): void
	{
		$key = $adapter->getKey();
		$this->adapters[$key] = $adapter;

		foreach ($countryCodes as $code) {
			$upper = strtoupper(trim($code));
			if ($upper !== '') {
				$this->countryDefaultAdapters[$upper] = $key;
			}
		}
	}

	/**
	 * Look up company information using the requested registry or automatic routing.
	 *
	 * @param string $query           Company name, Business ID, or EU VAT number
	 * @param string $registry        'auto', 'fi_ytj', or 'eu_vies'
	 * @param string $homeCountryCode Dolibarr company home country code ($mysoc->country_code)
	 * @param int    $limit           Maximum matches to return
	 * @param string $location        Optional city or municipality filter (used by country registries such as Finland YTJ)
	 * @return array<string, mixed>
	 */
	public function lookup(
		string $query,
		string $registry = self::REGISTRY_AUTO,
		string $homeCountryCode = '',
		int $limit = AbstractCompanyRegistryAdapter::DEFAULT_SEARCH_LIMIT,
		string $location = ''
	): array {
		$cleanQuery = trim($query);
		if ($cleanQuery === '') {
			return array(
				'success' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'query'),
			);
		}

		$cleanLocation = trim($location);
		$mode = strtolower(trim($registry));
		if ($mode === '') {
			$mode = self::REGISTRY_AUTO;
		}

		if ($mode !== self::REGISTRY_AUTO) {
			if (!isset($this->adapters[$mode])) {
				return array(
					'success' => false,
					'error' => $this->translate('DolimateRegistryErrorUnknownRegistry', $mode),
				);
			}
			return $this->adapters[$mode]->lookup($cleanQuery, $limit, $cleanLocation);
		}

		// Auto mode: detect EU VAT number first
		$euVat = EuViesAdapter::parseEuVatNumber($cleanQuery);
		if ($euVat !== null) {
			if ($euVat['country_code'] === 'FI' && strlen($euVat['vat_number']) === 8) {
				return $this->lookupFinnishVatWithEnrichment($euVat['tva_intra'], $euVat['vat_number'], $limit);
			}
			return $this->adapters[self::REGISTRY_EU_VIES]->lookup($euVat['tva_intra'], $limit);
		}

		// Not an EU VAT number: route by Dolibarr home country ($mysoc->country_code), fallback FI -> fi_ytj
		$home = strtoupper(trim($homeCountryCode));
		if ($home === '') {
			$home = 'FI';
		}

		if (isset($this->countryDefaultAdapters[$home])) {
			$adapterKey = $this->countryDefaultAdapters[$home];
			return $this->adapters[$adapterKey]->lookup($cleanQuery, $limit, $cleanLocation);
		}

		// Even if home country is not FI, recognize explicit Finnish Y-tunnus format
		if (FinlandYtjAdapter::extractFinnishBusinessId($cleanQuery) !== null && isset($this->adapters[self::REGISTRY_FI_YTJ])) {
			return $this->adapters[self::REGISTRY_FI_YTJ]->lookup($cleanQuery, $limit, $cleanLocation);
		}

		return array(
			'success' => false,
			'registry' => self::REGISTRY_AUTO,
			'error' => $this->translate('DolimateRegistryErrorNoAdapterForCountry', $home),
		);
	}

	/**
	 * Validate a Finnish EU VAT number via VIES and enrich structured company details from Finland YTJ.
	 *
	 * @param string $tvaIntra  Normalized Finnish VAT number (e.g. FI12345678)
	 * @param string $vatDigits 8-digit Finnish VAT body
	 * @param int    $limit     Maximum results
	 * @return array<string, mixed>
	 */
	private function lookupFinnishVatWithEnrichment(string $tvaIntra, string $vatDigits, int $limit): array
	{
		$viesAdapter = $this->adapters[self::REGISTRY_EU_VIES];
		$ytjAdapter = $this->adapters[self::REGISTRY_FI_YTJ];

		$viesResult = $viesAdapter->lookup($tvaIntra, $limit);
		$businessId = substr($vatDigits, 0, 7).'-'.substr($vatDigits, 7, 1);
		$ytjResult = $ytjAdapter->lookup($businessId, 1);

		$viesOk = !empty($viesResult['success']);
		$ytjOk = !empty($ytjResult['success']);

		// Both registries failed
		if (!$viesOk && !$ytjOk) {
			return $viesResult;
		}

		// VIES unavailable, YTJ succeeded: return YTJ data with a clear warning
		if (!$viesOk && $ytjOk) {
			$ytjResult['vat_valid'] = null;
			$ytjResult['registries_used'] = array(self::REGISTRY_FI_YTJ);
			$ytjResult['warnings'] = array(
				$this->translate('DolimateRegistryWarningViesUnavailable', $ytjAdapter->getLabel()),
			);
			return $ytjResult;
		}

		// YTJ unavailable, VIES succeeded: return VIES data with a clear warning
		if ($viesOk && !$ytjOk) {
			$viesResult['registries_used'] = array(self::REGISTRY_EU_VIES);
			$viesResult['warnings'] = array(
				$this->translate('DolimateRegistryWarningYtjUnavailable'),
			);
			return $viesResult;
		}

		// Both succeeded: merge YTJ structured fields with VIES validity status
		$vatValid = !empty($viesResult['valid']);
		$ytjCompanies = (!empty($ytjResult['companies']) && is_array($ytjResult['companies'])) ? $ytjResult['companies'] : array();
		$viesCompanies = (!empty($viesResult['companies']) && is_array($viesResult['companies'])) ? $viesResult['companies'] : array();

		$mergedCompanies = array();
		if (!empty($ytjCompanies) && is_array($ytjCompanies[0])) {
			$company = $ytjCompanies[0];
			$company['vat_valid'] = $vatValid;
			if (!empty($viesCompanies[0]) && is_array($viesCompanies[0])) {
				if (empty($company['name']) && !empty($viesCompanies[0]['name'])) {
					$company['name'] = (string) $viesCompanies[0]['name'];
				}
				if (empty($company['address']) && !empty($viesCompanies[0]['address'])) {
					$company['address'] = (string) $viesCompanies[0]['address'];
				}
			}
			$mergedCompanies[] = $company;
		} elseif (!empty($viesCompanies)) {
			$mergedCompanies = $viesCompanies;
		}

		$response = array(
			'success' => true,
			'registry' => self::REGISTRY_EU_VIES,
			'registries_used' => array(self::REGISTRY_EU_VIES, self::REGISTRY_FI_YTJ),
			'valid' => $vatValid,
			'tva_intra' => $tvaIntra,
			'country_code' => 'FI',
			'count' => count($mergedCompanies),
			'companies' => $mergedCompanies,
		);

		if (!$vatValid) {
			$response['message'] = $this->translate('DolimateRegistryErrorVatNotValid', $tvaIntra);
		}

		return $response;
	}

	/**
	 * Look up verified, publicly listed company contact details (email, phone, website)
	 * via a lightweight Gemini API call with Google Search Grounding enabled.
	 *
	 * @param string $companyName Official or known company name (required)
	 * @param string $town        Optional city or town to disambiguate the company
	 * @param string $countryCode Optional ISO alpha-2 country code (e.g. FI, SE, DE)
	 * @param string $businessId  Optional business ID or VAT number (e.g. 1234567-8, FI12345678)
	 * @return array<string, mixed>
	 */
	public function lookupPublicContacts(
		string $companyName,
		string $town = '',
		string $countryCode = '',
		string $businessId = ''
	): array {
		$cleanName = trim($companyName);
		if ($cleanName === '') {
			return array(
				'success' => false,
				'source' => self::SOURCE_WEB_SEARCH,
				'company_name' => '',
				'email' => '',
				'phone' => '',
				'url' => '',
				'found' => false,
				'unreachable' => false,
				'error' => $this->translate('DolimateToolErrorMissingParam', 'company_name'),
			);
		}

		$cleanTown = trim($town);
		$cleanCountry = strtoupper(trim($countryCode));
		$cleanBusinessId = trim($businessId);

		$aiService = $this->resolveAIService();
		if ($aiService === null) {
			return array(
				'success' => false,
				'source' => self::SOURCE_WEB_SEARCH,
				'company_name' => $cleanName,
				'email' => '',
				'phone' => '',
				'url' => '',
				'found' => false,
				'unreachable' => true,
				'error' => $this->translate('DolimateWebContactErrorUnavailable', $this->translate('DolimateErrorUnknown')),
			);
		}

		if (!$aiService->isConfigured()) {
			return array(
				'success' => false,
				'source' => self::SOURCE_WEB_SEARCH,
				'company_name' => $cleanName,
				'email' => '',
				'phone' => '',
				'url' => '',
				'found' => false,
				'unreachable' => false,
				'error' => $this->translate('DolimateAIErrorNotConfigured'),
			);
		}

		if ($aiService->getProvider() !== AIService::PROVIDER_GEMINI) {
			return array(
				'success' => false,
				'source' => self::SOURCE_WEB_SEARCH,
				'company_name' => $cleanName,
				'email' => '',
				'phone' => '',
				'url' => '',
				'found' => false,
				'unreachable' => false,
				'error' => $this->translate('DolimateWebContactErrorGeminiRequired'),
			);
		}

		$systemInstruction = "You are a factual company contact information researcher using Google Search.\n"
			."Explicitly search for the company's publicly listed email address, phone number, and official website for the EXACT company specified by the user:\n"
			."- email: ANY publicly listed business contact email clearly associated with this company in the search results — including general company addresses (e.g. info@, sales@, contact@, asiakaspalvelu@, myynti@), owner/founder/personal business emails (e.g. firstname@domain.fi), or emails on a related brand domain. Do NOT return third-party directory emails.\n"
			."- phone: main company switchboard, customer service, or publicly listed business contact phone number (no labels or extra text; include international country code if listed).\n"
			."- url: official company website URL (starting with https:// or http://). Do NOT return social media pages (Facebook, LinkedIn, Instagram) or third-party business directories (Finder, Fonecta, Kauppalehti, Asiakastieto, Vainu, Proff, Yritystele, etc.) as the official website.\n\n"
			."Strict verification rules:\n"
			."- NEVER guess, infer, construct, or fabricate an email, phone number, or URL (for example, do NOT invent info@company.fi unless that exact address explicitly appears in verified search results for this exact company).\n"
			."- If multiple companies share a similar name, verify using the provided town, country, and business ID; if still uncertain, leave fields empty.\n"
			."- Return an empty string \"\" for any field not clearly verified in search results.\n"
			."- Respond ONLY with a single valid JSON object with exact keys \"email\", \"phone\", and \"url\" (all strings) and no surrounding commentary:\n"
			."{\"email\": \"\", \"phone\": \"\", \"url\": \"\"}";

		$searchTermsHint = ($cleanCountry === 'FI')
			? 'Search explicitly for the company\'s public email address, phone number, and website (e.g. using terms like "sähköposti", "yhteystiedot", "puhelin", "email", "contact").'
			: 'Search explicitly for the company\'s public email address, phone number, and website (e.g. using terms like "email", "contact", "phone").';

		$promptLines = array(
			'Find verified publicly listed contact details for this exact company:',
			'Company name: '.$cleanName,
		);
		if ($cleanTown !== '') {
			$promptLines[] = 'Town/City: '.$cleanTown;
		}
		if ($cleanCountry !== '') {
			$promptLines[] = 'Country code: '.$cleanCountry;
		}
		if ($cleanBusinessId !== '') {
			$promptLines[] = 'Business ID / VAT ID: '.$cleanBusinessId;
		}
		$promptLines[] = $searchTermsHint;
		$userPrompt = implode("\n", $promptLines);

		try {
			$searchResult = $aiService->geminiGroundedSearch(
				$userPrompt,
				$systemInstruction,
				array(
					'temperature' => 0.1,
					'connect_timeout' => self::WEB_CONTACT_CONNECT_TIMEOUT,
					'timeout' => self::WEB_CONTACT_TIMEOUT,
				)
			);
		} catch (\Throwable $e) {
			if (function_exists('dol_syslog')) {
				dol_syslog('DoliMate CompanyRegistryService::lookupPublicContacts() exception: '.$e->getMessage(), LOG_WARNING);
			}
			return array(
				'success' => false,
				'source' => self::SOURCE_WEB_SEARCH,
				'company_name' => $cleanName,
				'email' => '',
				'phone' => '',
				'url' => '',
				'found' => false,
				'unreachable' => true,
				'error' => $this->translate('DolimateWebContactErrorUnavailable', $this->translate('DolimateErrorUnknown')),
			);
		}

		if (empty($searchResult['success'])) {
			$detail = trim((string) ($searchResult['error'] ?? ''));
			if ($detail === '') {
				$detail = $this->translate('DolimateErrorUnknown');
			}
			if (function_exists('dol_syslog')) {
				dol_syslog('DoliMate CompanyRegistryService::lookupPublicContacts() API error: '.$detail, LOG_WARNING);
			}
			return array(
				'success' => false,
				'source' => self::SOURCE_WEB_SEARCH,
				'company_name' => $cleanName,
				'email' => '',
				'phone' => '',
				'url' => '',
				'found' => false,
				'unreachable' => true,
				'error' => $this->translate('DolimateWebContactErrorUnavailable', $detail),
			);
		}

		$rawText = (string) ($searchResult['text'] ?? '');
		$parsed = $this->parseContactJsonResponse($rawText);
		if ($parsed === null) {
			if (function_exists('dol_syslog')) {
				dol_syslog('DoliMate CompanyRegistryService::lookupPublicContacts() failed to parse JSON response for '.$cleanName, LOG_WARNING);
			}
			return array(
				'success' => false,
				'source' => self::SOURCE_WEB_SEARCH,
				'company_name' => $cleanName,
				'email' => '',
				'phone' => '',
				'url' => '',
				'found' => false,
				'unreachable' => false,
				'error' => $this->translate('DolimateWebContactErrorParseFailed'),
			);
		}

		$email = $this->sanitizeContactEmail($parsed['email'] ?? '');
		$phone = $this->sanitizeContactPhone($parsed['phone'] ?? '');
		$url = $this->sanitizeContactUrl($parsed['url'] ?? '');
		$hasAnyContact = ($email !== '' || $phone !== '' || $url !== '');

		return array(
			'success' => true,
			'source' => self::SOURCE_WEB_SEARCH,
			'company_name' => $cleanName,
			'email' => $email,
			'phone' => $phone,
			'url' => $url,
			'found' => $hasAnyContact,
			'sources' => is_array($searchResult['sources'] ?? null) ? $searchResult['sources'] : array(),
			'message' => $hasAnyContact
				? $this->translate('DolimateWebContactNoticePublicSources')
				: $this->translate('DolimateWebContactNotFound', $cleanName),
		);
	}

	/**
	 * Resolve an AIService instance, instantiating it lazily when not injected.
	 *
	 * @return AIService|null
	 */
	private function resolveAIService(): ?AIService
	{
		if ($this->aiService !== null) {
			return $this->aiService;
		}

		if (!class_exists('AIService')) {
			$aiServicePath = __DIR__.'/aiservice.class.php';
			if (is_readable($aiServicePath)) {
				require_once $aiServicePath;
			}
		}

		if (class_exists('AIService') && $this->db !== null) {
			$this->aiService = new AIService($this->db, $this->langs);
			return $this->aiService;
		}

		return null;
	}

	/**
	 * Extract a JSON object from a Gemini text response (handling raw JSON, markdown code fences, or surrounding prose).
	 *
	 * @param string $rawText Raw text returned by Gemini
	 * @return array<string, mixed>|null
	 */
	private function parseContactJsonResponse(string $rawText): ?array
	{
		$trimmed = trim($rawText);
		if ($trimmed === '') {
			return null;
		}

		// 1. Direct JSON decode
		$direct = json_decode($trimmed, true);
		if (is_array($direct) && !array_is_list($direct)) {
			return $direct;
		}

		// 2. JSON wrapped in markdown code fences (```json ... ``` or ``` ... ```)
		if (preg_match_all('/```(?:json)?\s*(\{.*?\})\s*```/is', $trimmed, $matches) > 0) {
			foreach ($matches[1] as $candidate) {
				$decoded = json_decode(trim($candidate), true);
				if (is_array($decoded) && !array_is_list($decoded)) {
					return $decoded;
				}
			}
		}

		// 3. Fallback: scan balanced JSON objects within surrounding prose
		$len = strlen($trimmed);
		$depth = 0;
		$inString = false;
		$escaped = false;
		$startPos = -1;
		$fallbackObject = null;

		for ($i = 0; $i < $len; $i++) {
			$ch = $trimmed[$i];

			if ($inString) {
				if ($escaped) {
					$escaped = false;
				} elseif ($ch === '\\') {
					$escaped = true;
				} elseif ($ch === '"') {
					$inString = false;
				}
				continue;
			}

			if ($ch === '"') {
				$inString = true;
				continue;
			}

			if ($ch === '{') {
				if ($depth === 0) {
					$startPos = $i;
				}
				$depth++;
			} elseif ($ch === '}' && $depth > 0) {
				$depth--;
				if ($depth === 0 && $startPos >= 0) {
					$slice = substr($trimmed, $startPos, $i - $startPos + 1);
					$decoded = json_decode($slice, true);
					if (is_array($decoded) && !array_is_list($decoded)) {
						if (array_key_exists('email', $decoded) || array_key_exists('phone', $decoded) || array_key_exists('url', $decoded)) {
							return $decoded;
						}
						if ($fallbackObject === null) {
							$fallbackObject = $decoded;
						}
					}
					$startPos = -1;
				}
			}
		}

		return $fallbackObject;
	}

	/**
	 * Check whether a string is an empty/placeholder value rather than a real contact field.
	 *
	 * @param string $value Trimmed value
	 * @return bool
	 */
	private function isContactPlaceholder(string $value): bool
	{
		if ($value === '') {
			return true;
		}
		$lower = strtolower($value);
		return in_array($lower, array('n/a', 'na', 'none', 'null', 'unknown', '-', '--', '---'), true);
	}

	/**
	 * Sanitize and validate a company email address from grounded search output.
	 *
	 * @param mixed $value Raw email value
	 * @return string
	 */
	private function sanitizeContactEmail(mixed $value): string
	{
		if (!is_string($value)) {
			return '';
		}
		$clean = trim($value);
		if (stripos($clean, 'mailto:') === 0) {
			$clean = trim(substr($clean, 7));
		}
		if ($this->isContactPlaceholder($clean)) {
			return '';
		}
		return (filter_var($clean, FILTER_VALIDATE_EMAIL) !== false) ? $clean : '';
	}

	/**
	 * Sanitize and validate a company phone number from grounded search output.
	 *
	 * @param mixed $value Raw phone value
	 * @return string
	 */
	private function sanitizeContactPhone(mixed $value): string
	{
		if (!is_string($value)) {
			return '';
		}
		$clean = trim($value);
		if (stripos($clean, 'tel:') === 0) {
			$clean = trim(substr($clean, 4));
		}
		$clean = (string) preg_replace('/\s+/', ' ', $clean);
		if ($this->isContactPlaceholder($clean)) {
			return '';
		}
		if (preg_match('/^[+\d\s().\-]{5,30}$/', $clean) !== 1) {
			return '';
		}
		$digitCount = preg_match_all('/\d/', $clean);
		if ($digitCount < 5) {
			return '';
		}
		return $clean;
	}

	/**
	 * Sanitize and validate an official company website URL from grounded search output.
	 *
	 * @param mixed $value Raw URL value
	 * @return string
	 */
	private function sanitizeContactUrl(mixed $value): string
	{
		if (!is_string($value)) {
			return '';
		}
		$clean = rtrim(trim($value), '.,;');
		if ($this->isContactPlaceholder($clean)) {
			return '';
		}
		if (stripos($clean, 'www.') === 0) {
			$clean = 'https://'.$clean;
		}
		if (preg_match('#^https?://#i', $clean) !== 1) {
			return '';
		}
		return (filter_var($clean, FILTER_VALIDATE_URL) !== false) ? $clean : '';
	}

	/**
	 * Translate a language key without HTML entity encoding.
	 *
	 * @param string $key     Translation key
	 * @param string ...$args Optional format arguments
	 * @return string
	 */
	private function translate(string $key, string ...$args): string
	{
		if ($this->langs !== null) {
			return $this->langs->transnoentitiesnoconv($key, ...$args);
		}
		return $key;
	}
}
