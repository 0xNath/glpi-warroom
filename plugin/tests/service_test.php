<?php

/**
 * Unit tests for Business Services: status validation, aggregation, effective status,
 * and GLPI entity scoping (direct + recursive parent visibility).
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GlpiPlugin\Warroom\Incident;
use GlpiPlugin\Warroom\InMemoryStorage;
use GlpiPlugin\Warroom\Service;

$storage = new InMemoryStorage();
$services = new Service($storage);
$incidents = new Incident($storage);

// 1. Valid & invalid statuses
check(Service::isValidStatus(Service::STATUS_OPERATIONAL), 'operational is valid');
check(Service::isValidStatus(Service::STATUS_MAINTENANCE), 'maintenance is valid');
check(Service::isValidStatus(Service::STATUS_DEGRADED), 'degraded is valid');
check(Service::isValidStatus(Service::STATUS_PARTIAL_OUTAGE), 'partial_outage is valid');
check(Service::isValidStatus(Service::STATUS_MAJOR_OUTAGE), 'major_outage is valid');
check(!Service::isValidStatus('unknown_status'), 'unknown status is rejected');

checkThrows(
    \InvalidArgumentException::class,
    static fn () => $services->create('', 0),
    'empty service name rejected',
);
checkThrows(
    \InvalidArgumentException::class,
    static fn () => $services->create('ERP', 0, false, 'broken'),
    'invalid status rejected on create',
);

// 2. Entity scoping (Root entity 0 recursive, Entity 10 non-recursive, Entity 20 sibling)
$sso = $services->create('Corporate SSO', 0, true, Service::STATUS_OPERATIONAL, 'Global identity provider');
$erp = $services->create('ERP Finance', 10, false, Service::STATUS_DEGRADED, 'Entity 10 ERP');
$mail = $services->create('Regional Mail', 20, false, Service::STATUS_MAJOR_OUTAGE, 'Entity 20 Mail');
$vpn = $services->create('Branch VPN', 10, true, Service::STATUS_MAINTENANCE, 'Entity 10 recursive VPN');

// User in child entity 11 (whose ancestors are [0, 10])
$visibleIn11 = $services->listForEntities([11], [0, 10]);
$namesIn11 = array_column($visibleIn11, 'name');
check($namesIn11 === ['Branch VPN', 'Corporate SSO'], 'entity 11 sees recursive services from ancestors 0 and 10 only');

// User in entity 10 (ancestor [0])
$visibleIn10 = $services->listForEntities([10], [0]);
$namesIn10 = array_column($visibleIn10, 'name');
check($namesIn10 === ['Branch VPN', 'Corporate SSO', 'ERP Finance'], 'entity 10 sees own services + recursive root');

// User in entity 20 (ancestor [0]) must NOT see entity 10 services
$visibleIn20 = $services->listForEntities([20], [0]);
$namesIn20 = array_column($visibleIn20, 'name');
check($namesIn20 === ['Corporate SSO', 'Regional Mail'], 'entity 20 isolated from entity 10 services');

// 3. Status aggregation (worst severity wins)
check(Service::aggregateStatus([]) === Service::STATUS_OPERATIONAL, 'empty service list aggregates to operational');
check(Service::aggregateStatus($visibleIn11) === Service::STATUS_MAINTENANCE, 'operational + maintenance => maintenance');
check(Service::aggregateStatus($visibleIn10) === Service::STATUS_DEGRADED, 'maintenance + degraded => degraded');
check(Service::aggregateStatus($visibleIn20) === Service::STATUS_MAJOR_OUTAGE, 'operational + major_outage => major_outage');

// 4. Effective status elevated by active major incident
$inc = $incidents->create(
    title: 'SSO IdP Outage',
    summary: 'Users cannot log in',
    severity: Incident::SEVERITY_SEV1,
    entitiesId: 0,
    isRecursive: true,
    serviceIds: [(int) $sso['id']],
    startedAt: '2026-12-03 10:00:00',
);

$activeIn10 = $incidents->listActiveForEntities([10], [0]);
$enriched = $services->withEffectiveStatuses($visibleIn10, $activeIn10);
$ssoEnriched = array_values(array_filter($enriched, static fn (array $s): bool => $s['id'] === $sso['id']))[0];
check($ssoEnriched['status'] === Service::STATUS_OPERATIONAL, 'manual status remains operational');
check($ssoEnriched['effective_status'] === Service::STATUS_MAJOR_OUTAGE, 'effective status elevated to major_outage by SEV1 incident');
check(Service::aggregateStatus($enriched) === Service::STATUS_MAJOR_OUTAGE, 'aggregate status reflects effective status');

// Manual updateStatus
$updated = $services->updateStatus((int) $erp['id'], Service::STATUS_PARTIAL_OUTAGE, '2026-12-03 10:15:00');
check($updated['status'] === Service::STATUS_PARTIAL_OUTAGE, 'service manual status updated');

finishSuite('service_test');
