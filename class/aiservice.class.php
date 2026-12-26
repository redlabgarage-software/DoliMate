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
 * \file    dolimate/class/aiservice.class.php
 * \ingroup dolimate
 * \brief   Unified pure-PHP cURL AI service supporting Google Gemini and OpenAI.
 */

declare(strict_types=1);

if (defined('DOL_DOCUMENT_ROOT') && !function_exists('dolDecrypt')) {
	require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
}

/**
 * Unified AI client for DoliMate supporting Google Gemini and OpenAI APIs
 * with conversation history, base64 file attachments (images, PDF, audio), and
 * tool / function calling using native PHP cURL.
 */
class AIService
{
	public const PROVIDER_GEMINI = 'gemini';
	public const PROVIDER_OPENAI = 'openai';

	public const DEFAULT_GEMINI_MODEL = 'gemini-2.5-flash';
	public const DEFAULT_OPENAI_MODEL = 'gpt-4o-mini';

	public const DEFAULT_CONNECT_TIMEOUT = 10;
	public const DEFAULT_TIMEOUT = 45;

	/** @var array<int, string> */
	public const ALLOWED_IMAGE_MIME_TYPES = array(
		'image/jpeg',
		'image/png',
		'image/webp',
	);

	/** @var array<int, string> */
	public const ALLOWED_DOCUMENT_MIME_TYPES = array(
		'application/pdf',
	);

	/** @var array<int, string> */
	public const ALLOWED_AUDIO_MIME_TYPES = array(
		'audio/mp4',
		'audio/webm',
		'audio/ogg',
		'audio/mpeg',
		'audio/wav',
		'audio/aac',
		'audio/flac',
	);

	/** @var array<int, string> */
	public const ALLOWED_MIME_TYPES = array(
		'image/jpeg',
		'image/png',
		'image/webp',
		'application/pdf',
		'audio/mp4',
		'audio/webm',
		'audio/ogg',
		'audio/mpeg',
		'audio/wav',
		'audio/aac',
		'audio/flac',
	);

	/**
	 * Normalize a MIME type string by stripping parameters (e.g. codecs) and mapping common aliases.
	 *
	 * @param string $mimeType Raw MIME type string
	 * @return string Normalized lowercase MIME type
	 */
	public static function normalizeMimeType(string $mimeType): string
	{
		$parts = explode(';', $mimeType, 2);
		$clean = strtolower(trim((string) ($parts[0] ?? '')));

		$aliases = array(
			'image/jpg' => 'image/jpeg',
			'audio/x-m4a' => 'audio/mp4',
			'audio/m4a' => 'audio/mp4',
			'audio/mp3' => 'audio/mpeg',
			'audio/x-wav' => 'audio/wav',
			'audio/wave' => 'audio/wav',
		);

		return $aliases[$clean] ?? $clean;
	}

	private const GEMINI_API_BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';
	private const OPENAI_CHAT_URL = 'https://api.openai.com/v1/chat/completions';

	private const MAX_RETRIES = 2;
	private const MAX_RETRY_DELAY_SECONDS = 3;
	/** @var array<int, int> */
	private const RETRYABLE_HTTP_CODES = array(429, 502, 503, 504);
	/** @var array<int, int> */
	private const RETRY_BACKOFF_SECONDS = array(1, 2);

	/** @var DoliDB */
	private DoliDB $db;

	/** @var Translate|null */
	private ?Translate $langs;

	/** @var string */
	private string $provider = self::PROVIDER_GEMINI;

	/** @var string */
	private string $model = self::DEFAULT_GEMINI_MODEL;

	/** @var string */
	private string $apiKey = '';

	/** @var int */
	private int $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT;

	/** @var int */
	private int $timeout = self::DEFAULT_TIMEOUT;

	/**
	 * Constructor. Loads provider, model, and decrypted API key from Dolibarr constants.
	 *
	 * @param DoliDB         $db    Dolibarr database handler
	 * @param Translate|null $langs Optional Dolibarr translation object (defaults to global $langs)
	 */
	public function __construct(DoliDB $db, ?Translate $langs = null)
	{
		$this->db = $db;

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

		$this->loadConfig();
	}

	/**
	 * Load AI configuration from Dolibarr global constants and decrypt the API key.
	 *
	 * @return void
	 */
	public function loadConfig(): void
	{
		$provider = trim((string) getDolGlobalString('DOLIMATE_AI_PROVIDER', self::PROVIDER_GEMINI));
		$this->provider = $provider !== '' ? $provider : self::PROVIDER_GEMINI;

		$defaultModel = ($this->provider === self::PROVIDER_OPENAI)
			? self::DEFAULT_OPENAI_MODEL
			: self::DEFAULT_GEMINI_MODEL;

		$model = trim((string) getDolGlobalString('DOLIMATE_AI_MODEL', $defaultModel));
		$this->model = $model !== '' ? $model : $defaultModel;

		$encryptedApiKey = (string) getDolGlobalString('DOLIMATE_AI_API_KEY', '');
		if ($encryptedApiKey !== '' && function_exists('dolDecrypt')) {
			$this->apiKey = trim((string) dolDecrypt($encryptedApiKey));
		} else {
			$this->apiKey = '';
		}
	}

	/**
	 * Get the active provider identifier ('gemini' or 'openai').
	 *
	 * @return string
	 */
	public function getProvider(): string
	{
		return $this->provider;
	}

	/**
	 * Get the active model identifier.
	 *
	 * @return string
	 */
	public function getModel(): string
	{
		return $this->model;
	}

	/**
	 * Check whether an API key is configured.
	 *
	 * @return bool
	 */
	public function isConfigured(): bool
	{
		return $this->apiKey !== '';
	}

	/**
	 * Configure cURL connection and total request timeouts in seconds.
	 *
	 * @param int $connectTimeout Connection timeout in seconds (minimum 1)
	 * @param int $timeout        Total request timeout in seconds (minimum 5)
	 * @return void
	 */
	public function setTimeouts(int $connectTimeout, int $timeout): void
	{
		$this->connectTimeout = max(1, $connectTimeout);
		$this->timeout = max(5, $timeout);
	}

