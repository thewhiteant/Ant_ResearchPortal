<?php
require_once __DIR__ . '/../app/bootstrap.php';
$user = app_require_user($pdo);
if (!app_user_can_manage_rooms($user)) {
    http_response_code(403);
    exit('Platform administration access is required.');
}
$error = '';
$formName = '';
$formDescription = '';
$formInterests = '';
$formOwnerInput = $_POST['owner_user_id'] ?? null;
$formOwnerValue = is_scalar($formOwnerInput) ? filter_var($formOwnerInput, FILTER_VALIDATE_INT) : false;
$formOwnerId = $formOwnerValue === false ? 0 : (int)$formOwnerValue;
$formMemberIds = [];
$formMemberInput = $_POST['member_user_ids'] ?? [];
if (is_array($formMemberInput)) {
    foreach ($formMemberInput as $candidate) {
        $candidateId = is_scalar($candidate) ? filter_var($candidate, FILTER_VALIDATE_INT) : false;
        if ($candidateId !== false && $candidateId > 0) $formMemberIds[] = (int)$candidateId;
    }
}
$createdRoomName = $_SESSION['admin_created_room_name'] ?? null;
unset($_SESSION['admin_created_room_name']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    if (($_POST['operation'] ?? '') !== 'create_room_for_user') {
        http_response_code(400);
        exit('Unknown administration action.');
    }

    $nameInput = $_POST['name'] ?? null;
    $descriptionInput = $_POST['description'] ?? null;
    $interestsInput = $_POST['interests'] ?? null;
    $ownerInput = $_POST['owner_user_id'] ?? null;
    $formName = is_string($nameInput) ? trim($nameInput) : '';
    $formDescription = is_string($descriptionInput) ? trim($descriptionInput) : '';
    $formInterests = is_string($interestsInput) ? trim($interestsInput) : '';
    $ownerId = is_scalar($ownerInput) ? filter_var($ownerInput, FILTER_VALIDATE_INT) : false;
    $rawMemberIds = $_POST['member_user_ids'] ?? [];
    if (!is_array($rawMemberIds)) {
        $error = 'Choose room members from the verified ERP account list.';
    } elseif ($formName === '' || app_length($formName) > 120) {
        $error = 'Enter a room name between 1 and 120 characters.';
    } elseif ($ownerId === false || $ownerId < 1) {
        $error = 'Choose a verified ERP user as the room owner.';
    } else {
        $memberIds = [];
        foreach ($rawMemberIds as $rawMemberId) {
            $memberId = filter_var($rawMemberId, FILTER_VALIDATE_INT);
            if ($memberId === false || $memberId < 1) {
                $error = 'Choose room members from the verified ERP account list.';
                break;
            }
            $memberIds[] = $memberId;
        }
        if ($error === '') {
            try {
                app_create_room_for_users(
                    $pdo,
                    $user,
                    $formName,
                    $formDescription,
                    $formInterests,
                    (int)$ownerId,
                    $memberIds
                );
                $_SESSION['admin_created_room_name'] = app_text($formName, 120);
                app_redirect('admin.php');
            } catch (InvalidArgumentException $exception) {
                $error = $exception->getMessage();
            }
        }
    }
}

$verifiedUsers = $pdo->query(
    'SELECT id, display_name, email FROM users
     WHERE erp_verified = 1 AND is_suspended = 0
     ORDER BY display_name, id'
)->fetchAll();
$createdRoomMessage = is_string($createdRoomName)
    ? 'Private room "' . $createdRoomName . '" was created and access was assigned.'
    : '';
