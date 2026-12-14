<?php

declare(strict_types=1);

/*
 * The tests run against a pig checkout: its Composer autoloader brings PHPUnit and pig's own
 * classes (its test helpers too). Where pig is: $PIG_DIR, else a `pig` directory next to this
 * package.
 *
 *     PIG_DIR=~/Development/owner/pig ~/Development/owner/pig/vendor/bin/phpunit -c phpunit.xml
 *
 * HOME is pointed at a throwaway directory for the run, as pig's own suite does, so nothing a
 * test starts can write under the developer's real ~/.pig.
 */

$pig = getenv('PIG_DIR') ?: dirname(__DIR__, 2) . '/pig';
$autoload = rtrim($pig, '/') . '/vendor/autoload.php';

if (!is_file($autoload)) {
    fwrite(STDERR, "pig-antigravity tests need a pig checkout with vendor/ installed; set PIG_DIR (tried {$pig}).\n");
    exit(1);
}

require $autoload;

/** The pig checkout the tests run against, for the two that use its page's own scripts. */
define('PigAntigravity\\Test\\PIG_DIR', rtrim($pig, '/'));

spl_autoload_register(static function (string $class): void {
    foreach (['PigAntigravity\\Test\\' => __DIR__ . '/', 'PigAntigravity\\' => dirname(__DIR__) . '/src/'] as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $file = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($file)) {
                require_once $file;
            }

            return;
        }
    }
});

$home = sys_get_temp_dir() . '/pig-antigravity-test-home-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($home, 0o700, true);
putenv("HOME={$home}");
$_ENV['HOME'] = $_SERVER['HOME'] = $home;

// What decides credits and enterprise routing is read from the environment first; the machine's
// own must not decide a test.
foreach ([
    'ACP_BIN', 'ACP_MODE', 'ACP_AUTO_APPROVE', 'ACP_DANGEROUSLY_SKIP_PERMISSIONS', 'ACP_SANDBOX', 'ACP_ADD_DIRS',
    'NO_EXTRA_TOOLS', 'NO_SEARCH_TOOL', 'NO_IMAGE_TOOL', 'NO_FETCH_TOOL', 'DEFER_TOOLS', 'WEB_FETCH_MAX_CHARS',
    'USE_CREDITS', 'USE_G1_CREDITS', 'LOCATION', 'ENTERPRISE', 'ENTERPRISE_PROJECT', 'USER_TIER',
] as $name) {
    putenv("ANTIGRAVITY_{$name}");
    putenv("NOAGY_{$name}");
}

putenv('USE_G1_CREDITS');
putenv('GOOGLE_CLOUD_LOCATION');

register_shutdown_function(static function () use ($home): void {
    exec('rm -rf ' . escapeshellarg($home));
});
