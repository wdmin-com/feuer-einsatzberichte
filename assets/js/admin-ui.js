/* Feuer Einsatzberichte · Walter Färber · https://wdmin.com/ */
/* Small interface helpers for the plugin screens: motion, editor comfort. */
(function () {
	'use strict';
	const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	const $$ = (selector, root) => Array.from((root || document).querySelectorAll(selector));

	// Chart bars: stagger index for the CSS grow animation.
	$$('.feuer-einsatz-columns').forEach((chart) => {
		$$('.feuer-einsatz-column', chart).forEach((column, i) => {
			$$('.feuer-einsatz-column-bar', column).forEach((bar) => bar.style.setProperty('--fe-i', String(i)));
		});
	});
	$$('.feuer-einsatz-bars').forEach((table) => {
		$$('.feuer-einsatz-bar', table).forEach((bar, i) => bar.style.setProperty('--fe-i', String(Math.min(i, 12))));
	});

	// KPI numbers count up once (German number format: 1.234 or 9,6).
	if (!reduce && 'IntersectionObserver' in window) {
		const parse = (text) => {
			const match = text.trim().match(/^([\d.]+)(,(\d+))?(.*)$/);
			if (!match) return null;
			const whole = match[1].replace(/\./g, '');
			if (!/^\d+$/.test(whole)) return null;
			const decimals = match[3] ? match[3].length : 0;
			return { value: parseFloat(whole + (decimals ? '.' + match[3] : '')), decimals, suffix: match[4] };
		};
		const format = (value, decimals) => value.toLocaleString('de-DE', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
		const observer = new IntersectionObserver((entries) => {
			entries.forEach((entry) => {
				if (!entry.isIntersecting) return;
				observer.unobserve(entry.target);
				const el = entry.target;
				const target = parse(el.textContent);
				if (!target || target.value === 0) return;
				const final = el.textContent;
				const start = performance.now();
				const duration = 900;
				const step = (now) => {
					const t = Math.min(1, (now - start) / duration);
					const eased = 1 - Math.pow(1 - t, 3);
					el.textContent = format(target.value * eased, target.decimals) + target.suffix;
					if (t < 1) requestAnimationFrame(step); else el.textContent = final;
				};
				requestAnimationFrame(step);
			});
		}, { threshold: 0.4 });
		$$('.feuer-einsatz-kpi-value').forEach((el) => observer.observe(el));
	}

	// ---- Einsatz editor -------------------------------------------------
	const form = document.getElementById('feuer-einsatz-report-form');
	if (!form) return;
	const fields = $$('[form="feuer-einsatz-report-form"]');

	// Show the length or radius field only for the chosen map mode.
	const modes = $$('[data-fe-mode]');
	const syncMode = () => {
		const current = (modes.find((m) => m.checked) || {}).value || 'hidden';
		$$('[data-fe-show-for]').forEach((el) => { el.hidden = el.getAttribute('data-fe-show-for') !== current; });
	};
	modes.forEach((m) => m.addEventListener('change', syncMode));
	syncMode();

	// Filter lists (categories, participants) while typing.
	$$('[data-fe-filter]').forEach((input) => {
		const list = document.querySelector(input.getAttribute('data-fe-filter'));
		if (!list) return;
		input.addEventListener('input', () => {
			const q = input.value.trim().toLowerCase();
			$$('[data-fe-term]', list).forEach((item) => { item.hidden = q !== '' && !item.getAttribute('data-fe-term').includes(q); });
		});
		input.addEventListener('keydown', (event) => { if (event.key === 'Enter' && input.form === null) event.preventDefault(); });
	});

	// Category counter in the sidebar heading.
	const counter = document.querySelector('[data-fe-category-count]');
	const syncCount = () => { if (counter) counter.textContent = String($$('input[name="category_ids[]"]:checked').length); };
	document.addEventListener('change', (event) => { if (event.target.name === 'category_ids[]') syncCount(); });

	// Report text grows with its content.
	$$('[data-fe-autogrow]').forEach((area) => {
		const grow = () => { area.style.height = 'auto'; area.style.height = Math.max(220, area.scrollHeight + 2) + 'px'; };
		area.addEventListener('input', grow);
		grow();
	});

	// Unsaved changes: show a hint and warn before leaving.
	const dirty = document.querySelector('[data-fe-dirty]');
	let changed = false;
	let submitting = false;
	const markDirty = (event) => {
		if (!event.target.matches || !event.target.matches('[form="feuer-einsatz-report-form"]')) return;
		changed = true;
		if (dirty) dirty.hidden = false;
	};
	document.addEventListener('input', markDirty);
	document.addEventListener('change', markDirty);
	document.addEventListener('submit', () => { submitting = true; try { sessionStorage.setItem('feScroll:' + location.search, String(window.scrollY)); } catch (e) {} }, true);
	window.addEventListener('beforeunload', (event) => { if (changed && !submitting) { event.preventDefault(); event.returnValue = ''; } });

	// Return to the same spot after a participant, photo or map action.
	try {
		const key = 'feScroll:' + location.search.replace(/&?feuer_einsatz_message=[^&]*/, '');
		const y = sessionStorage.getItem(key) || sessionStorage.getItem('feScroll:' + location.search);
		if (y !== null) { window.scrollTo(0, parseInt(y, 10) || 0); sessionStorage.removeItem(key); }
	} catch (e) {}

	// Sticky bar gets a shadow once it sticks.
	const bar = document.querySelector('[data-fe-editor-bar]');
	if (bar && 'IntersectionObserver' in window) {
		const sentinel = document.createElement('div');
		bar.before(sentinel);
		new IntersectionObserver(([entry]) => bar.classList.toggle('is-stuck', !entry.isIntersecting), { rootMargin: '-33px 0px 0px 0px' }).observe(sentinel);
	}

	// Section jump links: smooth scroll, highlight the target, follow the reader.
	const tabs = $$('.fe-tabs .fe-tab[href^="#fe-sec-"]');
	const setActive = (id) => tabs.forEach((tab) => {
		const active = tab.getAttribute('href') === '#' + id;
		tab.classList.toggle('is-active', active);
		if (active) tab.setAttribute('aria-current', 'true'); else tab.removeAttribute('aria-current');
	});
	tabs.forEach((tab) => tab.addEventListener('click', (event) => {
		const target = document.querySelector(tab.getAttribute('href'));
		if (!target) return;
		event.preventDefault();
		const top = target.getBoundingClientRect().top + window.scrollY - 130;
		window.scrollTo({ top, behavior: reduce ? 'auto' : 'smooth' });
		target.classList.remove('is-target');
		void target.offsetWidth;
		target.classList.add('is-target');
		setActive(target.id);
		history.replaceState(null, '', tab.getAttribute('href'));
	}));
	if (tabs.length && 'IntersectionObserver' in window) {
		const sections = tabs.map((tab) => document.querySelector(tab.getAttribute('href'))).filter(Boolean);
		const spy = new IntersectionObserver((entries) => {
			const visible = entries.filter((e) => e.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);
			if (visible[0]) setActive(visible[0].target.id);
		}, { rootMargin: '-140px 0px -55% 0px' });
		sections.forEach((s) => spy.observe(s));
	}

	// Photo drop zone.
	$$('[data-fe-dropzone]').forEach((zone) => {
		const input = zone.querySelector('input[type="file"]');
		['dragenter', 'dragover'].forEach((type) => zone.addEventListener(type, (event) => { event.preventDefault(); zone.classList.add('is-over'); }));
		['dragleave', 'drop'].forEach((type) => zone.addEventListener(type, () => zone.classList.remove('is-over')));
		zone.addEventListener('drop', (event) => {
			event.preventDefault();
			if (input && event.dataTransfer && event.dataTransfer.files.length) { input.files = event.dataTransfer.files; zone.requestSubmit(); }
		});
	});

	void fields;
	syncCount();
})();

/* ---- Einsatz editor, part 2 (3.5.1): team, live map, suggestions ---- */
(function () {
	'use strict';
	const form = document.getElementById('feuer-einsatz-report-form');
	if (!form) return;
	const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	const $ = (s, r) => (r || document).querySelector(s);
	const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
	const val = (s) => ($(s) ? $(s).value.trim() : '');

	// Team: tiles toggle membership; the row below sets the function.
	const teamCount = $('[data-fe-team-count]');
	const syncTeamCount = () => { if (teamCount) teamCount.textContent = String($$('.fe-member.is-selected').length); };
	const rowFor = (id) => $('[data-fe-row="' + id + '"]');
	const setSelected = (id, on) => {
		const tile = $('[data-fe-member="' + id + '"]');
		const row = rowFor(id);
		if (tile) { tile.classList.toggle('is-selected', on); tile.setAttribute('aria-pressed', on ? 'true' : 'false'); }
		if (row) {
			row.hidden = !on;
			const select = row.querySelector('select');
			if (select) select.disabled = !on;
		}
		syncTeamCount();
	};
	$$('[data-fe-member]').forEach((tile) => tile.addEventListener('click', () => {
		const id = tile.getAttribute('data-fe-member');
		setSelected(id, !tile.classList.contains('is-selected'));
		const row = rowFor(id);
		if (row && !reduce) { row.animate([{ opacity: 0.4, transform: 'translateY(-4px)' }, { opacity: 1, transform: 'none' }], { duration: 260, easing: 'ease-out' }); }
	}));
	$$('[data-fe-unselect]').forEach((btn) => btn.addEventListener('click', () => setSelected(btn.getAttribute('data-fe-unselect'), false)));
	$$('[data-fe-team-rows] .fe-team-row').forEach((row) => {
		const select = row.querySelector('select');
		const chips = $$('.fe-fn', row);
		const mark = () => chips.forEach((c) => c.classList.toggle('is-active', select && c.getAttribute('data-fe-fn') === select.value));
		if (select) select.addEventListener('change', mark);
		chips.forEach((chip) => chip.addEventListener('click', () => {
			if (!select) return;
			select.value = chip.getAttribute('data-fe-fn');
			mark();
		}));
	});

	// Kräfte vor Ort counter.
	const forcesCount = $('[data-fe-forces-count]');
	document.addEventListener('change', (event) => {
		if (event.target.name === 'organization_ids[]' && forcesCount) {
			forcesCount.textContent = String($$('input[name="organization_ids[]"]:checked').length);
		}
		if (event.target.matches && event.target.matches('[data-fe-location-mode]')) {
			const point = event.target.value === 'point';
			const hint = $('[data-fe-point-hint]');
			if (hint) hint.hidden = !point;
		}
		if (event.target.matches && event.target.matches('[data-fe-autosubmit]') && event.target.files.length) {
			event.target.form.requestSubmit();
		}
	});

	// Title and text suggestions from category, street, district and date.
	const checkedCategories = () => $$('input[name="category_ids[]"]:checked').map((i) => i.getAttribute('data-fe-term-name') || '');
	const titleOut = $('[data-fe-title-suggestion]');
	const suggestTitle = () => {
		const cat = checkedCategories()[0] || 'Einsatz';
		const street = val('#feuer-einsatz-place-street');
		const text = street ? cat + ' - ' + street : cat;
		if (titleOut) titleOut.textContent = text;
		return text;
	};
	const applyTitle = $('[data-fe-apply-title]');
	if (applyTitle) applyTitle.addEventListener('click', () => { $('#feuer-einsatz-title').value = suggestTitle(); $('#feuer-einsatz-title').dispatchEvent(new Event('input', { bubbles: true })); });
	const suggestText = () => {
		const cats = checkedCategories().filter(Boolean);
		const where = [val('#feuer-einsatz-place-street') + (val('#feuer-einsatz-place-house-number') ? ' ' + val('#feuer-einsatz-place-house-number') : ''), val('#feuer-einsatz-place-district'), val('#feuer-einsatz-place-city')].filter(Boolean).join(', ');
		const date = val('#feuer-einsatz-event-date');
		const time = val('#feuer-einsatz-event-time');
		let text = 'Einsatz' + (cats.length ? ' (' + cats.join(', ') + ')' : '');
		if (date) text += ' am ' + date.split('-').reverse().join('.');
		if (time) text += ' um ' + time + ' Uhr';
		if (where) text += ' in ' + where;
		return text + '.';
	};
	const applyText = $('[data-fe-apply-text]');
	if (applyText) applyText.addEventListener('click', () => {
		const text = suggestText();
		const editor = window.tinymce && window.tinymce.get('feuer-einsatz-content');
		if (editor) editor.setContent('<p>' + text + '</p>');
		const area = $('#feuer-einsatz-content');
		if (area) area.value = '<p>' + text + '</p>';
	});

	// Live map with Leaflet: street lines, the internal point, click to set the point.
	const canvas = $('[data-fe-livemap]');
	if (canvas && window.L) {
		let data = {};
		try { data = JSON.parse(canvas.getAttribute('data-fe-livemap')) || {}; } catch (e) { data = {}; }
		canvas.textContent = '';
		const lat = parseFloat(String(data.lat || '').replace(',', '.'));
		const lng = parseFloat(String(data.lng || '').replace(',', '.'));
		const hasPoint = Number.isFinite(lat) && Number.isFinite(lng);
		const center = hasPoint ? [lat, lng] : [53.5511, 9.9937];
		const map = window.L.map(canvas, { scrollWheelZoom: false }).setView(center, hasPoint ? 16 : 13);
		window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '© OpenStreetMap' }).addTo(map);
		const group = window.L.featureGroup().addTo(map);
		(data.lines || []).forEach((points) => window.L.polyline(points.map((p) => [p[0], p[1]]), { color: '#2271b1', weight: 6, opacity: 0.75 }).addTo(group));
		let marker = null;
		const placeMarker = (la, ln) => {
			if (marker) marker.setLatLng([la, ln]);
			else marker = window.L.circleMarker([la, ln], { radius: 8, color: '#fff', weight: 2, fillColor: '#d63638', fillOpacity: 1 }).addTo(map);
		};
		if (hasPoint) placeMarker(lat, lng);
		if (group.getLayers().length) map.fitBounds(group.getBounds(), { padding: [16, 16], maxZoom: 17 });
		map.on('click', (event) => {
			if (!data.mode || data.mode !== 'point') return;
			placeMarker(event.latlng.lat, event.latlng.lng);
			const latIn = $('#feuer-einsatz-place-lat');
			const lonIn = $('#feuer-einsatz-place-lon');
			if (latIn) { latIn.value = event.latlng.lat.toFixed(6); latIn.dispatchEvent(new Event('input', { bubbles: true })); }
			if (lonIn) { lonIn.value = event.latlng.lng.toFixed(6); lonIn.dispatchEvent(new Event('input', { bubbles: true })); }
		});
		setTimeout(() => map.invalidateSize(), 120);
	}

	// Mark the Mannschaft group as changed too (it is saved with the form).
	document.addEventListener('click', (event) => {
		if (event.target.closest && event.target.closest('[data-fe-member],[data-fe-fn],[data-fe-unselect]')) {
			const dirty = document.querySelector('[data-fe-dirty]');
			if (dirty) dirty.hidden = false;
		}
	});
})();
