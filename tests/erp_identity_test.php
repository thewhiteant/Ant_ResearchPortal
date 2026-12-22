<?php
declare(strict_types=1);
$testDatabase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'research-portal-' . bin2hex(random_bytes(8)) . '.sqlite';
putenv('RESEARCH_PORTAL_DB=' . $testDatabase);
require_once __DIR__ . '/../app/bootstrap.php';

$failures = [];
function expect(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) $failures[] = $message;
}

$identity = app_parse_erp_identity([
    'user' => [
        'id' => 'erp-123',
        'name' => 'Researcher',
        'email' => 'researcher@example.org',
        'roles' => [['name' => 'researcher'], ['slug' => 'reviewer']],
    ],
], 'fallback');
expect($identity['external_id'] === 'erp-123', 'Identity must use the ERP user ID');
expect($identity['erp_roles'] === ['researcher', 'reviewer'], 'ERP role names must be retained');
expect(!$identity['is_superuser'], 'Ordinary ERP roles must not grant platform administration');
expect(app_length('গবেষণা📚') === 7, 'Text length limits must count Unicode characters consistently');
expect(app_text('📚ABC', 1) === '📚', 'Text truncation must not split UTF-8 characters');

$roleless = app_parse_erp_identity(['user' => ['id' => 'erp-124', 'name' => 'Basic User']], 'fallback');
expect($roleless['erp_roles'] === [], 'An absent ERP role must remain absent');
expect(!app_user_can_create_room(['erp_roles_json' => json_encode($roleless['erp_roles'])]), 'An account without an ERP role cannot create a room');

$failedWithoutId = false;
try {
    app_parse_erp_identity(['user' => ['name' => 'No stable ID']], 'fallback');
} catch (RuntimeException $error) {
    $failedWithoutId = true;
}
expect($failedWithoutId, 'ERP login response without a stable identity must be rejected');

if ($failures) {
    echo "FAILED\n" . implode("\n", $failures) . "\n";
} else {
    echo "PASS: ERP identity mapping and room role policy\n";
}
unset($pdo);
gc_collect_cycles();
if (is_file($testDatabase)) unlink($testDatabase);
