(function () {
    'use strict';

    function getStrings() {
        if (window.feu_einsatz_public && window.feu_einsatz_public.strings) {
            return window.feu_einsatz_public.strings;
        }

        return {
            mapUnavailable: 'Kartenansicht nicht verfügbar.',
            mapUnavailableHint: 'Für diesen Einsatz sind noch keine ausreichenden Kartendaten gespeichert.',
            pedestrianPartLabel: 'Fußgängerbereich',
            streetFallback: 'Straße',
            radiusLabel: 'Einsatzort',
            incidentLocationLabel: 'Einsatzort',
            mapConsentTitle: 'Datenschutz-Hinweis',
            mapConsentText: 'Beim Laden der Live-Karte werden externe Kartendaten von OpenStreetMap nachgeladen.',
            mapConsentAllow: 'Live-Karte laden',
            mapConsentDecline: 'Nicht laden',
            mapPrivacyRejected: 'Karte nicht geladen',
            mapPrivacyRejectedHint: 'Sie haben das Nachladen externer Kartendaten abgelehnt.'
        };
    }

    function normalizeNumber(value) {
        if (value === null || value === undefined || value === '') {
            return null;
        }

        var normalized = String(value).replace(',', '.');
        var parsed = parseFloat(normalized);

        return Number.isFinite(parsed) ? parsed : null;
    }

    function normalizePoint(point) {
        var lat = null;
        var lng = null;

        if (Array.isArray(point) && point.length >= 2) {
            lat = normalizeNumber(point[0]);
            lng = normalizeNumber(point[1]);
        } else if (point && typeof point === 'object') {
            // The PHP map cache intentionally stores named values. Accept
            // those alongside compact coordinate pairs so a valid cached
            // street is not discarded by the public Leaflet renderer.
            lat = normalizeNumber(
                point.lat !== undefined ? point.lat : point.latitude
            );
            lng = normalizeNumber(
                point.lng !== undefined
                    ? point.lng
                    : (point.lon !== undefined ? point.lon : point.longitude)
            );
        }

        if (lat === null || lng === null) {
            return null;
        }

        return [lat, lng];
    }

    function isPedestrianHighway(highway) {
        return [
            'pedestrian',
            'footway',
            'path',
            'steps',
            'corridor',
            'cycleway',
            'track'
        ].indexOf(String(highway || '').toLowerCase()) !== -1;
    }

    function isCoordinatePair(value) {
        return Array.isArray(value)
            && value.length >= 2
            && !Array.isArray(value[0])
            && !Array.isArray(value[1])
            && (typeof value[0] !== 'object')
            && (typeof value[1] !== 'object')
            && normalizeNumber(value[0]) !== null
            && normalizeNumber(value[1]) !== null;
    }

    function normalizeGeoJsonPoints(coordinates) {
        return (Array.isArray(coordinates) ? coordinates : []).map(function (coordinate) {
            if (!isCoordinatePair(coordinate)) {
                return null;
            }

            // GeoJSON uses longitude, latitude while Leaflet expects latitude, longitude.
            return normalizePoint([coordinate[1], coordinate[0]]);
        }).filter(Boolean);
    }

    function getSegmentKind(segment, fallbackKind) {
        var kind = fallbackKind || 'road';

        if (segment && typeof segment === 'object'
            && (String(segment.kind || '').toLowerCase() === 'pedestrian' || isPedestrianHighway(segment.highway))) {
            kind = 'pedestrian';
        }

        return kind;
    }

    function normalizeGeoJsonGeometry(geometry, fallbackKind) {
        if (!geometry || typeof geometry !== 'object') {
            return [];
        }

        if (geometry.type === 'Feature') {
            return normalizeGeoJsonGeometry(geometry.geometry, getSegmentKind(geometry.properties, fallbackKind));
        }

        if (geometry.type === 'FeatureCollection') {
            return (Array.isArray(geometry.features) ? geometry.features : []).reduce(function (segments, feature) {
                return segments.concat(normalizeGeoJsonGeometry(feature, fallbackKind));
            }, []);
        }

        if (geometry.type === 'GeometryCollection') {
            return (Array.isArray(geometry.geometries) ? geometry.geometries : []).reduce(function (segments, item) {
                return segments.concat(normalizeGeoJsonGeometry(item, fallbackKind));
            }, []);
        }

        var kind = getSegmentKind(geometry, fallbackKind);
        var coordinates = geometry.coordinates;
        var lines = [];

        if (geometry.type === 'LineString') {
            lines = [coordinates];
        } else if (geometry.type === 'MultiLineString') {
            lines = coordinates;
        } else if (geometry.type === 'Polygon') {
            // This keeps route data visible if an older cache contains an outer polygon ring.
            lines = Array.isArray(coordinates) && coordinates.length ? [coordinates[0]] : [];
        } else if (geometry.type === 'MultiPolygon') {
            lines = (Array.isArray(coordinates) ? coordinates : []).map(function (polygon) {
                return Array.isArray(polygon) && polygon.length ? polygon[0] : [];
            });
        } else {
            return [];
        }

        return (Array.isArray(lines) ? lines : []).map(function (line) {
            var points = normalizeGeoJsonPoints(line);

            return points.length >= 2 ? { points: points, kind: kind } : null;
        }).filter(Boolean);
    }

    function normalizeGeometry(geometry) {
        // Saved reports can contain legacy segment arrays or cached GeoJSON payloads.
        if (geometry && typeof geometry === 'object' && !Array.isArray(geometry)) {
            if (geometry.type) {
                return normalizeGeoJsonGeometry(geometry);
            }

            if (geometry.geometry) {
                return normalizeGeometry(geometry.geometry);
            }
        }

        var source = Array.isArray(geometry) ? geometry : [];

        // A raw coordinate line is a compact representation of a single route segment.
        if (source.length && isCoordinatePair(source[0])) {
            source = [source];
        }

        return source.reduce(function (segments, segment) {
            var pointsSource = segment;
            var kind = 'road';

            if (segment && typeof segment === 'object' && !Array.isArray(segment)) {
                if (segment.type) {
                    return segments.concat(normalizeGeoJsonGeometry(segment));
                }

                pointsSource = Array.isArray(segment.points) ? segment.points : [];
                kind = getSegmentKind(segment, kind);
            }

            var points = (Array.isArray(pointsSource) ? pointsSource : []).map(normalizePoint).filter(Boolean);

            if (points.length < 2) {
                return segments;
            }

            segments.push({
                points: points,
                kind: kind
            });

            return segments;
        }, []);
    }

    function normalizeCenter(center) {
        if (!Array.isArray(center) || center.length < 2) {
            return null;
        }

        var lat = normalizeNumber(center[0]);
        var lng = normalizeNumber(center[1]);

        if (lat === null || lng === null) {
            return null;
        }

        return [lat, lng];
    }

    function normalizeStation(station) {
        if (!station || typeof station !== 'object') {
            return null;
        }

        var lat = normalizeNumber(station.latitude);
        var lng = normalizeNumber(station.longitude);

        if (lat === null || lng === null) {
            return null;
        }

        return {
            label: String(station.label || 'Feuerwehrhaus').trim() || 'Feuerwehrhaus',
            address: String(station.address || '').trim(),
            logoUrl: String(station.logo_url || '').trim(),
            logoSize: Math.max(20, Math.min(96, parseInt(station.logo_size || '40', 10) || 40)),
            point: [lat, lng]
        };
    }

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function getStreetLabel(config, strings) {
        var street = config && typeof config.street === 'string' ? config.street.trim() : '';

        return street || strings.streetFallback;
    }

    function normalizeAreaGeometry(value) {
        var source = Array.isArray(value) ? value : [];

        return source.map(function (point) {
            var lat = normalizeNumber(point && (point.lat !== undefined ? point.lat : point[0]));
            var lng = normalizeNumber(point && (point.lng !== undefined ? point.lng : point[1]));

            return lat !== null && lng !== null ? [lat, lng] : null;
        }).filter(Boolean);
    }

    // Work in screen pixels: a geographic offset cannot account for label width.
    function chooseMapLabelPosition(lines, viewport, box, origin, obstacles) {
        var margin = 12;
        var candidates = [];
        var halfWidth = box.width / 2;
        var halfHeight = box.height / 2;
        function add(x, y) {
            candidates.push({x: Math.max(margin + halfWidth, Math.min(viewport.x - margin - halfWidth, x)), y: Math.max(margin + halfHeight, Math.min(viewport.y - margin - halfHeight, y))});
        }
        [[0, -1], [0, 1], [-1, 0], [1, 0], [-1, -1], [1, -1], [-1, 1], [1, 1]].forEach(function (d) {
            add(origin.x + d[0] * (halfWidth + 24), origin.y + d[1] * (halfHeight + 24));
        });
        for (var y = margin + halfHeight; y <= viewport.y - margin - halfHeight; y += 32) {
            for (var x = margin + halfWidth; x <= viewport.x - margin - halfWidth; x += 40) { add(x, y); }
        }
        function intersects(a, b, rect) {
            var start = 0, end = 1;
            for (var axis of ['x', 'y']) {
                var delta = b[axis] - a[axis];
                var lo = axis === 'x' ? rect.left : rect.top;
                var hi = axis === 'x' ? rect.right : rect.bottom;
                if (Math.abs(delta) < 0.00001) { if (a[axis] < lo || a[axis] > hi) { return false; } }
                else {
                    var t1 = (lo - a[axis]) / delta, t2 = (hi - a[axis]) / delta;
                    start = Math.max(start, Math.min(t1, t2)); end = Math.min(end, Math.max(t1, t2));
                    if (start > end) { return false; }
                }
            }
            return true;
        }
        var best = {x: origin.x, y: origin.y, hits: Infinity, score: Infinity};
        candidates.forEach(function (p) {
            var r = {left: p.x - halfWidth - 10, right: p.x + halfWidth + 10, top: p.y - halfHeight - 10, bottom: p.y + halfHeight + 10};
            var hits = 0;
            lines.forEach(function (line) { for (var i = 1; i < line.length; i++) { if (intersects(line[i - 1], line[i], r)) { hits++; } } });
            (obstacles || []).forEach(function (o) { if (r.left < o.right && r.right > o.left && r.top < o.bottom && r.bottom > o.top) { hits++; } });
            var score = hits * 100000000 + Math.pow(p.x - origin.x, 2) + Math.pow(p.y - origin.y, 2);
            if (score < best.score) { best = {x: p.x, y: p.y, hits: hits, score: score}; }
        });
        return best;
    }

    function createStreetLayers(map, geometry, config) {
        var strings = getStrings();
        var streetLabel = getStreetLabel(config, strings);
        var bounds = window.L.latLngBounds([]);
        var highlightLatitude = normalizeNumber(config && config.latitude);
        var highlightLongitude = normalizeNumber(config && config.longitude);
        var highlightColor = (config && config.highlight_color) || '#d92d20';
        var areaGeometry = normalizeAreaGeometry(config && config.area_geometry);
        var isRadiusOnly = config && config.highlight_mode === 'radius';
        var orderedGeometry = (isRadiusOnly ? [] : geometry.slice()).sort(function (left, right) {
            if (left.kind === right.kind) {
                return 0;
            }

            return left.kind === 'road' ? -1 : 1;
        });

        // Draw the radius first. A malformed historic street segment must not
        // prevent the clearly defined radius around the incident coordinate
        // from appearing. This is also the useful fallback for coordinate-only
        // reports where no street line exists at all.
        if (isRadiusOnly && highlightLatitude !== null && highlightLongitude !== null) {
            var radius = Math.max(20, Math.min(5000, parseInt(config.highlight_radius_meters, 10) || 100));
            var circle = window.L.circle([highlightLatitude, highlightLongitude], {
                radius: radius,
                color: highlightColor,
                weight: 3,
                opacity: 0.92,
                fillColor: highlightColor,
                fillOpacity: 0.18,
                interactive: false
            }).addTo(map);
            bounds.extend(circle.getBounds());
        }

        orderedGeometry.forEach(function (segment) {
            bounds.extend(window.L.latLngBounds(segment.points));
        });

        var strokeWidth = Math.max(3, Math.min(18, parseInt(config && config.stroke_width, 10) || 8));
        var pedestrianStrokeWidth = Math.max(2, strokeWidth - 3);
        var roadGlowWidth = strokeWidth + 6;
        var pedestrianGlowWidth = pedestrianStrokeWidth + 3;

        var roadSegments = orderedGeometry.filter(function (s) { return s.kind === 'road'; });
        var pedestrianSegments = orderedGeometry.filter(function (s) { return s.kind === 'pedestrian'; });
        var roadPoints = roadSegments.map(function (s) { return s.points; });
        var pedestrianPoints = pedestrianSegments.map(function (s) { return s.points; });

        if (areaGeometry.length >= 3) {
            window.L.polygon(areaGeometry, {
                color: highlightColor,
                weight: 3,
                opacity: 0.94,
                fillColor: highlightColor,
                fillOpacity: 0.16,
                lineJoin: 'round',
                interactive: false
            }).addTo(map);
            bounds.extend(window.L.latLngBounds(areaGeometry));
        }

        // Glow — один мультиполилайн на каждый тип, без стыков
        if (roadPoints.length) {
            window.L.polyline(roadPoints, {
                color: '#ffffff',
                weight: roadGlowWidth,
                opacity: 0.72,
                lineCap: 'round',
                lineJoin: 'round',
                smoothFactor: 0,
                interactive: false
            }).addTo(map);
        }
        if (pedestrianPoints.length) {
            window.L.polyline(pedestrianPoints, {
                color: '#ffffff',
                weight: pedestrianGlowWidth,
                opacity: 0.72,
                lineCap: 'round',
                lineJoin: 'round',
                smoothFactor: 0,
                interactive: false,
                dashArray: '18 12'
            }).addTo(map);
        }

        // Highlight — посегментно для тултипов
        var labelStyle = (config && config.label_style) || 'bubble';
        var labelTextColor = (config && config.label_text_color) || '#ffffff';
        orderedGeometry.forEach(function (segment) {
            var labelText = config.incident_label || strings.incidentLocationLabel || 'Einsatzort';
            var tooltipContent;
            if (labelStyle === 'plain') {
                tooltipContent = '<span class="feu-einsatz-map-label feu-einsatz-map-label--plain">' + escapeHtml(labelText) + '</span>';
            } else if (labelStyle === 'badge') {
                tooltipContent = '<span class="feu-einsatz-map-label feu-einsatz-map-label--badge" style="background:' + escapeHtml(highlightColor) + ';color:' + escapeHtml(labelTextColor) + '">' + escapeHtml(labelText) + '</span>';
            } else {
                tooltipContent = '<span class="feu-einsatz-map-label feu-einsatz-map-label--bubble" style="background:' + escapeHtml(highlightColor) + ';color:' + escapeHtml(labelTextColor) + '">' + escapeHtml(labelText) + '</span>';
            }
            var line = window.L.polyline(segment.points, {
                color: segment.kind === 'pedestrian' ? '#d97706' : highlightColor,
                weight: segment.kind === 'pedestrian' ? pedestrianStrokeWidth : strokeWidth,
                opacity: 0.95,
                lineCap: 'round',
                lineJoin: 'round',
                smoothFactor: 0,
                interactive: true,
                dashArray: segment.kind === 'pedestrian' ? '18 12' : null
            });

            line.bindTooltip(tooltipContent, {
                sticky: true,
                direction: 'top',
                opacity: 1,
                className: 'feu-einsatz-map-label-tooltip'
            });
            line.addTo(map);
        });

        if (bounds.isValid()) {
            // A label belongs to the visible shape, independently of the private
            // incident marker. This centre is derived before adding the station.
            var showIncidentMarker = config.show_marker !== false && !isRadiusOnly && highlightLatitude !== null && highlightLongitude !== null;
            var incidentPoint = showIncidentMarker ? [highlightLatitude, highlightLongitude] : bounds.getCenter();
            var permanentLabelText = config.incident_label || strings.incidentLocationLabel || 'Einsatzort';
            var permanentLabelContent;
            if (labelStyle === 'plain') {
                permanentLabelContent = '<span class="feu-einsatz-map-label feu-einsatz-map-label--plain">' + escapeHtml(permanentLabelText) + '</span>';
            } else if (labelStyle === 'badge') {
                permanentLabelContent = '<span class="feu-einsatz-map-label feu-einsatz-map-label--badge" style="background:' + escapeHtml(highlightColor) + ';color:' + escapeHtml(labelTextColor) + '">' + escapeHtml(permanentLabelText) + '</span>';
            } else {
                permanentLabelContent = '<span class="feu-einsatz-map-label feu-einsatz-map-label--bubble" style="background:' + escapeHtml(highlightColor) + ';color:' + escapeHtml(labelTextColor) + '">' + escapeHtml(permanentLabelText) + '</span>';
            }
            if (showIncidentMarker) {
                window.L.circleMarker(incidentPoint, {
                radius: 8,
                color: '#ffffff',
                weight: 3,
                fillColor: highlightColor,
                fillOpacity: 1,
                interactive: false
                }).addTo(map);
            }
            var areaLabelMarker = window.L.marker(incidentPoint, {
                icon: window.L.divIcon({ className: '', html: '', iconSize: [0, 0], iconAnchor: [0, 0] }),
                interactive: false,
                keyboard: false
            }).bindTooltip(permanentLabelContent, {
                permanent: true,
                direction: 'center',
                offset: [0, 0],
                opacity: 1,
                className: 'feu-einsatz-map-label-tooltip'
            }).addTo(map);
            function placeAreaLabel() {
                var tooltip = areaLabelMarker.getTooltip();
                var element = tooltip && tooltip.getElement();
                var label = element && element.querySelector('.feu-einsatz-map-label');
                if (!label) { return; }
                var size = map.getSize();
                // Leaflet's absolutely positioned tooltip can shrink to the
                // zero-sized marker. Measure natural text before wrapping.
                label.style.width = 'max-content';
                label.style.maxWidth = 'none';
                label.style.whiteSpace = 'nowrap';
                var naturalWidth = label.getBoundingClientRect().width;
                label.style.width = Math.max(60, Math.min(naturalWidth, 320, size.x - 40)) + 'px';
                label.style.whiteSpace = 'normal';
                label.style.overflowWrap = 'anywhere';
                label.style.boxSizing = 'border-box';
                var lines = orderedGeometry.map(function (line) { return line.points.map(function (point) { return map.latLngToContainerPoint(point); }); });
                if (areaGeometry.length) { lines.push(areaGeometry.concat([areaGeometry[0]]).map(function (point) { return map.latLngToContainerPoint(point); })); }
                var obstacles = [];
                var containerRect = map.getContainer().getBoundingClientRect();
                map.getContainer().querySelectorAll('.leaflet-control').forEach(function (control) {
                    var r = control.getBoundingClientRect();
                    obstacles.push({left: r.left - containerRect.left, right: r.right - containerRect.left, top: r.top - containerRect.top, bottom: r.bottom - containerRect.top});
                });
                if (isRadiusOnly) {
                    var ne = map.latLngToContainerPoint(bounds.getNorthEast()), sw = map.latLngToContainerPoint(bounds.getSouthWest());
                    obstacles.push({left: sw.x, right: ne.x, top: ne.y, bottom: sw.y});
                }
                var origin = map.latLngToContainerPoint(incidentPoint);
                var result = chooseMapLabelPosition(lines, size, label.getBoundingClientRect(), origin, obstacles);
                if (result.hits > 0) {
                    // On a narrow map a long horizontal caption cannot fit next
                    // to a vertical street. Wrap it into a narrower rectangle.
                    label.style.width = Math.max(60, size.x / 2 - 40) + 'px';
                    result = chooseMapLabelPosition(lines, size, label.getBoundingClientRect(), origin, obstacles);
                }
                areaLabelMarker.setLatLng(map.containerPointToLatLng([result.x, result.y]));
            }
            if (typeof map.on === 'function' && typeof areaLabelMarker.getTooltip === 'function') {
                map.on('moveend zoomend resize', placeAreaLabel);
                placeAreaLabel();
            }
            bounds.extend(incidentPoint);
        }

        return bounds;
    }

    function addStationLayer(map, config, bounds) {
        var station = normalizeStation(config && config.station);
        var marker;
        var baseIconSize;

        if (!station) {
            return;
        }

        baseIconSize = Math.max(34, Math.min(82, station.logoSize + 18));

        function buildIconHtml(size) {
            return station.logoUrl
                ? '<div class="feu-einsatz-area-station-icon-shell"><div class="feu-einsatz-area-station-icon" style="width:' + size + 'px;height:' + size + 'px;"><img src="' + escapeHtml(station.logoUrl) + '" alt="" /></div></div>'
                : '<div class="feu-einsatz-area-station-icon-shell"><div class="feu-einsatz-area-station-icon" style="width:' + size + 'px;height:' + size + 'px;"><span>FF</span></div></div>';
        }

        function getScaledSize(zoom) {
            if (zoom >= 15) { return baseIconSize; }
            if (zoom >= 13) { return Math.round(baseIconSize * 0.7); }
            if (zoom >= 11) { return Math.round(baseIconSize * 0.5); }
            return Math.round(baseIconSize * 0.35);
        }

        function updateMarkerIcon(zoom) {
            var size = getScaledSize(zoom);
            marker.setIcon(window.L.divIcon({
                className: 'feu-einsatz-area-station-icon-shell',
                html: buildIconHtml(size),
                iconSize: null,
                iconAnchor: [Math.round(size / 2), Math.round(size / 2)]
            }));
        }

        var initialSize = getScaledSize(map.getZoom());
        marker = window.L.marker(station.point, {
            icon: window.L.divIcon({
                className: 'feu-einsatz-area-station-icon-shell',
                html: buildIconHtml(initialSize),
                iconSize: null,
                iconAnchor: [Math.round(initialSize / 2), Math.round(initialSize / 2)]
            }),
            interactive: false
        }).addTo(map);

        marker.bindTooltip(station.label, {
            permanent: true,
            direction: 'right',
            offset: [16, 0],
            className: 'feu-einsatz-area-station-tooltip',
            opacity: 0.96
        });

        map.on('zoomend', function () {
            var zoom = map.getZoom();
            updateMarkerIcon(zoom);
            var tooltip = marker.getTooltip();
            if (tooltip) {
                if (zoom < 11) {
                    marker.closeTooltip();
                } else {
                    marker.openTooltip();
                }
            }
        });
    }

    function showReady(runtime) {
        var fallback = runtime.querySelector('.feu-einsatz-map-runtime-fallback');
        var retryButton = runtime.querySelector('[data-feu-map-action="activate"]');

        runtime.classList.add('is-ready');
        runtime.classList.remove('has-error');

        // Do not rely solely on a stylesheet to remove the fallback. Cached
        // stylesheets or a theme rule must never leave the unavailable-message
        // over an already initialized Leaflet map.
        if (fallback) {
            fallback.hidden = true;
        }
        if (retryButton) {
            retryButton.hidden = true;
        }
    }

    function showFallback(runtime, coordinates) {
        var strings = getStrings();
        runtime.classList.add('has-error');
        runtime.classList.remove('is-ready');

        var fallback = runtime.querySelector('.feu-einsatz-map-runtime-fallback');
        var placeholderCoordinates = fallback ? fallback.querySelector('.feu-einsatz-map-placeholder-coordinates') : null;

        if (!fallback) {
            return;
        }

        fallback.hidden = false;

        var cachedPreview = fallback.querySelector('.feu-einsatz-map-static-preview');
        if (cachedPreview) {
            var loadError = fallback.querySelector('[data-feu-map-load-error]');
            var retryButton = fallback.querySelector('[data-feu-map-action="activate"]');
            if (loadError) {
                loadError.hidden = false;
            }
            if (retryButton) {
                retryButton.hidden = false;
            }
            return;
        }

        if (placeholderCoordinates && Array.isArray(coordinates) && coordinates.length >= 2) {
            placeholderCoordinates.textContent = coordinates[0].toFixed(6) + ', ' + coordinates[1].toFixed(6);
        }

        var placeholder = fallback.querySelector('.feu-einsatz-map-placeholder');

        if (!placeholder) {
            fallback.innerHTML = '<div class="feu-einsatz-map-placeholder"><strong>' + escapeHtml(strings.mapUnavailable) + '</strong><p>' + escapeHtml(strings.mapUnavailableHint) + '</p></div>';
        }
    }

    function showDeclinedState(runtime) {
        var strings = getStrings();
        var privacyMode = String(runtime.getAttribute('data-map-privacy-mode') || 'always');
        var fallback = runtime.querySelector('.feu-einsatz-map-runtime-fallback');
        var consentBox = runtime.querySelector('[data-feu-map-consent]');
        var previewBox = runtime.querySelector('[data-feu-map-preview]');
        var rejectedBox = runtime.querySelector('[data-feu-map-rejected]');

        runtime.classList.add('has-error');
        runtime.classList.remove('is-ready');

        if (!fallback) {
            return;
        }

        fallback.hidden = false;

        if (consentBox) {
            consentBox.hidden = true;
        }

        if (privacyMode === 'consent_image' && previewBox) {
            previewBox.hidden = false;

            if (rejectedBox) {
                rejectedBox.hidden = true;
            }

            return;
        }

        if (previewBox) {
            previewBox.hidden = true;
        }

        if (rejectedBox) {
            rejectedBox.hidden = false;
            return;
        }

        fallback.innerHTML = '<div class="feu-einsatz-map-placeholder"><strong>' + escapeHtml(strings.mapPrivacyRejected) + '</strong><p>' + escapeHtml(strings.mapPrivacyRejectedHint) + '</p></div>';
    }

    function destroyMap(runtime) {
        var map = runtime._feuLeafletMap;

        if (map && typeof map.remove === 'function') {
            try {
                map.remove();
            } catch (error) {
                // Consent withdrawal must remain fail-closed even if Leaflet cleanup fails.
            }
        }

        runtime._feuLeafletMap = null;
        runtime._feuLeafletTileLayer = null;

        var canvas = runtime.querySelector('.feu-einsatz-live-map');
        if (canvas) {
            canvas.innerHTML = '';
            if (canvas._leaflet_id) {
                delete canvas._leaflet_id;
            }
        }
    }

    function showCookieConsentState(runtime) {
        destroyMap(runtime);
        runtime.setAttribute('data-map-enabled', '0');
        runtime.classList.remove('is-ready', 'has-error');

        var fallback = runtime.querySelector('.feu-einsatz-map-runtime-fallback');
        var consentBox = runtime.querySelector('[data-feu-map-cookie-consent]');

        if (fallback) {
            fallback.hidden = false;
        }
        if (consentBox) {
            consentBox.hidden = false;
        }
    }

    function hasRuntimeMapConsent(runtime) {
        if (runtime.getAttribute('data-map-consent-required') !== '1') {
            return true;
        }

        return !!(
            window.FEUEinsatzMapConsent
            && window.FEUEinsatzMapConsent.allows() === true
        );
    }

    function renderMap(runtime) {
        if (!window.L) {
            showFallback(runtime, null);
            return;
        }

        var canvas = runtime.querySelector('.feu-einsatz-live-map');
        var configElement = runtime.querySelector('.feu-einsatz-map-config');

        if (!canvas || !configElement) {
            showFallback(runtime, null);
            return;
        }

        // Some themes restore a page from the browser cache and invoke the
        // initializer again. Leaflet throws when the same container is reused;
        // the original map is still valid, so retain it instead of replacing it
        // with the generic unavailable fallback.
        if (canvas._leaflet_id) {
            showReady(runtime);
            return;
        }

        var config = {};

        try {
            config = JSON.parse(configElement.textContent || '{}');
        } catch (error) {
            showFallback(runtime, null);
            return;
        }

        var geometry = normalizeGeometry(config.geometry);
        var areaGeometry = normalizeAreaGeometry(config.area_geometry);
        var center = normalizeCenter(config.center);
        var latitude = normalizeNumber(config.latitude);
        var longitude = normalizeNumber(config.longitude);
        var zoom = Math.max(10, Math.min(18, parseInt(config.zoom, 10) || 16));

        if (latitude !== null && longitude !== null) {
            center = [latitude, longitude];
        }

        if (!center && areaGeometry.length) {
            center = areaGeometry[0];
        }

        if (!geometry.length && !areaGeometry.length && !center) {
            showFallback(runtime, null);
            return;
        }

        var map = window.L.map(canvas, {
            zoomControl: true,
            scrollWheelZoom: false,
            preferCanvas: true
        });
        runtime._feuLeafletMap = map;

        var loadBar     = runtime.querySelector('.feu-einsatz-map-load-bar');
        var loadBarFill = loadBar ? loadBar.querySelector('.feu-einsatz-map-load-bar-fill') : null;
        var tileTotal   = 0;
        var tileLoaded  = 0;

        var tileLayer = window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap contributors'
        });
        runtime._feuLeafletTileLayer = tileLayer;
        var tileSucceeded = false;
        var tileSettled = false;
        var tileTimeout = null;
        var completeTileLoad;
        var tileReadyPromise = new Promise(function (resolve) { completeTileLoad = resolve; });

        function finishTileLoad() {
            if (tileSettled) {
                return;
            }
            tileSettled = true;
            window.clearTimeout(tileTimeout);
            if (!hasRuntimeMapConsent(runtime)) {
                try {
                    map.remove();
                } catch (error) {
                    // The consent state is authoritative even if cleanup fails.
                }
                runtime._feuLeafletMap = null;
                runtime._feuLeafletTileLayer = null;
                showCookieConsentState(runtime);
                completeTileLoad();
                return;
            }
            if (tileSucceeded) {
                showReady(runtime);
                window.setTimeout(function () { map.invalidateSize(); }, 0);
                completeTileLoad();
                return;
            }
            try {
                map.remove();
            } catch (error) {
                // A failed Leaflet cleanup must not keep the retry button locked.
            }
            runtime._feuLeafletMap = null;
            runtime._feuLeafletTileLayer = null;
            showFallback(runtime, null);
            completeTileLoad();
        }

        tileLayer.on('tileload', function () {
            tileSucceeded = true;
        });
        tileLayer.on('load', finishTileLoad);

        if (loadBar) {
            tileLayer.on('tileloadstart', function () {
                tileTotal++;
                if (tileTotal === 1 && loadBar) {
                    if (loadBarFill) { loadBarFill.style.width = '15%'; }
                    loadBar.classList.add('is-tracking');
                }
            });
            tileLayer.on('tileload tileerror', function () {
                tileLoaded++;
                if (tileTotal > 0 && loadBarFill) {
                    var pct = Math.min(95, Math.round(tileLoaded / tileTotal * 100));
                    loadBarFill.style.width = pct + '%';
                    loadBar.setAttribute('aria-valuenow', pct);
                }
            });
            tileLayer.on('load', function () {
                if (loadBarFill) { loadBarFill.style.width = '100%'; }
                loadBar.setAttribute('aria-valuenow', 100);
                window.setTimeout(function () { loadBar.classList.add('is-done'); }, 500);
            });
        }

        // Establish the view before requesting tiles. Leaflet can emit its
        // initial load event immediately when a tile layer has no view yet.
        if (center) {
            map.setView(center, zoom);
        }

        var bounds = window.L.latLngBounds([]);

        // A radius remains meaningful even while no road segment intersects
        // it. Render it as a real Leaflet layer rather than falling back to a
        // blank map merely because the clipped line collection is empty.
        try {
            if (
                geometry.length
                || areaGeometry.length >= 3
                || (
                    config.highlight_mode === 'radius'
                    && latitude !== null
                    && longitude !== null
                )
            ) {
                bounds = createStreetLayers(map, geometry, config);
            }
        } catch (error) {
            // Keep the already loaded base map and its valid incident center.
            // The optional route layer can be repaired from the street cache
            // later; hiding the entire map is never a useful fallback here.
            if (window.console && typeof window.console.warn === 'function') {
                window.console.warn('[Feuer-Einsatzberichte] Karten-Markierung konnte nicht vollständig gezeichnet werden.', error);
            }
        }

        try {
            addStationLayer(map, config, bounds);
        } catch (error) {
            if (window.console && typeof window.console.warn === 'function') {
                window.console.warn('[Feuer-Einsatzberichte] Feuerwehrhaus-Markierung konnte nicht gezeichnet werden.', error);
            }
        }

        if (bounds.isValid()) {
            map.fitBounds(bounds.pad(0.16), {
                maxZoom: zoom
            });
        } else if (center) {
            map.setView(center, zoom);
        } else {
            map.remove();
            showFallback(runtime, null);
            completeTileLoad();
            return;
        }

        tileTimeout = window.setTimeout(finishTileLoad, 12000);
        tileLayer.addTo(map);

        return tileReadyPromise;

    }

    var leafletLoadPromise = null;
    var leafletStylePromise = null;

    function loadLeafletOnDemand() {
        var config = window.feu_einsatz_public || {};
        if (!leafletStylePromise) {
            leafletStylePromise = new Promise(function (resolve, reject) {
                if (document.querySelector('link[data-feu-public-leaflet]')) {
                    resolve();
                    return;
                }
                if (!config.leafletStyleUrl) {
                    reject(new Error('Leaflet CSS URL fehlt.'));
                    return;
                }
                var style = document.createElement('link');
                style.rel = 'stylesheet';
                style.href = config.leafletStyleUrl;
                style.setAttribute('data-feu-public-leaflet', '1');
                style.onload = resolve;
                style.onerror = function () {
                    style.remove();
                    reject(new Error('Leaflet CSS konnte nicht geladen werden.'));
                };
                document.head.appendChild(style);
            }).catch(function (error) {
                leafletStylePromise = null;
                throw error;
            });
        }
        if (window.L) {
            return leafletStylePromise;
        }
        if (!leafletLoadPromise) {
            leafletLoadPromise = new Promise(function (resolve, reject) {
                if (!config.leafletScriptUrl) {
                    reject(new Error('Leaflet URL fehlt.'));
                    return;
                }
                var script = document.createElement('script');
                script.src = config.leafletScriptUrl;
                script.onload = function () { window.L ? resolve() : reject(new Error('Leaflet konnte nicht geladen werden.')); };
                script.onerror = function () {
                    script.remove();
                    reject(new Error('Leaflet konnte nicht geladen werden.'));
                };
                document.head.appendChild(script);
            }).catch(function (error) {
                leafletLoadPromise = null;
                throw error;
            });
        }
        return Promise.all([leafletStylePromise, leafletLoadPromise]);
    }

    function activateMap(runtime) {
        var consent = window.FEUEinsatzMapConsent;
        var consentRequired = runtime.getAttribute('data-map-consent-required') === '1';

        if (consentRequired && (!consent || consent.allows() !== true)) {
            showCookieConsentState(runtime);
            return;
        }

        if (runtime._feuMapActivationPending) {
            return;
        }

        runtime._feuMapActivationPending = true;

        var button = runtime.querySelector('[data-feu-map-action="activate"], [data-feu-map-action="allow"]');
        var retryButton = runtime.querySelector('[data-feu-map-action="activate"]');
        var loadError = runtime.querySelector('[data-feu-map-load-error]');
        if (loadError) {
            loadError.hidden = true;
        }
        if (button) {
            button.disabled = true;
        }
        if (retryButton) {
            retryButton.hidden = true;
        }
        loadLeafletOnDemand().then(function () {
            if (!hasRuntimeMapConsent(runtime)) {
                showCookieConsentState(runtime);
                return;
            }

            try {
                return renderMap(runtime);
            } catch (error) {
                var canvas = runtime.querySelector('.feu-einsatz-live-map');
                if (canvas && canvas._leaflet_id) {
                    showReady(runtime);
                    return;
                }
                showFallback(runtime, null);
            }
        }).catch(function () {
            showFallback(runtime, null);
        }).finally(function () {
            runtime._feuMapActivationPending = false;
            if (button) {
                button.disabled = false;
            }
        });
    }

    function initMapConsent(runtime) {
        var activateButton = runtime.querySelector('[data-feu-map-action="activate"]');
        var allowButton = runtime.querySelector('[data-feu-map-action="allow"]');
        var declineButton = runtime.querySelector('[data-feu-map-action="decline"]');
        var cookieSettingsButton = runtime.querySelector('[data-feu-map-open-cookie-settings]');

        if (activateButton) {
            activateButton.addEventListener('click', function () {
                if (activateButton.disabled) { return; }
                runtime.setAttribute('data-map-enabled', '1');
                activateMap(runtime);
            });
        }

        if (allowButton) {
            allowButton.addEventListener('click', function () {
                if (allowButton.disabled) { return; }
                runtime.setAttribute('data-map-enabled', '1');
                activateMap(runtime);
            });
        }

        if (declineButton) {
            declineButton.addEventListener('click', function () {
                runtime.setAttribute('data-map-enabled', '0');
                showDeclinedState(runtime);
            });
        }

        if (cookieSettingsButton) {
            cookieSettingsButton.addEventListener('click', function () {
                if (cookieSettingsButton.hasAttribute('data-faz-open-preferences')) {
                    return;
                }

                if (window.FEUEinsatzMapConsent && window.FEUEinsatzMapConsent.openPreferences()) {
                    return;
                }

                var cookieSettingsTrigger = document.querySelector('[data-feuer-cookie-open]');

                if (cookieSettingsTrigger) {
                    cookieSettingsTrigger.click();
                }
            });
        }
    }

    function initMaps() {
        var runtimes = document.querySelectorAll('.feu-einsatz-map-runtime');

        runtimes.forEach(function (runtime) {
            var displayMode = String(runtime.getAttribute('data-map-display-mode') || 'live');
            var privacyMode = String(runtime.getAttribute('data-map-privacy-mode') || 'always');
            var liveAvailable = runtime.getAttribute('data-map-live-available') === '1';

            if (displayMode !== 'live') {
                return;
            }

            if (!liveAvailable) {
                return;
            }

            initMapConsent(runtime);

            var consentRequired = runtime.getAttribute('data-map-consent-required') === '1';
            var consent = window.FEUEinsatzMapConsent;

            if (consentRequired && consent && typeof consent.onChange === 'function') {
                consent.onChange(function (state) {
                    if (state.allowed) {
                        runtime.setAttribute('data-map-enabled', '1');
                        activateMap(runtime);
                    } else {
                        showCookieConsentState(runtime);
                    }
                });
                return;
            }

            if (consentRequired) {
                showCookieConsentState(runtime);
                return;
            }

            if (privacyMode === 'always') {
                runtime.setAttribute('data-map-enabled', '1');
                activateMap(runtime);
            }
        });
    }

    function flashShareButtonState(trigger, label, isError) {
        if (!trigger) {
            return;
        }

        if (trigger.getAttribute('data-feu-icon-only') === '1') {
            var defaultTitle = trigger.getAttribute('data-feu-default-title')
                || trigger.getAttribute('title')
                || trigger.getAttribute('aria-label')
                || '';

            trigger.setAttribute('data-feu-default-title', defaultTitle);
            trigger.classList.remove('is-success', 'is-error', 'is-fallback-used');
            trigger.classList.add(isError ? 'is-error' : 'is-success');

            if (label) {
                trigger.setAttribute('title', label);
                trigger.setAttribute('aria-label', label);
            }

            window.setTimeout(function () {
                trigger.classList.remove('is-success', 'is-error', 'is-fallback-used');
                trigger.setAttribute('title', defaultTitle);
                trigger.setAttribute('aria-label', defaultTitle);
            }, 1800);

            return;
        }

        var defaultLabel = trigger.getAttribute('data-feu-default-label') || trigger.textContent;
        trigger.setAttribute('data-feu-default-label', defaultLabel);
        trigger.textContent = label || defaultLabel;
        trigger.classList.remove('is-success', 'is-error');
        trigger.classList.add(isError ? 'is-error' : 'is-success');

        window.setTimeout(function () {
            trigger.textContent = defaultLabel;
            trigger.classList.remove('is-success', 'is-error');
        }, 1800);
    }

    function buildShareFileName(title, mimeType) {
        var safeTitle = String(title || 'einsatzbericht')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '') || 'einsatzbericht';
        var extension = 'png';

        if (mimeType === 'image/jpeg') {
            extension = 'jpg';
        } else if (mimeType === 'image/webp') {
            extension = 'webp';
        }

        return safeTitle + '.' + extension;
    }

    function convertBlobToJpeg(blob, title) {
        if (!blob || typeof window.File !== 'function' || typeof window.Image !== 'function') {
            return Promise.resolve(null);
        }

        return new Promise(function (resolve) {
            var objectUrl = window.URL.createObjectURL(blob);
            var image = new window.Image();

            image.onload = function () {
                var canvas = document.createElement('canvas');
                var context;

                canvas.width = image.naturalWidth || image.width;
                canvas.height = image.naturalHeight || image.height;
                context = canvas.getContext('2d');

                if (!context || !canvas.width || !canvas.height) {
                    window.URL.revokeObjectURL(objectUrl);
                    resolve(null);
                    return;
                }

                context.fillStyle = '#ffffff';
                context.fillRect(0, 0, canvas.width, canvas.height);
                context.drawImage(image, 0, 0, canvas.width, canvas.height);

                canvas.toBlob(function (jpegBlob) {
                    window.URL.revokeObjectURL(objectUrl);

                    if (!jpegBlob) {
                        resolve(null);
                        return;
                    }

                    resolve(new window.File([
                        jpegBlob
                    ], buildShareFileName(title, 'image/jpeg'), {
                        type: 'image/jpeg'
                    }));
                }, 'image/jpeg', 0.92);
            };

            image.onerror = function () {
                window.URL.revokeObjectURL(objectUrl);
                resolve(null);
            };

            image.src = objectUrl;
        });
    }

    function fetchShareFile(fileUrl, title, preferredMimeType) {
        if (!fileUrl || typeof window.File !== 'function') {
            return Promise.resolve(null);
        }

        return fetch(fileUrl, {
            credentials: 'same-origin'
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('share file fetch failed');
            }

            return response.blob();
        }).then(function (blob) {
            if (!blob || !blob.size) {
                return null;
            }

            if (preferredMimeType === 'image/jpeg' && blob.type !== 'image/jpeg') {
                return convertBlobToJpeg(blob, title).then(function (jpegFile) {
                    if (jpegFile) {
                        return jpegFile;
                    }

                    return new window.File([
                        blob
                    ], buildShareFileName(title, blob.type || 'image/png'), {
                        type: blob.type || 'image/png'
                    });
                });
            }

            return new window.File([
                blob
            ], buildShareFileName(title, blob.type || 'image/png'), {
                type: blob.type || 'image/png'
            });
        }).catch(function () {
            return null;
        });
    }

    function buildNativeShareData(trigger) {
        var service = String(trigger.getAttribute('data-feu-share-service') || '').trim();
        var title = String(trigger.getAttribute('data-feu-share-title') || '').trim();
        var text = String(trigger.getAttribute('data-feu-share-text') || '').trim();
        var url = String(trigger.getAttribute('data-feu-share-url') || '').trim();
        var fileUrl = String(trigger.getAttribute('data-feu-share-file') || '').trim();
        var includeFileUrl = trigger.getAttribute('data-feu-share-use-file-url') === '1';
        var preferredMimeType = String(trigger.getAttribute('data-feu-share-prefer-mime') || '').trim();
        var shareData = {};

        if (title) {
            shareData.title = title;
        }

        if (text) {
            shareData.text = text;
        }

        if (!fileUrl) {
            if (url) {
                shareData.url = url;
            }

            return Promise.resolve(shareData);
        }

        return fetchShareFile(fileUrl, title, preferredMimeType).then(function (file) {
            if (file && typeof navigator.canShare === 'function' && navigator.canShare({ files: [file] })) {
                if (service === 'instagram') {
                    delete shareData.url;
                    shareData.files = [file];
                    return shareData;
                }

                if (url && includeFileUrl && shareData.text.indexOf(url) === -1) {
                    shareData.text = shareData.text ? shareData.text + '\n\n' + url : url;
                }

                shareData.files = [file];
                delete shareData.url;
                return shareData;
            }

            if (url) {
                shareData.url = url;
            }

            return shareData;
        });
    }

    function initNativeShareButtons() {
        document.addEventListener('click', function (event) {
            var trigger = event.target.closest('[data-feu-native-share]');

            if (!trigger) {
                return;
            }

            event.preventDefault();

            if (trigger.disabled) {
                return;
            }

            if (typeof navigator.share !== 'function') {
                flashShareButtonState(
                    trigger,
                    trigger.getAttribute('data-feu-share-error') || 'Teilen nicht verfügbar',
                    true
                );
                return;
            }

            buildNativeShareData(trigger).then(function (shareData) {
                return navigator.share(shareData);
            }).then(function () {
                flashShareButtonState(
                    trigger,
                    trigger.getAttribute('data-feu-share-success') || 'Teilen gestartet',
                    false
                );
            }).catch(function (error) {
                if (error && error.name === 'AbortError') {
                    return;
                }

                flashShareButtonState(
                    trigger,
                    trigger.getAttribute('data-feu-share-error') || 'Teilen nicht verfügbar',
                    true
                );
            });
        });
    }

    function feedbackCopyButton(button, success) {
        var original = button.getAttribute('data-feu-copy-original');

        if (!original) {
            original = button.textContent || '';
            button.setAttribute('data-feu-copy-original', original);
        }

        button.textContent = success ? 'Kopiert' : 'Fehler';
        button.disabled = true;

        window.setTimeout(function () {
            button.textContent = original;
            button.disabled = false;
        }, 2000);
    }

    function fallbackCopyText(text, button) {
        var textarea = document.createElement('textarea');
        var success = false;

        textarea.value = text;
        textarea.style.cssText = 'position:fixed;top:0;left:0;opacity:0;pointer-events:none';
        document.body.appendChild(textarea);
        textarea.focus();
        textarea.select();

        try {
            success = document.execCommand('copy');
        } catch (error) {
            success = false;
        }

        document.body.removeChild(textarea);
        feedbackCopyButton(button, success);
    }

    function initShareCopyButtons() {
        document.querySelectorAll('[data-feu-copy-target]').forEach(function (button) {
            button.addEventListener('click', function () {
                var id = button.getAttribute('data-feu-copy-target');
                var target = id ? document.getElementById(id) : null;
                var text = target ? String(target.textContent || target.innerText || '').trim() : '';

                if (!text) {
                    return;
                }

                if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                    navigator.clipboard.writeText(text)
                        .then(function () {
                            feedbackCopyButton(button, true);
                        })
                        .catch(function () {
                            fallbackCopyText(text, button);
                        });
                    return;
                }

                fallbackCopyText(text, button);
            });
        });
    }

    function init() {
        initMaps();
        initNativeShareButtons();
        initShareCopyButtons();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
