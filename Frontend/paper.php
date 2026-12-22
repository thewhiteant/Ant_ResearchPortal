<?php
require_once __DIR__ . '/../app/bootstrap.php';
$action = (string)($_GET['action'] ?? 'list');

if ($action === 'annotations') {
    $user = app_current_user($pdo);
    if (!$user) app_json_response(['error' => 'Sign in with GAPS ERP to continue.'], 401);
    $paperId = (int)($_GET['paper_id'] ?? $_POST['paper_id'] ?? 0);
    $stmt = $pdo->prepare('SELECT id, team_id FROM research_papers WHERE id = ? AND status = \'published\'');
    $stmt->execute([$paperId]);
    $paperAccess = $stmt->fetch();
    if (!$paperAccess) app_json_response(['error' => 'Paper not found.'], 404);
    if (!app_team_membership($pdo, (int)$paperAccess['team_id'], (int)$user['id'])) {
        app_json_response(['error' => 'Paper not found.'], 404);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        app_json_response(['annotations' => app_private_paper_annotations($pdo, $paperId, (int)$user['id'])]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') app_json_response(['error' => 'Method not allowed.'], 405);
    $csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!hash_equals((string)$_SESSION['csrf_token'], $csrf)) {
        app_json_response(['error' => 'Your session token expired. Reload the reader and try again.'], 403);
    }
    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) app_json_response(['error' => 'Invalid request body.'], 400);
    $operation = (string)($input['operation'] ?? '');

    if ($operation === 'delete') {
        $annotationId = (int)($input['annotation_id'] ?? 0);
        $stmt = $pdo->prepare('DELETE FROM paper_annotations WHERE id = ? AND paper_id = ? AND user_id = ?');
        $stmt->execute([$annotationId, $paperId, (int)$user['id']]);
        if ($stmt->rowCount() !== 1) app_json_response(['error' => 'Annotation not found.'], 404);
        app_json_response(['ok' => true]);
    }
    if ($operation === 'update') {
        $annotationId = (int)($input['annotation_id'] ?? 0);
        $content = trim((string)($input['content'] ?? ''));
        if ($content === '' || app_length($content) > 10000) {
            app_json_response(['error' => 'A note must contain 1 to 10,000 characters.'], 422);
        }
        $stmt = $pdo->prepare("UPDATE paper_annotations SET content = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND paper_id = ? AND user_id = ? AND kind = 'note'");
        $stmt->execute([$content, $annotationId, $paperId, (int)$user['id']]);
        if ($stmt->rowCount() !== 1) app_json_response(['error' => 'Your note could not be updated.'], 404);
        app_json_response(['ok' => true]);
    }
    if ($operation !== 'create') app_json_response(['error' => 'Unknown annotation action.'], 400);

    $kind = (string)($input['kind'] ?? '');
    $pageNumber = filter_var($input['page_number'] ?? null, FILTER_VALIDATE_INT);
    $colors = ['#ffe36e', '#9ce8b3', '#8acbff', '#ff9eb5'];
    $color = (string)($input['color'] ?? $colors[0]);
    if (!in_array($kind, ['note', 'highlight'], true) || !$pageNumber || $pageNumber > 10000) {
        app_json_response(['error' => 'Choose a valid annotation type and page.'], 422);
    }
    if (!in_array($color, $colors, true)) app_json_response(['error' => 'Choose a supported highlight color.'], 422);
    $content = null;
    $selectedText = null;
    $x = $y = $width = $height = null;
    if ($kind === 'note') {
        $content = trim((string)($input['content'] ?? ''));
        if ($content === '' || app_length($content) > 10000) {
            app_json_response(['error' => 'A note must contain 1 to 10,000 characters.'], 422);
        }
    } else {
        foreach (['x', 'y', 'width', 'height'] as $field) {
            if (!isset($input[$field]) || !is_numeric($input[$field])) {
                app_json_response(['error' => 'Draw a highlight area on the page first.'], 422);
            }
        }
        $x = (float)$input['x']; $y = (float)$input['y'];
        $width = (float)$input['width']; $height = (float)$input['height'];
        if ($x < 0 || $y < 0 || $width <= 0 || $height <= 0 || $x + $width > 1.001 || $y + $height > 1.001) {
            app_json_response(['error' => 'Highlight coordinates are outside the page.'], 422);
        }
        $selectedText = app_text(trim((string)($input['selected_text'] ?? '')), 1000) ?: null;
    }

    $stmt = $pdo->prepare('INSERT INTO paper_annotations (paper_id, team_id, user_id, kind, page_number, content, selected_text, x, y, width, height, color) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $paperId, (int)$paperAccess['team_id'], (int)$user['id'], $kind, $pageNumber,
        $content, $selectedText, $x, $y, $width, $height, $color,
    ]);
    app_log_activity($pdo, (int)$paperAccess['team_id'], (int)$user['id'], 'paper.annotation.created', $kind);
    app_json_response(['ok' => true, 'annotation_id' => (int)$pdo->lastInsertId()]);
}

