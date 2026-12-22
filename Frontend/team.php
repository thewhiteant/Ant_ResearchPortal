<?php
require_once __DIR__ . '/../app/bootstrap.php';
$user = app_require_user($pdo);
$action = (string)($_GET['action'] ?? '');
$teamId = (int)($_GET['id'] ?? 0);
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    $operation = (string)($_POST['operation'] ?? '');

    if ($operation === 'create') {
        $user = app_require_room_creator($pdo);
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') {
            $error = 'Room name is required.';
        } else {
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare("INSERT INTO teams (name, description, research_interests, visibility, created_by) VALUES (?, ?, ?, 'private', ?)");
                $stmt->execute([
                    app_text($name, 120),
                    app_text(trim((string)($_POST['description'] ?? '')), 2000),
                    app_text(trim((string)($_POST['interests'] ?? '')), 500),
                    (int)$user['id'],
                ]);
                $newTeamId = (int)$pdo->lastInsertId();
                $stmt = $pdo->prepare("INSERT INTO team_members (team_id, user_id, role, status) VALUES (?, ?, 'owner', 'active')");
                $stmt->execute([$newTeamId, (int)$user['id']]);
                app_log_activity($pdo, $newTeamId, (int)$user['id'], 'room.created', 'Private research room created');
                app_audit($pdo, (int)$user['id'], 'room.created', 'team', $newTeamId);
                $pdo->commit();
                app_redirect('team.php?id=' . $newTeamId);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }
    } elseif ($operation === 'join') {
        $code = trim((string)($_POST['code'] ?? ''));
        $stmt = $pdo->prepare("SELECT * FROM team_invitations WHERE code = ? AND status = 'pending' AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP)");
        $stmt->execute([$code]);
        $invitation = $stmt->fetch();
        $emailMismatch = $invitation && $invitation['email'] !== null
            && strcasecmp((string)$invitation['email'], (string)$user['email']) !== 0;
        if (!$invitation || $emailMismatch) {
            $error = 'Invitation code is invalid, expired, or was issued to another ERP account.';
        } else {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("UPDATE team_invitations SET status = 'accepted' WHERE id = ? AND status = 'pending' AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP)");
            $stmt->execute([(int)$invitation['id']]);
            if ($stmt->rowCount() !== 1) {
                $pdo->rollBack();
                $error = 'This invitation was already used or expired.';
            } else {
                $stmt = $pdo->prepare("INSERT INTO team_members (team_id, user_id, role, status) VALUES (?, ?, 'researcher', 'active') ON CONFLICT(team_id, user_id) DO UPDATE SET role = 'researcher', status = 'active', joined_at = CURRENT_TIMESTAMP");
                $stmt->execute([(int)$invitation['team_id'], (int)$user['id']]);
                app_log_activity($pdo, (int)$invitation['team_id'], (int)$user['id'], 'membership.joined', 'Joined with invitation');
                $pdo->commit();
                app_redirect('team.php?id=' . (int)$invitation['team_id']);
            }
        }
    } elseif ($operation === 'invite' && $teamId) {
        $membership = app_require_team($pdo, $teamId, ['owner', 'admin']);
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid ERP account email, or leave the field empty for a reusable invitation.';
        } else {
            $code = bin2hex(random_bytes(24));
            $expiresAt = gmdate('Y-m-d H:i:s', time() + 7 * 24 * 60 * 60);
            $stmt = $pdo->prepare('INSERT INTO team_invitations (team_id, email, code, invited_by, expires_at) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$teamId, $email !== '' ? $email : null, $code, (int)$user['id'], $expiresAt]);
            app_log_activity($pdo, $teamId, (int)$user['id'], 'membership.invited', $email);
            $_SESSION['created_invitation'] = ['team_id' => $teamId, 'code' => $code, 'expires_at' => $expiresAt];
            app_redirect('team.php?id=' . $teamId . '#invitations');
        }
    } elseif ($operation === 'topic' && $teamId) {
        $membership = app_require_team($pdo, $teamId);
        $name = trim((string)($_POST['name'] ?? ''));
        if (!in_array($membership['role'], ['owner', 'admin', 'researcher'], true)) {
            $error = 'Your room role cannot manage research topics.';
        } elseif ($name === '') {
            $error = 'Topic name is required.';
        } else {
            $stmt = $pdo->prepare('INSERT INTO research_topics (team_id, name, description, created_by) VALUES (?, ?, ?, ?)');
            $stmt->execute([$teamId, app_text($name, 120), app_text(trim((string)($_POST['description'] ?? '')), 1000), (int)$user['id']]);
            app_log_activity($pdo, $teamId, (int)$user['id'], 'topic.created', $name);
            $message = 'Topic created.';
        }
    } elseif ($operation === 'remove_member' && $teamId) {
        $membership = app_require_team($pdo, $teamId, ['owner', 'admin']);
        $targetId = (int)($_POST['user_id'] ?? 0);
        $stmt = $pdo->prepare('SELECT role FROM team_members WHERE team_id = ? AND user_id = ? AND status = \'active\'');
        $stmt->execute([$teamId, $targetId]);
        $target = $stmt->fetch();
        if (!$target) {
            $error = 'Active room member not found.';
        } elseif ($target['role'] === 'owner') {
            $error = 'The room owner cannot be removed. Transfer ownership first.';
        } elseif ($membership['role'] === 'admin' && $target['role'] === 'admin') {
            $error = 'A room administrator cannot remove another administrator.';
        } else {
            $stmt = $pdo->prepare("UPDATE team_members SET status = 'removed' WHERE team_id = ? AND user_id = ? AND status = 'active'");
            $stmt->execute([$teamId, $targetId]);
            app_log_activity($pdo, $teamId, (int)$user['id'], 'membership.removed', (string)$targetId);
            app_audit($pdo, (int)$user['id'], 'membership.removed', 'team_member', $targetId, 'Removed from room ' . $teamId);
            $message = 'Member removed. Room access is revoked immediately.';
        }
    } elseif ($operation === 'tag' && $teamId) {
        app_require_team($pdo, $teamId);
        $tag = trim((string)($_POST['name'] ?? ''));
        if ($tag === '') {
            $error = 'Tag name is required.';
        } else {
            $stmt = $pdo->prepare('INSERT OR IGNORE INTO team_tags (team_id, name, created_by) VALUES (?, ?, ?)');
            $stmt->execute([$teamId, app_text($tag, 60), (int)$user['id']]);
            $message = 'Room tag saved.';
        }
    }
}

