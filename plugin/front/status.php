<?php

/**
 * Internal Business Services & Major Incident Status Page.
 *
 * Scoped to the logged-in user's active GLPI entities (including recursive parent entities).
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

use GlpiPlugin\Warroom\Banner;
use GlpiPlugin\Warroom\DbStorage;
use GlpiPlugin\Warroom\Incident;
use GlpiPlugin\Warroom\Service;
use GlpiPlugin\Warroom\TimelineEntry;

include __DIR__ . '/../../../inc/includes.php';

\Session::checkLoginUser();

$userId = (int) \Session::getLoginUserID();
$activeEntities = plugin_warroom_active_entities();
$ancestorEntities = plugin_warroom_ancestor_entities($activeEntities);

$storage = new DbStorage();
$serviceMgr = new Service($storage);
$incidentMgr = new Incident($storage);
$timelineMgr = new TimelineEntry($storage);
$bannerMgr = new Banner($storage);

$services = $serviceMgr->listForEntities($activeEntities, $ancestorEntities);
$activeIncidents = $incidentMgr->listActiveForEntities($activeEntities, $ancestorEntities);
$allIncidents = $incidentMgr->listForEntities($activeEntities, $ancestorEntities);
$resolvedIncidents = array_values(array_filter(
    $allIncidents,
    static fn (array $inc): bool => !Incident::isActive($inc),
));

$enrichedServices = $serviceMgr->withEffectiveStatuses($services, $activeIncidents);
$overallStatus = Service::aggregateStatus($enrichedServices);
$banners = $bannerMgr->buildForUser($userId, $activeEntities, $ancestorEntities);
$csrf = (!defined('GLPI_VERSION') || version_compare((string) GLPI_VERSION, '12.0.0', '<'))
    && method_exists('Session', 'getNewCSRFToken')
    ? (string) \Session::getNewCSRFToken()
    : '';

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

\Html::header('Service Status — War Room', $_SERVER['PHP_SELF'] ?? '', 'helpdesk', 'warroom');

echo '<div class="warroom-status-page">';
echo '<section class="warroom-overall warroom-status-' . $e($overallStatus) . '">';
echo '<h1>Internal Service Status</h1>';
echo '<p class="warroom-overall-label">Current status: <strong>' . $e(Service::statusLabel($overallStatus)) . '</strong></p>';
echo '</section>';

if ($banners !== []) {
    echo '<section class="warroom-section">';
    echo '<h2>Active Major Incidents</h2>';
    echo $bannerMgr->renderHtml($banners, '/plugins/warroom/ajax/impacted.php', '/plugins/warroom/front/status.php', $csrf);

    foreach ($activeIncidents as $inc) {
        $incId = (int) $inc['id'];
        $publicUpdates = $timelineMgr->listForIncident($incId, TimelineEntry::VISIBILITY_PUBLIC);
        if ($publicUpdates === []) {
            continue;
        }
        echo '<div class="warroom-incident-timeline">';
        echo '<h3>Updates for ' . $e((string) $inc['title']) . '</h3>';
        echo '<ul>';
        foreach ($publicUpdates as $entry) {
            echo '<li><time>' . $e((string) $entry['created_at']) . ' UTC</time> — ' . $e((string) $entry['message']) . '</li>';
        }
        echo '</ul>';
        echo '</div>';
    }
    echo '</section>';
}

echo '<section class="warroom-section">';
echo '<h2>Business Services</h2>';
if ($enrichedServices === []) {
    echo '<p>No business services configured for your active entity.</p>';
} else {
    echo '<ul class="warroom-service-list">';
    foreach ($enrichedServices as $svc) {
        $eff = (string) $svc['effective_status'];
        echo '<li class="warroom-service-item warroom-status-' . $e($eff) . '">';
        echo '<div><strong>' . $e((string) $svc['name']) . '</strong>';
        if ((string) ($svc['description'] ?? '') !== '') {
            echo '<div class="warroom-service-desc">' . $e((string) $svc['description']) . '</div>';
        }
        echo '</div>';
        echo '<span class="warroom-service-pill">' . $e(Service::statusLabel($eff)) . '</span>';
        echo '</li>';
    }
    echo '</ul>';
}
echo '</section>';

if ($resolvedIncidents !== []) {
    echo '<section class="warroom-section">';
    echo '<h2>Recent Resolved Incidents</h2>';
    echo '<ul class="warroom-resolved-list">';
    foreach (array_slice($resolvedIncidents, 0, 10) as $inc) {
        echo '<li>';
        echo '<strong>' . $e((string) $inc['title']) . '</strong> ';
        echo '<span>(' . $e((string) $inc['started_at']) . ' → ' . $e((string) ($inc['resolved_at'] ?? 'N/A')) . ' UTC)</span> ';
        echo '— ' . (int) ($inc['impact_count'] ?? 0) . ' impacted, ' . (int) ($inc['deflected_tickets_count'] ?? 0) . ' tickets deflected';
        echo '</li>';
    }
    echo '</ul>';
    echo '</section>';
}

echo '</div>';

\Html::footer();