$user = app_require_user($pdo);
$paperId = (int)($_GET['id'] ?? $_GET['paper_id'] ?? 0);
$teamId = (int)($_GET['team_id'] ?? $_POST['team_id'] ?? 0);

if ($action === 'download' || $action === 'stream') {
    $stmt = $pdo->prepare("SELECT id, team_id, title, stored_name, original_name, file_size FROM research_papers WHERE id = ? AND status = 'published'");
    $stmt->execute([$paperId]);
    $paper = $stmt->fetch();
    if (!$paper) { http_response_code(404); exit('Paper not found.'); }
    if (!app_team_membership($pdo, (int)$paper['team_id'], (int)$user['id'])) {
        http_response_code(404);
        exit('Paper not found.');
    }
    if (!preg_match('/^[a-f0-9]{32}\.pdf$/', (string)$paper['stored_name'])) {
        http_response_code(404);
        exit('File unavailable.');
    }
    $directory = APP_ROOT . '/storage/research/team_' . (int)$paper['team_id'] . '/papers';
    $path = realpath($directory . '/' . $paper['stored_name']);
    $root = realpath($directory);
    if (!$path || !$root || dirname($path) !== $root || !is_file($path)) {
        http_response_code(404);
        exit('File unavailable.');
    }
    $size = filesize($path);
    $start = 0;
    $end = $size - 1;
    $status = 200;
    $range = (string)($_SERVER['HTTP_RANGE'] ?? '');
    if ($range !== '') {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', $range, $parts)) {
            header('Content-Range: bytes */' . $size);
            http_response_code(416);
            exit;
        }
        if ($parts[1] === '' && $parts[2] !== '') {
            $suffixLength = (int)$parts[2];
            $start = max(0, $size - $suffixLength);
        } else {
            $start = (int)$parts[1];
            if ($parts[2] !== '') $end = min($end, (int)$parts[2]);
        }
        if ($start >= $size || $end < $start) {
            header('Content-Range: bytes */' . $size);
            http_response_code(416);
            exit;
        }
        $status = 206;
    }
    http_response_code($status);
    header('Content-Type: application/pdf');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . ($end - $start + 1));
    if ($status === 206) header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$paper['original_name']);
    header('Content-Disposition: ' . ($action === 'download' ? 'attachment' : 'inline') . '; filename="' . $filename . '"');
    $handle = fopen($path, 'rb');
    fseek($handle, $start);
    $remaining = $end - $start + 1;
    while ($remaining > 0 && !feof($handle)) {
        $chunk = fread($handle, min(8192, $remaining));
        if ($chunk === false || $chunk === '') break;
        echo $chunk;
        $remaining -= strlen($chunk);
    }
    fclose($handle);
    exit;
}

