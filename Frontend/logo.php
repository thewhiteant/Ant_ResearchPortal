<?php
declare(strict_types=1);

$logoPath = dirname(__DIR__) . '/logo.svg';
if (!is_file($logoPath) || !is_readable($logoPath)) {
    http_response_code(404);
    exit('Logo not found.');
}

header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($logoPath);
