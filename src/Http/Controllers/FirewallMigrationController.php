<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Contracts\View\View;
use InvalidArgumentException;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\FirewallMigrationService;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;

final class FirewallMigrationController
{
    public function index(Request $request, FirewallMigrationService $service): View
    {
        abort_unless(AkvoradoFlowServiceProvider::isEnabled(), 404);
        abort_if((string) config('akvorado-flow.url', '') === '', 404);
        abort_unless(PluginSettings::isFirewallReadinessEnabled(), 404);

        $viewer = $request->user();
        $rawSources = is_string($request->query('sources')) ? trim($request->query('sources')) : '';
        $rawDestinations = is_string($request->query('destinations')) ? trim($request->query('destinations')) : '';
        $days = is_scalar($request->query('days')) ? (int) $request->query('days') : 7;
        $groupBySubnet = in_array((string) $request->query('group_subnet', ''), ['1', 'true', 'on'], true);
        $compareAfter = in_array((string) $request->query('compare_after', ''), ['1', 'true', 'on'], true);
        $locationId = is_scalar($request->query('location')) && (int) $request->query('location') > 0 ? (int) $request->query('location') : null;
        $groupId = is_scalar($request->query('group')) && (int) $request->query('group') > 0 ? (int) $request->query('group') : null;

        $error = null;
        $report = null;
        if ($rawSources !== '') {
            try {
                $report = $service->generate($viewer, $rawSources, $rawDestinations, $days, $groupBySubnet, $locationId, $groupId, $compareAfter);
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return view('akvorado-flow::firewall.index', [
            'rawSources' => $rawSources,
            'rawDestinations' => $rawDestinations,
            'days' => $days,
            'groupBySubnet' => $groupBySubnet,
            'compareAfter' => $compareAfter,
            'locationId' => $locationId,
            'groupId' => $groupId,
            'locations' => DeviceScope::locationOptions($viewer),
            'groups' => DeviceScope::groupOptions($viewer),
            'retentionDays' => max(1, min(365, (int) config('akvorado-flow.retention_days', 8))),
            'error' => $error,
            'report' => $report,
        ]);
    }

    public function csv(Request $request, FirewallMigrationService $service): Response
    {
        abort_unless(AkvoradoFlowServiceProvider::isEnabled(), 404);
        abort_if((string) config('akvorado-flow.url', '') === '', 404);
        abort_unless(PluginSettings::isFirewallReadinessEnabled(), 404);

        $viewer = $request->user();
        $rawSources = is_string($request->query('sources')) ? trim($request->query('sources')) : '';
        $rawDestinations = is_string($request->query('destinations')) ? trim($request->query('destinations')) : '';
        $days = is_scalar($request->query('days')) ? (int) $request->query('days') : 7;
        $groupBySubnet = in_array((string) $request->query('group_subnet', ''), ['1', 'true', 'on'], true);
        $compareAfter = in_array((string) $request->query('compare_after', ''), ['1', 'true', 'on'], true);
        $locationId = is_scalar($request->query('location')) && (int) $request->query('location') > 0 ? (int) $request->query('location') : null;
        $groupId = is_scalar($request->query('group')) && (int) $request->query('group') > 0 ? (int) $request->query('group') : null;

        try {
            $report = $service->generate($viewer, $rawSources, $rawDestinations, $days, $groupBySubnet, $locationId, $groupId, $compareAfter);
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
        abort_if(empty($report['ok']), 502, (string) ($report['message'] ?? 'Report unavailable.'));

        $filename = 'firewall-migration-readiness-'.gmdate('Ymd-His').'.csv';

        return response(FirewallMigrationService::toCsv($report), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