if ($teamId) {
    $membership = app_require_team($pdo, $teamId);
    $stmt = $pdo->prepare('SELECT id, name, description, research_interests FROM teams WHERE id = ? AND status = \'active\'');
    $stmt->execute([$teamId]);
    $team = $stmt->fetch();
    if (!$team) {
        http_response_code(404);
        exit('Room not found.');
    }
    $stmt = $pdo->prepare("SELECT u.id, u.display_name, u.email, tm.role FROM team_members tm JOIN users u ON u.id = tm.user_id WHERE tm.team_id = ? AND tm.status = 'active' ORDER BY u.display_name");
    $stmt->execute([$teamId]);
    $members = $stmt->fetchAll();
    $stmt = $pdo->prepare('SELECT id, name, description, progress FROM research_topics WHERE team_id = ? ORDER BY name');
    $stmt->execute([$teamId]);
    $topics = $stmt->fetchAll();
    $stmt = $pdo->prepare('SELECT id, name FROM team_tags WHERE team_id = ? ORDER BY name');
    $stmt->execute([$teamId]);
    $tags = $stmt->fetchAll();
    $stmt = $pdo->prepare('SELECT id, name, status, created_at FROM research_projects WHERE team_id = ? ORDER BY created_at DESC');
    $stmt->execute([$teamId]);
    $projects = $stmt->fetchAll();
}

