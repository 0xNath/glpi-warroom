<?php

/**
 * Unit tests for stakeholder communication cadence (CommCadence)
 * and FR/EN secret-scrubbed status templates (CommTemplate).
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GlpiPlugin\Warroom\CommCadence;
use GlpiPlugin\Warroom\CommTemplate;
use GlpiPlugin\Warroom\Incident;
use GlpiPlugin\Warroom\InMemoryStorage;
use GlpiPlugin\Warroom\TimelineEntry;

// 1. Default cadence intervals (SEV1: 15m, SEV2: 30m, SEV3: 60m)
$cadence = new CommCadence();
check($cadence->getIntervalMinutes(Incident::SEVERITY_SEV1) === 15, 'SEV1 default interval is 15 minutes');
check($cadence->getIntervalMinutes(Incident::SEVERITY_SEV2) === 30, 'SEV2 default interval is 30 minutes');
check($cadence->getIntervalMinutes(Incident::SEVERITY_SEV3) === 60, 'SEV3 default interval is 60 minutes');

// 2. Deterministic status evaluation: on_track -> due_soon -> overdue (SEV1 = 15m, due_soon <= 3m)
$onTrack = $cadence->evaluate(Incident::SEVERITY_SEV1, '2026-12-04 10:00:00', '2026-12-04 10:08:00');
check($onTrack['status'] === CommCadence::STATUS_ON_TRACK, 'SEV1 at +8m is on_track');
check($onTrack['remaining_minutes'] === 7, 'SEV1 at +8m has 7 minutes remaining');
check($onTrack['overdue_minutes'] === 0, 'on_track has 0 overdue minutes');
check($onTrack['next_due_at'] === '2026-12-04 10:15:00', 'next_due_at is +15m');

$dueSoon = $cadence->evaluate(Incident::SEVERITY_SEV1, '2026-12-04 10:00:00', '2026-12-04 10:13:00');
check($dueSoon['status'] === CommCadence::STATUS_DUE_SOON, 'SEV1 at +13m (2m left) is due_soon');
check($dueSoon['remaining_minutes'] === 2, 'SEV1 at +13m has 2 minutes remaining');

$overdue = $cadence->evaluate(Incident::SEVERITY_SEV1, '2026-12-04 10:00:00', '2026-12-04 10:21:00');
check($overdue['status'] === CommCadence::STATUS_OVERDUE, 'SEV1 at +21m is overdue');
check($overdue['remaining_minutes'] === 0, 'overdue has 0 remaining minutes');
check($overdue['overdue_minutes'] === 6, 'SEV1 at +21m is 6 minutes overdue');

// SEV2 (30m) & SEV3 (60m)
$sev2DueSoon = $cadence->evaluate(Incident::SEVERITY_SEV2, '2026-12-04 10:00:00', '2026-12-04 10:26:00');
check($sev2DueSoon['status'] === CommCadence::STATUS_DUE_SOON, 'SEV2 at +26m (4m left) is due_soon');

$sev3OnTrack = $cadence->evaluate(Incident::SEVERITY_SEV3, '2026-12-04 10:00:00', '2026-12-04 10:35:00');
check($sev3OnTrack['status'] === CommCadence::STATUS_ON_TRACK, 'SEV3 at +35m (25m left) is on_track');

// 3. Custom configurable intervals
$customCadence = new CommCadence([Incident::SEVERITY_SEV1 => 10, Incident::SEVERITY_SEV2 => 20]);
check($customCadence->getIntervalMinutes(Incident::SEVERITY_SEV1) === 10, 'custom SEV1 interval applied');
check($customCadence->getIntervalMinutes(Incident::SEVERITY_SEV2) === 20, 'custom SEV2 interval applied');
check($customCadence->getIntervalMinutes(Incident::SEVERITY_SEV3) === 60, 'unmodified SEV3 stays default 60m');

$customOverdue = $customCadence->evaluate(Incident::SEVERITY_SEV1, '2026-12-04 10:00:00', '2026-12-04 10:12:00');
check($customOverdue['status'] === CommCadence::STATUS_OVERDUE, 'custom 10m SEV1 overdue at +12m');

// Validation
checkThrows(\InvalidArgumentException::class, static fn () => new CommCadence(['sev9' => 10]), 'invalid severity rejected');
checkThrows(\InvalidArgumentException::class, static fn () => new CommCadence([Incident::SEVERITY_SEV1 => 0]), 'zero interval rejected');

// 4. evaluateForIncident ignores internal notes and tracks public/comms updates
$storage = new InMemoryStorage();
$incidents = new Incident($storage);
$inc = $incidents->create(
    title: 'Checkout API Latency',
    severity: Incident::SEVERITY_SEV1,
    startedAt: '2026-12-04 10:00:00',
);
$incId = (int) $inc['id'];
// Internal note at 10:12 must NOT reset external cadence
$incidents->timeline()->add($incId, 'Internal debug log', TimelineEntry::TYPE_UPDATE, TimelineEntry::VISIBILITY_INTERNAL, 1, '2026-12-04 10:12:00');
$entries = $incidents->timeline()->listForIncident($incId);
$evalBeforeComms = $cadence->evaluateForIncident($inc, $entries, '2026-12-04 10:17:00');
check($evalBeforeComms['status'] === CommCadence::STATUS_OVERDUE, 'internal note does not reset external cadence');

// Public comms entry at 10:18 resets cadence
$incidents->timeline()->add($incId, 'External status update sent', TimelineEntry::TYPE_COMMS, TimelineEntry::VISIBILITY_PUBLIC, 2, '2026-12-04 10:18:00');
$entries = $incidents->timeline()->listForIncident($incId);
$evalAfterComms = $cadence->evaluateForIncident($inc, $entries, '2026-12-04 10:23:00');
check($evalAfterComms['status'] === CommCadence::STATUS_ON_TRACK, 'public comms resets cadence to on_track');
check($evalAfterComms['remaining_minutes'] === 10, '10 minutes remaining after 10:18 comms at 10:23');

// Resolved incident is never flagged overdue
$resolvedInc = $incidents->transition($incId, Incident::STATUS_RESOLVED, 'Restored', 1, TimelineEntry::VISIBILITY_PUBLIC, '2026-12-04 10:25:00');
$evalResolved = $cadence->evaluateForIncident($resolvedInc, $entries, '2026-12-04 12:00:00');
check($evalResolved['is_active'] === false && $evalResolved['status'] === CommCadence::STATUS_ON_TRACK, 'resolved incident not flagged overdue');

// 5. CommTemplate EN & FR rendering + secret/PII scrubbing
foreach (CommTemplate::SUPPORTED_LOCALES as $loc) {
    foreach (CommTemplate::SUPPORTED_STATUSES as $st) {
        $tpl = CommTemplate::render($st, $loc, [
            'title'               => 'SSO Login Outage',
            'severity'            => Incident::SEVERITY_SEV1,
            'services'            => ['Corporate SSO', 'GLPI Portal'],
            'summary'             => 'Authentication failures affecting web logins.',
            'next_update_minutes' => 15,
            'status_url'          => 'https://status.example.org/warroom',
        ]);
        check($tpl['locale'] === $loc && $tpl['status'] === $st, "template rendered for {$loc}/{$st}");
        check(str_contains($tpl['subject'], 'SEV1'), "subject contains severity for {$loc}/{$st}");
        check(str_contains($tpl['body'], 'Corporate SSO, GLPI Portal'), "body lists services for {$loc}/{$st}");
        check($tpl['redacted'] === false, "clean template not flagged redacted for {$loc}/{$st}");
    }
}

// French specific phrasing check
$frIdentified = CommTemplate::render(Incident::STATUS_IDENTIFIED, CommTemplate::LOCALE_FR, [
    'title'               => 'Panne Paiement',
    'severity'            => Incident::SEVERITY_SEV1,
    'services'            => ['Paiement CB'],
    'workaround'          => 'Utiliser le virement SEPA',
    'next_update_minutes' => 15,
]);
check(str_contains($frIdentified['subject'], 'Cause identifiée'), 'FR subject uses French status label');
check(str_contains($frIdentified['body'], 'Contournement : Utiliser le virement SEPA'), 'FR body includes workaround');
check(str_contains($frIdentified['body'], 'Prochain point : sous 15 minutes.'), 'FR body includes cadence');

// Secret & PII scrubbing check on customer-facing templates
$dirty = CommTemplate::render(Incident::STATUS_INVESTIGATING, CommTemplate::LOCALE_EN, [
    'title'      => 'API Error on 10.20.30.40',
    'severity'   => Incident::SEVERITY_SEV1,
    'services'   => ['Core API'],
    'summary'    => 'Reported by bob.smith@corp.example with token ghp_1234567890abcdef1234567890abcdef1234 and password=TopSecret99!',
    'impact'     => 'Failures against key AKIAIOSFODNN7EXAMPLE',
]);
check($dirty['redacted'] === true, 'dirty template flagged as redacted');
check(!str_contains($dirty['subject'], '10.20.30.40'), 'IP scrubbed from subject');
check(!str_contains($dirty['body'], 'bob.smith@corp.example'), 'email scrubbed from body');
check(!str_contains($dirty['body'], 'ghp_1234567890abcdef1234567890abcdef1234'), 'GitHub PAT scrubbed from body');
check(!str_contains($dirty['body'], 'TopSecret99!'), 'password scrubbed from body');
check(!str_contains($dirty['body'], 'AKIAIOSFODNN7EXAMPLE'), 'AWS key scrubbed from body');
check(str_contains($dirty['body'], '[REDACTED:EMAIL]'), 'redaction placeholder inserted');

// Template validation
checkThrows(\InvalidArgumentException::class, static fn () => CommTemplate::render('postmortem', 'en'), 'unsupported status rejected');
checkThrows(\InvalidArgumentException::class, static fn () => CommTemplate::render('investigating', 'de'), 'unsupported locale rejected');

finishSuite('comm_cadence_test');
