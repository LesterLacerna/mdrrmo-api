<?php
declare(strict_types=1);

// Buffer all output so stray bytes (a BOM or whitespace in an included file,
// or PHP warnings) can never corrupt the JSON or block the HTTP status code.
ob_start();
ini_set('display_errors', '0');
ini_set('log_errors', '1');

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Inserts an emergency report into public.emergency_incidents.
 * Creates the required PostGIS geom value from longitude/latitude.
 * Saves the optional photo into public.incident_photos (see photo_table.sql).
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-gcyp.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never
{
    // Throw away anything printed before this point (warnings, BOM, etc.).
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

try {
    // db_connection.php lives in the repository's src directory.
    // FIX: the constant is __DIR__ (two underscores each side), and the
    // path depends on how deep this file is:
    //   public/api/create.php            -> ../../src
    //   public/api/incidents/create.php  -> ../../../src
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
        throw new RuntimeException(
            'src/db_connection.php was not found relative to ' . __DIR__
        );
    }

    require_once $dbFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    // The existing frontend submits FormData.
    $emergencyType = trim((string)($_POST['emergency_type'] ?? ''));
    $description = trim((string)($_POST['description'] ?? ''));
    $personsRaw = $_POST['persons_affected'] ?? null;
    $latitudeRaw = $_POST['latitude'] ?? null;
    $longitudeRaw = $_POST['longitude'] ?? null;
    $accuracyRaw = $_POST['gps_accuracy'] ?? null;

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other'
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, [
            'success' => false,
            'message' => 'Please select a valid emergency type.'
        ]);
    }

    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.'
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'The description must not exceed 5000 characters.'
        ]);
    }

    if (
        $personsRaw === null ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    if (
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;
    $personsAffected = (int)$personsRaw;

    if (
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    /*
     * Optional photo:
     * Validate the uploaded file here. It is saved to public.incident_photos
     * after the incident row has been created (see below).
     */
    $photoTmp = null;
    $photoMime = null;

    if (isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {

        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'The photo upload failed. Please try again.'
            ]);
        }

        if ((int)$_FILES['photo']['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'The photo must not exceed 5 MB.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($_FILES['photo']['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($mime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.'
            ]);
        }

        $photoTmp = $_FILES['photo']['tmp_name'];
        $photoMime = $mime;
    }

    $pdo = getDatabaseConnection();

    /*
     * IMPORTANT:
     * geom is NOT NULL in your database. Build it from longitude
     * first, then latitude, using the WGS84 coordinate reference system.
     *
     * This INSERT assumes the existing columns are:
     * emergency_type, latitude, longitude, gps_accuracy, geom,
     * description, persons_affected, status, reported_at, updated_at.
     */
    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(:geom_longitude, :geom_latitude),
                4326
            ),
            :description,
            :persons_affected,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $accuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude,
        ':description' => $description,
        ':persons_affected' => $personsAffected
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'The database did not return the newly created incident.'
        );
    }

    /*
     * Save the photo (if one was sent) in its own table. A photo problem
     * must never lose the emergency report, so errors here are only logged.
     */
    $photoSaved = false;

    if ($photoTmp !== null) {
        try {
            $photoToken = bin2hex(random_bytes(16));

            $photoStmt = $pdo->prepare(
                'INSERT INTO public.incident_photos
                    (incident_id, photo_token, mime_type, photo_data)
                 VALUES
                    (:incident_id, :photo_token, :mime_type, :photo_data)'
            );

            $photoStmt->bindValue(
                ':incident_id',
                (int)$incident['incident_id'],
                PDO::PARAM_INT
            );
            $photoStmt->bindValue(':photo_token', $photoToken);
            $photoStmt->bindValue(':mime_type', (string)$photoMime);
            $photoStmt->bindValue(
                ':photo_data',
                fopen($photoTmp, 'rb'),
                PDO::PARAM_LOB
            );
            $photoStmt->execute();

            $photoSaved = true;
        } catch (Throwable $photoError) {
            error_log(
                'MDRRMO photo save error: ' . $photoError->getMessage()
            );
        }
    }

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int)$incident['incident_id'],
        'reported_at' => $incident['reported_at'],
        'photo_saved' => $photoSaved
    ]);

} catch (Throwable $e) {
    // Keep detailed errors in Render logs, not in the public response.
    // File and line are included so the next error is quick to locate.
    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage() .
        ' in ' . $e->getFile() . ':' . $e->getLine()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}
