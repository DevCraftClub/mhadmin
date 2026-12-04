/**
 * DevCraft debug.js — консольный разбор AJAX (не зависит от UI-библиотеки).
 * Печатает `_dc_debug` из того же JSON-ответа (без второго HTTP).
 */
(function (global) {
	'use strict';

	var installed = false;

	function isObject(value) {
		return value !== null && typeof value === 'object';
	}

	/**
	 * @param {object|null|undefined} payload
	 */
	function consume(payload) {
		if (!isObject(payload) || !isObject(payload._dc_debug)) {
			return;
		}

		var bag = payload._dc_debug;
		var label = typeof bag.label === 'string' && bag.label !== '' ? bag.label : 'DevCraft AJAX';

		console.groupCollapsed('%c' + label, 'color:#0a7ea4;font-weight:bold');

		if (bag.request_ms != null) {
			console.log('request_ms', bag.request_ms);
		}

		if (bag.sql_ms != null) {
			console.log('sql_ms', bag.sql_ms);
		}

		if (bag.total_count != null) {
			console.log('sql_count', bag.total_count);
		}

		if (isObject(bag.pipeline_ms)) {
			console.groupCollapsed('pipeline_ms');
			console.table(bag.pipeline_ms);
			console.groupEnd();
		}

		if (isObject(bag.sections)) {
			Object.keys(bag.sections).forEach(function (key) {
				var section = bag.sections[key];

				if (!isObject(section)) {
					return;
				}

				var title = (section.label || key) + ' (' + (section.count || 0) + ')';

				if (Array.isArray(section.items) && section.items.length) {
					console.groupCollapsed(title);
					console.table(section.items);
					console.groupEnd();
				} else if ((section.kind || '') !== 'sql' || (section.count || 0) > 0) {
					console.log(title, section);
				}
			});
		}

		console.groupEnd();
	}

	function wrapParseResponse(api) {
		if (!api || typeof api.parseResponse !== 'function' || api.__dcDebugWrapped) {
			return;
		}

		var original = api.parseResponse.bind(api);

		api.parseResponse = function (response) {
			return original(response).then(function (payload) {
				consume(payload);

				return payload;
			});
		};
		api.__dcDebugWrapped = true;
	}

	function install() {
		if (installed) {
			return;
		}

		installed = true;
		wrapParseResponse(global.DevCraftAjax);

		// Повторная попытка: admin.js модулей может грузиться после debug.js.
		setTimeout(function () {
			wrapParseResponse(global.DevCraftAjax);
		}, 0);
	}

	global.DevCraftDebug = {
		consume: consume,
		install: install,
	};

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', install);
	} else {
		install();
	}
})(typeof window !== 'undefined' ? window : this);
