<?php
defined('ABSPATH') || exit;

/** Shared gate for retrieve_password(), before reset-key creation and mail.
 * Storage is private, non-autoloaded options, accessed directly (never through
 * the options cache). One MySQL named lock serializes read/check/write across
 * PHP processes. One multi-row INSERT atomically reserves every applicable
 * bucket. Requires the same single-writer MySQL topology as existing PGE locks.
 */
final class PGE_Password_Request_Limiter
{
    const PREFIX = '_pge_pwrl_';
    const MESSAGE = 'ØªÙ… Ø¨Ù„ÙˆØº Ø§Ù„Ø­Ø¯ Ø§Ù„Ù…Ø¤Ù‚Øª Ù„Ø·Ù„Ø¨Ø§Øª ÙƒÙ„Ù…Ø© Ø§Ù„Ù…Ø±ÙˆØ±. ÙŠØ±Ø¬Ù‰ Ø§Ù„Ø§Ù†ØªØ¸Ø§Ø± Ù‚Ù„ÙŠÙ„Ù‹Ø§ Ø«Ù… Ø§Ù„Ù…Ø­Ø§ÙˆÙ„Ø© Ù…Ø¬Ø¯Ø¯Ù‹Ø§.';
    const UNAVAILABLE = 'ØªØ¹Ø°Ø± Ø¥ÙƒÙ…Ø§Ù„ Ø·Ù„Ø¨ Ø±Ø§Ø¨Ø· ÙƒÙ„Ù…Ø© Ø§Ù„Ù…Ø±ÙˆØ± Ø­Ø§Ù„ÙŠÙ‹Ø§. Ø­Ø§ÙˆÙ„ Ù„Ø§Ø­Ù‚Ù‹Ø§ØŒ Ø£Ùˆ ØªÙˆØ§ØµÙ„ Ù…Ø¹ Ø§Ù„Ø¯Ø¹Ù… Ø¥Ø°Ø§ Ø§Ø³ØªÙ…Ø±Øª Ø§Ù„Ù…Ø´ÙƒÙ„Ø©.';
    // Give delayed mail two minutes to arrive before replacing its link. Permit
    // two further attempts within 30 minutes, while allowing 20 different
    // requests per 15 minutes from a shared peer. These are bounded starting
    // policies, not measured delivery guarantees or distributed-attack protection.
    const EMAIL_COOLDOWN = 120;
    const EMAIL_WINDOW = 1800;
    const EMAIL_LIMIT = 3;
    const SOURCE_WINDOW = 900;
    const SOURCE_LIMIT = 20;

    public static function register()
    {
        add_filter('lostpassword_errors', [self::class, 'filter'], PHP_INT_MAX, 2);
    }

