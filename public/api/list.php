<?php
declare(strict_types=1);

// Buffer all output so stray bytes (a BOM or whitespace in an included file,
// or PHP warnings) can never corrupt the JSON or block the HTTP status code.
ob_start();
ini_set('display_errors', '0');
ini_set('log_errors', '1');

/**
 * MDRRMO Response Emergency System
 * Command Center - Incident List API
 *
 * Endpoint:
 * GET /api/list.php
 *
 * Optional query parameters:
 * ?status=reported
 * ?type=Flood
 * ?limit=100
 *
 * Each incident that has a saved photo also gets a photo_url
 * (served by photo.php, which must be in the same folder as this file).
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

/**
 * Send a JSON response without conflicting with other API files.
 */
function mdrrmoIncidentListResponse(
    int $statusCode,
    array $payload
): void {
    // Throw away anything printed before this point (warnings, BOM, etc.).
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($statusCode);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

/**
 * Handle CORS preflight requests.
 */
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/**
 * Only GET requests are allowed.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');

    mdrrmoIncidentListResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET to retrieve incidents.'
    ]);
}

try {
    /**
     * Load the PostgreSQL connection helper.
     *
     * FIX: the constant is __DIR__ (two underscores each side), and the
     * path depends on how deep this file is:
     *   public/api/list.php            -> ../../src
     *   public/api/incidents/list.php  -> ../../../src
     */
    $databaseFile = null;

    foreach ([
        __DIR__ . '/../../src/db_connection.php',
        __DIR__ . '/../../../src/db_connection.php',
    ] as $candidate) {
        if (is_file($candidate) && is_readable($candidate)) {
            $databaseFile = $candidate;
            break;
        }
    }

    if ($databaseFile === null) {
        throw new RuntimeException(
            'src/db_connection.php was not found relative to ' . __DIR__
        );
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() is not defined in db_connection.php.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database helper did not return a valid PDO connection.'
        );
    }

    /**
     * Build the incident query.
     */
    $sql = '
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            reported_at
        FROM public.emergency_incidents
        WHERE 1 = 1
    ';

    $params = [];

    /**
     * Optional status filter.
     * Example: ?status=reported
     */
    if (
        isset($_GET['status']) &&
        trim((string) $_GET['status']) !== ''
    ) {
        $sql .= ' AND LOWER(status) = LOWER(:status)';
        $params['status'] = trim((string) $_GET['status']);
    }

    /**
     * Optional emergency type filter.
     * Example: ?type=Flood
     */
    if (
        isset($_GET['type']) &&
        trim((string) $_GET['type']) !== ''
    ) {
        $sql .= ' AND LOWER(emergency_type) = LOWER(:type)';
        $params['type'] = trim((string) $_GET['type']);
    }

    /**
     * Validate the requested limit.
     * Default: 100; minimum: 1; maximum: 500.
     */
    $requestedLimit = filter_input(
        INPUT_GET,
        'limit',
        FILTER_VALIDATE_INT
    );

    if ($requestedLimit === false || $requestedLimit === null) {
        $requestedLimit = 100;
    }

    $limit = max(1, min(500, $requestedLimit));

    $sql .= '
        ORDER BY reported_at DESC NULLS LAST, incident_id DESC
        LIMIT ' . $limit;

    /**
     * Execute the query.
     */
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /**
     * Look up saved photos in a separate query. If the incident_photos
     * table is missing or this query fails, the incident list still works
     * and photo_url is simply null.
     */
    $photoTokens = [];

    if ($incidents) {
        try {
            $incidentIds = array_map(
                static fn (array $row): int => (int) $row['incident_id'],
                $incidents
            );

            $placeholders = implode(
                ',',
                array_fill(0, count($incidentIds), '?')
            );

            $photoStmt = $pdo->prepare(
                'SELECT incident_id, photo_token
                   FROM public.incident_photos
                  WHERE incident_id IN (' . $placeholders . ')'
            );
            $photoStmt->execute($incidentIds);

            foreach ($photoStmt->fetchAll(PDO::FETCH_ASSOC) as $photoRow) {
                $photoTokens[(int) $photoRow['incident_id']] =
                    (string) $photoRow['photo_token'];
            }
        } catch (Throwable $photoError) {
            error_log(
                'MDRRMO incident list photo lookup error: ' .
                $photoError->getMessage()
            );
        }
    }

    /**
     * Build the public address of photo.php (same folder as this file).
     */
    $forwardedProto = strtolower(
        trim(explode(
            ',',
            (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')
        )[0])
    );

    if ($forwardedProto === 'http' || $forwardedProto === 'https') {
        $scheme = $forwardedProto;
    } else {
        $scheme = (
            !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
        ) ? 'https' : 'http';
    }

    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $basePath = rtrim(
        str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))),
        '/'
    );

    $photoBase = $host !== ''
        ? $scheme . '://' . $host . $basePath . '/photo.php?t='
        : '';

    /**
     * Convert numeric database values to JSON numbers
     * for the Command Center map and dashboard.
     */
    foreach ($incidents as &$incident) {
        if (isset($incident['incident_id'])) {
            $incident['incident_id'] =
                (int) $incident['incident_id'];
        }

        if (
            isset($incident['persons_affected']) &&
            is_numeric($incident['persons_affected'])
        ) {
            $incident['persons_affected'] =
                (int) $incident['persons_affected'];
        }

        foreach (
            ['latitude', 'longitude', 'gps_accuracy'] as $field
        ) {
            if (
                isset($incident[$field]) &&
                is_numeric($incident[$field])
            ) {
                $incident[$field] =
                    (float) $incident[$field];
            }
        }

        $incidentKey = (int) ($incident['incident_id'] ?? 0);

        $incident['photo_url'] = (
            $photoBase !== '' && isset($photoTokens[$incidentKey])
        ) ? $photoBase . $photoTokens[$incidentKey] : null;
    }

    unset($incident);

    /**
     * Return the incident data.
     */
    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);

} catch (Throwable $e) {
    /**
     * Log technical details on the server only.
     */
    error_log(
        'MDRRMO incident list API error: ' .
        get_class($e) . ': ' . $e->getMessage() .
        ' in ' . $e->getFile() . ':' . $e->getLine()
    );

    mdrrmoIncidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}
