<?php

/**
 * Optional, fail-open bridge to glpi-realtime's Valkey pub/sub for live Self-Service banners.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Warroom;

final class RealtimeBridge
{
    public const EVENT_INCIDENT_OPENED   = 'warroom:incident_opened';
    public const EVENT_INCIDENT_UPDATED  = 'warroom:incident_updated';
    public const EVENT_INCIDENT_RESOLVED = 'warroom:incident_resolved';
    public const EVENT_IMPACT_UPDATED    = 'warroom:impact_updated';
    public const EVENT_TIMELINE_ENTRY    = 'warroom:timeline_entry';

    /** @var callable(string, string): bool|null */
    private $publisher;

    /** @param callable(string, string): bool|null $publisher Optional test/custom publisher(channel, jsonPayload). */
    public function __construct(?callable $publisher = null)
    {
        $this->publisher = $publisher;
    }

    /**
     * Broadcast a banner event to glpi-realtime Valkey.
     *
     * Never throws: returns true if published, false if glpi-realtime/Valkey is unavailable.
     *
     * @param array<string, mixed> $payload
     */
    public function publish(string $eventType, array $payload): bool
    {
        $envelope = [
            'plugin'    => 'warroom',
            'event'     => $eventType,
            'timestamp' => gmdate('c'),
            'data'      => $payload,
        ];

        $encoded = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return false;
        }

        $channel = $this->resolveChannel();

        if ($this->publisher !== null) {
            try {
                return (bool) ($this->publisher)($channel, $encoded);
            } catch (\Throwable) {
                return false;
            }
        }

        return $this->publishViaValkey($channel, $encoded);
    }

    public function resolveChannel(): string
    {
        $prefix = 'rt:';
        if (class_exists('GlpiPlugin\\Realtime\\Settings') && method_exists('GlpiPlugin\\Realtime\\Settings', 'get')) {
            try {
                $configured = \GlpiPlugin\Realtime\Settings::get('key_prefix');
                if (is_string($configured) && $configured !== '') {
                    $prefix = $configured;
                }
            } catch (\Throwable) {
                // Fail open to default prefix.
            }
        }
        return $prefix . 'warroom:banner';
    }

    private function publishViaValkey(string $channel, string $payload): bool
    {
        if (!extension_loaded('redis') || !class_exists(\Redis::class)) {
            return false;
        }
        if (!class_exists('GlpiPlugin\\Realtime\\Settings') || !method_exists('GlpiPlugin\\Realtime\\Settings', 'get')) {
            return false;
        }

        try {
            $socket = (string) \GlpiPlugin\Realtime\Settings::get('valkey_socket');
            if ($socket === '') {
                return false;
            }

            $redis = new \Redis();
            if (str_starts_with($socket, '/')) {
                $connected = $redis->connect($socket);
            } else {
                $host = $socket;
                $port = 6379;
                if (preg_match('/^\[([^\]]+)\]:(\d+)$/', $socket, $m)) {
                    $host = $m[1];
                    $port = (int) $m[2];
                } elseif (str_contains($socket, ':')) {
                    [$host, $portStr] = explode(':', $socket, 2);
                    $port = (int) $portStr;
                }
                $connected = $redis->connect($host, $port, 1.0);
            }

            if (!$connected) {
                return false;
            }

            $password = (string) \GlpiPlugin\Realtime\Settings::get('valkey_password');
            $username = (string) \GlpiPlugin\Realtime\Settings::get('valkey_username');
            if ($password !== '') {
                $auth = $username !== '' ? [$username, $password] : $password;
                if (!$redis->auth($auth)) {
                    return false;
                }
            }

            $db = (int) \GlpiPlugin\Realtime\Settings::get('valkey_db');
            if ($db > 0) {
                $redis->select($db);
            }

            $redis->publish($channel, $payload);
            $redis->close();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
