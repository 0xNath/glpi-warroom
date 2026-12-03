<?php

/**
 * Unit test verifying automatic delegation to
 * GlpiPlugin\Documentaliste\Detector\SensitiveContentDetector::redact() when installed.
 *
 * Runs in its own process so the mock documentaliste class does not affect fallback tests.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Documentaliste\Detector {
    final class SensitiveContentDetector
    {
        public static int $calls = 0;

        public static function redact(string $text): string
        {
            self::$calls++;
            return str_replace('TOP_SECRET_VALUE', '[DOC_REDACTED]', $text);
        }
    }
}

namespace {
    require __DIR__ . '/bootstrap.php';

    use GlpiPlugin\Documentaliste\Detector\SensitiveContentDetector;
    use GlpiPlugin\Warroom\Incident;
    use GlpiPlugin\Warroom\InMemoryStorage;
    use GlpiPlugin\Warroom\PostMortem;

    $storage = new InMemoryStorage();
    $incidents = new Incident($storage);
    $postMortem = new PostMortem($storage);

    $inc = $incidents->create(
        title: 'Secret Leakage Drill',
        summary: 'Contains TOP_SECRET_VALUE in summary',
        severity: Incident::SEVERITY_SEV2,
        startedAt: '2026-12-03 18:00:00',
    );

    $md = $postMortem->generateMarkdown((int) $inc['id']);
    check(SensitiveContentDetector::$calls === 1, 'glpi-documentaliste SensitiveContentDetector::redact() invoked');
    check(!str_contains($md, 'TOP_SECRET_VALUE'), 'secret removed by documentaliste');
    check(str_contains($md, '[DOC_REDACTED]'), 'documentaliste replacement token present');

    finishSuite('documentaliste_integration_test');
}
