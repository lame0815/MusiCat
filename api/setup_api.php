<?php
declare(strict_types=1);

function setup_connect(bool $withDb = true): PDO
{
    $dsn = 'mysql:host=' . DB_HOST . ($withDb ? ';dbname=' . DB_NAME : '') . ';charset=utf8mb4';
    return new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 3,
    ]);
}

/**
 * @return string ok | no_connection | no_database | no_schema
 */
function setup_status(): string
{
    try {
        setup_connect(false);
    } catch (PDOException $e) {
        error_log('MusiCat setup: ' . $e->getMessage());
        return 'no_connection';
    }

    try {
        $pdo = setup_connect();
    } catch (PDOException $e) {
        error_log('MusiCat setup: ' . $e->getMessage());
        return ((int)($e->errorInfo[1] ?? 0)) === 1049 ? 'no_database' : 'no_connection';
    }

    try {
        foreach (SETUP_REQUIRED_TABLES as $table) {
            $st = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($table));
            if (!$st || !$st->fetch()) {
                return 'no_schema';
            }
        }
    } catch (PDOException $e) {
        error_log('MusiCat setup: ' . $e->getMessage());
        return 'no_connection';
    }
    return 'ok';
}
