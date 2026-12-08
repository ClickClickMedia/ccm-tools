<?php
/**
 * PNG photos must be encoded lossy; logos and flat graphics stay lossless.
 *
 * bioglowskinclinic.com.au, 2026-12-08: every PNG became lossless WebP, so
 * photos exported as PNG came out about half their PNG size instead of about
 * a tenth. 242 files were 21.7 MB lossless and 2.1 MB lossy at quality 80,
 * and the mobile PageSpeed score went from 50 to 87 once they were re-encoded.
 *
 * Measured on real files (ImageMagick, q85): logo 476x98 lossless 9.4 KB vs
 * lossy 13.7 KB; icon 300x300 16.3 KB vs 13.8 KB; photo 375x666 180 KB vs
 * 14.6 KB; photo 1305x1206 1.71 MB vs 228 KB. Colour count alone cannot tell
 * them apart (the anti-aliased logo has 1201 colours), so mid-size PNGs are
 * encoded both ways and lossy is kept only when it saves 20% or more.
 *
 * Run:  php tests/webp_png_mode_test.php
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
function add_action(...$a) { return true; }
function add_filter(...$a) { return true; }
function __($s, $d = null) { return $s; }

$source = file_get_contents(dirname(__DIR__) . '/inc/webp-converter.php');
require dirname(__DIR__) . '/inc/webp-converter.php';

$pass = 0; $fail = 0;
function check($label, $got, $want) {
    global $pass, $fail;
    if ($got === $want) { $pass++; return; }
    $fail++;
    echo "FAIL  $label: got " . var_export($got, true) . ", want " . var_export($want, true) . "\n";
}

// [format, quality, unique colours, pixels, want mode, label]
$modes = array(
    array('png',  85, 35923,  249750,  'compare',  'PNG photo 375x666 -> compare'),
    array('png',  85, 1201,   46648,   'compare',  'anti-aliased logo -> compare (colour count alone would call it a photo)'),
    array('PNG',  85, 349216, 1573830, 'compare',  'PNG photo 1305x1206, under 2 MP -> compare (format is case-insensitive)'),
    array('png',  85, 400000, 3000000, 'lossy',    'PNG over 2 MP with many colours -> lossy, no second encode'),
    array('png',  85, 256,    3000000, 'lossless', 'PNG at exactly 256 colours -> lossless'),
    array('png',  85, 12,     40000,   'lossless', 'flat PNG graphic -> lossless'),
    array('gif',  85, 64,     40000,   'lossless', 'GIF (palette) -> lossless'),
    array('png',  85, -1,     40000,   'lossless', 'PNG with unknown colour count -> lossless, the old behaviour'),
    array('png',  95, 180000, 250000,  'lossless', 'quality 95 is always lossless'),
    array('jpeg', 85, -1,     2000000, 'lossy',    'JPEG -> lossy'),
    array('jpeg', 100, -1,    2000000, 'lossless', 'JPEG at quality 100 -> lossless, as before'),
    array('webp', 85, -1,     2000000, 'lossy',    'anything else -> lossy'),
);
foreach ($modes as $m) {
    check($m[5], ccm_tools_webp_encode_mode($m[0], $m[1], $m[2], $m[3]), $m[4]);
}

// [lossy bytes, lossless bytes, want lossless, label] - the real measurements above.
$picks = array(
    array(13724,  9350,    true,  'logo: lossless is smaller -> keep lossless'),
    array(13846,  16264,   true,  'icon: lossy saves only 15% -> keep lossless'),
    array(14638,  180202,  false, 'photo: lossy is 8% of lossless -> keep lossy'),
    array(227900, 1714380, false, 'large photo: lossy is 13% of lossless -> keep lossy'),
    array(81,     100,     true,  '19% saving is not enough -> lossless'),
    array(80,     100,     false, 'exactly 20% saving -> lossy'),
    array(0,      100,     true,  'lossy encode failed -> lossless'),
    array(100,    0,       false, 'lossless encode failed -> lossy'),
);
foreach ($picks as $p) {
    check($p[3], ccm_tools_webp_prefer_lossless($p[0], $p[1]), $p[2]);
}

// The encoder must use the decision, not the old blanket PNG/GIF rule.
$fn_start = strpos($source, 'function ccm_tools_webp_convert_with_imagick(');
$fn_end   = strpos($source, 'function ccm_tools_webp_convert_with_gd(');
$imagick_fn = ($fn_start !== false && $fn_end !== false) ? substr($source, $fn_start, $fn_end - $fn_start) : '';
check('imagick encoder found', $imagick_fn !== '', true);
check('imagick encoder calls ccm_tools_webp_encode_mode()', strpos($imagick_fn, 'ccm_tools_webp_encode_mode(') !== false, true);
check('imagick encoder calls ccm_tools_webp_prefer_lossless()', strpos($imagick_fn, 'ccm_tools_webp_prefer_lossless(') !== false, true);
check('imagick encoder counts colours', strpos($imagick_fn, 'getImageColors()') !== false, true);
check('blanket "$is_lossless_source" rule is gone', strpos($imagick_fn, '$is_lossless_source') === false, true);

echo ($fail ? "FAILED" : "OK") . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