$createdInvitation = $_SESSION['created_invitation'] ?? null;
if (is_array($createdInvitation) && (int)($createdInvitation['team_id'] ?? 0) === $teamId) {
    unset($_SESSION['created_invitation']);
} else {
    $createdInvitation = null;
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $teamId ? app_e($team['name']) : 'Rooms' ?> | Research Portal</title><link rel="stylesheet" href="css/app.css"></head>
<body><div class="layout">
<aside class="sidebar"><a class="sidebar-brand" href="home.php" aria-label="Research Portal home"><img src="logo.php" alt="Research Portal"></a><a href="home.php">My rooms</a><?php if (app_user_can_create_room($user)): ?><a href="team.php?action=create">Create room</a><?php endif; ?><a href="team.php?action=join">Join by invite</a><a href="logout.php">Sign out</a></aside>
<main class="main">
<?php if ($action === 'create'): ?>
  <?php if (!app_user_can_create_room($user)): http_response_code(403); ?><h1>Room creation unavailable</h1><p>Your GAPS ERP account can join rooms by invitation, but needs an assigned ERP role to create one.</p>
  <?php else: ?><h1>Create a private research room</h1><?php if ($error): ?><div class="alert error" role="alert"><?= app_e($error) ?></div><?php endif; ?>
  <form method="post" class="card stack-form"><?= app_csrf_field() ?><input type="hidden" name="operation" value="create"><label>Room name<input name="name" maxlength="120" required></label><label>Description<textarea name="description" maxlength="2000"></textarea></label><label>Research interests<input name="interests" maxlength="500"></label><p class="muted">Rooms are private. Only people invited by a room owner or administrator can join.</p><button class="button primary" type="submit">Create private room</button></form><?php endif; ?>
<?php elseif ($action === 'join'): ?>
  <h1>Join a private room</h1><?php if ($error): ?><div class="alert error" role="alert"><?= app_e($error) ?></div><?php endif; ?><form method="post" class="card stack-form"><?= app_csrf_field() ?><input type="hidden" name="operation" value="join"><label>Invitation code<input name="code" required autocomplete="one-time-code"></label><button class="button primary" type="submit">Join room</button></form>
<?php elseif ($teamId): ?>
  <div class="topbar"><div><div class="muted">Private research room · <?= app_e($membership['role']) ?></div><h1><?= app_e($team['name']) ?></h1></div><a class="button primary" href="paper.php?team_id=<?= $teamId ?>&action=upload">Upload paper</a></div>
  <?php if ($message): ?><div class="alert" role="status"><?= app_e($message) ?></div><?php endif; ?><?php if ($error): ?><div class="alert error" role="alert"><?= app_e($error) ?></div><?php endif; ?>
  <section class="cards"><article class="card"><h3>Room overview</h3><p><?= app_e($team['description'] ?: 'No description added yet.') ?></p><p class="muted"><?= app_e($team['research_interests'] ?: '') ?></p></article><article class="card"><h3>Members</h3><p><?= count($members) ?> active teammates</p></article><article class="card"><h3>Topics and tags</h3><p><?= count($topics) ?> topics · <?= count($tags) ?> tags</p></article></section>
  <h2>Research topics</h2><div class="table-wrap"><table><thead><tr><th>Topic</th><th>Description</th><th>Progress</th><th></th></tr></thead><tbody><?php foreach ($topics as $topic): ?><tr><td><?= app_e($topic['name']) ?></td><td><?= app_e($topic['description'] ?: '') ?></td><td><?= (int)$topic['progress'] ?>%</td><td><a href="paper.php?team_id=<?= $teamId ?>&topic_id=<?= (int)$topic['id'] ?>">View papers</a></td></tr><?php endforeach; ?><?php if (!$topics): ?><tr><td colspan="4" class="muted">Create topics to organize room papers.</td></tr><?php endif; ?></tbody></table></div>
  <?php if (in_array($membership['role'], ['owner', 'admin', 'researcher'], true)): ?><form method="post" class="card stack-form"><?= app_csrf_field() ?><input type="hidden" name="operation" value="topic"><label>New topic<input name="name" maxlength="120" required></label><label>Description<textarea name="description" maxlength="1000"></textarea></label><button class="button" type="submit">Add topic</button></form><?php endif; ?>
  <h2>Room tags</h2><div class="tag-list"><?php foreach ($tags as $tag): ?><a class="tag" href="paper.php?team_id=<?= $teamId ?>&tag_id=<?= (int)$tag['id'] ?>"><?= app_e($tag['name']) ?></a><?php endforeach; ?><?php if (!$tags): ?><span class="muted">No tags yet.</span><?php endif; ?></div>
  <form method="post" class="inline-form"><?= app_csrf_field() ?><input type="hidden" name="operation" value="tag"><label class="sr-only" for="new-room-tag">New room tag</label><input id="new-room-tag" name="name" maxlength="60" placeholder="Add a room tag" required><button class="button" type="submit">Add tag</button></form>
  <h2>Projects</h2><div class="table-wrap"><table><thead><tr><th>Project</th><th>Status</th><th>Created</th></tr></thead><tbody><?php foreach ($projects as $project): ?><tr><td><?= app_e($project['name']) ?></td><td><?= app_e($project['status']) ?></td><td><?= app_e(substr($project['created_at'], 0, 10)) ?></td></tr><?php endforeach; ?><?php if (!$projects): ?><tr><td colspan="3" class="muted">No research projects in this room yet.</td></tr><?php endif; ?></tbody></table></div>
  <h2>Room members</h2><div class="table-wrap"><table><thead><tr><th>Name</th><th>Email</th><th>Role</th><?php if (in_array($membership['role'], ['owner', 'admin'], true)): ?><th>Access</th><?php endif; ?></tr></thead><tbody><?php foreach ($members as $member): ?><tr><td><?= app_e($member['display_name']) ?></td><td><?= app_e($member['email'] ?: '') ?></td><td><?= app_e($member['role']) ?></td><?php if (in_array($membership['role'], ['owner', 'admin'], true)): ?><td><?php if ($member['role'] !== 'owner' && !($membership['role'] === 'admin' && $member['role'] === 'admin')): ?><form method="post" onsubmit="return confirm('Remove this person from the room? Their access to room papers ends immediately.')"><?= app_csrf_field() ?><input type="hidden" name="operation" value="remove_member"><input type="hidden" name="user_id" value="<?= (int)$member['id'] ?>"><button class="text-button danger-text" type="submit">Remove</button></form><?php endif; ?></td><?php endif; ?></tr><?php endforeach; ?></tbody></table></div>
  <?php if (in_array($membership['role'], ['owner', 'admin'], true)): ?><section id="invitations"><h2>Invite teammates</h2>
    <?php if ($createdInvitation): ?><div class="alert" role="status">Invitation code — copy it now; it will not be shown again: <code><?= app_e($createdInvitation['code']) ?></code><br>Expires <?= app_e($createdInvitation['expires_at']) ?> UTC. It grants access only to this room.</div><?php endif; ?>
    <form method="post" class="card stack-form"><?= app_csrf_field() ?><input type="hidden" name="operation" value="invite"><label>ERP account email (optional)<input type="email" name="email" placeholder="name@example.com"></label><button class="button" type="submit">Create invite code</button></form>
  </section><?php endif; ?>
<?php else: ?>
  <h1>My research rooms</h1><p class="muted">Your rooms and materials are private to their active members.</p>
<?php endif; ?>
</main></div></body></html>
