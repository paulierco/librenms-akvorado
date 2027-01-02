<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

/**
 * Pure presenter for the Network overview "Needs attention" card (C2).
 *
 * Groups issues by type and site (e.g. one row for 12 silent switches at one site),
 * sorts by severity descending, caps at 5 entries, and says "Everything looks normal"
 * ONLY when the collector is reachable, the snapshot is fresh, and zero switches are unchecked.
 */
final class NetworkAttention
{
    /**
     * @param list<array{severity:int,title:string,detail:string,actionLabel:string,actionUrl:string}> $items
     * @return array{items:list<array{severity:int,title:string,detail:string,actionLabel:string,actionUrl:string}>,allClear:bool,summary:string}
     */
    public static function build(
        array $items,
        bool $collectorReachable,
        bool $snapshotFresh,
        int $uncheckedSwitches,
        int $limit = 5
    ): array {
        usort($items, static fn (array $a, array $b): int => ($b['severity'] <=> $a['severity']) ?: strcmp($a['title'], $b['title']));
        $trimmed = array_slice($items, 0, max(1, $limit));

        if ($trimmed === [] && $collectorReachable && $snapshotFresh && $uncheckedSwitches === 0) {
            return [
                'items' => [],
                'allClear' => true,
                'summary' => 'Everything looks normal',
            ];
        }

        if ($trimmed === []) {
            $reason = ! $collectorReachable
                ? 'Akvorado collector could not be reached.'
                : (! $snapshotFresh
                    ? 'Switch status snapshot is stale.'
                    : sprintf('%d %s not been checked yet.', $uncheckedSwitches, $uncheckedSwitches === 1 ? 'switch has' : 'switches have'));

            return [
                'items' => [],
                'allClear' => false,
                'summary' => $reason,
            ];
        }

        return [
            'items' => $trimmed,
            'allClear' => false,
            'summary' => '',
        ];
    }

    /**
     * Build grouped silent-switch attention items from site rows.
     *
     * @param list<array{name:string,silent?:int,location_id?:?int,healthUrl?:string}> $sites
     * @return list<array{severity:int,title:string,detail:string,actionLabel:string,actionUrl:string}>
     */
    public static function groupSilentBySite(array $sites, string $defaultHealthUrl): array
    {
        $out = [];
        foreach ($sites as $site) {
            $silent = (int) ($site['silent'] ?? 0);
            if ($silent <= 0) {
                continue;
            }
            $name = trim($site['name']) !== '' ? trim($site['name']) : 'Unknown site';
            $out[] = [
                'severity' => 3,
                'title' => $silent === 1
                    ? '1 switch stopped sending flows'
                    : sprintf('%d switches stopped sending flows', $silent),
                'detail' => $name,
                'actionLabel' => 'Show switches',
                'actionUrl' => isset($site['healthUrl']) && $site['healthUrl'] !== '' ? $site['healthUrl'] : $defaultHealthUrl,
            ];
        }

        return $out;
    }
}