	/**
	 * Send a chat completion request to the configured AI provider.
	 *
	 * Unified $messages item formats:
	 * - User message:
	 *   [
	 *       'role'        => 'user',
	 *       'content'     => 'Please process this receipt.',
	 *       'attachments' => [
	 *           ['mime_type' => 'image/jpeg', 'data' => '<base64>', 'filename' => 'receipt.jpg'],
	 *       ],
	 *   ]
	 * - Assistant message (text and/or prior tool calls):
	 *   [
	 *       'role'       => 'assistant',
	 *       'content'    => '',
	 *       'tool_calls' => [
	 *           ['id' => 'call_1', 'name' => 'search_thirdparty', 'arguments' => ['query' => 'Acme']],
	 *       ],
	 *   ]
	 * - Tool execution result message:
	 *   [
	 *       'role'         => 'tool',
	 *       'tool_call_id' => 'call_1',
	 *       'name'         => 'search_thirdparty',
	 *       'content'      => ['matches' => [...]], // array or JSON/plain string
	 *   ]
	 *
	 * Unified $tools item format (OpenAI-wrapped format is also accepted):
	 *   [
	 *       'name'        => 'search_thirdparty',
	 *       'description' => 'Search third parties by name or VAT number.',
	 *       'parameters'  => [
	 *           'type'       => 'object',
	 *           'properties' => ['query' => ['type' => 'string']],
	 *           'required'   => ['query'],
	 *       ],
	 *   ]
	 *
	 * @param array<int, array<string, mixed>> $messages     Conversation history
	 * @param string                           $systemPrompt Optional system instruction
	 * @param array<int, array<string, mixed>> $tools        Optional tool/function definitions
	 * @param array<string, mixed>             $options      Optional overrides: temperature, max_tokens, timeout, connect_timeout
	 * @return array{
	 *     success: bool,
	 *     text: string,
	 *     tool_calls: array<int, array{id: string, name: string, arguments: array<string, mixed>}>,
	 *     error: string
	 * }
	 */
	public function chat(
		array $messages,
		string $systemPrompt = '',
		array $tools = array(),
		array $options = array()
	): array {
		if (!function_exists('curl_init')) {
			return $this->errorResponse($this->translate('DolimateErrorCurlMissing'));
		}

		if ($this->apiKey === '') {
			return $this->errorResponse($this->translate('DolimateAIErrorNotConfigured'));
		}

		if (!in_array($this->provider, array(self::PROVIDER_GEMINI, self::PROVIDER_OPENAI), true)) {
			return $this->errorResponse($this->translate('DolimateAIErrorUnsupportedProvider', $this->provider));
		}

		// Extract any inline system messages and merge with explicit $systemPrompt
		$systemParts = array();
		if (trim($systemPrompt) !== '') {
			$systemParts[] = trim($systemPrompt);
		}

		$conversationMessages = array();
		foreach ($messages as $message) {
			if (!is_array($message)) {
				continue;
			}
			$role = strtolower(trim((string) ($message['role'] ?? '')));
			if ($role === 'system') {
				$sysContent = trim((string) ($message['content'] ?? ''));
				if ($sysContent !== '') {
					$systemParts[] = $sysContent;
				}
				continue;
			}
			$conversationMessages[] = $message;
		}

		if (empty($conversationMessages)) {
			return $this->errorResponse($this->translate('DolimateAIErrorEmptyMessages'));
		}

		$mergedSystemPrompt = implode("\n\n", $systemParts);

		// Validate and normalize attachments across all messages before dispatching
		$normalizedMessages = array();
		foreach ($conversationMessages as $message) {
			$validated = $this->validateMessageAttachments($message);
			if (!$validated['valid']) {
				return $this->errorResponse($validated['error']);
			}
			$normalizedMessages[] = $validated['message'];
		}

		$normalizedTools = $this->normalizeToolDefinitions($tools);

		if ($this->provider === self::PROVIDER_OPENAI) {
			return $this->sendOpenAIRequest($normalizedMessages, $mergedSystemPrompt, $normalizedTools, $options);
		}

		return $this->sendGeminiRequest($normalizedMessages, $mergedSystemPrompt, $normalizedTools, $options);
	}

