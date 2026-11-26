<?php
defined('ABSPATH') || exit;

/** A private, non-persistent session. Never reconnect, retry, or expose its handle. */
final class PGE_Password_Request_Limiter_Connection
{
    private $handle;

    private function __construct() {}

    public static function open($wpdb)
    {
        $connection = new self();
        try {
            // A drop-in may route to another writer or supply private TLS settings.
            // Do not silently bypass it or guess how to reproduce its connection.
            if (!extension_loaded('mysqli') || !extension_loaded('mysqlnd')
                || !($wpdb instanceof wpdb) || get_class($wpdb) !== 'wpdb'
                || !($wpdb->dbh instanceof mysqli)) {
                throw new RuntimeException('Unsupported limiter connection');
            }
            $address = (string) $wpdb->dbhost;
            if (str_starts_with($address, 'p:') || $address === '') {
                throw new RuntimeException('Unsupported limiter host');
            }
            $parsed = $wpdb->parse_db_host($address);
            if (!$parsed || $parsed[0] === '') {
                throw new RuntimeException('Unsupported limiter host');
            }
            [$host, $port, $socket, $ipv6] = $parsed;
            // Core's parser accepts a prefix: reject trailing, unparsed settings.
            $hostPart = $socket === null ? $address : substr($address, 0, strpos($address, ':/'));
            if (!preg_match('/^(?:\[[0-9a-f:]+\]|[a-z0-9._-]+)(?::[0-9]+)?$/iD', $hostPart)
                && !($ipv6 && filter_var($hostPart, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6))) {
                throw new RuntimeException('Unsupported limiter host');
            }
            if ($port !== null && ($port < 1 || $port > 65535)) {
                throw new RuntimeException('Unsupported limiter port');
            }
            $flags = defined('MYSQL_CLIENT_FLAGS') ? MYSQL_CLIENT_FLAGS : 0;
            $supported = MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_COMPRESS | MYSQLI_CLIENT_FOUND_ROWS
                | MYSQLI_CLIENT_IGNORE_SPACE | MYSQLI_CLIENT_INTERACTIVE;
            if (defined('MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT')) {
                $supported |= MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
            }
            if (!is_int($flags) || ($flags & ~$supported) !== 0) {
                throw new RuntimeException('Unsupported limiter client flags');
            }
            // Read session metadata only; never change the shared connection.
            $tls = @$wpdb->dbh->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
            if (!($tls instanceof mysqli_result)) {
                throw new RuntimeException('Unable to inspect limiter TLS');
            }
            $tlsRow = $tls->fetch_row();
            $tls->free();
            if (!$tlsRow) {
                throw new RuntimeException('Unable to inspect limiter TLS');
            }
            $requiresTls = $tlsRow[1] !== '' || ($flags & MYSQLI_CLIENT_SSL) !== 0;
            if ($requiresTls) {
                $flags |= MYSQLI_CLIENT_SSL;
            }
            $connection->handle = mysqli_init();
            if (!$connection->handle
                || !@$connection->handle->options(MYSQLI_OPT_CONNECT_TIMEOUT, 2)
                || !@$connection->handle->options(MYSQLI_OPT_READ_TIMEOUT, 5)
                || !@$connection->handle->real_connect($ipv6 ? "[$host]" : $host,
                    $wpdb->dbuser, $wpdb->dbpassword, $wpdb->dbname, $port, $socket, $flags)) {
                throw new RuntimeException('Limiter connection failed');
            }
            if ($requiresTls) {
                $newTls = $connection->rows("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
                if (empty($newTls[0]['Value'])) {
                    throw new RuntimeException('Limiter TLS required');
                }
            }
            $charset = $wpdb->dbh->character_set_name();
            if (!$charset || !@$connection->handle->set_charset($charset)) {
                throw new RuntimeException('Limiter charset failed');
            }
            if ($wpdb->collate !== '') {
                $connection->execute('SET SESSION collation_connection = ?', [$wpdb->collate]);
            }
            // Only this freshly created session is affected, including init_connect state.
            $connection->execute('ROLLBACK');
            $connection->execute('SET SESSION autocommit = 1');
            if ((int) $connection->scalar('SELECT @@SESSION.autocommit') !== 1) {
                throw new RuntimeException('Limiter autocommit required');
            }
            if ($connection->scalar('SELECT ENGINE FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$wpdb->options]) !== 'InnoDB'
                || !$connection->rows('SELECT INDEX_NAME FROM information_schema.STATISTICS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0
                    GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = ?
                    AND MAX(SUB_PART) IS NULL', [$wpdb->options, 'option_name'])) {
                throw new RuntimeException('Limiter atomic storage required');
            }
            return $connection;
        } catch (Throwable $error) {
            $connection->close();
            // Do not propagate driver messages (which can contain connection details).
            throw new RuntimeException('Limiter connection unavailable');
        }
    }

    private function run($sql, array $parameters)
    {
        // No wpdb callbacks, ping, fallback, retry, or global mysqli_report changes.
        $result = @$this->handle->execute_query($sql, $parameters);
        if ($result === false || $this->handle->warning_count !== 0) {
            if ($result instanceof mysqli_result) {
                $result->free();
            }
            throw new RuntimeException('Limiter database operation failed');
        }
        return $result;
    }

    public function rows($sql, array $parameters = [])
    {
        $result = $this->run($sql, $parameters);
        if (!($result instanceof mysqli_result)) {
            throw new RuntimeException('Limiter result unavailable');
        }
        try {
            return $result->fetch_all(MYSQLI_ASSOC);
        } finally {
            $result->free();
        }
    }

    public function scalar($sql, array $parameters = [])
    {
        $rows = $this->rows($sql, $parameters);
        return $rows ? reset($rows[0]) : null;
    }

    public function execute($sql, array $parameters = [])
    {
        if ($this->run($sql, $parameters) !== true) {
            throw new RuntimeException('Limiter write result unavailable');
        }
    }

    public function close()
    {
        $handle = $this->handle;
        $this->handle = null;
        if (!$handle) {
            return true;
        }
        try {
            return @$handle->close();
        } catch (Throwable $error) {
            return false;
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
