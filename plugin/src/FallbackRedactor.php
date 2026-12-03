<?php

/**
 * Built-in secret and RGPD/PII fallback redactor used when glpi-documentaliste is not installed.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class FallbackRedactor
{
    /**
     * Redact common credentials, tokens, private keys, and personal data from text.
     */
    public static function redact(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $patterns = [
            // PEM private keys
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9 ]*PRIVATE KEY-----/' => '[REDACTED:PRIVATE_KEY]',
            // JWTs (three base64url segments starting with eyJ)
            '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/' => '[REDACTED:JWT]',
            // AWS access key IDs
            '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/' => '[REDACTED:AWS_KEY]',
            // GitHub / GitLab / Slack / Stripe-like tokens
            '/\b(?:ghp|gho|ghu|ghs|ghr|glpat|xoxb|xoxp|sk_live|sk_test)_[A-Za-z0-9_-]{12,}\b/' => '[REDACTED:API_TOKEN]',
            // Authorization Bearer headers
            '/\b(Bearer\s+)[A-Za-z0-9._~+\/-]{12,}=*/i' => '$1[REDACTED:TOKEN]',
            // Key-value secret assignments (password=, api_key:, token=, secret=)
            '/\b((?:password|passwd|pwd|secret|api[_-]?key|access[_-]?token|auth[_-]?token)\s*[:=]\s*)([\'"]?)([^\s\'",;]{4,})\2/i' => '$1[REDACTED:SECRET]',
            // Email addresses (RGPD / PII)
            '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/' => '[REDACTED:EMAIL]',
            // IPv4 addresses (infrastructure / PII)
            '/\b(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\b/' => '[REDACTED:IP]',
            // Payment card-like 13-19 digit sequences separated by spaces or dashes
            '/\b(?:\d[ -]*?){13,19}\b/' => '[REDACTED:CARD]',
        ];

        $redacted = $text;
        foreach ($patterns as $pattern => $replacement) {
            $result = preg_replace($pattern, $replacement, $redacted);
            if ($result !== null) {
                $redacted = $result;
            }
        }

        return $redacted;
    }
}
