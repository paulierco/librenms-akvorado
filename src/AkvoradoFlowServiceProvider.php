<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow;

use Illuminate\Support\ServiceProvider;
use App\View\Components\Device\PageTabs;
use LibreNMS\Plugins\AkvoradoFlow\Tabs\AkvoradoTab;
use LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\Hooks\PortTabHook;
use LibreNMS\Interfaces\Plugins\Hooks\SettingsHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\AkvoradoFlow\Console\CheckExporterHealthCommand;
use LibreNMS\Plugins\AkvoradoFlow\Console\DetectDoubleCountingCommand;
use LibreNMS\Plugins\AkvoradoFlow\Console\RefreshFleetSnapshotCommand;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoDependenciesMenu;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoFirewallMenu;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoGlobalMenu;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoHealthMenu;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoInventoryMenu;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoInvestigatorMenu;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoOtSecurityMenu;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoOverviewMenu;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoPathMenu;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoSettings;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoSettingsMenu;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\DeviceOverview;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\PortTab;
use LibreNMS\Plugins\AkvoradoFlow\Hooks\PortTabMenu;
use LibreNMS\Plugins\AkvoradoFlow\Mcp\McpAvailability;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;

final class AkvoradoFlowServiceProvider extends ServiceProvider
{
    public const NAME = 'akvorado-flow';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/akvorado-flow.php', self::NAME);

