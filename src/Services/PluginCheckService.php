<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Administrator-only database compatibility check for Flow diagnostics > Plugin check (C2).
 *
 * Runs every database lookup the plugin relies on once (read-only LIMIT 1) and reports
 * whether it works with the installed LibreNMS version, without exposing any row data.
 */
if (! class_exists(OptionalDbLookup::class, false) && is_file(__DIR__.'/OptionalDbLookup.php')) {
    require_once __DIR__.'/OptionalDbLookup.php';
}

final class PluginCheckService
{
    /**
     * @return array{checks:list<array{name:string,table:string,ok:bool,status:string,detail:string}>,ok_count:int,fail_count:int,checked_at:string}
     */
    public function run(): array
    {
        $definitions = [
            ['name' => 'Devices', 'table' => 'devices', 'fn' => static fn () => DB::table('devices')->select(['device_id', 'hostname', 'display', 'sysName', 'ip', 'os', 'type', 'status', 'disabled', 'location_id'])->limit(1)->get()],
            ['name' => 'Ports', 'table' => 'ports', 'fn' => static fn () => DB::table('ports')->select(['port_id', 'device_id', 'ifIndex', 'ifName', 'ifDescr', 'ifAlias', 'ifType', 'ifSpeed', 'ifOperStatus', 'ifAdminStatus', 'ifInOctets_rate', 'ifOutOctets_rate', 'ifInErrors_rate', 'ifOutErrors_rate', 'deleted'])->limit(1)->get()],
            ['name' => 'Port counters (drops & broadcast)', 'table' => 'ports_statistics', 'fn' => static fn () => DB::table('ports_statistics')->select(['port_id', 'ifInDiscards', 'ifInDiscards_rate', 'ifInDiscards_delta', 'ifOutDiscards', 'ifOutDiscards_rate', 'ifOutDiscards_delta', 'ifInBroadcastPkts_rate', 'ifOutBroadcastPkts_rate', 'ifInMulticastPkts_rate', 'ifOutMulticastPkts_rate'])->limit(1)->get()],
            ['name' => 'Link-aggregation membership', 'table' => 'ports_stack', 'fn' => static fn () => DB::table('ports_stack')->select(['device_id', 'low_port_id', 'low_ifIndex', 'high_port_id', 'high_ifIndex', 'ifStackStatus'])->limit(1)->get()],
            ['name' => 'MAC table (with VLAN number)', 'table' => 'ports_fdb', 'fn' => static fn () => DB::table('ports_fdb')->select(['port_id', 'device_id', 'mac_address', 'vlan', 'updated_at'])->limit(1)->get()],
            ['name' => 'IPv4 ARP table', 'table' => 'ipv4_mac', 'fn' => static fn () => DB::table('ipv4_mac')->select(['port_id', 'device_id', 'mac_address', 'ipv4_address', 'context_name'])->limit(1)->get()],
            ['name' => 'IPv6 neighbour table (optional)', 'table' => 'ipv6_nd', 'fn' => static fn () => Schema::hasTable('ipv6_nd') ? DB::table('ipv6_nd')->select(['port_id', 'device_id', 'mac_address', 'ipv6_address'])->limit(1)->get() : 'missing_optional'],
            ['name' => 'LLDP / CDP links', 'table' => 'links', 'fn' => static fn () => DB::table('links')->select(['local_port_id', 'local_device_id', 'remote_device_id', 'remote_hostname', 'remote_port', 'remote_platform', 'protocol', 'active'])->limit(1)->get()],
            ['name' => 'Optical power sensors', 'table' => 'sensors', 'fn' => static fn () => DB::table('sensors')->select(['device_id', 'sensor_class', 'sensor_descr', 'sensor_current', 'sensor_limit_low', 'sensor_limit_low_warn', 'sensor_limit', 'entPhysicalIndex', 'entPhysicalIndex_measured'])->limit(1)->get()],
            ['name' => 'NAC sessions (optional)', 'table' => 'ports_nac', 'fn' => static fn () => Schema::hasTable('ports_nac') ? DB::table('ports_nac')->select(['device_id', 'port_id', 'mac_address', 'authc_status', 'authz_status', 'method', 'username', 'domain', 'vlan'])->limit(1)->get() : 'missing_optional'],
            ['name' => 'Alert history', 'table' => 'alert_log', 'fn' => static fn () => DB::table('alert_log')->select(['device_id', 'rule_id', 'state', 'time_logged'])->limit(1)->get()],
            ['name' => 'Alert rules', 'table' => 'alert_rules', 'fn' => static fn () => DB::table('alert_rules')->select(['id', 'name'])->limit(1)->get()],
            ['name' => 'Event log', 'table' => 'eventlog', 'fn' => static fn () => DB::table('eventlog')->select(['device_id', 'datetime', 'type', 'message'])->limit(1)->get()],
            ['name' => 'Device attributes (auto-check state)', 'table' => 'devices_attribs', 'fn' => static fn () => DB::table('devices_attribs')->select(['attrib_id', 'device_id', 'attrib_type', 'attrib_value'])->limit(1)->get()],
            ['name' => 'Locations', 'table' => 'locations', 'fn' => static fn () => DB::table('locations')->select(['id', 'location'])->limit(1)->get()],
            ['name' => 'Plugin settings', 'table' => 'plugins', 'fn' => static fn () => DB::table('plugins')->select(['plugin_name', 'plugin_active', 'version', 'settings'])->where('plugin_name', 'akvorado-flow')->limit(1)->get()],
        ];

        $checks = [];
        $okCount = 0;
        $failCount = 0;
        foreach ($definitions as $def) {
            $res = OptionalDbLookup::run('plugin_check.'.$def['table'], $def['fn']);
            if ($res['ok']) {
                $okCount++;
                $detail = $res['data'] === 'missing_optional'
                    ? 'Table not present in this LibreNMS version (optional).'
                    : 'Query succeeded.';
                $checks[] = [
                    'name' => $def['name'],
                    'table' => $def['table'],
                    'ok' => true,
                    'status' => $res['data'] === 'missing_optional' ? 'Optional' : 'Working',
                    'detail' => $detail,
                ];
            } else {
                $failCount++;
                $checks[] = [
                    'name' => $def['name'],
                    'table' => $def['table'],
                    'ok' => false,
                    'status' => 'Not available',
                    'detail' => (string) ($res['error'] ?? 'Query failed'),
                ];
            }
        }

        return [
            'checks' => $checks,
            'ok_count' => $okCount,
            'fail_count' => $failCount,
            'checked_at' => gmdate('Y-m-d H:i:s').' UTC',
        ];
    }
}
