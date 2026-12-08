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

        $exitCode = (int) ($health['overallSeverity'] ?? 0);

        if ($this->option('json')) {
            $this->line((string) json_encode($health, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $exitCode;
        }

        $counts = $health['counts'];
        $stateLabel = match ($exitCode) {
            2 => 'CRITICAL',
            1 => 'WARNING',
            default => 'OK',
        };

        $summary = sprintf(
            '%s - %.1f%% healthy (%d healthy, %d delayed/degraded, %d no flows, %d idle, %d down; collector %s)',
            $stateLabel,
            (float) $health['healthyPct'],
            $counts['healthy'],
            $counts['delayed'],
            $counts['no_flows'],
            $counts['idle'],
            $counts['device_down'],
            $health['collectorReachable'] ? ('lag '.($health['collectorLagSeconds'] ?? 0).'s') : 'UNREACHABLE'
        );

        if ($this->option('nagios')) {
            $perf = sprintf(
                'healthy_pct=%.1f%%;90;80;0;100 healthy=%d delayed=%d no_flows=%d collector_lag=%ds',
                (float) $health['healthyPct'],
                $counts['healthy'],
                $counts['delayed'],
                $counts['no_flows'],
                (int) ($health['collectorLagSeconds'] ?? 0)
            );
            $this->line($summary.' | '.$perf);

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
