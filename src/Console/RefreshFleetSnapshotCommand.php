<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\FleetSnapshot;

/**
 * Scheduled command refreshing the shared Akvorado fleet snapshot every 5 minutes.
 */
final class RefreshFleetSnapshotCommand extends Command
{
    protected $signature = 'akvorado:refresh-fleet
        {--max-seconds=50 : Maximum time budget in seconds for this refresh run}';

    protected $description = 'Refresh the shared Akvorado fleet snapshot (rate, leaving rate, fps, last flow time per switch)';

    public function handle(FleetSnapshot $snapshot): int
    {
        if (! AkvoradoFlowServiceProvider::isEnabled()) {
            $this->line('Skipped: Akvorado Flow plugin is disabled.');

            return 0;
        }
        if ((string) config('akvorado-flow.url', '') === '') {
            $this->line('Skipped: Akvorado Console URL is not configured.');

            return 0;
        }

        $maxSeconds = max(5, min(300, (int) $this->option('max-seconds')));
        $res = $snapshot->refresh(null, $maxSeconds);

        if (! $res['acquired']) {
            $this->line('Skipped: another fleet snapshot refresh is already running.');

            return 0;
        }

        $snap = $res['snapshot'] ?? [];
        $this->line(sprintf(
            'Fleet snapshot refreshed: %d sending, %d no flows, %d not checked (%d total, %d queries).',
            (int) ($snap['sending_count'] ?? 0),
            (int) ($snap['no_flows_count'] ?? 0),
            (int) ($snap['not_checked_count'] ?? 0),
            (int) ($snap['total_switches'] ?? 0),
            (int) ($snap['query_count'] ?? 0)
        ));

        return 0;
    }
}