if ($action === 'upload') {
    if (!$teamId) app_redirect('home.php');
    app_require_team($pdo, $teamId, ['owner', 'admin', 'researcher']);
    $stmt = $pdo->prepare('SELECT id, name FROM research_topics WHERE team_id = ? ORDER BY name');
    $stmt->execute([$teamId]);
    $topics = $stmt->fetchAll();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        app_verify_csrf();
        $title = trim((string)($_POST['title'] ?? ''));
        if ($title === '' || app_length($title) > 250) {
            $error = 'Paper title is required and must be under 250 characters.';
        } elseif (!isset($_FILES['pdf']) || $_FILES['pdf']['error'] !== UPLOAD_ERR_OK) {
            $error = 'Choose a PDF that fits the server upload limit and try again.';
        } else {
            $file = $_FILES['pdf'];
            $topicId = (int)($_POST['topic_id'] ?? 0);
            if ($topicId > 0) {
                $stmt = $pdo->prepare('SELECT 1 FROM research_topics WHERE id = ? AND team_id = ?');
                $stmt->execute([$topicId, $teamId]);
                if (!$stmt->fetchColumn()) $error = 'Choose a topic from this room.';
            }
            if ($error === '' && $file['size'] > 100 * 1024 * 1024) $error = 'PDF exceeds the 100 MB limit.';
            if ($error === '') {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = $finfo ? finfo_file($finfo, $file['tmp_name']) : false;
                if ($finfo) finfo_close($finfo);
                $handle = fopen($file['tmp_name'], 'rb');
                $signature = $handle ? fread($handle, 5) : false;
                if ($handle) fclose($handle);
                if ($mime !== 'application/pdf' || $signature !== '%PDF-') {
                    $error = 'The uploaded file is not a valid PDF.';
                } else {
                    $storedName = bin2hex(random_bytes(16)) . '.pdf';
                    $directory = APP_ROOT . '/storage/research/team_' . $teamId . '/papers';
                    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                        $error = 'Unable to create secure room storage.';
                    } else {
                        $destination = $directory . '/' . $storedName;
                        if (!move_uploaded_file($file['tmp_name'], $destination)) {
                            $error = 'Unable to store the uploaded PDF.';
                        } else {
                            try {
                                $pdo->beginTransaction();
                                $stmt = $pdo->prepare('INSERT INTO research_papers (team_id, topic_id, uploaded_by, title, abstract, publication_year, journal, doi, description, stored_name, original_name, file_size, mime_type) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                                $stmt->execute([
                                    $teamId, $topicId ?: null, (int)$user['id'], app_text($title, 250),
                                    app_text(trim((string)($_POST['abstract'] ?? '')), 10000),
                                    (int)($_POST['publication_year'] ?? 0) ?: null,
                                    app_text(trim((string)($_POST['journal'] ?? '')), 250),
                                    app_text(trim((string)($_POST['doi'] ?? '')), 250),
                                    app_text(trim((string)($_POST['description'] ?? '')), 5000),
                                    $storedName, app_text(basename((string)$file['name']), 255),
                                    (int)$file['size'], 'application/pdf',
                                ]);
                                $paperId = (int)$pdo->lastInsertId();
                                foreach (array_slice(array_filter(array_map('trim', explode(',', (string)($_POST['authors'] ?? '')))), 0, 50) as $index => $author) {
                                    $stmt = $pdo->prepare('INSERT INTO paper_authors (paper_id, author_name, author_order) VALUES (?, ?, ?)');
                                    $stmt->execute([$paperId, app_text($author, 200), $index + 1]);
                                }
                                foreach (array_slice(array_filter(array_map('trim', explode(',', (string)($_POST['keywords'] ?? '')))), 0, 30) as $keyword) {
                                    $stmt = $pdo->prepare('INSERT OR IGNORE INTO paper_keywords (paper_id, keyword) VALUES (?, ?)');
                                    $stmt->execute([$paperId, app_text($keyword, 100)]);
                                }
                                foreach (array_slice(array_filter(array_map('trim', explode(',', (string)($_POST['tags'] ?? '')))), 0, 20) as $tag) {
                                    $tag = app_text($tag, 60);
                                    $stmt = $pdo->prepare('INSERT OR IGNORE INTO team_tags (team_id, name, created_by) VALUES (?, ?, ?)');
                                    $stmt->execute([$teamId, $tag, (int)$user['id']]);
                                    $stmt = $pdo->prepare('SELECT id FROM team_tags WHERE team_id = ? AND name = ?');
                                    $stmt->execute([$teamId, $tag]);
                                    $tagId = (int)$stmt->fetchColumn();
                                    $stmt = $pdo->prepare('INSERT OR IGNORE INTO paper_tags (team_id, paper_id, tag_id) VALUES (?, ?, ?)');
                                    $stmt->execute([$teamId, $paperId, $tagId]);
                                }
                                app_log_activity($pdo, $teamId, (int)$user['id'], 'paper.uploaded', $title);
                                app_audit($pdo, (int)$user['id'], 'paper.uploaded', 'paper', $paperId, $title);
                                $pdo->commit();
                                app_redirect('paper.php?team_id=' . $teamId);
                            } catch (Throwable $e) {
                                if ($pdo->inTransaction()) $pdo->rollBack();
                                if (is_file($destination)) unlink($destination);
                                throw $e;
                            }
                        }
                    }
                }
            }
        }
    }
}

