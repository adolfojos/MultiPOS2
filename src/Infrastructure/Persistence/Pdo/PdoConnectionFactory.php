<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo;

use PDO;
use RuntimeException;

final readonly class PdoConnectionFactory
{
    public static function createMysql(
        string $host,
        int $port,
        string $database,
        string $username,
        string $password,
    ): PDO {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database);

        return new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public static function createSqlite(string $path = ':memory:'): PDO
    {
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON;');

        return $pdo;
    }

    public static function fromEnvironment(): PDO
    {
        $driver = strtolower(self::envString('DB_DRIVER', 'sqlite'));

        if ($driver === 'mysql') {
            $host = self::envString('DB_HOST', '127.0.0.1');
            $port = (int) self::envString('DB_PORT', '3306');
            $database = self::envString('DB_DATABASE', 'multipos2');
            $username = self::envString('DB_USERNAME', 'root');
            $password = self::envString('DB_PASSWORD', '');

            return self::createMysql($host, $port, $database, $username, $password);
        }

        if ($driver === 'sqlite') {
            $path = self::envString('DB_SQLITE_PATH', dirname(__DIR__, 4) . '/var/multipos2.sqlite');

            if ($path !== ':memory:') {
                $dir = dirname($path);

                if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new RuntimeException(sprintf('No se pudo crear el directorio para SQLite: %s', $dir));
                }
            }

            return self::createSqlite($path);
        }

        throw new RuntimeException(sprintf('Driver de base de datos no soportado: %s', $driver));
    }

    private static function envString(string $key, string $default): string
    {
        $fromEnv = $_ENV[$key] ?? null;

        if (is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }

        $fromGetEnv = getenv($key);

        if (is_string($fromGetEnv) && $fromGetEnv !== '') {
            return $fromGetEnv;
        }

        return $default;
    }
}
