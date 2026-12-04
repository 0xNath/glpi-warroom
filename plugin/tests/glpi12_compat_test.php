<?php

declare(strict_types=1);

/**
 * GLPI 12 runtime compatibility regression test for glpi-warroom.
 *
 * Simulates GLPI 12.0.2 where Glpi\Plugin\Hooks::CSRF_COMPLIANT was removed.
 */

namespace Glpi\Plugin {
    if (!class_exists(Hooks::class)) {
        class Hooks
        {
            public const ADD_CSS         = 'add_css';
            public const ADD_JAVASCRIPT  = 'add_javascript';
            public const DISPLAY_CENTRAL = 'display_central';
        }
    }
}

namespace {
    require_once __DIR__ . '/bootstrap.php';
    require_once dirname(__DIR__) . '/setup.php';

    assert(!defined(\Glpi\Plugin\Hooks::class . '::CSRF_COMPLIANT'), 'Test must simulate GLPI 12 without CSRF_COMPLIANT');

    global $PLUGIN_HOOKS;
    $PLUGIN_HOOKS = [];

    plugin_init_warroom();

    if (($PLUGIN_HOOKS['add_css']['warroom'] ?? null) !== ['warroom.css']) {
        fwrite(STDERR, "FAIL: add_css not registered on GLPI 12\n");
        exit(1);
    }
    if (($PLUGIN_HOOKS['add_javascript']['warroom'] ?? null) !== ['warroom.js']) {
        fwrite(STDERR, "FAIL: add_javascript not registered on GLPI 12\n");
        exit(1);
    }
    if (($PLUGIN_HOOKS['display_central']['warroom'] ?? null) !== 'plugin_warroom_display_banner') {
        fwrite(STDERR, "FAIL: display_central not registered on GLPI 12\n");
        exit(1);
    }

    $meta = plugin_version_warroom();
    if (($meta['requirements']['glpi']['min'] ?? '') !== '11.0.0' || version_compare((string) ($meta['requirements']['glpi']['max'] ?? '0'), '12.0.99', '<')) {
        fwrite(STDERR, "FAIL: invalid GLPI version requirements\n");
        exit(1);
    }

    echo "OK: glpi12_compat_test (warroom)\n";
}
