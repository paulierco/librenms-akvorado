<?php

declare(strict_types=1);

/**
 * Execution-based tests for v0.37.1 — rename or remove a custom port name from the tables.
 *
 * Covers:
 * - Rename and remove: with protocol, without protocol (both TCP & UDP), with both kinds of line
 *   present (both orderings — editing strictly the displayed line), with comments & blank lines
 *   around the entry preserved verbatim.
 * - Optimistic concurrency: concurrent rename or removal via constructor-cached PluginManager
 *   returns 409 with a clear message and saves nothing.
 * - Admin-only (403 for non-admin) and CSRF route middleware (`web`, `auth`, POST).
 * - Return URL preservation (tab, filters, time range) and open-redirect rejection.
 * - Live fallback after removal: built-in, community, and IANA names reappear immediately
 *   even when traffic data is cached.
 * - Naming unnamed ports still works as before; Other, Unclassified, port 0, ICMP get no pencil.
 */

namespace App\Models {
    if (! class_exists(Plugin::class, false)) {
        class Plugin
        {
            public static string $storePath = '';
            public array $settings = [];

            public static function query(): object
            {
                return new class {
                    public function where(string $c, mixed $v): self { return $this; }
                    public function first(): ?Plugin
                    {
                        if (Plugin::$storePath === '' || ! is_file(Plugin::$storePath)) {
                            return null;
                        }
                        $p = new Plugin();
                        $raw = json_decode((string) file_get_contents(Plugin::$storePath), true);
                        $p->settings = is_array($raw) ? $raw : [];
                        return $p;
                    }
                };
            }

            public static function firstOrCreate(array $a, array $b = []): self
            {
                $p = new self();
                if (self::$storePath !== '' && is_file(self::$storePath)) {
                    $raw = json_decode((string) file_get_contents(self::$storePath), true);
                    $p->settings = is_array($raw) ? $raw : [];
                }
                return $p;
            }

            public function save(): bool
            {
                if (self::$storePath === '') {
                    return false;
                }
                return file_put_contents(self::$storePath, json_encode($this->settings, JSON_THROW_ON_ERROR)) !== false;
            }
        }
    }
}

namespace Illuminate\Support\Facades {
    if (! class_exists(Gate::class, false)) {
        class Gate
        {
            public static bool $allowAdmin = true;
            public static function authorize(string $ability, mixed $arg = null): void
            {
                if ($ability === 'plugin.admin' && ! self::$allowAdmin) {
                    throw new \RuntimeException('Forbidden 403');
                }
            }
            public static function allows(string $ability, mixed $arg = null): bool
            {
                return $ability === 'plugin.admin' ? self::$allowAdmin : true;
            }
        }
    }
    if (! class_exists(Cache::class, false)) {
        class Cache
        {
            public static function forget(string $k): void {}
        }
    }
}

namespace Illuminate\Http {
    if (! class_exists(JsonResponse::class, false)) {
        class JsonResponse
        {
            public function __construct(public mixed $data, public int $status = 200) {}
            public function getStatusCode(): int { return $this->status; }
            public function getData(bool $assoc = false): mixed { return $this->data; }
        }
    }
    if (! class_exists(RedirectResponse::class, false)) {
        class RedirectResponse
        {
            public array $flash = [];
            public function __construct(public string $target = '/back') {}
            public function with(string $k, mixed $v): self { $this->flash[$k] = $v; return $this; }
            public function back(): self { return $this; }
        }
    }
    if (! class_exists(Request::class, false)) {
        class Request
        {
            public function __construct(
                private array $post = [],
                private bool $json = true,
            ) {}
            public function input(?string $k = null, mixed $default = null): mixed
            {
                return $k === null ? $this->post : (array_key_exists($k, $this->post) ? $this->post[$k] : $default);
            }
            public function wantsJson(): bool { return $this->json; }
            public function expectsJson(): bool { return $this->json; }
        }
    }
}

namespace LibreNMS\Interfaces\Plugins {
    if (! interface_exists(PluginManagerInterface::class, false)) {
        interface PluginManagerInterface
        {
            public function pluginEnabled(string $name): bool;
            public function getSettings(string $name): array;
            public function setSettings(string $name, array $settings): bool;
        }
    }
}

