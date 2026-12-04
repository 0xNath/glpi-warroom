<?php

/**
 * glpi-warroom: crisis management, war room & internal status page plugin for GLPI 11 and 12.
 *
 * All optional integrations (glpi-realtime, glpi-hive, glpi-documentaliste) fail open:
 * if any of them is missing or unavailable, GLPI and glpi-warroom continue to operate safely.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

use Glpi\Plugin\Hooks;
use GlpiPlugin\Warroom\Banner;
use GlpiPlugin\Warroom\DbStorage;

define('PLUGIN_WARROOM_VERSION', '0.2.0');
define('PLUGIN_WARROOM_MIN_GLPI', '11.0.0');
define('PLUGIN_WARROOM_MAX_GLPI', '12.0.99');

spl_autoload_register(static function (string $class): void {
    $prefix = 'GlpiPlugin\\Warroom\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

/** @return array<string, mixed> */
function plugin_version_warroom(): array
{
    return [
        'name'         => 'War Room',
        'version'      => PLUGIN_WARROOM_VERSION,
        'author'       => 'glpi-warroom contributors',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://github.com/0xNath/glpi-warroom',
        'requirements' => [
            'glpi' => ['min' => PLUGIN_WARROOM_MIN_GLPI, 'max' => PLUGIN_WARROOM_MAX_GLPI],
            'php'  => ['min' => '8.2'],
        ],
    ];
}

function plugin_warroom_check_prerequisites(): bool
{
    if (version_compare(PHP_VERSION, '8.2.0', '<')) {
        echo 'glpi-warroom requires PHP >= 8.2.';
        return false;
    }
    return true;
}

/** @param bool $verbose */
function plugin_warroom_check_config($verbose = false): bool
{
    return true;
}

function plugin_init_warroom(): void
{
    global $PLUGIN_HOOKS;

    // CSRF compliance for GLPI 11 (constant removed in GLPI 12 where CSRF is built-in).
    if (defined(Hooks::class . '::CSRF_COMPLIANT')) {
        $PLUGIN_HOOKS[Hooks::CSRF_COMPLIANT]['warroom'] = true;
    } else {
        $PLUGIN_HOOKS['csrf_compliant']['warroom'] = true;
    }

    // GLPI deactivates a plugin permanently if its init throws. Always fail open so
    // transient opcache states or missing optional integrations never break GLPI.
    try {
        $PLUGIN_HOOKS[Hooks::ADD_CSS]['warroom'] = ['warroom.css'];
        $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['warroom'] = ['warroom.js'];

        // Render active Self-Service incident banners on page display.
        $PLUGIN_HOOKS[Hooks::DISPLAY_CENTRAL]['warroom'] = 'plugin_warroom_display_banner';
    } catch (\Throwable $e) {
        error_log('[glpi-warroom] plugin_init_warroom failed open: ' . $e->getMessage());
    }
}

/**
 * Render active major incident banners for the currently logged-in user's active GLPI entities.
 */
function plugin_warroom_display_banner(): void
{
    try {
        if (!class_exists('Session')) {
            return;
        }
        $userId = (int) \Session::getLoginUserID();
        if ($userId <= 0) {
            return;
        }

        $activeEntities = plugin_warroom_active_entities();
        $ancestorEntities = plugin_warroom_ancestor_entities($activeEntities);

        $banner = new Banner(new DbStorage());
        $items = $banner->buildForUser($userId, $activeEntities, $ancestorEntities);
        if ($items === []) {
            return;
        }

        $csrf = (!defined('GLPI_VERSION') || version_compare((string) GLPI_VERSION, '12.0.0', '<'))
            && method_exists('Session', 'getNewCSRFToken')
            ? (string) \Session::getNewCSRFToken()
            : '';
        echo $banner->renderHtml(
            $items,
            '/plugins/warroom/ajax/impacted.php',
            '/plugins/warroom/front/status.php',
            $csrf,
        );
    } catch (\Throwable $e) {
        error_log('[glpi-warroom] banner render failed open: ' . $e->getMessage());
    }
}

/**
 * Resolve active GLPI entity IDs from the current session.
 *
 * @return list<int>
 */
function plugin_warroom_active_entities(): array
{
    if (isset($_SESSION['glpiactiveentities']) && is_array($_SESSION['glpiactiveentities'])) {
        return array_values(array_map('intval', $_SESSION['glpiactiveentities']));
    }
    if (class_exists('Session') && method_exists('Session', 'getActiveEntity')) {
        return [(int) \Session::getActiveEntity()];
    }
    return [0];
}

/**
 * Resolve ancestor GLPI entity IDs for recursive visibility checks.
 *
 * @param list<int> $activeEntities
 * @return list<int>
 */
function plugin_warroom_ancestor_entities(array $activeEntities): array
{
    if (!function_exists('getAncestorsOf')) {
        return [];
    }
    $ancestors = [];
    foreach ($activeEntities as $entityId) {
        $found = getAncestorsOf('glpi_entities', $entityId);
        if (is_array($found)) {
            foreach ($found as $ancestorId) {
                $ancestors[] = (int) $ancestorId;
            }
        }
    }
    return array_values(array_unique($ancestors));
}
