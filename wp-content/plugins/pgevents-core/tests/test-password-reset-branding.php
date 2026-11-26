<?php
/** Standalone: php tests/test-password-reset-branding.php. No WP bootstrap, DB, HTTP or mail. */
define('ABSPATH', dirname(__DIR__, 4) . '/');
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/class-wp-error.php';
function is_wp_error($v) { return $v instanceof WP_Error; }
function is_rtl() { return $GLOBALS['rtl']; }
function home_url($p = '') { return 'https://example.invalid' . $p; }
function esc_url($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function esc_html($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function wp_kses_post($s) { return strip_tags($s, '<p><strong><a><br><em>'); }
function get_stylesheet_directory_uri() { return home_url('/theme'); }
function get_stylesheet_directory() { return ABSPATH . 'wp-content/themes/pgevents-pro'; }
function wp_enqueue_style(...$args) { $GLOBALS['styles'][] = $args; }
function get_theme_mod($n, $fallback = false) { return $GLOBALS['logo'] ?? $fallback; }
function wp_attachment_is_image($id) { return $id === 5; }
function wp_get_attachment_image_url($id, $size) { return $GLOBALS['logo_url']; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function __($text) { return apply_filters('gettext', $text, $text, 'default'); }
$rtl = true; $styles = []; $total = 0; $pagenow = 'wp-login.php';
function check($ok, $label) { if (!$ok) throw new Exception('FAIL: ' . $label); $GLOBALS['total']++; echo "PASS: $label\n"; }
$theme = ABSPATH . 'wp-content/themes/pgevents-pro/';
check(is_file($theme . 'inc/password-reset-branding.php'), 'Branding module exists');
require $theme . 'inc/password-reset-branding.php';
PGE_Password_Reset_Branding::register(); PGE_Password_Reset_Branding::register();
foreach ($wp_filter as $hook => $object) { check(count($object->callbacks[10]) === 1, 'Single registration: ' . $hook); }
foreach (['login', 'register', 'logout', 'confirm_admin_email', 'postpass', 'confirmaction'] as $action) {
    $_GET = ['error' => 'expiredkey', 'reset' => 'success']; $styles = [];
    do_action('login_enqueue_scripts');
    check(!$styles && apply_filters('login_message', 'original') === 'original' && apply_filters('login_headertext', 'WordPress') === 'WordPress' && apply_filters('login_errors', 'error') === 'error', 'Unrelated action unchanged: ' . $action);
}
foreach (['rp', 'resetpass', 'lostpassword', 'retrievepassword'] as $action) {
    $_GET = []; $styles = []; do_action('login_enqueue_scripts');
    check(count($styles) === 1 && str_ends_with($styles[0][1], '/assets/css/password-reset.css'), 'Scoped CSS: ' . $action);
    check(in_array('pge-password-reset', apply_filters('login_body_class', ['login']), true), 'Scoped class: ' . $action);
    check(apply_filters('login_headerurl', 'original') === home_url('/'), 'Safe brand destination: ' . $action);
}
$action = 'checkemail'; $_GET = ['checkemail' => 'registered'];
check(apply_filters('login_message', 'original') === 'original', 'Registration confirmation excluded');
$_GET = ['checkemail' => 'confirm'];
check(str_contains(apply_filters('login_messages', 'sent'), 'إذا كان البريد مرتبطًا بحساب'), 'Confirmation is conditional, not a delivery claim');
$action = 'rp'; $_GET = ['success' => '1', 'key' => 'secret', 'login' => 'sensitive'];
$message = apply_filters('login_message', 'core');
check(str_contains($message, 'تعيين كلمة المرور الجديدة') && !str_contains($message, 'بنجاح'), 'Query cannot manufacture success');
check(!str_contains($message, 'secret') && !str_contains($message, 'sensitive'), 'No key or identity in display');
check(apply_filters('login_display_language_dropdown', true) === false, 'Reset language selector hidden');
$action = 'lostpassword';
check(apply_filters('login_display_language_dropdown', true) === true, 'Other language selectors preserved');
$errors = new WP_Error('invalid_email', 'ACCOUNT EXISTS?'); $errors->add('transport', '<strong>SMTP failed</strong>');
$before = serialize($errors); do_action('lost_password', $errors); $display = apply_filters('login_errors', 'original');
check(!str_contains($display, 'ACCOUNT EXISTS?') && str_contains($display, 'إذا كان البريد مرتبطًا بحساب'), 'Lookup code becomes neutral');
check(str_contains($display, '<strong>SMTP failed</strong>'), 'Mixed operational error preserved');
check(serialize($errors) === $before, 'Core error object unchanged');
$errors->add('late_failure', 'Late operational failure');
check(str_contains(apply_filters('login_errors', ''), 'Late operational failure'), 'Late Core errors remain visible');
foreach (['pge_password_request_limited', 'pge_password_request_unavailable', 'retrieve_password_email_failure', 'no_password_reset', 'empty_username'] as $code) {
    do_action('lost_password', new WP_Error($code, 'Operational error ' . $code));
    check(str_contains(apply_filters('login_errors', ''), 'Operational error ' . $code), 'Preserve: ' . $code);
}
foreach (['expiredkey', 'invalidkey'] as $code) {
    do_action('lost_password', new WP_Error($code, 'Untrusted definitive claim'));
    $display = apply_filters('login_errors', '');
    check(!str_contains($display, 'Untrusted definitive claim') && str_contains($display, 'إذا انتهت'), 'No definitive security claim from redirect code: ' . $code);
    check(!str_contains($display, '<a') && !str_contains($display, 'secret'), 'Core retry form owns the sole action; no duplicate or sensitive links: ' . $code);
}
$action = 'resetpass';
check(apply_filters('gettext', 'translated', 'Generate Password', 'default') === 'توليد كلمة مرور قوية', 'Core generate label');
check(apply_filters('gettext', 'translated', 'New password', 'default') === 'كلمة المرور الجديدة', 'Core field label');
check(apply_filters('gettext', 'foreign', 'New password', 'other') === 'foreign', 'Other translation domains preserved');
check(str_contains(apply_filters('password_hint', 'core hint'), '12'), 'Recommendation only');
$rtl = false;
check(apply_filters('gettext', 'English', 'New password', 'default') === 'English', 'LTR translations preserved'); $rtl = true;
$logo = 5; $logo_url = 'https://external.invalid/logo.png';
check(apply_filters('login_headertext', 'old') === 'حلوة', 'External logo not loaded');
$logo_url = home_url('/uploads/logo.png');
check(str_contains(apply_filters('login_headertext', 'old'), '<img') && str_contains(apply_filters('login_headertext', 'old'), 'alt="حلوة"'), 'Existing same-origin logo accessible');
$logo = 0;
$_SERVER['REQUEST_METHOD'] = 'GET'; do_action('after_password_reset');
check(!str_contains(apply_filters('login_message', ''), 'تم تعيين كلمة المرور بنجاح!'), 'GET cannot enable success');
$_SERVER['REQUEST_METHOD'] = 'POST'; do_action('after_password_reset');
$success = apply_filters('login_message', 'core success');
check(str_contains($success, 'تم تعيين كلمة المرور بنجاح!') && str_contains($success, 'role="status"'), 'Success follows Core event');
check(str_contains($success, 'https://example.invalid/login/') && !str_contains($success, 'key='), 'Success has clean custom login link');
$action = 'login'; check(apply_filters('login_message', 'admin') === 'admin', 'Success flag cannot affect admin login');
$action = 'rp'; $pagenow = 'index.php';
check(apply_filters('login_message', 'frontend') === 'frontend' && apply_filters('gettext', 'unchanged', 'New password', 'default') === 'unchanged', 'Frontend remains untouched even with matching global action');
$pagenow = 'wp-login.php';
$css = file_get_contents($theme . 'assets/css/password-reset.css');
foreach (['#B83F58', '#9E344A', '700px', 'Cairo', ':focus-visible', '@media', '.rtl', 'pge-password-reset'] as $token) { check(str_contains($css, $token), 'CSS contract: ' . $token); }
check(!preg_match('/https?:|@import|@font-face/', $css), 'No remote resources in CSS');
check(!preg_match('/#login_error[^}]*display\s*:\s*none/s', $css), 'Errors not hidden');
$source = file_get_contents($theme . 'inc/password-reset-branding.php');
check(!preg_match('/\b(reset_password|check_password_reset_key|get_password_reset_key|retrieve_password|wp_mail|wp_set_auth_cookie|setcookie|error_log|update_option)\s*\(/', $source), 'No lifecycle replacement, authentication, persistence, mail or logging');
check(!str_contains($source, '<form') && !str_contains($source, 'name="rp_key"'), 'Core form and hidden fields remain owned by Core');
$core = file_get_contents(ABSPATH . 'wp-login.php');
foreach (["wp_enqueue_script( 'user-profile' )", 'id="pass-strength-result"', 'wp-hide-pw', 'wp-generate-pw', "check_password_reset_key( \$rp_key, \$rp_login )"] as $token) { check(str_contains($core, $token), 'Installed Core contract: ' . $token); }
check(str_contains(file_get_contents($theme . 'functions.php'), "inc/password-reset-branding.php"), 'Theme bootstrap includes module');
foreach (['lostpassword', 'retrievepassword'] as $action) {
    check(apply_filters('register', '<a>Register</a>') === '' && apply_filters('login_link_separator', ' | ') === '', 'Recovery registration display and separator removed: ' . $action);
    check(apply_filters('gettext', '', 'Username or Email Address', 'default') === 'البريد الإلكتروني أو اسم المستخدم', 'Recovery field label: ' . $action);
    check(apply_filters('gettext', '', 'Get New Password', 'default') === 'إرسال رابط كلمة المرور', 'Recovery submit label: ' . $action);
    $instruction = __('Please enter your username or email address. You will receive an email message with instructions on how to reset your password.');
    check(str_contains(apply_filters('login_message', '<div class="notice notice-info"><p>' . $instruction . '</p></div>'), '<p class="pge-reset-description">' . $instruction), 'Only ordinary instructions become plain text: ' . $action);
    $operational = '<div class="notice notice-error"><p>Transport failed</p></div>';
    check(str_contains(apply_filters('login_message', $operational), $operational), 'Other notice markup preserved: ' . $action);
    check(str_contains(apply_filters('login_site_html_link', 'old'), 'الانتقال إلى حلوة'), 'Scoped home navigation: ' . $action);
}
foreach (['login', 'register', 'logout', 'checkemail'] as $action) {
    $_GET = ['checkemail' => 'registered'];
    check(apply_filters('register', 'registration') === 'registration' && apply_filters('login_link_separator', ' | ') === ' | ' && apply_filters('login_site_html_link', 'home') === 'home', 'Navigation filters isolated: ' . $action);
}
$action = 'resetpass';
check(str_contains($success, 'pge-reset-success-icon') && str_contains($success, 'aria-hidden="true"'), 'Decorative local success icon');
check(substr_count($success, '<a ') === 1 && !str_contains($success, 'core success'), 'One success CTA without duplicate Core message');
check(str_contains($css, 'flex-direction: column') && !str_contains($css, 'order: -'), 'Reset buttons follow Core DOM and keyboard order');
check(str_contains($css, 'margin: 8px 0 0') && str_contains($css, '#login h2') && str_contains($css, 'font-family: inherit'), 'Strength gap and inherited heading font');
check(str_contains($css, '.language-switcher') && str_contains($css, '#language-switcher'), 'Language selector styled without hiding it');
check(apply_filters('login_display_language_dropdown', true) === false, 'Reset language hiding unchanged');
$action = 'lostpassword'; check(apply_filters('login_display_language_dropdown', true) === true, 'Recovery language change remains available');

echo "TOTAL: $total passed\n";
