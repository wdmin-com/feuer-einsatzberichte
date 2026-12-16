/* Feuer Einsatzberichte · Walter Färber · https://wdmin.com/ */
(function () {
    'use strict';

    function setStatus(container, message) {
        var status = container.querySelector('.feuer-einsatz-map-status');
        if (status) status.textContent = message;
    }

    var googleLoader;
    function loadGoogle(key) {
        if (window.google && window.google.maps && window.google.maps.Map) return Promise.resolve(window.google.maps);
        if (googleLoader) return googleLoader;
        googleLoader = new Promise(function (resolve, reject) {
            var script = document.createElement('script');
            var timeout = window.setTimeout(function () { reject(new Error('Zeitüberschreitung beim Laden von Google Maps.')); }, 20000);
            window.feuerEinsatzGoogleReady = function () { window.clearTimeout(timeout); resolve(window.google.maps); };
            script.async = true;
            script.onerror = function () { window.clearTimeout(timeout); reject(new Error('Das Google-Maps-Skript konnte nicht geladen werden.')); };
            script.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(key) + '&loading=async&callback=feuerEinsatzGoogleReady';
            document.head.appendChild(script);
        }).catch(function (error) { googleLoader = null; throw error; });
        return googleLoader;
    }

    function renderGoogle(container, canvas, button, config, state) {
        if (typeof config.google_key !== 'string' || !/^[A-Za-z0-9_-]{10,200}$/.test(config.google_key)) {
            setStatus(container, 'Der Google-Maps-Browserschlüssel fehlt oder ist ungültig. Prüfen Sie die Karteneinstellungen.');
            return;
        }
        button.disabled = true;
        state.loading = true;
        setStatus(container, 'Google Maps wird geladen.');
		var previousAuthFailure = window.gm_authFailure;
		window.gm_authFailure = function () {
			canvas.hidden = true; button.disabled = false; state.loading = false; state.handle = null;
			setStatus(container, 'Google Maps hat die Authentifizierung abgelehnt. Prüfen Sie den Browser-API-Schlüssel, seine Website- und API-Beschränkungen sowie die Google-Cloud-Abrechnung.');
			if (typeof previousAuthFailure === 'function') previousAuthFailure();
		};
        loadGoogle(config.google_key).then(function (maps) {
            if (!state.loading) return;
            canvas.hidden = false;
            var map = new maps.Map(canvas, { center: { lat: 0, lng: 0 }, zoom: 2, scrollwheel: false, streetViewControl: false });
            var bounds = new maps.LatLngBounds();
            var count = 0;
            config.lines.forEach(function (line) {
                if (!line || !Array.isArray(line.points)) return;
                var points = line.points.filter(function (p) { return Array.isArray(p) && p.length === 2 && Number.isFinite(p[0]) && Number.isFinite(p[1]) && Math.abs(p[0]) <= 90 && Math.abs(p[1]) <= 180; }).map(function (p) { return { lat: p[0], lng: p[1] }; });
                if (points.length < 2) return;
                new maps.Polyline({ map: map, path: points, strokeColor: line.kind === 'pedestrian' ? '#c47814' : '#c92532', strokeOpacity: 0.94, strokeWeight: line.kind === 'pedestrian' ? 5 : 8 });
                points.forEach(function (p) { bounds.extend(p); count++; });
            });
            if (config.mode === 'radius' && config.circle && Array.isArray(config.circle.center) && config.circle.center.length === 2 && Number.isFinite(config.circle.center[0]) && Number.isFinite(config.circle.center[1]) && Math.abs(config.circle.center[0]) <= 90 && Math.abs(config.circle.center[1]) <= 180 && Number.isInteger(config.circle.radius_meters) && config.circle.radius_meters >= 100 && config.circle.radius_meters <= 5000) {
                var circle = new maps.Circle({ map: map, center: { lat: config.circle.center[0], lng: config.circle.center[1] }, radius: config.circle.radius_meters, strokeColor: '#c92532', fillColor: '#c92532', fillOpacity: 0.14, clickable: false });
                bounds.union(circle.getBounds()); count++;
            }
            if (config.station && Array.isArray(config.station.center) && config.station.center.length === 2 && Number.isFinite(config.station.center[0]) && Number.isFinite(config.station.center[1]) && Math.abs(config.station.center[0]) <= 90 && Math.abs(config.station.center[1]) <= 180) {
                var point = { lat: config.station.center[0], lng: config.station.center[1] };
                new maps.Marker({ map: map, position: point, title: String(config.station.label || 'Feuerwehr') });
                bounds.extend(point); count++;
            }
            if (!count) throw new Error('Keine gültige öffentliche Geometrie vorhanden.');
            map.fitBounds(bounds, 30);
            maps.event.addListenerOnce(map, 'idle', function () { if (map.getZoom() > 17) map.setZoom(17); });
            state.loading = false;
            state.handle = { destroy: function () { canvas.textContent = ''; } };
            setStatus(container, config.mode === 'station' ? 'Die öffentliche Karte zeigt nur die Feuerwehr. Der Einsatzort bleibt verborgen.' : config.mode === 'radius' ? 'Die öffentliche Karte zeigt einen ungefähren Bereich ohne genauen Einsatzmarker.' : 'Die öffentliche Karte zeigt die Straße ohne Einsatzmarker und Hausnummer.');
        }).catch(function (error) {
            canvas.hidden = true; button.disabled = false; state.loading = false;
            setStatus(container, 'Google Maps konnte nicht geladen werden: ' + (error.message || String(error)));
        });
    }

    function renderOsm(container, canvas, button, config) {
        if (!window.L) {
            setStatus(container, 'Leaflet konnte nicht geladen werden. Laden Sie die Seite neu und versuchen Sie es erneut.');
            return null;
        }
        canvas.hidden = false;
        button.disabled = true;
        var map = null;
        try {
            map = window.L.map(canvas, { scrollWheelZoom: false, preferCanvas: true });
            var bounds = window.L.latLngBounds([]);
            config.lines.forEach(function (line) {
                if (!line || !Array.isArray(line.points) || line.points.length < 2) return;
                var points = line.points.filter(function (point) {
                    return Array.isArray(point) && point.length === 2 &&
                        Number.isFinite(point[0]) && Number.isFinite(point[1]) &&
                        Math.abs(point[0]) <= 90 && Math.abs(point[1]) <= 180;
                });
                if (points.length < 2) return;
                window.L.polyline(points, {
                    color: line.kind === 'pedestrian' ? '#c47814' : '#c92532',
                    weight: line.kind === 'pedestrian' ? 5 : 8,
                    opacity: 0.94,
                    dashArray: line.kind === 'pedestrian' ? '12 8' : null
                }).addTo(map);
                points.forEach(function (point) { bounds.extend(point); });
            });
            if (config.mode === 'radius' && config.circle && Array.isArray(config.circle.center) &&
                config.circle.center.length === 2 && Number.isFinite(config.circle.center[0]) &&
                Number.isFinite(config.circle.center[1]) && Number.isInteger(config.circle.radius_meters) &&
                config.circle.radius_meters >= 100 && config.circle.radius_meters <= 5000) {
                var circle = window.L.circle(config.circle.center, {
                    radius: config.circle.radius_meters,
                    color: '#c92532', weight: 3, fillColor: '#c92532', fillOpacity: 0.14,
                    interactive: false
                }).addTo(map);
                bounds.extend(circle.getBounds());
            }
            if (config.station && Array.isArray(config.station.center) && config.station.center.length === 2 &&
                Number.isFinite(config.station.center[0]) && Number.isFinite(config.station.center[1]) &&
                Math.abs(config.station.center[0]) <= 90 && Math.abs(config.station.center[1]) <= 180) {
                var stationPoint = config.station.center;
                var stationMarker = window.L.circleMarker(stationPoint, {
                    radius: 9, color: '#ffffff', weight: 3, fillColor: '#14609c', fillOpacity: 1
                }).addTo(map);
                var stationLabel = document.createElement('span');
                stationLabel.textContent = String(config.station.label || 'Feuerwehr');
                stationMarker.bindTooltip(stationLabel, { direction: 'top' });
                bounds.extend(stationPoint);
            }
            if (!bounds.isValid()) throw new Error('Keine gültigen Linienpunkte');
            map.fitBounds(bounds.pad(0.16), { maxZoom: 17 });
            var tiles = window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; OpenStreetMap contributors'
            });
            tiles.on('tileerror', function () {
                setStatus(container, 'Die OpenStreetMap-Kartenkacheln sind derzeit nicht vollständig verfügbar. Die hervorgehobene Straßenlinie bleibt sichtbar.');
            });
            tiles.addTo(map);
            setStatus(container, config.mode === 'station' ?
                'Die öffentliche Karte zeigt nur die Feuerwehr. Der Einsatzort bleibt verborgen.' :
                config.mode === 'radius' ?
                'Die öffentliche Karte zeigt einen ungefähren Bereich ohne genauen Einsatzmarker.' :
                'Die öffentliche Karte zeigt die Straße ohne Einsatzmarker und Hausnummer.');
            window.setTimeout(function () { map.invalidateSize(); }, 0);
            return { destroy: function () { map.remove(); } };
        } catch (error) {
            if (map) { try { map.remove(); } catch (ignore) { /* Karte war unvollständig. */ } }
            canvas.hidden = true;
            button.disabled = false;
            setStatus(container, 'Die Straßenkarte konnte nicht gezeichnet werden. Prüfen Sie die Geodaten oder laden Sie die Seite neu.');
            return null;
        }
    }

    var PENDING_KEY = 'feuer-einsatz-map-open';

    /* Feuer-Cookie: window.FeuerCookieConsent, nur wenn die Seite die Abstimmung verlangt. */
    function consentApi(config) {
        var api = window.FeuerCookieConsent;
        if (!config || !config.consent || typeof config.consent.service !== 'string') return null;
        return api && typeof api.allows === 'function' && typeof api.onChange === 'function' ? api : null;
    }

    function consentAllowed(api, config) {
        if (typeof api.isReady === 'function' && !api.isReady()) return false;
        return api.allows({ vendor: config.consent.service }) === true;
    }

    function pendingOpen(remove) {
        var path = window.location && window.location.pathname ? window.location.pathname : '/';
        try {
            if (window.sessionStorage.getItem(PENDING_KEY) !== path) return false;
            if (remove) window.sessionStorage.removeItem(PENDING_KEY);
            return true;
        } catch (error) { return false; }
    }

    function rememberOpen() {
        try { window.sessionStorage.setItem(PENDING_KEY, window.location && window.location.pathname ? window.location.pathname : '/'); } catch (error) { /* Ohne Speicher lädt die Karte nach dem Neuladen per Klick. */ }
    }

    function start(container) {
        var button = container.querySelector('.feuer-einsatz-map-open');
        var canvas = container.querySelector('.feuer-einsatz-map-canvas');
        var json = container.querySelector('script[type="application/json"]');
        if (!button || !canvas || !json) return;
        var allowButton = container.querySelector('.feuer-einsatz-map-consent-allow');
        var settingsButton = container.querySelector('.feuer-einsatz-map-consent-settings');
        var panel = container.querySelector('.feuer-einsatz-map-consent');
        var acceptButton = container.querySelector('.feuer-einsatz-map-consent-accept');
        var status = container.querySelector('.feuer-einsatz-map-status');
        var notice = status ? status.textContent : '';
        var openLabel = button.textContent;
        var state = { handle: null, loading: false };
        var config = null;
        try {
            config = JSON.parse(json.textContent);
            if (!config || !Array.isArray(config.lines) || (!config.lines.length && !config.circle && !config.station)) config = null;
        } catch (error) {
            config = null;
        }
        var api = consentApi(config);

        function load() {
            if (state.handle || state.loading) return;
            if (!config) {
                setStatus(container, 'Die öffentlichen Straßendaten sind ungültig. Die Karte kann nicht angezeigt werden.');
                return;
            }
            if (config.provider === 'google') { renderGoogle(container, canvas, button, config, state); return; }
            state.handle = renderOsm(container, canvas, button, config);
        }

        function unload() {
            if (state.handle) {
                try { state.handle.destroy(); } catch (error) { /* Die Karte wird trotzdem ausgeblendet. */ }
            }
            state.handle = null;
            state.loading = false;
            canvas.hidden = true;
            button.disabled = false;
        }

        function showPanel(visible) {
            if (!panel) return false;
            panel.hidden = !visible;
            button.hidden = visible;
            return true;
        }

        function applyConsent() {
            var ready = typeof api.isReady !== 'function' || api.isReady();
            var label = String(config.consent.label || 'Kartendienst');
            if (consentAllowed(api, config)) {
                showPanel(false);
                button.disabled = !!state.handle || state.loading;
                button.textContent = openLabel;
                if (!state.handle && !state.loading) {
                    setStatus(container, notice);
                    // Eine Einwilligung genügt: bei „Interaktive Karte nach Klick“ ersetzt sie den Klick.
                    if (pendingOpen(true) || config.display === 'interactive') load();
                }
                return;
            }
            unload();
            if (!ready) {
                showPanel(false);
                button.disabled = true;
                setStatus(container, 'Ihre Cookie-Einstellungen werden geprüft.');
                return;
            }
            button.disabled = false;
            if (acceptButton) acceptButton.disabled = false;
            if (showPanel(true)) {
                // Der Hinweiskasten erklärt alles; die Statuszeile bleibt leer, damit nichts doppelt steht.
                setStatus(container, '');
                return;
            }
            // Ältere zwischengespeicherte Seite ohne Hinweiskasten.
            button.textContent = 'Karte erlauben und laden';
            setStatus(container, 'Die Karte wurde nicht geladen: Sie haben der Datenübermittlung an ' + label + ' in den Cookie-Einstellungen noch nicht zugestimmt.');
        }

        function requestConsent() {
            rememberOpen();
            // Feuer-Cookie speichert die Freigabe und lädt die Seite neu; danach öffnet sich die Karte.
            if (allowButton && allowButton.getAttribute('data-feuer-cookie-allow-service') === config.consent.service) {
                button.disabled = true;
                if (acceptButton) acceptButton.disabled = true;
                setStatus(container, 'Ihre Zustimmung für ' + String(config.consent.label || 'den Kartendienst') + ' wird gespeichert. Die Karte lädt gleich.');
                allowButton.click();
            } else if (typeof api.openSettings !== 'function' || !api.openSettings()) {
                setStatus(container, 'Die Cookie-Einstellungen konnten nicht geöffnet werden. Laden Sie die Seite neu und versuchen Sie es erneut.');
            }
        }

        button.addEventListener('click', function () {
            if (!api) { load(); return; }
            if (consentAllowed(api, config)) { load(); return; }
            requestConsent();
        });
        if (acceptButton) {
            acceptButton.addEventListener('click', function () {
                if (api) requestConsent();
            });
        }
        if (settingsButton) {
            settingsButton.addEventListener('click', function () {
                if (api && typeof api.openSettings === 'function') api.openSettings();
            });
        }
        if (api) {
            api.onChange(applyConsent);
            applyConsent();
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.feuer-einsatz-map').forEach(start);
    });
}());
