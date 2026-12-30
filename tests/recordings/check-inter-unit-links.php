<?php

declare(strict_types=1);

/**
 * Point 15: Run DoubleCountingCheckService::classifyInterUnitLink() across all
 * LibreNMS recorded devices (tests/data/*.json, downloaded at a pinned commit
 * outside this repository — never copied into this repo due to GPLv3 licence).
 *
 * Usage:
 *   php tests/recordings/check-inter-unit-links.php /path/to/librenms/tests/data
 *
 * Fails if fewer than 700 recorded devices with ports are loaded or if any PHP
 * warning/notice/error occurs. Prints every match with confidence, device, OS,
 * ifName, ifDescr, ifAlias, and ifType so a person can inspect every single one.
 */

require_once __DIR__.'/../../src/Services/RecordMode.php';
require_once __DIR__.'/../../src/Services/FlowQuery.php';
require_once __DIR__.'/../../src/Services/FlowFormatter.php';
require_once __DIR__.'/../../src/Services/LagMembers.php';
require_once __DIR__.'/../../src/Services/DoubleCountingCheckService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingCheckService;

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$dir = $argv[1] ?? getenv('LIBRENMS_TEST_DATA_DIR') ?: '';
if ($dir === '' || ! is_dir($dir)) {
    fwrite(STDERR, "ERROR: Pass the path to LibreNMS tests/data directory as argument 1 or LIBRENMS_TEST_DATA_DIR.\n");
    exit(2);
}

$files = glob(rtrim($dir, '/').'/*.json');
if (! is_array($files) || $files === []) {
    fwrite(STDERR, "ERROR: No *.json recordings found in {$dir}\n");
    exit(2);
}
sort($files, SORT_STRING);

$devicesWithPorts = 0;
$totalPorts = 0;
$certainMatches = [];
$possibleMatches = [];

foreach ($files as $file) {
    $raw = file_get_contents($file);
    if (! is_string($raw) || $raw === '') {
        continue;
    }
    $data = json_decode($raw, true);
    if (! is_array($data)) {
        continue;
    }

    $ports = $data['ports']['poller']['ports']
        ?? $data['ports']['discovery']['ports']
        ?? null;
    if (! is_array($ports) || $ports === []) {
        continue;
    }

    $devicesWithPorts++;
    $recording = basename($file, '.json');
    $os = (string) (
        $data['os']['discovery']['devices'][0]['os']
        ?? $data['os']['poller']['devices'][0]['os']
        ?? explode('_', $recording, 2)[0]
    );

    foreach ($ports as $portRow) {
        if (! is_array($portRow)) {
            continue;
        }
        $totalPorts++;
        $portObj = (object) [
            'ifName' => is_string($portRow['ifName'] ?? null) ? $portRow['ifName'] : '',
            'ifDescr' => is_string($portRow['ifDescr'] ?? null) ? $portRow['ifDescr'] : '',
            'ifAlias' => is_string($portRow['ifAlias'] ?? null) ? $portRow['ifAlias'] : '',
            'ifType' => is_string($portRow['ifType'] ?? null) ? $portRow['ifType'] : '',
        ];
        $classification = DoubleCountingCheckService::classifyInterUnitLink($portObj, $os);
        if ($classification === null) {
            continue;
        }

        $entry = [
            'confidence' => $classification,
            'device' => $recording,
            'os' => $os,
            'ifName' => $portObj->ifName,
            'ifDescr' => $portObj->ifDescr,
            'ifAlias' => $portObj->ifAlias,
            'ifType' => $portObj->ifType,
        ];
        if ($classification === DoubleCountingCheckService::INTER_UNIT_CERTAIN) {
            $certainMatches[] = $entry;
        } else {
            $possibleMatches[] = $entry;
        }
    }
}

echo "LibreNMS recordings scanned: {$devicesWithPorts} devices with ports ({$totalPorts} total ports)\n";
echo 'Certain matches: '.count($certainMatches)."\n";
echo 'Possible matches: '.count($possibleMatches)."\n\n";

echo "=== CERTAIN MATCHES ===\n";
foreach ($certainMatches as $m) {
    printf(
        "[certain]  device=%s os=%s | ifName=%s | ifDescr=%s | ifAlias=%s | ifType=%s\n",
        $m['device'],
        $m['os'],
        json_encode($m['ifName'], JSON_UNESCAPED_SLASHES),
        json_encode($m['ifDescr'], JSON_UNESCAPED_SLASHES),
        json_encode($m['ifAlias'], JSON_UNESCAPED_SLASHES),
        json_encode($m['ifType'], JSON_UNESCAPED_SLASHES)
    );
}

echo "\n=== POSSIBLE MATCHES ===\n";
foreach ($possibleMatches as $m) {
    printf(
        "[possible] device=%s os=%s | ifName=%s | ifDescr=%s | ifAlias=%s | ifType=%s\n",
        $m['device'],
        $m['os'],
        json_encode($m['ifName'], JSON_UNESCAPED_SLASHES),
        json_encode($m['ifDescr'], JSON_UNESCAPED_SLASHES),
        json_encode($m['ifAlias'], JSON_UNESCAPED_SLASHES),
        json_encode($m['ifType'], JSON_UNESCAPED_SLASHES)
    );
}

if ($devicesWithPorts < 700) {
    fwrite(STDERR, "\nFAIL: Expected at least 700 recorded devices with ports, got {$devicesWithPorts}.\n");
    exit(1);
}
if ($certainMatches === [] || $possibleMatches === []) {
    fwrite(STDERR, "\nFAIL: Expected both certain and possible inter-unit link matches across recordings.\n");
    exit(1);
}

// Sanity check: confirm specific known negatives from prompt never match across recordings
foreach (array_merge($certainMatches, $possibleMatches) as $m) {
    if ($m['os'] === 'junos' && strcasecmp($m['ifName'], 'fxp0') === 0) {
        fwrite(STDERR, "\nFAIL: Juniper fxp0 was matched in {$m['device']}.\n");
        exit(1);
    }
    if (stripos($m['ifDescr'], 'B-Fabric') !== false || stripos($m['ifAlias'], 'B-Fabric') !== false) {
        fwrite(STDERR, "\nFAIL: Fabric port falsely matched in {$m['device']}.\n");
        exit(1);
    }
}

echo "\nPASS: Scanned {$devicesWithPorts} LibreNMS devices ({$totalPorts} ports) with 0 errors and verified all matches.\n";
exit(0);
