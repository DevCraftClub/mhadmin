/**
 * DevCraft debug.js — консольный разбор AJAX (не зависит от UI-библиотеки).
 * Печатает `_dc_debug` из того же JSON-ответа (без второго HTTP).
 */
(function (global) {
	'use strict';

	var installed = false;

	var STYLE_LOGO_LEFT =
		'background:#0a7ea4;color:#ffffff;font-weight:800;font-size:11px;' +
		'font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;' +
		'padding:3px 8px;border-radius:4px 0 0 4px;letter-spacing:0.12em';

	var STYLE_LOGO_RIGHT =
		'background:#13262f;color:#7dd3fc;font-weight:800;font-size:11px;' +
		'font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;' +
		'padding:3px 8px;border-radius:0 4px 4px 0;letter-spacing:0.12em';

	var STYLE_GROUP =
		'color:#0a7ea4;font-weight:bold;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace';

	/** Цвета групп переменных. */
	var VAR_COLORS = {
		get:     { fg: '#083344', bg: '#67e8f9', label: 'GET' },
		post:    { fg: '#052e16', bg: '#86efac', label: 'POST' },
		request: { fg: '#451a03', bg: '#fdba74', label: 'REQUEST' },
		session: { fg: '#1e3a8a', bg: '#93c5fd', label: 'SESSION' },
		cookie:  { fg: '#4c0519', bg: '#fda4af', label: 'COOKIE' },
	};

	/** Цвета SQL-источников. */
	var SQL_COLORS = {
		all:   { fg: '#0f172a', bg: '#cbd5e1', label: 'ALL' },
		dle:   { fg: '#713f12', bg: '#fde68a', label: '$DB' },
		cycle: { fg: '#14532d', bg: '#bbf7d0', label: 'CYCLE' },
		other: { fg: '#7f1d1d', bg: '#fecaca', label: 'OTHER' },
	};

	/** Цвета таймингов / нагрузки. */
	var TIME_COLORS = {
		request:  { fg: '#164e63', bg: '#a5f3fc', label: 'REQUEST MS' },
		sql:      { fg: '#14532d', bg: '#86efac', label: 'SQL MS' },
		count:    { fg: '#1e3a8a', bg: '#bfdbfe', label: 'SQL COUNT' },
		pipeline: { fg: '#9a3412', bg: '#fdba74', label: 'PIPELINE' },
		stages:   { fg: '#134e4a', bg: '#99f6e4', label: 'STAGES' },
	};

	function isObject(value) {
		return value !== null && typeof value === 'object';
	}

	/**
	 * @param {{fg: string, bg: string}} style
	 * @returns {string}
	 */
	function badgeCss(style) {
		return 'background:' + style.bg + ';color:' + style.fg + ';' +
			'font-weight:800;font-size:11px;padding:2px 8px;border-radius:3px;' +
			'font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;' +
			'letter-spacing:0.06em';
	}

	/**
	 * @param {string} left
	 * @param {string} right
	 * @param {string} leftBg
	 * @param {string} rightBg
	 * @param {string} leftFg
	 * @param {string} rightFg
	 */
	function pairHeader(left, right, leftBg, rightBg, leftFg, rightFg) {
		console.groupCollapsed(
			'%c ' + left + ' %c ' + right + ' ',
			'background:' + leftBg + ';color:' + (leftFg || '#fff') + ';font-weight:700;padding:1px 6px;border-radius:3px 0 0 3px',
			'background:' + rightBg + ';color:' + (rightFg || '#0c4a6e') + ';font-weight:600;padding:1px 6px;border-radius:0 3px 3px 0',
		);
	}

	/** Логотип DEVCRAFT DEBUG в консоли браузера. */
	function printLogo() {
		console.log('%c DEVCRAFT %c DEBUG ', STYLE_LOGO_LEFT, STYLE_LOGO_RIGHT);
	}

	/**
	 * @param {Record<string, {fg: string, bg: string, label: string}>} map
	 * @param {string} key
	 * @param {string} fallbackLabel
	 * @returns {{fg: string, bg: string, label: string}}
	 */
	function lookupStyle(map, key, fallbackLabel) {
		var normalized = String(key || '').toLowerCase();

		if (map[normalized]) {
			return map[normalized];
		}

		return { fg: '#111827', bg: '#e5e7eb', label: String(fallbackLabel || key || '?').toUpperCase() };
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

		printLogo();
		// Одна группа: без отдельного console.info — иначе метка дублируется в консоли.
		console.groupCollapsed('%c' + label, STYLE_GROUP);

		printTiming(bag);
		printRequestVars(bag.vars || (bag.sections && bag.sections.vars) || null);
		printSqlSections(bag.sections || null);

		console.groupEnd();
	}

	/**
	 * Время ответа, SQL и этапы конвейера.
	 *
	 * @param {object} bag
	 */
	function printTiming(bag) {
		var hasRequest = bag.request_ms != null;
		var hasSqlMs = bag.sql_ms != null;
		var hasCount = bag.total_count != null;
		var hasPipeline = isObject(bag.pipeline_ms);
		var stages = bag.timing_stages || (bag.sections && bag.sections.time) || null;
		var hasStages = isObject(stages);

		if (!hasRequest && !hasSqlMs && !hasCount && !hasPipeline && !hasStages) {
			return;
		}

		var summary = [];

		if (hasRequest) {
			summary.push(bag.request_ms + ' ms');
		}

		if (hasSqlMs) {
			summary.push('sql ' + bag.sql_ms + ' ms');
		}

		if (hasCount) {
			summary.push(bag.total_count + ' sql');
		}

		pairHeader('Время / нагрузка', summary.join(' · ') || '—', '#ca8a04', '#fef9c3', '#422006', '#713f12');

		if (hasRequest) {
			console.log('%c ' + TIME_COLORS.request.label + ' ', badgeCss(TIME_COLORS.request), bag.request_ms);
		}

		if (hasSqlMs) {
			console.log('%c ' + TIME_COLORS.sql.label + ' ', badgeCss(TIME_COLORS.sql), bag.sql_ms);
		}

		if (hasCount) {
			console.log('%c ' + TIME_COLORS.count.label + ' ', badgeCss(TIME_COLORS.count), bag.total_count);
		}

		if (hasPipeline) {
			console.groupCollapsed('%c ' + TIME_COLORS.pipeline.label + ' ', badgeCss(TIME_COLORS.pipeline));
			console.table(bag.pipeline_ms);
			console.groupEnd();
		}

		if (hasStages) {
			console.groupCollapsed('%c ' + TIME_COLORS.stages.label + ' ', badgeCss(TIME_COLORS.stages));

			if (Array.isArray(stages.items) && stages.items.length) {
				console.table(stages.items);
			} else {
				console.log(stages);
			}

			console.groupEnd();
		}

		console.groupEnd();
	}

	/**
	 * GET / POST / REQUEST / SESSION / COOKIE — отдельные цветные группы.
	 *
	 * @param {object|null|undefined} varsBlock
	 */
	function printRequestVars(varsBlock) {
		if (!isObject(varsBlock) || !Array.isArray(varsBlock.bags)) {
			return;
		}

		pairHeader('Параметры запроса', String(varsBlock.count || 0), '#0a7ea4', '#e0f2fe', '#fff', '#0c4a6e');

		if (typeof varsBlock.note === 'string' && varsBlock.note !== '') {
			console.log('%c' + varsBlock.note, 'color:#64748b;font-style:italic');
		}

		varsBlock.bags.forEach(function (entry) {
			if (!isObject(entry)) {
				return;
			}

			var style = lookupStyle(VAR_COLORS, entry.key || entry.label, entry.label);
			var title = style.label + ' (' + (entry.count || 0) + ')';

			if (Array.isArray(entry.items) && entry.items.length) {
				console.groupCollapsed('%c ' + title + ' ', badgeCss(style));
				console.table(entry.items);
				console.groupEnd();
			} else {
				console.log('%c ' + title + ' %c (пусто)', badgeCss(style), 'color:#94a3b8');
			}
		});

		console.groupEnd();
	}

	/**
	 * SQL-секции (all / dle / cycle / other).
	 *
	 * @param {object|null|undefined} sections
	 */
	function printSqlSections(sections) {
		if (!isObject(sections)) {
			return;
		}

		var sqlKeys = Object.keys(sections).filter(function (key) {
			var section = sections[key];

			return isObject(section)
				&& key !== 'vars'
				&& key !== 'time'
				&& ((section.kind || '') === 'sql' || key === 'all' || key === 'dle' || key === 'cycle' || key === 'other');
		});

		if (!sqlKeys.length) {
			return;
		}

		var totalSql = 0;

		sqlKeys.forEach(function (key) {
			if (key === 'all') {
				totalSql = Math.max(totalSql, parseInt(String(sections[key].count || 0), 10) || 0);
			}
		});

		if (totalSql === 0) {
			sqlKeys.forEach(function (key) {
				totalSql += parseInt(String(sections[key].count || 0), 10) || 0;
			});
		}

		pairHeader('SQL', String(totalSql), '#166534', '#dcfce7', '#fff', '#14532d');

		sqlKeys.forEach(function (key) {
			var section = sections[key];
			var style = lookupStyle(SQL_COLORS, key, section.label || key);
			var title = style.label + ' (' + (section.count || 0) + ')';

			if (Array.isArray(section.items) && section.items.length) {
				console.groupCollapsed('%c ' + title + ' ', badgeCss(style));
				console.table(section.items);
				console.groupEnd();
			} else if ((section.count || 0) > 0) {
				console.log('%c ' + title + ' ', badgeCss(style), section);
			} else {
				console.log('%c ' + title + ' %c (пусто)', badgeCss(style), 'color:#94a3b8');
			}
		});

		// Прочие секции не-SQL / не-vars / не-time (на будущее).
		Object.keys(sections).forEach(function (key) {
			var section = sections[key];

			if (!isObject(section) || key === 'vars' || key === 'time' || sqlKeys.indexOf(key) !== -1) {
				return;
			}

			var title = (section.label || key) + ' (' + (section.count || 0) + ')';

			if (Array.isArray(section.items) && section.items.length) {
				console.groupCollapsed(title);
				console.table(section.items);
				console.groupEnd();
			} else if ((section.count || 0) > 0) {
				console.log(title, section);
			}
		});

		console.groupEnd();
	}

	function install() {
		if (installed) {
			return;
		}

		installed = true;

		// Не оборачиваем parseResponse: emitDcDebug уже в parseJsonResponse / multipart /
		// filter.js / parserkit.js — иначе двойной вывод в консоль.
		if (global.DevCraft && global.DevCraft.Debug) {
			global.DevCraft.Debug.consumeAjax = consume;
		}
	}

	global.DevCraftDebug = {
		consume: consume,
		install: install,
	};

	// Не путать с DevCraft.Debug.log (фильтры): отдельный consumeAjax для AJAX.
	if (global.DevCraft && global.DevCraft.Debug) {
		global.DevCraft.Debug.consumeAjax = consume;
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', install);
	} else {
		install();
	}
})(typeof window !== 'undefined' ? window : this);
