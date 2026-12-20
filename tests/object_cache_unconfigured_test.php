<?php
/**
 * With no WP_CACHE_KEY_SALT the drop-in must not touch Redis at all.
 *
 * A request reads wp-config.php at the very start of boot and loads the
 * drop-in a few milliseconds later. When Redis is being enabled, a request
 * can read wp-config.php just BEFORE the constants are written and reach the
 * drop-in just AFTER it appears - whatever order the plugin writes them in.
 * Up to v8.16.0 that request connected to database 0 with no salt and wrote
 * unsalted keys there (reproduced on riktest under load, 2026-12-21).
 *
 * So the drop-in itself refuses: no salt, no connection, and WordPress is told
 * there is no persistent cache so that request's transients go to the options
 * table instead of being silently dropped. The in-request cache still works.
 *
 * Run:  php tests/object_cache_unconfigured_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);

define('ABSPATH', $root . '/');
// Deliberately NO WP_CACHE_KEY_SALT and NO WP_REDIS_DATABASE.

$GLOBALS['__ext_cache_calls'] = array();
function is_multisite() { return false; }
function add_action($h, $c, $p = 10, $a = 1) { return true; }
function wp_using_ext_object_cache($using = null) {
    if ($using !== null) {
        $GLOBALS['__ext_cache_calls'][] = (bool) $using;
    }
    return true;
}

$ccm_log = tempnam(sys_get_temp_dir(), 'ccm_uc_');
ini_set('error_log', $ccm_log);

/** A phpredis stand-in that only records being used. */
class Redis {
    const OPT_SERIALIZER = 1;
    const OPT_COMPRESSION = 7;
    const SERIALIZER_PHP = 1;
    const COMPRESSION_NONE = 0;
    public static $constructed = 0;
    public static $calls = array();
    public function __construct() { self::$constructed++; }
    public function __call($name, $args) { self::$calls[] = $name; return true; }
}

require $root . '/assets/object-cache.php';

$failures = 0;
function check(string $label, bool $pass, string $detail = ''): void {
    global $failures;
    if ($pass) {
        printf("  ok   %s\n", $label);
        return;
    }
    $failures++;
    printf("  FAIL %-58s %s\n", $label, $detail);
}

printf("Redis drop-in: unconfigured means hands off Redis\n\n");

wp_cache_init();
global $wp_object_cache;

check('no Redis connection was constructed', Redis::$constructed === 0, Redis::$constructed . ' Redis instance(s) created');
check('no Redis command was sent', Redis::$calls === array(), 'sent: ' . implode(', ', array_slice(Redis::$calls, 0, 5)));
check('WordPress was told there is no persistent cache', in_array(false, $GLOBALS['__ext_cache_calls'], true), 'wp_using_ext_object_cache(false) never called');

wp_cache_set('k', 'v', 'default');
check('the in-request cache still works', wp_cache_get('k', 'default') === 'v');
check('...and still nothing reached Redis', Redis::$constructed === 0 && Redis::$calls === array());

@unlink($ccm_log);

printf("\n");
if ($failures) {
    printf("%d check(s) failed\n", $failures);
    exit(1);
}
printf("with no key salt the drop-in never connects, so nothing lands in a shared database\n");
