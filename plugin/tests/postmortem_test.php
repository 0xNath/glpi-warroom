<?php

/**
 * Unit tests for Post-Mortem Markdown export, built-in secret & RGPD redaction,
 * and glpi-hive (ai:jobs) pre-redacted AI drafting enqueue.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GlpiPlugin\Warroom\Incident;
use GlpiPlugin\Warroom\InMemoryStorage;
use GlpiPlugin\Warroom\PostMortem;
use GlpiPlugin\Warroom\Service;
use GlpiPlugin\Warroom\TimelineEntry;

$storage = new InMemoryStorage();
$services = new Service($storage);
$incidents = new Incident($storage);
$postMortem = new PostMortem($storage);

$svc = $services->create('Billing API', 0, true);
$inc = $incidents->create(
    title: 'Billing API Outage',
    summary: 'Requests from alice.dupont@corp.example failed with 500 against 10.42.8.15.',
    severity: Incident::SEVERITY_SEV1,
    entitiesId: 0,
    isRecursive: true,
    problemsId: 99,
    ticketsId: 505,
    serviceIds: [(int) $svc['id']],
    createdBy: 1,
    startedAt: '2026-12-03 14:00:00',
);
$incId = (int) $inc['id'];

$incidents->assignRole($incId, Incident::ROLE_COMMANDER, 1, 1, '2026-12-03 14:02:00');
$incidents->assignRole($incId, Incident::ROLE_TECH_LEAD, 2, 1, '2026-12-03 14:03:00');
$incidents->markImpacted($incId, 50, null, '2026-12-03 14:10:00');
$incidents->markImpacted($incId, 51, null, '2026-12-03 14:12:00');

$incidents->setRootCause(
    $incId,
    'Expired token password=SuperSecret123! and leaked key AKIAIOSFODNN7EXAMPLE with Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.abc123def456',
    '2026-12-03 14:40:00',
);

$incidents->timeline()->add(
    $incId,
    'Rotate ghp_1234567890abcdef1234567890abcdef1234 and add alert before expiry',
    TimelineEntry::TYPE_ACTION_ITEM,
    TimelineEntry::VISIBILITY_INTERNAL,
    2,
    '2026-12-03 14:45:00',
);

$incidents->transition($incId, Incident::STATUS_RESOLVED, 'New credentials deployed', 1, TimelineEntry::VISIBILITY_PUBLIC, '2026-12-03 15:30:00');

// 1. Generate structured Markdown post-mortem
$md = $postMortem->generateMarkdown(
    $incId,
    ['Document runbook in GLPI KB'],
    [1 => 'Claire Martin', 2 => 'Marc Leroy'],
);

check(str_contains($md, '# Post-Mortem: Billing API Outage'), 'Markdown title present');
check(str_contains($md, '| Duration | 1h 30m |'), 'duration calculated accurately (1h 30m)');
check(str_contains($md, '| Linked GLPI Problem | Problem #99 |'), 'linked Problem shown');
check(str_contains($md, '| Linked GLPI Ticket | Ticket #505 |'), 'linked Ticket shown');
check(str_contains($md, '| Impacted Services | Billing API |'), 'impacted service shown');
check(str_contains($md, '| Impacted Users | 2 |'), 'impact count shown');
check(str_contains($md, '| Deflected Tickets | 2 |'), 'deflected ticket count shown');
check(str_contains($md, '**Incident Commander**: Claire Martin'), 'commander resolved from user directory');
check(str_contains($md, '**Technical Lead**: Marc Leroy'), 'tech lead resolved from user directory');
check(str_contains($md, '**Communications Lead**: Unassigned'), 'unassigned role labeled');
check(str_contains($md, '- [ ] Document runbook in GLPI KB'), 'extra action item included');

// 2. Secret & RGPD redaction assertions
check(!str_contains($md, 'alice.dupont@corp.example'), 'email address redacted');
check(str_contains($md, '[REDACTED:EMAIL]'), 'email placeholder present');
check(!str_contains($md, '10.42.8.15'), 'IPv4 address redacted');
check(str_contains($md, '[REDACTED:IP]'), 'IP placeholder present');
check(!str_contains($md, 'SuperSecret123!'), 'password redacted');
check(str_contains($md, '[REDACTED:SECRET]'), 'secret placeholder present');
check(!str_contains($md, 'AKIAIOSFODNN7EXAMPLE'), 'AWS key redacted');
check(str_contains($md, '[REDACTED:AWS_KEY]'), 'AWS key placeholder present');
check(!str_contains($md, 'eyJhbGciOiJIUzI1NiJ9'), 'JWT redacted');
check(str_contains($md, '[REDACTED:JWT]'), 'JWT placeholder present');
check(!str_contains($md, 'ghp_1234567890abcdef1234567890abcdef1234'), 'GitHub PAT redacted');
check(str_contains($md, '[REDACTED:API_TOKEN]'), 'API token placeholder present');

// 3. glpi-hive (ai:jobs) drafting enqueue with pre-redacted context
$enqueued = [];
$hiveResult = $postMortem->requestAiDraft(
    $incId,
    static function (string $queue, array $job) use (&$enqueued): bool {
        $enqueued[] = ['queue' => $queue, 'job' => $job];
        return true;
    },
    '2026-12-03T16:00:00Z',
);

check($hiveResult['queued'] === true, 'AI draft job queued via enqueuer');
check($hiveResult['queue'] === 'ai:jobs', 'uses glpi-hive ai:jobs queue');
check(count($enqueued) === 1, 'one job enqueued');
check($enqueued[0]['job']['redacted'] === true, 'job flagged as redacted');
$promptCtx = (string) $enqueued[0]['job']['prompt_data']['markdown_context'];
check(!str_contains($promptCtx, 'SuperSecret123!') && !str_contains($promptCtx, 'alice.dupont@corp.example'), 'enqueued AI prompt contains zero raw secrets or emails');

// Fail-open when glpi-hive is not installed
$noHive = $postMortem->requestAiDraft($incId);
check($noHive['queued'] === false, 'fails open cleanly when glpi-hive is absent');

finishSuite('postmortem_test');
