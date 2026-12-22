<?php
require_once __DIR__ . '/../app/bootstrap.php';
$user = app_require_user($pdo);
$paperId = (int)($_GET['paper_id'] ?? 0);
$stmt = $pdo->prepare(
    "SELECT p.id, p.team_id, p.title, p.original_name, t.name AS room_name
     FROM research_papers p
     JOIN teams t ON t.id = p.team_id
     WHERE p.id = ? AND p.status = 'published' AND t.status = 'active'"
);
$stmt->execute([$paperId]);
$paper = $stmt->fetch();
if (!$paper || !app_team_membership($pdo, (int)$paper['team_id'], (int)$user['id'])) {
    http_response_code(404);
    exit('Paper not found.');
}
$readerConfig = json_encode([
    'paperId' => (int)$paper['id'],
    'streamUrl' => 'paper.php?action=stream&id=' . (int)$paper['id'],
    'annotationUrl' => 'paper.php?action=annotations',
    'csrfToken' => $_SESSION['csrf_token'],
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="csrf-token" content="<?= app_e((string)$_SESSION['csrf_token']) ?>">
  <title><?= app_e($paper['title']) ?> | Research Reader</title>
  <link rel="stylesheet" href="css/app.css">
</head>
<body class="reader-page">
  <header class="reader-header">
    <a class="button" href="paper.php?team_id=<?= (int)$paper['team_id'] ?>">← <?= app_e($paper['room_name']) ?></a>
    <div class="reader-title"><span class="muted">Private room paper</span><h1><?= app_e($paper['title']) ?></h1></div>
    <div class="reader-header-actions"><a class="button" href="paper.php?action=download&amp;id=<?= (int)$paper['id'] ?>">Download source PDF</a><button class="button primary" id="exportPdf" type="button">Export annotated copy</button></div>
  </header>
  <nav class="reader-toolbar" aria-label="PDF reading tools">
    <button class="button" id="previousPage" type="button" aria-label="Previous page">‹</button>
    <label class="reader-page-control">Page <input id="pageNumber" type="number" min="1" value="1" aria-label="Current page"> <span>of <span id="pageCount">—</span></span></label>
    <button class="button" id="nextPage" type="button" aria-label="Next page">›</button>
    <span class="toolbar-separator" aria-hidden="true"></span>
    <button class="button" id="zoomOut" type="button" aria-label="Zoom out">−</button>
    <button class="button" id="zoomIn" type="button" aria-label="Zoom in">+</button>
    <button class="button" id="fitWidth" type="button">Fit width</button>
    <span class="toolbar-separator" aria-hidden="true"></span>
    <form id="searchForm" class="reader-search"><label class="sr-only" for="searchText">Find text in this PDF</label><input id="searchText" type="search" placeholder="Find in paper"><button class="button" type="submit">Find</button></form>
    <button class="button tool-button" id="highlightMode" type="button" aria-pressed="false">Draw highlight</button>
    <button class="button" id="highlightPage" type="button">Highlight page</button>
  </nav>
  <div class="reader-status" id="readerStatus" role="status" aria-live="polite">Loading the protected PDF…</div>
  <main class="reader-layout">
    <section class="pdf-stage" aria-label="PDF page viewer">
      <div class="pdf-page-frame" id="pageFrame">
        <canvas id="pdfCanvas" aria-label="Current PDF page"></canvas>
        <div class="annotation-layer" id="annotationLayer" aria-label="Your private highlights"></div>
      </div>
      <div class="reader-fallback"><a href="paper.php?action=download&amp;id=<?= (int)$paper['id'] ?>">Download the PDF if the online reader cannot load.</a></div>
    </section>
    <aside class="annotation-sidebar" aria-label="Private paper notes">
      <div class="annotation-heading"><div><span class="eyebrow">YOUR PRIVATE WORKSPACE</span><h2>Notes &amp; highlights</h2></div><span class="private-pill">Only you</span></div>
      <p class="muted">Your notes and highlights are private to your ERP account, even inside a shared room.</p>
      <form id="noteForm" class="stack-form">
        <label for="noteText">Note on page <span id="notePageLabel">1</span></label>
        <textarea id="noteText" maxlength="10000" rows="5" placeholder="Capture a question, idea, or key finding…" required></textarea>
        <button class="button primary" type="submit">Save private note</button>
      </form>
      <p class="annotation-help">To highlight: choose Draw highlight, then drag over a page area. You can also highlight the entire page with the keyboard-accessible button above.</p>
      <h3 class="saved-heading">Saved annotations</h3>
      <div id="annotationList" class="annotation-list"><p class="muted">Loading your annotations…</p></div>
    </aside>
  </main>
  <script id="readerConfig" type="application/json"><?= $readerConfig ?></script>
  <script type="module" src="js/reader.js"></script>
</body>
</html>
