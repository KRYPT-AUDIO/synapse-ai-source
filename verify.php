<?php
declare(strict_types=1);

/* Confirms an email address from the link in the verification email. */

$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
require __DIR__ . '/api/bootstrap.php';
require __DIR__ . '/api/lib/accounts.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; script-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

$ok = false;
try {
    $pdo = db();
    $row = account_token_use($pdo, (string)($_GET['t'] ?? ''), 'verify_email');
    if ($row !== null) {
        account_mark_verified($pdo, (int)$row['user_id'], (string)$row['email']);
        $ok = true;
    }
} catch (Throwable $e) {
    error_log('Synapse verify error: ' . $e->getMessage());
}

if (!$ok) {
    http_response_code(400);
}

$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title><?= $ok ? 'Email confirmed' : 'Link not valid' ?> · Synapse AI</title>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap">
  <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="assets/css/app.css?v=<?= (int)@filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body class="light share-page">
  <header class="share-header">
    <a class="top-brand" href="./"><span class="mini-glyph">S</span><span>Synapse <b>AI</b></span></a>
  </header>
  <main class="share-main account-page">
    <div class="share-heading">
<?php if ($ok): ?>
      <div class="eyebrow">ACCOUNT</div>
      <h1>Your email is confirmed</h1>
      <p>Thanks<?= !empty($row['display_name']) ? ', ' . $h((string)$row['display_name']) : '' ?>. <?= $h((string)$row['email']) ?> is now confirmed for your Synapse AI account.</p>
<?php else: ?>
      <div class="eyebrow">ACCOUNT</div>
      <h1>This link isn’t valid any more</h1>
      <p>It may have been used already or expired. Sign in and choose “Resend confirmation email” in your account to get a new one.</p>
<?php endif; ?>
      <a class="pill-button primary account-page-button" href="./">Go to Synapse</a>
    </div>
  </main>
</body>
</html>
