<?php

/**
 * Crisis Command Center UI — Native GLPI 11/12 Tabler Incident War Room Dashboard.
 *
 * Displays active SEV1/SEV2 crises, ICS role assignments (Incident Commander, Tech Lead,
 * Comms Lead, Scribe), stakeholder update cadence countdown with overdue warning badges,
 * interactive timeline filters (decisions, actions, comms, Dynatrace events), impacted
 * business services status badges, scrubbed FR/EN stakeholder templates, and blameless
 * post-mortem Markdown/JSON exports.
 *
 * Strict CSP compliant: zero inline scripts, zero inline styles, zero inline event handlers.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

use GlpiPlugin\Warroom\CommCadence;
use GlpiPlugin\Warroom\CommTemplate;
use GlpiPlugin\Warroom\DbStorage;
use GlpiPlugin\Warroom\EcosystemBridge;
use GlpiPlugin\Warroom\Incident;
use GlpiPlugin\Warroom\PostmortemExporter;
use GlpiPlugin\Warroom\Service;
use GlpiPlugin\Warroom\TimelineEntry;

include __DIR__ . '/../../../inc/includes.php';

\Session::checkLoginUser();

$activeEntities = plugin_warroom_active_entities();
$ancestorEntities = plugin_warroom_ancestor_entities($activeEntities);

$storage = new DbStorage();
$serviceMgr = new Service($storage);
$incidentMgr = new Incident($storage);
$timelineMgr = new TimelineEntry($storage);
$cadenceMgr = new CommCadence();
$exporter = new PostmortemExporter($storage);
$bridge = new EcosystemBridge();

$services = $serviceMgr->listForEntities($activeEntities, $ancestorEntities);
$activeIncidents = $incidentMgr->listActiveForEntities($activeEntities, $ancestorEntities);
$enrichedServices = $serviceMgr->withEffectiveStatuses($services, $activeIncidents);
$overallStatus = Service::aggregateStatus($enrichedServices);

// Handle blameless post-mortem export downloads (Markdown or JSON, internal or external).
$exportFormat = isset($_GET['export']) && is_string($_GET['export']) ? strtolower(trim($_GET['export'])) : '';
$requestedIncidentId = isset($_GET['incident_id']) ? (int) $_GET['incident_id'] : 0;
if ($exportFormat !== '' && $requestedIncidentId > 0) {
    $exportIncident = $incidentMgr->find($requestedIncidentId);
    if ($exportIncident === null || !Service::isVisibleInEntities($exportIncident, $activeEntities, $ancestorEntities)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Forbidden';
        exit;
    }

    $audience = (isset($_GET['audience']) && $_GET['audience'] === PostmortemExporter::AUDIENCE_EXTERNAL)
        ? PostmortemExporter::AUDIENCE_EXTERNAL
        : PostmortemExporter::AUDIENCE_INTERNAL;

    if ($exportFormat === 'json') {
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="postmortem-incident-' . $requestedIncidentId . '-' . $audience . '.json"');
        echo $exporter->exportJson($requestedIncidentId, ['audience' => $audience]);
        exit;
    }

    if ($exportFormat === 'md' || $exportFormat === 'markdown') {
        header('Content-Type: text/markdown; charset=UTF-8');
        header('Content-Disposition: attachment; filename="postmortem-incident-' . $requestedIncidentId . '-' . $audience . '.md"');
        echo $exporter->exportMarkdown($requestedIncidentId, ['audience' => $audience]);
        exit;
    }
}

// Sort active incidents: SEV1 first, then SEV2, then SEV3, then newest first.
$severityOrder = [
    Incident::SEVERITY_SEV1 => 0,
    Incident::SEVERITY_SEV2 => 1,
    Incident::SEVERITY_SEV3 => 2,
];
usort($activeIncidents, static function (array $a, array $b) use ($severityOrder): int {
    $rankA = $severityOrder[(string) ($a['severity'] ?? 'sev3')] ?? 9;
    $rankB = $severityOrder[(string) ($b['severity'] ?? 'sev3')] ?? 9;
    if ($rankA !== $rankB) {
        return $rankA <=> $rankB;
    }
    return strcmp((string) ($b['started_at'] ?? ''), (string) ($a['started_at'] ?? ''));
});

$sev1Sev2Count = count(array_filter(
    $activeIncidents,
    static fn (array $inc): bool => in_array((string) ($inc['severity'] ?? ''), [Incident::SEVERITY_SEV1, Incident::SEVERITY_SEV2], true),
));

$totalImpacted = 0;
$totalDeflected = 0;
foreach ($activeIncidents as $inc) {
    $totalImpacted += (int) ($inc['impact_count'] ?? 0);
    $totalDeflected += (int) ($inc['deflected_tickets_count'] ?? 0);
}

$focusedIncident = null;
if ($requestedIncidentId > 0) {
    foreach ($activeIncidents as $inc) {
        if ((int) $inc['id'] === $requestedIncidentId) {
            $focusedIncident = $inc;
            break;
        }
    }
}
if ($focusedIncident === null && $activeIncidents !== []) {
    $focusedIncident = $activeIncidents[0];
}

$locale = (isset($_GET['lang']) && $_GET['lang'] === CommTemplate::LOCALE_FR)
    ? CommTemplate::LOCALE_FR
    : CommTemplate::LOCALE_EN;

$csrf = (!defined('GLPI_VERSION') || version_compare((string) GLPI_VERSION, '12.0.0', '<'))
    && method_exists('Session', 'getNewCSRFToken')
    ? (string) \Session::getNewCSRFToken()
    : '';

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$severityBadgeClass = static fn (string $sev): string => match ($sev) {
    Incident::SEVERITY_SEV1 => 'bg-danger text-white',
    Incident::SEVERITY_SEV2 => 'bg-warning text-dark',
    default                 => 'bg-info text-white',
};

$serviceBadgeClass = static fn (string $status): string => match ($status) {
    Service::STATUS_OPERATIONAL    => 'bg-success text-white',
    Service::STATUS_MAINTENANCE    => 'bg-info text-white',
    Service::STATUS_DEGRADED       => 'bg-warning text-dark',
    Service::STATUS_PARTIAL_OUTAGE => 'bg-orange text-white',
    Service::STATUS_MAJOR_OUTAGE   => 'bg-danger text-white',
    default                        => 'bg-secondary text-white',
};

$cadenceBadgeClass = static fn (string $status): string => match ($status) {
    CommCadence::STATUS_OVERDUE  => 'bg-danger text-white',
    CommCadence::STATUS_DUE_SOON => 'bg-warning text-dark',
    default                      => 'bg-success text-white',
};

$timelineIcon = static fn (string $type): string => match ($type) {
    TimelineEntry::TYPE_DECISION      => 'ti ti-gavel',
    TimelineEntry::TYPE_ACTION_ITEM   => 'ti ti-checklist',
    TimelineEntry::TYPE_COMMS         => 'ti ti-speakerphone',
    TimelineEntry::TYPE_DYNATRACE     => 'ti ti-chart-dots',
    TimelineEntry::TYPE_STATUS_CHANGE => 'ti ti-flag',
    TimelineEntry::TYPE_ROLE_CHANGE   => 'ti ti-user-check',
    default                           => 'ti ti-clock',
};

$servicesById = [];
foreach ($enrichedServices as $svc) {
    $servicesById[(int) $svc['id']] = $svc;
}

$integrations = $bridge->integrationStatus();

\Html::header('Crisis Command Center — War Room', $_SERVER['PHP_SELF'] ?? '', 'helpdesk', 'warroom');

echo '<link rel="stylesheet" href="/plugins/warroom/public/css/warroom.css">';
echo '<script src="/plugins/warroom/public/js/warroom.js" defer></script>';

echo '<div class="container-xl warroom-command-center py-3" data-csrf="' . $e($csrf) . '">';

// Header bar
echo '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">';
echo '<div>';
echo '<h1 class="page-title mb-1"><i class="ti ti-shield-exclamation me-2"></i>Crisis Command Center</h1>';
echo '<div class="text-muted">Active major incident coordination, ICS roles, stakeholder cadence &amp; blameless post-mortems</div>';
echo '</div>';
echo '<div class="btn-list">';
echo '<a class="btn btn-outline-secondary" href="/plugins/warroom/front/status.php"><i class="ti ti-activity me-1"></i>Status Page</a>';
echo '</div>';
echo '</div>';

// Top KPI row
echo '<div class="row row-cards mb-3">';

echo '<div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body">';
echo '<div class="d-flex align-items-center"><div class="subheader">Active SEV1 / SEV2 Crises</div><i class="ti ti-alert-triangle ms-auto text-danger"></i></div>';
echo '<div class="h1 mb-0 mt-1">' . $sev1Sev2Count . '</div>';
echo '<div class="text-muted small">' . count($activeIncidents) . ' total active incident(s)</div>';
echo '</div></div></div>';

echo '<div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body">';
echo '<div class="d-flex align-items-center"><div class="subheader">Business Services Health</div><i class="ti ti-activity ms-auto text-primary"></i></div>';
echo '<div class="mt-2"><span class="badge ' . $e($serviceBadgeClass($overallStatus)) . '">' . $e(Service::statusLabel($overallStatus)) . '</span></div>';
echo '<div class="text-muted small mt-1">' . count($enrichedServices) . ' tracked service(s)</div>';
echo '</div></div></div>';

echo '<div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body">';
echo '<div class="d-flex align-items-center"><div class="subheader">Impacted Users</div><i class="ti ti-users ms-auto text-warning"></i></div>';
echo '<div class="h1 mb-0 mt-1">' . $totalImpacted . '</div>';
echo '<div class="text-muted small">' . $totalDeflected . ' duplicate ticket(s) deflected</div>';
echo '</div></div></div>';

$connectedCount = count(array_filter($integrations));
echo '<div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body">';
echo '<div class="d-flex align-items-center"><div class="subheader">Ecosystem Integrations</div><i class="ti ti-plug-connected ms-auto text-success"></i></div>';
echo '<div class="h1 mb-0 mt-1">' . $connectedCount . ' / ' . count($integrations) . '</div>';
echo '<div class="text-muted small">Fail-open bridges active</div>';
echo '</div></div></div>';

echo '</div>';

// Active Crises Table
echo '<div class="card mb-3">';
echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-flame me-2 text-danger"></i>Active Crises</h3></div>';
if ($activeIncidents === []) {
    echo '<div class="card-body text-muted"><i class="ti ti-circle-check text-success me-1"></i>No active major incidents in your current GLPI entities.</div>';
} else {
    echo '<div class="table-responsive"><table class="table table-vcenter card-table">';
    echo '<thead><tr><th>Severity</th><th>Incident</th><th>Status</th><th>Cadence Countdown</th><th>Impacted</th><th></th></tr></thead><tbody>';
    foreach ($activeIncidents as $inc) {
        $incId = (int) $inc['id'];
        $incEntries = $timelineMgr->listForIncident($incId);
        $cadence = $cadenceMgr->evaluateForIncident($inc, $incEntries);
        $cadStatus = (string) $cadence['status'];
        $cadLabel = $cadStatus === CommCadence::STATUS_OVERDUE
            ? 'Overdue by ' . (int) $cadence['overdue_minutes'] . ' min'
            : 'Next update in ' . (int) $cadence['remaining_minutes'] . ' min';
        $isSelected = $focusedIncident !== null && (int) $focusedIncident['id'] === $incId;
        echo '<tr' . ($isSelected ? ' class="table-active"' : '') . '>';
        echo '<td><span class="badge ' . $e($severityBadgeClass((string) $inc['severity'])) . '">' . $e(strtoupper((string) $inc['severity'])) . '</span></td>';
        echo '<td><strong>' . $e((string) $inc['title']) . '</strong><div class="text-muted small">Started ' . $e((string) $inc['started_at']) . ' UTC</div></td>';
        echo '<td><span class="badge bg-secondary-lt">' . $e((string) $inc['status']) . '</span></td>';
        echo '<td><span class="badge warroom-cadence-badge ' . $e($cadenceBadgeClass($cadStatus)) . '" data-warroom-countdown="1" data-due-ts="' . (int) $cadence['next_due_epoch'] . '" data-interval-min="' . (int) $cadence['interval_minutes'] . '">' . $e($cadLabel) . '</span></td>';
        echo '<td>' . (int) ($inc['impact_count'] ?? 0) . '</td>';
        echo '<td class="text-end"><a class="btn btn-sm btn-outline-primary" href="?incident_id=' . $incId . '&amp;lang=' . $e($locale) . '">Focus</a></td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}
echo '</div>';

// Focused Incident Command Panel
if ($focusedIncident !== null) {
    $focusedId = (int) $focusedIncident['id'];
    $focusedEntries = $timelineMgr->listForIncident($focusedId);
    $focusedCadence = $cadenceMgr->evaluateForIncident($focusedIncident, $focusedEntries);
    $focusedRoles = is_array($focusedIncident['roles'] ?? null) ? $focusedIncident['roles'] : [];
    $focusedServiceIds = is_array($focusedIncident['service_ids'] ?? null) ? $focusedIncident['service_ids'] : [];
    $focusedServiceNames = [];
    foreach ($focusedServiceIds as $sid) {
        $sidInt = (int) $sid;
        if (isset($servicesById[$sidInt])) {
            $focusedServiceNames[] = (string) $servicesById[$sidInt]['name'];
        }
    }

    $suggestedCommander = $bridge->suggestOnCallCommander(
        (int) ($focusedIncident['entities_id'] ?? 0),
        $focusedServiceNames[0] ?? null,
    );
    $driftInfo = $bridge->findImpactedCmdbDrift($focusedServiceNames, (int) ($focusedIncident['entities_id'] ?? 0));

    echo '<div class="row row-cards mb-3">';

    // ICS Role Assignments
    echo '<div class="col-lg-6"><div class="card h-100">';
    echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-users-group me-2"></i>ICS Role Assignments — #' . $focusedId . '</h3></div>';
    echo '<div class="card-body">';
    $icsRoleMeta = [
        Incident::ROLE_COMMANDER  => ['label' => 'Incident Commander', 'icon' => 'ti ti-shield'],
        Incident::ROLE_TECH_LEAD  => ['label' => 'Tech Lead', 'icon' => 'ti ti-cpu'],
        Incident::ROLE_COMMS_LEAD => ['label' => 'Comms Lead', 'icon' => 'ti ti-speakerphone'],
        Incident::ROLE_SCRIBE     => ['label' => 'Scribe', 'icon' => 'ti ti-notes'],
    ];
    echo '<div class="row g-2">';
    foreach ($icsRoleMeta as $roleKey => $meta) {
        $assigned = $focusedRoles[$roleKey] ?? null;
        echo '<div class="col-sm-6"><div class="warroom-role-card p-2 border rounded">';
        echo '<div class="d-flex align-items-center gap-2"><i class="' . $e($meta['icon']) . ' text-primary"></i><strong>' . $e($meta['label']) . '</strong></div>';
        if ($assigned !== null) {
            echo '<div class="mt-1"><span class="badge bg-primary-lt">User #' . (int) $assigned['users_id'] . '</span></div>';
        } else {
            echo '<div class="mt-1"><span class="badge bg-secondary-lt">Unassigned</span></div>';
        }
        echo '</div></div>';
    }
    echo '</div>';

    if ($suggestedCommander !== null) {
        echo '<div class="alert alert-info mt-3 mb-0"><i class="ti ti-phone-call me-1"></i><strong>glpi-oncall suggestion:</strong> '
            . $e($suggestedCommander['name']) . ' (' . $e($suggestedCommander['schedule']) . ')</div>';
    }
    echo '</div></div></div>';

    // Impacted Business Services & CMDB Drift
    echo '<div class="col-lg-6"><div class="card h-100">';
    echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-server me-2"></i>Impacted Business Services</h3></div>';
    echo '<div class="card-body">';
    if ($focusedServiceIds === []) {
        echo '<p class="text-muted mb-0">No business services linked to this incident yet.</p>';
    } else {
        echo '<div class="d-flex flex-wrap gap-2 mb-3">';
        foreach ($focusedServiceIds as $sid) {
            $svc = $servicesById[(int) $sid] ?? null;
            if ($svc === null) {
                continue;
            }
            $eff = (string) ($svc['effective_status'] ?? Service::STATUS_OPERATIONAL);
            echo '<span class="badge ' . $e($serviceBadgeClass($eff)) . ' py-2 px-3">'
                . $e((string) $svc['name']) . ' — ' . $e(Service::statusLabel($eff)) . '</span>';
        }
        echo '</div>';
    }

    if ($driftInfo['drifts'] !== []) {
        echo '<h4 class="subheader mt-2">Linked CMDB Drifts (glpi-cmdb-drift)</h4><ul class="list-unstyled mb-0 small">';
        foreach ($driftInfo['drifts'] as $drift) {
            echo '<li><i class="ti ti-git-compare text-warning me-1"></i><strong>' . $e((string) $drift['ci_name'])
                . '</strong> (' . $e((string) $drift['drift_type']) . ') — ' . $e((string) $drift['detected_at']) . '</li>';
        }
        echo '</ul>';
    }
    echo '</div></div></div>';

    echo '</div>';

    // Interactive Crisis Timeline
    echo '<div class="card mb-3">';
    echo '<div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">';
    echo '<h3 class="card-title"><i class="ti ti-timeline me-2"></i>Crisis Timeline</h3>';
    echo '<div class="btn-group btn-group-sm" role="group" aria-label="Filter timeline entries">';
    $filters = [
        'all'                           => 'All',
        TimelineEntry::TYPE_DECISION    => 'Decisions',
        TimelineEntry::TYPE_ACTION_ITEM => 'Actions',
        TimelineEntry::TYPE_COMMS       => 'Comms',
        TimelineEntry::TYPE_DYNATRACE   => 'Dynatrace',
    ];
    foreach ($filters as $filterKey => $filterLabel) {
        $activeClass = $filterKey === 'all' ? ' active' : '';
        $pressed = $filterKey === 'all' ? 'true' : 'false';
        echo '<button type="button" class="btn btn-outline-secondary' . $activeClass . '" data-warroom-filter="' . $e($filterKey) . '" aria-pressed="' . $pressed . '">' . $e($filterLabel) . '</button>';
    }
    echo '</div>';
    echo '</div>';

    echo '<div class="card-body">';
    echo '<ul class="list-group list-group-flush warroom-timeline-list" data-warroom-timeline="' . $focusedId . '">';
    if ($focusedEntries === []) {
        echo '<li class="list-group-item text-muted">No timeline entries recorded yet.</li>';
    } else {
        foreach ($focusedEntries as $entry) {
            $type = (string) ($entry['type'] ?? TimelineEntry::TYPE_UPDATE);
            $visibility = (string) ($entry['visibility'] ?? TimelineEntry::VISIBILITY_INTERNAL);
            $visClass = $visibility === TimelineEntry::VISIBILITY_PUBLIC ? 'bg-info-lt' : 'bg-secondary-lt';
            echo '<li class="list-group-item warroom-timeline-item d-flex align-items-start gap-2" data-entry-type="' . $e($type) . '" data-visibility="' . $e($visibility) . '">';
            echo '<i class="' . $e($timelineIcon($type)) . ' mt-1 text-primary"></i>';
            echo '<div class="flex-fill">';
            echo '<div class="d-flex flex-wrap align-items-center gap-2 mb-1">';
            echo '<span class="badge bg-primary-lt">' . $e($type) . '</span>';
            echo '<span class="badge ' . $e($visClass) . '">' . $e($visibility) . '</span>';
            echo '<span class="text-muted small">' . $e((string) ($entry['created_at'] ?? '')) . ' UTC</span>';
            echo '</div>';
            echo '<div>' . $e((string) ($entry['message'] ?? '')) . '</div>';
            echo '</div>';
            echo '</li>';
        }
    }
    echo '</ul>';
    echo '</div>';
    echo '</div>';

    // Stakeholder Template Preview & Blameless Post-Mortem Export
    $templateStatus = in_array((string) $focusedIncident['status'], CommTemplate::SUPPORTED_STATUSES, true)
        ? (string) $focusedIncident['status']
        : Incident::STATUS_INVESTIGATING;
    $preview = CommTemplate::render($templateStatus, $locale, [
        'title'               => (string) $focusedIncident['title'],
        'severity'            => (string) $focusedIncident['severity'],
        'services'            => $focusedServiceNames,
        'summary'             => (string) ($focusedIncident['summary'] ?? ''),
        'next_update_minutes' => (int) $focusedCadence['interval_minutes'],
        'status_url'          => '/plugins/warroom/front/status.php',
    ]);

    echo '<div class="row row-cards mb-3">';
    echo '<div class="col-lg-7"><div class="card h-100">';
    echo '<div class="card-header d-flex align-items-center justify-content-between">';
    echo '<h3 class="card-title"><i class="ti ti-mail-fast me-2"></i>Customer-Safe Stakeholder Update (' . $e(strtoupper($locale)) . ')</h3>';
    echo '<div class="btn-group btn-group-sm">';
    echo '<a class="btn btn-outline-secondary' . ($locale === 'en' ? ' active' : '') . '" href="?incident_id=' . $focusedId . '&amp;lang=en">EN</a>';
    echo '<a class="btn btn-outline-secondary' . ($locale === 'fr' ? ' active' : '') . '" href="?incident_id=' . $focusedId . '&amp;lang=fr">FR</a>';
    echo '</div></div>';
    echo '<div class="card-body">';
    echo '<div class="mb-2"><strong>Subject:</strong> ' . $e($preview['subject']) . '</div>';
    echo '<pre class="warroom-template-preview mb-0">' . $e($preview['body']) . '</pre>';
    echo '</div></div></div>';

    echo '<div class="col-lg-5"><div class="card h-100">';
    echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-file-export me-2"></i>Blameless Post-Mortem Export</h3></div>';
    echo '<div class="card-body">';
    echo '<p class="text-muted small">Exports include Executive Summary, MTTD/MTTA/MTTR metrics, Chronological Redacted Timeline, 5-Whys Contributing Factors, Action Items, and What Went Well. External exports strictly strip internal notes and redact secrets/PII.</p>';
    echo '<div class="d-grid gap-2">';
    echo '<a class="btn btn-primary" href="?incident_id=' . $focusedId . '&amp;export=md&amp;audience=external"><i class="ti ti-markdown me-1"></i>Download External Markdown</a>';
    echo '<a class="btn btn-outline-primary" href="?incident_id=' . $focusedId . '&amp;export=json&amp;audience=external"><i class="ti ti-braces me-1"></i>Download External JSON</a>';
    echo '<a class="btn btn-outline-secondary" href="?incident_id=' . $focusedId . '&amp;export=md&amp;audience=internal"><i class="ti ti-file-text me-1"></i>Download Internal Markdown</a>';
    echo '</div>';
    echo '</div></div></div>';
    echo '</div>';
}

// Ecosystem Integrations Strip
echo '<div class="card">';
echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-plug me-2"></i>Ecosystem Bridges (Fail-Open)</h3></div>';
echo '<div class="card-body d-flex flex-wrap gap-2">';
foreach ($integrations as $pluginName => $isAvailable) {
    $badgeCls = $isAvailable ? 'bg-success-lt text-success' : 'bg-secondary-lt text-muted';
    $stateLabel = $isAvailable ? 'Connected' : 'Standby';
    echo '<span class="badge ' . $e($badgeCls) . ' py-2 px-3"><i class="ti ti-plug-connected me-1"></i>' . $e($pluginName) . ': ' . $e($stateLabel) . '</span>';
}
echo '</div></div>';

echo '</div>';

\Html::footer();
