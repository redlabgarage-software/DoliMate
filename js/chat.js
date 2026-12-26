/* Copyright (C) 2026       Elias Kortesalmi
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * DoliMate Chat Interface client controller (vanilla JS, zero dependencies).
 */

(function () {
	'use strict';

	function initDoliMateChat() {
		var configEl = document.getElementById('dolimate-chat-config');
		var appEl = document.getElementById('dolimate-chat-app');
		if (!configEl || !appEl) {
			return;
		}

		var config;
		try {
			config = JSON.parse(configEl.textContent || '{}');
		} catch (e) {
			return;
		}

		var i18n = config.i18n || {};
		var ajaxUrl = config.ajaxUrl || '';
		var chatUrl = config.chatUrl || '';
		var swUrl = config.swUrl || '';
		var swScope = config.swScope || '';
		var pwaParam = config.pwaParam ? String(config.pwaParam) : '';
		var isEmbed = Boolean(config.isEmbed);
		var csrfToken = config.token || '';
		var maxFileSize = Number(config.maxFileSize) || (10 * 1024 * 1024);
		var maxTotalUploadSize = Number(config.maxTotalUploadSize) || (20 * 1024 * 1024);
		var maxFiles = Number(config.maxFiles) || 10;
		var maxPreCompressionImageSize = Number(config.maxPreCompressionImageSize) || (50 * 1024 * 1024);

		var headerTitleEl = document.getElementById('dolimate-chat-header-title');
		var pwaHeaderTitleEl = document.getElementById('dolimate-pwa-header-title');
		var pwaNewChatBtn = document.getElementById('dolimate-pwa-new-chat-btn');
		var pwaFullErpLink = document.getElementById('dolimate-pwa-full-erp-link');
		var messagesEl = document.getElementById('dolimate-chat-messages');
		var emptyEl = document.getElementById('dolimate-chat-empty');
		var loadingEl = document.getElementById('dolimate-chat-loading');
		var loadingTextEl = document.getElementById('dolimate-chat-loading-text');
		var errorEl = document.getElementById('dolimate-chat-error');
		var errorTextEl = document.getElementById('dolimate-chat-error-text');
		var errorCloseBtn = document.getElementById('dolimate-chat-error-close');
		var formEl = document.getElementById('dolimate-chat-form');
		var composerEl = formEl;
		var inputEl = document.getElementById('dolimate-message-input');
		var fileInputEl = document.getElementById('dolimate-file-input');
		var cameraInputEl = document.getElementById('dolimate-camera-input');
		var attachBtn = document.getElementById('dolimate-attach-btn');
		var cameraBtn = document.getElementById('dolimate-camera-btn');
		var micBtn = document.getElementById('dolimate-mic-btn');
		var sendBtn = document.getElementById('dolimate-send-btn');
		var newChatBtn = document.getElementById('dolimate-new-chat-btn');
		var clearChatBtn = document.getElementById('dolimate-clear-chat-btn');
		var attachmentsStripEl = document.getElementById('dolimate-attachments-strip');
		var compressingStatusEl = document.getElementById('dolimate-compressing-status');
		var qualitySelectEl = document.getElementById('dolimate-quality-select');
		var recordingBarEl = document.getElementById('dolimate-recording-bar');
		var recordingTimerEl = document.getElementById('dolimate-recording-timer');
		var recordingStopBtn = document.getElementById('dolimate-recording-stop');
		var recordingCancelBtn = document.getElementById('dolimate-recording-cancel');
		var previewModalEl = document.getElementById('dolimate-preview-modal');
		var previewModalDialogEl = document.getElementById('dolimate-preview-modal-dialog');
		var previewModalTitleEl = document.getElementById('dolimate-preview-modal-title');
		var previewModalBodyEl = document.getElementById('dolimate-preview-modal-body');
		var previewModalOpenTabEl = document.getElementById('dolimate-preview-modal-open-tab');
		var previewModalCloseBtn = document.getElementById('dolimate-preview-modal-close');
		var contextPillEl = document.getElementById('dolimate-context-pill');
		var contextPillTextEl = document.getElementById('dolimate-context-pill-text');
		var contextPillCloseBtn = document.getElementById('dolimate-context-pill-close');

		var isBusy = false;
		var activePageContext = null;
		var contextDetached = false;
		var currentConversationId = config.conversationId ? String(config.conversationId) : '';
		var currentConversationTitle = config.conversationTitle ? String(config.conversationTitle) : '';
		var pendingAttachments = [];
		var attachmentIdSeq = 0;
		var attachmentSessionEpoch = 0;
		var qualityChangeEpoch = 0;
		var compressingCount = 0;
		var sessionBlobUrls = [];

		// Voice recording state
		var isRecording = false;
		var mediaRecorder = null;
		var recordingStream = null;
		var recordingChunks = [];
		var recordingTimerId = null;
		var recordingStartedAt = 0;
		var recordingCancelled = false;
		var recordingMimeType = '';
		var maxRecordingSeconds = 300; // 5-minute safety limit

		// Ensure preview modal is a direct child of document.body so no Dolibarr container clips it
		if (previewModalEl && document.body && previewModalEl.parentNode !== document.body) {
			document.body.appendChild(previewModalEl);
		}

		// Ensure effective viewport meta tag includes viewport-fit=cover for iOS safe-area insets
		(function ensureViewportFitCover() {
			var viewportMetas = document.querySelectorAll('meta[name="viewport"]');
			for (var v = 0; v < viewportMetas.length; v++) {
				var content = viewportMetas[v].getAttribute('content') || '';
				if (content.indexOf('viewport-fit=cover') === -1) {
					viewportMetas[v].setAttribute('content', content ? (content + ', viewport-fit=cover') : 'width=device-width, initial-scale=1.0, viewport-fit=cover');
				}
			}
		})();

		function isStandaloneDisplayMode() {
			var mediaMatch = (typeof window.matchMedia === 'function')
				&& window.matchMedia('(display-mode: standalone)').matches;
			var iosStandalone = (window.navigator && window.navigator.standalone === true);
			return Boolean(mediaMatch || iosStandalone);
		}

		function applyPwaMode(enabled) {
			if (document.body) {
				document.body.classList.toggle('dolimate-pwa-mode', Boolean(enabled));
			}
			if (document.documentElement) {
				document.documentElement.classList.toggle('dolimate-pwa-root', Boolean(enabled));
			}
		}

		(function initPwaModeAndServiceWorker() {
			if (isEmbed) {
				applyPwaMode(false);
				if (document.body) {
					document.body.classList.add('dolimate-embed-mode');
				}
				if (document.documentElement) {
					document.documentElement.classList.add('dolimate-embed-root');
				}
				return;
			}

			var shouldEnablePwa = (pwaParam === '1') || (pwaParam !== '0' && isStandaloneDisplayMode());
			applyPwaMode(shouldEnablePwa);

			if (pwaParam === '' && typeof window.matchMedia === 'function') {
				var standaloneQuery = window.matchMedia('(display-mode: standalone)');
				var onStandaloneChange = function (e) {
					applyPwaMode(Boolean(e && e.matches) || (window.navigator && window.navigator.standalone === true));
				};
				if (typeof standaloneQuery.addEventListener === 'function') {
					standaloneQuery.addEventListener('change', onStandaloneChange);
				} else if (typeof standaloneQuery.addListener === 'function') {
					standaloneQuery.addListener(onStandaloneChange);
				}
			}

			if (swUrl && 'serviceWorker' in navigator && typeof navigator.serviceWorker.register === 'function') {
				var swOptions = swScope ? { scope: swScope } : undefined;
				navigator.serviceWorker.register(swUrl, swOptions).catch(function () {
					// Silently ignore SW registration failures (e.g. non-HTTPS local dev)
				});
			}
		})();

		function sanitizeIncomingPageContext(raw) {
			if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
				return null;
			}
			var allowedKeys = ['page_type', 'element', 'id', 'ref', 'label', 'status', 'page_url', 'page_title'];
			var clean = {};
			var hasAny = false;

			for (var i = 0; i < allowedKeys.length; i++) {
				var key = allowedKeys[i];
				if (!Object.prototype.hasOwnProperty.call(raw, key)) {
					continue;
				}
				var val = raw[key];
				if (val === null || typeof val === 'undefined') {
					continue;
				}
				if (key === 'page_type') {
					if (typeof val === 'string') {
						var normPageType = val.trim().toLowerCase();
						if (normPageType === 'card' || normPageType === 'list' || normPageType === 'page') {
							clean.page_type = normPageType;
							hasAny = true;
						}
					}
					continue;
				}
				if (key === 'id') {
					var numId = Number(val);
					if (isFinite(numId) && numId > 0) {
						clean.id = Math.floor(numId);
						hasAny = true;
					}
					continue;
				}
				if (typeof val === 'string' || typeof val === 'number') {
					var strVal = String(val).trim();
					if (strVal !== '') {
						clean[key] = strVal;
						hasAny = true;
					}
				}
			}

			if (clean.page_type === 'list' || clean.page_type === 'page') {
				delete clean.id;
				delete clean.ref;
				delete clean.label;
				delete clean.status;
			}

			return hasAny ? clean : null;
		}

		function formatPageContextLabel(ctx) {
			if (!ctx || typeof ctx !== 'object') {
				return '';
			}
			var pageType = ctx.page_type ? String(ctx.page_type).toLowerCase() : '';
			var elementMap = (i18n.contextElements && typeof i18n.contextElements === 'object') ? i18n.contextElements : {};
			var listElementMap = (i18n.contextListElements && typeof i18n.contextListElements === 'object') ? i18n.contextListElements : {};
			var listSuffix = i18n.contextListSuffix || '(list)';
			var elementKey = ctx.element ? String(ctx.element).toLowerCase() : '';
			var elementLabel = (elementKey && Object.prototype.hasOwnProperty.call(elementMap, elementKey))
				? String(elementMap[elementKey])
				: '';

			if (pageType === 'list') {
				if (elementKey && Object.prototype.hasOwnProperty.call(listElementMap, elementKey)) {
					return String(listElementMap[elementKey]);
				}
				if (elementLabel) {
					return elementLabel + ' ' + listSuffix;
				}
				if (ctx.page_title) {
					var cleanedListTitle = String(ctx.page_title).replace(/\s*[-–|]\s*Dolibarr.*$/i, '').trim();
					if (cleanedListTitle !== '') {
						if (cleanedListTitle.toLowerCase().indexOf(listSuffix.toLowerCase()) !== -1) {
							return cleanedListTitle;
						}
						return cleanedListTitle + ' ' + listSuffix;
					}
				}
				return i18n.contextGenericList || i18n.contextCurrentPage || 'List view';
			}

			if (pageType === 'page') {
				if (ctx.page_title) {
					var cleanedPageTitle = String(ctx.page_title).replace(/\s*[-–|]\s*Dolibarr.*$/i, '').trim();
					if (cleanedPageTitle !== '') {
						return cleanedPageTitle;
					}
				}
				if (elementLabel) {
					return elementLabel;
				}
				if (ctx.page_url) {
					return String(ctx.page_url);
				}
				return i18n.contextCurrentPage || 'Current page';
			}

			if (elementLabel && ctx.ref) {
				return elementLabel + ' ' + ctx.ref;
			}
			if (elementLabel && ctx.label) {
				return elementLabel + ' · ' + ctx.label;
			}
			if (elementLabel && ctx.id) {
				return elementLabel + ' #' + ctx.id;
			}
			if (ctx.ref) {
				return String(ctx.ref);
			}
			if (ctx.label) {
				return String(ctx.label);
			}
			if (elementLabel) {
				return elementLabel;
			}
			if (ctx.page_title) {
				var cleanedTitle = String(ctx.page_title).replace(/\s*[-–|]\s*Dolibarr.*$/i, '').trim();
				if (cleanedTitle !== '') {
					return cleanedTitle;
				}
			}
			if (ctx.page_url) {
				return String(ctx.page_url);
			}
			return i18n.contextCurrentPage || 'Current page';
		}

		function renderPageContextPill() {
			if (!contextPillEl || !contextPillTextEl) {
				return;
			}
			if (!activePageContext || contextDetached) {
				contextPillEl.classList.add('dolimate-hidden');
				contextPillTextEl.textContent = '';
				contextPillTextEl.removeAttribute('title');
				return;
			}
			var displayLabel = formatPageContextLabel(activePageContext);
			if (!displayLabel) {
				contextPillEl.classList.add('dolimate-hidden');
				return;
			}
			contextPillTextEl.textContent = displayLabel;
			var tooltipParts = [displayLabel];
			if (activePageContext.label && displayLabel.indexOf(activePageContext.label) === -1) {
				tooltipParts.push(activePageContext.label);
			}
			contextPillTextEl.title = tooltipParts.join(' — ');
			contextPillEl.classList.remove('dolimate-hidden');
		}

		if (contextPillCloseBtn) {
			contextPillCloseBtn.addEventListener('click', function () {
				contextDetached = true;
				renderPageContextPill();
			});
		}

		if (isEmbed) {
			window.addEventListener('message', function (event) {
				if (event.origin !== window.location.origin) {
					return;
				}
				if (!event.data || typeof event.data !== 'object' || event.data.type !== 'dolimate_page_context') {
					return;
				}
				activePageContext = sanitizeIncomingPageContext(event.data.context);
				contextDetached = false;
				renderPageContextPill();
			});

			if (window.parent && window.parent !== window) {
				try {
					window.parent.postMessage({ type: 'dolimate_embed_ready' }, window.location.origin);
				} catch (e) {
					// Ignore postMessage errors
				}
			}
		}

		var allowedImageMimeTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];
		var allowedImageExtensions = ['jpg', 'jpeg', 'png', 'webp'];
		var allowedAudioMimeTypes = [
			'audio/mp4', 'audio/m4a', 'audio/x-m4a',
			'audio/webm', 'audio/ogg', 'audio/mpeg', 'audio/mp3',
			'audio/wav', 'audio/x-wav', 'audio/wave', 'audio/aac', 'audio/flac'
		];
		var allowedAudioExtensions = ['m4a', 'mp4', 'webm', 'ogg', 'oga', 'mp3', 'wav', 'aac', 'flac'];

		function stripMimeParams(mime) {
			return String(mime || '').split(';')[0].trim().toLowerCase();
		}

		function getFileExtension(fileName) {
			var name = String(fileName || '');
			if (name.indexOf('.') === -1) {
				return '';
			}
			return name.split('.').pop().toLowerCase();
		}

		function getFileCategory(mimeType, fileName) {
			var mime = stripMimeParams(mimeType);
			var ext = getFileExtension(fileName);

			if (mime === 'application/pdf' || ext === 'pdf') {
				return 'pdf';
			}
			if ((mime !== '' && allowedImageMimeTypes.indexOf(mime) !== -1)
				|| (ext !== '' && allowedImageExtensions.indexOf(ext) !== -1)) {
				return 'image';
			}
			if ((mime !== '' && (allowedAudioMimeTypes.indexOf(mime) !== -1 || mime.indexOf('audio/') === 0))
				|| (ext !== '' && allowedAudioExtensions.indexOf(ext) !== -1)) {
				return 'audio';
			}
			return '';
		}

		function escapeHtml(text) {
			return String(text)
				.replace(/&/g, '&amp;')
				.replace(/</g, '&lt;')
				.replace(/>/g, '&gt;')
				.replace(/"/g, '&quot;')
				.replace(/'/g, '&#039;');
		}

		function formatInlineHtml(line) {
			var safe = escapeHtml(line);
			var placeholders = [];

			// Markdown links: [label](https://... | http://... | /...)
			// Supports parentheses inside link labels, e.g. [(PROV119)](/fourn/facture/card.php?id=119)
			safe = safe.replace(/\[([^\]\n]+)\]\(((?:https?:\/\/|\/(?!\/))[^\s<>()"']+)\)/gi, function (_match, label, url) {
				var formattedLabel = label
					.replace(/`([^`\n]+)`/g, '<code>$1</code>')
					.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>');
				var idx = placeholders.length;
				placeholders.push('<a href="' + url + '" target="_blank" rel="noopener noreferrer">' + formattedLabel + '</a>');
				return '%%DOLIMATELINK' + idx + '%%';
			});

			// Bare http(s) URLs
			safe = safe.replace(/(https?:\/\/[^\s<>()"']+)/gi, function (match) {
				var url = match;
				var trailing = '';
				while (url.length > 0 && /[.,;!?]$/.test(url)) {
					trailing = url.charAt(url.length - 1) + trailing;
					url = url.slice(0, -1);
				}
				return '<a href="' + url + '" target="_blank" rel="noopener noreferrer">' + url + '</a>' + trailing;
			});

			// Inline code (`...`)
			safe = safe.replace(/`([^`\n]+)`/g, '<code>$1</code>');
			// Bold (**...**)
			safe = safe.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>');

			for (var i = 0; i < placeholders.length; i++) {
				(function (replacement) {
					safe = safe.replace('%%DOLIMATELINK' + i + '%%', function () {
						return replacement;
					});
				})(placeholders[i]);
			}

			return safe;
		}

		function formatMessageHtml(text) {
			var normalized = String(text || '').replace(/\r\n|\r/g, '\n');
			var lines = normalized.split('\n');
			var htmlParts = [];
			var inList = false;

			for (var i = 0; i < lines.length; i++) {
				var listMatch = lines[i].match(/^\s*[-*]\s+(.+)$/);
				if (listMatch) {
					if (!inList) {
						htmlParts.push('<ul class="dolimate-message-list">');
						inList = true;
					}
					htmlParts.push('<li>' + formatInlineHtml(listMatch[1]) + '</li>');
				} else {
					if (inList) {
						htmlParts.push('</ul>');
						inList = false;
					}
					htmlParts.push(formatInlineHtml(lines[i]));
				}
			}

			if (inList) {
				htmlParts.push('</ul>');
			}

			var output = '';
			for (var j = 0; j < htmlParts.length; j++) {
				var part = htmlParts[j];
				output += part;
				var isListBoundary = part.indexOf('<ul') === 0 || part === '</ul>' || part.indexOf('<li>') === 0;
				var nextPart = (j + 1 < htmlParts.length) ? htmlParts[j + 1] : '';
				var nextIsList = nextPart.indexOf('<ul') === 0 || nextPart === '</ul>' || nextPart.indexOf('<li>') === 0;
				if (j + 1 < htmlParts.length && !isListBoundary && !nextIsList) {
					output += '<br>';
				}
			}

			return output;
		}

		function revokeObjectUrlSafely(url) {
			if (url && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
				try {
					URL.revokeObjectURL(url);
				} catch (e) {
					// Ignore revoke errors
				}
			}
		}

		function revokeAllSessionBlobUrls() {
			for (var i = 0; i < sessionBlobUrls.length; i++) {
				revokeObjectUrlSafely(sessionBlobUrls[i]);
			}
			sessionBlobUrls = [];
		}

		function parseInternalDolibarrUrl(href) {
			if (!href) {
				return null;
			}
			var trimmed = String(href).trim();
			if (!trimmed || trimmed.charAt(0) === '#' || trimmed.indexOf('//') === 0) {
				return null;
			}
			try {
				var parsed = new URL(trimmed, window.location.href);
				if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
					return null;
				}
				if (parsed.origin !== window.location.origin) {
					return null;
				}
				return parsed;
			} catch (e) {
				return null;
			}
		}

		function buildModalIframeUrl(parsedUrl) {
			var iframeUrl = new URL(parsedUrl.href);
			iframeUrl.searchParams.set('dol_hide_topmenu', '1');
			iframeUrl.searchParams.set('dol_hide_leftmenu', '1');
			return iframeUrl.toString();
		}

		function resetPreviewModalMode() {
			if (previewModalDialogEl) {
				previewModalDialogEl.classList.remove('dolimate-preview-dialog-page');
			}
			if (previewModalBodyEl) {
				previewModalBodyEl.classList.remove('dolimate-preview-body-page');
			}
			if (previewModalOpenTabEl) {
				previewModalOpenTabEl.classList.add('dolimate-hidden');
				previewModalOpenTabEl.setAttribute('href', '#');
			}
		}

		function openPreviewModal(attachment) {
			if (!previewModalEl || !previewModalBodyEl || !attachment || !attachment.url) {
				return;
			}

			resetPreviewModalMode();

			if (previewModalTitleEl) {
				previewModalTitleEl.textContent = attachment.name || '';
			}

			while (previewModalBodyEl.firstChild) {
				previewModalBodyEl.removeChild(previewModalBodyEl.firstChild);
			}

			var previewType = attachment.type || (attachment.isPdf ? 'pdf' : 'image');

			if (previewType === 'pdf') {
				var iframe = document.createElement('iframe');
				iframe.className = 'dolimate-preview-pdf';
				iframe.src = attachment.url;
				iframe.title = attachment.name || (i18n.previewAttachment || 'Preview attachment');
				previewModalBodyEl.appendChild(iframe);
			} else if (previewType === 'audio') {
				var audio = document.createElement('audio');
				audio.className = 'dolimate-preview-audio';
				audio.controls = true;
				audio.src = attachment.url;
				previewModalBodyEl.appendChild(audio);
			} else {
				var img = document.createElement('img');
				img.className = 'dolimate-preview-image';
				img.src = attachment.url;
				img.alt = attachment.name || (i18n.previewAttachment || 'Preview attachment');
				previewModalBodyEl.appendChild(img);
			}

			previewModalEl.classList.remove('dolimate-hidden');
			previewModalEl.style.display = 'flex';
			previewModalEl.style.zIndex = '99999';
			if (previewModalCloseBtn) {
				previewModalCloseBtn.focus();
			}
		}

		function openInternalLinkModal(parsedUrl, titleText) {
			if (!previewModalEl || !previewModalBodyEl || !parsedUrl) {
				return;
			}

			resetPreviewModalMode();

			var cleanTitle = (titleText || '').trim() || parsedUrl.pathname;
			if (previewModalTitleEl) {
				previewModalTitleEl.textContent = cleanTitle;
			}

			if (previewModalDialogEl) {
				previewModalDialogEl.classList.add('dolimate-preview-dialog-page');
			}
			previewModalBodyEl.classList.add('dolimate-preview-body-page');

			if (previewModalOpenTabEl) {
				previewModalOpenTabEl.setAttribute('href', parsedUrl.href);
				previewModalOpenTabEl.classList.remove('dolimate-hidden');
			}

			while (previewModalBodyEl.firstChild) {
				previewModalBodyEl.removeChild(previewModalBodyEl.firstChild);
			}

			var iframe = document.createElement('iframe');
			iframe.className = 'dolimate-preview-page-iframe';
			iframe.src = buildModalIframeUrl(parsedUrl);
			iframe.title = cleanTitle;
			previewModalBodyEl.appendChild(iframe);

			previewModalEl.classList.remove('dolimate-hidden');
			previewModalEl.style.display = 'flex';
			previewModalEl.style.zIndex = '99999';
			if (previewModalCloseBtn) {
				previewModalCloseBtn.focus();
			}
		}

		function closePreviewModal() {
			if (!previewModalEl) {
				return;
			}
			previewModalEl.style.display = 'none';
			previewModalEl.classList.add('dolimate-hidden');
			resetPreviewModalMode();
			if (previewModalBodyEl) {
				var audioEl = previewModalBodyEl.querySelector('audio');
				if (audioEl && typeof audioEl.pause === 'function') {
					try {
						audioEl.pause();
					} catch (e) {
						// Ignore audio pause errors
					}
				}
				while (previewModalBodyEl.firstChild) {
					previewModalBodyEl.removeChild(previewModalBodyEl.firstChild);
				}
			}
		}

		function formatFileSize(bytes) {
			if (bytes < 1024) {
				return bytes + ' B';
			}
			if (bytes < 1024 * 1024) {
				return (bytes / 1024).toFixed(1) + ' KB';
			}
			return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
		}

		function scrollToBottom() {
			if (messagesEl) {
				messagesEl.scrollTop = messagesEl.scrollHeight;
			}
		}

		function autoResizeTextarea() {
			if (!inputEl) {
				return;
			}
			inputEl.style.height = 'auto';
			var nextHeight = Math.min(inputEl.scrollHeight, 150);
			inputEl.style.height = Math.max(40, nextHeight) + 'px';
		}

		function showError(message) {
			if (!errorEl || !errorTextEl) {
				return;
			}
			errorTextEl.textContent = message || i18n.errorUnexpected || 'Unexpected error';
			errorEl.classList.remove('dolimate-hidden');
		}

		function hideError() {
			if (errorEl) {
				errorEl.classList.add('dolimate-hidden');
			}
		}

		function updateHeaderTitle(title) {
			var cleanTitle = title ? String(title).trim() : '';
			var displayTitle = cleanTitle || i18n.chatTitle || 'DoliMate AI Assistant';
			if (headerTitleEl) {
				headerTitleEl.textContent = displayTitle;
			}
			if (pwaHeaderTitleEl) {
				pwaHeaderTitleEl.textContent = displayTitle;
			}
		}

		function syncFullErpLink(convId) {
			if (!pwaFullErpLink || !chatUrl) {
				return;
			}
			var erpUrl = chatUrl + '?pwa=0';
			if (convId) {
				erpUrl += '&conv_id=' + encodeURIComponent(convId);
			}
			pwaFullErpLink.setAttribute('href', erpUrl);
		}

		function syncBrowserUrl(convId, isExplicitNew) {
			syncFullErpLink(convId);
			if (!chatUrl || !window.history || typeof window.history.replaceState !== 'function') {
				return;
			}
			var queryParts = [];
			if (convId) {
				queryParts.push('conv_id=' + encodeURIComponent(convId));
			} else if (isExplicitNew) {
				queryParts.push('new=1');
			}
			if (isEmbed) {
				queryParts.push('embed=1');
			} else if (pwaParam === '1') {
				queryParts.push('pwa=1');
			} else if (pwaParam === '0') {
				queryParts.push('pwa=0');
			}
			var nextUrl = queryParts.length > 0 ? (chatUrl + '?' + queryParts.join('&')) : chatUrl;
			try {
				window.history.replaceState(null, '', nextUrl);
			} catch (e) {
				// Ignore history API restrictions
			}
		}

		function updateControlsState() {
			var isCompressing = compressingCount > 0;
			var hasContent = (inputEl && inputEl.value.trim() !== '') || pendingAttachments.length > 0;
			if (sendBtn) {
				sendBtn.disabled = isBusy || isRecording || isCompressing || !hasContent;
			}
			if (attachBtn) {
				attachBtn.disabled = isBusy || isRecording;
			}
			if (cameraBtn) {
				cameraBtn.disabled = isBusy || isRecording;
			}
			if (micBtn) {
				micBtn.disabled = isBusy;
				if (isRecording) {
					micBtn.classList.add('is-recording');
					micBtn.title = i18n.stopRecording || 'Stop';
					micBtn.setAttribute('aria-label', i18n.stopRecording || 'Stop');
				} else {
					micBtn.classList.remove('is-recording');
					micBtn.title = i18n.recordVoice || 'Record voice message';
					micBtn.setAttribute('aria-label', i18n.recordVoice || 'Record voice message');
				}
			}
			if (qualitySelectEl) {
				qualitySelectEl.disabled = isBusy;
			}
			if (newChatBtn) {
				newChatBtn.disabled = isBusy;
			}
			if (pwaNewChatBtn) {
				pwaNewChatBtn.disabled = isBusy;
			}
			if (clearChatBtn) {
				clearChatBtn.disabled = isBusy || !currentConversationId;
			}
			if (inputEl) {
				inputEl.disabled = isBusy;
			}
			if (compressingStatusEl) {
				if (isCompressing) {
					compressingStatusEl.classList.remove('dolimate-hidden');
				} else {
					compressingStatusEl.classList.add('dolimate-hidden');
				}
			}
		}

		function setLoading(loading, labelText) {
			isBusy = loading;
			if (loadingTextEl) {
				loadingTextEl.textContent = labelText || i18n.thinking || 'Thinking...';
			}
			if (loadingEl) {
				if (loading) {
					messagesEl.appendChild(loadingEl);
					loadingEl.classList.remove('dolimate-hidden');
					scrollToBottom();
				} else {
					loadingEl.classList.add('dolimate-hidden');
				}
			}
			updateControlsState();
		}

		function getSelectedQualityMode() {
			return (qualitySelectEl && qualitySelectEl.value === 'high') ? 'high' : 'receipt';
		}

		function replaceImageExtensionToJpg(fileName) {
			var name = String(fileName || '').trim();
			if (!name) {
				return 'image.jpg';
			}
			if (/\.(jpe?g|png|webp|heic|heif)$/i.test(name)) {
				return name.replace(/\.(jpe?g|png|webp|heic|heif)$/i, '.jpg');
			}
			return name + '.jpg';
		}

		function buildTimestampString() {
			var now = new Date();
			function pad(n) {
				return n < 10 ? '0' + n : String(n);
			}
			return now.getFullYear()
				+ pad(now.getMonth() + 1)
				+ pad(now.getDate())
				+ '-'
				+ pad(now.getHours())
				+ pad(now.getMinutes())
				+ pad(now.getSeconds());
		}

		function formatDuration(seconds) {
			var total = Math.max(0, Math.floor(seconds));
			var mins = Math.floor(total / 60);
			var secs = total % 60;
			return (mins < 10 ? '0' : '') + mins + ':' + (secs < 10 ? '0' : '') + secs;
		}

		function createFileFromBlob(blob, fileName, mimeType) {
			try {
				return new File([blob], fileName, {
					type: mimeType || blob.type || 'application/octet-stream',
					lastModified: Date.now()
				});
			} catch (e) {
				blob.name = fileName;
				return blob;
			}
		}

		function canvasToJpegBlob(canvas, quality) {
			return new Promise(function (resolve, reject) {
				if (typeof canvas.toBlob !== 'function') {
					reject(new Error('Canvas toBlob unsupported'));
					return;
				}
				canvas.toBlob(function (blob) {
					if (!blob) {
						reject(new Error('Canvas encoding returned empty blob'));
						return;
					}
					resolve(blob);
				}, 'image/jpeg', quality);
			});
		}

		function loadImageFromFile(file) {
			return new Promise(function (resolve, reject) {
				var tempUrl = (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function')
					? URL.createObjectURL(file)
					: '';
				if (!tempUrl) {
					reject(new Error('Object URL unsupported'));
					return;
				}
				var img = new Image();
				img.onload = function () {
					revokeObjectUrlSafely(tempUrl);
					resolve(img);
				};
				img.onerror = function () {
					revokeObjectUrlSafely(tempUrl);
					reject(new Error('Failed to decode image'));
				};
				img.src = tempUrl;
			});
		}

		function drawImageToCanvas(img, maxDim) {
			var srcWidth = img.naturalWidth || img.width || 1;
			var srcHeight = img.naturalHeight || img.height || 1;
			var scale = 1;
			if (srcWidth > maxDim || srcHeight > maxDim) {
				scale = Math.min(maxDim / srcWidth, maxDim / srcHeight);
			}
			var targetWidth = Math.max(1, Math.round(srcWidth * scale));
			var targetHeight = Math.max(1, Math.round(srcHeight * scale));

			var canvas = document.createElement('canvas');
			canvas.width = targetWidth;
			canvas.height = targetHeight;

			var ctx = canvas.getContext('2d');
			if (!ctx) {
				throw new Error('Canvas 2D context unavailable');
			}
			// Fill white background so transparent PNG/WebP images convert cleanly to JPEG
			ctx.fillStyle = '#ffffff';
			ctx.fillRect(0, 0, targetWidth, targetHeight);
			ctx.imageSmoothingEnabled = true;
			ctx.imageSmoothingQuality = 'high';
			ctx.drawImage(img, 0, 0, targetWidth, targetHeight);

			return canvas;
		}

		function encodeCanvasToTargetSize(canvas, targetBytes, initialQuality, minQuality, step) {
			var quality = initialQuality;

			function attempt() {
				return canvasToJpegBlob(canvas, quality).then(function (blob) {
					if (blob.size <= targetBytes || quality <= minQuality) {
						return blob;
					}
					var nextQuality = Math.max(minQuality, Number((quality - step).toFixed(2)));
					if (nextQuality >= quality) {
						return blob;
					}
					quality = nextQuality;
					return attempt();
				});
			}

			return attempt();
		}

		function compressImageFile(file, mode) {
			var isHigh = (mode === 'high');
			var maxDim = isHigh ? 2048 : 1600;
			var targetBytes = isHigh ? (2 * 1024 * 1024) : (250 * 1024);
			var initialQuality = isHigh ? 0.92 : 0.85;
			var minQuality = isHigh ? 0.50 : 0.35;
			var qualityStep = isHigh ? 0.07 : 0.08;
			var normalizedMime = stripMimeParams(file.type);

			return loadImageFromFile(file).then(function (img) {
				var srcWidth = img.naturalWidth || img.width || 1;
				var srcHeight = img.naturalHeight || img.height || 1;

				// Keep already-small JPEGs untouched to avoid generational quality loss
				if ((normalizedMime === 'image/jpeg' || normalizedMime === 'image/jpg')
					&& srcWidth <= maxDim
					&& srcHeight <= maxDim
					&& file.size <= targetBytes) {
					return file;
				}

				var canvas = drawImageToCanvas(img, maxDim);
				return encodeCanvasToTargetSize(canvas, targetBytes, initialQuality, minQuality, qualityStep)
					.then(function (blob) {
						// Fallback dimension step-down if image is still significantly above target
						var overflowThreshold = isHigh ? targetBytes : Math.round(targetBytes * 1.25);
						if (blob.size > overflowThreshold) {
							var fallbackMaxDim = isHigh ? 1600 : 1200;
							var fallbackCanvas = drawImageToCanvas(img, fallbackMaxDim);
							return encodeCanvasToTargetSize(fallbackCanvas, targetBytes, 0.72, 0.35, 0.07);
						}
						return blob;
					})
					.then(function (finalBlob) {
						var outputName = replaceImageExtensionToJpg(file.name);
						return createFileFromBlob(finalBlob, outputName, 'image/jpeg');
					});
			});
		}

		function getTotalPendingBytes() {
			var total = 0;
			for (var i = 0; i < pendingAttachments.length; i++) {
				total += Number(pendingAttachments[i].size) || 0;
			}
			return total;
		}

		function renderPendingAttachments() {
			if (!attachmentsStripEl) {
				return;
			}

			while (attachmentsStripEl.firstChild) {
				attachmentsStripEl.removeChild(attachmentsStripEl.firstChild);
			}

			if (pendingAttachments.length === 0) {
				attachmentsStripEl.classList.add('dolimate-hidden');
				updateControlsState();
				return;
			}

			for (var i = 0; i < pendingAttachments.length; i++) {
				(function (item) {
					var chip = document.createElement('div');
					chip.className = 'dolimate-attachment-chip';
					chip.setAttribute('role', 'listitem');

					var trigger = document.createElement('button');
					trigger.type = 'button';
					trigger.className = 'dolimate-attachment-preview-trigger';
					var previewTitle = item.category === 'audio'
						? (i18n.previewAudio || 'Play audio attachment')
						: (i18n.previewAttachment || 'Preview attachment');
					trigger.title = previewTitle + ': ' + item.name;
					trigger.setAttribute('aria-label', previewTitle + ': ' + item.name);

					if (item.category === 'image' && item.previewUrl) {
						var thumb = document.createElement('img');
						thumb.className = 'dolimate-attachment-thumb';
						thumb.src = item.previewUrl;
						thumb.alt = item.name;
						trigger.appendChild(thumb);
					} else {
						var iconWrap = document.createElement('span');
						iconWrap.className = 'dolimate-attachment-icon-badge';
						iconWrap.setAttribute('aria-hidden', 'true');
						var icon = document.createElement('span');
						if (item.category === 'pdf') {
							icon.className = 'fas fa-file-pdf';
						} else if (item.category === 'audio') {
							icon.className = 'fas fa-microphone';
						} else {
							icon.className = 'fas fa-file-image';
						}
						iconWrap.appendChild(icon);
						trigger.appendChild(iconWrap);
					}

					var meta = document.createElement('span');
					meta.className = 'dolimate-attachment-meta';

					var nameEl = document.createElement('span');
					nameEl.className = 'dolimate-attachment-name';
					nameEl.textContent = item.name;
					nameEl.title = item.name;
					meta.appendChild(nameEl);

					var sizeEl = document.createElement('span');
					sizeEl.className = 'dolimate-attachment-size';
					var sizeLabel = formatFileSize(item.size);
					if (item.durationLabel) {
						sizeLabel = item.durationLabel + ' · ' + sizeLabel;
					}
					sizeEl.textContent = sizeLabel;
					meta.appendChild(sizeEl);

					trigger.appendChild(meta);
					trigger.addEventListener('click', function () {
						if (!item.previewUrl) {
							return;
						}
						openPreviewModal({
							url: item.previewUrl,
							name: item.name,
							type: item.category
						});
					});
					chip.appendChild(trigger);

					var removeBtn = document.createElement('button');
					removeBtn.type = 'button';
					removeBtn.className = 'dolimate-attachment-clear';
					removeBtn.title = i18n.removeAttachment || 'Remove attachment';
					removeBtn.setAttribute('aria-label', (i18n.removeAttachment || 'Remove attachment') + ': ' + item.name);
					var removeIcon = document.createElement('span');
					removeIcon.className = 'fas fa-times';
					removeIcon.setAttribute('aria-hidden', 'true');
					removeBtn.appendChild(removeIcon);
					removeBtn.addEventListener('click', function () {
						removePendingAttachment(item.id);
					});
					chip.appendChild(removeBtn);

					attachmentsStripEl.appendChild(chip);
				})(pendingAttachments[i]);
			}

			attachmentsStripEl.classList.remove('dolimate-hidden');
			updateControlsState();
		}

		function removePendingAttachment(attachmentId) {
			for (var i = 0; i < pendingAttachments.length; i++) {
				if (pendingAttachments[i].id === attachmentId) {
					if (pendingAttachments[i].previewUrl) {
						revokeObjectUrlSafely(pendingAttachments[i].previewUrl);
					}
					pendingAttachments.splice(i, 1);
					break;
				}
			}
			renderPendingAttachments();
		}

		function clearPendingAttachments(keepBlobUrls) {
			attachmentSessionEpoch++;
			if (!keepBlobUrls) {
				for (var i = 0; i < pendingAttachments.length; i++) {
					if (pendingAttachments[i].previewUrl) {
						revokeObjectUrlSafely(pendingAttachments[i].previewUrl);
					}
				}
			}
			pendingAttachments = [];
			if (fileInputEl) {
				fileInputEl.value = '';
			}
			if (cameraInputEl) {
				cameraInputEl.value = '';
			}
			renderPendingAttachments();
		}

		function addPreparedAttachment(file, originalFile, category, durationLabel) {
			if (pendingAttachments.length >= maxFiles) {
				showError(i18n.errorTooManyFiles || ('You can attach at most ' + maxFiles + ' files per message.'));
				return false;
			}
			if (file.size <= 0) {
				showError(i18n.errorFileEmpty || 'Selected file is empty.');
				return false;
			}
			if (file.size > maxFileSize) {
				showError(i18n.errorFileTooLarge || 'File is too large.');
				return false;
			}
			if (getTotalPendingBytes() + file.size > maxTotalUploadSize) {
				showError(i18n.errorTotalSizeTooLarge || 'Total attachment size exceeds the maximum allowed.');
				return false;
			}

			var blobUrl = (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function')
				? URL.createObjectURL(file)
				: '';

			pendingAttachments.push({
				id: ++attachmentIdSeq,
				file: file,
				originalFile: originalFile || file,
				name: file.name || 'attachment',
				mimeType: stripMimeParams(file.type),
				size: file.size,
				originalSize: (originalFile && originalFile.size) ? originalFile.size : file.size,
				category: category,
				previewUrl: blobUrl,
				durationLabel: durationLabel || ''
			});

			renderPendingAttachments();
			return true;
		}

		function addFiles(fileList) {
			if (!fileList || fileList.length === 0) {
				return;
			}
			hideError();

			var files = Array.prototype.slice.call(fileList);
			var currentEpoch = attachmentSessionEpoch;
			var qualityMode = getSelectedQualityMode();

			for (var i = 0; i < files.length; i++) {
				(function (file) {
					if (!file) {
						return;
					}

					var category = getFileCategory(file.type, file.name);
					if (!category) {
						showError(i18n.errorInvalidFileType || 'Unsupported file type.');
						return;
					}

					if (file.size <= 0) {
						showError(i18n.errorFileEmpty || 'Selected file is empty.');
						return;
					}

					if (category === 'image') {
						if (file.size > maxPreCompressionImageSize) {
							showError(i18n.errorFileTooLarge || 'File is too large.');
							return;
						}

						compressingCount++;
						updateControlsState();

						compressImageFile(file, qualityMode)
							.then(function (compressedFile) {
								if (currentEpoch !== attachmentSessionEpoch) {
									return;
								}
								addPreparedAttachment(compressedFile, file, 'image', '');
							})
							.catch(function () {
								if (currentEpoch !== attachmentSessionEpoch) {
									return;
								}
								var tpl = i18n.errorCompressionFailed || 'Could not compress image "%s".';
								showError(tpl.replace('%s', file.name || 'image'));
							})
							.then(function () {
								compressingCount = Math.max(0, compressingCount - 1);
								updateControlsState();
							});
						return;
					}

					// PDFs and audio files are left untouched
					addPreparedAttachment(file, file, category, '');
				})(files[i]);
			}
		}

		function recompressPendingImages() {
			var imageItems = [];
			for (var i = 0; i < pendingAttachments.length; i++) {
				if (pendingAttachments[i].category === 'image' && pendingAttachments[i].originalFile) {
					imageItems.push(pendingAttachments[i]);
				}
			}
			if (imageItems.length === 0) {
				return;
			}

			var mode = getSelectedQualityMode();
			var sessionEpoch = attachmentSessionEpoch;
			var changeEpoch = ++qualityChangeEpoch;

			for (var j = 0; j < imageItems.length; j++) {
				(function (item) {
					compressingCount++;
					updateControlsState();

					compressImageFile(item.originalFile, mode)
						.then(function (compressedFile) {
							if (sessionEpoch !== attachmentSessionEpoch || changeEpoch !== qualityChangeEpoch) {
								return;
							}
							if (compressedFile.size > maxFileSize) {
								showError(i18n.errorFileTooLarge || 'File is too large.');
								return;
							}
							var newBlobUrl = (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function')
								? URL.createObjectURL(compressedFile)
								: '';
							if (item.previewUrl) {
								revokeObjectUrlSafely(item.previewUrl);
							}
							item.file = compressedFile;
							item.name = compressedFile.name || item.name;
							item.mimeType = stripMimeParams(compressedFile.type) || 'image/jpeg';
							item.size = compressedFile.size;
							item.previewUrl = newBlobUrl;
							renderPendingAttachments();
						})
						.catch(function () {
							// Keep previous compressed file on error
						})
						.then(function () {
							compressingCount = Math.max(0, compressingCount - 1);
							updateControlsState();
						});
				})(imageItems[j]);
			}
		}

		function detectSupportedAudioMimeType() {
			if (typeof window.MediaRecorder !== 'function' || typeof window.MediaRecorder.isTypeSupported !== 'function') {
				return '';
			}
			var ua = navigator.userAgent || '';
			var isAppleWebKit = /iP(ad|hone|od)/i.test(ua)
				|| (/Safari/i.test(ua) && !/Chrome|Chromium|CriOS|FxiOS|Edg|OPR|Android/i.test(ua));
			var candidates = isAppleWebKit
				? ['audio/mp4', 'audio/mp4;codecs=mp4a.40.2', 'audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/ogg']
				: ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/mp4;codecs=mp4a.40.2', 'audio/ogg;codecs=opus', 'audio/ogg'];

			for (var i = 0; i < candidates.length; i++) {
				try {
					if (window.MediaRecorder.isTypeSupported(candidates[i])) {
						return candidates[i];
					}
				} catch (e) {
					// Ignore unsupported MIME query errors
				}
			}
			return '';
		}

		function getAudioExtensionForMime(baseMime) {
			if (baseMime === 'audio/mp4') {
				return 'm4a';
			}
			if (baseMime === 'audio/webm') {
				return 'webm';
			}
			if (baseMime === 'audio/ogg') {
				return 'ogg';
			}
			if (baseMime === 'audio/wav') {
				return 'wav';
			}
			if (baseMime === 'audio/mpeg') {
				return 'mp3';
			}
			return 'webm';
		}

		function cleanupRecordingResources() {
			if (recordingTimerId !== null) {
				clearInterval(recordingTimerId);
				recordingTimerId = null;
			}
			if (recordingStream) {
				var tracks = recordingStream.getTracks();
				for (var i = 0; i < tracks.length; i++) {
					try {
						tracks[i].stop();
					} catch (e) {
						// Ignore track stop errors
					}
				}
				recordingStream = null;
			}
			mediaRecorder = null;
			recordingChunks = [];
			isRecording = false;
			if (recordingBarEl) {
				recordingBarEl.classList.add('dolimate-hidden');
			}
			if (recordingTimerEl) {
				recordingTimerEl.textContent = '00:00';
			}
			updateControlsState();
		}

		function startRecording() {
			if (isBusy || isRecording) {
				return;
			}
			hideError();

			if (pendingAttachments.length >= maxFiles) {
				showError(i18n.errorTooManyFiles || ('You can attach at most ' + maxFiles + ' files per message.'));
				return;
			}

			if (!navigator.mediaDevices
				|| typeof navigator.mediaDevices.getUserMedia !== 'function'
				|| typeof window.MediaRecorder !== 'function') {
				showError(i18n.errorMicUnsupported || 'Voice recording is not supported in this browser.');
				return;
			}

			navigator.mediaDevices.getUserMedia({ audio: true })
				.then(function (stream) {
					recordingStream = stream;
					recordingChunks = [];
					recordingCancelled = false;
					recordingMimeType = detectSupportedAudioMimeType();

					var recorderOptions = recordingMimeType ? { mimeType: recordingMimeType } : undefined;
					try {
						mediaRecorder = recorderOptions
							? new window.MediaRecorder(stream, recorderOptions)
							: new window.MediaRecorder(stream);
					} catch (e) {
						cleanupRecordingResources();
						showError(i18n.errorMicStartFailed || 'Could not start voice recording.');
						return;
					}

					mediaRecorder.ondataavailable = function (event) {
						if (event && event.data && event.data.size > 0) {
							recordingChunks.push(event.data);
						}
					};

					mediaRecorder.onerror = function () {
						cleanupRecordingResources();
						showError(i18n.errorMicStartFailed || 'Could not start voice recording.');
					};

					mediaRecorder.onstop = function () {
						var wasCancelled = recordingCancelled;
						var chunksSnapshot = recordingChunks.slice();
						var elapsedSeconds = Math.max(1, Math.round((Date.now() - recordingStartedAt) / 1000));
						var rawMime = (mediaRecorder && mediaRecorder.mimeType) || recordingMimeType || 'audio/webm';

						cleanupRecordingResources();

						if (wasCancelled) {
							return;
						}

						var baseMime = stripMimeParams(rawMime) || 'audio/webm';
						if (baseMime === 'video/mp4') {
							baseMime = 'audio/mp4';
						} else if (baseMime === 'video/webm') {
							baseMime = 'audio/webm';
						}

						var audioBlob = new Blob(chunksSnapshot, { type: baseMime });
						if (!audioBlob || audioBlob.size <= 0) {
							showError(i18n.errorMicEmpty || 'The recorded voice clip was empty.');
							return;
						}

						var ext = getAudioExtensionForMime(baseMime);
						var fileName = 'voice-' + buildTimestampString() + '.' + ext;
						var audioFile = createFileFromBlob(audioBlob, fileName, baseMime);
						addPreparedAttachment(audioFile, audioFile, 'audio', formatDuration(elapsedSeconds));
					};

					isRecording = true;
					recordingStartedAt = Date.now();
					if (recordingTimerEl) {
						recordingTimerEl.textContent = '00:00';
					}
					if (recordingBarEl) {
						recordingBarEl.classList.remove('dolimate-hidden');
					}
					updateControlsState();

					recordingTimerId = setInterval(function () {
						var elapsed = (Date.now() - recordingStartedAt) / 1000;
						if (recordingTimerEl) {
							recordingTimerEl.textContent = formatDuration(elapsed);
						}
						if (elapsed >= maxRecordingSeconds) {
							stopRecording();
						}
					}, 250);

					try {
						mediaRecorder.start(250);
					} catch (e) {
						cleanupRecordingResources();
						showError(i18n.errorMicStartFailed || 'Could not start voice recording.');
					}
				})
				.catch(function (err) {
					cleanupRecordingResources();
					var errName = (err && err.name) ? String(err.name) : '';
					if (errName === 'NotAllowedError' || errName === 'PermissionDeniedError' || errName === 'SecurityError') {
						showError(i18n.errorMicPermissionDenied || 'Microphone permission was denied.');
					} else if (errName === 'NotFoundError' || errName === 'DevicesNotFoundError') {
						showError(i18n.errorMicNotFound || 'No microphone was found on this device.');
					} else {
						showError(i18n.errorMicStartFailed || 'Could not start voice recording.');
					}
				});
		}

		function stopRecording() {
			if (!isRecording || !mediaRecorder) {
				return;
			}
			recordingCancelled = false;
			if (mediaRecorder.state !== 'inactive') {
				try {
					mediaRecorder.stop();
				} catch (e) {
					cleanupRecordingResources();
				}
			} else {
				cleanupRecordingResources();
			}
		}

		function cancelRecording() {
			if (!isRecording) {
				return;
			}
			recordingCancelled = true;
			if (mediaRecorder && mediaRecorder.state !== 'inactive') {
				try {
					mediaRecorder.stop();
				} catch (e) {
					cleanupRecordingResources();
				}
			} else {
				cleanupRecordingResources();
			}
		}

		function appendMessageBubble(role, text, attachmentInfo, skipScroll) {
			if (emptyEl) {
				emptyEl.classList.add('dolimate-hidden');
			}

			var row = document.createElement('div');
			row.className = 'dolimate-message-row ' + (role === 'user' ? 'dolimate-message-row-user' : 'dolimate-message-row-assistant');

			var sender = document.createElement('div');
			sender.className = 'dolimate-message-sender';
			sender.textContent = role === 'user'
				? (i18n.senderUser || 'You')
				: (i18n.senderAssistant || 'DoliMate');
			row.appendChild(sender);

			var bubble = document.createElement('div');
			bubble.className = 'dolimate-message-bubble';

			if (text) {
				var textDiv = document.createElement('div');
				textDiv.innerHTML = formatMessageHtml(text);
				bubble.appendChild(textDiv);
			}

			var attachmentItems = [];
			if (Array.isArray(attachmentInfo)) {
				attachmentItems = attachmentInfo;
			} else if (attachmentInfo) {
				attachmentItems = [attachmentInfo];
			}

			if (attachmentItems.length > 0) {
				var chipsContainer = document.createElement('div');
				chipsContainer.className = 'dolimate-message-attachments';

				for (var k = 0; k < attachmentItems.length; k++) {
					var item = attachmentItems[k];
					var attachmentName = '';
					var attachmentUrl = '';
					var attachmentType = 'image';

					if (item && typeof item === 'object') {
						attachmentName = item.name || item.filename || '';
						attachmentUrl = item.url || '';
						if (item.type) {
							attachmentType = item.type;
						} else if (item.category) {
							attachmentType = item.category;
						} else if (item.isPdf) {
							attachmentType = 'pdf';
						} else {
							attachmentType = getFileCategory(item.mime_type || '', attachmentName) || 'image';
						}
					} else if (typeof item === 'string') {
						attachmentName = item;
						attachmentType = getFileCategory('', attachmentName) || 'image';
					}

					if (!attachmentName) {
						continue;
					}

					var chip;
					if (attachmentUrl) {
						chip = document.createElement('button');
						chip.type = 'button';
						chip.className = 'dolimate-message-attachment-chip dolimate-attachment-clickable';
						chip.setAttribute('data-preview-url', attachmentUrl);
						chip.setAttribute('data-preview-name', attachmentName);
						chip.setAttribute('data-preview-type', attachmentType);
						var chipTitle = attachmentType === 'audio'
							? (i18n.previewAudio || 'Play audio attachment')
							: (i18n.previewAttachment || 'Preview attachment');
						chip.title = chipTitle;
						chip.setAttribute('aria-label', chipTitle + ': ' + attachmentName);
					} else {
						chip = document.createElement('div');
						chip.className = 'dolimate-message-attachment-chip';
					}

					var icon = document.createElement('span');
					if (attachmentType === 'pdf') {
						icon.className = 'fas fa-file-pdf';
					} else if (attachmentType === 'audio') {
						icon.className = 'fas fa-file-audio';
					} else {
						icon.className = 'fas fa-file-image';
					}
					icon.setAttribute('aria-hidden', 'true');
					chip.appendChild(icon);

					var label = document.createElement('span');
					label.textContent = attachmentName;
					chip.appendChild(label);

					chipsContainer.appendChild(chip);
				}

				if (chipsContainer.childNodes.length > 0) {
					bubble.appendChild(chipsContainer);
				}
			}

			row.appendChild(bubble);

			if (loadingEl && loadingEl.parentNode === messagesEl) {
				messagesEl.insertBefore(row, loadingEl);
			} else {
				messagesEl.appendChild(row);
			}

			if (!skipScroll) {
				scrollToBottom();
			}
			return row;
		}

		function parseJsonSafely(rawText) {
			try {
				return JSON.parse(rawText);
			} catch (e) {
				return null;
			}
		}

		function formatStatusError(template, status) {
			var text = String(template || '');
			if (text.indexOf('%s') !== -1) {
				return text.replace('%s', String(status));
			}
			return text;
		}

		function resolveResponseErrorMessage(res, defaultFallback) {
			if (res && res.data && typeof res.data.error === 'string' && res.data.error.trim() !== '') {
				return res.data.error.trim();
			}
			var status = res ? (Number(res.status) || 0) : 0;
			if (status === 408 || status === 502 || status === 504 || status === 524) {
				return i18n.errorTimeout || 'The server timed out while processing your request. Please try again.';
			}
			if (status >= 400) {
				return formatStatusError(
					i18n.errorServer || 'The server encountered an error (HTTP %s). Please try again.',
					status
				);
			}
			if (res && res.ok && !res.data) {
				return i18n.errorInvalidResponse || i18n.errorUnexpected || 'Received an invalid response from the server. Please try again.';
			}
			return defaultFallback || i18n.errorUnexpected || 'An unexpected error occurred. Please try again.';
		}

		function resolveNetworkCatchMessage(err) {
			if (err && err.name === 'AbortError') {
				return i18n.errorTimeout || 'The server timed out while processing your request. Please try again.';
			}
			if (typeof navigator !== 'undefined' && navigator.onLine === false) {
				return i18n.errorOffline || i18n.errorNetwork || 'You appear to be offline. Please check your internet connection and try again.';
			}
			return i18n.errorNetwork || 'Could not reach the server. Please check your connection and try again.';
		}

		function handleSendMessage() {
			if (isBusy || isRecording || compressingCount > 0) {
				return;
			}

			hideError();

			var messageText = inputEl ? inputEl.value.trim() : '';
			var itemsToSend = pendingAttachments.slice();

			if (messageText === '' && itemsToSend.length === 0) {
				showError(i18n.errorEmptyMessage || 'Please enter a message or attach a file.');
				return;
			}

			var previewsToSend = [];
			var formData = new FormData();
			formData.append('token', csrfToken);
			formData.append('action', 'send');
			formData.append('conv_id', currentConversationId);
			formData.append('message', messageText);
			if (activePageContext && !contextDetached) {
				try {
					formData.append('page_context', JSON.stringify(activePageContext));
				} catch (e) {
					// Ignore serialization errors
				}
			}

			for (var i = 0; i < itemsToSend.length; i++) {
				var att = itemsToSend[i];
				if (!att.previewUrl && typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function') {
					att.previewUrl = URL.createObjectURL(att.file);
				}
				formData.append('attachments[]', att.file, att.name);
				previewsToSend.push({
					name: att.name,
					url: att.previewUrl,
					type: att.category
				});
			}

			var userBubbleEl = appendMessageBubble(
				'user',
				messageText,
				previewsToSend
			);

			if (inputEl) {
				inputEl.value = '';
				autoResizeTextarea();
			}
			clearPendingAttachments(true);
			setLoading(true);

			function restoreFailedSend(errMsg) {
				if (userBubbleEl && userBubbleEl.parentNode) {
					userBubbleEl.parentNode.removeChild(userBubbleEl);
				}
				if (!messagesEl.querySelector('.dolimate-message-row') && emptyEl) {
					emptyEl.classList.remove('dolimate-hidden');
				}
				if (inputEl && messageText !== '') {
					inputEl.value = messageText;
					autoResizeTextarea();
				}
				if (itemsToSend.length > 0) {
					pendingAttachments = itemsToSend.concat(pendingAttachments);
					renderPendingAttachments();
				}
				showError(errMsg);
				updateControlsState();
			}

			fetch(ajaxUrl, {
				method: 'POST',
				body: formData,
				credentials: 'same-origin'
			})
				.then(function (response) {
					return response.text().then(function (rawText) {
						return { ok: response.ok, status: response.status, data: parseJsonSafely(rawText) };
					});
				})
				.then(function (res) {
					setLoading(false);

					if (res.data && res.data.success) {
						if (res.data.conversation_id) {
							currentConversationId = String(res.data.conversation_id);
							syncBrowserUrl(currentConversationId, false);
						}
						if (res.data.conversation_title) {
							currentConversationTitle = String(res.data.conversation_title);
							updateHeaderTitle(currentConversationTitle);
						}
						for (var p = 0; p < previewsToSend.length; p++) {
							if (previewsToSend[p].url) {
								sessionBlobUrls.push(previewsToSend[p].url);
							}
						}
						appendMessageBubble('assistant', res.data.reply || '', []);
						updateControlsState();
						if (inputEl) {
							inputEl.focus();
						}
						return;
					}

					var errMsg = resolveResponseErrorMessage(res, i18n.errorUnexpected);
					restoreFailedSend(errMsg);
				})
				.catch(function (err) {
					setLoading(false);
					restoreFailedSend(resolveNetworkCatchMessage(err));
				});
		}

		function loadHistory() {
			hideError();
			if (!currentConversationId) {
				if (emptyEl) {
					emptyEl.classList.remove('dolimate-hidden');
				}
				updateHeaderTitle('');
				updateControlsState();
				return;
			}

			setLoading(true, i18n.loadingHistory || 'Loading chat history...');

			var formData = new FormData();
			formData.append('token', csrfToken);
			formData.append('action', 'history');
			formData.append('conv_id', currentConversationId);

			fetch(ajaxUrl, {
				method: 'POST',
				body: formData,
				credentials: 'same-origin'
			})
				.then(function (response) {
					return response.text().then(function (rawText) {
						return { ok: response.ok, status: response.status, data: parseJsonSafely(rawText) };
					});
				})
				.then(function (res) {
					var data = res.data;
					setLoading(false);
					if (data && data.success && Array.isArray(data.messages)) {
						if (data.conversation_title) {
							currentConversationTitle = String(data.conversation_title);
							updateHeaderTitle(currentConversationTitle);
						}
						var existingRows = messagesEl.querySelectorAll('.dolimate-message-row');
						for (var i = 0; i < existingRows.length; i++) {
							existingRows[i].parentNode.removeChild(existingRows[i]);
						}

						var renderedCount = 0;
						for (var m = 0; m < data.messages.length; m++) {
							var entry = data.messages[m];
							if (!entry || (entry.role !== 'user' && entry.role !== 'assistant')) {
								continue;
							}
							appendMessageBubble(
								entry.role,
								entry.content || '',
								Array.isArray(entry.attachments) ? entry.attachments : [],
								true
							);
							renderedCount++;
						}

						if (renderedCount > 0) {
							scrollToBottom();
						} else if (emptyEl) {
							emptyEl.classList.remove('dolimate-hidden');
						}
						return;
					}

					if (!messagesEl.querySelector('.dolimate-message-row') && emptyEl) {
						emptyEl.classList.remove('dolimate-hidden');
					}
					showError(resolveResponseErrorMessage(res, i18n.errorHistoryLoad));
				})
				.catch(function (err) {
					setLoading(false);
					if (!messagesEl.querySelector('.dolimate-message-row') && emptyEl) {
						emptyEl.classList.remove('dolimate-hidden');
					}
					showError(resolveNetworkCatchMessage(err));
				});
		}

		function handleNewChat() {
			if (isBusy) {
				return;
			}
			hideError();
			currentConversationId = '';
			currentConversationTitle = '';
			updateHeaderTitle('');
			var rows = messagesEl.querySelectorAll('.dolimate-message-row');
			for (var i = 0; i < rows.length; i++) {
				rows[i].parentNode.removeChild(rows[i]);
			}
			if (emptyEl) {
				emptyEl.classList.remove('dolimate-hidden');
			}
			closePreviewModal();
			if (isRecording) {
				cancelRecording();
			}
			revokeAllSessionBlobUrls();
			clearPendingAttachments(false);
			syncBrowserUrl('', true);
			if (inputEl) {
				inputEl.value = '';
				autoResizeTextarea();
				inputEl.focus();
			}
			updateControlsState();
		}

		function handleClearChat() {
			if (isBusy || !currentConversationId) {
				return;
			}
			var confirmMsg = i18n.confirmClearChat || 'Are you sure you want to delete this conversation? This cannot be undone.';
			if (!window.confirm(confirmMsg)) {
				return;
			}
			hideError();
			setLoading(true);

			var formData = new FormData();
			formData.append('token', csrfToken);
			formData.append('action', 'clear');
			formData.append('conv_id', currentConversationId);

			fetch(ajaxUrl, {
				method: 'POST',
				body: formData,
				credentials: 'same-origin'
			})
				.then(function (response) {
					return response.text().then(function (rawText) {
						return { ok: response.ok, status: response.status, data: parseJsonSafely(rawText) };
					});
				})
				.then(function (res) {
					var data = res.data;
					setLoading(false);
					if (data && data.success) {
						currentConversationId = '';
						currentConversationTitle = '';
						updateHeaderTitle('');
						var rows = messagesEl.querySelectorAll('.dolimate-message-row');
						for (var i = 0; i < rows.length; i++) {
							rows[i].parentNode.removeChild(rows[i]);
						}
						if (emptyEl) {
							emptyEl.classList.remove('dolimate-hidden');
						}
						closePreviewModal();
						if (isRecording) {
							cancelRecording();
						}
						revokeAllSessionBlobUrls();
						clearPendingAttachments(false);
						syncBrowserUrl('', true);
						if (inputEl) {
							inputEl.value = '';
							autoResizeTextarea();
							inputEl.focus();
						}
						updateControlsState();
						return;
					}
					showError(resolveResponseErrorMessage(res, i18n.errorClearChat));
				})
				.catch(function (err) {
					setLoading(false);
					showError(resolveNetworkCatchMessage(err));
				});
		}

		// Event listeners
		if (formEl) {
			formEl.addEventListener('submit', function (event) {
				event.preventDefault();
				handleSendMessage();
			});
		}

		if (inputEl) {
			inputEl.addEventListener('input', function () {
				autoResizeTextarea();
				updateControlsState();
			});

			inputEl.addEventListener('keydown', function (event) {
				if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
					event.preventDefault();
					handleSendMessage();
				}
			});
		}

		if (attachBtn && fileInputEl) {
			attachBtn.addEventListener('click', function () {
				if (!isBusy && !isRecording) {
					fileInputEl.click();
				}
			});

			fileInputEl.addEventListener('change', function () {
				if (fileInputEl.files && fileInputEl.files.length > 0) {
					addFiles(fileInputEl.files);
				}
				fileInputEl.value = '';
			});
		}

		if (cameraBtn && cameraInputEl) {
			cameraBtn.addEventListener('click', function () {
				if (!isBusy && !isRecording) {
					cameraInputEl.click();
				}
			});

			cameraInputEl.addEventListener('change', function () {
				if (cameraInputEl.files && cameraInputEl.files.length > 0) {
					var capturedFiles = [];
					for (var c = 0; c < cameraInputEl.files.length; c++) {
						var captured = cameraInputEl.files[c];
						if (captured) {
							if (!captured.name) {
								captured = createFileFromBlob(captured, 'camera-' + buildTimestampString() + '.jpg', captured.type || 'image/jpeg');
							}
							capturedFiles.push(captured);
						}
					}
					if (capturedFiles.length > 0) {
						addFiles(capturedFiles);
					}
				}
				cameraInputEl.value = '';
			});
		}

		if (micBtn) {
			micBtn.addEventListener('click', function () {
				if (isBusy) {
					return;
				}
				if (isRecording) {
					stopRecording();
				} else {
					startRecording();
				}
			});
		}

		if (recordingStopBtn) {
			recordingStopBtn.addEventListener('click', function () {
				stopRecording();
			});
		}

		if (recordingCancelBtn) {
			recordingCancelBtn.addEventListener('click', function () {
				cancelRecording();
			});
		}

		if (qualitySelectEl) {
			qualitySelectEl.addEventListener('change', function () {
				recompressPendingImages();
			});
		}

		if (messagesEl) {
			messagesEl.addEventListener('click', function (event) {
				var target = event.target;
				if (!target || typeof target.closest !== 'function') {
					return;
				}

				var chip = target.closest('.dolimate-attachment-clickable[data-preview-url]');
				if (chip && messagesEl.contains(chip)) {
					var previewUrl = chip.getAttribute('data-preview-url') || '';
					if (!previewUrl) {
						return;
					}
					openPreviewModal({
						url: previewUrl,
						name: chip.getAttribute('data-preview-name') || '',
						type: chip.getAttribute('data-preview-type') || 'image'
					});
					return;
				}

				var link = target.closest('.dolimate-message-row-assistant a[href]');
				if (!link || !messagesEl.contains(link)) {
					return;
				}
				// Allow Ctrl/Cmd/Shift/Alt/middle-click to open in a new tab natively
				if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) {
					return;
				}
				var parsedUrl = parseInternalDolibarrUrl(link.getAttribute('href') || '');
				if (!parsedUrl) {
					return;
				}
				event.preventDefault();
				if (isEmbed && window.parent && window.parent !== window) {
					try {
						window.parent.location.href = parsedUrl.href;
						return;
					} catch (e) {
						// Fallback to modal if parent navigation fails
					}
				}
				openInternalLinkModal(parsedUrl, link.textContent || '');
			});
		}

		if (previewModalCloseBtn) {
			previewModalCloseBtn.addEventListener('click', function () {
				closePreviewModal();
			});
		}

		if (previewModalEl) {
			previewModalEl.addEventListener('click', function (event) {
				if (event.target === previewModalEl) {
					closePreviewModal();
				}
			});
		}

		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && previewModalEl && !previewModalEl.classList.contains('dolimate-hidden')) {
				closePreviewModal();
			}
		});

		window.addEventListener('beforeunload', function () {
			if (isRecording) {
				cancelRecording();
			}
			for (var i = 0; i < pendingAttachments.length; i++) {
				if (pendingAttachments[i].previewUrl) {
					revokeObjectUrlSafely(pendingAttachments[i].previewUrl);
				}
			}
			revokeAllSessionBlobUrls();
		});

		if (newChatBtn) {
			newChatBtn.addEventListener('click', function () {
				handleNewChat();
			});
		}

		if (pwaNewChatBtn) {
			pwaNewChatBtn.addEventListener('click', function () {
				handleNewChat();
			});
		}

		if (window.visualViewport && typeof window.visualViewport.addEventListener === 'function') {
			window.visualViewport.addEventListener('resize', function () {
				if (inputEl && document.activeElement === inputEl) {
					scrollToBottom();
				}
			});
		}

		if (clearChatBtn) {
			clearChatBtn.addEventListener('click', function () {
				handleClearChat();
			});
		}

		if (errorCloseBtn) {
			errorCloseBtn.addEventListener('click', function () {
				hideError();
			});
		}

		// Drag-and-drop and clipboard paste file support on composer
		if (composerEl) {
			composerEl.addEventListener('dragover', function (event) {
				event.preventDefault();
				if (!isBusy && !isRecording) {
					composerEl.classList.add('dolimate-drag-over');
				}
			});
			composerEl.addEventListener('dragleave', function (event) {
				if (!event.relatedTarget || !composerEl.contains(event.relatedTarget)) {
					composerEl.classList.remove('dolimate-drag-over');
				}
			});
			composerEl.addEventListener('drop', function (event) {
				event.preventDefault();
				composerEl.classList.remove('dolimate-drag-over');
				if (isBusy || isRecording) {
					return;
				}
				var files = event.dataTransfer && event.dataTransfer.files;
				if (files && files.length > 0) {
					addFiles(files);
				}
			});
			composerEl.addEventListener('paste', function (event) {
				if (isBusy || isRecording || !event.clipboardData) {
					return;
				}
				var pastedFiles = [];
				var items = event.clipboardData.items;
				if (items && items.length > 0) {
					for (var i = 0; i < items.length; i++) {
						if (items[i].kind === 'file') {
							var file = items[i].getAsFile();
							if (file) {
								if (!file.name || file.name === 'image.png') {
									var ext = getFileExtension(file.name) || 'png';
									file = createFileFromBlob(file, 'pasted-' + buildTimestampString() + '-' + (i + 1) + '.' + ext, file.type);
								}
								pastedFiles.push(file);
							}
						}
					}
				} else if (event.clipboardData.files && event.clipboardData.files.length > 0) {
					pastedFiles = Array.prototype.slice.call(event.clipboardData.files);
				}

				if (pastedFiles.length > 0) {
					var pastedText = event.clipboardData.getData('text/plain');
					if (!pastedText) {
						event.preventDefault();
					}
					addFiles(pastedFiles);
				}
			});
		}

		autoResizeTextarea();
		updateControlsState();
		loadHistory();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initDoliMateChat);
	} else {
		initDoliMateChat();
	}
})();
