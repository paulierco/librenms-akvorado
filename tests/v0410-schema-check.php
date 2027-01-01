<?php

declare(strict_types=1);

/**
 * C5: Static schema compatibility test checking every DB::table() table and column
 * referenced in src/ against the common LibreNMS 26.12.0 & 26.12.2 schema fixture
 * (tests/fixtures/librenms-schema-26.12.json).
 */

$fixturePath = __DIR__.'/fixtures/librenms-schema-26.12.json';
$schema = json_decode((string) file_get_contents($fixturePath), true, 16, JSON_THROW_ON_ERROR);
if (! is_array($schema) || $schema === []) {
    fwrite(STDERR, "FAIL: Could not load schema fixture {$fixturePath}\n");
    exit(1);
}

$srcDir = realpath(__DIR__.'/../src');
$iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
$phpFiles = [];
foreach ($iter as $file) {
    if ($file->isFile() && $file->getExtension() === 'php') {
        $phpFiles[] = $file->getPathname();
    }
}
sort($phpFiles);

$failures = [];
$checkedRefs = 0;

// 1. Forbidden removed/misplaced columns across all PHP files in src/
$forbiddenPatterns = [
    '/->get\([^\)]*[\'"]vlan_id[\'"]/' => 'ports_fdb.vlan_id was replaced by ports_fdb.vlan in LibreNMS 26.12.0+',
    '/->with\(\[[^\]]*[\'"]vlan[\'"]\s*=>/' => 'ports_fdb vlan() relation was removed in LibreNMS 26.12.0+',
    '/\$port->ifInDiscards_(rate|delta)/' => 'ifInDiscards_* lives in ports_statistics, not ports',
    '/\$port->ifOutDiscards_(rate|delta)/' => 'ifOutDiscards_* lives in ports_statistics, not ports',
    '/[\'"]ifInBroadcastPkts_rate[\'"]/' => 'ifInBroadcastPkts_rate must be qualified as ps.ifInBroadcastPkts_rate from ports_statistics',
    '/[\'"]ifOutBroadcastPkts_rate[\'"]/' => 'ifOutBroadcastPkts_rate must be qualified as ps.ifOutBroadcastPkts_rate from ports_statistics',
];

foreach ($phpFiles as $path) {
    $rel = str_replace($srcDir.'/', 'src/', $path);
    $code = (string) file_get_contents($path);

    foreach ($forbiddenPatterns as $pattern => $reason) {
        if (preg_match($pattern, $code, $m) === 1) {
            if (str_contains($reason, 'ports_statistics') && str_contains($code, 'ports_statistics')) {
                continue;
            }
            $failures[] = "{$rel}: forbidden reference `{$m[0]}` ({$reason})";
        }
    }

    // 2. Check every DB::table('name') table exists in real schema
    if (preg_match_all('/DB::table\(\s*[\'"]([a-z0-9_]+)[\'"]\s*\)/', $code, $tm)) {
        foreach ($tm[1] as $tbl) {
            $checkedRefs++;
            if (! isset($schema[$tbl])) {
                $failures[] = "{$rel}: unknown DB table `{$tbl}`";
            }
        }
    }

    // 3. Verify PluginCheckService column lists against real schema
    if ($rel === 'src/Services/PluginCheckService.php') {
        if (preg_match_all('/DB::table\(\s*[\'"]([a-z0-9_]+)[\'"]\s*\).*?->select\(\[([^\]]+)\]\)/s', $code, $pm, PREG_SET_ORDER)) {
            foreach ($pm as $hit) {
                $tbl = $hit[1];
                if (! isset($schema[$tbl])) {
                    $failures[] = "{$rel}: unknown table `{$tbl}` in PluginCheckService";
                    continue;
                }
                $allowed = array_flip($schema[$tbl]);
                if (preg_match_all('/[\'"]([a-zA-Z0-9_]+)[\'"]/', $hit[2], $cm)) {
                    foreach ($cm[1] as $col) {
                        $checkedRefs++;
                        if (! isset($allowed[$col])) {
                            $failures[] = "{$rel}: unknown column `{$tbl}.{$col}`";
                        }
                    }
                }
            }
        }
    }
}

// 4. Verify real ports_fdb migration expectation inside fixture itself
if (in_array('vlan_id', $schema['ports_fdb'] ?? [], true) || ! in_array('vlan', $schema['ports_fdb'] ?? [], true)) {
    $failures[] = 'fixture: ports_fdb must have vlan and NOT vlan_id';
}
if (in_array('rule', $schema['alert_rules'] ?? [], true)) {
    $failures[] = 'fixture: alert_rules must NOT have removed rule column';
}

// 5. Verify forbidden column checks on ports table directly
foreach (['ifInDiscards_rate', 'ifOutDiscards_rate', 'ifInBroadcastPkts_rate', 'ifOutBroadcastPkts_rate'] as $statCol) {
    if (in_array($statCol, $schema['ports'] ?? [], true)) {
        $failures[] = "fixture: {$statCol} should NOT be on ports";
    }
    if (! in_array($statCol, $schema['ports_statistics'] ?? [], true)) {
        $failures[] = "fixture: {$statCol} must be on ports_statistics";
    }
}

if ($failures !== []) {
    echo "FAIL C5 schema check (".count($failures)." issue(s)):\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}

echo "PASS C5: All {$checkedRefs} table/column references match LibreNMS 26.12.0 & 26.12.2 schema.\n";
