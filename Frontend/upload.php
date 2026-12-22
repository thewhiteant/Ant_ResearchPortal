<?php
require_once __DIR__ . '/../app/bootstrap.php';
app_require_user($pdo);
app_redirect('home.php');
