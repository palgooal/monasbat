<?php
/**
 * Explicit local integration harness:
 * php tests/test-password-request-limiter.php --local-mysql
 * Uses installed Core hooks + retrieve_password(), real MySQL named locks/options,
 * and parallel PHP processes. No WP bootstrap, HTTP, SMTP, or real user mutations.
 * QA-SAFETY-001: requires PGE_LIMITER_TEST_CONFIG and a verified isolated database.
 * A restricted non-root account is mandatory. Never connects to the main database.
 * Core dispatch is an extracted installed branch, not a full HTTP/wp-login E2E.
 */
if (($argv[1] ?? '') !== '--local-mysql') { exit("Requires explicit --local-mysql\n"); }
define('ABSPATH', dirname(__DIR__, 4) . '/');
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/class-wp-error.php';
require dirname(__DIR__) . '/includes/class-pge-password-request-limiter.php';

/** Fail before any write unless an explicitly provisioned, restricted sandbox is proven. */
function limiter_test_environment()
{
    $path = getenv('PGE_LIMITER_TEST_CONFIG');
    if (!$path || !is_file($path)) {
        throw new RuntimeException('QA-SAFETY-001: verified isolated configuration required');
    }
    $config = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    if (($config['host'] ?? '') !== '127.0.0.1'
        || !preg_match('/^pge_sec003_[a-f0-9]{12}$/D', $config['database'] ?? '')
        || !preg_match('/^pgeqa_[a-f0-9]{10}$/D', $config['user'] ?? '')
        || !preg_match('/^[a-f0-9]{64}$/D', $config['marker'] ?? '')
        || !is_int($config['port'] ?? null) || $config['port'] < 1024 || $config['port'] === 3306
        || empty($config['password'])) {
        throw new RuntimeException('QA-SAFETY-001: unsafe environment rejected');
    }
    $db = new mysqli($config['host'], $config['user'], $config['password'], $config['database'], $config['port']);
    try {
        $identity = $db->query('SELECT DATABASE() AS db, CURRENT_USER() AS principal')->fetch_assoc();
        if ($identity['db'] !== $config['database'] || explode('@', $identity['principal'])[0] !== $config['user']) {
            throw new RuntimeException('QA-SAFETY-001: identity mismatch');
        }
        foreach ($db->query('SHOW GRANTS')->fetch_all() as [$grant]) {
            if (!str_starts_with($grant, 'GRANT USAGE ON *.* TO ')
                && !preg_match('/^GRANT [A-Z, ]+ ON `' . preg_quote($config['database'], '/') . '`\\.\\* TO /', $grant)) {
                throw new RuntimeException('QA-SAFETY-001: account privileges not isolated');
            }
        }
        $marker = $db->query('SELECT marker FROM qa_environment')->fetch_all();
        if (count($marker) !== 1 || !hash_equals($config['marker'], $marker[0][0])) {
            throw new RuntimeException('QA-SAFETY-001: environment marker mismatch');
        }
    } finally {
        $db->close();
    }
    return $config;
}
$testConfig = limiter_test_environment();
define('WP_DEBUG', false);
require ABSPATH . 'wp-includes/class-wpdb.php';
require dirname(__DIR__) . '/includes/class-pge-password-request-limiter-connection.php';
$wpdb = new wpdb($testConfig['user'], $testConfig['password'], $testConfig['database'], $testConfig['host'] . ':' . $testConfig['port']);
$wpdb->options = 'qa_options';
function absint($value) { return abs((int) $value); }
function wp_load_translations_early() {}
function _doing_it_wrong($function, $message, $version) { throw new RuntimeException('Unexpected WordPress database warning'); }
function wp_die($message) { throw new RuntimeException('Unexpected WordPress database failure'); }
function limiter_test_php_args()
{
    return ['-n', '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=mysqli'];
}
function limiter_test_fault($mode)
{
    $control = getenv('PGE_LIMITER_TEST_CONTROL');
    if (!$control) { throw new RuntimeException('Test fault proxy is required'); }
    file_put_contents($control, json_encode(['mode' => $mode, 'token' => bin2hex(random_bytes(8))]));
}
$salt = $argv[3] ?? bin2hex(random_bytes(16));
function wp_salt($scheme) { return $GLOBALS['salt']; }
function wp_unslash($s) { return $s; }
function __($s) { return $s; }
function is_wp_error($v) { return $v instanceof WP_Error; }
function is_user_logged_in() { return false; }
function get_user_locale($u) { return 'ar'; }
function switch_to_user_locale($id) { return false; }
function is_multisite() { return false; }
function get_option($name) { return 'Test'; }
function wp_specialchars_decode($s, $flags = 0) { return $s; }
function network_site_url($path, $scheme = '') { return 'https://example.test/' . $path; }
function get_user_by($field, $value) {
    $email = strtolower(trim($value));
    if ($email === 'customer') { $email = 'customer@example.test'; }
    if (str_starts_with($email, 'missing')) { return false; }
    return (object) ['ID' => 7, 'user_email' => $email, 'user_login' => 'customer'];
}
function get_password_reset_key($u) { $GLOBALS['keys']++; return $GLOBALS['key'] = 'testKey' . $GLOBALS['keys']; }
function wp_mail(...$args) { $GLOBALS['mails']++; return true; }
function wp_remote_request(...$args) { throw new Exception('HTTP forbidden'); }
function esc_url($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function esc_html($s) { return esc_url($s); }
function esc_attr($s) { return esc_url($s); }
function home_url($s = '') { return 'https://example.test' . $s; }
function sanitize_text_field($s) { return trim(strip_tags($s)); }
function is_email($s) { return filter_var($s, FILTER_VALIDATE_EMAIL); }
function wp_verify_nonce($v, $action) { return $v === 'valid'; }
function wp_validate_redirect($v, $fallback) { return str_starts_with($v, home_url('/')) ? $v : $fallback; }
function get_header() {}
function get_footer() {}
function wp_nonce_field($a, $n) { echo '<input name="' . esc_attr($n) . '">'; }
function wp_login_url($redirect) { return home_url('/login/'); }
class LocalRedirect extends Exception {}
function wp_safe_redirect($url) { throw new LocalRedirect($url); }
$core = file_get_contents(ABSPATH . 'wp-includes/user.php');
$start = strpos($core, 'function retrieve_password(');
$end = strpos($core, "\n}", $start);
if ($start === false || $end === false) { throw new Exception('Core extraction failed'); }
eval(substr($core, $start, $end + 2 - $start));
PGE_Password_Request_Limiter::register();
$keys = 0; $mails = 0; $key = 'previousKey';
$names = [];
function name_for($identity) {
    $name = PGE_Password_Request_Limiter::PREFIX . hash_hmac('sha256', $identity, wp_salt('auth'));
    $GLOBALS['names'][$name] = true;
    return $name;
}
function track($email, $ip) {
    name_for('email-cooldown:' . strtolower(trim($email)));
    name_for('email-window:' . strtolower(trim($email)));
    name_for('source:' . bin2hex(inet_pton($ip)));
}
function request_reset($email, $ip = '192.0.2.1') {
    track($email === 'customer' ? 'customer@example.test' : $email, $ip);
    $_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['REMOTE_ADDR'] = $ip;
    $_POST = ['user_login' => $email];
    return retrieve_password($email);
}
function code($r) { return is_wp_error($r) ? $r->get_error_code() : 'allowed'; }
function state($identity) {
    global $wpdb;
    return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", name_for($identity)));
}
function expire($identity) {
    global $wpdb;
    $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value='1:0' WHERE option_name=%s", name_for($identity)));
}
function cleanup() {
    global $wpdb, $names;
    foreach (array_keys($names) as $name) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name=%s", $name));
    }
}
if (($argv[2] ?? '') === '--worker') {
    $startAt = (float) $argv[4];
    while (microtime(true) < $startAt) { usleep(1000); }
    $r = request_reset($argv[5], $argv[6]);
    echo json_encode(['code' => code($r), 'keys' => $keys, 'mails' => $mails]);
    exit;
}
$total = 0;
function check($ok, $label) {
    $GLOBALS['total']++;
    if (!$ok) { throw new Exception('FAIL: ' . $label); }
    echo "PASS: $label\n";
}
function page_request($email, $nonce = 'valid') {
    track($email, '192.0.2.15');
    $_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['REMOTE_ADDR'] = '192.0.2.15';
    $_POST = ['user_login' => $email, 'pge_lost_nonce' => $nonce]; $_REQUEST = $_POST;
    ob_start();
    include ABSPATH . 'wp-content/themes/pgevents-pro/page-forgot-password.php';
    return ob_get_clean();
}
if (defined('PGE_LIMITER_TEST_BOOTSTRAP_ONLY')) { return; }
try {
    check(code(request_reset('customer@example.test')) === 'allowed', 'New customer first request');
    check(code(request_reset('existing@example.test')) === 'allowed', 'Existing customer first request');
    $oldKey = $key; $oldMails = $mails;
    $before = state('email-cooldown:customer@example.test');
    check(code(request_reset('CUSTOMER@example.test', '192.0.2.2')) === 'pge_password_request_limited', 'Email normalized across sources');
    check(code(request_reset('customer', '192.0.2.3')) === 'pge_password_request_limited', 'Core username aliases share email budget');
    check($key === $oldKey && $mails === $oldMails, 'Rejected requests preserve key and send no mail');
    check(state('email-cooldown:customer@example.test') === $before, 'Rejected requests do not extend window');
    check(state('source:' . bin2hex(inet_pton('192.0.2.2'))) === null, 'Rejected request does not charge another bucket');
    check(code(request_reset('missing@example.test')) === 'invalid_email', 'Unknown address consumes budget without key/mail');
    $unknown = request_reset('missing@example.test');
    $known = request_reset('customer@example.test');
    check($unknown->get_error_codes() === $known->get_error_codes() && $unknown->get_error_messages() === $known->get_error_messages(), 'Limited response identical for known/unknown accounts');
    for ($i = 0; $i < 2; $i++) {
        expire('email-cooldown:customer@example.test');
        check(code(request_reset('customer@example.test')) === 'allowed', 'Cooldown expires');
    }
    expire('email-cooldown:customer@example.test');
    check(code(request_reset('customer@example.test')) === 'pge_password_request_limited', 'Three email requests per 30-minute window');
    expire('email-window:customer@example.test');
    check(code(request_reset('customer@example.test')) === 'allowed', 'Email budget renews after expiration');
    for ($i = 0; $i < 20; $i++) {
        check(code(request_reset("source$i@example.test", '192.0.2.10')) === 'allowed', 'Shared source allowance ' . ($i + 1));
    }
    $sourceBefore = state('source:' . bin2hex(inet_pton('192.0.2.10')));
    check(code(request_reset('over@example.test', '192.0.2.10')) === 'pge_password_request_limited', 'Source request 21 rejected');
    check(state('source:' . bin2hex(inet_pton('192.0.2.10'))) === $sourceBefore, 'Source rejection does not extend deadline');
    expire('source:' . bin2hex(inet_pton('192.0.2.10')));
    check(code(request_reset('over@example.test', '192.0.2.10')) === 'allowed', 'Source recovers after window');
    limiter_test_fault('lock_error'); $wpdb->dbhost = '127.0.0.1:' . $testConfig['proxy_port']; $oldMails = $mails; $oldKey = $key;
    check(code(request_reset('lockfail@example.test')) === 'pge_password_request_unavailable', 'Lock failure fails closed');
    limiter_test_fault('write_error');
    check(code(request_reset('writefail@example.test')) === 'pge_password_request_unavailable', 'Storage failure fails closed');
    limiter_test_fault('none'); $wpdb->dbhost = $testConfig['host'] . ':' . $testConfig['port'];
    check($key === $oldKey && $mails === $oldMails, 'Infrastructure failures cannot issue key/mail');
    check(state('email-window:writefail@example.test') === null, 'Failed reservation leaves no partial email budget');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $oldMails = $mails; $oldKey = $key;
    $empty = new WP_Error();
    check(PGE_Password_Request_Limiter::filter($empty, false) === $empty, 'Viewing pages does not reserve counters');
    check($key === $oldKey && $mails === $oldMails, 'Viewing pages creates no key/mail');
    foreach (array_keys($names) as $storedName) {
        if (!preg_match('/^_pge_pwrl_[a-f0-9]{64}$/D', $storedName)) { throw new Exception('Unsafe storage name'); }
    }
    check(true, 'Counter names contain only keyed digests, no email/IP');
    $html = page_request('page@example.test');
    check(str_contains($html, 'فستصلك رسالة'), 'Actual Hilwah template accepts first request');
    $oldKey = $key; $oldMails = $mails;
    $html = page_request('page@example.test');
    check(str_contains($html, PGE_Password_Request_Limiter::MESSAGE) && !str_contains($html, 'فستصلك رسالة'), 'Actual Hilwah template shows neutral limit, not success');
    check($key === $oldKey && $mails === $oldMails, 'Hilwah rejection preserves key/mail');
    check(str_contains(page_request('nonce@example.test', 'expired'), 'انتهت الجلسة'), 'Nonce retained');
    check(str_contains(page_request('invalid'), 'بريد إلكتروني صالح'), 'Input validation retained');
    check(state('email-window:nonce@example.test') === null, 'Invalid nonce never reaches limiter');
    // Execute installed Core dispatch up to its success redirect, under stubs.
    $loginCore = file_get_contents(ABSPATH . 'wp-login.php');
    $a = strpos($loginCore, "case 'lostpassword':");
    $b = strpos($loginCore, "\n\t\tif ( isset( \$_GET['error'] ) )", $a);
    if ($a === false || $b === false) { throw new Exception('Core dispatch extraction failed'); }
    $branch = substr($loginCore, $a, $b - $a);
    foreach (['lostpassword', 'retrievepassword'] as $action) {
        request_reset("$action@example.test");
        $_POST = ['user_login' => "$action@example.test"]; $_REQUEST = $_POST; $http_post = true;
        $oldKey = $key; $oldMails = $mails;
        eval('switch ($action) {' . $branch . '}');
        check(code($errors) === 'pge_password_request_limited', "Installed Core $action branch rejects");
        check($key === $oldKey && $mails === $oldMails, "Core $action creates no key/mail on rejection");
    }
    // Two races: same email on distinct peers, then distinct emails on one source
    // with a single remaining slot. Separate PHP processes and MySQL connections.
    foreach (['email', 'source'] as $race) {
        if ($race === 'source') {
            for ($i = 0; $i < 19; $i++) { request_reset("seed$i@example.test", '192.0.2.90'); }
        }
        $children = []; $at = microtime(true) + 2;
        for ($i = 0; $i < 8; $i++) {
            $email = $race === 'email' ? 'race@example.test' : "race$i@example.test";
            $ip = $race === 'email' ? '192.0.2.' . (100 + $i) : '192.0.2.90';
            track($email, $ip);
            $proc = proc_open(array_merge([PHP_BINARY], limiter_test_php_args(), [__FILE__, '--local-mysql', '--worker', $salt, (string) $at, $email, $ip]), [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
            if (!is_resource($proc)) { throw new Exception('Worker launch failed'); }
            fclose($pipes[0]); $children[] = [$proc, $pipes];
        }
        $allowed = 0; $limited = 0; $issued = 0; $sent = 0;
        foreach ($children as [$proc, $pipes]) {
            $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            if (proc_close($proc) !== 0) { throw new Exception('Worker failed: ' . $err); }
            $r = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
            $allowed += $r['code'] === 'allowed'; $limited += $r['code'] === 'pge_password_request_limited';
            $issued += $r['keys']; $sent += $r['mails'];
        }
        check($allowed === 1 && $limited === 7, "Concurrent $race: one reservation, seven rejections");
        check($issued === 1 && $sent === 1, "Concurrent $race: exactly one key/mail invocation");
    }
    check(PGE_Password_Request_Limiter::EMAIL_COOLDOWN === 120 && PGE_Password_Request_Limiter::EMAIL_WINDOW === 1800 && PGE_Password_Request_Limiter::SOURCE_WINDOW === 900, 'Documented window lengths');
    echo "TOTAL: $total passed\n";
} finally { cleanup(); }
