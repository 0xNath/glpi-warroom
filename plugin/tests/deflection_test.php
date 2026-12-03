<?php

/**
 * Unit tests for Self-Service Incident Banner, entity scoping, HTML escaping,
 * "I'm impacted" deduplication & deflection counter, and glpi-realtime broadcast.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GlpiPlugin\Warroom\Banner;
use GlpiPlugin\Warroom\Incident;
use GlpiPlugin\Warroom\InMemoryStorage;
use GlpiPlugin\Warroom\RealtimeBridge;
use GlpiPlugin\Warroom\Service;

$storage = new InMemoryStorage();
$services = new Service($storage);
$incidents = new Incident($storage);

$publishedEvents = [];
$bridge = new RealtimeBridge(static function (string $channel, string $payload) use (&$publishedEvents): bool {
    $publishedEvents[] = ['channel' => $channel, 'payload' => json_decode($payload, true)];
    return true;
});
$banner = new Banner($storage, $bridge);

$mailSvc = $services->create('Corporate Mail', 10, true, Service::STATUS_OPERATIONAL);
$hrSvc = $services->create('HR Portal', 20, false, Service::STATUS_OPERATIONAL);

// Active incident in entity 10 (recursive) with XSS-like chars in title to test escaping
$inc1 = $incidents->create(
    title: 'Mail Outage <script>alert(1)</script>',
    summary: 'SMTP relay down',
    severity: Incident::SEVERITY_SEV1,
    entitiesId: 10,
    isRecursive: true,
    serviceIds: [(int) $mailSvc['id']],
    startedAt: '2026-12-03 12:00:00',
);
$inc1Id = (int) $inc1['id'];

// Active incident in sibling entity 20 (should NOT show for entity 11 user)
$inc2 = $incidents->create(
    title: 'HR Portal Slow',
    summary: 'High latency',
    severity: Incident::SEVERITY_SEV3,
    entitiesId: 20,
    isRecursive: false,
    serviceIds: [(int) $hrSvc['id']],
    startedAt: '2026-12-03 12:05:00',
);

// 1. Entity scoping for Self-Service banner (user 101 in child entity 11, ancestors [0, 10])
$bannersFor101 = $banner->buildForUser(101, [11], [0, 10]);
check(count($bannersFor101) === 1, 'entity 11 user sees only recursive entity 10 incident');
check($bannersFor101[0]['incident_id'] === $inc1Id, 'correct incident returned');
check($bannersFor101[0]['services'] === ['Corporate Mail'], 'affected service name resolved');
check($bannersFor101[0]['user_impacted'] === false, 'user 101 not yet marked impacted');

// 2. HTML escaping and button rendering
$html = $banner->renderHtml($bannersFor101, '/plugins/warroom/ajax/impacted.php', '/plugins/warroom/front/status.php', 'tok_123');
check(!str_contains($html, '<script>'), 'XSS script tag escaped in banner HTML');
check(str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'escaped title present');
check(str_contains($html, "I&#039;m impacted"), '1-click "I\'m impacted" button rendered');
check(str_contains($html, 'data-csrf="tok_123"'), 'CSRF token attribute rendered');

// 3. "I'm impacted" deduplication & deflection counter
$r1 = $incidents->markImpacted($inc1Id, 101, 'Cannot send invoices', '2026-12-03 12:10:00');
check($r1['already_impacted'] === false, 'first click by user 101 recorded');
check($r1['impact_count'] === 1, 'impact_count is 1');
check($r1['deflected_tickets_count'] === 1, 'deflected_tickets_count is 1');

// Second click by the SAME user 101 must be deduplicated
$r2 = $incidents->markImpacted($inc1Id, 101, 'Clicking again', '2026-12-03 12:11:00');
check($r2['already_impacted'] === true, 'duplicate click by user 101 detected');
check($r2['impact_count'] === 1, 'impact_count not inflated by duplicate click');
check($r2['deflected_tickets_count'] === 1, 'deflected_tickets_count not inflated by duplicate click');

// Second distinct user 102 clicks "I'm impacted"
$r3 = $incidents->markImpacted($inc1Id, 102, null, '2026-12-03 12:12:00');
check($r3['already_impacted'] === false, 'user 102 recorded');
check($r3['impact_count'] === 2, 'impact_count incremented to 2');
check($r3['deflected_tickets_count'] === 2, 'deflected_tickets_count incremented to 2');

// Banner now reflects user_impacted=true for user 101
$bannersAfter = $banner->buildForUser(101, [11], [0, 10]);
check($bannersAfter[0]['user_impacted'] === true, 'user 101 shown as subscribed');
check($bannersAfter[0]['impact_count'] === 2, 'banner reflects updated impact_count');
$htmlAfter = $banner->renderHtml($bannersAfter);
check(str_contains($htmlAfter, 'Subscribed to updates'), 'button label switches to Subscribed to updates');
check(str_contains($htmlAfter, 'disabled aria-pressed="true"'), 'button disabled once subscribed');

// 4. Live broadcast via glpi-realtime bridge
$updatedInc = $incidents->find($inc1Id);
check($updatedInc !== null, 'incident found for broadcast');
$ok = $banner->broadcast(RealtimeBridge::EVENT_IMPACT_UPDATED, $updatedInc);
check($ok === true, 'realtime broadcast succeeded');
check(count($publishedEvents) === 1, 'one event published');
check($publishedEvents[0]['channel'] === 'rt:warroom:banner', 'default rt: channel used');
check($publishedEvents[0]['payload']['event'] === RealtimeBridge::EVENT_IMPACT_UPDATED, 'correct event type');
check($publishedEvents[0]['payload']['data']['impact_count'] === 2, 'broadcast carries updated impact_count');

// 5. Cannot mark impacted on resolved incident
$incidents->transition($inc1Id, Incident::STATUS_RESOLVED, 'Fixed', 10, 'public', '2026-12-03 13:00:00');
checkThrows(
    \DomainException::class,
    static fn () => $incidents->markImpacted($inc1Id, 103),
    'marking impacted on resolved incident is rejected',
);
check($banner->buildForUser(101, [11], [0, 10]) === [], 'resolved incident disappears from active banners');

finishSuite('deflection_test');
