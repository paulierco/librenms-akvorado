<?php

declare(strict_types=1);

/**
 * v0.40.1 tests:
 *  - Composer package metadata (paulierco/librenms-akvorado, no replace entry, homepage, support, keywords)
 *  - release-info.sh README version extraction matches v0.40.1
 *  - MCP server version updated to 0.40.1
 *  - PluginSettings::refreshPluginManagerCache() updates private/protected PluginManager::$plugins
 *    without calling deprecated ReflectionProperty::setAccessible() (zero E_DEPRECATED on PHP 8.5)
 *  - Upgrade guide docs/upgrade-from-community-name.md contains all required markers and warnings
 */

namespace App\Plugins {
    if (! class_exists(PluginManager::class, false)) {
        class PluginManager
        {
            /** @var object */
            private object $plugins;

            public function __construct(object $plugins)
            {
                $this->plugins = $plugins;
            }

            public function getCached(string $name): mixed
            {
                return $this->plugins->get($name);
            }
        }
    }
}

namespace Illuminate\Support {
    if (! class_exists(Collection::class, false)) {
        class Collection
        {
            /** @var array<string,mixed> */
            private array $items = [];

            public function put(string $key, mixed $value): self
            {
                $this->items[$key] = $value;

                return $this;
            }

            public function get(string $key): mixed
            {
                return $this->items[$key] ?? null;
            }
        }
    }
}

namespace App\Models {
    if (! class_exists(Plugin::class, false)) {
        class Plugin
        {
            public string $plugin_name = 'akvorado-flow';
            public int $version = 2;
            public int $plugin_active = 1;
            /** @var array<string,mixed> */
            public array $settings = [];

            public static ?self $dbRow = null;

            public static function query(): object
            {
                return new class {
                    public function where(string $c, mixed $v): self { return $this; }
                    public function first(): ?\App\Models\Plugin { return \App\Models\Plugin::$dbRow; }
                };
            }

            public static function firstOrCreate(array $a, array $b): self
            {
                return self::$dbRow ??= new self();
            }

            public function save(): bool
            {
                self::$dbRow = $this;

                return true;
            }
        }
    }
}

namespace LibreNMS\Interfaces\Plugins {
    if (! interface_exists(PluginManagerInterface::class, false)) {
        interface PluginManagerInterface {}
    }
}

namespace {
    $root = dirname(__DIR__);
    require_once $root.'/src/Services/PluginSettings.php';

    $passed = 0;
    $failed = 0;
    $check = static function (bool $cond, string $label) use (&$passed, &$failed): void {
        if ($cond) {
            $passed++;
        } else {
            $failed++;
            fwrite(STDERR, "FAIL: {$label}\n");
        }
    };

    // 1. Composer metadata
    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $check(($composer['name'] ?? '') === 'paulierco/librenms-akvorado', 'composer.json name is paulierco/librenms-akvorado');
    $check(
        ($composer['description'] ?? '') === 'See who is behind the traffic on your LibreNMS ports: Akvorado flow data (sFlow, NetFlow, IPFIX) on every device and port',
        'composer.json description matches requested copy'
    );
    $check(($composer['homepage'] ?? '') === 'https://github.com/paulierco/librenms-akvorado', 'composer.json homepage set');
    $check(
        ($composer['support']['issues'] ?? '') === 'https://github.com/paulierco/librenms-akvorado/issues'
        && ($composer['support']['source'] ?? '') === 'https://github.com/paulierco/librenms-akvorado',
        'composer.json support issues & source URLs set'
    );
    $keywords = is_array($composer['keywords'] ?? null) ? $composer['keywords'] : [];
    foreach (['librenms-plugin', 'sflow', 'netflow', 'ipfix'] as $kw) {
        $check(in_array($kw, $keywords, true), "composer.json keywords includes {$kw}");
    }
    $check(! array_key_exists('replace', $composer), 'composer.json does NOT have a replace entry for old name');