if (!$teamId) app_redirect('home.php');
app_require_team($pdo, $teamId);
$query = trim((string)($_GET['q'] ?? ''));
$topicFilter = (int)($_GET['topic_id'] ?? 0);
$tagFilter = (int)($_GET['tag_id'] ?? 0);
$where = ["p.team_id = ?", "p.status = 'published'"];
$params = [$teamId];
if ($topicFilter > 0) {
    $where[] = 'p.topic_id = ?';
    $params[] = $topicFilter;
}
if ($tagFilter > 0) {
    $where[] = 'EXISTS (SELECT 1 FROM paper_tags pt WHERE pt.paper_id = p.id AND pt.team_id = p.team_id AND pt.tag_id = ?)';
    $params[] = $tagFilter;
}
if ($query !== '') {
    $where[] = '(p.title LIKE ? OR p.abstract LIKE ? OR p.description LIKE ? OR p.journal LIKE ? OR EXISTS (SELECT 1 FROM paper_authors pa WHERE pa.paper_id = p.id AND pa.author_name LIKE ?) OR EXISTS (SELECT 1 FROM paper_keywords pk WHERE pk.paper_id = p.id AND pk.keyword LIKE ?) OR EXISTS (SELECT 1 FROM paper_tags pt JOIN team_tags tt ON tt.id = pt.tag_id AND tt.team_id = pt.team_id WHERE pt.paper_id = p.id AND pt.team_id = p.team_id AND tt.name LIKE ?))';
    $pattern = '%' . $query . '%';
    array_push($params, $pattern, $pattern, $pattern, $pattern, $pattern, $pattern, $pattern);
}
$stmt = $pdo->prepare(
    'SELECT p.id, p.title, p.publication_year, p.journal, p.upload_date, rt.name AS topic_name,
       GROUP_CONCAT(DISTINCT tt.name) AS tag_names
     FROM research_papers p
     LEFT JOIN research_topics rt ON rt.id = p.topic_id AND rt.team_id = p.team_id
     LEFT JOIN paper_tags pt ON pt.paper_id = p.id AND pt.team_id = p.team_id
     LEFT JOIN team_tags tt ON tt.id = pt.tag_id AND tt.team_id = pt.team_id
     WHERE ' . implode(' AND ', $where) . '
     GROUP BY p.id
     ORDER BY p.upload_date DESC
     LIMIT 200'
);
$stmt->execute($params);
$papers = $stmt->fetchAll();
$stmt = $pdo->prepare('SELECT id, name FROM teams WHERE id = ? AND status = \'active\'');
$stmt->execute([$teamId]);
$team = $stmt->fetch();
$stmt = $pdo->prepare('SELECT id, name FROM research_topics WHERE team_id = ? ORDER BY name');
$stmt->execute([$teamId]);
$topics = $stmt->fetchAll();
$stmt = $pdo->prepare('SELECT id, name FROM team_tags WHERE team_id = ? ORDER BY name');
$stmt->execute([$teamId]);
$tags = $stmt->fetchAll();
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Papers | Research Portal</title><link rel="stylesheet" href="css/app.css"></head>
<body><div class="layout"><aside class="sidebar"><a class="sidebar-brand" href="home.php" aria-label="Research Portal home"><img src="logo.php" alt="Research Portal"></a><a href="home.php">My rooms</a><a href="team.php?id=<?= $teamId ?>">Workspace</a><a href="paper.php?team_id=<?= $teamId ?>">Papers</a><a href="logout.php">Sign out</a></aside><main class="main">
<?php if ($action === 'upload'): ?>
  <h1>Upload research paper</h1><?php if (!empty($error)): ?><div class="alert error" role="alert"><?= app_e($error) ?></div><?php endif; ?>
  <form method="post" enctype="multipart/form-data" class="card stack-form"><?= app_csrf_field() ?><input type="hidden" name="team_id" value="<?= $teamId ?>"><label>PDF (maximum 100 MB)<input type="file" name="pdf" accept="application/pdf" required></label><label>Title<input name="title" maxlength="250" required></label><label>Authors, comma separated<input name="authors"></label><label>Abstract<textarea name="abstract"></textarea></label><label>Keywords, comma separated<input name="keywords"></label><label>Room tags, comma separated<input name="tags" placeholder="methods, survey, 2026"></label><label>Research topic<select name="topic_id"><option value="">None</option><?php foreach ($topics as $topic): ?><option value="<?= (int)$topic['id'] ?>"><?= app_e($topic['name']) ?></option><?php endforeach; ?></select></label><label>Publication year<input name="publication_year" type="number" min="1000" max="2100"></label><label>Journal / conference<input name="journal"></label><label>DOI<input name="doi"></label><label>Description<textarea name="description"></textarea></label><button class="button primary" type="submit">Upload to private room</button></form>
