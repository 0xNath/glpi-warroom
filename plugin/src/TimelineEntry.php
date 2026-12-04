<?php

/**
 * Chronological crisis timeline entries for a major incident.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class TimelineEntry
{
    public const TYPE_STATUS_CHANGE = 'status_change';
    public const TYPE_UPDATE        = 'update';
    public const TYPE_ROLE_CHANGE   = 'role_change';
    public const TYPE_ACTION_ITEM   = 'action_item';
    public const TYPE_COMMS         = 'comms';
    public const TYPE_DECISION      = 'decision';
    public const TYPE_DYNATRACE     = 'dynatrace';
    public const TYPE_SYSTEM        = 'system';

    public const VISIBILITY_INTERNAL = 'internal';
    public const VISIBILITY_PUBLIC   = 'public';

    /** @var list<string> */
    public const VALID_TYPES = [
        self::TYPE_STATUS_CHANGE,
        self::TYPE_UPDATE,
        self::TYPE_ROLE_CHANGE,
        self::TYPE_ACTION_ITEM,
        self::TYPE_COMMS,
        self::TYPE_DECISION,
        self::TYPE_DYNATRACE,
        self::TYPE_SYSTEM,
    ];

    /** @var list<string> */
    public const VALID_VISIBILITIES = [
        self::VISIBILITY_INTERNAL,
        self::VISIBILITY_PUBLIC,
    ];

    public function __construct(private readonly StorageInterface $storage)
    {
    }

    /**
     * Append a chronological entry to an incident's crisis timeline.
     *
     * @return array<string, mixed>
     */
    public function add(
        int $incidentId,
        string $message,
        string $type = self::TYPE_UPDATE,
        string $visibility = self::VISIBILITY_INTERNAL,
        int $authorId = 0,
        ?string $createdAt = null,
    ): array {
        $message = trim($message);
        if ($message === '') {
            throw new \InvalidArgumentException('Timeline message cannot be empty.');
        }
        if (!in_array($type, self::VALID_TYPES, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid timeline entry type: %s', $type));
        }
        if (!in_array($visibility, self::VALID_VISIBILITIES, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid timeline visibility: %s', $visibility));
        }
        if ($this->storage->findIncident($incidentId) === null) {
            throw new \RuntimeException(sprintf('Incident #%d not found.', $incidentId));
        }

        $record = [
            'incident_id' => $incidentId,
            'type'        => $type,
            'visibility'  => $visibility,
            'author_id'   => $authorId,
            'message'     => $message,
            'created_at'  => $createdAt ?? gmdate('Y-m-d H:i:s'),
        ];

        $id = $this->storage->insertTimelineEntry($record);
        $record['id'] = $id;
        return $record;
    }

    /**
     * List timeline entries for an incident in chronological order (oldest first).
     *
     * @return list<array<string, mixed>>
     */
    public function listForIncident(int $incidentId, ?string $visibility = null): array
    {
        if ($visibility !== null && !in_array($visibility, self::VALID_VISIBILITIES, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid timeline visibility filter: %s', $visibility));
        }

        $entries = $this->storage->listTimelineEntries($incidentId);
        if ($visibility !== null) {
            $entries = array_values(array_filter(
                $entries,
                static fn (array $entry): bool => ($entry['visibility'] ?? '') === $visibility,
            ));
        }

        usort($entries, static function (array $a, array $b): int {
            $cmp = strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }
            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        });

        return $entries;
    }
}