    // 2. README & release-info.sh agree with CHANGELOG newest version for paulierco/librenms-akvorado
    $changelog = (string) file_get_contents($root.'/CHANGELOG.md');
    preg_match('/^##\s+v([0-9]+\.[0-9]+\.[0-9]+)/m', $changelog, $mVer);
    $currentVersion = $mVer[1] ?? '0.40.1';
    $readme = (string) file_get_contents($root.'/README.md');
    $check(str_contains($readme, './lnms plugin:add paulierco/librenms-akvorado '.$currentVersion), 'README has new install command for '.$currentVersion);
    $check(str_contains($readme, 'docs/upgrade-from-community-name.md'), 'README links upgrade guide');
    $check(str_contains($readme, 'repositories.akvorado-flow git https://github.com/paulierco/librenms-akvorado.git'), 'README keeps git fallback in collapsed section');
    preg_match_all('/paulierco\/librenms-akvorado\s+([0-9]+\.[0-9]+\.[0-9]+)/', $readme, $mReadme);
    $uniqueReadmeVersions = array_values(array_unique($mReadme[1] ?? []));
    $check($uniqueReadmeVersions === [$currentVersion], 'README documents single version '.$currentVersion.' for paulierco/librenms-akvorado');
    $releaseInfo = (string) file_get_contents($root.'/.github/scripts/release-info.sh');
    $check(str_contains($releaseInfo, 'paulierco/librenms-akvorado'), 'release-info.sh matches new package name');

    // 3. MCP server version matches CHANGELOG newest version
    $mcpSrc = (string) file_get_contents($root.'/src/Mcp/AkvoradoMcpServer.php');
    $check(str_contains($mcpSrc, "#[Version('{$currentVersion}')]") && str_contains($mcpSrc, "protected string \$version = '{$currentVersion}';"), 'AkvoradoMcpServer version is '.$currentVersion);

    // 4. Upgrade guide completeness
    $guide = (string) file_get_contents($root.'/docs/upgrade-from-community-name.md');
    foreach (['backup', 'move', 'verify-cli', 'remove-repo', 'restore'] as $marker) {
        $check(str_contains($guide, "<!-- e2e:{$marker} -->"), "upgrade guide has e2e:{$marker} block");
    }
    $check(str_contains($guide, 'encrypted Akvorado bearer token'), 'upgrade guide warns backup can contain encrypted token');
    $check(str_contains($guide, 'cleanupPlugins()') && str_contains($guide, '**Warning: Do not open the Plugin Admin page'), 'upgrade guide has bold Plugin Admin warning referencing cleanupPlugins()');

    // 5. PluginSettings::saveFreshSettings() refreshes private PluginManager::$plugins without deprecation warnings
    $deprecations = [];
    set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
        if ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED) {
            $deprecations[] = $errstr;

            return true;
        }

        return false;
    });

    // Subclass implementing PluginManagerInterface while inheriting PluginManager::$plugins
    $pmClass = new class(new \Illuminate\Support\Collection()) extends \App\Plugins\PluginManager implements \LibreNMS\Interfaces\Plugins\PluginManagerInterface {};
    $dbRow = new \App\Models\Plugin();
    $dbRow->settings = ['url' => 'https://old.example.net'];
    \App\Models\Plugin::$dbRow = $dbRow;

    \LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings::saveFreshSettings(
        'akvorado-flow',
        ['url' => 'https://new.example.net'],
        $pmClass
    );
    restore_error_handler();

    $cached = $pmClass->getCached('akvorado-flow');
    $check($cached instanceof \App\Models\Plugin && ($cached->settings['url'] ?? '') === 'https://new.example.net', 'refreshPluginManagerCache updates private PluginManager::$plugins');
    $check($deprecations === [], 'zero E_DEPRECATED warnings when refreshing PluginManager cache (got: '.implode('; ', $deprecations).')');

    // 6. Zero setAccessible calls anywhere in src/
    $setAccHits = [];
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src'));
    foreach ($it as $fi) {
        if ($fi->isFile() && $fi->getExtension() === 'php') {
            $src = (string) file_get_contents($fi->getPathname());
            if (str_contains($src, 'setAccessible')) {
                $setAccHits[] = $fi->getPathname();
            }
        }
    }
    $check($setAccHits === [], 'no setAccessible() calls remain in src/');

    if ($failed > 0) {
        fwrite(STDERR, "v0401-package-rename-and-php85 FAILED: {$failed} failure(s), {$passed} passed.\n");
        exit(1);
    }
    echo "PASS v0.40.1 package rename & PHP 8.5 checks ({$passed} passed).\n";
}