        if (McpAvailability::isInstalled()
            && class_exists(\Laravel\Mcp\Server\McpServiceProvider::class)
            && ! $this->app->bound(\Laravel\Mcp\Server\Registrar::class)
        ) {
            $this->app->register(\Laravel\Mcp\Server\McpServiceProvider::class);
        }
    }

    public function boot(PluginManagerInterface $plugins): void
    {
        // Merge UI-managed plugin settings (from LibreNMS plugins table) over .env defaults
        // before evaluating device_tab / overview_panel / route visibility.
        try {
            if ($plugins->pluginEnabled(self::NAME)) {
                $stored = $plugins->getSettings(self::NAME);
                if (is_array($stored) && $stored !== []) {
                    $base = (array) $this->app['config']->get(self::NAME, []);
                    $this->app['config']->set(self::NAME, PluginSettings::merge($base, $stored));
                }
            }
        } catch (\Throwable) {
            // Ignore DB unavailability during early CLI/install/migration phases; fall back to .env.
        }

        $this->loadViewsFrom(__DIR__.'/../resources/views', self::NAME);

        // LibreNMS DeviceController resolves un-namespaced device.tabs.{slug} views.
        // Add our own view directory without modifying any LibreNMS files.
        $this->app['view']->addLocation(__DIR__.'/../resources/views');

        // Always register the endpoint, even when the tab is disabled or LibreNMS
        // changes its internal tab registry. The endpoint guards visibility itself.
        // This makes a missing route distinguishable from a hidden/unmapped tab.
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        // INTERNAL LibreNMS API: keep registration optional and isolated.
        if (config('akvorado-flow.device_tab', true) && class_exists(PageTabs::class) && $plugins->pluginEnabled(self::NAME)) {
            self::registerDeviceTab();
        }

        // Default: remove the inline Overview panel; preserve an opt-in fallback.
        if (config('akvorado-flow.overview_panel', false)) {
            $plugins->publishHook(self::NAME, DeviceOverviewHook::class, DeviceOverview::class);
        }
        $plugins->publishHook(self::NAME, PortTabHook::class, PortTab::class);

        // Compatibility shim for older LibreNMS builds checking the abstract-class
        // type when deciding if the port Plugins menu should be displayed.
        if (class_exists(\App\Plugins\Hooks\PortTabHook::class)) {
            $plugins->publishHook(self::NAME, \App\Plugins\Hooks\PortTabHook::class, PortTabMenu::class);
        }

        // Top-bar Plugins menu: publish one unified "Akvorado" entry by default (every standalone
        // page renders a shared sub-navigation bar). Legacy 10-item flat menus remain opt-in.
        if (class_exists(\App\Plugins\Hooks\MenuEntryHook::class) && interface_exists(MenuEntryHook::class)) {
            $plugins->publishHook(self::NAME, MenuEntryHook::class, AkvoradoOverviewMenu::class);
            if (config('akvorado-flow.legacy_flat_menus', false)) {
                $plugins->publishHook(self::NAME, MenuEntryHook::class, AkvoradoGlobalMenu::class);
                $plugins->publishHook(self::NAME, MenuEntryHook::class, AkvoradoInvestigatorMenu::class);
                $plugins->publishHook(self::NAME, MenuEntryHook::class, AkvoradoDependenciesMenu::class);
                if (PluginSettings::isFirewallReadinessEnabled()) {
                    $plugins->publishHook(self::NAME, MenuEntryHook::class, AkvoradoFirewallMenu::class);
                }
                $plugins->publishHook(self::NAME, MenuEntryHook::class, AkvoradoPathMenu::class);
                $plugins->publishHook(self::NAME, MenuEntryHook::class, AkvoradoHealthMenu::class);
                if (PluginSettings::isOtSecurityEnabled()) {
                    $plugins->publishHook(self::NAME, MenuEntryHook::class, AkvoradoOtSecurityMenu::class);
                }
                $plugins->publishHook(self::NAME, MenuEntryHook::class, AkvoradoInventoryMenu::class);
                $plugins->publishHook(self::NAME, MenuEntryHook::class, AkvoradoSettingsMenu::class);
            }
        }

        if ($this->app->runningInConsole()) {
            $commands = [];
            if (class_exists(CheckExporterHealthCommand::class)) {
                $commands[] = CheckExporterHealthCommand::class;
            }
            if (class_exists(DetectDoubleCountingCommand::class)) {
                $commands[] = DetectDoubleCountingCommand::class;
            }
            if (class_exists(RefreshFleetSnapshotCommand::class)) {
                $commands[] = RefreshFleetSnapshotCommand::class;
            }
            if ($commands !== []) {
                $this->commands($commands);
            }

            // Hook into LibreNMS's own Laravel scheduler (`artisan schedule:run`) so no extra
            // cron entry is needed. When automatic detection is OFF, the `when()` guard skips
            // execution with zero Akvorado queries.
            if (class_exists(\Illuminate\Console\Scheduling\Schedule::class)) {
                $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, static function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
                    if (class_exists(RefreshFleetSnapshotCommand::class)) {
                        $fleetEvent = $schedule->command('akvorado:refresh-fleet')
                            ->everyFiveMinutes()
                            ->withoutOverlapping(10)
                            ->when(static fn (): bool => self::isEnabled() && (string) config('akvorado-flow.url', '') !== '');

                        if (PluginSettings::cacheSupportsOnOneServer()) {
                            $fleetEvent->onOneServer();
                        }
                    }
                    if (class_exists(DetectDoubleCountingCommand::class)) {
                        $event = $schedule->command('akvorado:detect-double-counting')
                            ->hourlyAt(23)
                            ->withoutOverlapping(60)
                            ->when(static fn (): bool => PluginSettings::isAutoDetectActive());

                        if (PluginSettings::cacheSupportsOnOneServer()) {
                            $event->onOneServer();
                        }
                    }
                });
            }
        }

        // Native LibreNMS Plugin Admin settings page (Overview -> Plugins -> Plugin Admin -> Settings).
        if (class_exists(\App\Plugins\Hooks\SettingsHook::class) && interface_exists(SettingsHook::class)) {
            $plugins->publishHook(self::NAME, SettingsHook::class, AkvoradoSettings::class);
        }
    }
    /**
     * Insert the Akvorado tab immediately before Notes in LibreNMS 26.x.
     * Do not mutate core source files or replace existing tab controllers.
     * Static registry is an INTERNAL API: check compatibility at upgrades.
     */
    public static function registerDeviceTab(): void
    {
        if (! property_exists(PageTabs::class, 'tabsClasses')) {
            return;
        }

        $tabs = PageTabs::$tabsClasses;
        if (isset($tabs['akvorado'])) {
            return;
        }

        $updated = [];
        $inserted = false;
        foreach ($tabs as $slug => $controller) {
            if ($slug === 'notes') {
                $updated['akvorado'] = AkvoradoTab::class;
                $inserted = true;
            }
            $updated[$slug] = $controller;
        }
        if (! $inserted) {
            $updated['akvorado'] = AkvoradoTab::class;
        }
        PageTabs::$tabsClasses = $updated;
    }

    /** Check whether the plugin is enabled in LibreNMS Plugin Manager. */
    public static function isEnabled(?PluginManagerInterface $plugins = null): bool
    {
        if ($plugins !== null) {
            return $plugins->pluginEnabled(self::NAME);
        }
        if (class_exists(\Illuminate\Container\Container::class) && interface_exists(PluginManagerInterface::class)) {
            $container = \Illuminate\Container\Container::getInstance();
            if ($container->bound(PluginManagerInterface::class)) {
                return $container->make(PluginManagerInterface::class)->pluginEnabled(self::NAME);
            }
        }

        return true;
    }

}
