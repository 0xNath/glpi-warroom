<?php

/**
 * Persistence contract for glpi-warroom.
 *
 * Implemented by DbStorage (GLPI $DB) in production and InMemoryStorage in unit tests.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

interface StorageInterface
{
    /** @param array<string, mixed> $data */
    public function insertService(array $data): int;

    /** @param array<string, mixed> $data */
    public function updateService(int $id, array $data): bool;

    /** @return array<string, mixed>|null */
    public function findService(int $id): ?array;

    /** @return list<array<string, mixed>> */
    public function listAllServices(): array;

    /** @param array<string, mixed> $data */
    public function insertIncident(array $data): int;

    /** @param array<string, mixed> $data */
    public function updateIncident(int $id, array $data): bool;

    /** @return array<string, mixed>|null */
    public function findIncident(int $id): ?array;

    /** @return list<array<string, mixed>> */
    public function listAllIncidents(): array;

    /** @param list<int> $serviceIds */
    public function setIncidentServices(int $incidentId, array $serviceIds): void;

    /** @return list<int> */
    public function getIncidentServices(int $incidentId): array;

    public function setIncidentRole(int $incidentId, string $role, int $userId, string $assignedAt): void;

    public function removeIncidentRole(int $incidentId, string $role): bool;

    /** @return array<string, array{role: string, users_id: int, assigned_at: string}> */
    public function getIncidentRoles(int $incidentId): array;

    /** @param array<string, mixed> $data */
    public function insertTimelineEntry(array $data): int;

    /** @return list<array<string, mixed>> */
    public function listTimelineEntries(int $incidentId): array;

    /**
     * Record a user as impacted by an incident.
     *
     * Returns true if a new subscription was created, false if the user was already recorded.
     */
    public function addImpactedUser(int $incidentId, int $userId, string $createdAt, ?string $note = null): bool;

    public function isUserImpacted(int $incidentId, int $userId): bool;

    /** @return list<array{incident_id: int, users_id: int, note: ?string, created_at: string}> */
    public function listImpactedUsers(int $incidentId): array;

    public function countImpactedUsers(int $incidentId): int;
}
