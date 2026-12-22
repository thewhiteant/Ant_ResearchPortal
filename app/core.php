<?php
declare(strict_types=1);

function app_e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function app_text(string $value, int $length): string
{
    if (function_exists('mb_substr')) return mb_substr($value, 0, $length, 'UTF-8');
    $matched = preg_match_all('/./us', $value, $characters);
    if ($matched !== false) return implode('', array_slice($characters[0], 0, $length));
    return substr($value, 0, $length);
}

function app_length(string $value): int
{
    if (function_exists('mb_strlen')) return mb_strlen($value, 'UTF-8');
    $matched = preg_match_all('/./us', $value, $characters);
    return $matched === false ? strlen($value) : $matched;
}

function app_redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

function app_csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . app_e($_SESSION['csrf_token']) . '">';
}

function app_json_response(array $body, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function app_verify_csrf(): void
{
    $provided = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $provided)) {
        http_response_code(403);
        exit('Invalid or expired form token.');
    }
}

function app_current_user(PDO $pdo): ?array
{
    $id = (int)($_SESSION['user_id'] ?? 0);
    if ($id < 1) return null;
    $stmt = $pdo->prepare('SELECT id, external_id, display_name, email, is_suspended, platform_role, erp_roles_json, erp_verified FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $user = $stmt->fetch();
    if (!$user || (int)$user['is_suspended'] === 1 || (int)$user['erp_verified'] !== 1) {
        unset($_SESSION['user_id']);
        return null;
    }
    return $user;
}

function app_require_user(PDO $pdo): array
{
    $user = app_current_user($pdo);
    if (!$user) app_redirect('login.php');
    return $user;
}

/** br-B02: a user may create a private room only when ERP returned at least one role. */
function app_user_can_create_room(array $user): bool
{
    $roles = json_decode((string)($user['erp_roles_json'] ?? '[]'), true);
    return is_array($roles) && count($roles) > 0;
}

function app_require_room_creator(PDO $pdo): array
{
    $user = app_require_user($pdo);
    if (!app_user_can_create_room($user)) {
        http_response_code(403);
        exit('Your GAPS ERP account needs an assigned role to create a research room.');
    }
    return $user;
}

function app_team_membership(PDO $pdo, int $teamId, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT tm.role, tm.status, t.status AS team_status
         FROM team_members tm
         JOIN teams t ON t.id = tm.team_id
         WHERE tm.team_id = ? AND tm.user_id = ?'
    );
    $stmt->execute([$teamId, $userId]);
    $membership = $stmt->fetch();
    if (!$membership || $membership['status'] !== 'active' || $membership['team_status'] !== 'active') return null;
    return $membership;
}

function app_private_paper_annotations(PDO $pdo, int $paperId, int $userId): array
{
    $stmt = $pdo->prepare('SELECT id, kind, page_number, content, selected_text, x, y, width, height, color, created_at, updated_at FROM paper_annotations WHERE paper_id = ? AND user_id = ? ORDER BY page_number, created_at');
    $stmt->execute([$paperId, $userId]);
    return $stmt->fetchAll();
}

function app_require_team(PDO $pdo, int $teamId, array $allowedRoles = []): array
{
    $user = app_require_user($pdo);
    $membership = app_team_membership($pdo, $teamId, (int)$user['id']);
    if (!$membership) {
        http_response_code(404);
        exit('Room not found.');
    }
    if ($allowedRoles && !in_array($membership['role'], $allowedRoles, true)) {
        http_response_code(403);
        exit('You do not have permission for this action.');
    }
    return $membership;
}

function app_log_activity(PDO $pdo, ?int $teamId, int $userId, string $action, string $details = ''): void
{
    $stmt = $pdo->prepare('INSERT INTO activity_logs (team_id, user_id, action, details) VALUES (?, ?, ?, ?)');
    $stmt->execute([$teamId, $userId, $action, $details]);
}

function app_audit(PDO $pdo, ?int $actorId, string $action, ?string $targetType = null, ?int $targetId = null, string $details = ''): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (actor_id, action, target_type, target_id, details, ip_address) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $actorId,
        $action,
        $targetType,
        $targetId,
        $details,
        $_SERVER['REMOTE_ADDR'] ?? null,
    ]);
}

function app_user_can_manage_rooms(array $user): bool
{
    return in_array((string)($user['platform_role'] ?? ''), ['super_admin', 'moderator'], true);
}

