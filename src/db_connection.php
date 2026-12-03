<?php
declare(strict_types=1);

/**
 * MDRRMO Database Connection
 * File: src/db_connection.php
 *
 * PostgreSQL connection using Render environment variables.
 * Do not add a closing PHP tag at the end of this file.
 */

function getDatabaseConnection(): PDO
{
    static $pdo = null;

    // Reuse the connection if it already exists.
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    try {
        // Option 1: Use Render's DATABASE_URL.
        $databaseUrl = getenv('DATABASE_URL');

        if ($databaseUrl !== false && trim($databaseUrl) !== '') {

            $db = parse_url($databaseUrl);

            if ($db === false) {
                throw new RuntimeException('Invalid DATABASE_URL format.');
            }

            $host = $db['host'] ?? '';
            $port = $db['port'] ?? 5432;
            $dbname = isset($db['path'])
                ? ltrim($db['path'], '/')
                : '';

            $username = isset($db['user'])
                ? rawurldecode($db['user'])
                : '';

            $password = isset($db['pass'])
                ? rawurldecode($db['pass'])
                : '';

            if ($host === '' || $dbname === '' || $username === '') {
                throw new RuntimeException(
                    'DATABASE_URL is missing required connection details.'
                );
            }

        } else {

            // Option 2: Use individual environment variables.
            $host = getenv('DB_HOST') ?: '';
            $port = getenv('DB_PORT') ?: '5432';
            $dbname = getenv('DB_NAME') ?: '';
            $username = getenv('DB_USER') ?: '';
            $password = getenv('DB_PASSWORD') ?: '';

            if (
                $host === '' ||
                $dbname === '' ||
                $username === ''
            ) {
                throw new RuntimeException(
                    'Database environment variables are incomplete.'
                );
            }
        }

        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s;sslmode=require',
            $host,
            $port,
            $dbname
        );

        $pdo = new PDO(
            $dsn,
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => false
            ]
        );

        return $pdo;

    } catch (Throwable $e) {

        error_log(
            'MDRRMO database connection error: ' .
            $e->getMessage()
        );

        throw new RuntimeException(
            'Unable to connect to the database.',
            0,
            $e
        );
    }
}
