<?php

/**
 * Blameless Post-Mortem Exporter (Markdown & JSON) with MTTD/MTTA/MTTR metrics,
 * 5-Whys contributing factors, owned/dated action items, "What Went Well" section,
 * and strict external-audience isolation (zero internal notes or raw secrets leak).
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class PostmortemExporter
{
    public const AUDIENCE_INTERNAL = 'internal';
    public const AUDIENCE_EXTERNAL = 'external';

    public const SCHEMA_VERSION = '0.2.0';

    /** @var list<string> */
    public const VALID_AUDIENCES = [
        self::AUDIENCE_INTERNAL,
        self::AUDIENCE_EXTERNAL,
    ];

    private readonly Incident $incidents;
    private readonly TimelineEntry $timeline;

    public function __construct(private readonly StorageInterface $storage)
    {
        $this->incidents = new Incident($storage);
        $this->timeline = new TimelineEntry($storage);
    }

    /**
     * Build the structured, redacted blameless post-mortem report payload.
     *
     * @param array<string, mixed> $options Supported keys:
     *                                      - audience: 'internal'|'external' (default 'internal')
     *                                      - user_directory: array<int, string>
     *                                      - now: ?string (UTC timestamp)
     *                                      - occurred_at: ?string (UTC timestamp for MTTD)
     *                                      - acknowledged_at: ?string (UTC timestamp for MTTA)
     *                                      - contributing_factors: list<string>
     *                                      - five_whys: list<string>
     *                                      - action_items: list<array{title: string, owner?: string, due_date?: string, status?: string}|string>
     *                                      - what_went_well: list<string>
     *                                      - internal_notes: string (omitted completely when audience === 'external')
     * @return array<string, mixed>
     */
    public function buildReport(int $incidentId, array $options = []): array
    {
        $audience = (string) ($options['audience'] ?? self::AUDIENCE_INTERNAL);
        if (!in_array($audience, self::VALID_AUDIENCES, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid post-mortem audience: %s', $audience));
        }

        $incident = $this->incidents->find($incidentId);
        if ($incident === null) {
            throw new \RuntimeException(sprintf('Incident #%d not found.', $incidentId));
        }

        $isExternal = $audience === self::AUDIENCE_EXTERNAL;
        $now = isset($options['now']) && is_string($options['now']) ? $options['now'] : null;

        /** @var array<int, string> $userDirectory */
        $userDirectory = is_array($options['user_directory'] ?? null) ? $options['user_directory'] : [];

        // All timeline entries are used to compute accurate internal operational metrics (MTTD/MTTA/MTTR).
        $allEntries = $this->timeline->listForIncident($incidentId);
        // External reports strictly exclude all internal-only timeline entries.
        $visibleEntries = $isExternal
            ? $this->timeline->listForIncident($incidentId, TimelineEntry::VISIBILITY_PUBLIC)
            : $allEntries;

        $services = [];
        foreach (($incident['service_ids'] ?? []) as $sid) {
            $svc = $this->storage->findService((int) $sid);
            if ($svc !== null) {
                $services[] = CommTemplate::scrub((string) $svc['name']);
            }
        }

        $metrics = $this->computeMetrics($incident, $allEntries, $services, $options, $now);

        $roleLabels = [
            Incident::ROLE_COMMANDER  => 'Incident Commander',
            Incident::ROLE_TECH_LEAD  => 'Technical Lead',
            Incident::ROLE_COMMS_LEAD => 'Communications Lead',
            Incident::ROLE_SCRIBE     => 'Scribe',
        ];
        $roles = [];
        $rawRoles = is_array($incident['roles'] ?? null) ? $incident['roles'] : [];
        foreach ($roleLabels as $roleKey => $roleLabel) {
            if (isset($rawRoles[$roleKey])) {
                $uid = (int) $rawRoles[$roleKey]['users_id'];
                $assignee = $isExternal
                    ? 'Assigned (' . $roleLabel . ')'
                    : CommTemplate::scrub($userDirectory[$uid] ?? ('User #' . $uid));
                $roles[$roleKey] = [
                    'label'       => $roleLabel,
                    'assigned'    => true,
                    'assignee'    => $assignee,
                    'assigned_at' => (string) ($rawRoles[$roleKey]['assigned_at'] ?? ''),
                ];
            } else {
                $roles[$roleKey] = [
                    'label'       => $roleLabel,
                    'assigned'    => false,
                    'assignee'    => 'Unassigned',
                    'assigned_at' => null,
                ];
            }
        }

        $redactedTimeline = [];
        $actionItems = [];
        foreach ($visibleEntries as $entry) {
            $type = (string) ($entry['type'] ?? TimelineEntry::TYPE_UPDATE);
            $visibility = (string) ($entry['visibility'] ?? TimelineEntry::VISIBILITY_INTERNAL);
            if ($isExternal && $visibility !== TimelineEntry::VISIBILITY_PUBLIC) {
                continue;
            }
            $scrubbedMsg = CommTemplate::scrub((string) ($entry['message'] ?? ''));
            $redactedTimeline[] = [
                'created_at' => (string) ($entry['created_at'] ?? ''),
                'type'       => $type,
                'visibility' => $visibility,
                'message'    => $scrubbedMsg,
            ];

            if ($type === TimelineEntry::TYPE_ACTION_ITEM) {
                $actionItems[] = [
                    'title'    => $scrubbedMsg,
                    'owner'    => 'Unassigned',
                    'due_date' => 'TBD',
                    'status'   => 'open',
                ];
            }
        }

        // Merge explicit action items (structured with owner/due_date/status)
        if (is_array($options['action_items'] ?? null)) {
            foreach ($options['action_items'] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $actionItems[] = [
                        'title'    => CommTemplate::scrub(trim($item)),
                        'owner'    => 'Unassigned',
                        'due_date' => 'TBD',
                        'status'   => 'open',
                    ];
                } elseif (is_array($item)) {
                    // External reports omit items explicitly marked internal_only => true
                    if ($isExternal && !empty($item['internal_only'])) {
                        continue;
                    }
                    $itemTitle = trim((string) ($item['title'] ?? ''));
                    if ($itemTitle === '') {
                        continue;
                    }
                    $owner = trim((string) ($item['owner'] ?? 'Unassigned'));
                    $dueDate = trim((string) ($item['due_date'] ?? 'TBD'));
                    $itemStatus = trim((string) ($item['status'] ?? 'open'));
                    $actionItems[] = [
                        'title'    => CommTemplate::scrub($itemTitle),
                        'owner'    => $isExternal ? 'Engineering Team' : CommTemplate::scrub($owner !== '' ? $owner : 'Unassigned'),
                        'due_date' => CommTemplate::scrub($dueDate !== '' ? $dueDate : 'TBD'),
                        'status'   => $itemStatus !== '' ? $itemStatus : 'open',
                    ];
                }
            }
        }

        $rootCause = CommTemplate::scrub(trim((string) ($incident['root_cause'] ?? '')));
        $summary = CommTemplate::scrub(trim((string) ($incident['summary'] ?? '')));

        $fiveWhys = [];
        if (is_array($options['five_whys'] ?? null)) {
            foreach ($options['five_whys'] as $why) {
                $w = trim((string) $why);
                if ($w !== '') {
                    $fiveWhys[] = CommTemplate::scrub($w);
                }
            }
        }
        if ($fiveWhys === [] && $rootCause !== '') {
            $fiveWhys[] = $rootCause;
        }

        $contributingFactors = [];
        if (is_array($options['contributing_factors'] ?? null)) {
            foreach ($options['contributing_factors'] as $factor) {
                $f = trim((string) $factor);
                if ($f !== '') {
                    $contributingFactors[] = CommTemplate::scrub($f);
                }
            }
        }

        $whatWentWell = [];
        if (is_array($options['what_went_well'] ?? null)) {
            foreach ($options['what_went_well'] as $good) {
                $g = trim((string) $good);
                if ($g !== '') {
                    $whatWentWell[] = CommTemplate::scrub($g);
                }
            }
        }

        $report = [
            'schema_version'       => self::SCHEMA_VERSION,
            'blameless'            => true,
            'audience'             => $audience,
            'generated_at'         => $now ?? gmdate('Y-m-d H:i:s'),
            'incident'             => [
                'id'          => $incidentId,
                'title'       => CommTemplate::scrub((string) $incident['title']),
                'severity'    => strtoupper((string) $incident['severity']),
                'status'      => (string) $incident['status'],
                'started_at'  => (string) $incident['started_at'],
                'resolved_at' => $incident['resolved_at'] !== null ? (string) $incident['resolved_at'] : null,
                'problems_id' => $isExternal ? null : ($incident['problems_id'] !== null ? (int) $incident['problems_id'] : null),
                'tickets_id'  => $isExternal ? null : ($incident['tickets_id'] !== null ? (int) $incident['tickets_id'] : null),
            ],
            'executive_summary'    => $summary !== '' ? $summary : 'Summary pending review.',
            'root_cause'           => $rootCause !== '' ? $rootCause : 'Root cause analysis in progress.',
            'metrics'              => $metrics,
            'roles'                => $roles,
            'timeline'             => $redactedTimeline,
            'contributing_factors' => $contributingFactors,
            'five_whys'            => $fiveWhys,
            'action_items'         => $actionItems,
            'what_went_well'       => $whatWentWell,
        ];

        if (!$isExternal && isset($options['internal_notes']) && is_string($options['internal_notes']) && trim($options['internal_notes']) !== '') {
            $report['internal_notes'] = CommTemplate::scrub(trim($options['internal_notes']));
        }

        return $report;
    }

    /**
     * Export the blameless post-mortem report as structured JSON.
     *
     * @param array<string, mixed> $options
     */
    public function exportJson(int $incidentId, array $options = []): string
    {
        $report = $this->buildReport($incidentId, $options);
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('Failed to encode post-mortem report as JSON.');
        }
        return $json;
    }

    /**
     * Export the blameless post-mortem report as structured Markdown.
     *
     * @param array<string, mixed> $options
     */
    public function exportMarkdown(int $incidentId, array $options = []): string
    {
        $report = $this->buildReport($incidentId, $options);
        $inc = $report['incident'];
        $metrics = $report['metrics'];
        $isExternal = $report['audience'] === self::AUDIENCE_EXTERNAL;

        $lines = [];
        $lines[] = sprintf('# Blameless Post-Mortem: %s', (string) $inc['title']);
        $lines[] = '';
        $lines[] = sprintf(
            '> **Audience**: %s | **Incident**: #%d | **Severity**: %s | **Status**: %s',
            $isExternal ? 'External (Customer-Safe)' : 'Internal',
            (int) $inc['id'],
            (string) $inc['severity'],
            (string) $inc['status'],
        );
        $lines[] = '';

        $lines[] = '## Executive Summary';
        $lines[] = '';
        $lines[] = (string) $report['executive_summary'];
        $lines[] = '';

        $lines[] = '## Impact & Metrics (MTTD / MTTA / MTTR)';
        $lines[] = '';
        $lines[] = '| Metric | Value |';
        $lines[] = '|---|---|';
        $lines[] = sprintf('| Started (UTC) | %s |', (string) $inc['started_at']);
        $lines[] = sprintf('| Resolved (UTC) | %s |', $inc['resolved_at'] !== null ? (string) $inc['resolved_at'] : 'Ongoing');
        $lines[] = sprintf('| MTTD (Mean Time To Detect) | %s |', (string) $metrics['mttd']);
        $lines[] = sprintf('| MTTA (Mean Time To Acknowledge) | %s |', (string) $metrics['mtta']);
        $lines[] = sprintf('| MTTR (Mean Time To Resolve) | %s |', (string) $metrics['mttr']);
        $lines[] = sprintf('| Impacted Services | %s |', $metrics['impacted_services'] !== [] ? implode(', ', $metrics['impacted_services']) : 'None');
        $lines[] = sprintf('| Impacted Users | %d |', (int) $metrics['impacted_users']);
        $lines[] = sprintf('| Deflected Tickets | %d |', (int) $metrics['deflected_tickets']);
        $lines[] = '';

        $lines[] = '## ICS Crisis Roles';
        $lines[] = '';
        foreach ($report['roles'] as $role) {
            $lines[] = sprintf('- **%s**: %s', (string) $role['label'], (string) $role['assignee']);
        }
        $lines[] = '';

        $lines[] = '## Chronological Redacted Timeline (UTC)';
        $lines[] = '';
        if ($report['timeline'] === []) {
            $lines[] = '_No public timeline entries recorded._';
        } else {
            foreach ($report['timeline'] as $entry) {
                $lines[] = sprintf(
                    '- **%s** `[%s]` %s',
                    (string) $entry['created_at'],
                    (string) $entry['type'],
                    (string) $entry['message'],
                );
            }
        }
        $lines[] = '';

        $lines[] = '## Contributing Factors & 5-Whys Analysis';
        $lines[] = '';
        $lines[] = '### Root Cause';
        $lines[] = '';
        $lines[] = (string) $report['root_cause'];
        $lines[] = '';

        if ($report['contributing_factors'] !== []) {
            $lines[] = '### Contributing Factors';
            $lines[] = '';
            foreach ($report['contributing_factors'] as $factor) {
                $lines[] = '- ' . (string) $factor;
            }
            $lines[] = '';
        }

        $lines[] = '### 5-Whys Structure';
        $lines[] = '';
        if ($report['five_whys'] === []) {
            for ($i = 1; $i <= 5; $i++) {
                $lines[] = sprintf('%d. **Why %d**: _To be completed during blameless review._', $i, $i);
            }
        } else {
            foreach ($report['five_whys'] as $idx => $why) {
                $lines[] = sprintf('%d. **Why %d**: %s', $idx + 1, $idx + 1, (string) $why);
            }
        }
        $lines[] = '';

        $lines[] = '## Action Items';
        $lines[] = '';
        if ($report['action_items'] === []) {
            $lines[] = '| Action | Owner | Due Date | Status |';
            $lines[] = '|---|---|---|---|';
            $lines[] = '| Define preventive follow-up actions | Unassigned | TBD | open |';
        } else {
            $lines[] = '| Action | Owner | Due Date | Status |';
            $lines[] = '|---|---|---|---|';
            foreach ($report['action_items'] as $item) {
                $lines[] = sprintf(
                    '| %s | %s | %s | %s |',
                    str_replace('|', '\\|', (string) $item['title']),
                    str_replace('|', '\\|', (string) $item['owner']),
                    str_replace('|', '\\|', (string) $item['due_date']),
                    str_replace('|', '\\|', (string) $item['status']),
                );
            }
        }
        $lines[] = '';

        $lines[] = '## What Went Well';
        $lines[] = '';
        if ($report['what_went_well'] === []) {
            $lines[] = '- _Capture detection, coordination, or mitigation wins during the blameless review._';
        } else {
            foreach ($report['what_went_well'] as $good) {
                $lines[] = '- ' . (string) $good;
            }
        }
        $lines[] = '';

        if (!$isExternal && isset($report['internal_notes'])) {
            $lines[] = '## Internal Notes';
            $lines[] = '';
            $lines[] = (string) $report['internal_notes'];
            $lines[] = '';
        }

        return CommTemplate::scrub(implode("\n", $lines));
    }

    /**
     * Convenience wrapper for customer-safe external Markdown export.
     *
     * @param array<string, mixed> $options
     */
    public function exportExternalMarkdown(int $incidentId, array $options = []): string
    {
        $options['audience'] = self::AUDIENCE_EXTERNAL;
        return $this->exportMarkdown($incidentId, $options);
    }

    /**
     * Convenience wrapper for customer-safe external JSON export.
     *
     * @param array<string, mixed> $options
     */
    public function exportExternalJson(int $incidentId, array $options = []): string
    {
        $options['audience'] = self::AUDIENCE_EXTERNAL;
        return $this->exportJson($incidentId, $options);
    }

    /**
     * Compute MTTD, MTTA, MTTR and user/service impact metrics.
     *
     * @param array<string, mixed>       $incident
     * @param list<array<string, mixed>> $allEntries
     * @param list<string>               $services
     * @param array<string, mixed>       $options
     * @return array<string, mixed>
     */
    private function computeMetrics(
        array $incident,
        array $allEntries,
        array $services,
        array $options,
        ?string $now,
    ): array {
        $startedAt = (string) ($incident['started_at'] ?? gmdate('Y-m-d H:i:s'));
        $resolvedAt = $incident['resolved_at'] !== null ? (string) $incident['resolved_at'] : null;

        $startTs = strtotime($startedAt . ' UTC');
        $endRef = $resolvedAt ?? ($now ?? gmdate('Y-m-d H:i:s'));
        $endTs = strtotime($endRef . ' UTC');

        // MTTD: occurred_at (explicit or earliest pre-start alert entry) -> started_at
        $occurredAt = isset($options['occurred_at']) && is_string($options['occurred_at'])
            ? $options['occurred_at']
            : null;
        if ($occurredAt === null && $startTs !== false) {
            foreach ($allEntries as $entry) {
                $type = (string) ($entry['type'] ?? '');
                if ($type !== TimelineEntry::TYPE_SYSTEM && $type !== TimelineEntry::TYPE_DYNATRACE) {
                    continue;
                }
                $ts = strtotime((string) ($entry['created_at'] ?? '') . ' UTC');
                if ($ts !== false && $ts < $startTs) {
                    $occurredAt = (string) $entry['created_at'];
                    break;
                }
            }
        }

        $mttdSeconds = null;
        if ($occurredAt !== null && $startTs !== false) {
            $occTs = strtotime($occurredAt . ' UTC');
            if ($occTs !== false && $startTs >= $occTs) {
                $mttdSeconds = $startTs - $occTs;
            }
        }

        // MTTA: started_at -> acknowledged_at (explicit, or first role_change / non-initial entry)
        $ackAt = isset($options['acknowledged_at']) && is_string($options['acknowledged_at'])
            ? $options['acknowledged_at']
            : null;
        if ($ackAt === null && $startTs !== false) {
            foreach ($allEntries as $entry) {
                $type = (string) ($entry['type'] ?? '');
                $ts = strtotime((string) ($entry['created_at'] ?? '') . ' UTC');
                if ($ts === false || $ts < $startTs) {
                    continue;
                }
                if ($type === TimelineEntry::TYPE_ROLE_CHANGE || $ts > $startTs) {
                    $ackAt = (string) $entry['created_at'];
                    break;
                }
            }
        }

        $mttaSeconds = null;
        if ($ackAt !== null && $startTs !== false) {
            $ackTs = strtotime($ackAt . ' UTC');
            if ($ackTs !== false && $ackTs >= $startTs) {
                $mttaSeconds = $ackTs - $startTs;
            }
        }

        // MTTR: started_at -> resolved_at (or $now if ongoing)
        $mttrSeconds = null;
        if ($startTs !== false && $endTs !== false && $endTs >= $startTs) {
            $mttrSeconds = $endTs - $startTs;
        }

        return [
            'mttd_seconds'      => $mttdSeconds,
            'mttd'              => $mttdSeconds !== null ? self::formatSeconds($mttdSeconds) : 'N/A',
            'mtta_seconds'      => $mttaSeconds,
            'mtta'              => $mttaSeconds !== null ? self::formatSeconds($mttaSeconds) : 'N/A',
            'mttr_seconds'      => $mttrSeconds,
            'mttr'              => $mttrSeconds !== null
                ? self::formatSeconds($mttrSeconds) . ($resolvedAt === null ? ' (ongoing)' : '')
                : 'N/A',
            'impacted_services' => $services,
            'impacted_users'    => (int) ($incident['impact_count'] ?? 0),
            'deflected_tickets' => (int) ($incident['deflected_tickets_count'] ?? 0),
        ];
    }

    public static function formatSeconds(int $seconds): string
    {
        if ($seconds < 0) {
            return 'N/A';
        }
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

        return implode(' ', $parts);
    }
}
