<?php
/** CLI-only MySQL packet proxy for the isolated SEC-003 harness. Never deployed. */
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--isolated-proxy') {
    exit(2);
}
$config = json_decode(file_get_contents(getenv('PGE_LIMITER_TEST_CONFIG')), true, 512, JSON_THROW_ON_ERROR);
if (($config['host'] ?? '') !== '127.0.0.1'
    || !preg_match('/^pge_sec003_[a-f0-9]{12}$/D', $config['database'] ?? '')
    || !preg_match('/^pgeqa_[a-f0-9]{10}$/D', $config['user'] ?? '')
    || $config['port'] === 3306 || $config['proxy_port'] === 3306) {
    exit(2);
}
$control = getenv('PGE_LIMITER_TEST_CONTROL');
$events = getenv('PGE_LIMITER_TEST_EVENTS');
$listener = stream_socket_server('tcp://127.0.0.1:' . $config['proxy_port'], $errno, $error);
if (!$listener || !$control || !$events) { exit(2); }
stream_set_blocking($listener, false);
$sessions = []; $used = []; $next = 0;
function event_log($event, $id, $extra = []) {
    file_put_contents($GLOBALS['events'], json_encode(['event' => $event, 'session' => $id] + $extra) . "\n", FILE_APPEND | LOCK_EX);
}
function packet($body, $sequence = 0) {
    return substr(pack('V', strlen($body)), 0, 3) . chr($sequence) . $body;
}
function send_packet($stream, $bytes) {
    while ($bytes !== '') {
        $n = @fwrite($stream, $bytes);
        if (!$n) { throw new RuntimeException('Proxy write failed'); }
        $bytes = substr($bytes, $n);
    }
}
function close_session($id) {
    if (!isset($GLOBALS['sessions'][$id])) { return; }
    foreach (['client', 'server'] as $side) { @fclose($GLOBALS['sessions'][$id][$side]); }
    unset($GLOBALS['sessions'][$id]);
    event_log('close', $id);
}
event_log('ready', 0);
while (!is_file($control . '.stop')) {
    $rule = is_file($control) ? json_decode(file_get_contents($control), true) : [];
    $rule = is_array($rule) ? $rule : [];
    foreach (array_keys($sessions) as $id) {
        if (isset($sessions[$id]['paused']) && ($rule['mode'] ?? '') !== 'pause_write') {
            try { send_packet($sessions[$id]['server'], $sessions[$id]['paused']); }
            catch (Throwable $e) { close_session($id); continue; }
            unset($sessions[$id]['paused']);
        }
    }
    $read = [$listener];
    foreach ($sessions as $s) { $read[] = $s['client']; $read[] = $s['server']; }
    $write = null; $except = null;
    if (@stream_select($read, $write, $except, 0, 10000) === false) { continue; }
    foreach ($read as $stream) {
        if ($stream === $listener) {
            $client = @stream_socket_accept($listener, 0);
            if (!$client) { continue; }
            $server = @stream_socket_client('tcp://127.0.0.1:' . $config['port'], $errno, $error, 2);
            if (!$server) { fclose($client); continue; }
            stream_set_blocking($client, false); stream_set_blocking($server, false);
            $id = ++$next;
            $sessions[$id] = ['client' => $client, 'server' => $server, 'cb' => '', 'sb' => '', 'statements' => [], 'authenticated' => false];
            event_log('connect', $id);
            continue;
        }
        foreach (array_keys($sessions) as $id) {
            if (!isset($sessions[$id])) { continue; }
            $s =& $sessions[$id];
            $side = $stream === $s['client'] ? 'client' : ($stream === $s['server'] ? 'server' : null);
            if ($side === null) { unset($s); continue; }
            $bytes = @fread($stream, 65536);
            if ($bytes === '' && feof($stream)) { unset($s); close_session($id); break; }
            $buffer = $side === 'client' ? 'cb' : 'sb';
            $s[$buffer] .= $bytes;
            while (strlen($s[$buffer]) >= 4) {
                $length = unpack('V', substr($s[$buffer], 0, 3) . "\0")[1];
                if (strlen($s[$buffer]) < $length + 4) { break; }
                $wire = substr($s[$buffer], 0, $length + 4);
                $s[$buffer] = substr($s[$buffer], $length + 4);
                $body = substr($wire, 4); $sequence = ord($wire[3]);
                try {
                    if ($side === 'server') {
                        if ($sequence === 0 && ($body[0] ?? '') === "\x0a") {
                            $offset = strpos($body, "\0", 1) + 1;
                            $s['connection_id'] = unpack('V', substr($body, $offset, 4))[1];
                            event_log('identity', $id, ['connection_id' => $s['connection_id']]);
                        }
                        if (!$s['authenticated'] && ($body[0] ?? '') === "\0" && $sequence >= 2) {
                            $s['authenticated'] = true;
                        }
                        if (isset($s['prepare']) && $sequence === 1) {
                            if (($body[0] ?? '') === "\0") {
                                $statement = unpack('V', substr($body, 1, 4))[1];
                                $s['statements'][$statement] = $s['prepare'];
                            }
                            unset($s['prepare']);
                        }
                        if (isset($s['release_before_write']) && $sequence === 1) {
                            $pending = $s['release_before_write']; unset($s['release_before_write']);
                            event_log('ownership_released', $id);
                            send_packet($s['server'], $pending);
                            continue;
                        }
                        if (!empty($s['drop_write_response']) && $sequence === 1) {
                            event_log('write_response_dropped', $id, ['server_ok' => ($body[0] ?? '') === "\0"]);
                            unset($s); close_session($id); break;
                        }
                        send_packet($s['client'], $wire);
                    } else {
                        $command = ord($body[0] ?? "\0"); $sql = '';
                        if ($s['authenticated'] && $sequence === 0) {
                            if ($command === 0x16 || $command === 0x03) { $sql = substr($body, 1); }
                            if ($command === 0x17) { $sql = $s['statements'][unpack('V', substr($body, 1, 4))[1]] ?? ''; }
                        }
                        $kind = str_contains($sql, 'GET_LOCK(') ? 'lock'
                            : (str_contains($sql, 'RELEASE_LOCK(') ? 'release'
                            : (str_starts_with($sql, 'INSERT INTO') ? 'write'
                            : (str_starts_with($sql, 'DELETE FROM') ? 'cleanup'
                            : (str_contains($sql, 'UNIX_TIMESTAMP()') ? 'clock' : 'other'))));
                        $mode = $rule['mode'] ?? 'none'; $token = $rule['token'] ?? '';
                        if ($command === 0x16 && $sql !== '') {
                            $s['prepare'] = $sql;
                            if ($kind === 'release' && in_array($mode, ['release_zero', 'release_null'], true) && empty($used[$token])) {
                                $replacement = $mode === 'release_zero' ? 'SELECT 0 * LENGTH(?)' : 'SELECT NULLIF(?, ?)';
                                // Keep one bound parameter in both cases.
                                if ($mode === 'release_null') { $replacement = 'SELECT NULL + LENGTH(?)'; }
                                $wire = packet(chr(0x16) . $replacement);
                                $used[$token] = true; event_log($mode, $id);
                            }
                        }
                        if (($command === 0x17 || $command === 0x03) && $sql !== '') {
                            event_log('execute', $id, ['kind' => $kind]);
                            $match = empty($used[$token]) && (
                                ($kind === 'lock' && in_array($mode, ['lock_error', 'disconnect_before_lock'], true))
                                || ($kind === 'clock' && $mode === 'disconnect_after_lock')
                                || ($kind === 'write' && in_array($mode, ['write_error', 'disconnect_before_write', 'drop_write_response', 'lose_owner', 'pause_write', 'error_2006', 'error_2013'], true))
                                || ($kind === 'cleanup' && $mode === 'cleanup_error')
                                || ($kind === 'release' && $mode === 'release_error'));
                            if ($match) {
                                $used[$token] = true; event_log($mode, $id, ['connection_id' => $s['connection_id'] ?? 0]);
                                if (str_starts_with($mode, 'disconnect_')) { unset($s); close_session($id); break; }
                                if ($mode === 'drop_write_response') { $s['drop_write_response'] = true; }
                                elseif ($mode === 'lose_owner') {
                                    $s['release_before_write'] = $wire;
                                    send_packet($s['server'], packet(chr(0x03) . 'DO RELEASE_ALL_LOCKS()'));
                                    continue;
                                } elseif ($mode === 'pause_write') { $s['paused'] = $wire; continue; }
                                else {
                                    $number = $mode === 'error_2006' ? 2006 : ($mode === 'error_2013' ? 2013 : 1644);
                                    send_packet($s['client'], packet("\xff" . pack('v', $number) . '#HY000Isolated injected failure', 1));
                                    continue;
                                }
                            }
                        }
                        send_packet($s['server'], $wire);
                    }
                } catch (Throwable $error) { unset($s); close_session($id); break; }
            }
            unset($s);
            break;
        }
    }
}
foreach (array_keys($sessions) as $id) { close_session($id); }
fclose($listener);
