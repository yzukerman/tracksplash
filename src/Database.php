<?php

declare(strict_types=1);

namespace Tracksplash;

use PDO;

/**
 * PDO database connection wrapper configured for MariaDB/MySQL in UTC.
 */
final class Database
{
    private PDO $pdo;

    /**
     * @param array{host: string, port: int|string, name: string, user: string, pass: string, charset?: string} $dbConfig
     */
    public function __construct(array $dbConfig)
    {
        $charset = $dbConfig['charset'] ?? 'utf8mb4';
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $dbConfig['host'],
            (int) $dbConfig['port'],
            $dbConfig['name'],
            $charset
        );

        $this->pdo = new PDO($dsn, $dbConfig['user'], $dbConfig['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->pdo->exec("SET time_zone = '+00:00'");
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }
}
