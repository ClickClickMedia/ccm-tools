<?php
/**
 * Enabling Redis must write wp-config.php BEFORE the drop-in goes live.
 *
 * Up to v8.16.0, ccm_tools_redis_install_dropin() copied object-cache.php into
 * wp-content first and wrote the WP_REDIS_DATABASE / WP_CACHE_KEY_SALT
 * constants afterwards. A page request landing in that gap ran the new drop-in
 * with no database and no salt, so it wrote unsalted keys into Redis db0 -
 * seen on Ignea 2026-12-21 (~1.7k keys from one site's enable). The
 * "drop-in missing; installing" path of ccm_tools_redis_refresh_dropin() had
 * the same order.
 *
 * This drives the REAL install and refresh functions against a temp
 * wp-content. ccm_tools_redis_add_config() is renamed __real and replaced by a
 * recorder that notes whether object-cache.php already existed at the moment
 * wp-config.php was written, and can be told to fail like an unwritable file.
 *
 * Run:  php tests/redis_enable_order_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$fixture = sys_get_temp_dir() . '/ccm-order-' . bin2hex(random_bytes(4));
mkdir($fixture . '/wp-content', 0777, true);
define('ABSPATH', $fixture . '/');
define('WP_CONTENT_DIR', $fixture . '/wp-content');
define('CCM_HELPER_ROOT_PATH', $root . '/');

// ── A copy of the Redis module with three functions swapped out ──
$src = file_get_contents($root . '/inc/redis-object-cache.php');
foreach (array('ccm_tools_redis_add_config', 'ccm_tools_redis_extension_available', 'ccm_tools_redis_check_connection') as $fn) {
    $src = preg_replace('/function\s+' . $fn . '\s*\(/', 'function ' . $fn . '__real(', $src, 1, $n);
    if ($n !== 1) {
        fwrite(STDERR, "could not rename $fn\n");
        exit(2);
    }
}
$patched = $fixture . '/redis-object-cache.php';
file_put_contents($patched, $src);

// ── The render harness, minus its page rendering, loading the patched copy ──
$harness = file_get_contents($root . '/tests/render_test.php');
$cut = strpos($harness, '// ── Render every admin page');
if ($cut !== false) {
    $harness = substr($harness, 0, $cut);
}
$harness = preg_replace('/^\s*declare\(strict_types=1\);\s*$/m', '', $harness);
$harness = preg_replace('/\$root = isset\(\$argv.*?\n\}/s', '$root = ' . var_export($root, true) . ';', $harness, 1);
$harness = preg_replace("/define\('ABSPATH',[^\n]*\n/", '', $harness);
$harness = preg_replace("/define\('WP_CONTENT_DIR',[^\n]*\n/", '', $harness);
$harness = str_replace(
    "\$modules = glob(\$root . '/inc/*.php');",
    "\$modules = array_map(function (\$f) { return basename(\$f) === 'redis-object-cache.php' ? " . var_export($patched, true) . " : \$f; }, glob(\$root . '/inc/*.php'));",
    $harness,
    $swapped
);
if ($swapped !== 1) {
    fwrite(STDERR, "could not point the harness at the patched module\n");
    exit(2);
}

// The harness's option stubs do not store anything; this test needs a real store.
foreach (array('get_option', 'update_option') as $fn) {
    $harness = preg_replace('/function\s+' . $fn . '\s*\(/', 'function ' . $fn . '__harness(', $harness, 1, $n);
    if ($n !== 1) {
        fwrite(STDERR, "could not displace the harness's $fn()\n");
        exit(2);
    }
}
$GLOBALS['__options'] = array();
function get_option($key = null, $default = false) {
    return array_key_exists($key, $GLOBALS['__options']) ? $GLOBALS['__options'][$key] : $default;
}
function update_option($key, $value, $autoload = null) {
    $GLOBALS['__options'][$key] = $value;
    return true;
}

$GLOBALS['__order'] = array();
$GLOBALS['__cfg_ok'] = true;
function ccm_tools_redis_extension_available() { return true; }
function ccm_tools_redis_check_connection() { return array('connected' => true, 'error' => ''); }
function ccm_tools_redis_add_config($config) {
    $GLOBALS['__order'][] = array('config', file_exists(WP_CONTENT_DIR . '/object-cache.php'));
    return $GLOBALS['__cfg_ok']
        ? array('success' => true, 'message' => 'written')
        : array('success' => false, 'message' => 'wp-config.php file is not writable.');
}

$tmp = $fixture . '/harness.php';
file_put_contents($tmp, $harness);
ob_start();
require $tmp;
ob_end_clean();

if (!function_exists('ccm_tools_redis_install_dropin')) {
    fwrite(STDERR, "redis module did not load\n");
    exit(2);
}

// ── Harness ──────────────────────────────────────────────────────
$failures = 0;
function check(string $label, bool $pass, string $detail = ''): void {
    global $failures;
    if ($pass) {
        printf("  ok   %s\n", $label);
        return;
    }
    $failures++;
    printf("  FAIL %-62s %s\n", $label, $detail);
}

$dropin  = WP_CONTENT_DIR . '/object-cache.php';
$bundled = file_get_contents($root . '/assets/object-cache.php');
function reset_site(bool $enabled = false): void {
    global $dropin;
    @unlink($dropin);
    foreach (glob(WP_CONTENT_DIR . '/object-cache-backup-*.php') ?: array() as $f) { @unlink($f); }
    $GLOBALS['__options']['ccm_tools_redis_settings'] = array('key_salt' => 'site_ab12cd34_', 'database' => 5, 'enabled' => $enabled);
    $GLOBALS['__order'] = array();
    $GLOBALS['__cfg_ok'] = true;
}
function enabled_flag(): bool {
    $s = get_option('ccm_tools_redis_settings');
    return is_array($s) && !empty($s['enabled']);
}

printf("Redis enable: wp-config.php before the drop-in\n\n");

// 1. A fresh enable writes config while no drop-in exists yet.
reset_site();
$r = ccm_tools_redis_install_dropin(true);
check('fresh enable succeeds', !empty($r['success']), (string) ($r['message'] ?? ''));
check('wp-config.php was written', count($GLOBALS['__order']) === 1, count($GLOBALS['__order']) . ' config writes');
check('...while no drop-in existed yet', isset($GLOBALS['__order'][0]) && $GLOBALS['__order'][0][1] === false, 'drop-in was already live when the constants were written');
check('the drop-in is the bundled file, byte for byte', is_file($dropin) && file_get_contents($dropin) === $bundled);
check('the site is marked enabled', enabled_flag());

// 2. Replacing a foreign drop-in: config first, then the swap, with a backup.
reset_site();
file_put_contents($dropin, "<?php\n/* Plugin Name: Redis Object Cache Drop-In */\n");
$r = ccm_tools_redis_install_dropin(true);
check('replacing a foreign drop-in succeeds', !empty($r['success']), (string) ($r['message'] ?? ''));
check('...the foreign drop-in was backed up', count(glob(WP_CONTENT_DIR . '/object-cache-backup-*.php') ?: array()) === 1);
check('...and replaced by ours', is_file($dropin) && file_get_contents($dropin) === $bundled);

