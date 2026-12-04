/**
 * glpi-warroom client behavior (v0.2.0):
 * - 1-click "I'm impacted" ticket deflection
 * - Crisis Command Center interactive timeline filters (decisions, actions, comms, Dynatrace)
 * - Live stakeholder update cadence countdown with overdue badge transitions
 * - Optional live banner & timeline updates when glpi-realtime dispatches warroom events
 *
 * Strict CSP compliant: external script only, zero inline handlers, zero innerHTML.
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

    function applyTimelineFilter(filterButton) {
        var selectedType = filterButton.getAttribute('data-warroom-filter') || 'all';
        var group = filterButton.closest('[role="group"]');
        if (group) {
            group.querySelectorAll('[data-warroom-filter]').forEach(function (btn) {
                var isMatch = btn === filterButton;
                btn.classList.toggle('active', isMatch);
                btn.setAttribute('aria-pressed', isMatch ? 'true' : 'false');
            });
        }

        var items = document.querySelectorAll('.warroom-timeline-item[data-entry-type]');
        items.forEach(function (item) {
            var entryType = item.getAttribute('data-entry-type') || '';
            var visible = selectedType === 'all' || entryType === selectedType;
            item.classList.toggle('is-hidden', !visible);
        });
    }

    function refreshCadenceCountdowns() {
        var badges = document.querySelectorAll('[data-warroom-countdown]');
        if (!badges.length) {
            return;
        }
        var nowEpoch = Math.floor(Date.now() / 1000);
        badges.forEach(function (badge) {
            var dueTs = parseInt(badge.getAttribute('data-due-ts') || '0', 10);
            var intervalMin = parseInt(badge.getAttribute('data-interval-min') || '30', 10);
            if (!dueTs) {
                return;
            }
            var remainingSec = dueTs - nowEpoch;
            var dueSoonThreshold = Math.max(60, Math.round(intervalMin * 60 * 0.2));

            badge.classList.remove('bg-danger', 'bg-warning', 'bg-success', 'text-white', 'text-dark');

            if (remainingSec <= 0) {
                var overdueMin = Math.max(1, Math.ceil(Math.abs(remainingSec) / 60));
                badge.classList.add('bg-danger', 'text-white');
                badge.textContent = 'Overdue by ' + String(overdueMin) + ' min';
            } else if (remainingSec <= dueSoonThreshold) {
                var soonMin = Math.ceil(remainingSec / 60);
                badge.classList.add('bg-warning', 'text-dark');
                badge.textContent = 'Next update in ' + String(soonMin) + ' min';
            } else {
                var trackMin = Math.ceil(remainingSec / 60);
                badge.classList.add('bg-success', 'text-white');
                badge.textContent = 'Next update in ' + String(trackMin) + ' min';
            }
        });
    }

    function appendLiveTimelineEntry(data) {
        if (!data || !data.incident_id) {
            return;
        }
        var list = document.querySelector('[data-warroom-timeline="' + String(data.incident_id) + '"]');
        if (!list) {
            return;
        }

        var li = document.createElement('li');
        li.className = 'list-group-item warroom-timeline-item d-flex align-items-start gap-2';
        li.setAttribute('data-entry-type', String(data.type || 'update'));
        li.setAttribute('data-visibility', String(data.visibility || 'internal'));

        var icon = document.createElement('i');
        icon.className = 'ti ti-clock mt-1 text-primary';
        li.appendChild(icon);

        var body = document.createElement('div');
        body.className = 'flex-fill';

        var meta = document.createElement('div');
        meta.className = 'd-flex flex-wrap align-items-center gap-2 mb-1';

        var typeBadge = document.createElement('span');
        typeBadge.className = 'badge bg-primary-lt';
        typeBadge.textContent = String(data.type || 'update');
        meta.appendChild(typeBadge);

        var visBadge = document.createElement('span');
        visBadge.className = 'badge bg-secondary-lt';
        visBadge.textContent = String(data.visibility || 'internal');
        meta.appendChild(visBadge);

        var ts = document.createElement('span');
        ts.className = 'text-muted small';
        ts.textContent = String(data.created_at || '') + ' UTC';
        meta.appendChild(ts);

        var msg = document.createElement('div');
        msg.textContent = String(data.message || '');

        body.appendChild(meta);
        body.appendChild(msg);
        li.appendChild(body);
        list.appendChild(li);
    }

    document.addEventListener('click', function (ev) {
        var target = ev.target;
        if (!target || !target.closest) {
            return;
        }
        var impactBtn = target.closest('.warroom-impacted-btn');
        if (impactBtn) {
            handleImpactedClick(impactBtn);
            return;
        }
        var filterBtn = target.closest('[data-warroom-filter]');
        if (filterBtn) {
            applyTimelineFilter(filterBtn);
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', refreshCadenceCountdowns);
    } else {
        refreshCadenceCountdowns();
    }
    window.setInterval(refreshCadenceCountdowns, 30000);

    // Optional live updates from glpi-realtime custom events
    window.addEventListener('glpi-realtime:warroom', function (ev) {
        var detail = ev && ev.detail;
        if (!detail || !detail.data) {
            return;
        }
        if (detail.event === 'warroom:impact_updated') {
            updateCounter(detail.data.incident_id, detail.data.impact_count);
        } else if (detail.event === 'warroom:timeline_entry') {
            appendLiveTimelineEntry(detail.data);
        }
    });
})();
