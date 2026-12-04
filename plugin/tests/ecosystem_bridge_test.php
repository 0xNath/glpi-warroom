<?php

/**
 * Unit tests for fail-open EcosystemBridge integrations:
 * glpi-oncall, glpi-chatbridge, glpi-realtime, glpi-siem-bridge, and glpi-cmdb-drift.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GlpiPlugin\Warroom\EcosystemBridge;
use GlpiPlugin\Warroom\Incident;
use GlpiPlugin\Warroom\RealtimeBridge;
use GlpiPlugin\Warroom\TimelineEntry;

// 1. Default fail-open behavior when no optional plugins are installed
$emptyBridge = new EcosystemBridge();
check($emptyBridge->suggestOnCallCommander(0, 'Billing API') === null, 'glpi-oncall fails open to null when absent');

$emptyBlast = $emptyBridge->blastStakeholderUpdate(
    ['id' => 1, 'severity' => Incident::SEVERITY_SEV1, 'status' => Incident::STATUS_INVESTIGATING],
    'Update',
    'Body with password=Secret123!',
    ['#incidents'],
);
check($emptyBlast['sent'] === false, 'glpi-chatbridge fails open to sent=false when absent');
check($emptyBlast['redacted'] === true && !str_contains($emptyBlast['body'], 'Secret123!'), 'chatbridge still scrubs body even when absent');

check(
    $emptyBridge->streamTimelineEntry(1, ['id' => 10, 'type' => TimelineEntry::TYPE_DECISION, 'message' => 'Failover']) === false,
    'glpi-realtime timeline stream fails open to false when absent',
);
check(
    $emptyBridge->logSeverityTransition(1, Incident::SEVERITY_SEV2, Incident::SEVERITY_SEV1, 5, 'Customer impact escalated') === false,
    'glpi-siem-bridge fails open to false when absent',
);
$emptyDrift = $emptyBridge->findImpactedCmdbDrift(['Billing API'], 0);
check($emptyDrift['available'] === false && $emptyDrift['drifts'] === [], 'glpi-cmdb-drift fails open when absent');

// 2. Full connected integrations via injected adapters
$publishedRealtime = [];
$realtime = new RealtimeBridge(static function (string $channel, string $json) use (&$publishedRealtime): bool {
    $publishedRealtime[] = ['channel' => $channel, 'payload' => json_decode($json, true)];
    return true;
});

$chatDispatched = [];
$siemEvents = [];

$bridge = new EcosystemBridge(
    realtime: $realtime,
    oncallProvider: static fn (int $entityId, ?string $svc): array => [
        'users_id' => 42,
        'name'     => 'Nadia SRE',
        'schedule' => 'Tier-1 Primary (' . ($svc ?? 'Global') . ')',
    ],
    chatbridgeSender: static function (array $payload) use (&$chatDispatched): bool {
        $chatDispatched[] = $payload;
        return true;
    },
    siemLogger: static function (array $event) use (&$siemEvents): bool {
        $siemEvents[] = $event;
        return true;
    },
    cmdbDriftProvider: static fn (array $services, int $entityId): array => [
        [
            'service'     => $services[0],
            'ci_name'     => 'haproxy-eu-01',
            'drift_type'  => 'tls_cipher_change',
            'severity'    => 'high',
            'detected_at' => '2026-12-04 07:55:00',
        ],
    ],
);

// glpi-oncall
$commander = $bridge->suggestOnCallCommander(0, 'Billing API');
check($commander !== null && $commander['users_id'] === 42, 'glpi-oncall returns commander users_id');
check($commander !== null && $commander['name'] === 'Nadia SRE', 'glpi-oncall returns commander name');
check($commander !== null && $commander['source'] === 'glpi-oncall', 'glpi-oncall source tagged');

// glpi-chatbridge with secret scrubbing
$blast = $bridge->blastStakeholderUpdate(
    ['id' => 7, 'severity' => Incident::SEVERITY_SEV1, 'status' => Incident::STATUS_IDENTIFIED, 'entities_id' => 0],
    '[SEV1] Outage on 10.10.1.2',
    'Investigating issue reported by user@corp.example with token ghp_abcdef1234567890abcdef1234567890',
    ['#warroom', '#exec-status'],
);
check($blast['sent'] === true, 'glpi-chatbridge sent update');
check($blast['redacted'] === true, 'glpi-chatbridge flagged redaction');
check(count($chatDispatched) === 1, 'chatbridge adapter invoked once');
check(!str_contains((string) $chatDispatched[0]['subject'], '10.10.1.2'), 'IP scrubbed before chatbridge dispatch');
check(!str_contains((string) $chatDispatched[0]['body'], 'user@corp.example'), 'email scrubbed before chatbridge dispatch');
check(!str_contains((string) $chatDispatched[0]['body'], 'ghp_abcdef1234567890abcdef1234567890'), 'token scrubbed before chatbridge dispatch');

// glpi-realtime timeline streaming
$streamed = $bridge->streamTimelineEntry(7, [
    'id'         => 99,
    'type'       => TimelineEntry::TYPE_COMMS,
    'visibility' => TimelineEntry::VISIBILITY_PUBLIC,
    'message'    => 'Public update without user@corp.example',
    'created_at' => '2026-12-04 09:00:00',
]);
check($streamed === true, 'glpi-realtime streamed timeline entry');
check(count($publishedRealtime) === 1, 'realtime publisher called once');
check(($publishedRealtime[0]['payload']['event'] ?? '') === RealtimeBridge::EVENT_TIMELINE_ENTRY, 'realtime event is warroom:timeline_entry');
check(!str_contains((string) ($publishedRealtime[0]['payload']['data']['message'] ?? ''), 'user@corp.example'), 'public streamed timeline entry scrubbed');

// glpi-siem-bridge severity transition logging
$logged = $bridge->logSeverityTransition(
    7,
    Incident::SEVERITY_SEV2,
    Incident::SEVERITY_SEV1,
    42,
    'Escalated after node 10.1.2.3 failed',
    '2026-12-04T09:05:00Z',
);
check($logged === true, 'glpi-siem-bridge logged severity transition');
check(count($siemEvents) === 1, 'siem adapter invoked once');
check(($siemEvents[0]['event_type'] ?? '') === 'warroom.severity_transition', 'SIEM event_type set');
check(($siemEvents[0]['from_severity'] ?? '') === 'sev2' && ($siemEvents[0]['to_severity'] ?? '') === 'sev1', 'SIEM from/to severities recorded');
check(!str_contains((string) ($siemEvents[0]['reason'] ?? ''), '10.1.2.3'), 'SIEM reason scrubbed');

// glpi-cmdb-drift
$drift = $bridge->findImpactedCmdbDrift(['Billing API'], 0);
check($drift['available'] === true, 'glpi-cmdb-drift available');
check(count($drift['drifts']) === 1, 'one CMDB drift linked');
check(($drift['drifts'][0]['ci_name'] ?? '') === 'haproxy-eu-01', 'CMDB drift CI name preserved');

// integrationStatus()
$status = $bridge->integrationStatus();
check($status['glpi-oncall'] === true, 'status reports glpi-oncall connected');
check($status['glpi-chatbridge'] === true, 'status reports glpi-chatbridge connected');
check($status['glpi-siem-bridge'] === true, 'status reports glpi-siem-bridge connected');
check($status['glpi-cmdb-drift'] === true, 'status reports glpi-cmdb-drift connected');

// 3. Throwing adapters MUST still fail open cleanly
$faultyBridge = new EcosystemBridge(
    realtime: new RealtimeBridge(static function (): bool {
        throw new \RuntimeException('Valkey down');
    }),
    oncallProvider: static function (): array {
        throw new \RuntimeException('Oncall DB timeout');
    },
    chatbridgeSender: static function (): bool {
        throw new \RuntimeException('Slack webhook 503');
    },
    siemLogger: static function (): bool {
        throw new \RuntimeException('SIEM unreachable');
    },
    cmdbDriftProvider: static function (): array {
        throw new \RuntimeException('CMDB drift error');
    },
);
check($faultyBridge->suggestOnCallCommander() === null, 'throwing oncall provider fails open');
check($faultyBridge->blastStakeholderUpdate(['id' => 1], 'Subj', 'Body')['sent'] === false, 'throwing chatbridge fails open');
check($faultyBridge->streamTimelineEntry(1, ['message' => 'test']) === false, 'throwing realtime fails open');
check($faultyBridge->logSeverityTransition(1, 'sev2', 'sev1') === false, 'throwing siem logger fails open');
check($faultyBridge->findImpactedCmdbDrift(['ERP'])['available'] === false, 'throwing cmdb drift fails open');

finishSuite('ecosystem_bridge_test');
