<?php
require_once __DIR__ . '/../app/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['login' => app_current_user($pdo) !== null]);
