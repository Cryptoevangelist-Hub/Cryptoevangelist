<?php
/**
 * Eva - database access (PDO, prepared statements only).
 */
declare(strict_types=1);

/**
 * Returns a shared PDO connection.
 *
 * @throws EvaException (503 db_unavailable) when the connection cannot be made.
 */
function eva_db(array $cfg): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = (string) $cfg['db_dsn'];
    if ($dsn === '') {
        if ($cfg['db_name'] === '' || $cfg['db_user'] === '') {
            throw new EvaException('db_unavailable', 'Knowledge service is not configured.', 503, ['reason' => 'not_configured']);
        }
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['db_host'],
            $cfg['db_port'],
            $cfg['db_name'],
            $cfg['db_charset']
        );
    }

    try {
        $pdo = new PDO($dsn, (string) $cfg['db_user'], (string) $cfg['db_pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 4,
            PDO::MYSQL_ATTR_SSL_CA        => '/home/master/eva-private/ca.pem',
            PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
        ]);
    } catch (PDOException $e) {
        // The message can contain the host/user but never the password.
        eva_log($cfg, 'DB connection failed: ' . $e->getMessage());
        throw new EvaException('db_unavailable', 'Knowledge service is temporarily unavailable.', 503, [], $e);
    }

    return $pdo;
}
