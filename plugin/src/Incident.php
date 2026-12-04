<?php

/**
 * Major Incident lifecycle, crisis roles, GLPI Problem/Ticket links, and ticket deflection.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class Incident
{
    public const STATUS_INVESTIGATING = 'investigating';
    public const STATUS_IDENTIFIED    = 'identified';
    public const STATUS_MONITORING    = 'monitoring';
    public const STATUS_RESOLVED      = 'resolved';
    public const STATUS_POSTMORTEM    = 'postmortem';

    public const SEVERITY_SEV1 = 'sev1';
    public const SEVERITY_SEV2 = 'sev2';
    public const SEVERITY_SEV3 = 'sev3';

    public const ROLE_COMMANDER  = 'commander';
    public const ROLE_COMMS_LEAD = 'comms_lead';
    public const ROLE_TECH_LEAD  = 'tech_lead';
    public const ROLE_SCRIBE     = 'scribe';

    /** @var list<string> */
    public const ACTIVE_STATUSES = [
        self::STATUS_INVESTIGATING,
        self::STATUS_IDENTIFIED,
        self::STATUS_MONITORING,
    ];

    /** @var list<string> */
    public const VALID_SEVERITIES = [
        self::SEVERITY_SEV1,
        self::SEVERITY_SEV2,
        self::SEVERITY_SEV3,
    ];

    /** @var list<string> */
    public const VALID_ROLES = [
        self::ROLE_COMMANDER,
        self::ROLE_COMMS_LEAD,
        self::ROLE_TECH_LEAD,
        self::ROLE_SCRIBE,
    ];

    /** @var array<string, list<string>> Allowed lifecycle state transitions. */
    public const ALLOWED_TRANSITIONS = [
        self::STATUS_INVESTIGATING => [
            self::STATUS_IDENTIFIED,
            self::STATUS_MONITORING,
            self::STATUS_RESOLVED,
        ],
        self::STATUS_IDENTIFIED => [
            self::STATUS_INVESTIGATING,
            self::STATUS_MONITORING,
            self::STATUS_RESOLVED,
        ],
        self::STATUS_MONITORING => [
            self::STATUS_INVESTIGATING,
            self::STATUS_IDENTIFIED,
            self::STATUS_RESOLVED,
        ],
        self::STATUS_RESOLVED => [
            self::STATUS_INVESTIGATING,
            self::STATUS_POSTMORTEM,
        ],
        self::STATUS_POSTMORTEM => [],
    ];

    private readonly TimelineEntry $timeline;

    public function __construct(private readonly StorageInterface $storage)
    {
        $this->timeline = new TimelineEntry($storage);
    }

    public function timeline(): TimelineEntry
    {
        return $this->timeline;
    }

    /**
     * Open a new major incident, optionally linked to a GLPI Problem and/or Ticket.
     *
     * @param list<int> $serviceIds
     * @return array<string, mixed>
     */
    public function create(
        string $title,
        string $summary = '',
        string $severity = self::SEVERITY_SEV2,
        int $entitiesId = 0,
        bool $isRecursive = false,
        ?int $problemsId = null,
        ?int $ticketsId = null,
        array $serviceIds = [],
        int $createdBy = 0,
        ?string $startedAt = null,
    ): array {
        $title = trim($title);
        if ($title === '') {
            throw new \InvalidArgumentException('Incident title cannot be empty.');
        }
        if (!in_array($severity, self::VALID_SEVERITIES, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid incident severity: %s', $severity));
        }
        if ($entitiesId < 0) {
            throw new \InvalidArgumentException('Entity ID must be non-negative.');
        }
        if ($problemsId !== null && $problemsId <= 0) {
            throw new \InvalidArgumentException('Linked Problem ID must be positive.');
        }
        if ($ticketsId !== null && $ticketsId <= 0) {
            throw new \InvalidArgumentException('Linked Ticket ID must be positive.');
        }

        $timestamp = $startedAt ?? gmdate('Y-m-d H:i:s');
        $record = [
            'title'                   => $title,
            'summary'                 => trim($summary),
            'root_cause'              => '',
            'status'                  => self::STATUS_INVESTIGATING,
            'severity'                => $severity,
            'entities_id'             => $entitiesId,
            'is_recursive'            => $isRecursive ? 1 : 0,
            'problems_id'             => $problemsId,
            'tickets_id'              => $ticketsId,
            'impact_count'            => 0,
            'deflected_tickets_count' => 0,
            'started_at'              => $timestamp,
            'resolved_at'             => null,
            'created_by'              => $createdBy,
            'updated_at'              => $timestamp,
        ];

        $id = $this->storage->insertIncident($record);
        $this->storage->setIncidentServices($id, $serviceIds);

        $this->timeline->add(
            incidentId: $id,
            message: sprintf('Incident declared (%s): %s', strtoupper($severity), $title),
            type: TimelineEntry::TYPE_STATUS_CHANGE,
            visibility: TimelineEntry::VISIBILITY_PUBLIC,
            authorId: $createdBy,
            createdAt: $timestamp,
        );

        return $this->find($id) ?? $record;
    }

    /**
     * Retrieve an incident enriched with its linked service IDs and crisis roles.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $incidentId): ?array
    {
        $row = $this->storage->findIncident($incidentId);
        if ($row === null) {
            return null;
        }
        $row['service_ids'] = $this->storage->getIncidentServices($incidentId);
        $row['roles'] = $this->storage->getIncidentRoles($incidentId);
        return $row;
    }

    /**
     * Transition an incident to a new lifecycle status and log a timeline entry.
     *
     * @return array<string, mixed>
     */
    public function transition(
        int $incidentId,
        string $newStatus,
        string $message = '',
        int $actorId = 0,
        string $visibility = TimelineEntry::VISIBILITY_PUBLIC,
        ?string $now = null,
    ): array {
        $incident = $this->storage->findIncident($incidentId);
        if ($incident === null) {
            throw new \RuntimeException(sprintf('Incident #%d not found.', $incidentId));
        }

        $currentStatus = (string) $incident['status'];
        $allowed = self::ALLOWED_TRANSITIONS[$currentStatus] ?? [];
        if (!in_array($newStatus, $allowed, true)) {
            throw new \DomainException(sprintf(
                'Invalid status transition from "%s" to "%s".',
                $currentStatus,
                $newStatus,
            ));
        }

        $timestamp = $now ?? gmdate('Y-m-d H:i:s');
        $updates = [
            'status'     => $newStatus,
            'updated_at' => $timestamp,
        ];

        if ($newStatus === self::STATUS_RESOLVED) {
            $updates['resolved_at'] = $timestamp;
        } elseif ($currentStatus === self::STATUS_RESOLVED && $newStatus === self::STATUS_INVESTIGATING) {
            $updates['resolved_at'] = null;
        }

        $this->storage->updateIncident($incidentId, $updates);

        $entryMessage = trim($message) !== ''
            ? sprintf('Status changed to %s: %s', $newStatus, trim($message))
            : sprintf('Status changed from %s to %s.', $currentStatus, $newStatus);

        $this->timeline->add(
            incidentId: $incidentId,
            message: $entryMessage,
            type: TimelineEntry::TYPE_STATUS_CHANGE,
            visibility: $visibility,
            authorId: $actorId,
            createdAt: $timestamp,
        );

        return $this->find($incidentId) ?? array_merge($incident, $updates);
    }

    /**
     * Record or update the root cause of an incident.
     *
     * @return array<string, mixed>
     */
    public function setRootCause(int $incidentId, string $rootCause, ?string $now = null): array
    {
        $incident = $this->storage->findIncident($incidentId);
        if ($incident === null) {
            throw new \RuntimeException(sprintf('Incident #%d not found.', $incidentId));
        }

        $timestamp = $now ?? gmdate('Y-m-d H:i:s');
        $this->storage->updateIncident($incidentId, [
            'root_cause' => trim($rootCause),
            'updated_at' => $timestamp,
        ]);

        return $this->find($incidentId) ?? $incident;
    }

    /**
     * Assign a crisis role (commander, comms_lead, tech_lead) on an incident.
     *
     * @return array<string, array{role: string, users_id: int, assigned_at: string}>
     */
    public function assignRole(
        int $incidentId,
        string $role,
        int $userId,
        int $actorId = 0,
        ?string $now = null,
    ): array {
        if (!in_array($role, self::VALID_ROLES, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid crisis role: %s', $role));
        }
        if ($userId <= 0) {
            throw new \InvalidArgumentException('User ID must be positive.');
        }
        if ($this->storage->findIncident($incidentId) === null) {
            throw new \RuntimeException(sprintf('Incident #%d not found.', $incidentId));
        }

        $timestamp = $now ?? gmdate('Y-m-d H:i:s');
        $this->storage->setIncidentRole($incidentId, $role, $userId, $timestamp);

        $this->timeline->add(
            incidentId: $incidentId,
            message: sprintf('Role %s assigned to user #%d.', $role, $userId),
            type: TimelineEntry::TYPE_ROLE_CHANGE,
            visibility: TimelineEntry::VISIBILITY_INTERNAL,
            authorId: $actorId,
            createdAt: $timestamp,
        );

        return $this->storage->getIncidentRoles($incidentId);
    }

    public function removeRole(int $incidentId, string $role, int $actorId = 0, ?string $now = null): bool
    {
        if (!in_array($role, self::VALID_ROLES, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid crisis role: %s', $role));
        }
        $removed = $this->storage->removeIncidentRole($incidentId, $role);
        if ($removed) {
            $this->timeline->add(
                incidentId: $incidentId,
                message: sprintf('Role %s unassigned.', $role),
                type: TimelineEntry::TYPE_ROLE_CHANGE,
                visibility: TimelineEntry::VISIBILITY_INTERNAL,
                authorId: $actorId,
                createdAt: $now ?? gmdate('Y-m-d H:i:s'),
            );
        }
        return $removed;
    }

    /**
     * Record a Self-Service user clicking "I'm impacted" on an active incident.
     *
     * Deduplicated per (incident_id, users_id): clicking multiple times keeps the user
     * subscribed without inflating impact_count or deflected_tickets_count.
     *
     * @return array{
     *     incident_id: int,
     *     users_id: int,
     *     already_impacted: bool,
     *     impact_count: int,
     *     deflected_tickets_count: int
     * }
     */
    public function markImpacted(
        int $incidentId,
        int $userId,
        ?string $note = null,
        ?string $now = null,
    ): array {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('User ID must be positive.');
        }
        $incident = $this->storage->findIncident($incidentId);
        if ($incident === null) {
            throw new \RuntimeException(sprintf('Incident #%d not found.', $incidentId));
        }
        if (!self::isActive($incident)) {
            throw new \DomainException('Cannot mark impacted on a resolved or closed incident.');
        }

        $timestamp = $now ?? gmdate('Y-m-d H:i:s');
        $cleanNote = $note !== null && trim($note) !== '' ? trim($note) : null;
        $added = $this->storage->addImpactedUser($incidentId, $userId, $timestamp, $cleanNote);

        $impactCount = $this->storage->countImpactedUsers($incidentId);
        $deflectedCount = (int) ($incident['deflected_tickets_count'] ?? 0);

        if ($added) {
            $deflectedCount++;
            $this->storage->updateIncident($incidentId, [
                'impact_count'            => $impactCount,
                'deflected_tickets_count' => $deflectedCount,
                'updated_at'              => $timestamp,
            ]);
        }

        return [
            'incident_id'             => $incidentId,
            'users_id'                => $userId,
            'already_impacted'        => !$added,
            'impact_count'            => $impactCount,
            'deflected_tickets_count' => $deflectedCount,
        ];
    }

    /** @param array<string, mixed> $incident */
    public static function isActive(array $incident): bool
    {
        return in_array((string) ($incident['status'] ?? ''), self::ACTIVE_STATUSES, true);
    }

    /**
     * List active major incidents visible in the given GLPI entity context.
     *
     * @param list<int> $activeEntities
     * @param list<int> $ancestorEntities
     * @return list<array<string, mixed>>
     */
    public function listActiveForEntities(array $activeEntities, array $ancestorEntities = []): array
    {
        $result = [];
        foreach ($this->storage->listAllIncidents() as $incident) {
            if (!self::isActive($incident)) {
                continue;
            }
            if (!Service::isVisibleInEntities($incident, $activeEntities, $ancestorEntities)) {
                continue;
            }
            $id = (int) $incident['id'];
            $incident['service_ids'] = $this->storage->getIncidentServices($id);
            $incident['roles'] = $this->storage->getIncidentRoles($id);
            $result[] = $incident;
        }
        return $result;
    }

    /**
     * List all incidents (active + resolved) visible in the given GLPI entity context.
     *
     * @param list<int> $activeEntities
     * @param list<int> $ancestorEntities
     * @return list<array<string, mixed>>
     */
    public function listForEntities(array $activeEntities, array $ancestorEntities = []): array
    {
        $result = [];
        foreach ($this->storage->listAllIncidents() as $incident) {
            if (!Service::isVisibleInEntities($incident, $activeEntities, $ancestorEntities)) {
                continue;
            }
            $id = (int) $incident['id'];
            $incident['service_ids'] = $this->storage->getIncidentServices($id);
            $incident['roles'] = $this->storage->getIncidentRoles($id);
            $result[] = $incident;
        }
        return $result;
    }
}