	/**
	 * Send a lightweight single-turn request to Google Gemini with Google Search Grounding enabled.
	 *
	 * @param string               $prompt       User prompt for the grounded search
	 * @param string               $systemPrompt Optional system instruction
	 * @param array<string, mixed> $options      Optional overrides: temperature, max_tokens, timeout, connect_timeout
	 * @return array{
	 *     success: bool,
	 *     text: string,
	 *     sources: array<int, array{title: string, url: string}>,
	 *     error: string
	 * }
	 */
	public function geminiGroundedSearch(
		string $prompt,
		string $systemPrompt = '',
		array $options = array()
	): array {
		if (!function_exists('curl_init')) {
			return array(
				'success' => false,
				'text' => '',
				'sources' => array(),
				'error' => $this->translate('DolimateErrorCurlMissing'),
			);
		}

		if ($this->apiKey === '') {
			return array(
				'success' => false,
				'text' => '',
				'sources' => array(),
				'error' => $this->translate('DolimateAIErrorNotConfigured'),
			);
		}

		if ($this->provider !== self::PROVIDER_GEMINI) {
			return array(
				'success' => false,
				'text' => '',
				'sources' => array(),
				'error' => $this->translate('DolimateWebContactErrorGeminiRequired'),
			);
		}

		$cleanPrompt = trim($prompt);
		if ($cleanPrompt === '') {
			return array(
				'success' => false,
				'text' => '',
				'sources' => array(),
				'error' => $this->translate('DolimateAIErrorEmptyMessages'),
			);
		}

		$payload = array(
			'contents' => array(
				array(
					'role' => 'user',
					'parts' => array(
						array('text' => $cleanPrompt),
					),
				),
			),
			'tools' => array(
				array('google_search' => new stdClass()),
			),
		);

		$cleanSystem = trim($systemPrompt);
		if ($cleanSystem !== '') {
			$payload['systemInstruction'] = array(
				'parts' => array(
					array('text' => $cleanSystem),
				),
			);
		}

		$generationConfig = array();
		if (isset($options['temperature']) && is_numeric($options['temperature'])) {
			$generationConfig['temperature'] = (float) $options['temperature'];
		}
		if (isset($options['max_tokens']) && is_numeric($options['max_tokens'])) {
			$generationConfig['maxOutputTokens'] = (int) $options['max_tokens'];
		}
		if (!empty($generationConfig)) {
			$payload['generationConfig'] = $generationConfig;
		}

		$effectiveOptions = $options;
		if (!isset($effectiveOptions['connect_timeout'])) {
			$effectiveOptions['connect_timeout'] = 5;
		}
		if (!isset($effectiveOptions['timeout'])) {
			$effectiveOptions['timeout'] = 15;
		}

		$url = self::GEMINI_API_BASE.rawurlencode($this->model).':generateContent';
		$headers = array(
			'Content-Type: application/json',
			'Accept: application/json',
			'x-goog-api-key: '.$this->apiKey,
		);

		$httpResult = $this->executePostJson($url, $headers, $payload, $effectiveOptions);
		if (!$httpResult['ok']) {
			return array(
				'success' => false,
				'text' => '',
				'sources' => array(),
				'error' => (string) $httpResult['error'],
			);
		}

		$parsed = $this->parseGeminiResponse($httpResult['data']);
		if (empty($parsed['success'])) {
			return array(
				'success' => false,
				'text' => '',
				'sources' => array(),
				'error' => (string) ($parsed['error'] ?? $this->translate('DolimateAIErrorInvalidResponse', $this->getProviderLabel())),
			);
		}

		return array(
			'success' => true,
			'text' => (string) $parsed['text'],
			'sources' => $this->extractGeminiGroundingSources($httpResult['data']),
			'error' => '',
		);
	}

	/**
	 * Extract up to 5 unique web grounding sources from a Gemini generateContent response.
	 *
	 * @param array<string, mixed> $data Decoded Gemini API response
	 * @return array<int, array{title: string, url: string}>
	 */
	private function extractGeminiGroundingSources(array $data): array
	{
		$chunks = $data['candidates'][0]['groundingMetadata']['groundingChunks'] ?? null;
		if (!is_array($chunks)) {
			return array();
		}

		$sources = array();
		$seenUrls = array();

		foreach ($chunks as $chunk) {
			if (!is_array($chunk) || empty($chunk['web']) || !is_array($chunk['web'])) {
				continue;
			}
			$uri = trim((string) ($chunk['web']['uri'] ?? ''));
			if ($uri === '' || isset($seenUrls[$uri])) {
				continue;
			}
			$seenUrls[$uri] = true;
			$sources[] = array(
				'title' => trim((string) ($chunk['web']['title'] ?? '')),
				'url' => $uri,
			);
			if (count($sources) >= 5) {
				break;
			}
		}

		return $sources;
	}

	/**
	 * Build and send a request to the Google Gemini generateContent API.
	 *
	 * @param array<int, array<string, mixed>> $messages     Normalized conversation history
	 * @param string                           $systemPrompt Merged system prompt
	 * @param array<int, array<string, mixed>> $tools        Normalized tool definitions
	 * @param array<string, mixed>             $options      Optional request parameters
	 * @return array{success: bool, text: string, tool_calls: array<int, array{id: string, name: string, arguments: array<string, mixed>}>, error: string}
	 */
	private function sendGeminiRequest(
		array $messages,
		string $systemPrompt,
		array $tools,
		array $options
	): array {
		$payload = array(
			'contents' => $this->buildGeminiContents($messages),
		);

		if ($systemPrompt !== '') {
			$payload['systemInstruction'] = array(
				'parts' => array(
					array('text' => $systemPrompt),
				),
			);
		}

		if (!empty($tools)) {
			$declarations = array();
			foreach ($tools as $tool) {
				$declaration = array(
					'name' => $tool['name'],
					'description' => $tool['description'],
				);
				if (!empty($tool['parameters'])) {
					$declaration['parameters'] = $this->prepareSchemaForJson($tool['parameters']);
				}
				$declarations[] = $declaration;
			}
			$payload['tools'] = array(
				array('functionDeclarations' => $declarations),
			);
		}

		$generationConfig = array();
		if (isset($options['temperature']) && is_numeric($options['temperature'])) {
			$generationConfig['temperature'] = (float) $options['temperature'];
		}
		if (isset($options['max_tokens']) && is_numeric($options['max_tokens'])) {
			$generationConfig['maxOutputTokens'] = (int) $options['max_tokens'];
		}
		if (!empty($generationConfig)) {
			$payload['generationConfig'] = $generationConfig;
		}

		$url = self::GEMINI_API_BASE.rawurlencode($this->model).':generateContent';
		$headers = array(
			'Content-Type: application/json',
			'Accept: application/json',
			'x-goog-api-key: '.$this->apiKey,
		);

		$httpResult = $this->executePostJson($url, $headers, $payload, $options);
		if (!$httpResult['ok']) {
			return $this->errorResponse($httpResult['error']);
		}

		return $this->parseGeminiResponse($httpResult['data']);
	}

