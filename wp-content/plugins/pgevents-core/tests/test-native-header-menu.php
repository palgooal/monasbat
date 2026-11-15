<?php
/** Run: php tests/test-native-header-menu.php
 * Isolated template test, real core menu walker, fixture menu lookup. No DB/HTTP.
 */
define('ABSPATH', dirname(__DIR__, 4) . '/');
require ABSPATH . 'wp-includes/class-wp-walker.php';
require ABSPATH . 'wp-includes/class-walker-nav-menu.php';
function apply_filters($hook, $value, ...$args) { return $value; }
function get_privacy_policy_url() { return ''; }
function esc_attr($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function esc_html($s) { return esc_attr($s); }
function esc_url($s) { return esc_attr($s); }
function home_url($s) { return 'https://example.test' . $s; }
function pge_is_native_home_preview() { return $GLOBALS['preview']; }
function add_query_arg($key, $value, $url) { return $url . '?' . $key . '=' . $value; }
function is_user_logged_in() { return $GLOBALS['logged']; }
function wp_login_url($url) { return '/login/?redirect_to=' . urlencode($url); }
function wp_logout_url($url) { return '/logout/'; }
function wp_unique_id($prefix) { static $id = 0; return $prefix . ++$id; }
function wp_get_current_user() { return new class { public $display_name = 'مدير'; public $user_login = 'admin'; function exists() { return true; } }; }
function wp_nav_menu($args) {
    $GLOBALS['args'] = $args;
    if (!$GLOBALS['items']) return false;
    $walker = new Walker_Nav_Menu();
    $settings = (object) array_merge(['before'=>'','after'=>'','link_before'=>'','link_after'=>''], $args);
    return '<ul class="' . esc_attr($args['menu_class']) . '">' . $walker->walk($GLOBALS['items'], $args['depth'], $settings) . '</ul>';
}
$theme = ABSPATH . 'wp-content/themes/pgevents-pro/';
$count = 0;
function check($ok, $label) { global $count; if (!$ok) throw new RuntimeException($label); ++$count; }
function render_header() { global $theme; ob_start(); include $theme . 'template-parts/home-native/header.php'; return ob_get_clean(); }
function item($id, $title, $url, $parent = 0) {
    return (object)['ID'=>$id,'db_id'=>$id,'menu_item_parent'=>$parent,'title'=>$title,'url'=>$url,'classes'=>[], 'current'=>false,'target'=>'','xfn'=>'','attr_title'=>''];
}
function __($s, $domain) { return $s; }
function add_theme_support($s) {}
function register_nav_menus($locations) { $GLOBALS['locations'] = $locations; }
$source = file_get_contents($theme . 'functions.php');
$start = strpos($source, 'function pgevents_setup()');
$end = strpos($source, "add_action('after_setup_theme'", $start);
eval(substr($source, $start, $end - $start));
pgevents_setup();
check($locations === ['primary'=>'Main Menu','hilwah_native_header'=>'Hilwah Native Header'], 'locations');
$preview = false; $logged = false;
foreach ([false, []] as $items) {
    $html = render_header();
    check(str_contains($html, '<li><a href="#hilwah-features">') && str_contains($html, '<li><a href="#hilwah-packages">'), 'unassigned/empty fallback');
    check($args === ['theme_location'=>'hilwah_native_header','container'=>false,'fallback_cb'=>false,'depth'=>1,'echo'=>false,'menu_class'=>'pge-native-home-header__menu'], 'WordPress contract');
}
$items = [item(1,'الأول','#hilwah-packages'),item(2,'داخلي','https://example.test/about/'),item(3,'خارجي','https://example.org/'),item(4,'فرعي مخفي','#child',1)];
$items[2]->target = '_blank'; $items[2]->xfn = 'noopener';
$html = render_header();
check(strpos($html,'الأول') < strpos($html,'داخلي') && strpos($html,'داخلي') < strpos($html,'خارجي'), 'order');
check(!str_contains($html,'فرعي مخفي') && !str_contains($html,'sub-menu'), 'real core walker depth');
foreach (['href="#hilwah-packages"','href="https://example.test/about/"','href="https://example.org/"','target="_blank"','rel="noopener"'] as $attr) check(str_contains($html,$attr), $attr);
check(!str_contains($html,'href="#hilwah-features"'), 'no fallback with real items');
$preview = true; $logged = true; $html = render_header();
foreach (['pge_native_home_preview=1','https://example.test/dashboard/','href="/logout/"','data-pge-account-trigger','data-pge-native-menu-toggle','aria-controls="pge-native-home-navigation"','ابدأ الآن'] as $part) check(str_contains($html,$part), 'preserved ' . $part);
echo "PASS $count checks (isolated fixtures + real WordPress Walker_Nav_Menu; not browser/DB)\n";
