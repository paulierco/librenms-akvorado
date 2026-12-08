<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowQuery.php';
require_once __DIR__.'/../src/Services/TrafficHeatmap.php';
require_once __DIR__.'/../src/Services/PluginSettings.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficHeatmap;

function okRet(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. Default retention behavior remains 8 days lookback / 7 days max span.
$now = 1_765_000_000;
$old60dStart = (string) ($now - 60 * 86400);
$old60dEnd = (string) ($now - 59 * 86400);
try {
    FlowQuery::bounds($old60dStart, $old60dEnd, $now);
    okRet(false, 'default 8-day retention should reject 60-day-old window');
} catch (InvalidArgumentException) {
    okRet(true, 'default 8-day retention rejects 60-day-old window');
}

// 2. With 90-day retention configured, a 60-day-old incident window and 30-day span succeed!
$b90 = FlowQuery::bounds($old60dStart, $old60dEnd, $now, 30, 90);
okRet($b90 !== null && $b90['start']->getTimestamp() === (int) $old60dStart,
    '90-day retention accepts 60-day-old historical incident investigation');

$span30 = FlowQuery::bounds((string) ($now - 30 * 86400), (string) $now, $now, 30, 90);
okRet($span30 !== null, '30-day custom range span accepted when maxRangeDays=30');

// 3. Rejects window older than configured retention even when extended.
try {
    FlowQuery::bounds((string) ($now - 95 * 86400), (string) ($now - 94 * 86400), $now, 30, 90);
    okRet(false, '90-day retention should reject 95-day-old window');
} catch (InvalidArgumentException) {
    okRet(true, '90-day retention rejects 95-day-old window');
}

// 4. TrafficHeatmap unlocks extended lookbacks (60d/90d/180d) when configured.
$hmDefault = TrafficHeatmap::lookbackOptions(28);
okRet(isset($hmDefault[28]) && ! isset($hmDefault[60]), 'default heatmap caps at 28 days');

$hm90 = TrafficHeatmap::lookbackOptions(90);
okRet(isset($hm90[60], $hm90[90]) && ! isset($hm90[180]) && TrafficHeatmap::lookback('90', 90) === 90,
    '90-day heatmap config unlocks 60d and 90d lookback options');

// 5. PluginSettings validates retention_days, max_range_days, and heatmap_max_days.
$saved = PluginSettings::sanitizeInput([
    'retention_days' => '90',
    'max_range_days' => '30',
    'heatmap_max_days' => '90',
]);
okRet($saved['retention_days'] === 90 && $saved['max_range_days'] === 30 && $saved['heatmap_max_days'] === 90,
    'PluginSettings accepts valid retention_days, max_range_days, and heatmap_max_days');

try {
    PluginSettings::sanitizeInput(['retention_days' => '999']);
    okRet(false, 'PluginSettings should reject retention_days > 365');
} catch (InvalidArgumentException) {
    okRet(true, 'PluginSettings rejects retention_days > 365');
}

echo "All v0.22.0 retention-aware time selection tests passed.\n";