$stats = [
    'users' => $pdo->query('SELECT COUNT(*) FROM users WHERE erp_verified = 1')->fetchColumn(),
    'teams' => $pdo->query('SELECT COUNT(*) FROM teams')->fetchColumn(),
    'memberships' => $pdo->query("SELECT COUNT(*) FROM team_members WHERE status='active'")->fetchColumn(),
    'papers' => $pdo->query('SELECT COUNT(*) FROM research_papers')->fetchColumn(),
];
$teams = $pdo->query('SELECT id,name,status,created_at FROM teams ORDER BY created_at DESC LIMIT 100')->fetchAll();
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Platform admin | Research Portal</title><link rel="stylesheet" href="css/app.css"></head>
<body><div class="layout"><aside class="sidebar"><a class="sidebar-brand" href="home.php" aria-label="Research Portal home"><img src="logo.php" alt="Research Portal"></a><h2>Platform Admin</h2><a href="home.php">User dashboard</a><a href="admin.php">Overview</a><a href="logout.php">Logout</a></aside><main class="main"><div class="topbar"><div><div class="muted">Platform administration</div><h1>System overview</h1></div></div>
<section class="cards"><article class="card"><h3>ERP-linked users</h3><strong><?= (int)$stats['users'] ?></strong></article><article class="card"><h3>Research teams</h3><strong><?= (int)$stats['teams'] ?></strong></article><article class="card"><h3>Active memberships</h3><strong><?= (int)$stats['memberships'] ?></strong></article><article class="card"><h3>Research papers</h3><strong><?= (int)$stats['papers'] ?></strong></article></section>
<section class="admin-room-create">
  <h2>Create a private room for a user</h2>
  <p class="muted">Choose an active, verified ERP user as owner and optionally add teammates. Assigned users may be role-less.</p>
  <?php if ($createdRoomMessage): ?><div class="alert" role="status"><?= app_e($createdRoomMessage) ?></div><?php endif; ?>
  <?php if ($error): ?><div class="alert error" role="alert"><?= app_e($error) ?></div><?php endif; ?>
  <?php if (!$verifiedUsers): ?><div class="card"><p>No active, verified ERP accounts are available to assign.</p></div><?php else: ?>
  <form method="post" class="card stack-form admin-room-form">
    <?= app_csrf_field() ?>
    <input type="hidden" name="operation" value="create_room_for_user">
    <label>Room name<input name="name" maxlength="120" required value="<?= app_e($formName) ?>"></label>
    <label>Description<textarea name="description" maxlength="2000"><?= app_e($formDescription) ?></textarea></label>
    <label>Research interests<input name="interests" maxlength="500" value="<?= app_e($formInterests) ?>"></label>
    <label>Room owner
      <select name="owner_user_id" required>
        <option value="">Select an ERP user</option>
        <?php foreach ($verifiedUsers as $verifiedUser): ?>
          <option value="<?= (int)$verifiedUser['id'] ?>" <?= $formOwnerId === (int)$verifiedUser['id'] ? 'selected' : '' ?>><?= app_e($verifiedUser['display_name']) ?><?= $verifiedUser['email'] ? ' · ' . app_e($verifiedUser['email']) : '' ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Additional room members <span class="muted">Optional; use Ctrl or Command to select more than one.</span>
      <select name="member_user_ids[]" multiple size="6">
        <?php foreach ($verifiedUsers as $verifiedUser): ?>
          <option value="<?= (int)$verifiedUser['id'] ?>" <?= in_array((int)$verifiedUser['id'], $formMemberIds, true) ? 'selected' : '' ?>><?= app_e($verifiedUser['display_name']) ?><?= $verifiedUser['email'] ? ' · ' . app_e($verifiedUser['email']) : '' ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <p class="muted">The room owner is added automatically. Every room remains private to its assigned members.</p>
    <button class="button primary" type="submit">Create room and assign access</button>
  </form>
  <?php endif; ?>
</section>
<h2>Teams</h2><div class="table-wrap"><table><thead><tr><th>Name</th><th>Status</th><th>Created</th></tr></thead><tbody><?php foreach ($teams as $team): ?><tr><td><?= app_e($team['name']) ?></td><td><?= app_e($team['status']) ?></td><td><?= app_e(substr($team['created_at'],0,10)) ?></td></tr><?php endforeach; ?></tbody></table></div>
</main></div></body></html>