    public static function filter($errors, $user)
    {
        // Viewing pages, activation mail, and non-request background work do not count.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return $errors;
        }
        $input = $_POST['user_login'] ?? '';
        if (!is_string($input)) {
            return new WP_Error('pge_password_request_invalid', self::UNAVAILABLE);
        }
        // Core also accepts usernames: map a resolved username to its account email
        // so switching between username/email/case cannot bypass the email budget.
        $identity = $user && !empty($user->user_email) ? $user->user_email : wp_unslash($input);
        $identity = strtolower(trim($identity));
        // Never trust client-provided forwarding headers. A reverse proxy must
        // establish REMOTE_ADDR correctly in server configuration before deployment.
        $packed = @inet_pton((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $source = $packed === false ? 'unknown-peer' : bin2hex($packed);
        if ($packed !== false && strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $source = bin2hex(substr($packed, 12));
        }
        $result = self::reserve($identity, $source);
        if ($result === 'limited') {
            // Replace lookup errors, too: limited responses must not reveal existence.
            return new WP_Error('pge_password_request_limited', self::MESSAGE);
        }
        if ($result !== 'allowed') {
            return new WP_Error('pge_password_request_unavailable', self::UNAVAILABLE);
        }
        return $errors;
    }

    private static function reserve($identity, $source)
    {
        global $wpdb;
        $connection = null;
        $locked = false;
        $result = 'unavailable';
        try {
            $table = $wpdb->options;
            if (!is_string($table) || !preg_match('/^[a-zA-Z0-9_]+$/D', $table)) {
                return 'unavailable';
            }
            $lock = substr('pge_pwrl_' . hash('sha256', $table), 0, 64);
            // Salt resolution can invoke WordPress/database callbacks: do it before the lock.
            $salt = wp_salt('auth');
            $rules = [
                ['email-cooldown:' . $identity, 1, self::EMAIL_COOLDOWN],
                ['email-window:' . $identity, self::EMAIL_LIMIT, self::EMAIL_WINDOW],
                ['source:' . $source, self::SOURCE_LIMIT, self::SOURCE_WINDOW],
            ];
            foreach ($rules as &$rule) {
                $rule[0] = self::PREFIX . hash_hmac('sha256', $rule[0], $salt);
            }
            unset($rule);
            $connection = PGE_Password_Request_Limiter_Connection::open($wpdb);
            if ((int) $connection->scalar('SELECT GET_LOCK(?, 2)', [$lock]) === 1) {
                $locked = true;
                $result = self::reserve_locked($connection, $table, $lock, $rules);
            }
        } catch (Throwable $error) {
            $result = 'unavailable';
        } finally {
            if ($connection !== null) {
                try {
                    if ($locked && (int) $connection->scalar('SELECT RELEASE_LOCK(?)', [$lock]) !== 1) {
                        $result = 'unavailable';
                    }
                } catch (Throwable $error) {
                    $result = 'unavailable';
                } finally {
                    if (!$connection->close()) {
                        $result = 'unavailable';
                    }
                }
            }
        }
        return $result;
    }

    private static function reserve_locked($connection, $table, $lock, array $rules)
    {
        $now = (int) $connection->scalar('SELECT UNIX_TIMESTAMP()');
        if ($now <= 0) {
            return 'unavailable';
        }
        $writes = [];
        foreach ($rules as [$name, $limit, $window]) {
            $value = $connection->scalar("SELECT option_value FROM `$table` WHERE option_name = ?", [$name]);
            $until = 0;
            $count = 0;
            if ($value !== null) {
                if (!preg_match('/^([0-9]+):([0-9]+)$/D', $value, $parts)) {
                    return 'unavailable';
                }
                $until = (int) $parts[1];
                $count = (int) $parts[2];
            }
            if ($until <= $now) {
                $until = $now + $window;
                $count = 0;
            }
            if ($count >= $limit) {
                return 'limited'; // No writes or window extension on rejection.
            }
            $writes[$name] = $until . ':' . ($count + 1);
        }
        $parameters = [];
        foreach ($writes as $name => $value) {
            $parameters[] = $name;
            $parameters[] = $value;
        }
        $parameters[] = $lock;
        // One statement, all three rows or none. The server evaluates ownership
        // within the write itself, never in a separate pre-write connection-ID check.
        $connection->execute("INSERT INTO `$table` (option_name, option_value, autoload)
            SELECT reservation.n, reservation.v, 'no'
            FROM (SELECT ? AS n, ? AS v UNION ALL SELECT ?, ? UNION ALL SELECT ?, ?) AS reservation
            WHERE IS_USED_LOCK(?) = CONNECTION_ID()
            ON DUPLICATE KEY UPDATE option_value = reservation.v, autoload = 'no'", $parameters);
        // Affected rows alone cannot distinguish guarded-out/no-op reservations.
        // Verify all values and ownership while still holding the same session lock.
        $rows = $connection->rows("SELECT option_name, option_value, autoload FROM `$table`
            WHERE option_name IN (?, ?, ?) AND IS_USED_LOCK(?) = CONNECTION_ID()",
            array_merge(array_keys($writes), [$lock]));
        if (count($rows) !== 3) {
            return 'unavailable';
        }
        foreach ($rows as $row) {
            if (!isset($writes[$row['option_name']])
                || $writes[$row['option_name']] !== $row['option_value'] || $row['autoload'] !== 'no') {
                return 'unavailable';
            }
        }
        $connection->execute("DELETE FROM `$table` WHERE option_name LIKE ?
            AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= ? LIMIT 100",
            [addcslashes(self::PREFIX, '_%\\') . '%', $now]);
        return 'allowed';
    }
}