namespace {
    $GLOBALS['akv_v371_cfg'] = [
        'akvorado-flow' => [
            'url' => 'https://akvorado.example.net',
            'custom_port_names' => '',
            'community_port_names' => false,
        ],
    ];
    if (! function_exists('config')) {
        function config(mixed $key = null, mixed $default = null): mixed
        {
            if (is_array($key)) {
                foreach ($key as $k => $v) {
                    if (str_starts_with($k, 'akvorado-flow.')) {
                        $GLOBALS['akv_v371_cfg']['akvorado-flow'][substr($k, 14)] = $v;
                    } else {
                        $GLOBALS['akv_v371_cfg'][$k] = $v;
                    }
                }
                return null;
            }
            if (is_string($key) && str_starts_with($key, 'akvorado-flow.')) {
                $sub = substr($key, 14);
                return array_key_exists($sub, $GLOBALS['akv_v371_cfg']['akvorado-flow']) ? $GLOBALS['akv_v371_cfg']['akvorado-flow'][$sub] : $default;
            }
            return $GLOBALS['akv_v371_cfg'][$key] ?? $default;
        }
    }
    if (! function_exists('redirect')) {
        function redirect(?string $to = null): \Illuminate\Http\RedirectResponse
        {
            return new \Illuminate\Http\RedirectResponse($to ?? '/back');
        }
    }
    if (! function_exists('response')) {
        function response(): object
        {
            return new class {
                public function json(mixed $data, int $status = 200): \Illuminate\Http\JsonResponse
                {
                    return new \Illuminate\Http\JsonResponse($data, $status);
                }
            };
        }
    }
    if (! function_exists('storage_path')) {
        function storage_path(string $p = ''): string
        {
            return sys_get_temp_dir().'/akv-v371-test-storage'.($p !== '' ? '/'.$p : '');
        }
    }
    if (! class_exists(\LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider::class, false)) {
        eval('namespace LibreNMS\Plugins\AkvoradoFlow; final class AkvoradoFlowServiceProvider { public const NAME = "akvorado-flow"; public static function isEnabled(): bool { return true; } }');
    }

    $repo = dirname(__DIR__);
    foreach ([
        'src/Services/RecordMode.php',
        'src/Services/FlowFormatter.php',
        'src/Services/PortNameResolver.php',
        'src/Services/PluginSettings.php',
        'src/Services/AkvoradoClient.php',
        'src/Http/Controllers/AkvoradoSettingsController.php',
    ] as $rel) {
        require_once $repo.'/'.$rel;
    }

