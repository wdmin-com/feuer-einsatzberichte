// Karte und Feuer-Cookie: externe Kartendienste erst nach Einwilligung, je nach Anbieter und Kartendarstellung.
// Aufruf: node tests/public-map-consent.js
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync(__dirname + '/../assets/js/public-map.js', 'utf8');
const geometry = { mode: 'street', lines: [{ kind: 'road', points: [[53.5, 9.9], [53.6, 9.9]] }], station: null };
const consentFor = { osm: { plugin: 'feuer-einsatzberichte', resource: 'openstreetmap-tiles', service: 'leaflet_osm', label: 'OpenStreetMap' }, google: { plugin: 'feuer-einsatzberichte', resource: 'google-maps', service: 'google_maps', label: 'Google Maps' } };

function element(extra) {
	const listeners = {};
	return Object.assign({ hidden: false, disabled: false, textContent: '', clicks: 0, addEventListener(type, fn) { listeners[type] = fn; }, fire(type) { if (listeners[type]) listeners[type](); }, getAttribute(name) { return this.attrs && this.attrs[name]; } }, extra || {});
}

/**
 * @param {object} config Kartendaten wie in Public_Map_View (provider, display, consent?).
 * @param {object|null} cookie null = Feuer-Cookie nicht aktiv; sonst { ready, vendors }.
 */
function page(config, cookie, storage) {
	const log = { maps: 0, removed: 0, tiles: [], scripts: [], allowCalls: [], settingsOpened: 0 };
	const button = element({ textContent: 'Interaktive Karte laden' });
	const status = element({ textContent: config.provider === 'google' ? 'Beim Laden wird eine Verbindung zu Google Maps hergestellt.' : 'Beim Laden werden Kartenkacheln von OpenStreetMap abgerufen.' });
	const canvas = element({ hidden: true });
	const allow = config.consent ? element({ hidden: true, attrs: { 'data-feuer-cookie-allow-service': config.consent.service }, click() { this.clicks++; } }) : null;
	const settings = config.consent ? element() : null;
	const panel = config.consent ? element({ hidden: true }) : null;
	const accept = config.consent ? element() : null;
	const parts = { '.feuer-einsatz-map-open': button, '.feuer-einsatz-map-canvas': canvas, '.feuer-einsatz-map-status': status, 'script[type="application/json"]': { textContent: JSON.stringify(Object.assign({}, geometry, config)) }, '.feuer-einsatz-map-consent-allow': allow, '.feuer-einsatz-map-consent-settings': settings, '.feuer-einsatz-map-consent': panel, '.feuer-einsatz-map-consent-accept': accept };
	const container = { querySelector: (key) => parts[key] || null };
	const L = {
		map() { log.maps++; return { fitBounds() {}, invalidateSize() {}, remove() { log.removed++; } }; },
		latLngBounds() { return { extend() {}, isValid: () => true, pad() { return this; } }; },
		polyline() { return { addTo() {} }; },
		tileLayer(url) { log.tiles.push(url); return { on() {}, addTo() {} }; },
	};
	const session = storage || new Map();
	const window = {
		L, setTimeout: (fn) => fn(), clearTimeout() {},
		location: { pathname: '/einsaetze/2026/test/' },
		sessionStorage: { getItem: (k) => (session.has(k) ? session.get(k) : null), setItem: (k, v) => session.set(k, String(v)), removeItem: (k) => session.delete(k) },
	};
	let listeners = [];
	if (cookie) {
		window.FeuerCookieConsent = {
			allows(resource) { log.allowCalls.push(resource); return !!(cookie.ready && resource && cookie.vendors[resource.vendor] === true); },
			isReady: () => cookie.ready,
			onChange(fn) { listeners.push(fn); return () => {}; },
			openSettings() { log.settingsOpened++; return true; },
		};
	}
	let ready;
	const document = { addEventListener: (_, fn) => { ready = fn; }, querySelectorAll: () => [container], createElement: () => ({}), head: { appendChild(script) { log.scripts.push(script.src); } } };
	vm.runInNewContext(source, { document, window, Promise, Number, Array, Math, String, Error, JSON, encodeURIComponent });
	ready();
	return {
		log, button, status, canvas, allow, settings, panel, accept, session,
		change(next) { Object.assign(cookie, next); listeners.forEach((fn) => fn({})); },
	};
}

// 1. Ohne Feuer-Cookie: wie bisher, der Klick ist die Freigabe.
{
	const p = page({ provider: 'osm', display: 'interactive' }, null);
	assert.equal(p.log.tiles.length, 0, 'Ohne Klick keine Kacheln.');
	p.button.fire('click');
	assert.equal(p.log.maps, 1);
	assert.deepEqual(p.log.tiles, ['https://tile.openstreetmap.org/{z}/{x}/{y}.png']);
}

// 2. Abstimmung verlangt, aber Feuer-Cookie-Skript fehlt auf der Seite: Klick bleibt die Freigabe.
{
	const p = page({ provider: 'osm', display: 'interactive', consent: consentFor.osm }, null);
	assert.equal(p.log.tiles.length, 0);
	p.button.fire('click');
	assert.equal(p.log.tiles.length, 1);
}

