<?php

/**
 * Database schema installation and uninstallation hooks for glpi-warroom.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

use GlpiPlugin\Warroom\DbStorage;

function plugin_warroom_install(): bool
{
    global $DB;

    $charset = method_exists('DBConnection', 'getDefaultCharset') ? \DBConnection::getDefaultCharset() : 'utf8mb4';
    $collation = method_exists('DBConnection', 'getDefaultCollation') ? \DBConnection::getDefaultCollation() : 'utf8mb4_unicode_ci';
    $signKey = method_exists('DBConnection', 'getDefaultPrimaryKeySignOption')
        ? \DBConnection::getDefaultPrimaryKeySignOption()
        : 'unsigned';

    $tables = [
        DbStorage::TABLE_SERVICES => "
            CREATE TABLE IF NOT EXISTS `" . DbStorage::TABLE_SERVICES . "` (
                `id` int {$signKey} NOT NULL AUTO_INCREMENT,
                `name` varchar(255) NOT NULL,
                `description` text,
                `category` varchar(100) NOT NULL DEFAULT 'General',
                `status` varchar(32) NOT NULL DEFAULT 'operational',
                `entities_id` int {$signKey} NOT NULL DEFAULT 0,
                `is_recursive` tinyint(1) NOT NULL DEFAULT 0,
                `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;
        ",
        DbStorage::TABLE_INCIDENTS => "
            CREATE TABLE IF NOT EXISTS `" . DbStorage::TABLE_INCIDENTS . "` (
                `id` int {$signKey} NOT NULL AUTO_INCREMENT,
                `title` varchar(255) NOT NULL,
                `summary` text,
                `root_cause` text,
                `status` varchar(32) NOT NULL DEFAULT 'investigating',
                `severity` varchar(16) NOT NULL DEFAULT 'sev2',
                `entities_id` int {$signKey} NOT NULL DEFAULT 0,
                `is_recursive` tinyint(1) NOT NULL DEFAULT 0,
                `problems_id` int {$signKey} DEFAULT NULL,
                `tickets_id` int {$signKey} DEFAULT NULL,
                `impact_count` int unsigned NOT NULL DEFAULT 0,
                `deflected_tickets_count` int unsigned NOT NULL DEFAULT 0,
                `started_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `resolved_at` timestamp NULL DEFAULT NULL,
                `created_by` int {$signKey} NOT NULL DEFAULT 0,
                `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `status` (`status`),
                KEY `problems_id` (`problems_id`),
                KEY `tickets_id` (`tickets_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;
        ",
        DbStorage::TABLE_INCIDENT_SERVICES => "
            CREATE TABLE IF NOT EXISTS `" . DbStorage::TABLE_INCIDENT_SERVICES . "` (
                `id` int {$signKey} NOT NULL AUTO_INCREMENT,
                `incident_id` int {$signKey} NOT NULL,
                `service_id` int {$signKey} NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `incident_service` (`incident_id`, `service_id`),
                KEY `service_id` (`service_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;
        ",
        DbStorage::TABLE_ROLES => "
            CREATE TABLE IF NOT EXISTS `" . DbStorage::TABLE_ROLES . "` (
                `id` int {$signKey} NOT NULL AUTO_INCREMENT,
                `incident_id` int {$signKey} NOT NULL,
                `role` varchar(32) NOT NULL,
                `users_id` int {$signKey} NOT NULL,
                `assigned_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `incident_role` (`incident_id`, `role`),
                KEY `users_id` (`users_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;
        ",
        DbStorage::TABLE_TIMELINE => "
            CREATE TABLE IF NOT EXISTS `" . DbStorage::TABLE_TIMELINE . "` (
                `id` int {$signKey} NOT NULL AUTO_INCREMENT,
                `incident_id` int {$signKey} NOT NULL,
                `type` varchar(32) NOT NULL DEFAULT 'update',
                `visibility` varchar(16) NOT NULL DEFAULT 'internal',
                `author_id` int {$signKey} NOT NULL DEFAULT 0,
                `message` text NOT NULL,
                `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `incident_created` (`incident_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;
        ",
        DbStorage::TABLE_IMPACTED => "
            CREATE TABLE IF NOT EXISTS `" . DbStorage::TABLE_IMPACTED . "` (
                `id` int {$signKey} NOT NULL AUTO_INCREMENT,
                `incident_id` int {$signKey} NOT NULL,
                `users_id` int {$signKey} NOT NULL,
                `note` varchar(500) DEFAULT NULL,
                `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `incident_user` (`incident_id`, `users_id`),
                KEY `users_id` (`users_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;
        ",
    ];

    foreach ($tables as $name => $sql) {
        if (!$DB->tableExists($name)) {
            $DB->doQuery($sql);
        }
    }

    return true;
}

function plugin_warroom_uninstall(): bool
{
    global $DB;

    $tables = [
        DbStorage::TABLE_IMPACTED,
        DbStorage::TABLE_TIMELINE,
        DbStorage::TABLE_ROLES,
        DbStorage::TABLE_INCIDENT_SERVICES,
        DbStorage::TABLE_INCIDENTS,
        DbStorage::TABLE_SERVICES,
    ];

    foreach ($tables as $name) {
        if ($DB->tableExists($name)) {
            $DB->doQuery("DROP TABLE `{$name}`");
        }
    }

    return true;
}
