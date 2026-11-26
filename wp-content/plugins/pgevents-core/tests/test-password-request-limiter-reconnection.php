<?php
/** Isolated fault matrix. Requires the verified config and the local packet proxy. */
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--local-mysql') { exit(2); }
define('PGE_LIMITER_TEST_BOOTSTRAP_ONLY', true);
if (($argv[2] ?? '') === '--ssl') {
    define('MYSQL_CLIENT_FLAGS', MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT);
}
require __DIR__ . '/test-password-request-limiter.php';

function test_connection() {
    global $testConfig;
    return new mysqli($testConfig['host'], $testConfig['user'], $testConfig['password'], $testConfig['database'], $testConfig['port']);
}
function fault_events($offset = 0) {
    $path = getenv('PGE_LIMITER_TEST_EVENTS');
    $lines = is_file($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    return array_map(fn($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), array_slice($lines, $offset));
}
function await_event($event, $offset) {
    $deadline = microtime(true) + 8;
    do {
        foreach (fault_events($offset) as $entry) { if ($entry['event'] === $event) { return $entry; } }
        usleep(10000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Fault barrier timeout: ' . $event);
}
function spawn_fault_worker($mode, $email, $ip, $start = 0) {
    global $salt;
    $proc = proc_open(array_merge([PHP_BINARY], limiter_test_php_args(), [__FILE__, '--local-mysql',
        $mode, $salt, (string) $start, $email, $ip]),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) { throw new RuntimeException('Worker launch failed'); }
    fclose($pipes[0]);
    return [$proc, $pipes];
}
function join_fault_worker($child) {
    [$proc, $pipes] = $child;
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($proc) !== 0) { throw new RuntimeException('Fault worker failed: ' . $err); }
    return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
}
function reservation_values($email, $ip) {
    return [state('email-cooldown:' . $email), state('email-window:' . $email), state('source:' . bin2hex(inet_pton($ip)))];
}
function own_connections() {
    global $wpdb;
    return count($wpdb->get_results('SHOW PROCESSLIST', ARRAY_A));
}

if (in_array($argv[2] ?? '', ['--fault-worker', '--measure-worker'], true)) {
    $wpdb->dbhost = '127.0.0.1:' . $testConfig['proxy_port'];
    while (microtime(true) < (float) $argv[4]) { usleep(1000); }
    $begin = microtime(true);
    $r = request_reset($argv[5], $argv[6]);
    echo json_encode(['code' => code($r), 'keys' => $keys, 'mails' => $mails, 'ms' => (microtime(true) - $begin) * 1000]);
    exit;
}
if (($argv[2] ?? '') === '--ssl') {
    try {
        $before = (new mysqli_driver())->report_mode;
        check(code(request_reset('tls@example.test', '192.0.2.221')) === 'allowed', 'TLS flag connection reserves successfully');
        check($wpdb->dbh->query("SHOW STATUS LIKE 'Ssl_cipher'")->fetch_row()[1] !== '', 'Source connection actually uses TLS');
        check((new mysqli_driver())->report_mode === $before, 'Limiter preserves mysqli_report mode');
    } finally { cleanup(); }
    echo "TLS TOTAL: $total passed\n";
    exit;
}

$monitor = test_connection();
$normalHost = $wpdb->dbhost;
$proxyHost = '127.0.0.1:' . $testConfig['proxy_port'];
$oldReport = (new mysqli_driver())->report_mode;
$children = [];
try {
    check($monitor->query('SELECT VERSION()')->fetch_row()[0] !== '', 'Isolated database reachable under restricted account');
    echo 'ENGINE: ' . $monitor->server_info . '; PHP: ' . PHP_VERSION . "\n";
    foreach (['disconnect_before_lock', 'disconnect_after_lock', 'disconnect_before_write',
        'error_2006', 'error_2013', 'lose_owner', 'drop_write_response', 'cleanup_error',
        'release_error', 'release_zero', 'release_null'] as $index => $fault) {
        limiter_test_fault($fault); $wpdb->dbhost = $proxyHost;
        $email = 'fault' . $index . '@example.test'; $ip = '192.0.2.' . (150 + $index);
        $beforeKey = $key; $beforeMails = $mails; $beforeKeys = $keys;
        $offset = count(fault_events());
        $r = request_reset($email, $ip);
        check(code($r) === 'pge_password_request_unavailable', "$fault fails closed");
        check($keys === $beforeKeys && $key === $beforeKey && $mails === $beforeMails, "$fault creates no key or mail");
        $values = reservation_values($email, $ip);
        $committed = in_array($fault, ['drop_write_response', 'cleanup_error', 'release_error', 'release_zero', 'release_null'], true);
        check(count(array_filter($values, fn($v) => $v !== null)) === ($committed ? 3 : 0), "$fault leaves all three or zero counters");
        if ($committed) {
            check(count(array_filter($values, fn($v) => str_ends_with($v, ':1'))) === 3, "$fault consumes exactly one full reservation, no compensation");
        }
        if ($fault === 'drop_write_response') {
            $e = await_event('write_response_dropped', $offset);
            check($e['server_ok'] === true, 'Committed-write ambiguity proven by withheld server OK and independent read');
        }
        await_event('close', $offset);
        $events = fault_events($offset);
        check(count(array_filter($events, fn($e) => $e['event'] === 'connect')) === 1, "$fault never reconnects");
        check(count(array_filter($events, fn($e) => $e['event'] === 'execute' && $e['kind'] === 'write')) <= 1, "$fault never retries reservation");
    }
    limiter_test_fault('none'); $wpdb->dbhost = $normalHost;
    $wpdb->query('START TRANSACTION');
    $wpdb->query("INSERT INTO qa_environment (marker) VALUES ('outer-transaction')");
    check(code(request_reset('outer@example.test', '192.0.2.180')) === 'allowed', 'Reservation succeeds independently of outer transaction');
    check((int) $monitor->query("SELECT COUNT(*) FROM qa_environment WHERE marker='outer-transaction'")->fetch_row()[0] === 0, 'Limiter did not commit the caller transaction');
    $wpdb->query('ROLLBACK');
    check(count(array_filter(reservation_values('outer@example.test', '192.0.2.180'))) === 3, 'Outer rollback cannot erase confirmed reservation');

    // A real server-trigger error on row two must roll back the first row too.
    $badName = name_for('email-window:atomic@example.test');
    $monitor->query("CREATE TRIGGER qa_fail_second BEFORE INSERT ON qa_options FOR EACH ROW BEGIN IF NEW.option_name='$badName' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated row failure'; END IF; END");
    try {
        $beforeKeys = $keys; $beforeMails = $mails;
        check(code(request_reset('atomic@example.test', '192.0.2.181')) === 'pge_password_request_unavailable', 'Mid-statement row error fails closed');
        check(count(array_filter(reservation_values('atomic@example.test', '192.0.2.181'))) === 0, 'Mid-statement error leaves no partial reservations');
        check($keys === $beforeKeys && $mails === $beforeMails, 'Mid-statement error issues no key/mail');
    } finally { $monitor->query('DROP TRIGGER qa_fail_second'); }

    // Actual installed wpdb reconnect: same restricted user kills its own other session.
    $oldId = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    $legacyLock = 'sec003_legacy_' . substr($salt, 0, 16);
    check((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $legacyLock)) === 1, 'Legacy wpdb owns lock before disconnect');
    $monitor->query('KILL CONNECTION ' . $oldId);
    usleep(100000);
    $legacyResult = $wpdb->get_var('SELECT 777');
    $newId = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    check((int) $legacyResult === 777 && $newId !== $oldId, 'Actual wpdb reconnects and retries query after forced disconnect');
    check($monitor->query("SELECT IS_USED_LOCK('$legacyLock')")->fetch_row()[0] === null, 'Legacy retried query ran after its original lock was lost');

    // Deterministic barrier: A has read all counters, then loses its server session.
    $raceIp = '192.0.2.190';
    for ($i = 0; $i < 18; $i++) { request_reset("fault-seed$i@example.test", $raceIp); }
    $offset = count(fault_events()); limiter_test_fault('pause_write');
    track('loser@example.test', $raceIp);
    $child = spawn_fault_worker('--fault-worker', 'loser@example.test', $raceIp); $children[] = $child;
    $barrier = await_event('pause_write', $offset);
    $monitor->query('KILL CONNECTION ' . (int) $barrier['connection_id']);
    limiter_test_fault('none');
    check(code(request_reset('winner1@example.test', $raceIp)) === 'allowed', 'Concurrent B reserves slot 19 after A loses lock');
    check(code(request_reset('winner2@example.test', $raceIp)) === 'allowed', 'Concurrent C reserves slot 20 after A loses lock');
    $worker = join_fault_worker($child); array_pop($children);
    check($worker['code'] === 'pge_password_request_unavailable' && $worker['keys'] === 0 && $worker['mails'] === 0, 'Disconnected A cannot overwrite counters or issue key/mail');
    check(str_ends_with(state('source:' . bin2hex(inet_pton($raceIp))), ':20'), 'Source count remains 20 after lost-lock concurrency');
    check(code(request_reset('winner3@example.test', $raceIp)) === 'pge_password_request_limited', 'No excess request after lost-lock concurrency');

    // Measure eight blocked contenders, retaining their normal WordPress connections.
    $lock = substr('pge_pwrl_' . hash('sha256', $wpdb->options), 0, 64);
    $lockSql = "SELECT GET_LOCK('$lock', 2)";
    $monitor->query($lockSql);
    $baseline = own_connections(); $offset = count(fault_events()); $start = microtime(true);
    for ($i = 0; $i < 8; $i++) {
        $email = "measure$i@example.test"; $ip = '192.0.2.' . (200 + $i); track($email, $ip);
        $children[] = spawn_fault_worker('--measure-worker', $email, $ip);
    }
    $peak = $baseline; $deadline = microtime(true) + 1.5; $locks = 0;
    do {
        $peak = max($peak, own_connections());
        $locks = count(array_filter(fault_events($offset), fn($e) => $e['event'] === 'execute' && $e['kind'] === 'lock'));
        if ($locks === 8) { break; }
        usleep(10000);
    } while (microtime(true) < $deadline);
    $monitor->query("SELECT RELEASE_LOCK('$lock')");
    $latencies = [];
    while ($children) {
        $worker = join_fault_worker(array_shift($children));
        check($worker['code'] === 'allowed' && $worker['keys'] === 1 && $worker['mails'] === 1, 'Measured concurrent worker reserves once');
        $latencies[] = $worker['ms'];
    }
    check($locks === 8, 'All eight dedicated connections observed concurrently');
    check($peak === $baseline + 16, 'Eight requests use eight WordPress plus eight additional dedicated sessions');
    $deadline = microtime(true) + 2;
    do { $remaining = own_connections(); if ($remaining === $baseline) { break; } usleep(10000); } while (microtime(true) < $deadline);
    check($remaining === $baseline, 'No connections leaked after concurrent requests');
    sort($latencies);
    echo json_encode(['measurement' => ['workers' => 8, 'baseline' => $baseline, 'peak' => $peak,
        'after' => $remaining, 'additional_limiter_connections' => 8,
        'worker_ms_min' => round($latencies[0], 2), 'worker_ms_max' => round(end($latencies), 2),
        'elapsed_ms' => round((microtime(true) - $start) * 1000, 2), 'includes_proxy_and_lock_barrier' => true]]) . "\n";

    // Normalization and configuration failures must not mutate source/session settings.
    check(code(request_reset('mapped@example.test', '192.0.2.230')) === 'allowed', 'IPv4 first reservation');
    check(code(request_reset('mapped-other@example.test', '::ffff:192.0.2.230')) === 'allowed', 'IPv4-mapped IPv6 accepted');
    check(str_ends_with(state('source:' . bin2hex(inet_pton('192.0.2.230'))), ':2'), 'Mapped and IPv4 peers share the source budget');
    foreach (['p:127.0.0.1', '127.0.0.1:19336:garbage', '127.0.0.1:1'] as $badHost) {
        $wpdb->dbhost = $badHost; $beforeKeys = $keys; $beforeMails = $mails;
        check(code(request_reset('badhost@example.test', '192.0.2.231')) === 'pge_password_request_unavailable', 'Unsupported/unreachable host fails closed');
        check($keys === $beforeKeys && $mails === $beforeMails, 'Connection configuration failure issues no key/mail');
    }
    $wpdb->dbhost = $normalHost;
    check((new mysqli_driver())->report_mode === $oldReport, 'Limiter never changes global mysqli_report');
    check((int) $wpdb->get_var('SELECT @@autocommit') === 1, 'Shared autocommit unchanged');
    echo "FAULT TOTAL: $total passed\n";
} finally {
    limiter_test_fault('none'); $wpdb->dbhost = $normalHost;
    foreach ($children as [$proc, $pipes]) { proc_terminate($proc); foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } } proc_close($proc); }
    $wpdb->query('ROLLBACK');
    cleanup();
    $monitor->close();
}
