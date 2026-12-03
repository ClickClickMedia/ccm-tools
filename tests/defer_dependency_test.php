<?php
/**
 * Defer JS / Delay JS must never hold back a script that something running
 * earlier depends on.
 *
 * safetymits.com, 2026-12-03: every page threw "Uncaught TypeError:
 * (0 , w.default) is not a function" from a11y.min.js and wp.a11y was never
 * defined. wp-a11y depends on wp-dom-ready. Defer JS deferred wp-dom-ready,
 * but kept wp-a11y blocking (it is on the always-exclude list), so wp-a11y
 * ran first and found no domReady. Gravity Forms depends on wp-a11y, so every
 * site with Gravity Forms and Defer JS on has the same error.
 *
 * Each script was judged on its own; nothing looked at what depends on it.
 * This drives the real filters against a fake WP_Scripts registry.
 *
 * Run:  php tests/defer_dependency_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
define('ABSPATH', __DIR__ . '/');

// ── Minimal WordPress ──

$GLOBALS['__settings']  = array();
$GLOBALS['__logged_in'] = false;

function add_action(...$a) { return true; }
function add_filter(...$a) { return true; }
function apply_filters($tag, $v, ...$a) { return $v; }
function __($s, $d = null) { return $s; }
function get_option($k, $d = false) { return 'ccm_tools_perf_settings' === $k ? $GLOBALS['__settings'] : $d; }
function update_option($k, $v) { return true; }
function wp_parse_args($a, $d) { return array_merge($d, (array) $a); }
function is_user_logged_in() { return $GLOBALS['__logged_in']; }
function is_admin() { return false; }

class WP_Scripts {
    public $registered = array();
    public $done = array();
    public $to_do = array();
    public $in_footer = array();
    public function get_data($handle, $key) {
        return $this->registered[$handle]->extra[$key] ?? false;
    }
}

require $root . '/inc/performance-optimizer.php';

/**
 * Fresh registry. $scripts: handle => [src, deps, extra]. $printing: the handles
 * on the page this request (split across done / to_do / in_footer to prove all
 * three are read).
 */
function reset_scripts(array $scripts, array $printing) {
    $wp = new WP_Scripts();
    foreach ($scripts as $h => $s) {
        $wp->registered[$h] = (object) array(
            'handle' => $h,
            'src'    => $s[0],
            'deps'   => $s[1] ?? array(),
            'extra'  => $s[2] ?? array(),
        );
    }
    $n = count($printing);
    $wp->done      = array_slice($printing, 0, intdiv($n, 3));
    $wp->to_do     = array_slice($printing, intdiv($n, 3), intdiv($n, 3));
    $wp->in_footer = array_slice($printing, 2 * intdiv($n, 3));
    $GLOBALS['wp_scripts'] = $wp;
}

function settings(array $s) {
    $GLOBALS['__settings'] = $s;
    ccm_tools_perf_clear_settings_cache();
}

function tag_for($h) {
    $src = $GLOBALS['wp_scripts']->registered[$h]->src;
    return '<script src="' . $src . '" id="' . $h . '-js"></script>';
}

function deferred($h) {
    return false !== strpos(ccm_tools_perf_defer_js(tag_for($h), $h, $GLOBALS['wp_scripts']->registered[$h]->src), ' defer ');
}

function delayed($h) {
    return false !== strpos(ccm_tools_perf_delay_js(tag_for($h), $h, $GLOBALS['wp_scripts']->registered[$h]->src), 'ccmdelay/javascript');
}

$pass = 0; $fail = 0;
function check($label, $got, $want) {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok    $label\n"; }
    else { $fail++; echo "  FAIL  $label (got " . var_export($got, true) . ', want ' . var_export($want, true) . ")\n"; }
}

$u = 'https://example.com/wp-includes/js/dist/';

// ── Defer JS ──

settings(array('defer_js' => true, 'defer_js_excludes' => array('jquery-core', 'jquery-migrate')));

