<?php
/** Run: php tests/test-account-entry-pages.php
 * Executes the real page templates with in-memory WP stubs, without bootstrapping
 * WordPress, a database, HTTP, or mail transport. Not a browser/session E2E test.
 */
define('ABSPATH', '/isolated/');
class WP_Error {
    private array $codes;
    public function __construct($codes, $message = '') { $this->codes = (array) $codes; }
    public function get_error_codes() { return $this->codes; }
    public function get_error_code() { return $this->codes[0]; }
}
class TestRedirect extends Exception {}
function home_url($path = '') { return 'https://example.test' . $path; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_verify_nonce($value, $action) { return $value === 'valid'; }
function wp_validate_redirect($url, $fallback) { return str_starts_with($url, home_url('/')) ? $url : $fallback; }
function wp_safe_redirect($url) { throw new TestRedirect($url); }
function is_user_logged_in() { return $GLOBALS['actor'] > 0; }
function get_queried_object_id() { return 6; }
function pge_is_elementor_built_page($id) { return false; }
function get_header() {}
function get_footer() {}
function esc_html($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return esc_attr($s); }
function wp_nonce_field($action, $name) { echo '<input type="hidden" name="'.esc_attr($name).'" value="valid">'; }
function wp_login_url($redirect = '') { return home_url('/login/'); }
function wp_lostpassword_url($redirect = '') { return home_url('/forgot-password/'); }
function wp_registration_url() { return home_url('/register/'); }
function add_query_arg($key, $value, $url) { return $url . '?' . urlencode($key) . '=' . urlencode($value); }
function is_ssl() { return true; }
function wp_signon($credentials, $secure) { $GLOBALS['signons']++; return $GLOBALS['signon_result'] ?? (object) ['ID' => 7]; }
function retrieve_password($email) { $GLOBALS['requests']++; return $GLOBALS['result']; }
function wp_mail() { throw new Exception('Real mail must never be called in this harness'); }
function wp_remote_request() { throw new Exception('HTTP forbidden'); }
function page($name, $post = [], $actor = 0, $get = []) {
    $GLOBALS['actor'] = $actor;
    $_POST = $post; $_GET = $get; $_REQUEST = array_merge($get, $post);
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    ob_start();
    try { include dirname(__DIR__, 3) . '/themes/pgevents-pro/page-' . $name . '.php'; }
    catch (TestRedirect $e) { ob_end_clean(); return 'REDIRECT:' . $e->getMessage(); }
    return ob_get_clean();
}
$total = 0;
function verify($condition, $label) {
    global $total; $total++;
    if (!$condition) { throw new Exception('FAIL: ' . $label); }
    echo 'PASS: ' . $label . "\n";
}
$GLOBALS['requests'] = 0; $GLOBALS['signons'] = 0; $GLOBALS['result'] = true;
$login = page('login');
verify(str_contains($login, 'أول دخول إلى حلوة؟') && str_contains($login, '>أنشئ كلمة مرور</a>'), 'Unified first-entry action');
verify(str_contains($login, 'نسيت كلمة المرور؟') && str_contains($login, 'أنشئ حسابك الآن'), 'Existing secondary paths retained');
$forgot = page('forgot-password');
verify($GLOBALS['requests'] === 0, 'GET never requests a reset key');
verify(str_contains($forgot, 'type="email"') && str_contains($forgot, 'dir="rtl"'), 'Email input and RTL');
verify(str_contains($forgot, 'aria-describedby="password-help"'), 'Input description association');
verify(str_contains($forgot, 'bg-primary') && str_contains($forgot, 'max-w-[560px]'), 'Shared responsive brand classes');
foreach (['login', 'forgot-password'] as $name) {
    foreach ([7, 88] as $actor) {
        verify(page($name, [], $actor) === 'REDIRECT:' . home_url('/dashboard/'), "$name keeps current authenticated actor $actor");
        verify($GLOBALS['actor'] === $actor, 'No account switching');
    }
}
$valid = ['pge_lost_nonce' => 'valid', 'user_login' => 'customer@example.test'];
$success = page('forgot-password', $valid);
verify($GLOBALS['requests'] === 1 && str_contains($success, 'إذا كان البريد مرتبطًا بحساب'), 'Valid request delegates to WordPress');
foreach (['invalid_email', 'invalidcombo'] as $code) {
    $GLOBALS['result'] = new WP_Error([$code]);
    verify(page('forgot-password', $valid) === $success, "$code has identical rendered response");
}
foreach ([['retrieve_password_email_failure'], ['no_password_reset'], ['invalid_email', 'database_failure']] as $codes) {
    $GLOBALS['result'] = new WP_Error($codes);
    $html = page('forgot-password', $valid);
    verify(str_contains($html, 'role="alert"') && !str_contains($html, 'فستصلك رسالة'), 'Operational/policy errors are not success');
}
$before = $GLOBALS['requests'];
verify(str_contains(page('forgot-password', array_merge($valid, ['pge_lost_nonce' => 'expired'])), 'انتهت الجلسة'), 'Expired request nonce');
verify(str_contains(page('forgot-password', array_merge($valid, ['user_login' => 'bad'])), 'بريد إلكتروني صالح'), 'Malformed email');
verify($GLOBALS['requests'] === $before, 'Invalid input/nonce cannot request a key');
$loginPost = ['pge_login_nonce' => 'valid', 'log' => 'customer@example.test', 'pwd' => 'test-only'];
verify(page('login', $loginPost) === 'REDIRECT:' . home_url('/dashboard/'), 'Existing user login still delegates to authentication');
verify(page('login', array_merge($loginPost, ['redirect_to' => 'https://untrusted.test/'])) === 'REDIRECT:' . home_url('/dashboard/'), 'Redirect validation still invoked');
verify(str_contains(page('login', array_merge($loginPost, ['pge_login_nonce' => 'expired'])), 'انتهت الجلسة'), 'Expired login nonce');
verify($GLOBALS['signons'] === 2, 'Expired login does not authenticate');
// Render real template states and verify field-specific error semantics.
function login_dom($html) {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    return new DOMXPath($doc);
}
$dom = login_dom($login);
verify($dom->query('//*[@aria-invalid]')->length === 0, 'Initial fields are not marked invalid');
verify($dom->query('//input[contains(@class,"placeholder:text-foreground/70")]')->length === 2, 'Both login placeholders use higher contrast');
verify($dom->query('//a[@href="https://example.test/forgot-password/"]')->length === 2, 'First-entry and recovery destinations retained');
$dom = login_dom(page('login', [], 0, ['loggedout' => 'true']));
verify($dom->query('//*[@role="status"]')->length === 1, 'Success uses status semantics');
$dom = login_dom(page('login', array_merge($loginPost, ['pwd' => ''])));
verify($dom->query('//*[@id="login-error" and @role="alert"]')->length === 1, 'Error has stable alert target');
verify($dom->query('//input[@id="pwd" and @aria-invalid="true" and @aria-describedby="login-error"]')->length === 1, 'Missing password associates its error');
verify($dom->query('//input[@id="log" and @aria-invalid]')->length === 0, 'Provided login is not incorrectly marked missing');
$dom = login_dom(page('login', array_merge($loginPost, ['log' => ''])));
verify($dom->query('//input[@id="log" and @aria-invalid="true"]')->length === 1 && $dom->query('//input[@id="pwd" and @aria-invalid]')->length === 0, 'Missing login only marks login invalid');
$GLOBALS['signon_result'] = new WP_Error(['incorrect_password']);
$dom = login_dom(page('login', $loginPost));
verify($dom->query('//input[@aria-invalid="true" and @aria-describedby="login-error"]')->length === 2, 'Credential-pair error associates both fields without disclosing account');
$GLOBALS['signon_result'] = new WP_Error(['service_unavailable']);
$dom = login_dom(page('login', $loginPost));
verify($dom->query('//*[@aria-invalid]')->length === 0 && $dom->query('//form[@aria-describedby="login-error"]')->length === 1, 'Operational error describes form, not invalid credentials');
unset($GLOBALS['signon_result']);
$dom = login_dom(page('login', array_merge($loginPost, ['pge_login_nonce' => 'expired'])));
verify($dom->query('//*[@aria-invalid]')->length === 0 && $dom->query('//form[@aria-describedby="login-error"]')->length === 1, 'Expired nonce describes form without blaming fields');
// Execute the installed Core validator in isolation, not a copied implementation.
// Dependencies are stubs; this verifies lifecycle decisions, not hashing or WP filters.
function __($text) { return $text; }
function apply_filters($hook, $value, ...$args) { return $value; }
function get_user_by($field, $value) { return $GLOBALS['reset_user']; }
function wp_verify_fast_hash($key, $hash) { return hash_equals(hash('sha256', $key), $hash); }
define('DAY_IN_SECONDS', 86400);
$core = file_get_contents(dirname(__DIR__, 4) . '/wp-includes/user.php');
$start = strpos($core, 'function check_password_reset_key(');
$end = strpos($core, "\n}", $start);
if ($start === false || $end === false) { throw new Exception('Core validator unavailable'); }
eval(substr($core, $start, $end + 2 - $start));
$GLOBALS['reset_user'] = (object) ['ID' => 7, 'user_activation_key' => time() . ':' . hash('sha256', 'testKey')];
verify(check_password_reset_key('testKey', 'customer') === $GLOBALS['reset_user'], 'Core accepts unexpired key');
$GLOBALS['reset_user']->user_activation_key = (time() - DAY_IN_SECONDS - 1) . ':' . hash('sha256', 'testKey');
verify(check_password_reset_key('testKey', 'customer')->get_error_code() === 'expired_key', 'Core rejects expired key');
$GLOBALS['reset_user']->user_activation_key = time() . ':' . hash('sha256', 'replacementKey');
verify(check_password_reset_key('testKey', 'customer')->get_error_code() === 'invalid_key', 'Core rejects replaced key');
$GLOBALS['reset_user']->user_activation_key = '';
verify(check_password_reset_key('replacementKey', 'customer')->get_error_code() === 'invalid_key', 'Core rejects cleared key after reset');
echo "TOTAL: $total passed\n";
