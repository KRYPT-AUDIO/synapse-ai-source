<?php
declare(strict_types=1);

/*
 * Choose a new password from the link in a password reset email.
 * Opening the link only shows the form; the link is used up when the new
 * password is saved, so email scanners that open links can't spoil it.
 */

$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
require __DIR__ . '/api/bootstrap.php';
require __DIR__ . '/api/lib/accounts.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; script-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

$token = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$state = 'form';
$error = '';
$row = null;

try {
    $pdo = db();
    $row = account_token_find($pdo, $token, 'reset_password');

    if ($row === null) {
        $state = 'invalid';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm'] ?? '');

        if (strlen($password) < 10) {
            $error = 'Your password must contain at least 10 characters.';
        } elseif (strlen($password) > 4096) {
            $error = 'That password is too long.';
        } elseif (!hash_equals($password, $confirm)) {
            $error = 'The two passwords don’t match.';
        } elseif (($used = account_token_use($pdo, $token, 'reset_password')) === null) {
            $state = 'invalid';
        } else {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), (int)$used['user_id']]);
            // Opening the email proved the address belongs to them.
            account_mark_verified($pdo, (int)$used['user_id'], (string)$used['email']);
            // Any other reset links for this account stop working.
            $pdo->prepare('UPDATE auth_tokens SET used_at = NOW() WHERE user_id = ? AND purpose = "reset_password" AND used_at IS NULL')
                ->execute([(int)$used['user_id']]);
            error_log('Synapse: password reset completed for user ' . (int)$used['user_id']);
            $state = 'done';
        }
    }
} catch (Throwable $e) {
    error_log('Synapse reset error: ' . $e->getMessage());
    $state = 'invalid';
}

if ($state === 'invalid') {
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
  <title>Reset your password · Synapse AI</title>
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
      <div class="eyebrow">ACCOUNT</div>
<?php if ($state === 'done'): ?>
      <h1>Your password has been changed</h1>
      <p>Sign in with your new password to carry on.</p>
      <a class="pill-button primary account-page-button" href="./">Go to Synapse</a>
<?php elseif ($state === 'invalid'): ?>
      <h1>This link isn’t valid any more</h1>
      <p>Reset links work once and expire after an hour. Ask for a new one from “Forgot your password?” on the sign-in screen.</p>
      <a class="pill-button primary account-page-button" href="./">Go to Synapse</a>
<?php else: ?>
      <h1>Choose a new password</h1>
      <p>For <?= $h((string)$row['email']) ?>. Use at least 10 characters.</p>
    </div>
    <form class="account-form" method="post" action="reset.php">
      <input type="hidden" name="t" value="<?= $h($token) ?>">
      <input type="email" name="username" value="<?= $h((string)$row['email']) ?>" autocomplete="username" hidden>
      <label for="password">New password</label>
      <input id="password" name="password" type="password" minlength="10" maxlength="4096" autocomplete="new-password" required autofocus>
      <label for="confirm">Type it again</label>
      <input id="confirm" name="confirm" type="password" minlength="10" maxlength="4096" autocomplete="new-password" required>
<?php if ($error !== ''): ?>
      <p class="account-error" role="alert"><?= $h($error) ?></p>
<?php endif; ?>
      <button type="submit" class="pill-button primary">Save new password</button>
    </form>
    <div>
<?php endif; ?>
    </div>
  </main>
</body>
</html>
