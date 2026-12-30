<?php

declare(strict_types=1);

/**
 * Minimal LibreNMS core type stubs so PHPStan can analyse `src/` in standalone CI
 * without cloning the full LibreNMS repository, while still verifying every method
 * name, parameter count, return type, and class namespace inside this plugin.
 */

namespace App\Data\Graphing {
    class DataSeries
    {
        public function __construct(
            mixed $metric = null,
            string $field = '',
            string $description = '',
            string $unit = '',
            float|int $scale = 1
        ) {}
    }
}

namespace App\Graphs\Rrd {
    class RrdSeriesResult
    {
        /** @var list<int> */
        public array $timestamps = [];
        /** @var array<string,array<string,list<float|int|null>>> */
        public array $series = [];
    }

    class RrdSeriesReader
    {
        /** @param array<string,\App\Data\Graphing\DataSeries> $series */
        public function read(array $series, int $from, int $to, int $points = 100): RrdSeriesResult
        {
            return new RrdSeriesResult();
        }
    }
}

namespace App\Models {
    use Illuminate\Database\Eloquent\Builder;
    use Illuminate\Database\Eloquent\Model;

    class Device extends Model
    {
        public int $device_id;
        public string $hostname;
        public ?string $sysName;
        public ?string $display;
        public ?string $ip;
        public ?string $os;
        public ?string $type;
        public ?int $location_id;
        public int $status;
        public int $disabled;
        public mixed $location;
        public mixed $groups;

        /** @return \Illuminate\Database\Eloquent\Relations\HasMany<Port, $this> */
        public function ports(): \Illuminate\Database\Eloquent\Relations\HasMany
        {
            return $this->hasMany(Port::class, 'device_id', 'device_id');
        }

        /** @return Builder<static> */
        public function scopeHasAccess(Builder $query, ?User $user): Builder
        {
            return $query;
        }
    }

    class Port extends Model
    {
        public int $port_id;
        public int $device_id;
        public int $ifIndex;
        public ?string $ifName;
        public ?string $ifDescr;
        public ?string $ifAlias;
        public ?string $ifType;
        public ?string $ifOperStatus;
        public ?string $ifDuplex;
        public float|int|null $ifSpeed;
        public float|int|null $ifInOctets_rate;
        public float|int|null $ifOutOctets_rate;
        public float|int|null $ifInErrors_rate;
        public float|int|null $ifOutErrors_rate;
        public float|int|null $ifInErrors_delta;
        public float|int|null $ifOutErrors_delta;
        public float|int|null $ifInDiscards_delta;
        public float|int|null $ifOutDiscards_delta;
        public mixed $poll_time;
        public ?Device $device;
        public mixed $statistics;

        public function metricIdentity(string $type = 'port'): mixed
        {
            return null;
        }

        public function statistics(): mixed
        {
            return null;
        }

        /** @return Builder<static> */
        public function scopeHasAccess(Builder $query, ?User $user): Builder
        {
            return $query;
        }
    }

    class PortStack extends Model
    {
        public int $device_id;
        public int $high_ifIndex;
        public int $low_ifIndex;
        public ?int $high_port_id;
        public ?int $low_port_id;
        public ?string $ifStackStatus;
    }

    class User extends Model
    {
        public int $user_id;
        public string $username;
    }

    class DeviceGroup extends Model
    {
        public int $id;
        public string $name;
    }

    class Location extends Model
    {
        public int $id;
        public string $location;
    }

    class Ipv4Address extends Model
    {
        public ?Port $port;
        public ?string $ipv4_address;
        public int $port_id;
    }

    class Ipv6Address extends Model
    {
        public ?Port $port;
        public ?string $ipv6_address;
        public int $port_id;
    }

    class Ipv4Mac extends Model
    {
        public ?Port $port;
        public ?string $mac_address;
        public ?string $ipv4_address;
        public ?string $context_name;
    }

    class PortsFdb extends Model
    {
        public ?Port $port;
        public ?Device $device;
        public mixed $vlan;
        public ?string $mac_address;
        public int $port_id;
        public int $device_id;
    }

    class Link extends Model
    {
        public ?string $remote_hostname;
        public ?string $remote_port;
        public ?int $remote_device_id;
        public ?string $protocol;
        public int $local_port_id;
        public int $local_device_id;
    }

    class UserPref extends Model
    {
        public static function getPref(User $user, string $pref): mixed
        {
            return null;
        }

        public static function setPref(User $user, string $pref, mixed $value): void {}

        public static function forgetPref(User $user, string $pref): void {}
    }

    class Plugin extends Model
    {
        public int $plugin_id;
        public string $plugin_name;
        public bool $plugin_active;
        public int $version;
        /** @var array<string,mixed> */
        public array $settings = [];

        /**
         * @param array<string,mixed> $attributes
         * @param array<string,mixed> $values
         */
        public static function firstOrCreate(array $attributes, array $values = []): self
        {
            return new self();
        }
    }
}

namespace App\Plugins {
    use Illuminate\Support\Collection;
    use LibreNMS\Interfaces\Plugins\PluginManagerInterface;

    class PluginManager implements PluginManagerInterface
    {
        /** @var ?Collection<string,\App\Models\Plugin> */
        private ?Collection $plugins = null;
        public function pluginEnabled(string $name): bool { return true; }
        public function getSettings(string $name): array { return []; }
        public function setSettings(string $name, array $settings): bool { return true; }
    }
}

namespace App\Http\Controllers {
    use Illuminate\Http\Request;

    class DeviceController
    {
        public function index(Request $request, string $device, string $tab = 'overview', string $vars = ''): mixed
        {
            return null;
        }
    }
}

namespace App\View\Components\Device {
    class PageTabs
    {
        /** @var array<string,class-string> */
        public static array $tabsClasses = [];
    }
}

namespace App\Plugins\Hooks {
    abstract class MenuEntryHook implements \LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook
    {
        public string $view = 'resources.views.menu';
        /** @return array<string,mixed> */
        public function data(): array { return []; }
        public function authorize(\App\Models\User $user): bool { return true; }
    }

    abstract class DeviceOverviewHook implements \LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook
    {
        public string $view = 'resources.views.device-overview';
        /** @return array<string,mixed> */
        public function data(\App\Models\Device $device): array { return []; }
        public function authorize(\App\Models\User $user, \App\Models\Device $device): bool { return true; }
    }

    abstract class PortTabHook implements \LibreNMS\Interfaces\Plugins\Hooks\PortTabHook
    {
        /** @var string */
        public $view = 'resources.views.port-tab';
        /** @return array<string,mixed> */
        public function data(\App\Models\Port $port): array { return []; }
        public function authorize(\App\Models\User $user, \App\Models\Port $port): bool { return true; }
    }

    abstract class SettingsHook implements \LibreNMS\Interfaces\Plugins\Hooks\SettingsHook
    {
        public string $view = 'resources.views.settings';
        /**
         * @param array<string,mixed> $settings
         * @return array<string,mixed>
         */
        public function data(array $settings): array { return []; }
        public function authorize(\App\Models\User $user): bool { return true; }
    }
}

namespace LibreNMS {
    class Config
    {
        public static function get(string $key, mixed $default = null): mixed
        {
            return $default;
        }
    }
}

namespace LibreNMS\Interfaces\UI {
    use App\Models\Device;
    use Illuminate\Http\Request;

    interface DeviceTab
    {
        public function visible(Device $device): bool;
        public function slug(): string;
        public function icon(): string;
        public function name(): string;
        /** @return array<string,mixed> */
        public function data(Device $device, Request $request): array;
    }
}