	/**
	 * Convert unified conversation messages into Gemini 'contents' format.
	 *
	 * @param array<int, array<string, mixed>> $messages Normalized conversation history
	 * @return array<int, array<string, mixed>>
	 */
	private function buildGeminiContents(array $messages): array
	{
		$contents = array();
		$toolNameById = $this->buildToolCallNameMap($messages);
		$pendingToolParts = array();

		$flushToolParts = static function () use (&$contents, &$pendingToolParts): void {
			if (!empty($pendingToolParts)) {
				$contents[] = array(
					'role' => 'user',
					'parts' => $pendingToolParts,
				);
				$pendingToolParts = array();
			}
		};

		foreach ($messages as $message) {
			$role = strtolower(trim((string) ($message['role'] ?? 'user')));

			if ($role === 'tool') {
				$toolCallId = (string) ($message['tool_call_id'] ?? '');
				$toolName = trim((string) ($message['name'] ?? ''));
				if ($toolName === '' && $toolCallId !== '' && isset($toolNameById[$toolCallId])) {
					$toolName = $toolNameById[$toolCallId];
				}

				$pendingToolParts[] = array(
					'functionResponse' => array(
						'name' => $toolName,
						'response' => $this->normalizeGeminiFunctionResponse($message['content'] ?? ''),
					),
				);
				continue;
			}

			$flushToolParts();

			if ($role === 'assistant' || $role === 'model') {
				$parts = array();
				$text = (string) ($message['content'] ?? '');
				if ($text !== '') {
					$parts[] = array('text' => $text);
				}

				if (!empty($message['tool_calls']) && is_array($message['tool_calls'])) {
					foreach ($message['tool_calls'] as $toolCall) {
						if (!is_array($toolCall) || empty($toolCall['name'])) {
							continue;
						}
						$args = $this->decodeArgumentsToArray($toolCall['arguments'] ?? array());
						$fnPart = array(
							'functionCall' => array(
								'name' => (string) $toolCall['name'],
								'args' => empty($args) ? new stdClass() : $args,
							),
						);
						if (!empty($toolCall['thought_signature']) && is_string($toolCall['thought_signature'])) {
							$fnPart['thoughtSignature'] = $toolCall['thought_signature'];
						}
						$parts[] = $fnPart;
					}
				}

				if (!empty($parts)) {
					$contents[] = array(
						'role' => 'model',
						'parts' => $parts,
					);
				}
				continue;
			}

			// Default: 'user'
			$parts = array();
			$text = (string) ($message['content'] ?? '');
			if ($text !== '') {
				$parts[] = array('text' => $text);
			}

			if (!empty($message['attachments']) && is_array($message['attachments'])) {
				foreach ($message['attachments'] as $attachment) {
					$parts[] = array(
						'inline_data' => array(
							'mime_type' => $attachment['mime_type'],
							'data' => $attachment['data'],
						),
					);
				}
			}

			if (!empty($parts)) {
				$contents[] = array(
					'role' => 'user',
					'parts' => $parts,
				);
			}
		}

		$flushToolParts();

		return $contents;
	}

	/**
	 * Parse a decoded Gemini API response into the normalized result array.
	 *
	 * @param array<string, mixed> $data Decoded JSON response from Gemini
	 * @return array{success: bool, text: string, tool_calls: array<int, array{id: string, name: string, arguments: array<string, mixed>}>, error: string}
	 */
	private function parseGeminiResponse(array $data): array
	{
		$providerLabel = $this->getProviderLabel();

		if (empty($data['candidates']) || !is_array($data['candidates'])) {
			if (!empty($data['promptFeedback']['blockReason'])) {
				return $this->errorResponse(
					$this->translate(
						'DolimateAIErrorBlocked',
						$providerLabel,
						(string) $data['promptFeedback']['blockReason']
					)
				);
			}
			return $this->errorResponse($this->translate('DolimateAIErrorInvalidResponse', $providerLabel));
		}

		$candidate = $data['candidates'][0] ?? null;
		if (!is_array($candidate)) {
			return $this->errorResponse($this->translate('DolimateAIErrorInvalidResponse', $providerLabel));
		}

		$parts = $candidate['content']['parts'] ?? null;
		if (!is_array($parts)) {
			$finishReason = (string) ($candidate['finishReason'] ?? '');
			if ($finishReason !== '' && $finishReason !== 'STOP') {
				return $this->errorResponse($this->translate('DolimateAIErrorBlocked', $providerLabel, $finishReason));
			}
			return $this->errorResponse($this->translate('DolimateAIErrorInvalidResponse', $providerLabel));
		}

		$textChunks = array();
		$toolCalls = array();
		$callIndex = 0;

		foreach ($parts as $part) {
			if (!is_array($part)) {
				continue;
			}

			// Skip internal thinking parts returned by reasoning models
			if (!empty($part['thought'])) {
				continue;
			}

			if (isset($part['text']) && is_string($part['text'])) {
				$textChunks[] = $part['text'];
			}

			if (isset($part['functionCall']) && is_array($part['functionCall'])) {
				$callIndex++;
				$fnCall = $part['functionCall'];
				$callId = !empty($fnCall['id'])
					? (string) $fnCall['id']
					: 'gemini_call_'.$callIndex.'_'.bin2hex(random_bytes(4));

				$parsedCall = array(
					'id' => $callId,
					'name' => (string) ($fnCall['name'] ?? ''),
					'arguments' => $this->decodeArgumentsToArray($fnCall['args'] ?? array()),
				);
				if (!empty($part['thoughtSignature']) && is_string($part['thoughtSignature'])) {
					$parsedCall['thought_signature'] = $part['thoughtSignature'];
				}
				$toolCalls[] = $parsedCall;
			}
		}

		return array(
			'success' => true,
			'text' => trim(implode("\n", $textChunks)),
			'tool_calls' => $toolCalls,
			'error' => '',
		);
	}

