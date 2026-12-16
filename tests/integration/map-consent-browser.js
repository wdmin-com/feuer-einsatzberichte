// Karte + Feuer-Cookie im echten Browser: welche externen Kartendienste vor und nach der Einwilligung angefragt werden.
// Nur auf einem Testsite mit aktivem Feuer-Cookie (ab 2.0.4) und einem veröffentlichten Einsatz mit Straßenkarte.
// Aufruf: URL=http://site/?feuer_einsatz=slug WP="wp --path=/pfad" node tests/integration/map-consent-browser.js
// Für Google Maps muss FEUER_EINSATZ_GOOGLE_MAPS_BROWSER_KEY in wp-config.php stehen (Testschlüssel genügt).
// Externe Anfragen werden abgefangen und abgebrochen, es geht nichts ins Internet.
const assert = require('node:assert/strict');
const { execSync } = require('node:child_process');
const { chromium } = require('playwright');

const URL = process.env.URL;
const WP = process.env.WP;
if (!URL || !WP) { console.error('URL und WP setzen.'); process.exit(2); }
const origin = new globalThis.URL(URL).origin;

function configure(display, provider) {
	execSync(`${WP} eval '$o = get_option("feuer_einsatz_public_settings", array()); $o = is_array($o) ? $o : array(); $o["map_display"] = "${display}"; $o["show_map"] = true; update_option("feuer_einsatz_public_settings", $o); update_option("feuer_einsatz_map_provider", "${provider}", false);'`, { stdio: 'inherit' });
}

const external = (list, host) => list.filter((u) => new globalThis.URL(u).hostname === host || new globalThis.URL(u).hostname.endsWith('.' + host));

async function visit(browser, steps) {
	const context = await browser.newContext();
	const requests = [];
	await context.route('**/*', (route) => {
		const url = route.request().url();
		if (url.startsWith(origin) || url.startsWith('data:')) return route.continue();
		requests.push(url);
		return route.abort();
	});
	const page = await context.newPage();
	await page.goto(URL, { waitUntil: 'load' });
	await settle(page);
	const result = await steps(page, requests);
	await context.close();
	return result;
}

async function settle(page) { await page.waitForLoadState('load'); await page.waitForTimeout(1500); }
async function decide(page, decision) {
	await Promise.all([page.waitForEvent('load'), page.click(`[data-feuer-cookie-banner] [data-feuer-cookie-decision="${decision}"]`)]);
	await settle(page);
}

