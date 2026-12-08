<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/IpEnricher.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;

function assertOk(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. Duplicate IP disambiguation: single candidate resolves directly.
$single = IpEnricher::disambiguateCandidates([
    ['type' => 'device', 'device_id' => 10, 'name' => 'PLC-GER-01', 'ifName' => 'eth0', 'port_id' => 101, 'location_id' => 1],
], 1);
assertOk($single['type'] === 'device' && $single['device_id'] === 10 && ! array_key_exists('location_id', $single),
    'single IP candidate resolves cleanly to device');

// 2. Duplicate IP across sites: unique match in preferred location wins.
$multiSite = [
    ['type' => 'device', 'device_id' => 10, 'name' => 'PLC-GER-01', 'ifName' => 'eth0', 'port_id' => 101, 'location_id' => 1],
    ['type' => 'device', 'device_id' => 20, 'name' => 'PLC-RO-01', 'ifName' => 'eth0', 'port_id' => 201, 'location_id' => 2],
    ['type' => 'device', 'device_id' => 30, 'name' => 'PLC-MEX-01', 'ifName' => 'eth0', 'port_id' => 301, 'location_id' => 3],
];
$roPicked = IpEnricher::disambiguateCandidates($multiSite, 2);
assertOk($roPicked['type'] === 'device' && $roPicked['device_id'] === 20 && $roPicked['name'] === 'PLC-RO-01',
    'duplicate IP disambiguates uniquely by preferred site location_id');

// 3. Duplicate IP with no location context (e.g. Global Top Talkers) -> ambiguous badge.
$ambigGlobal = IpEnricher::disambiguateCandidates($multiSite, null);
assertOk($ambigGlobal['type'] === 'ambiguous' && $ambigGlobal['device_id'] === null
    && $ambigGlobal['match_count'] === 3 && count($ambigGlobal['matches'] ?? []) === 3,
    'duplicate IP without location context returns ambiguous badge instead of arbitrary device');

// 4. Multiple devices in the SAME site sharing an IP -> still ambiguous.
$sameSiteDup = [
    ['type' => 'device', 'device_id' => 20, 'name' => 'PLC-RO-01', 'ifName' => 'eth0', 'port_id' => 201, 'location_id' => 2],
    ['type' => 'device', 'device_id' => 21, 'name' => 'PLC-RO-02', 'ifName' => 'eth0', 'port_id' => 202, 'location_id' => 2],
];
$ambigSameSite = IpEnricher::disambiguateCandidates($sameSiteDup, 2);
assertOk($ambigSameSite['type'] === 'ambiguous' && $ambigSameSite['match_count'] === 2,
    'multiple devices in the same site still report ambiguous');

// 5. DNS PTR wire query encoding for IPv4 & IPv6.
$q4 = IpEnricher::buildPtrQuery('192.0.2.10', 0x1234);
assertOk($q4 !== null && str_contains($q4, "\x0210\x012\x010\x03192\x07in-addr\x04arpa\x00"),
    'buildPtrQuery encodes IPv4 in-addr.arpa PTR question');

$q6 = IpEnricher::buildPtrQuery('2001:db8::1', 0x5678);
assertOk($q6 !== null && str_contains($q6, "\x03ip6\x04arpa\x00") && str_contains($q6, "\x011\x010\x010\x010"),
    'buildPtrQuery encodes IPv6 ip6.arpa PTR question');

// 6. DNS PTR wire response parsing (including compression pointer & TXID check).
$question = substr($q4, 12);
$rdata = "\x04host\x07example\x03net\x00";
// Answer: pointer to question name (0xC00C), TYPE=PTR(12), CLASS=IN(1), TTL=300, RDLENGTH, RDATA
$answer = "\xC0\x0C".pack('nnNn', 12, 1, 300, strlen($rdata)).$rdata;
$resp = pack('nnnnnn', 0x1234, 0x8180, 1, 1, 0, 0).$question.$answer;
assertOk(IpEnricher::parsePtrResponse($resp, 0x1234) === 'host.example.net',
    'parsePtrResponse extracts PTR hostname from RFC 1035 response');
assertOk(IpEnricher::parsePtrResponse($resp, 0x9999) === null,
    'parsePtrResponse rejects mismatched transaction ID');

// 7. Real bounded UDP timeout check (unreachable TEST-NET-1 or local closed port returns quickly).
$t0 = microtime(true);
$res = IpEnricher::udpPtrLookup('192.0.2.10', 0.08, []);
$elapsed = microtime(true) - $t0;
assertOk($res === false && $elapsed < 0.2,
    'udpPtrLookup returns false immediately when no nameservers exist');

// 8. Structural checks for expired saved-view guard & ip-badge partial.
$akvView = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/akvorado.blade.php');
$akvTab = (string) file_get_contents(__DIR__.'/../src/Tabs/AkvoradoTab.php');
$savedView = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/investigation-views.blade.php');
$badgeView = (string) file_get_contents(__DIR__.'/../resources/views/hooks/ip-badge.blade.php');
assertOk(str_contains($akvView, 'Historical investigation expired') && str_contains($akvView, 'Data unavailable')
    && str_contains($akvView, 'Start new investigation') && str_contains($akvTab, "'exporterReady' => false"),
    'expired saved fixed window halts without loading rolling traffic and shows explicit expired state');
assertOk(str_contains($savedView, 'expired_view') && str_contains($savedView, 'expired_start'),
    'investigation-views links pass expired window context for expired-state display');
assertOk(str_contains($badgeView, "=== 'ambiguous'") && str_contains($badgeView, 'Multiple LibreNMS devices share this IP'),
    'ip-badge partial renders ambiguous IP badge with matching devices tooltip');

echo "All v0.12.2 hardening tests passed.\n";
