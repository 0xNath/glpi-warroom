<?php

/**
 * GLPI database storage backend using global $DB (DBmysql).
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class DbStorage implements StorageInterface
{
    public const TABLE_SERVICES          = 'glpi_plugin_warroom_services';
    public const TABLE_INCIDENTS         = 'glpi_plugin_warroom_incidents';
    public const TABLE_INCIDENT_SERVICES = 'glpi_plugin_warroom_incident_services';
    public const TABLE_ROLES             = 'glpi_plugin_warroom_roles';
    public const TABLE_TIMELINE          = 'glpi_plugin_warroom_timeline';
    public const TABLE_IMPACTED          = 'glpi_plugin_warroom_impacted';

    /** @var object GLPI DBmysql instance */
    private object $db;

    public function __construct(?object $db = null)
    {
        if ($db === null) {
            global $DB;
            if (!is_object($DB)) {
                throw new \RuntimeException('GLPI database connection ($DB) is not available.');
            }
            $db = $DB;
        }
        $this->db = $db;
    }

    public function insertService(array $data): int
    {
        $this->db->insert(self::TABLE_SERVICES, $data);
        return (int) $this->db->insertId();
    }

    public function updateService(int $id, array $data): bool
    {
        return (bool) $this->db->update(self::TABLE_SERVICES, $data, ['id' => $id]);
    }

    public function findService(int $id): ?array
    {
        $iterator = $this->db->request([
            'FROM'  => self::TABLE_SERVICES,
            'WHERE' => ['id' => $id],
            'LIMIT' => 1,
        ]);
        foreach ($iterator as $row) {
            return $row;
        }
        return null;
    }

    public function listAllServices(): array
    {
        $rows = [];
        $iterator = $this->db->request([
            'FROM'  => self::TABLE_SERVICES,
            'ORDER' => ['name ASC'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = $row;
        }
        return $rows;
    }

    public function insertIncident(array $data): int
    {
        $this->db->insert(self::TABLE_INCIDENTS, $data);
        return (int) $this->db->insertId();
    }

    public function updateIncident(int $id, array $data): bool
    {
        return (bool) $this->db->update(self::TABLE_INCIDENTS, $data, ['id' => $id]);
    }

    public function findIncident(int $id): ?array
    {
        $iterator = $this->db->request([
            'FROM'  => self::TABLE_INCIDENTS,
            'WHERE' => ['id' => $id],
            'LIMIT' => 1,
        ]);
        foreach ($iterator as $row) {
            return $row;
        }
        return null;
    }

    public function listAllIncidents(): array
    {
        $rows = [];
        $iterator = $this->db->request([
            'FROM'  => self::TABLE_INCIDENTS,
            'ORDER' => ['started_at DESC', 'id DESC'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = $row;
        }
        return $rows;
    }

    public function setIncidentServices(int $incidentId, array $serviceIds): void
    {
        $this->db->delete(self::TABLE_INCIDENT_SERVICES, ['incident_id' => $incidentId]);
        $unique = array_values(array_unique(array_map('intval', $serviceIds)));
        foreach ($unique as $serviceId) {
            if ($serviceId <= 0) {
                continue;
            }
            $this->db->insert(self::TABLE_INCIDENT_SERVICES, [
                'incident_id' => $incidentId,
                'service_id'  => $serviceId,
            ]);
        }
    }

    public function getIncidentServices(int $incidentId): array
    {
        $ids = [];
        $iterator = $this->db->request([
            'SELECT' => ['service_id'],
            'FROM'   => self::TABLE_INCIDENT_SERVICES,
            'WHERE'  => ['incident_id' => $incidentId],
        ]);
        foreach ($iterator as $row) {
            $ids[] = (int) $row['service_id'];
        }
        return $ids;
    }

    public function setIncidentRole(int $incidentId, string $role, int $userId, string $assignedAt): void
    {
        $this->db->delete(self::TABLE_ROLES, [
            'incident_id' => $incidentId,
            'role'        => $role,
        ]);
        $this->db->insert(self::TABLE_ROLES, [
            'incident_id' => $incidentId,
            'role'        => $role,
            'users_id'    => $userId,
            'assigned_at' => $assignedAt,
        ]);
    }

    public function removeIncidentRole(int $incidentId, string $role): bool
    {
        return (bool) $this->db->delete(self::TABLE_ROLES, [
            'incident_id' => $incidentId,
            'role'        => $role,
        ]);
    }

    public function getIncidentRoles(int $incidentId): array
    {
        $roles = [];
        $iterator = $this->db->request([
            'FROM'  => self::TABLE_ROLES,
            'WHERE' => ['incident_id' => $incidentId],
        ]);
        foreach ($iterator as $row) {
            $role = (string) $row['role'];
            $roles[$role] = [
                'role'        => $role,
                'users_id'    => (int) $row['users_id'],
                'assigned_at' => (string) $row['assigned_at'],
            ];
        }
        return $roles;
    }

    public function insertTimelineEntry(array $data): int
    {
        $this->db->insert(self::TABLE_TIMELINE, $data);
        return (int) $this->db->insertId();
    }

    public function listTimelineEntries(int $incidentId): array
    {
        $rows = [];
        $iterator = $this->db->request([
            'FROM'  => self::TABLE_TIMELINE,
            'WHERE' => ['incident_id' => $incidentId],
            'ORDER' => ['created_at ASC', 'id ASC'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = $row;
        }
        return $rows;
    }

    public function addImpactedUser(int $incidentId, int $userId, string $createdAt, ?string $note = null): bool
    {
        if ($this->isUserImpacted($incidentId, $userId)) {
            return false;
        }
        $this->db->insert(self::TABLE_IMPACTED, [
            'incident_id' => $incidentId,
            'users_id'    => $userId,
            'note'        => $note,
            'created_at'  => $createdAt,
        ]);
        return true;
    }

    public function isUserImpacted(int $incidentId, int $userId): bool
    {
        $iterator = $this->db->request([
            'SELECT' => ['id'],
            'FROM'   => self::TABLE_IMPACTED,
            'WHERE'  => [
                'incident_id' => $incidentId,
                'users_id'    => $userId,
            ],
            'LIMIT'  => 1,
        ]);
        foreach ($iterator as $_) {
            return true;
        }
        return false;
    }

    public function listImpactedUsers(int $incidentId): array
    {
        $rows = [];
        $iterator = $this->db->request([
            'FROM'  => self::TABLE_IMPACTED,
            'WHERE' => ['incident_id' => $incidentId],
            'ORDER' => ['created_at ASC', 'id ASC'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = [
                'incident_id' => (int) $row['incident_id'],
                'users_id'    => (int) $row['users_id'],
                'note'        => $row['note'] !== null ? (string) $row['note'] : null,
                'created_at'  => (string) $row['created_at'],
            ];
        }
        return $rows;
    }

    public function countImpactedUsers(int $incidentId): int
    {
        $iterator = $this->db->request([
            'COUNT' => 'total',
            'FROM'  => self::TABLE_IMPACTED,
            'WHERE' => ['incident_id' => $incidentId],
        ]);
        foreach ($iterator as $row) {
            return (int) ($row['total'] ?? 0);
        }
        return 0;
    }
}
