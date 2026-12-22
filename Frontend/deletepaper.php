<?php
require_once __DIR__ . '/../app/bootstrap.php';
app_require_user($pdo);
http_response_code(410);
exit('Use the paper actions inside its private research room.');
