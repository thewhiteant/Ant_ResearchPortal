<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$servername = getenv('LEGACY_DB_HOST') ?: 'localhost';
$username = getenv('LEGACY_DB_USER') ?: 'root';
$password = getenv('LEGACY_DB_PASSWORD') ?: '';
$database = getenv('LEGACY_DB_NAME') ?: 'rpdatabase';

$conn = new mysqli($servername, $username, $password, $database);
$conn->set_charset('utf8mb4');
