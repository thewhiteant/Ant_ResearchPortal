<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit('Legacy migration must be run from the command line.');
}
require_once APP_ROOT . '/Frontend/server.php';

$pdo->beginTransaction();
$stmt = $pdo->prepare("SELECT id FROM teams WHERE name='Legacy Research Team' LIMIT 1");
$stmt->execute();
$team = $stmt->fetch();
if (!$team) {
    $stmt = $pdo->prepare("SELECT id FROM users LIMIT 1");
    $stmt->execute();
    $owner = $stmt->fetch();
    if (!$owner) {
        $pdo->prepare("INSERT INTO users(external_id,display_name,platform_role) VALUES ('legacy-admin','Legacy Administrator','super_admin')")
            ->execute();
        $ownerId = (int)$pdo->lastInsertId();
    } else {
        $ownerId = (int)$owner['id'];
    }
    $pdo->prepare("INSERT INTO teams(name,description,created_by) VALUES ('Legacy Research Team','Migrated from the original portal',?)")
        ->execute([$ownerId]);
    $teamId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT OR IGNORE INTO team_members(team_id,user_id,role,status) VALUES (?,?,'owner','active')")
        ->execute([$teamId, $ownerId]);
} else {
    $teamId = (int)$team['id'];
}

$legacyUsers = $conn->query('SELECT uid,username,nname,color FROM auth');
while ($legacyUser = $legacyUsers->fetch_assoc()) {
    $externalId = 'legacy-' . (int)$legacyUser['uid'];
    $pdo->prepare("INSERT OR IGNORE INTO users(external_id,display_name,email) VALUES (?,?,NULL)")
        ->execute([$externalId, trim((string)$legacyUser['nname']) ?: 'Legacy User']);
    $stmt = $pdo->prepare("SELECT id FROM users WHERE external_id=?");
    $stmt->execute([$externalId]);
    $newUserId = (int)$stmt->fetchColumn();
    $pdo->prepare("INSERT OR IGNORE INTO team_members(team_id,user_id,role,status) VALUES (?,?,'researcher','active')")
        ->execute([$teamId, $newUserId]);
}

$legacyPapers = $conn->query('SELECT id,name,des,userid,utime FROM documets');
while ($legacyPaper = $legacyPapers->fetch_assoc()) {
    $externalId = 'legacy-' . (int)$legacyPaper['userid'];
    $stmt = $pdo->prepare("SELECT id FROM users WHERE external_id=?");
    $stmt->execute([$externalId]);
    $newUserId = (int)$stmt->fetchColumn();
    $storedName = bin2hex(random_bytes(16)) . '.pdf';
    $source = APP_ROOT . '/Backend/documents/' . basename((string)$legacyPaper['name']);
    $destinationDir = APP_ROOT . '/storage/research/team_' . $teamId . '/papers';
    if (!is_dir($destinationDir)) mkdir($destinationDir, 0700, true);
    $destination = $destinationDir . '/' . $storedName;
    if (is_file($source) && !copy($source, $destination)) continue;
    $fileSize = is_file($destination) ? filesize($destination) : 0;
    $stmt = $pdo->prepare(
        'INSERT OR IGNORE INTO research_papers(team_id,uploaded_by,title,description,stored_name,original_name,file_size,mime_type,upload_date)
         VALUES (?,?,?,?,?,?,?,?,?)'
    );
    $stmt->execute([
        $teamId,
        $newUserId,
        (string)$legacyPaper['name'],
        (string)($legacyPaper['des'] ?? ''),
        $storedName,
        (string)$legacyPaper['name'],
        $fileSize,
        'application/pdf',
        (string)$legacyPaper['utime'],
    ]);
}
$pdo->commit();
$conn->close();
echo "Legacy migration completed.\n";
