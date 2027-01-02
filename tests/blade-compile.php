<?php

declare(strict_types=1);

/**
 * Compile and PHP-lint every Blade template in resources/views/.
 * Also statically guards against nested parentheses inside inline `@php(...)`,
 * which Laravel's Blade compiler treats as an unclosed block `@php`.
 */

$viewsDir = dirname(__DIR__).'/resources/views';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewsDir));
$files = [];
foreach ($it as $file) {
    if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
        $files[] = $file->getPathname();
    }
}
sort($files);

function bladeCheck(bool $ok, string $label): void
{
    if (! $ok) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// Static guard (always runs, including in bare-PHP CI without Laravel).
foreach ($files as $path) {
    $source = (string) file_get_contents($path);
    $rel = substr($path, strlen(dirname(__DIR__)) + 1);
    // Detect `@php(` lines that contain a nested `(` before the closing `)`.
    $bad = false;
    foreach (explode("\n", $source) as $line) {
        if (preg_match('/@php\s*\((.*)$/', $line, $m)) {
            $rest = $m[1];
            // Strip string literals and check for another '(' inside `@php(...)`.
            $depth = 1;
            $len = strlen($rest);
            for ($i = 0; $i < $len; $i++) {
                $ch = $rest[$i];
                if ($ch === '(') {
                    $bad = true;
                    break 2;
                }
                if ($ch === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
            }
        }
    }
    bladeCheck(! $bad, "no nested parentheses in inline @php(...) in {$rel}");
    $adjacentDirective = preg_match('/@end(?:if|unless|foreach|for|while|switch|isset|empty|auth|guest|can|cannot|section|push|php)@/', $source) === 1;
    bladeCheck(! $adjacentDirective, "no adjacent @end...@ directive without whitespace in {$rel}");
}

// Full Laravel Blade compilation + `php -l` when LibreNMS is available.
$librenmsRoot = getenv('LIBRENMS_ROOT') ?: '/opt/librenms';
if (is_file($librenmsRoot.'/vendor/autoload.php') && is_file($librenmsRoot.'/bootstrap/app.php')) {
    require $librenmsRoot.'/vendor/autoload.php';
    $app = require $librenmsRoot.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $compiler = $app['blade.compiler'];
    foreach ($files as $path) {
        $rel = substr($path, strlen(dirname(__DIR__)) + 1);
        $compiled = $compiler->compileString((string) file_get_contents($path));
        $tmp = tempnam(sys_get_temp_dir(), 'akvblade');
        file_put_contents($tmp, $compiled);
        $out = [];
        $rc = 1;
        exec('php -l '.escapeshellarg($tmp).' 2>&1', $out, $rc);
        @unlink($tmp);
        bladeCheck($rc === 0, "Blade compiles cleanly: {$rel}");
    }
}

echo "All Blade compilation checks passed.\n";