	/**
	 * Build and send a request to the OpenAI Chat Completions API.
	 *
	 * @param array<int, array<string, mixed>> $messages     Normalized conversation history
	 * @param string                           $systemPrompt Merged system prompt
	 * @param array<int, array<string, mixed>> $tools        Normalized tool definitions
	 * @param array<string, mixed>             $options      Optional request parameters
	 * @return array{success: bool, text: string, tool_calls: array<int, array{id: string, name: string, arguments: array<string, mixed>}>, error: string}
	 */
	private function sendOpenAIRequest(
		array $messages,
		string $systemPrompt,
		array $tools,
		array $options
	): array {
		$payload = array(
			'model' => $this->model,
			'messages' => $this->buildOpenAIMessages($messages, $systemPrompt),
		);

		if (!empty($tools)) {
			$openAITools = array();
			foreach ($tools as $tool) {
				$fnDef = array(
					'name' => $tool['name'],
					'description' => $tool['description'],
				);
				if (!empty($tool['parameters'])) {
					$fnDef['parameters'] = $this->prepareSchemaForJson($tool['parameters']);
				}
				$openAITools[] = array(
					'type' => 'function',
					'function' => $fnDef,
				);
			}
			$payload['tools'] = $openAITools;
		}

		if (isset($options['temperature']) && is_numeric($options['temperature'])) {
			$payload['temperature'] = (float) $options['temperature'];
		}
		if (isset($options['max_tokens']) && is_numeric($options['max_tokens'])) {
			$payload['max_completion_tokens'] = (int) $options['max_tokens'];
		}

		$headers = array(
			'Content-Type: application/json',
			'Accept: application/json',
			'Authorization: Bearer '.$this->apiKey,
		);

		$httpResult = $this->executePostJson(self::OPENAI_CHAT_URL, $headers, $payload, $options);
		if (!$httpResult['ok']) {
			return $this->errorResponse($httpResult['error']);
		}

		return $this->parseOpenAIResponse($httpResult['data']);
	}

	/**
	 * Convert unified conversation messages into OpenAI Chat Completions format.
	 *
	 * @param array<int, array<string, mixed>> $messages     Normalized conversation history
	 * @param string                           $systemPrompt Merged system prompt
	 * @return array<int, array<string, mixed>>
	 */
	private function buildOpenAIMessages(array $messages, string $systemPrompt): array
	{
		$openAIMessages = array();

		if ($systemPrompt !== '') {
			$openAIMessages[] = array(
				'role' => 'system',
				'content' => $systemPrompt,
			);
		}

		foreach ($messages as $message) {
			$role = strtolower(trim((string) ($message['role'] ?? 'user')));

			if ($role === 'tool') {
				$rawContent = $message['content'] ?? '';
				if (is_string($rawContent)) {
					$serializedContent = $rawContent;
				} else {
					$encoded = json_encode($rawContent, JSON_UNESCAPED_UNICODE);
					$serializedContent = is_string($encoded) ? $encoded : '';
				}

				$openAIMessages[] = array(
					'role' => 'tool',
					'tool_call_id' => (string) ($message['tool_call_id'] ?? ''),
					'content' => $serializedContent,
				);
				continue;
			}

			if ($role === 'assistant' || $role === 'model') {
				$text = (string) ($message['content'] ?? '');
				$entry = array(
					'role' => 'assistant',
					'content' => $text,
				);

				if (!empty($message['tool_calls']) && is_array($message['tool_calls'])) {
					$formattedCalls = array();
					foreach ($message['tool_calls'] as $index => $toolCall) {
						if (!is_array($toolCall) || empty($toolCall['name'])) {
							continue;
						}
						$args = $this->decodeArgumentsToArray($toolCall['arguments'] ?? array());
						$encodedArgs = json_encode(empty($args) ? new stdClass() : $args, JSON_UNESCAPED_UNICODE);

						$formattedCalls[] = array(
							'id' => !empty($toolCall['id']) ? (string) $toolCall['id'] : 'call_'.($index + 1),
							'type' => 'function',
							'function' => array(
								'name' => (string) $toolCall['name'],
								'arguments' => is_string($encodedArgs) ? $encodedArgs : '{}',
							),
						);
					}

					if (!empty($formattedCalls)) {
						$entry['tool_calls'] = $formattedCalls;
						if ($text === '') {
							$entry['content'] = null;
						}
					}
				}

				$openAIMessages[] = $entry;
				continue;
			}

			// Default: 'user'
			$text = (string) ($message['content'] ?? '');
			$attachments = (!empty($message['attachments']) && is_array($message['attachments']))
				? $message['attachments']
				: array();

			if (empty($attachments)) {
				$openAIMessages[] = array(
					'role' => 'user',
					'content' => $text,
				);
				continue;
			}

			$contentBlocks = array();
			if ($text !== '') {
				$contentBlocks[] = array(
					'type' => 'text',
					'text' => $text,
				);
			}

			foreach ($attachments as $attachment) {
				$mimeType = $attachment['mime_type'];
				$base64Data = $attachment['data'];
				$filename = $attachment['filename'];

				if ($mimeType === 'application/pdf') {
					$contentBlocks[] = array(
						'type' => 'file',
						'file' => array(
							'filename' => $filename !== '' ? $filename : 'document.pdf',
							'file_data' => 'data:application/pdf;base64,'.$base64Data,
						),
					);
				} elseif (in_array($mimeType, self::ALLOWED_AUDIO_MIME_TYPES, true)) {
					$audioFormatMap = array(
						'audio/mpeg' => 'mp3',
						'audio/wav' => 'wav',
						'audio/mp4' => 'mp4',
						'audio/webm' => 'webm',
						'audio/ogg' => 'ogg',
						'audio/aac' => 'aac',
						'audio/flac' => 'flac',
					);
					$audioFormat = $audioFormatMap[$mimeType] ?? 'mp3';
					$contentBlocks[] = array(
						'type' => 'input_audio',
						'input_audio' => array(
							'data' => $base64Data,
							'format' => $audioFormat,
						),
					);
				} else {
					$contentBlocks[] = array(
						'type' => 'image_url',
						'image_url' => array(
							'url' => 'data:'.$mimeType.';base64,'.$base64Data,
						),
					);
				}
			}

			$openAIMessages[] = array(
				'role' => 'user',
				'content' => $contentBlocks,
			);
		}

		return $openAIMessages;
	}

