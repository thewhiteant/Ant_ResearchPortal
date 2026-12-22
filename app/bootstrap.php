<?php
declare(strict_types=1);

const APP_ROOT = __DIR__ . '/..';

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_name('research_portal_session');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $https,
    'httponly' => true,
    'samesite' => 'Lax',
]);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$dataDir = APP_ROOT . '/data';
if (!is_dir($dataDir)) {
    mkdir($dataDir, 0700, true);
}
$databaseFile = getenv('RESEARCH_PORTAL_DB') ?: $dataDir . '/research_portal.sqlite';
$databaseDirectory = dirname($databaseFile);
if (!is_dir($databaseDirectory)) {
    mkdir($databaseDirectory, 0700, true);
}

try {
    $pdo = new PDO('sqlite:' . $databaseFile, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
} catch (Throwable $e) {
    http_response_code(500);
    exit('Application database unavailable.');
}

$schema = <<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    external_id TEXT NOT NULL UNIQUE,
    erp_verified INTEGER NOT NULL DEFAULT 0 CHECK(erp_verified IN (0, 1)),
    display_name TEXT NOT NULL,
    email TEXT,
    is_suspended INTEGER NOT NULL DEFAULT 0,
    platform_role TEXT NOT NULL DEFAULT 'member',
    erp_roles_json TEXT NOT NULL DEFAULT '[]',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS organizations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    description TEXT,
    created_by INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL
);
CREATE TABLE IF NOT EXISTS teams (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER,
    name TEXT NOT NULL,
    description TEXT,
    research_interests TEXT,
    visibility TEXT NOT NULL DEFAULT 'private',
    status TEXT NOT NULL DEFAULT 'active',
    created_by INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(organization_id) REFERENCES organizations(id) ON DELETE SET NULL,
    FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE RESTRICT
);
CREATE TABLE IF NOT EXISTS team_members (
    team_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    role TEXT NOT NULL DEFAULT 'researcher',
    status TEXT NOT NULL DEFAULT 'active',
    joined_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(team_id, user_id),
    FOREIGN KEY(team_id) REFERENCES teams(id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS team_invitations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    team_id INTEGER NOT NULL,
    email TEXT,
    code TEXT NOT NULL UNIQUE,
    invited_by INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    expires_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(team_id) REFERENCES teams(id) ON DELETE CASCADE,
    FOREIGN KEY(invited_by) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS team_join_requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    team_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INTEGER,
    reviewed_at TEXT,
    UNIQUE(team_id, user_id),
    FOREIGN KEY(team_id) REFERENCES teams(id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY(reviewed_by) REFERENCES users(id) ON DELETE SET NULL
);
CREATE TABLE IF NOT EXISTS research_topics (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    team_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    description TEXT,
    progress INTEGER NOT NULL DEFAULT 0,
    created_by INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(team_id, name),
    FOREIGN KEY(team_id) REFERENCES teams(id) ON DELETE CASCADE,
    FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE RESTRICT
);
CREATE TABLE IF NOT EXISTS topic_members (
    topic_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    PRIMARY KEY(topic_id, user_id),
    FOREIGN KEY(topic_id) REFERENCES research_topics(id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS research_papers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    team_id INTEGER NOT NULL,
    topic_id INTEGER,
    uploaded_by INTEGER NOT NULL,
    title TEXT NOT NULL,
    abstract TEXT,
    publication_year INTEGER,
    journal TEXT,
    doi TEXT,
    description TEXT,
    stored_name TEXT NOT NULL,
    original_name TEXT NOT NULL,
    file_size INTEGER NOT NULL,
    mime_type TEXT NOT NULL,
    visibility TEXT NOT NULL DEFAULT 'team',
    status TEXT NOT NULL DEFAULT 'published',
    upload_date TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(team_id) REFERENCES teams(id) ON DELETE CASCADE,
    FOREIGN KEY(topic_id) REFERENCES research_topics(id) ON DELETE SET NULL,
    FOREIGN KEY(uploaded_by) REFERENCES users(id) ON DELETE RESTRICT
);
CREATE TABLE IF NOT EXISTS paper_authors (
    paper_id INTEGER NOT NULL,
    author_name TEXT NOT NULL,
    author_order INTEGER NOT NULL DEFAULT 1,
    PRIMARY KEY(paper_id, author_order),
    FOREIGN KEY(paper_id) REFERENCES research_papers(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS paper_keywords (
    paper_id INTEGER NOT NULL,
    keyword TEXT NOT NULL,
    PRIMARY KEY(paper_id, keyword),
    FOREIGN KEY(paper_id) REFERENCES research_papers(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS team_tags (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    team_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    created_by INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(team_id, name),
    UNIQUE(id, team_id),
    FOREIGN KEY(team_id) REFERENCES teams(id) ON DELETE CASCADE,
    FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE RESTRICT
);
CREATE TABLE IF NOT EXISTS paper_tags (
    team_id INTEGER NOT NULL,
    paper_id INTEGER NOT NULL,
    tag_id INTEGER NOT NULL,
    PRIMARY KEY(paper_id, tag_id),
    FOREIGN KEY(paper_id, team_id) REFERENCES research_papers(id, team_id) ON DELETE CASCADE,
    FOREIGN KEY(tag_id, team_id) REFERENCES team_tags(id, team_id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS paper_annotations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    paper_id INTEGER NOT NULL,
    team_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    kind TEXT NOT NULL CHECK(kind IN ('note', 'highlight')),
    page_number INTEGER NOT NULL CHECK(page_number > 0),
    content TEXT,
    selected_text TEXT,
    x REAL,
    y REAL,
    width REAL,
    height REAL,
    color TEXT NOT NULL DEFAULT '#ffe36e',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(paper_id) REFERENCES research_papers(id) ON DELETE CASCADE,
    FOREIGN KEY(team_id) REFERENCES teams(id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS research_projects (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    team_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    description TEXT,
    status TEXT NOT NULL DEFAULT 'active',
    created_by INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(team_id) REFERENCES teams(id) ON DELETE CASCADE,
    FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE RESTRICT
);
CREATE TABLE IF NOT EXISTS project_members (
    project_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    role TEXT NOT NULL DEFAULT 'member',
    PRIMARY KEY(project_id, user_id),
    FOREIGN KEY(project_id) REFERENCES research_projects(id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS research_notes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    team_id INTEGER NOT NULL,
    paper_id INTEGER,
    user_id INTEGER NOT NULL,
    note TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(team_id) REFERENCES teams(id) ON DELETE CASCADE,
    FOREIGN KEY(paper_id) REFERENCES research_papers(id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS activity_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    team_id INTEGER,
    user_id INTEGER,
    action TEXT NOT NULL,
    details TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(team_id) REFERENCES teams(id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
);
CREATE TABLE IF NOT EXISTS audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    actor_id INTEGER,
    action TEXT NOT NULL,
    target_type TEXT,
    target_id INTEGER,
    details TEXT,
    ip_address TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(actor_id) REFERENCES users(id) ON DELETE SET NULL
);
CREATE TABLE IF NOT EXISTS reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    reporter_id INTEGER NOT NULL,
    target_type TEXT NOT NULL,
    target_id INTEGER NOT NULL,
    reason TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(reporter_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS platform_settings (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_team_members_user ON team_members(user_id, status);
CREATE INDEX IF NOT EXISTS idx_team_members_team ON team_members(team_id, status);
CREATE INDEX IF NOT EXISTS idx_topics_team ON research_topics(team_id);
CREATE INDEX IF NOT EXISTS idx_papers_team ON research_papers(team_id);
CREATE INDEX IF NOT EXISTS idx_papers_topic ON research_papers(topic_id);
CREATE INDEX IF NOT EXISTS idx_papers_uploader ON research_papers(uploaded_by);
CREATE INDEX IF NOT EXISTS idx_paper_annotations_private ON paper_annotations(paper_id, user_id, page_number);
CREATE INDEX IF NOT EXISTS idx_tags_team ON team_tags(team_id, name);
CREATE INDEX IF NOT EXISTS idx_notes_team ON research_notes(team_id);
CREATE INDEX IF NOT EXISTS idx_activity_team ON activity_logs(team_id);
CREATE UNIQUE INDEX IF NOT EXISTS uq_papers_id_team ON research_papers(id, team_id);
CREATE TRIGGER IF NOT EXISTS trg_annotations_team_insert
BEFORE INSERT ON paper_annotations
WHEN NOT EXISTS (SELECT 1 FROM research_papers WHERE id = NEW.paper_id AND team_id = NEW.team_id)
BEGIN
    SELECT RAISE(ABORT, 'annotation paper must belong to its team');
END;
CREATE TRIGGER IF NOT EXISTS trg_annotations_team_update
BEFORE UPDATE OF paper_id, team_id, user_id ON paper_annotations
WHEN NOT EXISTS (SELECT 1 FROM research_papers WHERE id = NEW.paper_id AND team_id = NEW.team_id)
BEGIN
    SELECT RAISE(ABORT, 'annotation paper must belong to its team');
END;
SQL;
$pdo->exec($schema);

// Existing local SQLite databases receive additive schema changes on startup.
$userColumns = $pdo->query('PRAGMA table_info(users)')->fetchAll();
if (!in_array('erp_roles_json', array_column($userColumns, 'name'), true)) {
    $pdo->exec("ALTER TABLE users ADD COLUMN erp_roles_json TEXT NOT NULL DEFAULT '[]'");
}
if (!in_array('erp_verified', array_column($userColumns, 'name'), true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN erp_verified INTEGER NOT NULL DEFAULT 0');
}

require_once __DIR__ . '/core.php';
