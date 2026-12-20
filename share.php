<?php
declare(strict_types=1);

/*
 * Read-only view of a conversation.
 *   share.php?t=TOKEN          public share link (the conversation as it was when shared)
 *   share.php?c=ID&print=1     the owner's own conversation, opened for printing / saving as PDF
 */

$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
require __DIR__ . '/api/bootstrap.php';
require __DIR__ . '/api/lib/attachments.php';
require __DIR__ . '/api/lib/websearch.php';

// bootstrap.php sets JSON headers for the API; this page is HTML.
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");

$token = (string)($_GET['t'] ?? '');
$conversationId = (string)($_GET['c'] ?? '');
$print = isset($_GET['print']);
$title = null;
$messages = [];
$sharedAt = null;

try {
    $pdo = db();

    if (preg_match('/^[a-f0-9]{32}$/', $token)) {
        $stmt = $pdo->prepare(
            'SELECT s.conversation_id, s.last_message_id, s.updated_at, c.title
             FROM conversation_shares s
             JOIN conversations c ON c.id = s.conversation_id
             WHERE s.token = ?'
        );
        $stmt->execute([$token]);
        $share = $stmt->fetch();

        if ($share) {
            $title = (string)$share['title'];
            $sharedAt = (string)$share['updated_at'];
            $stmt = $pdo->prepare(
                'SELECT id, role, content FROM messages
                 WHERE conversation_id = ? AND id <= ? AND role IN ("user", "assistant")
                 ORDER BY id ASC'
            );
            $stmt->execute([$share['conversation_id'], $share['last_message_id']]);
            $messages = $stmt->fetchAll();
        }
    } elseif ($conversationId !== '' && ($conversation = owned_conversation($conversationId))) {
        $title = (string)$conversation['title'];
        $stmt = $pdo->prepare(
            'SELECT id, role, content FROM messages
             WHERE conversation_id = ? AND role IN ("user", "assistant")
             ORDER BY id ASC'
        );
        $stmt->execute([$conversationId]);
        $messages = $stmt->fetchAll();
    }
} catch (Throwable $e) {
    error_log('Synapse share page error: ' . $e->getMessage());
    $title = null;
}

// File names only: shared links never expose the files themselves.
$files = isset($pdo) && $messages ? attachments_for_messages($pdo, array_column($messages, 'id')) : [];
$sources = isset($pdo) && $messages ? websearch_sources_for_messages($pdo, array_column($messages, 'id')) : [];

$found = $title !== null;
if (!$found) {
    http_response_code(404);
}

$h = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$asset = static fn (string $path): string => $path . '?v=' . (int)@filemtime(__DIR__ . '/' . $path);
$pageTitle = $found ? $title . ' · Synapse AI' : 'Conversation not found · Synapse AI';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title><?= $h($pageTitle) ?></title>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap">
  <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="<?= $h($asset('assets/css/app.css')) ?>">
</head>
<body class="light share-page"<?= $print ? ' data-print="1"' : '' ?>>
  <header class="share-header">
    <a class="top-brand" href="./">
      <span class="mini-glyph">S</span>
      <span>Synapse <b>AI</b></span>
    </a>
    <a class="share-cta" href="./">Start your own chat</a>
  </header>

  <main class="share-main">
<?php if (!$found): ?>
    <div class="share-heading">
      <h1>This conversation isn't available</h1>
      <p>The link may be wrong, or its owner stopped sharing it.</p>
    </div>
<?php else: ?>
    <div class="share-heading">
      <div class="eyebrow"><?= $sharedAt ? 'SHARED CONVERSATION' : 'CONVERSATION' ?></div>
      <h1><?= $h($title) ?></h1>
<?php if ($sharedAt): ?>
      <p>Shared from Synapse AI. This is a copy as of <?= $h(date('j F Y', strtotime($sharedAt) ?: time())) ?>; later messages aren't included.</p>
<?php endif; ?>
    </div>

    <div class="messages" id="shareMessages">
<?php foreach ($messages as $message): $role = $message['role'] === 'user' ? 'user' : 'assistant'; ?>
      <article class="message <?= $role ?>" data-role="<?= $role ?>">
        <div class="message-avatar <?= $role ?>"><?= $role === 'user' ? 'U' : 'S' ?></div>
        <div class="message-body">
          <div class="message-meta"><div class="message-label"><?= $role === 'user' ? 'USER' : 'SYNAPSE' ?></div></div>
<?php if (!empty($files[(int)$message['id']])): ?>
          <div class="message-files">
<?php foreach ($files[(int)$message['id']] as $file): ?>
            <span class="file-chip"><span class="file-chip-kind"><?= $file['kind'] === 'image' ? 'Image' : 'File' ?></span><?= $h((string)$file['name']) ?></span>
<?php endforeach; ?>
            </div>
          </div>
<?php endif; ?>
          <div class="message-content"><?= nl2br($h((string)$message['content'])) ?></div>
<?php if (!empty($sources[(int)$message['id']])): ?>
          <div class="message-sources">
            <div class="message-sources-heading">Sources</div>
            <div class="source-list">
<?php foreach ($sources[(int)$message['id']] as $source): ?>
            <a class="source-chip" href="<?= $h($source['url']) ?>" target="_blank" rel="noopener noreferrer nofollow">
              <span class="source-number"><?= (int)$source['n'] ?></span>
              <span class="source-text"><span class="source-title"><?= $h($source['title']) ?></span><span class="source-domain"><?= $h($source['domain']) ?></span></span>
            </a>
<?php endforeach; ?>
          </div>
<?php endif; ?>
        </div>
      </article>
<?php endforeach; ?>
    </div>

    <script type="application/json" id="shareData"><?= json_encode(
        array_map(static fn ($m) => ['role' => $m['role'], 'content' => $m['content']], $messages),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    ) ?></script>
<?php endif; ?>
  </main>

  <footer class="share-footer">Synapse AI can make mistakes. Check important information.</footer>

  <script src="<?= $h($asset('assets/js/markdown.js')) ?>"></script>
  <script src="<?= $h($asset('assets/js/share.js')) ?>"></script>
</body>
</html>