<?php else: ?>
  <div class="topbar"><div><div class="muted"><?= app_e($team['name']) ?> · private library</div><h1>Research papers</h1></div><a class="button primary" href="paper.php?team_id=<?= $teamId ?>&action=upload">Upload paper</a></div>
  <form method="get" class="filter-form"><input type="hidden" name="team_id" value="<?= $teamId ?>"><label>Search papers, authors, keywords<input name="q" value="<?= app_e($query) ?>" placeholder="Search this room only"></label><label>Topic<select name="topic_id"><option value="">All topics</option><?php foreach ($topics as $topic): ?><option value="<?= (int)$topic['id'] ?>" <?= $topicFilter === (int)$topic['id'] ? 'selected' : '' ?>><?= app_e($topic['name']) ?></option><?php endforeach; ?></select></label><label>Tag<select name="tag_id"><option value="">All tags</option><?php foreach ($tags as $tag): ?><option value="<?= (int)$tag['id'] ?>" <?= $tagFilter === (int)$tag['id'] ? 'selected' : '' ?>><?= app_e($tag['name']) ?></option><?php endforeach; ?></select></label><button class="button" type="submit">Filter</button></form>
  <div class="table-wrap"><table><thead><tr><th>Title</th><th>Topic</th><th>Year</th><th>Room tags</th><th></th></tr></thead><tbody><?php foreach ($papers as $paper): ?><tr><td><a href="read.php?paper_id=<?= (int)$paper['id'] ?>"><?= app_e($paper['title']) ?></a><div class="muted"><?= app_e($paper['journal'] ?: '') ?></div></td><td><?= app_e($paper['topic_name'] ?: '') ?></td><td><?= app_e((string)($paper['publication_year'] ?: '')) ?></td><td><?= app_e($paper['tag_names'] ?: '') ?></td><td><a href="paper.php?action=download&id=<?= (int)$paper['id'] ?>">Download PDF</a></td></tr><?php endforeach; ?><?php if (!$papers): ?><tr><td colspan="5" class="muted">No matching papers in this room.</td></tr><?php endif; ?></tbody></table></div>
<?php endif; ?>
</main></div></body></html>
