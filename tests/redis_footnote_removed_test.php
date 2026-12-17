<?php
/**
 * The Redis drop-in must never append anything to page output.
 *
 * Up to v8.15.5 the drop-in printed an HTML comment with hit/miss counts and
 * Redis timing on shutdown, and it did so unless WP_REDIS_DISABLE_COMMENT was
 * defined true. The settings screen defaulted the switch off, but a site that
 * never had that constant written got the footnote on every page. It was
 * removed in v8.16.0 and should not come back by accident.
 *
 * This loads the real drop-in with WP_REDIS_DISABLE_COMMENT defined FALSE (the
 * old "show it" setting), records every hook it registers, fires them under an
 * output buffer, and fails if anything at all comes out.
 *
 * Run:  php tests/redis_footnote_removed_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);

define('ABSPATH', $root . '/');
define('WP_REDIS_DISABLE_COMMENT', false);

$GLOBALS['__hooks'] = array();
function is_multisite() { return false; }
function add_action($h, $c, $p = 10, $a = 1) {
    $GLOBALS['__hooks'][] = array($h, $c);
    return true;
}
function add_filter($h, $c, $p = 10, $a = 1) { return add_action($h, $c, $p, $a); }

$ccm_log = tempnam(sys_get_temp_dir(), 'ccm_fn_');
ini_set('error_log', $ccm_log);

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

printf("Redis drop-in: no HTML footnote\n\n");

$cache = new CCM_Redis_Object_Cache();
// Some traffic, so a footnote would have numbers to print.
$cache->set('k', 'v', 'default');
$cache->get('k', 'default');
$cache->get('missing', 'default');

$shutdown = array_filter($GLOBALS['__hooks'], function ($h) { return $h[0] === 'shutdown'; });
check('nothing is hooked to shutdown', count($shutdown) === 0, count($shutdown) . ' shutdown hook(s) registered');

ob_start();
foreach ($GLOBALS['__hooks'] as $h) {
    if (is_callable($h[1])) {
        call_user_func($h[1]);
    }
}
$out = ob_get_clean();
check('firing every hook it registered prints nothing', $out === '', 'printed ' . var_export(substr($out, 0, 120), true));

check('the class has no footnote method', !method_exists($cache, 'output_footnote'), 'output_footnote() still exists');

$src = (string) file_get_contents($root . '/assets/object-cache.php');
check('the drop-in source carries no page-output comment', strpos($src, '<!-- CCM Redis') === false, 'found "<!-- CCM Redis" in assets/object-cache.php');
check('the drop-in no longer reads WP_REDIS_DISABLE_COMMENT', strpos($src, 'WP_REDIS_DISABLE_COMMENT') === false, 'constant still consulted');

@unlink($ccm_log);

printf("\n");
if ($failures) {
    printf("%d check(s) failed\n", $failures);
    exit(1);
}
printf("the drop-in adds nothing to page output\n");