// 3. OSM, Feuer-Cookie prüft noch: nichts laden, Knopf gesperrt.
{
	const cookie = { ready: false, vendors: {} };
	const p = page({ provider: 'osm', display: 'interactive', consent: consentFor.osm }, cookie);
	assert.equal(p.button.disabled, true);
	assert.equal(p.log.maps, 0);
	// Status da, keine Einwilligung: weiter nichts laden, Hinweis auf den Dienst.
	p.change({ ready: true });
	assert.equal(p.log.maps, 0);
	assert.equal(p.log.tiles.length, 0);
	assert.equal(p.panel.hidden, false, 'Hinweiskasten „Die Karte wurde nicht geladen“ sichtbar.');
	assert.equal(p.button.hidden, true, 'Normaler Ladeknopf ausgeblendet.');
	assert.equal(p.status.textContent, '', 'Keine doppelte Statuszeile.');
	assert.ok(p.log.allowCalls.every((r) => r.vendor === 'leaflet_osm'), 'OSM fragt den Dienst leaflet_osm ab.');
	// Klick: Freigabe nur dieses Dienstes über Feuer-Cookie, Karte erst nach dem Neuladen.
	p.accept.fire('click');
	assert.equal(p.accept.disabled, true);
	assert.match(p.status.textContent, /Zustimmung für OpenStreetMap wird gespeichert/);
	assert.equal(p.allow.clicks, 1, 'Feuer-Cookie-Knopf für leaflet_osm ausgelöst.');
	assert.equal(p.log.tiles.length, 0, 'Vor der gespeicherten Einwilligung keine Kacheln.');
	assert.equal(p.session.get('feuer-einsatz-map-open'), '/einsaetze/2026/test/');
	p.settings.fire('click');
	assert.equal(p.log.settingsOpened, 1);
}

// 4. OSM „Interaktive Karte nach Klick“ mit Einwilligung im Cookie-Banner: Karte lädt ohne zweiten Klick.
{
	const p = page({ provider: 'osm', display: 'interactive', consent: consentFor.osm }, { ready: true, vendors: { leaflet_osm: true } });
	assert.equal(p.log.maps, 1);
	assert.equal(p.log.tiles.length, 1);
	assert.equal(p.canvas.hidden, false);
	assert.equal(p.panel.hidden, true);
	assert.equal(p.button.hidden, false);
	// Widerruf ohne Neuladen: Karte wird entfernt.
	p.change({ vendors: { leaflet_osm: false } });
	assert.equal(p.log.removed, 1);
	assert.equal(p.canvas.hidden, true);
	assert.equal(p.panel.hidden, false);
}

// 5. „Kartenbild, interaktiv nach Klick“ mit Einwilligung: Bild bleibt, Karte erst per Klick, ohne Rückfrage.
{
	const p = page({ provider: 'osm', display: 'static_then_interactive', consent: consentFor.osm }, { ready: true, vendors: { leaflet_osm: true } });
	assert.equal(p.log.maps, 0);
	assert.equal(p.button.textContent, 'Interaktive Karte laden');
	p.button.fire('click');
	assert.equal(p.allow.clicks, 0);
	assert.equal(p.log.tiles.length, 1);
}

// 6. Nach „Karte erlauben und laden“ lädt Feuer-Cookie die Seite neu: die Karte öffnet sich dann einmal von selbst.
{
	const storage = new Map([['feuer-einsatz-map-open', '/einsaetze/2026/test/']]);
	const p = page({ provider: 'osm', display: 'static_then_interactive', consent: consentFor.osm }, { ready: true, vendors: { leaflet_osm: true } }, storage);
	assert.equal(p.log.tiles.length, 1);
	assert.equal(storage.has('feuer-einsatz-map-open'), false, 'Merker wird verbraucht.');
}

// 7. Einwilligung für OSM gilt nicht für Google Maps.
{
	const p = page({ provider: 'google', google_key: 'abcdefghijk', display: 'interactive', consent: consentFor.google }, { ready: true, vendors: { leaflet_osm: true } });
	assert.equal(p.log.scripts.length, 0, 'Google-Skript ohne Google-Einwilligung nicht geladen.');
	assert.ok(p.log.allowCalls.every((r) => r.vendor === 'google_maps'));
	assert.equal(p.panel.hidden, false);
	p.accept.fire('click');
	assert.equal(p.log.scripts.length, 0);
	assert.equal(p.allow.clicks, 1);
}

// 8. Google Maps mit Einwilligung: Skript von maps.googleapis.com wird geladen.
{
	const p = page({ provider: 'google', google_key: 'abcdefghijk', display: 'interactive', consent: consentFor.google }, { ready: true, vendors: { google_maps: true } });
	assert.equal(p.log.scripts.length, 1);
	assert.match(p.log.scripts[0], /^https:\/\/maps\.googleapis\.com\/maps\/api\/js\?key=abcdefghijk/);
	assert.equal(p.log.maps, 0, 'Leaflet wird für Google nicht benutzt.');
}

// 9. Google ohne Feuer-Cookie: erst nach Klick.
{
	const p = page({ provider: 'google', google_key: 'abcdefghijk', display: 'interactive' }, null);
	assert.equal(p.log.scripts.length, 0);
	p.button.fire('click');
	assert.equal(p.log.scripts.length, 1);
}

console.log('Kartenfreigabe über Feuer-Cookie: 9 Fälle bestanden.');
