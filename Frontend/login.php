<?php
require_once __DIR__ . '/../app/bootstrap.php';

if (app_current_user($pdo)) {
    app_redirect('home.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    $username = trim((string)($_POST['usr'] ?? ''));
    $password = (string)($_POST['pass'] ?? '');
    if ($username === '' || $password === '') {
        $error = 'Enter your ERP username or email and password.';
    } else {
        try {
            $identity = app_external_login($username, $password);
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT id, is_suspended FROM users WHERE external_id = ?');
            $stmt->execute([$identity['external_id']]);
            $user = $stmt->fetch();
            if ($user) {
                $userId = (int)$user['id'];
                if ((int)$user['is_suspended'] === 1) {
                    throw new RuntimeException('Your research portal access is suspended.');
                }
                $stmt = $pdo->prepare('UPDATE users SET display_name = ?, email = ?, erp_roles_json = ?, platform_role = ?, erp_verified = 1, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
                $stmt->execute([
                    app_text($identity['name'], 120),
                    $identity['email'],
                    json_encode($identity['erp_roles'], JSON_THROW_ON_ERROR),
                    $identity['is_superuser'] ? 'super_admin' : 'member',
                    $userId,
                ]);
            } else {
                $stmt = $pdo->prepare('INSERT INTO users (external_id, display_name, email, platform_role, erp_roles_json, erp_verified) VALUES (?, ?, ?, ?, ?, 1)');
                $stmt->execute([
                    $identity['external_id'],
                    app_text($identity['name'], 120),
                    $identity['email'],
                    $identity['is_superuser'] ? 'super_admin' : 'member',
                    json_encode($identity['erp_roles'], JSON_THROW_ON_ERROR),
                ]);
                $userId = (int)$pdo->lastInsertId();
            }
            $pdo->commit();
            session_regenerate_id(true);
            $_SESSION['user_id'] = $userId;
            $_SESSION['erp_external_id'] = $identity['external_id'];
            app_audit($pdo, $userId, 'authentication.login.success');
            app_redirect('home.php');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sign in | Research Portal</title>
  <link rel="stylesheet" href="css/app.css">
</head>
<body class="auth-page">
  <main class="auth-card">
    <img class="auth-brand-logo" src="logo.php" alt="Ant Research Portal">
    <h1>Research Portal</h1>
    <p>Sign in with your GAPS ERP account.</p>
    <?php if ($error): ?><div class="alert error"><?= app_e($error) ?></div><?php endif; ?>
    <form method="post" class="stack-form">
      <?= app_csrf_field() ?>
      <label>ERP username or email
        <input name="usr" autocomplete="username" required value="<?= app_e((string)($_POST['usr'] ?? '')) ?>">
      </label>
      <label>ERP password
        <input name="pass" type="password" autocomplete="current-password" required>
      </label>
      <button class="button primary" type="submit">Sign in</button>
    </form>
  </main>
</body>
</html>
