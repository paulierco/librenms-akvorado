<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;

/**
 * Artisan & Nagios-compatible health check command for Akvorado collector and exporters.
 *
 * Exit codes:
 *   0 = OK
 *   1 = WARNING (delayed/degraded exporters or collector lag)
 *   2 = CRITICAL (collector unreachable or SNMP-active exporters silent)
 *   3 = UNKNOWN (configuration missing / unexpected error)
 */
final class CheckExporterHealthCommand extends Command
{
    protected $signature = 'akvorado:check-health
        {--nagios : Output single-line Nagios status with perfdata and Nagios exit codes}
        {--json : Output full health report as JSON}
        {--silent-minutes=15 : Minutes without flows before an active exporter is marked critical}
        {--unknown-pct=20 : Unknown ingress interface percentage warning threshold}
        {--location= : Restrict check to a LibreNMS location_id}
        {--group= : Restrict check to a LibreNMS device_group id}';

    protected $description = 'Check Akvorado collector health and exporter flow telemetry (Nagios/LibreNMS Services compatible)';

    public function handle(ExporterHealthService $service): int
    {
        if (! \LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider::isEnabled()) {
            $this->line('UNKNOWN - Akvorado Flow plugin is disabled.');

            return 3;
        }
        if ((string) config('akvorado-flow.url', '') === '') {
            $this->line('UNKNOWN - Akvorado Console URL is not configured.');

            return 3;
        }

        $silentMinutes = max(1, min(60, (int) $this->option('silent-minutes')));
        $unknownPct = max(1.0, min(100.0, (float) $this->option('unknown-pct')));
        $locationId = DeviceScope::parseId($this->option('location'));
        $groupId = DeviceScope::parseId($this->option('group'));

        try {
            $health = $service->evaluate(null, $locationId, $groupId, null, null, $silentMinutes * 60, $unknownPct);
        } catch (\Throwable $e) {
            $this->line('UNKNOWN - Health check error: '.$e->getMessage());

            return 3;
        }

        $exitCode = array_key_exists('checkHealthExitCode', $health)
            ? (int) $health['checkHealthExitCode']
            : (int) ($health['overallSeverity'] ?? 0);

        if ($this->option('json')) {
            $this->line((string) json_encode($health, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $exitCode;
        }

        $counts = $health['counts'];
        $notChecked = (int) ($counts['not_checked'] ?? 0);
        $maintenance = (int) ($counts['maintenance'] ?? 0);
        $alertsOff = (int) ($counts['alerts_off'] ?? 0);
        $stateLabel = match ($exitCode) {
            3 => 'UNKNOWN',
            2 => 'CRITICAL',
            1 => 'WARNING',
            default => 'OK',
        };

        $lagRaw = $health['collectorLagSeconds'] ?? null;
        $lagKnown = is_int($lagRaw) || is_float($lagRaw);
        $lagText = $health['collectorReachable']
            ? ($lagKnown ? ('lag '.(int) $lagRaw.'s') : 'lag unknown')
            : 'UNREACHABLE';

        $summary = sprintf(
            '%s - %.1f%% healthy (%d healthy, %d delayed/degraded, %d no flows, %d not checked, %d in maintenance, %d alerts off, %d idle, %d down; collector %s)',
            $stateLabel,
            (float) $health['healthyPct'],
            (int) ($counts['healthy'] ?? 0),
            (int) ($counts['delayed'] ?? 0),
            (int) ($counts['no_flows'] ?? 0),
            $notChecked,
            $maintenance,
            $alertsOff,
            (int) ($counts['idle'] ?? 0),
            (int) ($counts['device_down'] ?? 0),
            $lagText
        );

        if ($this->option('nagios')) {
            $perfParts = [
                sprintf('healthy_pct=%.1f%%;90;80;0;100', (float) $health['healthyPct']),
                sprintf('healthy=%d', (int) ($counts['healthy'] ?? 0)),
                sprintf('delayed=%d', (int) ($counts['delayed'] ?? 0)),
                sprintf('no_flows=%d', (int) ($counts['no_flows'] ?? 0)),
                sprintf('not_checked=%d', $notChecked),
                sprintf('maintenance=%d', $maintenance),
                sprintf('alerts_off=%d', $alertsOff),
            ];
            if ($lagKnown) {
                $perfParts[] = sprintf('collector_lag=%ds', (int) $lagRaw);
            }
            $this->line($summary.' | '.implode(' ', $perfParts));

            return $exitCode;
        }

        $this->line($summary);
        foreach ($health['rows'] as $row) {
            if ($row['severity'] > 0) {
                $this->line(sprintf(
                    '  [%s] %s (%s) — %s (%s)',
                    strtoupper($row['label']),
                    $row['hostname'],
                    $row['ip'],
                    $row['age_label'],
                    $row['reason']
                ));
            }
        }

        return $exitCode;
    }
}
