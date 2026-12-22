<?php
require_once __DIR__ . '/../app/bootstrap.php';
$user = app_require_user($pdo);
$stmt = $pdo->prepare(
    'SELECT t.id, t.name, t.description, tm.role
     FROM team_members tm JOIN teams t ON t.id = tm.team_id
     WHERE tm.user_id = ? AND tm.status = \'active\' AND t.status = \'active\'
     ORDER BY t.name'
);
$stmt->execute([(int)$user['id']]);
$teams = $stmt->fetchAll();
$stmt = $pdo->prepare(
    "SELECT p.id, p.title, p.upload_date, t.name AS team_name
     FROM research_papers p JOIN teams t ON t.id = p.team_id AND t.status = 'active'
     JOIN team_members tm ON tm.team_id = p.team_id AND tm.user_id = ? AND tm.status = 'active'
     WHERE p.status = 'published'
     ORDER BY p.upload_date DESC LIMIT 8"
);
$stmt->execute([(int)$user['id']]);
$papers = $stmt->fetchAll();
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Dashboard | Research Portal</title><link rel="stylesheet" href="css/app.css"></head>
<body>
<div class="layout">
  <aside class="sidebar">
    <a class="sidebar-brand" href="home.php" aria-label="Research Portal home"><img src="logo.php" alt="Research Portal"></a>
    <a href="home.php">Global dashboard</a>
    <?php if (app_user_can_create_room($user)): ?><a href="team.php?action=create">Create research room</a><?php endif; ?>
    <a href="team.php?action=join">Join team</a>
    <?php if (in_array($user['platform_role'], ['super_admin','moderator'], true)): ?><a href="admin.php">Platform admin</a><?php endif; ?>
    <a href="logout.php">Logout</a>
  </aside>
  <main class="main">
    <div class="topbar"><div><div class="muted">Global dashboard</div><h1>Welcome, <?= app_e($user['display_name']) ?></h1></div><?php if (app_user_can_create_room($user)): ?><a class="button primary" href="team.php?action=create">Create research room</a><?php endif; ?></div>
    <section class="cards">
      <?php if (!$teams): ?><article class="card"><h3>No teams yet</h3><p class="muted">Create a team or join one using an invitation.</p></article><?php endif; ?>
      <?php foreach ($teams as $team): ?>
        <article class="card"><h3><?= app_e($team['name']) ?></h3><p class="muted"><?= app_e($team['description'] ?: 'Research workspace') ?></p><p><strong><?= app_e(ucfirst($team['role'])) ?></strong></p><a class="button" href="team.php?id=<?= (int)$team['id'] ?>">Open workspace</a></article>
      <?php endforeach; ?>
    </section>
    <h2>Recent papers</h2>
    <div class="table-wrap"><table><thead><tr><th>Paper</th><th>Team</th><th>Uploaded</th><th></th></tr></thead><tbody>
      <?php foreach ($papers as $paper): ?>
        <tr><td><?= app_e($paper['title']) ?></td><td><?= app_e($paper['team_name']) ?></td><td><?= app_e(substr($paper['upload_date'], 0, 10)) ?></td><td><a href="paper.php?action=download&id=<?= (int)$paper['id'] ?>">Download</a></td></tr>
      <?php endforeach; ?>
      <?php if (!$papers): ?><tr><td colspan="4" class="muted">No authorized papers yet.</td></tr><?php endif; ?>
    </tbody></table></div>
  </main>
</div>
</body>
</html>
