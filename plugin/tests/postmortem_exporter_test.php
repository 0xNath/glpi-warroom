<?php

/**
 * Unit tests for Blameless Post-Mortem Exporter (Markdown & JSON):
 * MTTD/MTTA/MTTR metrics, 5-Whys, owned/dated action items, What Went Well,
 * and strict zero-leak guarantee for external summaries.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GlpiPlugin\Warroom\Incident;
use GlpiPlugin\Warroom\InMemoryStorage;
use GlpiPlugin\Warroom\PostmortemExporter;
use GlpiPlugin\Warroom\Service;
use GlpiPlugin\Warroom\TimelineEntry;

$storage = new InMemoryStorage();
$services = new Service($storage);
$incidents = new Incident($storage);
$exporter = new PostmortemExporter($storage);

$svc = $services->create('ERP Billing', 0, true);
$inc = $incidents->create(
    title: 'ERP Billing Outage',
    summary: 'Invoice processing stalled for EU customers; escalated by ops@corp.example from 10.99.1.5.',
    severity: Incident::SEVERITY_SEV1,
    entitiesId: 0,
    isRecursive: true,
    problemsId: 777,
    ticketsId: 888,
    serviceIds: [(int) $svc['id']],
    createdBy: 1,
    startedAt: '2026-12-04 08:10:00',
);
$incId = (int) $inc['id'];

// Pre-start Dynatrace alert at 08:05:00 => MTTD = 5m
$incidents->timeline()->add(
    $incId,
    'Dynatrace detected 5xx spike on ERP cluster 10.99.1.5',
    TimelineEntry::TYPE_DYNATRACE,
    TimelineEntry::VISIBILITY_INTERNAL,
    0,
    '2026-12-04 08:05:00',
);

// Commander assigned at 08:14:00 => MTTA = 4m
$incidents->assignRole($incId, Incident::ROLE_COMMANDER, 1, 1, '2026-12-04 08:14:00');
$incidents->assignRole($incId, Incident::ROLE_TECH_LEAD, 2, 1, '2026-12-04 08:15:00');
$incidents->assignRole($incId, Incident::ROLE_COMMS_LEAD, 3, 1, '2026-12-04 08:16:00');
$incidents->assignRole($incId, Incident::ROLE_SCRIBE, 4, 1, '2026-12-04 08:17:00');

// Internal-only sensitive note (MUST NEVER appear in external exports!)
$incidents->timeline()->add(
    $incId,
    'INTERNAL_ONLY_SECRET_NOTE: DBA restarted node with password=ProdDbPassword42! and token ghp_secret1234567890abcdef123456',
    TimelineEntry::TYPE_DECISION,
    TimelineEntry::VISIBILITY_INTERNAL,
    2,
    '2026-12-04 08:25:00',
);

// Public stakeholder update
$incidents->timeline()->add(
    $incId,
    'Traffic rerouted to healthy standby cluster; monitoring recovery.',
    TimelineEntry::TYPE_COMMS,
    TimelineEntry::VISIBILITY_PUBLIC,
    3,
    '2026-12-04 08:40:00',
);

$incidents->markImpacted($incId, 101, null, '2026-12-04 08:20:00');
$incidents->markImpacted($incId, 102, null, '2026-12-04 08:22:00');
$incidents->setRootCause($incId, 'Connection pool exhaustion after connection string change password=LeakedPass123!', '2026-12-04 08:50:00');

// Resolved at 09:40:00 => MTTR = 1h 30m
$incidents->transition($incId, Incident::STATUS_RESOLVED, 'Service fully restored', 1, TimelineEntry::VISIBILITY_PUBLIC, '2026-12-04 09:40:00');

$options = [
    'user_directory'       => [1 => 'Alice', 2 => 'Bob', 3 => 'Claire', 4 => 'David'],
    'contributing_factors' => ['Pool limit was not auto-scaled under peak batch load'],
    'five_whys'            => [
        'Why 1: ERP Billing returned 503 errors.',
        'Why 2: Database connection pool reached 100% saturation.',
        'Why 3: Nightly invoice batch ran concurrently with peak user traffic.',
        'Why 4: No circuit breaker limited batch concurrency.',
        'Why 5: Load testing did not simulate combined batch + interactive peaks.',
    ],
    'action_items' => [
        [
            'title'    => 'Add connection pool saturation alert at 75%',
            'owner'    => 'Bob (SRE)',
            'due_date' => '2026-12-12',
            'status'   => 'in_progress',
        ],
        [
            'title'         => 'INTERNAL_ACTION_ONLY: Audit vault credentials for alice@corp.example',
            'owner'         => 'SecOps',
            'due_date'      => '2026-12-08',
            'status'        => 'open',
            'internal_only' => true,
        ],
    ],
    'what_went_well' => [
        'Dynatrace alerted within 5 minutes of anomaly onset.',
        'Stakeholder cadence stayed on track throughout the crisis.',
    ],
    'internal_notes' => 'PRIVATE_INTERNAL_MEMO: Discuss vendor SLA credits internally.',
];

// 1. Internal Markdown export
$internalMd = $exporter->exportMarkdown($incId, $options);
check(str_contains($internalMd, '# Blameless Post-Mortem: ERP Billing Outage'), 'internal MD has title');
check(str_contains($internalMd, '| MTTD (Mean Time To Detect) | 5m |'), 'MTTD calculated as 5m');
check(str_contains($internalMd, '| MTTA (Mean Time To Acknowledge) | 4m |'), 'MTTA calculated as 4m');
check(str_contains($internalMd, '| MTTR (Mean Time To Resolve) | 1h 30m |'), 'MTTR calculated as 1h 30m');
check(str_contains($internalMd, '**Scribe**: David'), 'ICS Scribe role rendered');
check(str_contains($internalMd, '## Contributing Factors & 5-Whys Analysis'), '5-Whys section present');
check(str_contains($internalMd, '5. **Why 5**:'), 'all 5 Whys rendered');
check(str_contains($internalMd, '| Add connection pool saturation alert at 75% | Bob (SRE) | 2026-12-12 | in_progress |'), 'action item with owner and due date rendered');
check(str_contains($internalMd, '## What Went Well'), 'What Went Well section present');
check(str_contains($internalMd, 'PRIVATE_INTERNAL_MEMO'), 'internal MD includes internal notes');
check(!str_contains($internalMd, 'ProdDbPassword42!'), 'internal MD still redacts raw passwords');
check(!str_contains($internalMd, 'LeakedPass123!'), 'internal MD redacts root cause password');
check(!str_contains($internalMd, 'ops@corp.example'), 'internal MD redacts email');

// 2. External Markdown export — ZERO internal notes or raw secrets leak!
$externalMd = $exporter->exportExternalMarkdown($incId, $options);
check(str_contains($externalMd, 'External (Customer-Safe)'), 'external MD labeled customer-safe');
check(!str_contains($externalMd, 'INTERNAL_ONLY_SECRET_NOTE'), 'external MD excludes internal timeline entries');
check(!str_contains($externalMd, 'PRIVATE_INTERNAL_MEMO'), 'external MD excludes internal_notes');
check(!str_contains($externalMd, 'INTERNAL_ACTION_ONLY'), 'external MD excludes internal_only action items');
check(!str_contains($externalMd, 'ProdDbPassword42!'), 'external MD leaks zero passwords');
check(!str_contains($externalMd, 'ghp_secret1234567890abcdef123456'), 'external MD leaks zero tokens');
check(!str_contains($externalMd, '10.99.1.5'), 'external MD leaks zero IPv4 addresses');
check(!str_contains($externalMd, 'ops@corp.example'), 'external MD leaks zero emails');
check(str_contains($externalMd, 'Traffic rerouted to healthy standby cluster'), 'external MD keeps public timeline entries');
check(str_contains($externalMd, 'Add connection pool saturation alert at 75%'), 'external MD keeps public action items');
check(str_contains($externalMd, 'Engineering Team'), 'external MD anonymizes internal action item owners');

// 3. External JSON export — valid JSON, schema v0.2.0, zero leaks
$externalJson = $exporter->exportExternalJson($incId, $options);
$decoded = json_decode($externalJson, true);
check(is_array($decoded), 'external JSON is valid JSON');
check(($decoded['schema_version'] ?? '') === '0.2.0', 'JSON schema_version is 0.2.0');
check(($decoded['blameless'] ?? false) === true, 'JSON flagged blameless');
check(($decoded['audience'] ?? '') === PostmortemExporter::AUDIENCE_EXTERNAL, 'JSON audience is external');
check(($decoded['metrics']['mttd_seconds'] ?? null) === 300, 'JSON MTTD is 300s');
check(($decoded['metrics']['mtta_seconds'] ?? null) === 240, 'JSON MTTA is 240s');
check(($decoded['metrics']['mttr_seconds'] ?? null) === 5400, 'JSON MTTR is 5400s');
check(!isset($decoded['internal_notes']), 'external JSON omits internal_notes key');
check(array_key_exists('problems_id', $decoded['incident']) && $decoded['incident']['problems_id'] === null, 'external JSON strips internal Problem ID');
check(array_key_exists('tickets_id', $decoded['incident']) && $decoded['incident']['tickets_id'] === null, 'external JSON strips internal Ticket ID');
check(!str_contains($externalJson, 'INTERNAL_ONLY_SECRET_NOTE'), 'external JSON contains zero internal timeline entries');
check(!str_contains($externalJson, 'LeakedPass123!'), 'external JSON contains zero raw secrets');
check(count($decoded['five_whys']) === 5, 'JSON contains all 5 Whys');
check(count($decoded['what_went_well']) === 2, 'JSON contains What Went Well items');

// Invalid audience rejected
checkThrows(\InvalidArgumentException::class, static fn () => $exporter->buildReport($incId, ['audience' => 'secret']), 'invalid audience rejected');

finishSuite('postmortem_exporter_test');
