<?php
declare(strict_types=1);

/**
 * MDRRMO Incident Photo API
 * GET /api/photo.php?t=<32-character photo token>
 *
 * Serves a photo saved by create.php. The token is random, so photos
 * cannot be found by guessing incident numbers.
 * Put this file in the same folder as create.php.
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');

$token = (string)($_GET['t'] ?? '');

if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
    http_response_code(404);
    exit;
}

$dbFile = null;
foreach ([
    __DIR__ . '/../../src/db_connection.php',
    __DIR__ . '/../../../src/db_connection.php',
] as $candidate) {
    if (is_file($candidate)) {
        $dbFile = $candidate;
        break;
    }
}

if ($dbFile === null) {
    error_log('MDRRMO photo API: src/db_connection.php not found relative to ' . __DIR__);
    http_response_code(500);
    exit;
}

require_once $dbFile;

try {
    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException('Database connection helper was not loaded.');
    }

    $pdo = getDatabaseConnection();

    $stmt = $pdo->prepare(
        'SELECT mime_type, photo_data
           FROM public.incident_photos
          WHERE photo_token = :token'
    );
    $stmt->execute([':token' => $token]);
    $stmt->bindColumn(1, $mime);
    $stmt->bindColumn(2, $data, PDO::PARAM_LOB);

    if (!$stmt->fetch(PDO::FETCH_BOUND)) {
        http_response_code(404);
        exit;
    }

    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    if (!in_array($mime, $allowedMimes, true)) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');

    echo is_resource($data) ? stream_get_contents($data) : $data;
} catch (Throwable $e) {
    error_log('MDRRMO photo API error: ' . $e->getMessage());
    http_response_code(500);
}
