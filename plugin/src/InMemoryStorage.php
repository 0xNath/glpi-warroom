<?php

/**
 * Deterministic in-memory storage backend for unit tests and offline dry runs.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class InMemoryStorage implements StorageInterface
{
    private int $nextServiceId = 1;
    private int $nextIncidentId = 1;
    private int $nextTimelineId = 1;

    /** @var array<int, array<string, mixed>> */
    private array $services = [];

    /** @var array<int, array<string, mixed>> */
    private array $incidents = [];

    /** @var array<int, list<int>> */
    private array $incidentServices = [];

    /** @var array<int, array<string, array{role: string, users_id: int, assigned_at: string}>> */
    private array $incidentRoles = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $timeline = [];

    /** @var array<int, array<int, array{incident_id: int, users_id: int, note: ?string, created_at: string}>> */
    private array $impacted = [];

    public function insertService(array $data): int
    {
        $id = $this->nextServiceId++;
        $data['id'] = $id;
        $this->services[$id] = $data;
        return $id;
    }

    public function updateService(int $id, array $data): bool
    {
        if (!isset($this->services[$id])) {
            return false;
        }
        $this->services[$id] = array_merge($this->services[$id], $data, ['id' => $id]);
        return true;
    }

    public function findService(int $id): ?array
    {
        return $this->services[$id] ?? null;
    }

    public function listAllServices(): array
    {
        return array_values($this->services);
    }

    public function insertIncident(array $data): int
    {
        $id = $this->nextIncidentId++;
        $data['id'] = $id;
        $this->incidents[$id] = $data;
        return $id;
    }

    public function updateIncident(int $id, array $data): bool
    {
        if (!isset($this->incidents[$id])) {
            return false;
        }
        $this->incidents[$id] = array_merge($this->incidents[$id], $data, ['id' => $id]);
        return true;
    }

    public function findIncident(int $id): ?array
    {
        return $this->incidents[$id] ?? null;
    }

    public function listAllIncidents(): array
    {
        return array_values($this->incidents);
    }

    public function setIncidentServices(int $incidentId, array $serviceIds): void
    {
        $unique = array_values(array_unique(array_map('intval', $serviceIds)));
        $this->incidentServices[$incidentId] = $unique;
    }

    public function getIncidentServices(int $incidentId): array
    {
        return $this->incidentServices[$incidentId] ?? [];
    }

    public function setIncidentRole(int $incidentId, string $role, int $userId, string $assignedAt): void
    {
        $this->incidentRoles[$incidentId][$role] = [
            'role'        => $role,
            'users_id'    => $userId,
            'assigned_at' => $assignedAt,
        ];
    }

    public function removeIncidentRole(int $incidentId, string $role): bool
    {
        if (!isset($this->incidentRoles[$incidentId][$role])) {
            return false;
        }
        unset($this->incidentRoles[$incidentId][$role]);
        return true;
    }

    public function getIncidentRoles(int $incidentId): array
    {
        return $this->incidentRoles[$incidentId] ?? [];
    }

    public function insertTimelineEntry(array $data): int
    {
        $id = $this->nextTimelineId++;
        $data['id'] = $id;
        $incidentId = (int) $data['incident_id'];
        $this->timeline[$incidentId][] = $data;
        return $id;
    }

    public function listTimelineEntries(int $incidentId): array
    {
        return $this->timeline[$incidentId] ?? [];
    }

    public function addImpactedUser(int $incidentId, int $userId, string $createdAt, ?string $note = null): bool
    {
        if (isset($this->impacted[$incidentId][$userId])) {
            return false;
        }
        $this->impacted[$incidentId][$userId] = [
            'incident_id' => $incidentId,
            'users_id'    => $userId,
            'note'        => $note,
            'created_at'  => $createdAt,
        ];
        return true;
    }

    public function isUserImpacted(int $incidentId, int $userId): bool
    {
        return isset($this->impacted[$incidentId][$userId]);
    }

    public function listImpactedUsers(int $incidentId): array
    {
        return array_values($this->impacted[$incidentId] ?? []);
    }

    public function countImpactedUsers(int $incidentId): int
    {
        return count($this->impacted[$incidentId] ?? []);
    }
}
