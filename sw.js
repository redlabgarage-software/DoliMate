/* Copyright (C) 2026       Elias Kortesalmi
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Lightweight network-first Service Worker for DoliMate PWA installability.
 * Authenticated Dolibarr HTML, PHP, AJAX, and API responses are never cached
 * so user sessions and CSRF tokens never go stale.
 */

'use strict';

self.addEventListener('install', function () {
	self.skipWaiting();
});

self.addEventListener('activate', function (event) {
	event.waitUntil(
		caches.keys().then(function (cacheNames) {
			return Promise.all(
				cacheNames
					.filter(function (name) {
						return name.indexOf('dolimate-') === 0;
					})
					.map(function (name) {
						return caches.delete(name);
					})
			);
		}).then(function () {
			return self.clients.claim();
		})
	);
});

self.addEventListener('fetch', function (event) {
	var request = event.request;
	if (!request || request.method !== 'GET') {
		return;
	}

	var url;
	try {
		url = new URL(request.url);
	} catch (e) {
		return;
	}

	if (url.origin !== self.location.origin) {
		return;
	}

	// Pass original Request directly so navigation redirect: 'manual' is preserved
	event.respondWith(
		fetch(request).catch(function () {
			return new Response('Network error. Please check your connection and try again.', {
				status: 503,
				statusText: 'Service Unavailable',
				headers: { 'Content-Type': 'text/plain; charset=UTF-8' }
			});
		})
	);
});
