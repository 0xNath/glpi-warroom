<?php

/**
 * Structured Markdown Post-Mortem export with automatic RGPD/secret redaction
 * (via glpi-documentaliste when installed, or FallbackRedactor) and optional
 * AI drafting via glpi-hive (ai:jobs).
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class PostMortem
{
    public const HIVE_QUEUE_KEY = 'ai:jobs';

    private readonly Incident $incidents;
    private readonly TimelineEntry $timeline;

    public function __construct(private readonly StorageInterface $storage)
    {
        $this->incidents = new Incident($storage);
        $this->timeline = new TimelineEntry($storage);
    }

    /**
     * Redact sensitive content using glpi-documentaliste if installed, otherwise FallbackRedactor.
     */
    public static function redact(string $text): string
    {
        if (
            class_exists('GlpiPlugin\\Documentaliste\\Detector\\SensitiveContentDetector')
            && method_exists('GlpiPlugin\\Documentaliste\\Detector\\SensitiveContentDetector', 'redact')
        ) {
            try {
                $redacted = \GlpiPlugin\Documentaliste\Detector\SensitiveContentDetector::redact($text);
                if (is_string($redacted)) {
                    return $redacted;
                }
            } catch (\Throwable) {
                // Fall back to built-in redactor if documentaliste fails.
            }
        }

        return FallbackRedactor::redact($text);
    }

    /**
     * Format duration between two UTC datetime strings into a human-readable string.
     */
    public static function formatDuration(string $startedAt, ?string $resolvedAt, ?string $now = null): string
    {
        $start = strtotime($startedAt . ' UTC');
        $endRef = $resolvedAt ?? ($now ?? gmdate('Y-m-d H:i:s'));
        $end = strtotime($endRef . ' UTC');

        if ($start === false || $end === false || $end < $start) {
            return 'N/A';
        }

        $seconds = $end - $start;
        $days = intdiv($seconds, 86400);
        $seconds %= 86400;
        $hours = intdiv($seconds, 3600);
        $seconds %= 3600;
        $minutes = intdiv($seconds, 60);

        $parts = [];
        if ($days > 0) {
            $parts[] = $days . 'd';
        }
        if ($hours > 0) {
            $parts[] = $hours . 'h';
        }
        $parts[] = $minutes . 'm';

        $label = implode(' ', $parts);
        return $resolvedAt === null ? $label . ' (ongoing)' : $label;
    }

    /**
     * Generate a redacted Markdown post-mortem document for an incident.
     *
     * @param list<string>       $extraActionItems Additional action items to include.
     * @param array<int, string> $userDirectory    Optional map of userId => display name.
     */
    public function generateMarkdown(
        int $incidentId,
        array $extraActionItems = [],
        array $userDirectory = [],
        ?string $now = null,
    ): string {
        $incident = $this->incidents->find($incidentId);
        if ($incident === null) {
            throw new \RuntimeException(sprintf('Incident #%d not found.', $incidentId));
        }

        $entries = $this->timeline->listForIncident($incidentId);
        $services = [];
        foreach (($incident['service_ids'] ?? []) as $sid) {
            $svc = $this->storage->findService((int) $sid);
            if ($svc !== null) {
                $services[] = (string) $svc['name'];
            }
        }

        $duration = self::formatDuration(
            (string) $incident['started_at'],
            $incident['resolved_at'] !== null ? (string) $incident['resolved_at'] : null,
            $now,
        );

        $roles = $incident['roles'] ?? [];
        $formatUser = static function (int $uid) use ($userDirectory): string {
            return $userDirectory[$uid] ?? ('User #' . $uid);
        };

        $lines = [];
        $lines[] = sprintf('# Post-Mortem: %s', (string) $incident['title']);
        $lines[] = '';
        $lines[] = '## Metadata';
        $lines[] = '';
        $lines[] = '| Field | Value |';
        $lines[] = '|---|---|';
        $lines[] = sprintf('| Incident ID | #%d |', $incidentId);
        $lines[] = sprintf('| Severity | %s |', strtoupper((string) $incident['severity']));
        $lines[] = sprintf('| Status | %s |', (string) $incident['status']);
        $lines[] = sprintf('| Started (UTC) | %s |', (string) $incident['started_at']);
        $lines[] = sprintf('| Resolved (UTC) | %s |', $incident['resolved_at'] !== null ? (string) $incident['resolved_at'] : 'Ongoing');
        $lines[] = sprintf('| Duration | %s |', $duration);
        $lines[] = sprintf('| Linked GLPI Problem | %s |', $incident['problems_id'] !== null ? 'Problem #' . (int) $incident['problems_id'] : 'None');
        $lines[] = sprintf('| Linked GLPI Ticket | %s |', $incident['tickets_id'] !== null ? 'Ticket #' . (int) $incident['tickets_id'] : 'None');
        $lines[] = sprintf('| Impacted Services | %s |', $services !== [] ? implode(', ', $services) : 'None');
        $lines[] = sprintf('| Impacted Users | %d |', (int) ($incident['impact_count'] ?? 0));
        $lines[] = sprintf('| Deflected Tickets | %d |', (int) ($incident['deflected_tickets_count'] ?? 0));
        $lines[] = '';

        $lines[] = '## Crisis Roles';
        $lines[] = '';
        $roleLabels = [
            Incident::ROLE_COMMANDER  => 'Incident Commander',
            Incident::ROLE_COMMS_LEAD => 'Communications Lead',
            Incident::ROLE_TECH_LEAD  => 'Technical Lead',
        ];
        foreach ($roleLabels as $roleKey => $roleLabel) {
            if (isset($roles[$roleKey])) {
                $lines[] = sprintf('- **%s**: %s', $roleLabel, $formatUser((int) $roles[$roleKey]['users_id']));
            } else {
                $lines[] = sprintf('- **%s**: Unassigned', $roleLabel);
            }
        }
        $lines[] = '';

        $lines[] = '## Executive Summary';
        $lines[] = '';
        $summary = trim((string) ($incident['summary'] ?? ''));
        $lines[] = $summary !== '' ? $summary : '_No summary recorded._';
        $lines[] = '';

        $lines[] = '## Root Cause';
        $lines[] = '';
        $rootCause = trim((string) ($incident['root_cause'] ?? ''));
        $lines[] = $rootCause !== '' ? $rootCause : '_Root cause analysis pending._';
        $lines[] = '';

        $lines[] = '## Chronological Timeline (UTC)';
        $lines[] = '';
        $actionItems = [];
        if ($entries === []) {
            $lines[] = '_No timeline entries recorded._';
        } else {
            foreach ($entries as $entry) {
                $ts = (string) ($entry['created_at'] ?? '');
                $type = (string) ($entry['type'] ?? TimelineEntry::TYPE_UPDATE);
                $msg = (string) ($entry['message'] ?? '');
                $lines[] = sprintf('- **%s** `[%s]` %s', $ts, $type, $msg);

                if ($type === TimelineEntry::TYPE_ACTION_ITEM) {
                    $actionItems[] = $msg;
                }
            }
        }
        $lines[] = '';

        foreach ($extraActionItems as $item) {
            $item = trim($item);
            if ($item !== '') {
                $actionItems[] = $item;
            }
        }

        $lines[] = '## Action Items';
        $lines[] = '';
        if ($actionItems === []) {
            $lines[] = '- [ ] Define preventive follow-up actions.';
        } else {
            foreach ($actionItems as $item) {
                $lines[] = '- [ ] ' . $item;
            }
        }
        $lines[] = '';

        $markdown = implode("\n", $lines);
        return self::redact($markdown);
    }

    /**
     * Request an AI-assisted post-mortem draft via glpi-hive (ai:jobs).
     *
     * All content is strictly redacted before enqueueing so secrets/PII never reach AI workers.
     *
     * @param callable(string, array<string, mixed>): bool|null $enqueuer Optional custom enqueuer(queueKey, jobPayload).
     * @return array{queued: bool, queue: string, job: array<string, mixed>}
     */
    public function requestAiDraft(
        int $incidentId,
        ?callable $enqueuer = null,
        ?string $now = null,
    ): array {
        $redactedMarkdown = $this->generateMarkdown($incidentId, [], [], $now);
        $incident = $this->incidents->find($incidentId);

        $job = [
            'type'        => 'warroom.postmortem_draft',
            'source'      => 'glpi-warroom',
            'incident_id' => $incidentId,
            'entities_id' => (int) ($incident['entities_id'] ?? 0),
            'created_at'  => $now ?? gmdate('c'),
            'redacted'    => true,
            'prompt_data' => [
                'markdown_context' => $redactedMarkdown,
            ],
        ];

        $queued = false;
        if ($enqueuer !== null) {
            try {
                $queued = (bool) $enqueuer(self::HIVE_QUEUE_KEY, $job);
            } catch (\Throwable) {
                $queued = false;
            }
        } else {
            $queued = $this->enqueueViaHive($job);
        }

        return [
            'queued' => $queued,
            'queue'  => self::HIVE_QUEUE_KEY,
            'job'    => $job,
        ];
    }

    /** @param array<string, mixed> $job */
    private function enqueueViaHive(array $job): bool
    {
        // Preferred path: glpi-hive Queue class if installed.
        if (class_exists('GlpiPlugin\\Hive\\Queue') && method_exists('GlpiPlugin\\Hive\\Queue', 'enqueue')) {
            try {
                return (bool) \GlpiPlugin\Hive\Queue::enqueue(self::HIVE_QUEUE_KEY, $job);
            } catch (\Throwable) {
                return false;
            }
        }

        return false;
    }
}
