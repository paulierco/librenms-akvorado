@php
    $akvActive = $active ?? '';
    $akvShowOt = class_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings::class)
        ? \LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings::isOtSecurityEnabled()
        : (bool) config('akvorado-flow.ot_security_enabled', false);
    $akvShowFw = class_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings::class)
        ? \LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings::isFirewallReadinessEnabled()
        : (bool) config('akvorado-flow.firewall_readiness_enabled', false);
    $akvNavItems = [
        ['key' => 'overview', 'route' => 'akvorado.overview', 'icon' => 'fa-globe', 'label' => 'Site Overview'],
        ['key' => 'global', 'route' => 'akvorado.global', 'icon' => 'fa-area-chart', 'label' => 'Top Talkers'],
        ['key' => 'investigator', 'route' => 'akvorado.investigator', 'icon' => 'fa-search', 'label' => 'IP Investigator'],
        ['key' => 'path', 'route' => 'akvorado.path', 'icon' => 'fa-random', 'label' => 'Path Investigator'],
        ['key' => 'dependencies', 'route' => 'akvorado.dependencies', 'icon' => 'fa-sitemap', 'label' => 'Dependencies'],
        ['key' => 'health', 'route' => 'akvorado.health', 'icon' => 'fa-heartbeat', 'label' => 'Exporter Health'],
        ['key' => 'exporters', 'route' => 'akvorado.exporters', 'icon' => 'fa-list-alt', 'label' => 'Exporters'],
    ];
    if ($akvShowOt) {
        $akvNavItems[] = ['key' => 'ot', 'route' => 'akvorado.ot', 'icon' => 'fa-shield', 'label' => 'OT Security', 'experimental' => true];
    }
    if ($akvShowFw) {
        $akvNavItems[] = ['key' => 'firewall', 'route' => 'akvorado.firewall', 'icon' => 'fa-lock', 'label' => 'Firewall Readiness', 'experimental' => true];
    }
    $akvCanAdmin = false;
    try {
        $akvCanAdmin = \Illuminate\Support\Facades\Gate::allows('plugin.admin');
    } catch (\Throwable) {
        $akvCanAdmin = false;
    }
@endphp
@include('akvorado-flow::partials.shared-style')
<nav class="akv-subnav akv-fw-noprint" aria-label="Akvorado sections">
    @foreach($akvNavItems as $item)
        <a href="{{ route($item['route']) }}" class="akv-subnav-link {{ $akvActive === $item['key'] ? 'is-active' : '' }}">
            <i class="fa {{ $item['icon'] }}" aria-hidden="true"></i>
            <span>{{ $item['label'] }}</span>
            @if(!empty($item['experimental']))
                <span class="akv-subnav-exp" title="Experimental heuristic based on sampled, top-N bounded flows">Exp</span>
            @endif
        </a>
    @endforeach
    @if($akvCanAdmin)
        <a href="{{ route('akvorado.double-counting') }}" class="akv-subnav-link {{ $akvActive === 'double-counting' ? 'is-active' : '' }}" style="margin-left:auto">
            <i class="fa fa-balance-scale" aria-hidden="true"></i>
            <span>Double Counting</span>
        </a>
        <a href="{{ route('plugin.settings', ['plugin' => 'akvorado-flow']) }}" class="akv-subnav-link {{ $akvActive === 'settings' ? 'is-active' : '' }}">
            <i class="fa fa-cog" aria-hidden="true"></i>
            <span>Settings</span>
        </a>
    @endif
</nav>
