<?php

/**
 * Structured FR/EN stakeholder status-update templates with automatic secret & PII scrubbing.
 *
 * Fails open to built-in FallbackRedactor if SecretGuard / glpi-documentaliste is absent,
 * and always runs FallbackRedactor as defense-in-depth so customer-facing messages never
 * leak credentials, tokens, emails, IPv4 addresses, or card numbers.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class CommTemplate
{
    public const LOCALE_EN = 'en';
    public const LOCALE_FR = 'fr';

    /** @var list<string> */
    public const SUPPORTED_LOCALES = [
        self::LOCALE_EN,
        self::LOCALE_FR,
    ];

    /** @var list<string> */
    public const SUPPORTED_STATUSES = [
        Incident::STATUS_INVESTIGATING,
        Incident::STATUS_IDENTIFIED,
        Incident::STATUS_MONITORING,
        Incident::STATUS_RESOLVED,
    ];

    /**
     * Scrub accidental secrets and PII via fail-open SecretGuard / Documentaliste + FallbackRedactor.
     */
    public static function scrub(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $scrubbed = $text;

        // 1. Optional glpi-secret-guard integration (fail-open).
        foreach ([
            ['GlpiPlugin\\SecretGuard\\SecretGuard', 'redact'],
            ['GlpiPlugin\\SecretGuard\\Redactor', 'redact'],
            ['GlpiPlugin\\Documentaliste\\Detector\\SensitiveContentDetector', 'redact'],
        ] as [$className, $method]) {
            if (class_exists($className) && method_exists($className, $method)) {
                try {
                    $result = $className::$method($scrubbed);
                    if (is_string($result)) {
                        $scrubbed = $result;
                    }
                } catch (\Throwable) {
                    // Fail open to next scrubber / built-in FallbackRedactor.
                }
            }
        }

        // 2. Always apply built-in FallbackRedactor as defense-in-depth.
        return FallbackRedactor::redact($scrubbed);
    }

    /**
     * Render a customer-safe stakeholder update message in FR or EN.
     *
     * @param array<string, mixed> $context Supported keys: title, severity, services, summary,
     *                                      impact, workaround, next_update_minutes, status_url, incident_id.
     * @return array{
     *     locale: string,
     *     status: string,
     *     subject: string,
     *     body: string,
     *     redacted: bool
     * }
     */
    public static function render(
        string $status,
        string $locale = self::LOCALE_EN,
        array $context = [],
    ): array {
        if (!in_array($status, self::SUPPORTED_STATUSES, true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported template status: %s', $status));
        }
        if (!in_array($locale, self::SUPPORTED_LOCALES, true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported template locale: %s', $locale));
        }

        $title = trim((string) ($context['title'] ?? 'Major Incident'));
        $severity = strtoupper(trim((string) ($context['severity'] ?? Incident::SEVERITY_SEV2)));
        $summary = trim((string) ($context['summary'] ?? ''));
        $impact = trim((string) ($context['impact'] ?? ''));
        $workaround = trim((string) ($context['workaround'] ?? ''));
        $nextUpdate = (int) ($context['next_update_minutes'] ?? 30);
        $statusUrl = trim((string) ($context['status_url'] ?? ''));

        $servicesRaw = $context['services'] ?? [];
        if (is_array($servicesRaw)) {
            $servicesList = array_values(array_filter(array_map(
                static fn (mixed $s): string => trim((string) $s),
                $servicesRaw,
            ), static fn (string $s): bool => $s !== ''));
            $servicesText = $servicesList !== [] ? implode(', ', $servicesList) : ($locale === self::LOCALE_FR ? 'Services concernés en cours d\'évaluation' : 'Affected services under assessment');
        } else {
            $servicesText = trim((string) $servicesRaw) !== '' ? trim((string) $servicesRaw) : ($locale === self::LOCALE_FR ? 'Services concernés en cours d\'évaluation' : 'Affected services under assessment');
        }

        [$rawSubject, $rawBody] = $locale === self::LOCALE_FR
            ? self::buildFrench($status, $severity, $title, $servicesText, $summary, $impact, $workaround, $nextUpdate, $statusUrl)
            : self::buildEnglish($status, $severity, $title, $servicesText, $summary, $impact, $workaround, $nextUpdate, $statusUrl);

        $scrubbedSubject = self::scrub($rawSubject);
        $scrubbedBody = self::scrub($rawBody);

        return [
            'locale'   => $locale,
            'status'   => $status,
            'subject'  => $scrubbedSubject,
            'body'     => $scrubbedBody,
            'redacted' => ($scrubbedSubject !== $rawSubject) || ($scrubbedBody !== $rawBody),
        ];
    }

    /** @return array<string, list<string>> */
    public static function availableTemplates(): array
    {
        return [
            'locales'  => self::SUPPORTED_LOCALES,
            'statuses' => self::SUPPORTED_STATUSES,
        ];
    }

    /** @return array{0: string, 1: string} */
    private static function buildEnglish(
        string $status,
        string $severity,
        string $title,
        string $services,
        string $summary,
        string $impact,
        string $workaround,
        int $nextUpdate,
        string $statusUrl,
    ): array {
        $label = match ($status) {
            Incident::STATUS_INVESTIGATING => 'Investigating',
            Incident::STATUS_IDENTIFIED    => 'Identified',
            Incident::STATUS_MONITORING    => 'Monitoring',
            Incident::STATUS_RESOLVED      => 'Resolved',
            default                        => ucfirst($status),
        };

        $subject = sprintf('[%s][%s] %s', $severity, $label, $title);

        $intro = match ($status) {
            Incident::STATUS_INVESTIGATING => 'We are actively investigating an ongoing service disruption.',
            Incident::STATUS_IDENTIFIED    => 'We have identified the root cause of the incident and are implementing a fix.',
            Incident::STATUS_MONITORING    => 'A fix has been applied and we are closely monitoring service stability.',
            Incident::STATUS_RESOLVED      => 'This incident has been resolved and normal service operation has been restored.',
            default                        => 'Status update regarding the ongoing incident.',
        };

        $lines = [
            $intro,
            '',
            'Affected Services: ' . $services,
        ];

        if ($summary !== '') {
            $lines[] = 'Summary: ' . $summary;
        }
        if ($impact !== '') {
            $lines[] = 'Customer Impact: ' . $impact;
        }
        if ($workaround !== '' && $status !== Incident::STATUS_RESOLVED) {
            $lines[] = 'Workaround: ' . $workaround;
        }
        if ($status !== Incident::STATUS_RESOLVED) {
            $lines[] = sprintf('Next Update: Within %d minutes.', max(1, $nextUpdate));
        } else {
            $lines[] = 'Post-Mortem: A blameless post-mortem summary will follow once the review is complete.';
        }
        if ($statusUrl !== '') {
            $lines[] = 'Status Page: ' . $statusUrl;
        }

        return [$subject, implode("\n", $lines)];
    }

    /** @return array{0: string, 1: string} */
    private static function buildFrench(
        string $status,
        string $severity,
        string $title,
        string $services,
        string $summary,
        string $impact,
        string $workaround,
        int $nextUpdate,
        string $statusUrl,
    ): array {
        $label = match ($status) {
            Incident::STATUS_INVESTIGATING => 'En cours d\'investigation',
            Incident::STATUS_IDENTIFIED    => 'Cause identifiée',
            Incident::STATUS_MONITORING    => 'Sous surveillance',
            Incident::STATUS_RESOLVED      => 'Résolu',
            default                        => ucfirst($status),
        };

        $subject = sprintf('[%s][%s] %s', $severity, $label, $title);

        $intro = match ($status) {
            Incident::STATUS_INVESTIGATING => 'Nos équipes investiguent actuellement une perturbation de service en cours.',
            Incident::STATUS_IDENTIFIED    => 'La cause de l\'incident a été identifiée et un correctif est en cours de déploiement.',
            Incident::STATUS_MONITORING    => 'Un correctif a été appliqué et nous surveillons attentivement la stabilité du service.',
            Incident::STATUS_RESOLVED      => 'Cet incident est désormais résolu et le fonctionnement nominal des services est rétabli.',
            default                        => 'Point de situation sur l\'incident en cours.',
        };

        $lines = [
            $intro,
            '',
            'Services impactés : ' . $services,
        ];

        if ($summary !== '') {
            $lines[] = 'Résumé : ' . $summary;
        }
        if ($impact !== '') {
            $lines[] = 'Impact utilisateurs : ' . $impact;
        }
        if ($workaround !== '' && $status !== Incident::STATUS_RESOLVED) {
            $lines[] = 'Contournement : ' . $workaround;
        }
        if ($status !== Incident::STATUS_RESOLVED) {
            $lines[] = sprintf('Prochain point : sous %d minutes.', max(1, $nextUpdate));
        } else {
            $lines[] = 'Post-mortem : Un compte-rendu blameless sera partagé à l\'issue de l\'analyse.';
        }
        if ($statusUrl !== '') {
            $lines[] = 'Page de statut : ' . $statusUrl;
        }

        return [$subject, implode("\n", $lines)];
    }
}
