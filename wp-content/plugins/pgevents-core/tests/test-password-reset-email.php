<?php
/** CLI: php tests/test-password-reset-email.php. No WP bootstrap or mail transport.
 * Requires PGE_LIMITER_TEST_CONFIG for the real limiter integration in an isolated DB.
 * Optional --preview=ABSOLUTE_PATH writes only a synthetic HTML preview outside the project.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
define('ABSPATH', dirname(__DIR__, 4) . '/');
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/class-wp-error.php';
function __($s) { return $s; }
function wp_unslash($s) { return $s; }
function is_wp_error($v) { return $v instanceof WP_Error; }
function get_user_locale($u) { return $GLOBALS['locale'] ?? 'ar'; }
function switch_to_user_locale($id) { return false; }
function is_multisite() { return false; }
function is_user_logged_in() { return false; }
function get_option($n) { return 'Hilwah'; }
function wp_specialchars_decode($s, $flags = 0) { return $s; }
function network_site_url($p, $scheme = '') { return 'https://example.invalid/' . $p; }
function esc_url($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function get_user_by($f, $v) { return (object) ['ID' => 7, 'user_login' => $v, 'user_email' => 'customer@example.invalid']; }
function get_password_reset_key($u) { $GLOBALS['keys']++; return 'FAKEresetKeyForPreviewOnly'; }
function wp_mail(...$args) { $GLOBALS['mail'][] = $args; return $GLOBALS['mail_ok']; }
function wp_remote_request(...$args) { throw new Exception('Network forbidden'); }
function wp_salt($s) { return 'synthetic-test-salt'; }
$keys = 0; $mail = []; $mail_ok = true; $total = 0;
function verify($ok, $label) { if (!$ok) { throw new Exception('FAIL: ' . $label); } $GLOBALS['total']++; echo "PASS: $label\n"; }
$service = dirname(__DIR__) . '/includes/class-pge-password-reset-email.php';
verify(is_file($service), 'Email service exists');
require $service;
PGE_Password_Reset_Email::register();
PGE_Password_Reset_Email::register();
verify(count($wp_filter['retrieve_password_notification_email']->callbacks[10]) === 1, 'Registration is idempotent');
$defaults = ['to' => ['customer@example.invalid'], 'subject' => 'original', 'message' => 'original', 'headers' => "Reply-To: Support <support@example.invalid>\r\nContent-Type: text/plain; charset=ISO-8859-1\r\nX-Test: preserved"];
$user = get_user_by('login', 'customer');
$render = function($login = 'customer', $key = 'FAKEresetKeyForPreviewOnly', $headers = null) use ($defaults, $user) {
    $d = $defaults; if ($headers !== null) { $d['headers'] = $headers; }
    return apply_filters('retrieve_password_notification_email', $d, $key, $login, $user);
};
$email = $render();
verify($email['to'] === $defaults['to'], 'Recipient unchanged');
verify($email['subject'] === 'تعيين كلمة المرور لحسابك في حلوة 🔐', 'Approved subject');
foreach (['تعيين كلمة المرور 🔐', 'أهلًا بك في حلوة،', 'تلقّينا طلبًا لإنشاء أو استعادة كلمة المرور الخاصة بحسابك في حلوة.', 'لتعيين كلمة مرور جديدة، اضغط على الزر التالي:', 'حفاظًا على أمان حسابك', 'إذا لم تطلب إنشاء أو استعادة كلمة المرور، يمكنك تجاهل هذه الرسالة، وستبقى كلمة مرورك الحالية دون تغيير.', 'نتمنى لك تجربة جميلة مع حلوة.', 'فريق حلوة 🌸'] as $text) { verify(str_contains($email['message'], $text), 'Approved copy: ' . $text); }
foreach (['dir="rtl"', 'lang="ar"', 'role="presentation"', '#B83F58', '#f7f3ee', '#ffffff', 'Tahoma,Arial,sans-serif', 'border-radius:', 'width="100%"', 'max-width:480px', 'https://hilwah.net/'] as $marker) { verify(str_contains($email['message'], $marker), 'Visual contract: ' . $marker); }
verify(!preg_match('/<script|<img|<link|@import|@font-face/i', $email['message']), 'No JS, pixels or external fonts');
verify(substr_count($email['message'], '>تعيين كلمة المرور</a>') === 1, 'One primary action');
preg_match('/<td[^>]*style="([^"]*)"[^>]*>\s*<strong[^>]*>حلوة<\/strong><br \/>\s*<a href="https:\/\/hilwah\.net\/" dir="ltr" style="([^"]*)">hilwah\.net<\/a>\s*<\/td>/u', $email['message'], $footer);
verify(!empty($footer) && str_contains($footer[1], 'text-align:center;') && str_contains($footer[1], 'color:#B83F58;'), 'Footer name is bold, centered and primary colored');
verify(!empty($footer) && str_contains($footer[2], 'color:#B83F58;'), 'Footer homepage link inherits centering and uses primary color');
verify(!empty($footer) && str_contains($footer[1], 'padding:16px 24px 24px;') && str_contains($footer[1], 'font-size:14px;line-height:1.8;'), 'Footer spacing and typography sizes preserved');
verify(!preg_match('/24|ساعة|يوم/', strip_tags($email['message'])), 'No fixed expiration promise');
verify($keys === 0 && count($mail) === 0, 'Filter creates no key and sends no mail');
verify(in_array('Reply-To: Support <support@example.invalid>', $email['headers'], true) && in_array('X-Test: preserved', $email['headers'], true), 'String headers preserved');
verify(count(preg_grep('/^Content-Type:/i', $email['headers'])) === 1 && in_array('Content-Type: text/html; charset=UTF-8', $email['headers'], true), 'Single HTML content type');
$h = $render('customer', 'fake', ['Cc: audit@example.invalid', 'content-type: text/plain', ' charset=old', 'X-Custom: value']);
verify($h['headers'] === ['Cc: audit@example.invalid', 'X-Custom: value', 'Content-Type: text/html; charset=UTF-8'], 'Array headers and folded old content type');
verify($render('customer', 'fake', '')['headers'] === ['Content-Type: text/html; charset=UTF-8'], 'Empty headers');
$h = $render('customer', 'fake', "X-Custom: first\r\n second\r\nContent-Type: text/plain\r\ncontent-type: text/xml");
verify($h['headers'] === ['X-Custom: first second', 'Content-Type: text/html; charset=UTF-8'], 'Preserve folded header and remove duplicate content types');
verify(PGE_Password_Reset_Email::filter(false, 'fake', 'customer', $user) === false, 'Preserve Core fallback for non-array notification');
$locale = 'ar'; $login = 'محمد+name &"<test>.'; $key = 'fake&"<key>';
$hostile = $render($login, $key);
preg_match('/href="([^"]*action=rp[^"]*)"/', $hostile['message'], $match);
$url = html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'); parse_str(parse_url($url, PHP_URL_QUERY), $query);
verify($query === ['login' => $login, 'key' => $key, 'action' => 'rp', 'wp_lang' => 'ar'], 'Original key, encoded login and language round-trip');
verify(str_contains($url, rawurlencode($login)) && !str_contains($hostile['message'], '<test>') && !str_contains($hostile['message'], '<key>'), 'Dynamic attributes escaped');
$locale = 'en_US'; verify(str_contains($render()['message'], 'wp_lang=en_US'), 'User locale preserved'); $locale = 'ar';
verify(!isset($wp_filter['wp_mail_content_type']) && !isset($wp_filter['after_password_reset']), 'No global mail type or password-change hook');
verify(count($wp_filter) === 1, 'Only reset notification hook registered');
$source = file_get_contents($service);
verify(!preg_match('/\b(error_log|file_put_contents|wp_mail|get_password_reset_key|retrieve_password)\s*\(/', $source), 'No logging, key generation or sending in service');
// Installed Core orchestration with in-memory key/mail stubs.
$core = file_get_contents(ABSPATH . 'wp-includes/user.php');
$start = strpos($core, 'function retrieve_password('); $end = strpos($core, "\n}", $start);
if ($start === false || $end === false) { throw new Exception('Core extraction failed'); }
eval(substr($core, $start, $end + 2 - $start));
$_SERVER['REMOTE_ADDR'] = '192.0.2.1'; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST['user_login'] = 'customer';
verify(retrieve_password('customer') === true && $keys === 1 && count($mail) === 1, 'Core generates one key and sends one message');
verify($mail[0][0] === 'customer@example.invalid' && str_contains($mail[0][2], 'FAKEresetKeyForPreviewOnly'), 'Core recipient and key reach HTML');
$mail_ok = false; $r = retrieve_password('customer');
verify(is_wp_error($r) && $r->get_error_code() === 'retrieve_password_email_failure', 'Core mail failure unchanged');
$mail_ok = true;
require dirname(__DIR__) . '/includes/class-pge-password-request-limiter.php';
// Reuse the QA-SAFETY-001 verifier without bootstrapping the other suite or its stubs.
$harnessSource = file_get_contents(__DIR__ . '/test-password-request-limiter.php');
$verifierStart = strpos($harnessSource, 'function limiter_test_environment()');
$verifierEnd = strpos($harnessSource, '$testConfig = limiter_test_environment();', $verifierStart ?: 0);
if ($verifierStart === false || $verifierEnd === false || $verifierEnd <= $verifierStart) {
    throw new RuntimeException('Isolated environment verifier unavailable');
}
eval(substr($harnessSource, $verifierStart, $verifierEnd - $verifierStart));
$testConfig = limiter_test_environment(); // Read-only verification before any test write.
define('WP_DEBUG', false);
require ABSPATH . 'wp-includes/class-wpdb.php';
require dirname(__DIR__) . '/includes/class-pge-password-request-limiter-connection.php';
function absint($v) { return abs((int) $v); }
function wp_load_translations_early() {}
function _doing_it_wrong($f, $m, $v) { throw new RuntimeException('Unexpected database warning'); }
function wp_die($m) { throw new RuntimeException('Isolated database connection failed'); }
$wpdb = new wpdb($testConfig['user'], $testConfig['password'], $testConfig['database'], $testConfig['host'] . ':' . $testConfig['port']);
$wpdb->options = 'qa_options';
// Real, unexpired counters replace the old fake get_var(). No limiter hooks are bypassed.
$counterNames = array_map(fn($identity) => PGE_Password_Request_Limiter::PREFIX . hash_hmac('sha256', $identity, wp_salt('auth')),
    ['email-cooldown:customer@example.invalid', 'email-window:customer@example.invalid', 'source:' . bin2hex(inet_pton($_SERVER['REMOTE_ADDR']))]);
$observer = $wpdb->dbh;
$writeCount = static function() use ($observer) {
    // Includes the dedicated connection, unlike wpdb->num_queries or session counters.
    $rows = $observer->query("SHOW GLOBAL STATUS WHERE Variable_name IN ('Com_insert', 'Com_insert_select', 'Com_update', 'Com_update_multi', 'Com_delete', 'Com_delete_multi', 'Com_replace', 'Com_replace_select')");
    if (!$rows) { throw new RuntimeException('Write observation unavailable'); }
    $sum = 0;
    foreach ($rows->fetch_all(MYSQLI_ASSOC) as $row) { $sum += (int) $row['Value']; }
    $rows->free();
    return $sum;
};
$seeded = false;
try {
    $counterValue = (time() + 120) . ':99';
    if (!$observer->execute_query("INSERT INTO qa_options (option_name, option_value, autoload) VALUES (?, ?, 'no'), (?, ?, 'no'), (?, ?, 'no')",
        [$counterNames[0], $counterValue, $counterNames[1], $counterValue, $counterNames[2], $counterValue])) {
        throw new RuntimeException('Isolated counter setup failed');
    }
    $seeded = true;
    PGE_Password_Request_Limiter::register();
    $writesBefore = $writeCount();
$notification_calls = 0;
add_filter('retrieve_password_notification_email', function($value) { $GLOBALS['notification_calls']++; return $value; }, 20);
$oldKeys = $keys; $oldMail = count($mail); $r = retrieve_password('customer');
$wpdb->writes = $writeCount() - $writesBefore;
verify(is_wp_error($r) && $r->get_error_code() === 'pge_password_request_limited', 'Real limiter rejection precedes notification');
verify($keys === $oldKeys && count($mail) === $oldMail && $wpdb->writes === 0, 'Limited request creates no key, mail or writes');
verify($notification_calls === 0, 'Limited request never enters notification filter');
} finally {
    try {
        if ($seeded && !$observer->execute_query('DELETE FROM qa_options WHERE option_name IN (?, ?, ?)', $counterNames)) {
            throw new RuntimeException('Isolated counter cleanup failed');
        }
    } finally {
        $wpdb->close();
    }
}

verify(str_contains(file_get_contents(dirname(__DIR__) . '/pgevents-core.php'), "PGE_Password_Reset_Email::register();"), 'Plugin bootstrap registers service');
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--preview=')) {
        $path = substr($arg, 10); $parent = realpath(dirname($path)); $root = realpath(ABSPATH);
        if (!$parent || str_starts_with(strtolower($parent . DIRECTORY_SEPARATOR), strtolower($root . DIRECTORY_SEPARATOR)) || file_exists($path)) { throw new Exception('Preview must be a new file outside project'); }
        file_put_contents($path, $email['message']);
        echo "PREVIEW: $path\n";
    }
}
echo "TOTAL: $total passed\n";
