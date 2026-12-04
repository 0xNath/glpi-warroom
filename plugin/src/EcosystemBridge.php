<?php

/**
 * Fail-open ecosystem integrations bridge for glpi-warroom:
 * - glpi-oncall: current on-call Incident Commander suggestion
 * - glpi-chatbridge: scrubbed stakeholder update broadcast
 * - glpi-realtime: live crisis timeline streaming
 * - glpi-siem-bridge: structured severity transition audit logging
 * - glpi-cmdb-drift: impacted business service configuration drift lookup
 *
 * Every integration fails open: missing plugins or runtime errors never disrupt GLPI.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class EcosystemBridge
{
    private readonly RealtimeBridge $realtime;

    /** @var callable|null */
    private $oncallProvider;

    /** @var callable|null */
    private $chatbridgeSender;

    /** @var callable|null */
    private $siemLogger;

    /** @var callable|null */
    private $cmdbDriftProvider;

    public function __construct(
        ?RealtimeBridge $realtime = null,
        ?callable $oncallProvider = null,
        ?callable $chatbridgeSender = null,
        ?callable $siemLogger = null,
        ?callable $cmdbDriftProvider = null,
    ) {
        $this->realtime = $realtime ?? new RealtimeBridge();
        $this->oncallProvider = $oncallProvider;
        $this->chatbridgeSender = $chatbridgeSender;
        $this->siemLogger = $siemLogger;
        $this->cmdbDriftProvider = $cmdbDriftProvider;
    }

    /**
     * Suggest the current on-call Incident Commander from glpi-oncall.
     *
     * @return array{users_id: int, name: string, schedule: string, source: string}|null
     */
    public function suggestOnCallCommander(int $entitiesId = 0, ?string $serviceName = null): ?array
    {
        try {
            $raw = null;
            if ($this->oncallProvider !== null) {
                $raw = ($this->oncallProvider)($entitiesId, $serviceName);
            } elseif (class_exists('GlpiPlugin\\Oncall\\Schedule') && method_exists('GlpiPlugin\\Oncall\\Schedule', 'getCurrentOnCall')) {
                $raw = \GlpiPlugin\Oncall\Schedule::getCurrentOnCall($entitiesId, $serviceName);
            } elseif (class_exists('GlpiPlugin\\Oncall\\OncallBridge') && method_exists('GlpiPlugin\\Oncall\\OncallBridge', 'getCurrentResponder')) {
                $raw = \GlpiPlugin\Oncall\OncallBridge::getCurrentResponder($entitiesId, $serviceName);
            }

            if (!is_array($raw) || empty($raw['users_id'])) {
                return null;
            }

            return [
                'users_id' => (int) $raw['users_id'],
                'name'     => trim((string) ($raw['name'] ?? ('User #' . (int) $raw['users_id']))),
                'schedule' => trim((string) ($raw['schedule'] ?? 'Primary On-Call')),
                'source'   => 'glpi-oncall',
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Blast a customer-safe stakeholder update through glpi-chatbridge.
     * Always scrubs subject and body before dispatch.
     *
     * @param array<string, mixed> $incident
     * @param list<string>         $channels
     * @return array{sent: bool, source: string, channels: list<string>, subject: string, body: string, redacted: bool}
     */
    public function blastStakeholderUpdate(
        array $incident,
        string $subject,
        string $body,
        array $channels = [],
    ): array {
        $scrubbedSubject = CommTemplate::scrub($subject);
        $scrubbedBody = CommTemplate::scrub($body);
        $redacted = ($scrubbedSubject !== $subject) || ($scrubbedBody !== $body);

        $payload = [
            'plugin'      => 'warroom',
            'event'       => 'warroom.stakeholder_update',
            'incident_id' => (int) ($incident['id'] ?? 0),
            'severity'    => (string) ($incident['severity'] ?? Incident::SEVERITY_SEV2),
            'status'      => (string) ($incident['status'] ?? Incident::STATUS_INVESTIGATING),
            'entities_id' => (int) ($incident['entities_id'] ?? 0),
            'channels'    => array_values($channels),
            'subject'     => $scrubbedSubject,
            'body'        => $scrubbedBody,
            'redacted'    => true,
        ];

        $sent = false;
        try {
            if ($this->chatbridgeSender !== null) {
                $sent = (bool) ($this->chatbridgeSender)($payload);
            } elseif (class_exists('GlpiPlugin\\Chatbridge\\Dispatcher') && method_exists('GlpiPlugin\\Chatbridge\\Dispatcher', 'broadcast')) {
                $sent = (bool) \GlpiPlugin\Chatbridge\Dispatcher::broadcast($payload);
            } elseif (class_exists('GlpiPlugin\\Chatbridge\\Notifier') && method_exists('GlpiPlugin\\Chatbridge\\Notifier', 'send')) {
                $sent = (bool) \GlpiPlugin\Chatbridge\Notifier::send($payload);
            }
        } catch (\Throwable) {
            $sent = false;
        }

        return [
            'sent'     => $sent,
            'source'   => 'glpi-chatbridge',
            'channels' => array_values($channels),
            'subject'  => $scrubbedSubject,
            'body'     => $scrubbedBody,
            'redacted' => $redacted,
        ];
    }

    /**
     * Stream a live crisis timeline entry via glpi-realtime.
     *
     * @param array<string, mixed> $entry
     */
    public function streamTimelineEntry(int $incidentId, array $entry): bool
    {
        try {
            $visibility = (string) ($entry['visibility'] ?? TimelineEntry::VISIBILITY_INTERNAL);
            $message = (string) ($entry['message'] ?? '');
            if ($visibility === TimelineEntry::VISIBILITY_PUBLIC) {
                $message = CommTemplate::scrub($message);
            }

            return $this->realtime->publish(RealtimeBridge::EVENT_TIMELINE_ENTRY, [
                'incident_id' => $incidentId,
                'entry_id'    => (int) ($entry['id'] ?? 0),
                'type'        => (string) ($entry['type'] ?? TimelineEntry::TYPE_UPDATE),
                'visibility'  => $visibility,
                'message'     => $message,
                'created_at'  => (string) ($entry['created_at'] ?? gmdate('Y-m-d H:i:s')),
            ]);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Log an incident severity transition to glpi-siem-bridge (fail-open).
     */
    public function logSeverityTransition(
        int $incidentId,
        string $fromSeverity,
        string $toSeverity,
        int $actorId = 0,
        string $reason = '',
        ?string $timestamp = null,
    ): bool {
        $event = [
            'source'        => 'glpi-warroom',
            'event_type'    => 'warroom.severity_transition',
            'incident_id'   => $incidentId,
            'from_severity' => $fromSeverity,
            'to_severity'   => $toSeverity,
            'actor_id'      => $actorId,
            'reason'        => CommTemplate::scrub(trim($reason)),
            'timestamp'     => $timestamp ?? gmdate('c'),
        ];

        try {
            if ($this->siemLogger !== null) {
                return (bool) ($this->siemLogger)($event);
            }
            if (class_exists('GlpiPlugin\\SiemBridge\\EventEmitter') && method_exists('GlpiPlugin\\SiemBridge\\EventEmitter', 'emit')) {
                return (bool) \GlpiPlugin\SiemBridge\EventEmitter::emit('warroom.severity_transition', $event);
            }
            if (class_exists('GlpiPlugin\\SiemBridge\\SiemLogger') && method_exists('GlpiPlugin\\SiemBridge\\SiemLogger', 'log')) {
                return (bool) \GlpiPlugin\SiemBridge\SiemLogger::log($event);
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /**
     * Link affected business services with recent configuration drifts from glpi-cmdb-drift.
     *
     * @param list<string> $serviceNames
     * @return array{available: bool, source: string, drifts: list<array<string, mixed>>}
     */
    public function findImpactedCmdbDrift(array $serviceNames, int $entitiesId = 0): array
    {
        $cleanNames = array_values(array_filter(array_map('trim', $serviceNames), static fn (string $n): bool => $n !== ''));
        if ($cleanNames === []) {
            return [
                'available' => $this->isCmdbDriftAvailable(),
                'source'    => 'glpi-cmdb-drift',
                'drifts'    => [],
            ];
        }

        try {
            $raw = null;
            $available = false;

            if ($this->cmdbDriftProvider !== null) {
                $available = true;
                $raw = ($this->cmdbDriftProvider)($cleanNames, $entitiesId);
            } elseif (class_exists('GlpiPlugin\\CmdbDrift\\DriftAnalyzer') && method_exists('GlpiPlugin\\CmdbDrift\\DriftAnalyzer', 'findByServices')) {
                $available = true;
                $raw = \GlpiPlugin\CmdbDrift\DriftAnalyzer::findByServices($cleanNames, $entitiesId);
            } elseif (class_exists('GlpiPlugin\\CmdbDrift\\DriftDetector') && method_exists('GlpiPlugin\\CmdbDrift\\DriftDetector', 'getDriftsForServices')) {
                $available = true;
                $raw = \GlpiPlugin\CmdbDrift\DriftDetector::getDriftsForServices($cleanNames, $entitiesId);
            }

            if (!$available || !is_array($raw)) {
                return [
                    'available' => $available,
                    'source'    => 'glpi-cmdb-drift',
                    'drifts'    => [],
                ];
            }

            $drifts = [];
            foreach ($raw as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $drifts[] = [
                    'service'     => (string) ($item['service'] ?? ''),
                    'ci_name'     => (string) ($item['ci_name'] ?? ''),
                    'drift_type'  => (string) ($item['drift_type'] ?? 'config_change'),
                    'severity'    => (string) ($item['severity'] ?? 'medium'),
                    'detected_at' => (string) ($item['detected_at'] ?? ''),
                ];
            }

            return [
                'available' => true,
                'source'    => 'glpi-cmdb-drift',
                'drifts'    => $drifts,
            ];
        } catch (\Throwable) {
            return [
                'available' => false,
                'source'    => 'glpi-cmdb-drift',
                'drifts'    => [],
            ];
        }
    }

    /**
     * Report availability of each optional ecosystem integration.
     *
     * @return array<string, bool>
     */
    public function integrationStatus(): array
    {
        return [
            'glpi-oncall'      => $this->oncallProvider !== null
                || class_exists('GlpiPlugin\\Oncall\\Schedule')
                || class_exists('GlpiPlugin\\Oncall\\OncallBridge'),
            'glpi-chatbridge'  => $this->chatbridgeSender !== null
                || class_exists('GlpiPlugin\\Chatbridge\\Dispatcher')
                || class_exists('GlpiPlugin\\Chatbridge\\Notifier'),
            'glpi-realtime'    => class_exists('GlpiPlugin\\Realtime\\Settings'),
            'glpi-siem-bridge' => $this->siemLogger !== null
                || class_exists('GlpiPlugin\\SiemBridge\\EventEmitter')
                || class_exists('GlpiPlugin\\SiemBridge\\SiemLogger'),
            'glpi-cmdb-drift'  => $this->isCmdbDriftAvailable(),
        ];
    }

    private function isCmdbDriftAvailable(): bool
    {
        return $this->cmdbDriftProvider !== null
            || class_exists('GlpiPlugin\\CmdbDrift\\DriftAnalyzer')
            || class_exists('GlpiPlugin\\CmdbDrift\\DriftDetector');
    }
}