// 3. wp-config.php cannot be written and no salt is in force: refuse.
reset_site();
$GLOBALS['__cfg_ok'] = false;
$r = ccm_tools_redis_install_dropin(true);
check('unwritable wp-config refuses the enable', empty($r['success']), 'reported success');
check('...no drop-in was installed', !file_exists($dropin), 'an unconfigured drop-in is live');
check('...and the site is not left marked enabled', !enabled_flag());

// 4. Self-heal of a missing drop-in on an enabled site: config first.
reset_site(true);
$r = ccm_tools_redis_refresh_dropin(true);
check('refresh installs a missing drop-in', !empty($r['changed']), (string) ($r['message'] ?? ''));
check('...wp-config.php synced while no drop-in existed', isset($GLOBALS['__order'][0]) && $GLOBALS['__order'][0][1] === false, 'drop-in was written before the config sync');

// 5. ...and if that sync fails with no salt in force, it does not install.
reset_site(true);
$GLOBALS['__cfg_ok'] = false;
$r = ccm_tools_redis_refresh_dropin(true);
check('refresh with unwritable wp-config leaves it missing', !file_exists($dropin), 'an unconfigured drop-in is live');

// ── Tidy up ──────────────────────────────────────────────────────
$rmtree = function ($dir) use (&$rmtree) {
    foreach (glob($dir . '/{,.}[!.,!..]*', GLOB_BRACE) ?: array() as $f) {
        is_dir($f) ? $rmtree($f) : @unlink($f);
    }
    @rmdir($dir);
};
$rmtree($fixture);

printf("\n");
if ($failures) {
    printf("%d check(s) failed\n", $failures);
    exit(1);
}
printf("the drop-in never goes live before its constants are in wp-config.php\n");