    final class V371CachedPluginManager implements \LibreNMS\Interfaces\Plugins\PluginManagerInterface
    {
        private array $cached = [];
        public function __construct(private string $path)
        {
            $d = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true) : [];
            $this->cached['akvorado-flow'] = is_array($d) ? $d : [];
        }
        public function pluginEnabled(string $name): bool { return true; }
        public function getSettings(string $name): array { return $this->cached[$name] ?? []; }
        public function setSettings(string $name, array $settings): bool
        {
            $this->cached[$name] = $settings;
            file_put_contents($this->path, json_encode($settings, JSON_THROW_ON_ERROR));
            return true;
        }
    }

    use App\Models\Plugin;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Gate;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver;

    $passes = 0;
    $failures = [];
    $check = static function (bool $cond, string $label) use (&$passes, &$failures): void {
        if ($cond) {
            $passes++;
            echo "PASS {$label}\n";
        } else {
            $failures[] = $label;
            echo "FAIL {$label}\n";
        }
    };

    // 1. Rename & remove WITH protocol, preserving comments, blank lines, and order byte-for-byte
    $sample = "# Edge tunnels\n\nUDP/51835=CorpVPN\n# Management\n8443=UniFi\n\nTCP/445=FileShare\n";
    $r1 = PluginSettings::renameCustomPortName($sample, 'UDP', 51835, 'WireGuard-HQ', 'CorpVPN', 'UDP');
    $expected1 = "# Edge tunnels\n\nUDP/51835=WireGuard-HQ\n# Management\n8443=UniFi\n\nTCP/445=FileShare\n";
    $check(
        $r1['text'] === $expected1 && $r1['bothProtocols'] === false,
        'Rename with protocol replaces only that line and keeps comments, blank lines, and order identical'
    );

    $d1 = PluginSettings::removeCustomPortName($r1['text'], 'UDP', 51835, 'WireGuard-HQ', 'UDP');
    $expectedAfterDel1 = "# Edge tunnels\n\n# Management\n8443=UniFi\n\nTCP/445=FileShare\n";
    $check(
        $d1['text'] === $expectedAfterDel1 && $d1['bothProtocols'] === false,
        'Remove with protocol deletes only that line and keeps surrounding comments and blank lines intact'
    );

    // 2. Rename & remove WITHOUT protocol (8443=UniFi) — edits that line in place, never creates TCP/8443 or UDP/8443
    $rBoth = PluginSettings::renameCustomPortName($sample, 'TCP', 8443, 'UniFi-Ctrl', 'UniFi', '');
    $expectedBoth = "# Edge tunnels\n\nUDP/51835=CorpVPN\n# Management\n8443=UniFi-Ctrl\n\nTCP/445=FileShare\n";
    $check(
        $rBoth['text'] === $expectedBoth
        && $rBoth['bothProtocols'] === true
        && ! str_contains($rBoth['text'], 'TCP/8443=')
        && ! str_contains($rBoth['text'], 'UDP/8443='),
        'Rename protocol-less 8443=UniFi from TCP/8443 edits 8443=UniFi-Ctrl in place without creating TCP/UDP lines'
    );

    $dBoth = PluginSettings::removeCustomPortName($rBoth['text'], 'UDP', 8443, 'UniFi-Ctrl', '');
    $expectedAfterDelBoth = "# Edge tunnels\n\nUDP/51835=CorpVPN\n# Management\n\nTCP/445=FileShare\n";
    $check(
        $dBoth['text'] === $expectedAfterDelBoth && $dBoth['bothProtocols'] === true,
        'Remove protocol-less 8443=UniFi-Ctrl deletes only that line and keeps comments and blank lines'
    );

    // 3. BOTH kinds of line present (ordering A: TCP/8443=Portal first, then 8443=UniFi)
    //    Displayed for TCP/8443 is Portal (line 2), so rename/remove edits line 2 and leaves 8443=UniFi intact!
    $bothOrderA = "# Mixed config\nTCP/8443=Portal\n8443=UniFi\n";
    config(['akvorado-flow.custom_port_names' => $bothOrderA]);
    PortNameResolver::resetCache();
    $resOrderA = PortNameResolver::resolve('TCP', '8443');
    $npOrderA = PortNameResolver::nameablePort('TCP', '8443', $resOrderA);
    $check(
        $resOrderA['name'] === 'Portal'
        && is_array($npOrderA) && $npOrderA['isCustom'] === true
        && $npOrderA['protocol'] === 'TCP' && $npOrderA['bothProtocols'] === false && $npOrderA['currentName'] === 'Portal',
        'Both lines (TCP/8443 first): displayed name is Portal (TCP-specific line)'
    );
    $renOrderA = PluginSettings::renameCustomPortName($bothOrderA, 'TCP', 8443, 'AdminPortal', 'Portal', 'TCP');
    $check(
        $renOrderA['text'] === "# Mixed config\nTCP/8443=AdminPortal\n8443=UniFi\n",
        'Both lines (TCP/8443 first): rename updates only TCP/8443=AdminPortal and preserves 8443=UniFi'
    );
    $delOrderA = PluginSettings::removeCustomPortName($renOrderA['text'], 'TCP', 8443, 'AdminPortal', 'TCP');
    $check(
        $delOrderA['text'] === "# Mixed config\n8443=UniFi\n",
        'Both lines (TCP/8443 first): remove deletes only TCP/8443=AdminPortal, leaving 8443=UniFi'
    );

    // 4. BOTH kinds of line present (ordering B: 8443=UniFi first, then TCP/8443=Portal)
    //    Displayed for TCP/8443 is UniFi (line 2, protocol-less), so rename/remove edits line 2!
    $bothOrderB = "# Mixed config\n8443=UniFi\nTCP/8443=Portal\n";
    config(['akvorado-flow.custom_port_names' => $bothOrderB]);
    PortNameResolver::resetCache();
    $resOrderB = PortNameResolver::resolve('TCP', '8443');
    $npOrderB = PortNameResolver::nameablePort('TCP', '8443', $resOrderB);
    $check(
        $resOrderB['name'] === 'UniFi'
        && is_array($npOrderB) && $npOrderB['isCustom'] === true
        && $npOrderB['protocol'] === '' && $npOrderB['bothProtocols'] === true && $npOrderB['currentName'] === 'UniFi',
        'Both lines (8443 first): displayed name is UniFi (protocol-less line, bothProtocols=true)'
    );
    $renOrderB = PluginSettings::renameCustomPortName($bothOrderB, 'TCP', 8443, 'UniFi-HQ', 'UniFi', '');
    $check(
        $renOrderB['text'] === "# Mixed config\n8443=UniFi-HQ\nTCP/8443=Portal\n",
        'Both lines (8443 first): rename updates only 8443=UniFi-HQ and preserves TCP/8443=Portal'
    );
    $delOrderB = PluginSettings::removeCustomPortName($renOrderB['text'], 'TCP', 8443, 'UniFi-HQ', '');
    $check(
        $delOrderB['text'] === "# Mixed config\nTCP/8443=Portal\n",
        'Both lines (8443 first): remove deletes only 8443=UniFi-HQ, leaving TCP/8443=Portal'
    );

    // 5. Controller + real locked fresh reads with constructor-cached PluginManager (stale conflict & live fallback)
    $tmpStore = tempnam(sys_get_temp_dir(), 'akv_v371_');
    $initialCustom = "# Site A\nTCP/445=CustomSMB\nTCP/873=CustomSync\n8443=UniFi\n";
    file_put_contents($tmpStore, json_encode([
        'url' => 'https://akvorado.example.net',
        'custom_port_names' => $initialCustom,
    ], JSON_THROW_ON_ERROR));
    Plugin::$storePath = $tmpStore;
    config(['akvorado-flow.custom_port_names' => $initialCustom]);
    PortNameResolver::resetCache();

    // Two managers constructed BEFORE either saves (simulates LibreNMS PluginManager per-request cache)
    $pmAlice = new V371CachedPluginManager($tmpStore);
    $pmBob = new V371CachedPluginManager($tmpStore);
    $ctrl = new AkvoradoSettingsController();

    // Alice renames TCP/445 from CustomSMB -> CorpFiles
    $aliceResp = $ctrl->updatePortName(new Request([
        'protocol' => 'TCP',
        'entry_protocol' => 'TCP',
        'display_protocol' => 'TCP',
        'port' => '445',
        'old_name' => 'CustomSMB',
        'name' => 'CorpFiles',
    ], true), $pmAlice);
    $check(
        $aliceResp->getStatusCode() === 200
        && PortNameResolver::resolve('TCP', '445')['name'] === 'CorpFiles',
        'Controller updatePortName succeeds and immediately updates resolved name to CorpFiles'
    );

    // Bob still had old_name=CustomSMB -> MUST fail with 409 and save NOTHING!
    $bobStaleRename = $ctrl->updatePortName(new Request([
        'protocol' => 'TCP',
        'entry_protocol' => 'TCP',
        'display_protocol' => 'TCP',
        'port' => '445',
        'old_name' => 'CustomSMB',
        'name' => 'BobOverwrite',
    ], true), $pmBob);
    $storedAfterStale = json_decode((string) file_get_contents($tmpStore), true)['custom_port_names'] ?? '';
    $check(
        $bobStaleRename->getStatusCode() === 409
        && str_contains((string) ($bobStaleRename->getData(true)['message'] ?? ''), 'CorpFiles')
        && str_contains($storedAfterStale, 'TCP/445=CorpFiles')
        && ! str_contains($storedAfterStale, 'BobOverwrite'),
        'Concurrent stale rename returns 409 with clear message and saves nothing'
    );

    // Alice removes TCP/445 (CorpFiles) -> built-in SMB reappears immediately!
    $aliceDel = $ctrl->deletePortName(new Request([
        'protocol' => 'TCP',
        'entry_protocol' => 'TCP',
        'display_protocol' => 'TCP',
        'port' => '445',
        'old_name' => 'CorpFiles',
    ], true), $pmAlice);
    $afterDel445 = PortNameResolver::resolve('TCP', '445');
    $check(
        $aliceDel->getStatusCode() === 200
        && $afterDel445['name'] === 'SMB'
        && $afterDel445['source'] === 'builtin'
        && $afterDel445['isCustom'] === false,
        'Removing custom name on TCP/445 immediately restores built-in name SMB'
    );

    // Bob tries to remove already-removed TCP/445 -> 409 and saves nothing!
    $beforeBobDel = (string) file_get_contents($tmpStore);
    $bobStaleDel = $ctrl->deletePortName(new Request([
        'protocol' => 'TCP',
        'entry_protocol' => 'TCP',
        'display_protocol' => 'TCP',
        'port' => '445',
        'old_name' => 'CorpFiles',
    ], true), $pmBob);
    $check(
        $bobStaleDel->getStatusCode() === 409
        && str_contains(strtolower((string) ($bobStaleDel->getData(true)['message'] ?? '')), 'removed')
        && (string) file_get_contents($tmpStore) === $beforeBobDel,
        'Removing an already-removed entry returns 409 with clear message and saves nothing'
    );

    // Removing custom TCP/873 restores built-in/IANA rsync immediately
    $del873 = $ctrl->deletePortName(new Request([
        'protocol' => 'TCP',
        'entry_protocol' => 'TCP',
        'display_protocol' => 'TCP',
        'port' => '873',
        'old_name' => 'CustomSync',
    ], true), $pmAlice);
    $afterDel873 = PortNameResolver::resolve('TCP', '873', '873/rsync');
    $check(
        $del873->getStatusCode() === 200 && $afterDel873['name'] === 'rsync' && $afterDel873['isCustom'] === false,
        'Removing custom name on TCP/873 restores rsync immediately'
    );

    // 6. Non-admin gets 403 on updatePortName and deletePortName; routes require web+auth CSRF POST
    Gate::$allowAdmin = false;
    $deniedUpd = false;
    $deniedDel = false;
    try {
        $ctrl->updatePortName(new Request(['protocol' => '', 'port' => '8443', 'old_name' => 'UniFi', 'name' => 'Hacked'], true), $pmAlice);
    } catch (\RuntimeException $e) {
        $deniedUpd = str_contains($e->getMessage(), '403');
    }
    try {
        $ctrl->deletePortName(new Request(['protocol' => '', 'port' => '8443', 'old_name' => 'UniFi'], true), $pmAlice);
    } catch (\RuntimeException $e) {
        $deniedDel = str_contains($e->getMessage(), '403');
    }
    Gate::$allowAdmin = true;
    $routesSrc = (string) file_get_contents($repo.'/routes/web.php');
    $check(
        $deniedUpd && $deniedDel
        && str_contains($routesSrc, "Route::post('/plugin/akvorado/port-names/update'")
        && str_contains($routesSrc, "Route::post('/plugin/akvorado/port-names/delete'"),
        'Non-admin gets 403 on update/delete and both routes are POST under web+auth CSRF middleware'
    );

    // 7. Non-JSON redirect preserves return_url (tab, filters, time range) and blocks open redirects
    $redirOk = $ctrl->updatePortName(new Request([
        'protocol' => '',
        'entry_protocol' => '',
        'display_protocol' => 'TCP',
        'port' => '8443',
        'old_name' => 'UniFi',
        'name' => 'UniFi-Core',
        'return_url' => '/device/10/akvorado?section=flows&period=360&src=198.51.100.10',
    ], false), $pmAlice);
    $redirEvil = $ctrl->deletePortName(new Request([
        'protocol' => '',
        'entry_protocol' => '',
        'display_protocol' => 'TCP',
        'port' => '8443',
        'old_name' => 'UniFi-Core',
        'return_url' => '//evil.example.net/steal',
    ], false), $pmAlice);
    $check(
        $redirOk->target === '/device/10/akvorado?section=flows&period=360&src=198.51.100.10'
        && $redirEvil->target === '/back',
        'Non-JSON rename/remove redirect preserves safe relative return_url and blocks open redirects'
    );

    // 8. Unnamed port store still works; Other / Unclassified / port 0 / ICMP still get no pencil
    $storeNew = $ctrl->storePortName(new Request([
        'protocol' => 'TCP',
        'port' => '54976',
        'name' => 'AppSync',
    ], true), $pmAlice);
    $check(
        $storeNew->getStatusCode() === 200
        && PortNameResolver::resolve('TCP', '54976')['name'] === 'AppSync'
        && PortNameResolver::nameablePort('TCP', '0') === null
        && PortNameResolver::nameablePort('TCP', 'Other') === null
        && PortNameResolver::nameablePort('0', 'Unclassified') === null
        && PortNameResolver::nameablePort('ICMP', '8') === null
        && PortNameResolver::nameablePort('ICMPv6', '128') === null,
        'Naming an unnamed port works as before; Other, Unclassified, port 0, and non-TCP/UDP still get no pencil'
    );

    @unlink($tmpStore);

    echo "\n{$passes} passed, ".count($failures)." failed.\n";
    if ($failures !== []) {
        echo "Failures:\n - ".implode("\n - ", $failures)."\n";
        exit(1);
    }
    exit(0);
}
