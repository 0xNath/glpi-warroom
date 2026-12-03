<?php

/**
 * Authenticated AJAX endpoint for the 1-click "I'm impacted" Self-Service button.
 *
 * Subscribes the user to incident resolution updates and increments the deduplicated
 * impact & ticket-deflection counters, then broadcasts the update via glpi-realtime Valkey.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

use GlpiPlugin\Warroom\Banner;
use GlpiPlugin\Warroom\DbStorage;
use GlpiPlugin\Warroom\Incident;
use GlpiPlugin\Warroom\RealtimeBridge;
use GlpiPlugin\Warroom\Service;

include __DIR__ . '/../../../inc/includes.php';

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

\Session::checkLoginUser();

if (method_exists('Session', 'validateCSRF')) {
    \Session::validateCSRF($_POST);
}

$userId = (int) \Session::getLoginUserID();
$incidentId = (int) ($_POST['incident_id'] ?? 0);
$note = isset($_POST['note']) && is_string($_POST['note']) ? mb_substr(trim($_POST['note']), 0, 500) : null;

if ($userId <= 0 || $incidentId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid incident_id']);
    exit;
}

try {
    $storage = new DbStorage();
    $incidentMgr = new Incident($storage);
    $incident = $incidentMgr->find($incidentId);

    if ($incident === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Incident not found']);
        exit;
    }

    $activeEntities = plugin_warroom_active_entities();
    $ancestorEntities = plugin_warroom_ancestor_entities($activeEntities);
    if (!Service::isVisibleInEntities($incident, $activeEntities, $ancestorEntities)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Forbidden']);
        exit;
    }

    $result = $incidentMgr->markImpacted($incidentId, $userId, $note);

    // Broadcast live impact count update via glpi-realtime Valkey (fails open).
    if (!$result['already_impacted']) {
        $updated = $incidentMgr->find($incidentId);
        if ($updated !== null) {
            (new Banner($storage))->broadcast(RealtimeBridge::EVENT_IMPACT_UPDATED, $updated);
        }
    }

    echo json_encode([
        'ok'                      => true,
        'incident_id'             => $result['incident_id'],
        'already_impacted'        => $result['already_impacted'],
        'impact_count'            => $result['impact_count'],
        'deflected_tickets_count' => $result['deflected_tickets_count'],
    ]);
} catch (\DomainException $e) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (\Throwable $e) {
    error_log('[glpi-warroom] ajax/impacted.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Internal error']);
}