	/**
	 * Parse a decoded OpenAI Chat Completions response into the normalized result array.
	 *
	 * @param array<string, mixed> $data Decoded JSON response from OpenAI
	 * @return array{success: bool, text: string, tool_calls: array<int, array{id: string, name: string, arguments: array<string, mixed>}>, error: string}
	 */
	private function parseOpenAIResponse(array $data): array
	{
		$providerLabel = $this->getProviderLabel();

		if (empty($data['choices']) || !is_array($data['choices'])) {
			return $this->errorResponse($this->translate('DolimateAIErrorInvalidResponse', $providerLabel));
		}

		$choice = $data['choices'][0] ?? null;
		if (!is_array($choice) || !isset($choice['message']) || !is_array($choice['message'])) {
			return $this->errorResponse($this->translate('DolimateAIErrorInvalidResponse', $providerLabel));
		}

		$message = $choice['message'];

		$text = '';
		if (isset($message['content']) && is_string($message['content'])) {
			$text = trim($message['content']);
		} elseif (isset($message['content']) && is_array($message['content'])) {
			$chunks = array();
			foreach ($message['content'] as $part) {
				if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
					$chunks[] = $part['text'];
				}
			}
			$text = trim(implode("\n", $chunks));
		}

		$toolCalls = array();
		if (!empty($message['tool_calls']) && is_array($message['tool_calls'])) {
			foreach ($message['tool_calls'] as $index => $tc) {
				if (!is_array($tc) || empty($tc['function']) || !is_array($tc['function'])) {
					continue;
				}
				$fn = $tc['function'];
				$callId = !empty($tc['id']) ? (string) $tc['id'] : 'openai_call_'.($index + 1);
				$toolCalls[] = array(
					'id' => $callId,
					'name' => (string) ($fn['name'] ?? ''),
					'arguments' => $this->decodeArgumentsToArray($fn['arguments'] ?? array()),
				);
			}
		}

