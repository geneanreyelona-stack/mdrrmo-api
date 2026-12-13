<?php
declare(strict_types=1);

// Used by the Docker entrypoint and /health.php. Never include an HTTP list handler here.
require_once __DIR__ . '/src/db_connection.php';
$cli = PHP_SAPI === 'cli';
if (!$cli) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        echo '{"status":"method_not_allowed"}';
        exit;
    }
}
try {
    $pdo = getDatabaseConnection();
    // Existing installations only. --initialize validates the schema without modifying data.
    $pdo->query('SELECT incident_id, emergency_type, description, persons_affected, latitude,
        longitude, gps_accuracy, status, reported_at, updated_at
        FROM public.emergency_incidents LIMIT 0');
    echo '{"status":"ok","service":"mdrrmo-api","storage":"postgresql"}' . PHP_EOL;
} catch (Throwable $error) {
    error_log('MDRRMO database readiness failed: '.get_class($error).' ('.$error->getCode().')');
    if ($cli) exit(1);
    http_response_code(503);
    echo '{"status":"database_unavailable"}';
}

