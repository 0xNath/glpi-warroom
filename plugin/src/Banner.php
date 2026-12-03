<?php

/**
 * Self-Service Incident Banner & Ticket Deflection builder/renderer.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class Banner
{
    private readonly Incident $incidents;
    private readonly RealtimeBridge $realtime;

    public function __construct(
        private readonly StorageInterface $storage,
        ?RealtimeBridge $realtime = null,
    ) {
        $this->incidents = new Incident($storage);
        $this->realtime = $realtime ?? new RealtimeBridge();
    }

    /**
     * Build active incident banner payloads scoped to the current user and GLPI entities.
     *
     * @param list<int> $activeEntities
     * @param list<int> $ancestorEntities
     * @return list<array<string, mixed>>
     */
    public function buildForUser(
        int $userId,
        array $activeEntities,
        array $ancestorEntities = [],
    ): array {
        $activeIncidents = $this->incidents->listActiveForEntities($activeEntities, $ancestorEntities);
        $servicesById = [];
        foreach ($this->storage->listAllServices() as $svc) {
            $servicesById[(int) $svc['id']] = (string) $svc['name'];
        }

        $banners = [];
        foreach ($activeIncidents as $incident) {
            $id = (int) $incident['id'];
            $serviceNames = [];
            foreach (($incident['service_ids'] ?? []) as $sid) {
                $sid = (int) $sid;
                if (isset($servicesById[$sid])) {
                    $serviceNames[] = $servicesById[$sid];
                }
            }

            $banners[] = [
                'incident_id'             => $id,
                'title'                   => (string) $incident['title'],
                'summary'                 => (string) ($incident['summary'] ?? ''),
                'severity'                => (string) $incident['severity'],
                'status'                  => (string) $incident['status'],
                'entities_id'             => (int) $incident['entities_id'],
                'is_recursive'            => !empty($incident['is_recursive']),
                'services'                => $serviceNames,
                'impact_count'            => (int) ($incident['impact_count'] ?? 0),
                'deflected_tickets_count' => (int) ($incident['deflected_tickets_count'] ?? 0),
                'user_impacted'           => $userId > 0 && $this->storage->isUserImpacted($id, $userId),
                'started_at'              => (string) $incident['started_at'],
            ];
        }

        return $banners;
    }

    /**
     * Render HTML for Self-Service incident banners with 1-click "I'm impacted" deflection buttons.
     *
     * @param list<array<string, mixed>> $banners
     */
    public function renderHtml(
        array $banners,
        string $endpointUrl = '/plugins/warroom/ajax/impacted.php',
        string $statusPageUrl = '/plugins/warroom/front/status.php',
        string $csrfToken = '',
    ): string {
        if ($banners === []) {
            return '';
        }

        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = '<div class="warroom-banner-container" role="region" aria-label="Active Major Incidents" '
            . 'data-endpoint="' . $e($endpointUrl) . '" data-csrf="' . $e($csrfToken) . '">';

        foreach ($banners as $banner) {
            $id = (int) $banner['incident_id'];
            $severity = (string) $banner['severity'];
            $status = (string) $banner['status'];
            $title = (string) $banner['title'];
            $summary = (string) ($banner['summary'] ?? '');
            $impactCount = (int) ($banner['impact_count'] ?? 0);
            $userImpacted = !empty($banner['user_impacted']);
            $services = is_array($banner['services'] ?? null) ? $banner['services'] : [];

            $servicesText = $services !== []
                ? '<span class="warroom-banner-services">Affected: ' . $e(implode(', ', $services)) . '</span>'
                : '';

            $btnDisabled = $userImpacted ? ' disabled aria-pressed="true"' : ' aria-pressed="false"';
            $btnLabel = $userImpacted ? 'Subscribed to updates' : "I'm impacted";

            $html .= '<div class="warroom-banner warroom-severity-' . $e($severity) . '" data-incident-id="' . $id . '">'
                . '<div class="warroom-banner-body">'
                . '<span class="warroom-badge">' . $e(strtoupper($severity)) . '</span> '
                . '<strong class="warroom-banner-title">' . $e($title) . '</strong> '
                . '<span class="warroom-banner-status">(' . $e($status) . ')</span>'
                . ($summary !== '' ? '<p class="warroom-banner-summary">' . $e($summary) . '</p>' : '')
                . $servicesText
                . '</div>'
                . '<div class="warroom-banner-actions">'
                . '<button type="button" class="warroom-impacted-btn" data-incident-id="' . $id . '"' . $btnDisabled . '>'
                . $e($btnLabel)
                . '</button>'
                . '<span class="warroom-impact-count" data-incident-id="' . $id . '">'
                . $impactCount . ' impacted'
                . '</span>'
                . '<a class="warroom-status-link" href="' . $e($statusPageUrl) . '">Status page</a>'
                . '</div>'
                . '</div>';
        }

        $html .= '</div>';
        return $html;
    }

    /**
     * Broadcast a live banner update through glpi-realtime Valkey (fails open if unavailable).
     *
     * @param array<string, mixed> $incident
     */
    public function broadcast(string $eventType, array $incident): bool
    {
        return $this->realtime->publish($eventType, [
            'incident_id'             => (int) ($incident['id'] ?? 0),
            'title'                   => (string) ($incident['title'] ?? ''),
            'severity'                => (string) ($incident['severity'] ?? Incident::SEVERITY_SEV2),
            'status'                  => (string) ($incident['status'] ?? Incident::STATUS_INVESTIGATING),
            'entities_id'             => (int) ($incident['entities_id'] ?? 0),
            'is_recursive'            => !empty($incident['is_recursive']),
            'impact_count'            => (int) ($incident['impact_count'] ?? 0),
            'deflected_tickets_count' => (int) ($incident['deflected_tickets_count'] ?? 0),
        ]);
    }
}