echo "The Safety Mits shape: wp-a11y stays blocking, so wp-dom-ready must too\n";
reset_scripts(array(
    'wp-dom-ready'     => array($u . 'dom-ready.min.js'),
    'wp-hooks'         => array($u . 'hooks.min.js'),
    'wp-i18n'          => array($u . 'i18n.min.js', array('wp-hooks'), array('after' => array('x'))),
    'wp-a11y'          => array($u . 'a11y.min.js', array('wp-dom-ready', 'wp-i18n')),
    'gform_gravityforms' => array('https://example.com/gf.js', array('jquery', 'wp-a11y')),
    'jquery'           => array(false, array('jquery-core')),
    'jquery-core'      => array('https://example.com/jquery.js'),
), array('jquery-core', 'jquery', 'wp-dom-ready', 'wp-hooks', 'wp-i18n', 'wp-a11y', 'gform_gravityforms'));
check('wp-dom-ready not deferred', deferred('wp-dom-ready'), false);
check('wp-a11y not deferred', deferred('wp-a11y'), false);
check('gform_gravityforms still deferred', deferred('gform_gravityforms'), true);

echo "Nothing blocking depends on it: still deferred\n";
reset_scripts(array(
    'lib' => array('https://example.com/lib.js'),
    'app' => array('https://example.com/app.js', array('lib')),
), array('lib', 'app'));
check('lib deferred', deferred('lib'), true);
check('app deferred', deferred('app'), true);

echo "A blocking script reaches it through an alias and a middle script\n";
reset_scripts(array(
    'core-lib' => array('https://example.com/core.js'),
    'middle'   => array('https://example.com/middle.js', array('core-lib')),
    'bundle'   => array(false, array('middle')),
    'inline'   => array('https://example.com/inline.js', array('bundle'), array('before' => array('var x=1;'))),
), array('core-lib', 'middle', 'bundle', 'inline'));
check('core-lib not deferred', deferred('core-lib'), false);
check('middle not deferred', deferred('middle'), false);

echo "A blocking dependent that is registered but not on the page does not count\n";
reset_scripts(array(
    'lib'   => array('https://example.com/lib.js'),
    'other' => array('https://example.com/other.js', array('lib'), array('after' => array('x'))),
    'app'   => array('https://example.com/app.js', array('lib')),
), array('lib', 'app'));
check('lib deferred', deferred('lib'), true);

echo "The site's own Defer JS excludes keep their dependencies blocking\n";
settings(array('defer_js' => true, 'defer_js_excludes' => array('my-app')));
reset_scripts(array(
    'my-lib' => array('https://example.com/my-lib.js'),
    'my-app' => array('https://example.com/my-app.js', array('my-lib')),
), array('my-lib', 'my-app'));
check('my-lib not deferred', deferred('my-lib'), false);
check('my-app not deferred', deferred('my-app'), false);
settings(array('defer_js' => true, 'defer_js_excludes' => array('jquery-core', 'jquery-migrate')));

echo "A dependent WordPress already defers is not blocking; an async one is\n";
reset_scripts(array(
    'lib'  => array('https://example.com/lib.js'),
    'w'    => array('https://example.com/w.js', array('lib'), array('strategy' => 'defer')),
), array('lib', 'w'));
check('lib deferred (dependent is defer)', deferred('lib'), true);
reset_scripts(array(
    'lib'  => array('https://example.com/lib.js'),
    'a'    => array('https://example.com/a.js', array('lib'), array('strategy' => 'async')),
), array('lib', 'a'));
check('lib not deferred (dependent is async)', deferred('lib'), false);

// ── Delay JS ──

settings(array('delay_js' => true, 'delay_js_excludes' => array()));

echo "Delay JS: a script that is not delayed holds its dependencies back too\n";
reset_scripts(array(
    'wp-dom-ready' => array($u . 'dom-ready.min.js'),
    'wp-a11y'      => array($u . 'a11y.min.js', array('wp-dom-ready')),
    'widget'       => array('https://example.com/widget.js', array('wp-a11y')),
), array('wp-dom-ready', 'wp-a11y', 'widget'));
check('wp-dom-ready not delayed', delayed('wp-dom-ready'), false);
check('widget still delayed', delayed('widget'), true);

echo "Delay JS: a delayed chain is still delayed\n";
reset_scripts(array(
    'lib' => array('https://example.com/lib.js'),
    'app' => array('https://example.com/app.js', array('lib')),
), array('lib', 'app'));
check('lib delayed', delayed('lib'), true);

echo "Delay JS: an excluded dependent keeps its dependency running\n";
settings(array('delay_js' => true, 'delay_js_excludes' => array('analytics')));
reset_scripts(array(
    'lib'       => array('https://example.com/lib.js'),
    'analytics' => array('https://example.com/analytics.js', array('lib')),
), array('lib', 'analytics'));
check('lib not delayed', delayed('lib'), false);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
