(function () {
    'use strict';

    var copy = window.feuAdminActionHints || {};
    var actions = copy.actions || {};
    var special = copy.special || {};
    var tooltip = null;
    var activeElement = null;
    var originalDescribedBy = new WeakMap();

    var controlSelector = [
        'a[href]',
        'button',
        'input[type="button"]',
        'input[type="submit"]',
        'input[type="reset"]',
        'summary'
    ].join(',');
    var rootSelector = 'body.feu-admin-ui .wrap, #feu_einsatz_einsatz_details, #feu_einsatz_teilnehmer, .feu-einsatz-dashboard-widget, .feu-plugin-status-panel';

    var actionPatterns = [
        ['anonymize', /anonymis/i],
        ['export', /export|herunterlad/i],
        ['import', /import/i],
        ['sync', /synchronis|abgleichen/i],
        ['disconnect', /trennen|verbindung entfernen/i],
        ['connect', /verbinden|verknüpfen|verknuepfen/i],
        ['merge', /zusammenführen|zusammenlegen|merge/i],
        ['delete', /löschen|loeschen|dauerhaft entfernen/i],
        ['remove', /entfernen|aus .* entfernen/i],
        ['archive', /archivier|ins archiv/i],
        ['restore', /wiederherstell|reaktivier/i],
        ['publish', /veröffentlichen|veroeffentlichen|freigeben/i],
        ['draft', /entwurf/i],
        ['save', /speichern|sichern/i],
        ['cancel', /abbrechen|schließen|schliessen/i],
        ['duplicate', /duplizier|duplikat/i],
        ['edit', /bearbeiten|edit/i],
        ['add', /hinzufügen|hinzufuegen|neuen .* erstellen|neu hinzufügen/i],
        ['copy', /kopieren|zwischenablage/i],
        ['download', /download|datei laden/i],
        ['preview', /vorschau/i],
        ['filter', /filtern|filter anwenden/i],
        ['search', /suchen|suche/i],
        ['back', /zurück|zurueck/i],
        ['next', /weiter/i],
        ['move_up', /nach oben verschieben/i],
        ['move_down', /nach unten verschieben/i]
    ];

    function normalize(value) {
        return String(value || '').replace(/\s+/g, ' ').trim();
    }

    function getLabel(element) {
        return normalize(
            element.getAttribute('aria-label')
            || element.getAttribute('title')
            || element.innerText
            || element.value
            || element.textContent
        );
    }

    function getHint(element) {
        var directHint = normalize(element.getAttribute('data-feu-hint'));
        if (directHint) {
            return directHint;
        }

        var className = typeof element.className === 'string' ? element.className : '';
        if (/feu-einsatz-remove-item/.test(className)) {
            if ('teilnehmer' === element.getAttribute('data-type')) {
                return special.remove_participant || '';
            }
            if ('organisation' === element.getAttribute('data-type')) {
                return special.remove_organization || '';
            }
        }

        var form = element.closest('form');
        var operation = form ? normalize(form.querySelector('[name="operation"]') && form.querySelector('[name="operation"]').value) : '';
        if ('merge' === operation) {
            return special.merge_participants || actions.merge || '';
        }

        var label = getLabel(element);
        var lowerLabel = label.toLocaleLowerCase();
        for (var index = 0; index < actionPatterns.length; index += 1) {
            var match = actionPatterns[index];
            if (match[1].test(lowerLabel) && actions[match[0]]) {
                return actions[match[0]];
            }
        }

        var explicitHint = normalize(element.getAttribute('title') || element.getAttribute('aria-description'));
        if (explicitHint) {
            return explicitHint;
        }

        if (element.matches('a[href]')) {
            var href = element.getAttribute('href') || '';
            if (/export|download/i.test(href) && actions.export) {
                return actions.export;
            }
            return label ? String(actions.open || '').replace('%s', label) : '';
        }

        if (element.matches('input[type="submit"], input[type="reset"]')) {
            return actions.submit || '';
        }
        if (element.matches('button[type="submit"], button:not([type])') && form) {
            return actions.submit || '';
        }
        return label ? String(actions.generic || '').replace('%s', label) : '';
    }

    function ensureTooltip() {
        if (tooltip) {
            return tooltip;
        }
        tooltip = document.createElement('div');
        tooltip.className = 'feu-admin-action-tooltip';
        tooltip.id = 'feu-admin-action-tooltip';
        tooltip.setAttribute('role', 'tooltip');
        tooltip.hidden = true;
        document.body.appendChild(tooltip);
        return tooltip;
    }

    function positionTooltip(element) {
        if (!tooltip || !element) {
            return;
        }
        var rect = element.getBoundingClientRect();
        var tipRect = tooltip.getBoundingClientRect();
        var left = rect.left + (rect.width / 2) - (tipRect.width / 2);
        left = Math.max(8, Math.min(left, window.innerWidth - tipRect.width - 8));
        var top = rect.top - tipRect.height - 8;
        if (top < 8) {
            top = Math.min(window.innerHeight - tipRect.height - 8, rect.bottom + 8);
        }
        tooltip.style.left = Math.round(left) + 'px';
        tooltip.style.top = Math.round(Math.max(8, top)) + 'px';
    }

    function show(element) {
        var hint = getHint(element);
        if (!hint) {
            return;
        }
        if (activeElement && activeElement !== element) {
            hide(activeElement);
        }
        activeElement = element;
        var node = ensureTooltip();
        node.textContent = hint;
        node.hidden = false;
        node.classList.add('is-visible');
        if (!originalDescribedBy.has(element)) {
            originalDescribedBy.set(element, element.getAttribute('aria-describedby'));
        }
        var oldDescription = originalDescribedBy.get(element);
        element.setAttribute('aria-describedby', [oldDescription, node.id].filter(Boolean).join(' '));
        positionTooltip(element);
    }

    function hide(element) {
        if (!tooltip || (element && activeElement !== element)) {
            return;
        }
        if (activeElement && originalDescribedBy.has(activeElement)) {
            var original = originalDescribedBy.get(activeElement);
            if (original) {
                activeElement.setAttribute('aria-describedby', original);
            } else {
                activeElement.removeAttribute('aria-describedby');
            }
        }
        tooltip.classList.remove('is-visible');
        tooltip.hidden = true;
        activeElement = null;
    }

    function prepare(element) {
        if (!(element instanceof HTMLElement) || element.dataset.feuHintReady) {
            return;
        }
        element.dataset.feuHintReady = '1';
        var hint = getHint(element);
        if (!hint) {
            return;
        }
        var existingDescription = normalize(element.getAttribute('aria-description'));
        if (!existingDescription) {
            element.setAttribute('aria-description', hint);
        } else if (existingDescription !== hint) {
            element.setAttribute('aria-description', existingDescription + ' ' + hint);
        }
        if (window.matchMedia && window.matchMedia('(hover: none)').matches && !element.hasAttribute('title')) {
            element.setAttribute('title', hint);
        }
        element.addEventListener('pointerenter', function (event) {
            if ('touch' !== event.pointerType) {
                show(element);
            }
        });
        element.addEventListener('pointerleave', function () { hide(element); });
        element.addEventListener('focus', function () { show(element); });
        element.addEventListener('blur', function () { hide(element); });
    }

    function scan(root) {
        if (root instanceof Element && root.matches(controlSelector) && root.closest(rootSelector)) {
            prepare(root);
        }
        if (root && root.querySelectorAll) {
            root.querySelectorAll(controlSelector).forEach(function (element) {
                if (element.closest(rootSelector)) {
                    prepare(element);
                }
            });
        }
    }

    function start() {
        scan(document);
        document.addEventListener('scroll', function () {
            if (activeElement) {
                positionTooltip(activeElement);
            }
        }, true);
        window.addEventListener('resize', function () {
            if (activeElement) {
                positionTooltip(activeElement);
            }
        });
        new MutationObserver(function (records) {
            records.forEach(function (record) {
                record.removedNodes.forEach(function (node) {
                    if (activeElement && node.nodeType === Node.ELEMENT_NODE
                        && (node === activeElement || node.contains(activeElement))) {
                        hide(activeElement);
                    }
                });
                record.addedNodes.forEach(function (node) {
                    if (node.nodeType === Node.ELEMENT_NODE) {
                        scan(node);
                    }
                });
            });
        }).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
}());
