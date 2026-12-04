<?php

/**
 * Deterministic stakeholder communication cadence tracker for major incidents.
 *
 * Defaults: SEV1 every 15 minutes, SEV2 every 30 minutes, SEV3 every 60 minutes.
 * Returns on_track, due_soon, or overdue based on elapsed time since the last
 * external/stakeholder update.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class CommCadence
{
    public const STATUS_ON_TRACK = 'on_track';
    public const STATUS_DUE_SOON = 'due_soon';
    public const STATUS_OVERDUE  = 'overdue';

    /** @var array<string, int> Default communication intervals in minutes by severity. */
    public const DEFAULT_INTERVALS_MINUTES = [
        Incident::SEVERITY_SEV1 => 15,
        Incident::SEVERITY_SEV2 => 30,
        Incident::SEVERITY_SEV3 => 60,
    ];

    /** @var array<string, int> */
    private readonly array $intervalsMinutes;

    private readonly float $dueSoonRatio;

    /**
     * @param array<string, int> $intervalsMinutes Optional per-severity interval overrides (minutes, >= 1).
     * @param float              $dueSoonRatio     Fraction of interval remaining that triggers due_soon (0.05..0.5).
     */
    public function __construct(
        array $intervalsMinutes = [],
        float $dueSoonRatio = 0.2,
    ) {
        $merged = self::DEFAULT_INTERVALS_MINUTES;
        foreach ($intervalsMinutes as $severity => $minutes) {
            if (!in_array($severity, Incident::VALID_SEVERITIES, true)) {
                throw new \InvalidArgumentException(sprintf('Invalid severity for cadence: %s', $severity));
            }
            if ($minutes < 1) {
                throw new \InvalidArgumentException(sprintf('Cadence interval for %s must be >= 1 minute.', $severity));
            }
            $merged[$severity] = $minutes;
        }
        if ($dueSoonRatio < 0.05 || $dueSoonRatio > 0.5) {
            throw new \InvalidArgumentException('dueSoonRatio must be between 0.05 and 0.50.');
        }

        $this->intervalsMinutes = $merged;
        $this->dueSoonRatio = $dueSoonRatio;
    }

    public function getIntervalMinutes(string $severity): int
    {
        if (!isset($this->intervalsMinutes[$severity])) {
            throw new \InvalidArgumentException(sprintf('Invalid severity for cadence: %s', $severity));
        }
        return $this->intervalsMinutes[$severity];
    }

    /** @return array<string, int> */
    public function getIntervals(): array
    {
        return $this->intervalsMinutes;
    }

    /**
     * Evaluate stakeholder communication cadence from the last update timestamp.
     *
     * @return array{
     *     severity: string,
     *     interval_minutes: int,
     *     last_update_at: string,
     *     next_due_at: string,
     *     next_due_epoch: int,
     *     elapsed_seconds: int,
     *     remaining_seconds: int,
     *     remaining_minutes: int,
     *     overdue_minutes: int,
     *     due_soon_threshold_seconds: int,
     *     status: string
     * }
     */
    public function evaluate(string $severity, string $lastUpdateAt, ?string $now = null): array
    {
        $intervalMinutes = $this->getIntervalMinutes($severity);
        $intervalSeconds = $intervalMinutes * 60;

        $lastTs = self::parseUtcTimestamp($lastUpdateAt);
        $nowTs = self::parseUtcTimestamp($now ?? gmdate('Y-m-d H:i:s'));

        $dueTs = $lastTs + $intervalSeconds;
        $elapsedSeconds = max(0, $nowTs - $lastTs);
        $remainingSeconds = $dueTs - $nowTs;
        $dueSoonThreshold = max(60, (int) round($intervalSeconds * $this->dueSoonRatio));

        if ($remainingSeconds <= 0) {
            $status = self::STATUS_OVERDUE;
            $remainingMinutes = 0;
            $overdueMinutes = (int) max(1, (int) ceil(abs($remainingSeconds) / 60));
            if ($remainingSeconds === 0) {
                $overdueMinutes = 0;
            }
        } elseif ($remainingSeconds <= $dueSoonThreshold) {
            $status = self::STATUS_DUE_SOON;
            $remainingMinutes = (int) ceil($remainingSeconds / 60);
            $overdueMinutes = 0;
        } else {
            $status = self::STATUS_ON_TRACK;
            $remainingMinutes = (int) ceil($remainingSeconds / 60);
            $overdueMinutes = 0;
        }

        return [
            'severity'                   => $severity,
            'interval_minutes'           => $intervalMinutes,
            'last_update_at'             => gmdate('Y-m-d H:i:s', $lastTs),
            'next_due_at'                => gmdate('Y-m-d H:i:s', $dueTs),
            'next_due_epoch'             => $dueTs,
            'elapsed_seconds'            => $elapsedSeconds,
            'remaining_seconds'          => $remainingSeconds,
            'remaining_minutes'          => $remainingMinutes,
            'overdue_minutes'            => $overdueMinutes,
            'due_soon_threshold_seconds' => $dueSoonThreshold,
            'status'                     => $status,
        ];
    }

    /**
     * Evaluate cadence for an incident using its latest public or comms timeline entry
     * (falling back to started_at when no stakeholder update has been sent yet).
     *
     * Resolved/postmortem incidents are reported as on_track with is_active=false.
     *
     * @param array<string, mixed>       $incident
     * @param list<array<string, mixed>> $timelineEntries
     * @return array<string, mixed>
     */
    public function evaluateForIncident(
        array $incident,
        array $timelineEntries = [],
        ?string $now = null,
    ): array {
        $severity = (string) ($incident['severity'] ?? Incident::SEVERITY_SEV2);
        $lastUpdateAt = (string) ($incident['started_at'] ?? gmdate('Y-m-d H:i:s'));

        foreach ($timelineEntries as $entry) {
            $visibility = (string) ($entry['visibility'] ?? TimelineEntry::VISIBILITY_INTERNAL);
            $type = (string) ($entry['type'] ?? TimelineEntry::TYPE_UPDATE);
            if ($visibility !== TimelineEntry::VISIBILITY_PUBLIC && $type !== TimelineEntry::TYPE_COMMS) {
                continue;
            }
            $createdAt = (string) ($entry['created_at'] ?? '');
            if ($createdAt !== '' && strcmp($createdAt, $lastUpdateAt) > 0) {
                $lastUpdateAt = $createdAt;
            }
        }

        $result = $this->evaluate($severity, $lastUpdateAt, $now);
        $isActive = Incident::isActive($incident);
        $result['is_active'] = $isActive;
        if (!$isActive) {
            $result['status'] = self::STATUS_ON_TRACK;
            $result['overdue_minutes'] = 0;
        }

        return $result;
    }

    private static function parseUtcTimestamp(string $datetime): int
    {
        $trimmed = trim($datetime);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('Timestamp cannot be empty.');
        }

        $normalized = str_contains($trimmed, 'T') || str_ends_with($trimmed, 'Z')
            ? $trimmed
            : $trimmed . ' UTC';

        $ts = strtotime($normalized);
        if ($ts === false) {
            throw new \InvalidArgumentException(sprintf('Invalid UTC timestamp: %s', $datetime));
        }

        return $ts;
    }
}