(async () => {
	const browser = await chromium.launch();
	const results = [];
	const check = (ok, message) => { assert.ok(ok, message); results.push(message); console.log('ok - ' + message); };

	// 1. Nur Kartenbild: nie externe Kartendienste, auch nicht nach „Alle akzeptieren“.
	configure('static', 'osm');
	await visit(browser, async (page, requests) => {
		check(await page.locator('.feuer-einsatz-static-map svg').count() === 1, 'static: Kartenbild sichtbar');
		check(await page.locator('.feuer-einsatz-map-open').count() === 0, 'static: kein Knopf für interaktive Karte');
		await decide(page, 'accept_all');
		check(external(requests, 'openstreetmap.org').length === 0 && external(requests, 'googleapis.com').length === 0, 'static: keine Kartendienste angefragt');
	});

	for (const display of ['interactive', 'static_then_interactive']) {
		// 2. OpenStreetMap: keine Kacheln vor der Einwilligung; „Karte erlauben und laden“ gibt nur leaflet_osm frei.
		configure(display, 'osm');
		await visit(browser, async (page, requests) => {
			await decide(page, 'necessary');
			check(external(requests, 'openstreetmap.org').length === 0, `${display}/osm: „Nur notwendige“ → keine Kacheln`);
			check(await page.locator('.feuer-einsatz-map-consent').isVisible() && !(await page.locator('.feuer-einsatz-map-open').isVisible()), `${display}/osm: Hinweiskasten statt Ladeknopf`);
			check(/Die Karte wurde nicht geladen[\s\S]*OpenStreetMap Foundation[\s\S]*noch nicht zugestimmt/.test(await page.textContent('.feuer-einsatz-map-consent')), `${display}/osm: Hinweis erklärt Datenübermittlung an OpenStreetMap`);
			if (display === 'interactive') await page.locator('.feuer-einsatz-map').screenshot({ path: process.env.SHOT_DIR ? process.env.SHOT_DIR + '/karte-ohne-zustimmung-osm.png' : '/dev/null' });
			check(await page.locator('.feuer-einsatz-static-map svg').count() === (display === 'interactive' ? 0 : 1), `${display}/osm: Kartenbild nur bei „Kartenbild, interaktiv nach Klick“`);
			await Promise.all([page.waitForEvent('load'), page.click('.feuer-einsatz-map-consent-accept')]);
			await settle(page);
			check(external(requests, 'tile.openstreetmap.org').length > 0, `${display}/osm: nach Freigabe Kacheln geladen, Karte öffnet sich nach dem Neuladen`);
			check(await page.locator('.feuer-einsatz-map-canvas:not([hidden]) .leaflet-container, .feuer-einsatz-map-canvas.leaflet-container:not([hidden])').count() === 1, `${display}/osm: Leaflet-Karte sichtbar`);
			const consent = await page.evaluate(() => [window.FeuerCookieConsent.allows({ vendor: 'leaflet_osm' }), window.FeuerCookieConsent.allows({ vendor: 'google_maps' })]);
			check(consent[0] === true && consent[1] === false, `${display}/osm: in Feuer-Cookie ist nur OpenStreetMap freigegeben`);
		});
		// 3. OpenStreetMap, „Alle akzeptieren“ im Banner.
		await visit(browser, async (page, requests) => {
			check(external(requests, 'openstreetmap.org').length === 0, `${display}/osm: vor der Entscheidung keine Kacheln`);
			await decide(page, 'accept_all');
			const tiles = external(requests, 'tile.openstreetmap.org').length;
			if (display === 'interactive') {
				check(tiles > 0, 'interactive/osm: Banner-Einwilligung lädt die Karte ohne zweiten Klick');
			} else {
				check(tiles === 0, 'static_then_interactive/osm: Banner-Einwilligung zeigt weiter das Kartenbild');
				await page.click('.feuer-einsatz-map-open');
				await settle(page);
				check(external(requests, 'tile.openstreetmap.org').length > 0, 'static_then_interactive/osm: Klick lädt ohne Rückfrage');
			}
		});

		// 4. Google Maps: OSM-Einwilligung genügt nicht; Freigabe von google_maps lädt das Skript.
		configure(display, 'google');
		await visit(browser, async (page, requests) => {
			await decide(page, 'necessary');
			check(external(requests, 'googleapis.com').length === 0, `${display}/google: „Nur notwendige“ → kein Google`);
			check(/Google Maps[\s\S]*USA[\s\S]*noch nicht zugestimmt/.test(await page.textContent('.feuer-einsatz-map-consent')), `${display}/google: Hinweis nennt Google Maps und USA`);
			if (display === 'static_then_interactive') await page.locator('.feuer-einsatz-map').screenshot({ path: process.env.SHOT_DIR ? process.env.SHOT_DIR + '/karte-ohne-zustimmung-google.png' : '/dev/null' });
			const visible = await page.evaluate(() => !!document.querySelector('[data-feuer-cookie-vendor="google_maps"]'));
			check(visible, `${display}/google: Google Maps steht im Einwilligungsdialog von Feuer-Cookie`);
			await Promise.all([page.waitForEvent('load'), page.click('.feuer-einsatz-map-consent-accept')]);
			await settle(page);
			check(external(requests, 'maps.googleapis.com').length > 0 && external(requests, 'openstreetmap.org').length === 0, `${display}/google: nach Freigabe nur Google angefragt`);
		});
	}

	await browser.close();
	console.log(`Alle ${results.length} Prüfungen bestanden.`);
})().catch((error) => { console.error(error); process.exit(1); });
