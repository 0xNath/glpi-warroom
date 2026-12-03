<?php

/**
 * Unit tests for Major Incident lifecycle, GLPI Problem/Ticket links,
 * crisis roles (commander, comms_lead, tech_lead), and chronological timeline.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GlpiPlugin\Warroom\Incident;
use GlpiPlugin\Warroom\InMemoryStorage;
use GlpiPlugin\Warroom\TimelineEntry;

$storage = new InMemoryStorage();
$incidents = new Incident($storage);
$timeline = $incidents->timeline();

// 1. Creation with linked GLPI Problem & Ticket
$inc = $incidents->create(
    title: 'Core Database Failover Failure',
    summary: 'Primary PostgreSQL node unreachable',
    severity: Incident::SEVERITY_SEV1,
    entitiesId: 5,
    isRecursive: true,
    problemsId: 42,
    ticketsId: 1337,
    serviceIds: [1, 2],
    createdBy: 7,
    startedAt: '2026-12-03 08:00:00',
);

$incId = (int) $inc['id'];
check($incId === 1, 'incident created with id 1');
check($inc['status'] === Incident::STATUS_INVESTIGATING, 'initial status is investigating');
check($inc['problems_id'] === 42, 'linked GLPI Problem ID stored');
check($inc['tickets_id'] === 1337, 'linked GLPI Ticket ID stored');
check($inc['service_ids'] === [1, 2], 'impacted service IDs stored');
check(Incident::isActive($inc), 'investigating incident is active');

// Validation checks
checkThrows(\InvalidArgumentException::class, static fn () => $incidents->create(''), 'empty title rejected');
checkThrows(\InvalidArgumentException::class, static fn () => $incidents->create('Bad sev', '', 'sev9'), 'invalid severity rejected');
checkThrows(\InvalidArgumentException::class, static fn () => $incidents->create('Bad prob', '', Incident::SEVERITY_SEV2, 0, false, 0), 'non-positive Problem ID rejected');

// 2. Crisis roles assignment, replacement, and removal
$roles = $incidents->assignRole($incId, Incident::ROLE_COMMANDER, 10, 7, '2026-12-03 08:05:00');
check($roles[Incident::ROLE_COMMANDER]['users_id'] === 10, 'commander role assigned');

$roles = $incidents->assignRole($incId, Incident::ROLE_COMMS_LEAD, 11, 10, '2026-12-03 08:06:00');
$roles = $incidents->assignRole($incId, Incident::ROLE_TECH_LEAD, 12, 10, '2026-12-03 08:07:00');
check(count($roles) === 3, 'all three crisis roles assigned');

// Reassign tech_lead to user 15
$roles = $incidents->assignRole($incId, Incident::ROLE_TECH_LEAD, 15, 10, '2026-12-03 08:15:00');
check($roles[Incident::ROLE_TECH_LEAD]['users_id'] === 15, 'tech_lead cleanly reassigned');

checkThrows(
    \InvalidArgumentException::class,
    static fn () => $incidents->assignRole($incId, 'observer', 20),
    'unknown crisis role rejected',
);

check($incidents->removeRole($incId, Incident::ROLE_COMMS_LEAD, 10, '2026-12-03 08:20:00'), 'comms_lead removed');
$fetched = $incidents->find($incId);
check($fetched !== null && !isset($fetched['roles'][Incident::ROLE_COMMS_LEAD]), 'removed role no longer present');

// 3. Lifecycle status transitions
$inc = $incidents->transition($incId, Incident::STATUS_IDENTIFIED, 'Corrupted WAL segment found', 15, TimelineEntry::VISIBILITY_PUBLIC, '2026-12-03 08:30:00');
check($inc['status'] === Incident::STATUS_IDENTIFIED, 'transitioned to identified');
check($inc['resolved_at'] === null, 'resolved_at stays null while active');

// Invalid jump: identified -> postmortem directly is disallowed
checkThrows(
    \DomainException::class,
    static fn () => $incidents->transition($incId, Incident::STATUS_POSTMORTEM),
    'cannot jump from identified directly to postmortem',
);

$inc = $incidents->transition($incId, Incident::STATUS_MONITORING, 'Replica promoted', 15, TimelineEntry::VISIBILITY_PUBLIC, '2026-12-03 09:00:00');
check($inc['status'] === Incident::STATUS_MONITORING, 'transitioned to monitoring');

$inc = $incidents->transition($incId, Incident::STATUS_RESOLVED, 'All services nominal', 10, TimelineEntry::VISIBILITY_PUBLIC, '2026-12-03 09:30:00');
check($inc['status'] === Incident::STATUS_RESOLVED, 'transitioned to resolved');
check($inc['resolved_at'] === '2026-12-03 09:30:00', 'resolved_at recorded');
check(!Incident::isActive($inc), 'resolved incident is no longer active');

// Move to postmortem (terminal state)
$inc = $incidents->transition($incId, Incident::STATUS_POSTMORTEM, 'Post-mortem published', 10, TimelineEntry::VISIBILITY_INTERNAL, '2026-12-03 11:00:00');
check($inc['status'] === Incident::STATUS_POSTMORTEM, 'transitioned to postmortem');
checkThrows(
    \DomainException::class,
    static fn () => $incidents->transition($incId, Incident::STATUS_INVESTIGATING),
    'postmortem is terminal',
);

// 4. Chronological timeline ordering & visibility filtering
// Add an out-of-order backdated entry to verify chronological sorting
$timeline->add($incId, 'Pager alert fired', TimelineEntry::TYPE_SYSTEM, TimelineEntry::VISIBILITY_INTERNAL, 0, '2026-12-03 07:58:00');

$allEntries = $timeline->listForIncident($incId);
check($allEntries[0]['created_at'] === '2026-12-03 07:58:00', 'timeline sorted chronologically oldest first');
check($allEntries[count($allEntries) - 1]['created_at'] === '2026-12-03 11:00:00', 'latest entry is last');

$publicEntries = $timeline->listForIncident($incId, TimelineEntry::VISIBILITY_PUBLIC);
$internalEntries = $timeline->listForIncident($incId, TimelineEntry::VISIBILITY_INTERNAL);
check(count($publicEntries) === 4, 'public timeline contains only public status updates');
check(count($internalEntries) === count($allEntries) - count($publicEntries), 'internal + public partitions timeline');

finishSuite('incident_test');
