<?php
declare(strict_types=1);
$testDatabase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'research-portal-admin-' . bin2hex(random_bytes(8)) . '.sqlite';
putenv('RESEARCH_PORTAL_DB=' . $testDatabase);
require_once __DIR__ . '/../app/bootstrap.php';

$failures = [];
function admin_room_check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) $failures[] = $message;
}

$insertUser = $pdo->prepare(
    'INSERT INTO users (external_id, display_name, erp_verified, is_suspended, platform_role, erp_roles_json)
     VALUES (?, ?, ?, ?, ?, ?)'
);
$insertUser->execute(['admin-root', 'Super Admin', 1, 0, 'super_admin', '[]']);
$superAdminId = (int)$pdo->lastInsertId();
$insertUser->execute(['admin-moderator', 'Moderator', 1, 0, 'moderator', '[]']);
$moderatorId = (int)$pdo->lastInsertId();
$insertUser->execute(['admin-ordinary', 'Ordinary User', 1, 0, 'member', '[]']);
$ordinaryId = (int)$pdo->lastInsertId();
$insertUser->execute(['room-owner', 'Roleless Owner', 1, 0, 'member', '[]']);
$ownerId = (int)$pdo->lastInsertId();
$insertUser->execute(['room-member', 'Roleless Member', 1, 0, 'member', '[]']);
$memberId = (int)$pdo->lastInsertId();
$insertUser->execute(['room-unverified', 'Unverified User', 0, 0, 'member', '[]']);
$unverifiedId = (int)$pdo->lastInsertId();
$insertUser->execute(['room-suspended', 'Suspended User', 1, 1, 'member', '[]']);
$suspendedId = (int)$pdo->lastInsertId();

$superAdmin = ['id' => $superAdminId, 'platform_role' => 'super_admin'];
$moderator = ['id' => $moderatorId, 'platform_role' => 'moderator'];
$ordinaryUser = ['id' => $ordinaryId, 'platform_role' => 'member'];
admin_room_check(app_user_can_manage_rooms($superAdmin), 'Super admins should manage delegated room creation');
admin_room_check(app_user_can_manage_rooms($moderator), 'Moderators should manage delegated room creation');
admin_room_check(!app_user_can_manage_rooms($ordinaryUser), 'Ordinary users must not manage delegated room creation');

$teamId = app_create_room_for_users($pdo, $superAdmin, 'Admin-created room', 'Description', 'Methods', $ownerId, [$memberId, $ownerId]);
$stmt = $pdo->prepare('SELECT visibility, created_by FROM teams WHERE id = ?');
$stmt->execute([$teamId]);
$room = $stmt->fetch();
admin_room_check($room['visibility'] === 'private', 'An admin-created room must remain private');
admin_room_check((int)$room['created_by'] === $ownerId, 'The selected owner must be the room creator/owner');
$stmt = $pdo->prepare('SELECT user_id, role FROM team_members WHERE team_id = ? ORDER BY user_id');
$stmt->execute([$teamId]);
$memberships = $stmt->fetchAll();
admin_room_check(count($memberships) === 2, 'The owner must not be duplicated when also selected as a member');
$rolesByUser = [];
foreach ($memberships as $membership) $rolesByUser[(int)$membership['user_id']] = $membership['role'];
admin_room_check(($rolesByUser[$ownerId] ?? null) === 'owner', 'A role-less verified ERP account should be assignable as owner');
admin_room_check(($rolesByUser[$memberId] ?? null) === 'researcher', 'A role-less verified ERP account should be assignable as a member');
$stmt = $pdo->prepare("SELECT actor_id, action FROM audit_logs WHERE target_type = 'team' AND target_id = ?");
$stmt->execute([$teamId]);
$audit = $stmt->fetch();
admin_room_check((int)$audit['actor_id'] === $superAdminId && $audit['action'] === 'room.created_by_admin', 'The acting admin must be audited');

$moderatorRoomId = app_create_room_for_users($pdo, $moderator, 'Moderator-created room', '', '', $ownerId, []);
admin_room_check($moderatorRoomId > $teamId, 'Moderators should be able to create delegated rooms');

$teamCount = (int)$pdo->query('SELECT COUNT(*) FROM teams')->fetchColumn();
$ordinaryDenied = false;
try {
    app_create_room_for_users($pdo, $ordinaryUser, 'Denied room', '', '', $ownerId, []);
} catch (RuntimeException $error) {
    $ordinaryDenied = true;
}
admin_room_check($ordinaryDenied, 'Ordinary users must be rejected by the room-creation service');
admin_room_check((int)$pdo->query('SELECT COUNT(*) FROM teams')->fetchColumn() === $teamCount, 'Denied creation must leave no room behind');

foreach ([$unverifiedId, $suspendedId] as $ineligibleId) {
    $rejected = false;
    try {
        app_create_room_for_users($pdo, $superAdmin, 'Invalid recipient room', '', '', $ownerId, [$ineligibleId]);
    } catch (InvalidArgumentException $error) {
        $rejected = true;
    }
    admin_room_check($rejected, 'Unverified or suspended ERP users must not be assigned room access');
    admin_room_check((int)$pdo->query('SELECT COUNT(*) FROM teams')->fetchColumn() === $teamCount, 'Rejected recipients must not leave a partially created room');

    $ineligibleOwnerRejected = false;
    try {
        app_create_room_for_users($pdo, $superAdmin, 'Invalid owner room', '', '', $ineligibleId, []);
    } catch (InvalidArgumentException $error) {
        $ineligibleOwnerRejected = true;
    }
    admin_room_check($ineligibleOwnerRejected, 'Unverified or suspended ERP users must not be assigned as room owner');
    admin_room_check((int)$pdo->query('SELECT COUNT(*) FROM teams')->fetchColumn() === $teamCount, 'Rejected owners must not leave a partially created room');
}

unset($stmt, $room, $memberships, $rolesByUser, $audit, $insertUser, $error, $pdo);
gc_collect_cycles();
if (is_file($testDatabase)) unlink($testDatabase);

if ($failures) {
    echo "FAILED\n" . implode("\n", $failures) . "\n";
    exit(1);
}
echo "PASS: admin-managed private room ownership, membership, eligibility, and audit\n";
