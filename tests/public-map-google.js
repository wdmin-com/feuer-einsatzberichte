const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
let ready, click, addedScript = 0;
const seen = { points: [] };
const button = { addEventListener: (_, fn) => { click = fn; } };
const status = { textContent: '' };
const canvas = { hidden: true };
const config = { provider: 'google', google_key: 'abcdefghijk', mode: 'street', lines: [{ kind: 'road', points: [[53.5, 9.9], [53.6, 9.9]] }], station: null };
const container = { querySelector: (key) => ({ '.feuer-einsatz-map-open': button, '.feuer-einsatz-map-canvas': canvas, 'script[type="application/json"]': { textContent: JSON.stringify(config) }, '.feuer-einsatz-map-status': status })[key] };
class Bounds { extend(point) { seen.points.push(point); } union() {} }
class Map { fitBounds() {} getZoom() { return 16; } }
class Polyline { constructor(options) { seen.polyline = options; } }
const window = { setTimeout, clearTimeout, google: { maps: { Map, LatLngBounds: Bounds, Polyline, event: { addListenerOnce() {} } } } };
const document = { addEventListener: (_, fn) => { ready = fn; }, querySelectorAll: () => [container], createElement: () => ({}), head: { appendChild() { addedScript++; } } };
vm.runInNewContext(fs.readFileSync('assets/js/public-map.js', 'utf8'), { document, window, Promise, Number, Array, Math, String, Error, encodeURIComponent });
ready();
assert.equal(addedScript, 0, 'No provider should load before the user clicks.');
click();
setImmediate(() => {
	assert.equal(canvas.hidden, false);
	assert.equal(seen.points.length, 2);
	assert.equal(seen.polyline.path[0].lat, 53.5);
	assert.match(status.textContent, /ohne Einsatzmarker und Hausnummer/);
	window.gm_authFailure();
	assert.equal(canvas.hidden, true);
	assert.match(status.textContent, /Authentifizierung abgelehnt/);
	assert.equal(button.disabled, false);
	console.log('Google map uses public geometry and reports authentication errors.');
});