function app_create_room_for_users(
    PDO $pdo,
    array $admin,
    string $name,
    string $description,
    string $interests,
    int $ownerId,
    array $memberIds
): int {
    if (!app_user_can_manage_rooms($admin)) {
        throw new RuntimeException('Platform administration access is required.');
    }
    $name = trim($name);
    if ($name === '' || app_length($name) > 120) {
        throw new InvalidArgumentException('Enter a room name between 1 and 120 characters.');
    }
    if ($ownerId < 1) {
        throw new InvalidArgumentException('Choose a verified ERP user as the room owner.');
    }

    $uniqueMembers = [];
    foreach ($memberIds as $memberId) {
        $validatedId = filter_var($memberId, FILTER_VALIDATE_INT);
        if ($validatedId === false || $validatedId < 1) {
            throw new InvalidArgumentException('Choose room members from the verified ERP account list.');
        }
        if ($validatedId !== $ownerId) $uniqueMembers[$validatedId] = $validatedId;
    }
    $memberIds = array_values($uniqueMembers);
    $userIds = array_merge([$ownerId], $memberIds);
    $placeholders = implode(',', array_fill(0, count($userIds), '?'));

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "SELECT id FROM users WHERE erp_verified = 1 AND is_suspended = 0 AND id IN ($placeholders)"
        );
        $stmt->execute($userIds);
        $verifiedIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (count($verifiedIds) !== count($userIds)) {
            throw new InvalidArgumentException('Choose only active, verified ERP accounts for the owner and members.');
        }

        $stmt = $pdo->prepare(
            "INSERT INTO teams (name, description, research_interests, visibility, created_by)
             VALUES (?, ?, ?, 'private', ?)"
        );
        $stmt->execute([
            app_text(trim($name), 120),
            app_text(trim($description), 2000),
            app_text(trim($interests), 500),
            $ownerId,
        ]);
        $teamId = (int)$pdo->lastInsertId();

        $stmt = $pdo->prepare(
            "INSERT INTO team_members (team_id, user_id, role, status) VALUES (?, ?, 'owner', 'active')"
        );
        $stmt->execute([$teamId, $ownerId]);
        $stmt = $pdo->prepare(
            "INSERT INTO team_members (team_id, user_id, role, status) VALUES (?, ?, 'researcher', 'active')"
        );
        foreach ($memberIds as $memberId) {
            $stmt->execute([$teamId, $memberId]);
        }

        $adminId = (int)$admin['id'];
        app_log_activity($pdo, $teamId, $adminId, 'room.created_by_admin', 'Owner user ' . $ownerId);
        app_audit(
            $pdo,
            $adminId,
            'room.created_by_admin',
            'team',
            $teamId,
            json_encode(['owner_user_id' => $ownerId, 'member_user_ids' => $memberIds], JSON_THROW_ON_ERROR)
        );
        $pdo->commit();
        return $teamId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function app_role_values($value): array
{
    if (is_string($value)) {
        $value = trim($value);
        return $value === '' ? [] : [$value];
    }
    if (!is_array($value)) return [];
    $roles = [];
    foreach ($value as $item) {
        if (is_string($item)) {
            $item = trim($item);
            if ($item !== '') $roles[] = $item;
        } elseif (is_array($item)) {
            foreach (['name', 'slug', 'code', 'key', 'role'] as $key) {
                if (isset($item[$key]) && is_string($item[$key]) && trim($item[$key]) !== '') {
                    $roles[] = trim($item[$key]);
                    break;
                }
            }
        }
    }
    return array_values(array_unique($roles));
}

/** Parse identity and role claims from the successful ERP login response. */
function app_parse_erp_identity(array $data, string $username): array
{
    $claims = null;
    $token = $data['access_token'] ?? $data['token'] ?? $data['accessToken'] ?? null;
    if (is_string($token) && substr_count($token, '.') >= 2) {
        $payload = explode('.', $token)[1];
        $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
        $decoded = base64_decode(strtr($payload, '-_', '+/'), true);
        $claims = is_string($decoded) ? json_decode($decoded, true) : null;
    }
    if (!is_array($claims)) $claims = [];
    $userData = isset($data['user']) && is_array($data['user']) ? $data['user'] : [];
    $externalId = null;
    foreach ([$userData, $data, $claims] as $source) {
        foreach (['id', 'sub', 'user_id', 'uid'] as $key) {
            if (isset($source[$key]) && is_scalar($source[$key]) && trim((string)$source[$key]) !== '') {
                $externalId = (string)$source[$key];
                break 2;
            }
        }
    }
    $name = $userData['name'] ?? $userData['display_name'] ?? $claims['name'] ?? $claims['full_name'] ?? $claims['username'] ?? $username;
    $email = $userData['email'] ?? $claims['email'] ?? $claims['user_email'] ?? null;

    $roles = [];
    foreach ([$data, $userData, $claims] as $source) {
        foreach (['role', 'roles'] as $key) {
            if (array_key_exists($key, $source)) {
                $roles = array_merge($roles, app_role_values($source[$key]));
            }
        }
    }
    $roles = array_values(array_unique($roles));

    $isSuperuser = false;
    foreach ([$data, $userData, $claims] as $source) {
        $flag = $source['is_superuser'] ?? false;
        if ($flag === true || $flag === 1 || $flag === '1' || $flag === 'true') {
            $isSuperuser = true;
            break;
        }
    }
    if (!$isSuperuser) {
        foreach ($roles as $role) {
            if (in_array(strtolower($role), ['superuser', 'super_admin', 'super-admin'], true)) {
                $isSuperuser = true;
                break;
            }
        }
    }

    if (!is_string($externalId) || trim($externalId) === '') {
        throw new RuntimeException('ERP login succeeded but did not return a stable user identity.');
    }
    return [
        'external_id' => $externalId,
        'name' => app_text((string)$name, 120),
        'email' => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)
            ? $email
            : (filter_var($username, FILTER_VALIDATE_EMAIL) ? $username : null),
        'erp_roles' => $roles,
        'is_superuser' => $isSuperuser,
    ];
}

function app_external_login(string $username, string $password): array
{
    $url = 'https://erp.gapsit.bd/api/auth/login';
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL is required for ERP authentication.');
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['email' => $username, 'password' => $password]),
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 18,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $raw = curl_exec($ch);
    $error = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('Could not contact GAPS ERP: ' . $error);
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new RuntimeException('The ERP login API returned an invalid response.');
    if ($httpCode < 200 || $httpCode >= 300) {
        $message = $data['message'] ?? $data['error'] ?? $data['detail'] ?? 'ERP authentication failed.';
        throw new RuntimeException(is_string($message) ? $message : 'ERP authentication failed.');
    }

    return app_parse_erp_identity($data, $username);
}
