
<?php

/**
 * MDRRMO Emergency Reporting API
 * Endpoint: POST /api/incidents/create.php
 */

// =====================================================
// 1. CORS CONFIGURATION
// =====================================================

$allowedOrigin = 'https://mdrrmo-constituents-sbsi.hatchable.site';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Access-Control-Max-Age: 86400');
header('Vary: Origin');

if ($origin === $allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
}

// Handle browser preflight before loading the database.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// =====================================================
// 2. JSON RESPONSE HELPER
// =====================================================

function respond(int $status, array $data): void
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// =====================================================
// 3. ALLOW POST REQUESTS ONLY
// =====================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'Method not allowed. Please use POST.'
    ]);
}

// =====================================================
// 4. LOAD DATABASE CONNECTION
// =====================================================

try {
    require_once __DIR__ . '/../../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection function was not found.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database connection did not return a PDO instance.'
        );
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // =================================================
    // 5. GET FORM DATA
    // =================================================

    $emergencyType = trim($_POST['emergency_type'] ?? '');
    $description = trim($_POST['description'] ?? '');

    $personsAffectedRaw = $_POST['persons_affected'] ?? null;
    $latitudeRaw = $_POST['latitude'] ?? null;
    $longitudeRaw = $_POST['longitude'] ?? null;
    $gpsAccuracyRaw = $_POST['gps_accuracy'] ?? null;

    // =================================================
    // 6. VALIDATE EMERGENCY TYPE
    // =================================================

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

    // =================================================
    // 7. VALIDATE DESCRIPTION
    // =================================================

    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Emergency description is required.'
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'Description must not exceed 5000 characters.'
        ]);
    }

    // =================================================
    // 8. VALIDATE PERSONS AFFECTED
    // =================================================

    if (
        $personsAffectedRaw === null ||
        filter_var($personsAffectedRaw, FILTER_VALIDATE_INT) === false
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Persons affected must be a whole number.'
        ]);
    }

    $personsAffected = (int) $personsAffectedRaw;

    if ($personsAffected < 0) {
        respond(422, [
            'success' => false,
            'message' => 'Persons affected cannot be negative.'
        ]);
    }

    // =================================================
    // 9. VALIDATE GPS COORDINATES
    // =================================================

    if (
        $latitudeRaw === null ||
        $longitudeRaw === null ||
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float) $latitudeRaw;
    $longitude = (float) $longitudeRaw;

    if ($latitude < -90 || $latitude > 90) {
        respond(422, [
            'success' => false,
            'message' => 'Latitude must be between -90 and 90.'
        ]);
    }

    if ($longitude < -180 || $longitude > 180) {
        respond(422, [
            'success' => false,
            'message' => 'Longitude must be between -180 and 180.'
        ]);
    }

    // =================================================
    // 10. VALIDATE GPS ACCURACY
    // =================================================

    $gpsAccuracy = null;

    if (
        $gpsAccuracyRaw !== null &&
        $gpsAccuracyRaw !== ''
    ) {
        if (!is_numeric($gpsAccuracyRaw)) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a valid number.'
            ]);
        }

        $gpsAccuracy = (float) $gpsAccuracyRaw;

        if ($gpsAccuracy < 0) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy cannot be negative.'
            ]);
        }
    }

    // =================================================
    // 11. OPTIONAL PHOTO VALIDATION
    // =================================================

    // Note: This validates the photo but does not save it.
    // Permanent photo storage requires an upload-storage setup.

    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {
        $photo = $_FILES['photo'];

        if ($photo['error'] !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'Photo upload failed.'
            ]);
        }

        if ($photo['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'Photo must not exceed 5 MB.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($photo['tmp_name']);

        $allowedMimeTypes = [
            'image/jpeg',
            'image/png',
            'image/webp'
        ];

        if (!in_array($mimeType, $allowedMimeTypes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Only JPG, PNG, and WEBP photos are allowed.'
            ]);
        }
    }

    // =================================================
    // 12. INSERT INCIDENT INTO POSTGRESQL / POSTGIS
    // =================================================

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            geom
        )
        VALUES (
            :emergency_type,
            :description,
            :persons_affected,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(
                    :geom_longitude,
                    :geom_latitude
                ),
                4326
            )
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':description' => $description,
        ':persons_affected' => $personsAffected,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $gpsAccuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Incident was not returned after insertion.'
        );
    }

    // =================================================
    // 13. SUCCESS RESPONSE
    // =================================================

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int) $incident['incident_id'],
        'reference_number' => 'MDRRMO-' . $incident['incident_id'],
        'reported_at' => $incident['reported_at']
    ]);

} catch (Throwable $e) {

    // Log technical details in Render logs.
    error_log(
        'MDRRMO INCIDENT API ERROR: ' .
        $e->getMessage()
    );

    // Do not expose database credentials or internal errors.
    respond(500, [
        'success' => false,
        'message' => 'Unable to submit emergency report. Please try again later.'
    ]);
}
