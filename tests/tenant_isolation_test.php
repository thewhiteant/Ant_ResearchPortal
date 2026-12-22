<?php
declare(strict_types=1);
$testDatabase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'research-portal-' . bin2hex(random_bytes(8)) . '.sqlite';
putenv('RESEARCH_PORTAL_DB=' . $testDatabase);
require_once __DIR__ . '/../app/bootstrap.php';

$failures = [];
function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) $failures[] = $message;
}

$pdo->beginTransaction();
$pdo->exec("DELETE FROM team_members");
$pdo->exec("DELETE FROM teams");
$pdo->exec("DELETE FROM users");

$pdo->exec("INSERT INTO users (external_id,display_name,email,erp_verified,erp_roles_json) VALUES ('A','User A','a@example.test',1,'[\"researcher\"]'),('B','User B','b@example.test',1,'[]')");
$stmt = $pdo->query("SELECT id,external_id FROM users");
$ids = [];
foreach ($stmt as $row) $ids[$row['external_id']] = (int)$row['id'];
$pdo->exec("INSERT INTO teams (name,created_by) VALUES ('Team A'," . $ids['A'] . "),('Team B'," . $ids['B'] . ")");
$stmt = $pdo->query("SELECT id,name FROM teams");
$teamIds = [];
foreach ($stmt as $row) $teamIds[$row['name']] = (int)$row['id'];
$pdo->prepare("INSERT INTO team_members(team_id,user_id,role,status) VALUES (?,?, 'researcher','active')")->execute([$teamIds['Team A'],$ids['A']]);
$pdo->prepare("INSERT INTO team_members(team_id,user_id,role,status) VALUES (?,?, 'researcher','active')")->execute([$teamIds['Team B'],$ids['B']]);
$pdo->prepare("INSERT INTO research_papers(team_id,uploaded_by,title,stored_name,original_name,file_size,mime_type) VALUES (?,?,?,?,?,?,?)")->execute([$teamIds['Team A'],$ids['A'],'A only','a.pdf','a.pdf',1,'application/pdf']);
$paperId = (int)$pdo->lastInsertId();

check(app_team_membership($pdo, $teamIds['Team A'], $ids['A']) !== null, 'User A should belong to Team A');
check(app_team_membership($pdo, $teamIds['Team B'], $ids['A']) === null, 'User A must not belong to Team B');
check(app_user_can_create_room(['erp_roles_json' => '["researcher"]']), 'Any assigned ERP role should enable room creation');
check(!app_user_can_create_room(['erp_roles_json' => '[]']), 'A role-less ERP user must not create a room');
$pdo->prepare("INSERT INTO paper_annotations(paper_id,team_id,user_id,kind,page_number,content) VALUES(?,?,?,'note',1,'private A note')")->execute([$paperId,$teamIds['Team A'],$ids['A']]);
$pdo->prepare("INSERT INTO paper_annotations(paper_id,team_id,user_id,kind,page_number,content) VALUES(?,?,?,'note',1,'private B note')")->execute([$paperId,$teamIds['Team A'],$ids['B']]);
$privateAnnotations = app_private_paper_annotations($pdo, $paperId, $ids['A']);
check(count($privateAnnotations) === 1 && $privateAnnotations[0]['content'] === 'private A note', 'Annotations must only be visible to their owner');
$stmt = $pdo->prepare("SELECT p.id FROM research_papers p JOIN team_members tm ON tm.team_id=p.team_id AND tm.user_id=? AND tm.status='active' WHERE p.id=?");
$stmt->execute([$ids['A'],$paperId]);
check($stmt->fetch() !== false, 'User A should see Team A paper');
$stmt->execute([$ids['B'],$paperId]);
check($stmt->fetch() === false, 'User B must not see Team A paper');

$pdo->prepare("UPDATE team_members SET status='removed' WHERE team_id=? AND user_id=?")->execute([$teamIds['Team A'],$ids['A']]);
check(app_team_membership($pdo, $teamIds['Team A'], $ids['A']) === null, 'Leaving a team must revoke access immediately');

$pdo->rollBack();
unset($stmt, $privateAnnotations);
if ($failures) {
    echo "FAILED\n" . implode("\n", $failures) . "\n";
} else {
    echo "PASS: tenant isolation, role-gated room creation, and private annotations\n";
}
unset($pdo);
gc_collect_cycles();
if (is_file($testDatabase)) unlink($testDatabase);
