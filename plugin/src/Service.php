<?php

/**
 * Business Services & Status aggregation scoped by GLPI entity.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class Service
{
    public const STATUS_OPERATIONAL    = 'operational';
    public const STATUS_MAINTENANCE    = 'maintenance';
    public const STATUS_DEGRADED       = 'degraded';
    public const STATUS_PARTIAL_OUTAGE = 'partial_outage';
    public const STATUS_MAJOR_OUTAGE   = 'major_outage';

    /** @var array<string, int> Severity rank from healthiest (0) to worst (4). */
    public const STATUS_SEVERITY = [
        self::STATUS_OPERATIONAL    => 0,
        self::STATUS_MAINTENANCE    => 1,
        self::STATUS_DEGRADED       => 2,
        self::STATUS_PARTIAL_OUTAGE => 3,
        self::STATUS_MAJOR_OUTAGE   => 4,
    ];

    /** @var array<string, string> Human-readable labels. */
    public const STATUS_LABELS = [
        self::STATUS_OPERATIONAL    => 'Operational',
        self::STATUS_MAINTENANCE    => 'Under Maintenance',
        self::STATUS_DEGRADED       => 'Degraded Performance',
        self::STATUS_PARTIAL_OUTAGE => 'Partial Outage',
        self::STATUS_MAJOR_OUTAGE   => 'Major Outage',
    ];

    public function __construct(private readonly StorageInterface $storage)
    {
    }

    public static function isValidStatus(string $status): bool
    {
        return array_key_exists($status, self::STATUS_SEVERITY);
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? 'Unknown';
    }

    /**
     * Create a new business service scoped to a GLPI entity.
     *
     * @return array<string, mixed>
     */
    public function create(
        string $name,
        int $entitiesId = 0,
        bool $isRecursive = false,
        string $status = self::STATUS_OPERATIONAL,
        string $description = '',
        string $category = 'General',
        ?string $now = null,
    ): array {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException('Service name cannot be empty.');
        }
        if ($entitiesId < 0) {
            throw new \InvalidArgumentException('Entity ID must be non-negative.');
        }
        if (!self::isValidStatus($status)) {
            throw new \InvalidArgumentException(sprintf('Invalid service status: %s', $status));
        }

        $timestamp = $now ?? gmdate('Y-m-d H:i:s');
        $record = [
            'name'         => $name,
            'description'  => trim($description),
            'category'     => trim($category) !== '' ? trim($category) : 'General',
            'status'       => $status,
            'entities_id'  => $entitiesId,
            'is_recursive' => $isRecursive ? 1 : 0,
            'created_at'   => $timestamp,
            'updated_at'   => $timestamp,
        ];

        $id = $this->storage->insertService($record);
        $record['id'] = $id;
        return $record;
    }

    /**
     * Update the manual status of a service.
     *
     * @return array<string, mixed>
     */
    public function updateStatus(int $serviceId, string $status, ?string $now = null): array
    {
        if (!self::isValidStatus($status)) {
            throw new \InvalidArgumentException(sprintf('Invalid service status: %s', $status));
        }
        $existing = $this->storage->findService($serviceId);
        if ($existing === null) {
            throw new \RuntimeException(sprintf('Service #%d not found.', $serviceId));
        }

        $timestamp = $now ?? gmdate('Y-m-d H:i:s');
        $this->storage->updateService($serviceId, [
            'status'     => $status,
            'updated_at' => $timestamp,
        ]);

        return $this->storage->findService($serviceId) ?? array_merge($existing, [
            'status'     => $status,
            'updated_at' => $timestamp,
        ]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $serviceId): ?array
    {
        return $this->storage->findService($serviceId);
    }

    /**
     * Check whether a record with entities_id / is_recursive is visible in the given entity context.
     *
     * @param array<string, mixed> $record
     * @param list<int>            $activeEntities   Entities active in the user's session.
     * @param list<int>            $ancestorEntities Parent entities of the active entities.
     */
    public static function isVisibleInEntities(
        array $record,
        array $activeEntities,
        array $ancestorEntities = [],
    ): bool {
        $entityId = (int) ($record['entities_id'] ?? 0);
        if (in_array($entityId, $activeEntities, true)) {
            return true;
        }
        $isRecursive = !empty($record['is_recursive']);
        return $isRecursive && in_array($entityId, $ancestorEntities, true);
    }

    /**
     * List services visible in the specified GLPI entity context.
     *
     * @param list<int> $activeEntities
     * @param list<int> $ancestorEntities
     * @return list<array<string, mixed>>
     */
    public function listForEntities(array $activeEntities, array $ancestorEntities = []): array
    {
        $visible = [];
        foreach ($this->storage->listAllServices() as $service) {
            if (self::isVisibleInEntities($service, $activeEntities, $ancestorEntities)) {
                $visible[] = $service;
            }
        }
        usort($visible, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));
        return $visible;
    }

    /**
     * Compute the aggregate (worst-case) status across a list of services.
     *
     * @param list<array<string, mixed>> $services
     */
    public static function aggregateStatus(array $services): string
    {
        $worst = self::STATUS_OPERATIONAL;
        $worstRank = self::STATUS_SEVERITY[$worst];

        foreach ($services as $service) {
            $status = (string) ($service['effective_status'] ?? $service['status'] ?? self::STATUS_OPERATIONAL);
            $rank = self::STATUS_SEVERITY[$status] ?? 0;
            if ($rank > $worstRank) {
                $worstRank = $rank;
                $worst = $status;
            }
        }

        return $worst;
    }

    /**
     * Map an incident severity to the minimum service status it implies while active.
     */
    public static function statusFromIncidentSeverity(string $severity): string
    {
        return match ($severity) {
            Incident::SEVERITY_SEV1 => self::STATUS_MAJOR_OUTAGE,
            Incident::SEVERITY_SEV2 => self::STATUS_PARTIAL_OUTAGE,
            Incident::SEVERITY_SEV3 => self::STATUS_DEGRADED,
            default                 => self::STATUS_DEGRADED,
        };
    }

    /**
     * Enrich services with their effective status, taking active major incidents into account.
     *
     * @param list<array<string, mixed>> $services
     * @param list<array<string, mixed>> $activeIncidents
     * @return list<array<string, mixed>>
     */
    public function withEffectiveStatuses(array $services, array $activeIncidents): array
    {
        $incidentImpactByService = [];
        foreach ($activeIncidents as $incident) {
            $incidentId = (int) ($incident['id'] ?? 0);
            if ($incidentId <= 0) {
                continue;
            }
            $serviceIds = $incident['service_ids'] ?? $this->storage->getIncidentServices($incidentId);
            $impliedStatus = self::statusFromIncidentSeverity((string) ($incident['severity'] ?? Incident::SEVERITY_SEV2));
            $impliedRank = self::STATUS_SEVERITY[$impliedStatus] ?? 0;

            foreach ($serviceIds as $sid) {
                $sid = (int) $sid;
                $current = $incidentImpactByService[$sid] ?? self::STATUS_OPERATIONAL;
                if ($impliedRank > (self::STATUS_SEVERITY[$current] ?? 0)) {
                    $incidentImpactByService[$sid] = $impliedStatus;
                }
            }
        }

        $enriched = [];
        foreach ($services as $service) {
            $sid = (int) ($service['id'] ?? 0);
            $manualStatus = (string) ($service['status'] ?? self::STATUS_OPERATIONAL);
            $impliedStatus = $incidentImpactByService[$sid] ?? self::STATUS_OPERATIONAL;

            $manualRank = self::STATUS_SEVERITY[$manualStatus] ?? 0;
            $impliedRank = self::STATUS_SEVERITY[$impliedStatus] ?? 0;

            $service['effective_status'] = $impliedRank > $manualRank ? $impliedStatus : $manualStatus;
            $enriched[] = $service;
        }

        return $enriched;
    }
}
