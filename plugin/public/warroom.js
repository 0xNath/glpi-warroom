/**
 * glpi-warroom client behavior: 1-click "I'm impacted" ticket deflection
 * and live banner updates when glpi-realtime dispatches warroom events.
 *
 * @license GPL-3.0-or-later
 */
(function () {
    'use strict';

    function updateCounter(incidentId, impactCount) {
        var counters = document.querySelectorAll(
            '.warroom-impact-count[data-incident-id="' + String(incidentId) + '"]'
        );
        counters.forEach(function (el) {
            el.textContent = String(impactCount) + ' impacted';
        });
    }

    function handleImpactedClick(button) {
        var container = button.closest('.warroom-banner-container');
        if (!container) {
            return;
        }
        var incidentId = button.getAttribute('data-incident-id');
        var endpoint = container.getAttribute('data-endpoint') || '/plugins/warroom/ajax/impacted.php';
        var csrf = container.getAttribute('data-csrf') || '';

        button.disabled = true;

        var body = new URLSearchParams();
        body.set('incident_id', String(incidentId));
        if (csrf !== '') {
            body.set('_glpi_csrf_token', csrf);
        }

        fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: body.toString()
        })
            .then(function (resp) { return resp.json(); })
            .then(function (data) {
                if (data && data.ok) {
                    button.textContent = 'Subscribed to updates';
                    button.setAttribute('aria-pressed', 'true');
                    updateCounter(incidentId, data.impact_count);
                } else {
                    button.disabled = false;
                }
            })
            .catch(function () {
                button.disabled = false;
            });
    }

    document.addEventListener('click', function (ev) {
        var target = ev.target;
        if (target && target.classList && target.classList.contains('warroom-impacted-btn')) {
            handleImpactedClick(target);
        }
    });

    // Optional live updates from glpi-realtime custom events
    window.addEventListener('glpi-realtime:warroom', function (ev) {
        var detail = ev && ev.detail;
        if (!detail || !detail.data) {
            return;
        }
        if (detail.event === 'warroom:impact_updated') {
            updateCounter(detail.data.incident_id, detail.data.impact_count);
        }
    });
})();
