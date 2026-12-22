<?php
require_once __DIR__ . '/../app/bootstrap.php';
$user = app_require_user($pdo);
if (!in_array($user['platform_role'], ['super_admin','moderator'], true)) {
    http_response_code(403);
    exit('Platform administration access is required.');
}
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
<body><div class="layout"><aside class="sidebar"><h2>Platform Admin</h2><a href="home.php">User dashboard</a><a href="admin.php">Overview</a><a href="logout.php">Logout</a></aside><main class="main"><div class="topbar"><div><div class="muted">Platform administration</div><h1>System overview</h1></div></div>
<section class="cards"><article class="card"><h3>ERP-linked users</h3><strong><?= (int)$stats['users'] ?></strong></article><article class="card"><h3>Research teams</h3><strong><?= (int)$stats['teams'] ?></strong></article><article class="card"><h3>Active memberships</h3><strong><?= (int)$stats['memberships'] ?></strong></article><article class="card"><h3>Research papers</h3><strong><?= (int)$stats['papers'] ?></strong></article></section>
<h2>Teams</h2><div class="table-wrap"><table><thead><tr><th>Name</th><th>Status</th><th>Created</th></tr></thead><tbody><?php foreach ($teams as $team): ?><tr><td><?= app_e($team['name']) ?></td><td><?= app_e($team['status']) ?></td><td><?= app_e(substr($team['created_at'],0,10)) ?></td></tr><?php endforeach; ?></tbody></table></div>
</main></div></body></html>