		return array(
			'success' => true,
			'text' => $text,
			'tool_calls' => $toolCalls,
			'error' => '',
		);
	}

	/**
	 * Execute a JSON HTTP POST request using native PHP cURL with automatic retries
	 * for transient HTTP errors (429, 502, 503, 504) and temporary connection timeouts.
	 *
	 * @param string               $url     Endpoint URL
	 * @param array<int, string>   $headers HTTP request headers
	 * @param array<string, mixed> $payload Request body array
	 * @param array<string, mixed> $options Optional timeout overrides
	 * @return array{ok: bool, data: array<string, mixed>, error: string}
	 */
	private function executePostJson(
		string $url,
		array $headers,
		array $payload,
		array $options = array()
	): array {
		$providerLabel = $this->getProviderLabel();

		$jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE);
		if (!is_string($jsonBody)) {
			return array(
				'ok' => false,
				'data' => array(),
				'error' => $this->translate('DolimateAIErrorJsonEncode'),
			);
		}

		$connectTimeout = isset($options['connect_timeout']) && is_numeric($options['connect_timeout'])
			? max(1, (int) $options['connect_timeout'])
			: $this->connectTimeout;
		$timeout = isset($options['timeout']) && is_numeric($options['timeout'])
			? max(5, (int) $options['timeout'])
			: $this->timeout;
		$connectTimeout = min($connectTimeout, $timeout);

		$maxAttempts = self::MAX_RETRIES + 1;
		$requestStartedAt = microtime(true);
		$timeoutErrno = defined('CURLE_OPERATION_TIMEDOUT') ? CURLE_OPERATION_TIMEDOUT : 28;
		$connectErrno = defined('CURLE_COULDNT_CONNECT') ? CURLE_COULDNT_CONNECT : 7;

		for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
			if ($attempt === 1) {
				$attemptTimeout = $timeout;
			} else {
				$elapsedTotal = (int) floor(microtime(true) - $requestStartedAt);
				$attemptTimeout = max(5, min($timeout, $timeout - $elapsedTotal));
			}
			$attemptConnectTimeout = min($connectTimeout, $attemptTimeout);

			$ch = curl_init($url);
			if ($ch === false) {
				return array(
					'ok' => false,
					'data' => array(),
					'error' => $this->translate('DolimateAIErrorCurlInit'),
				);
			}

			$retryAfterHeader = null;
			curl_setopt_array($ch, array(
				CURLOPT_POST => true,
				CURLOPT_POSTFIELDS => $jsonBody,
				CURLOPT_HTTPHEADER => $headers,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => $attemptConnectTimeout,
				CURLOPT_TIMEOUT => $attemptTimeout,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_HEADERFUNCTION => static function ($curlHandle, string $headerLine) use (&$retryAfterHeader): int {
					$len = strlen($headerLine);
					$parts = explode(':', $headerLine, 2);
					if (count($parts) === 2 && strtolower(trim($parts[0])) === 'retry-after') {
						$retryAfterHeader = trim($parts[1]);
					}
					return $len;
				},
			));

			$attemptStartedAt = microtime(true);
			$responseBody = curl_exec($ch);
			$curlErrno = curl_errno($ch);
			$curlError = curl_error($ch);
			$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$connectTime = (float) curl_getinfo($ch, CURLINFO_CONNECT_TIME);
			curl_close($ch);
			$attemptElapsed = microtime(true) - $attemptStartedAt;

			if ($curlErrno !== 0) {
				$isConnectTimeout = (
					$curlErrno === $connectErrno
					|| (
						$curlErrno === $timeoutErrno
						&& (
							$connectTime <= 0.0
							|| stripos($curlError, 'connect') !== false
							|| $attemptElapsed <= ($attemptConnectTimeout + 2.0)
						)
					)
				);

				if ($isConnectTimeout) {
					$defaultBackoff = self::RETRY_BACKOFF_SECONDS[$attempt - 1] ?? 2;
					$delaySeconds = max(1, min(self::MAX_RETRY_DELAY_SECONDS, $defaultBackoff));
					$remainingAfterSleep = $timeout - (int) ceil(microtime(true) - $requestStartedAt) - $delaySeconds;

					if ($attempt < $maxAttempts && $remainingAfterSleep >= 5) {
						$this->logRetryWarning(sprintf(
							'DoliMate AIService: temporary cURL connection error (errno %d) contacting %s (model: %s); retrying attempt %d/%d in %ds',
							$curlErrno,
							$this->provider,
							$this->model,
							$attempt + 1,
							$maxAttempts,
							$delaySeconds
						));
						sleep($delaySeconds);
						continue;
					}

					$this->logRetryWarning(sprintf(
						'DoliMate AIService: temporary cURL connection error (errno %d) contacting %s (model: %s) persisted after %d attempt(s)',
						$curlErrno,
						$this->provider,
						$this->model,
						$attempt
					));
					return array(
						'ok' => false,
						'data' => array(),
						'error' => $this->translate('DolimateAIErrorTimeoutRetriesExhausted', $providerLabel),
					);
				}

				if ($curlErrno === $timeoutErrno) {
					return array(
						'ok' => false,
						'data' => array(),
						'error' => $this->translate('DolimateAIErrorTimeout', $providerLabel),
					);
				}

				$detail = $curlError !== '' ? $curlError : $this->translate('DolimateErrorUnknown');
				return array(
					'ok' => false,
					'data' => array(),
					'error' => $this->translate('DolimateAIErrorNetwork', $providerLabel, $detail),
				);
			}

			$decoded = is_string($responseBody) ? json_decode($responseBody, true) : null;

			if ($httpCode < 200 || $httpCode >= 300) {
				if (in_array($httpCode, self::RETRYABLE_HTTP_CODES, true)) {
					$defaultBackoff = self::RETRY_BACKOFF_SECONDS[$attempt - 1] ?? 2;
					$parsedRetryAfter = $this->parseRetryAfterSeconds($retryAfterHeader);
					$delaySeconds = $parsedRetryAfter !== null ? $parsedRetryAfter : $defaultBackoff;
					$delaySeconds = max(1, min(self::MAX_RETRY_DELAY_SECONDS, $delaySeconds));
					$remainingAfterSleep = $timeout - (int) ceil(microtime(true) - $requestStartedAt) - $delaySeconds;

					if ($attempt < $maxAttempts && $remainingAfterSleep >= 5) {
						$this->logRetryWarning(sprintf(
							'DoliMate AIService: transient HTTP %d from %s (model: %s); retrying attempt %d/%d in %ds',
							$httpCode,
							$this->provider,
							$this->model,
							$attempt + 1,
							$maxAttempts,
							$delaySeconds
						));
						sleep($delaySeconds);
						continue;
					}

					$this->logRetryWarning(sprintf(
						'DoliMate AIService: transient HTTP %d from %s (model: %s) persisted after %d attempt(s)',
						$httpCode,
						$this->provider,
						$this->model,
						$attempt
					));
					return array(
						'ok' => false,
						'data' => array(),
						'error' => $this->translate('DolimateAIErrorTransientExhausted', $providerLabel, (string) $httpCode),
					);
				}

				$detail = '';
				if (is_array($decoded) && !empty($decoded['error']['message'])) {
					$detail = (string) $decoded['error']['message'];
				} else {
					$detail = $this->translate('DolimateErrorUnknown');
				}

				return array(
					'ok' => false,
					'data' => array(),
					'error' => $this->translate('DolimateAIErrorHttp', $providerLabel, (string) $httpCode, $detail),
				);
			}

			if (!is_array($decoded)) {
				return array(
					'ok' => false,
					'data' => array(),
					'error' => $this->translate('DolimateAIErrorInvalidResponse', $providerLabel),
				);
			}

			return array(
				'ok' => true,
				'data' => $decoded,
				'error' => '',
			);
		}

		return array(
			'ok' => false,
			'data' => array(),
			'error' => $this->translate('DolimateAIErrorInvalidResponse', $providerLabel),
		);
	}

	/**
	 * Parse an HTTP Retry-After header value (seconds or HTTP-date) into a capped delay in seconds.
	 *
	 * @param string|null $headerValue Raw Retry-After header value
	 * @return int|null Delay in seconds (1..MAX_RETRY_DELAY_SECONDS), or null if unparseable
	 */
	private function parseRetryAfterSeconds(?string $headerValue): ?int
	{
		if ($headerValue === null) {
			return null;
		}

		$trimmed = trim($headerValue);
		if ($trimmed === '') {
			return null;
		}

		if (is_numeric($trimmed)) {
			$seconds = (int) ceil((float) $trimmed);
			return max(1, min(self::MAX_RETRY_DELAY_SECONDS, $seconds));
		}

		$timestamp = strtotime($trimmed);
		if ($timestamp !== false) {
			$diff = $timestamp - time();
			return max(1, min(self::MAX_RETRY_DELAY_SECONDS, $diff));
		}

		return null;
	}

	/**
	 * Log a retry warning via Dolibarr's dol_syslog() when available.
	 *
	 * @param string $message Warning message (must never contain secrets or API keys)
	 * @return void
	 */
	private function logRetryWarning(string $message): void
	{
		if (function_exists('dol_syslog')) {
			dol_syslog($message, LOG_WARNING);
		}
	}

	/**
	 * Validate and normalize file attachments on a message.
	 *
	 * @param array<string, mixed> $message Message array
	 * @return array{valid: bool, message: array<string, mixed>, error: string}
	 */
	private function validateMessageAttachments(array $message): array
	{
		if (empty($message['attachments']) || !is_array($message['attachments'])) {
			return array('valid' => true, 'message' => $message, 'error' => '');
		}

		$cleanAttachments = array();
		foreach ($message['attachments'] as $attachment) {
			if (!is_array($attachment)) {
				continue;
			}

			$mimeType = self::normalizeMimeType((string) ($attachment['mime_type'] ?? ''));

			if (!in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
				return array(
					'valid' => false,
					'message' => $message,
					'error' => $this->translate('DolimateAIErrorUnsupportedAttachment', $mimeType !== '' ? $mimeType : 'unknown'),
				);
			}

			$rawData = (string) ($attachment['data'] ?? '');
			// Strip optional data URI prefix (e.g. "data:image/png;base64,...")
			if (preg_match('/^data:[^;]+;base64,(.*)$/is', $rawData, $matches) === 1) {
				$rawData = $matches[1];
			}
			$cleanData = preg_replace('/\s+/', '', $rawData);
			if (!is_string($cleanData) || $cleanData === '' || base64_decode($cleanData, true) === false) {
				return array(
					'valid' => false,
					'message' => $message,
					'error' => $this->translate('DolimateAIErrorInvalidAttachmentData'),
				);
			}

			$cleanAttachments[] = array(
				'mime_type' => $mimeType,
				'data' => $cleanData,
				'filename' => trim((string) ($attachment['filename'] ?? '')),
			);
		}

		$message['attachments'] = $cleanAttachments;

		return array('valid' => true, 'message' => $message, 'error' => '');
	}

	/**
	 * Normalize tool definitions from either flat or OpenAI-wrapped structure.
	 *
	 * @param array<int, array<string, mixed>> $tools Raw tool definitions
	 * @return array<int, array{name: string, description: string, parameters: array<string, mixed>}>
	 */
	private function normalizeToolDefinitions(array $tools): array
	{
		$normalized = array();
		foreach ($tools as $tool) {
			if (!is_array($tool)) {
				continue;
			}

			$definition = (isset($tool['type'], $tool['function']) && $tool['type'] === 'function' && is_array($tool['function']))
				? $tool['function']
				: $tool;

			$name = trim((string) ($definition['name'] ?? ''));
			if ($name === '') {
				continue;
			}

			$parameters = isset($definition['parameters']) && is_array($definition['parameters'])
				? $definition['parameters']
				: array();

			$normalized[] = array(
				'name' => $name,
				'description' => trim((string) ($definition['description'] ?? '')),
				'parameters' => $parameters,
			);
		}

		return $normalized;
	}

	/**
	 * Prepare a JSON Schema array so empty 'properties' objects serialize as '{}' rather than '[]'.
	 *
	 * @param array<string, mixed> $schema JSON Schema definition
	 * @return array<string, mixed>
	 */
	private function prepareSchemaForJson(array $schema): array
	{
		if (array_key_exists('properties', $schema) && is_array($schema['properties'])) {
			if (empty($schema['properties'])) {
				$schema['properties'] = new stdClass();
			} else {
				foreach ($schema['properties'] as $propName => $propSchema) {
					if (is_array($propSchema)) {
						$schema['properties'][$propName] = $this->prepareSchemaForJson($propSchema);
					}
				}
			}
		}

		if (isset($schema['items']) && is_array($schema['items'])) {
			$schema['items'] = $this->prepareSchemaForJson($schema['items']);
		}

		return $schema;
	}

	/**
	 * Map tool_call IDs to function names from assistant messages in the conversation history.
	 *
	 * @param array<int, array<string, mixed>> $messages Conversation history
	 * @return array<string, string>
	 */
	private function buildToolCallNameMap(array $messages): array
	{
		$map = array();
		foreach ($messages as $message) {
			if (!is_array($message) || empty($message['tool_calls']) || !is_array($message['tool_calls'])) {
				continue;
			}
			foreach ($message['tool_calls'] as $toolCall) {
				if (is_array($toolCall) && !empty($toolCall['id']) && !empty($toolCall['name'])) {
					$map[(string) $toolCall['id']] = (string) $toolCall['name'];
				}
			}
		}
		return $map;
	}

	/**
	 * Normalize a tool result payload into an associative array for Gemini functionResponse.response.
	 *
	 * @param mixed $content Tool execution output
	 * @return array<string, mixed>
	 */
	private function normalizeGeminiFunctionResponse(mixed $content): array
	{
		if (is_array($content)) {
			if (empty($content)) {
				return array('result' => '');
			}
			// Ensure JSON object (associative array), not a sequential list
			if (array_is_list($content)) {
				return array('result' => $content);
			}
			return $content;
		}

		if (is_string($content)) {
			$decoded = json_decode($content, true);
			if (is_array($decoded) && !empty($decoded) && !array_is_list($decoded)) {
				return $decoded;
			}
			return array('result' => $content);
		}

		return array('result' => $content);
	}

	/**
	 * Decode tool call arguments (JSON string or array) into an associative array.
	 *
	 * @param mixed $arguments Raw arguments value
	 * @return array<string, mixed>
	 */
	private function decodeArgumentsToArray(mixed $arguments): array
	{
		if (is_array($arguments)) {
			return $arguments;
		}

		if (is_string($arguments) && trim($arguments) !== '') {
			$decoded = json_decode($arguments, true);
			if (is_array($decoded)) {
				return $decoded;
			}
		}

		return array();
	}

	/**
	 * Build a normalized failure response.
	 *
	 * @param string $errorMessage Translated user-facing error message
	 * @return array{success: bool, text: string, tool_calls: array<int, array{id: string, name: string, arguments: array<string, mixed>}>, error: string}
	 */
	private function errorResponse(string $errorMessage): array
	{
		return array(
			'success' => false,
			'text' => '',
			'tool_calls' => array(),
			'error' => $errorMessage,
		);
	}

	/**
	 * Get the translated display name of the active AI provider.
	 *
	 * @return string
	 */
	private function getProviderLabel(): string
	{
		if ($this->provider === self::PROVIDER_OPENAI) {
			return $this->translate('DolimateProviderOpenAI');
		}
		if ($this->provider === self::PROVIDER_GEMINI) {
			return $this->translate('DolimateProviderGemini');
		}
		return $this->provider;
	}

	/**
	 * Translate a language key using Dolibarr's $langs->trans() with safe fallback.
	 *
	 * @param string $key    Translation key
	 * @param string ...$args Optional format arguments
	 * @return string
	 */
	private function translate(string $key, string ...$args): string
	{
		if ($this->langs !== null) {
			return $this->langs->transnoentitiesnoconv($key, ...$args);
		}

		if (!empty($args)) {
			return $key.' ('.implode(', ', $args).')';
		}

		return $key;
	}
}
