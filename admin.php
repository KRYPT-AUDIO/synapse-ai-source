<?php
declare(strict_types=1);

/*
 * Synapse AI admin page: users, usage, provider health and plans.
 * Only accounts listed in providers.ini [admin] user_ids can use it.
 */

$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
require __DIR__ . '/api/bootstrap.php';
require __DIR__ . '/api/providers/config.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");

$isAdmin = synapse_ai_is_admin(current_user_id(), synapse_ai_load_provider_config());
if (!$isAdmin) {
    http_response_code(403);
}

$asset = static fn (string $path): string => htmlspecialchars($path . '?v=' . (int)@filemtime(__DIR__ . '/' . $path), ENT_QUOTES);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Admin · Synapse AI</title>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap">
  <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="<?= $asset('assets/css/app.css') ?>">
</head>
<body class="light share-page admin-page">
  <header class="share-header">
    <a class="top-brand" href="./">
      <span class="mini-glyph">S</span>
      <span>Synapse <b>AI</b></span>
      <span class="version">ADMIN</span>
    </a>
    <a class="share-cta" href="./">Back to chat</a>
  </header>

  <main class="share-main admin-main">
<?php if (!$isAdmin): ?>
    <div class="share-heading">
      <h1>This page is for administrators</h1>
      <p>Sign in on the chat page with an administrator account, then come back here.</p>
    </div>
<?php else: ?>
    <div class="share-heading">
      <div class="eyebrow">SYNAPSE LABS · ADMIN</div>
      <h1>Admin</h1>
    </div>

    <nav class="admin-tabs" role="tablist">
      <button type="button" class="pill-button primary" role="tab" data-tab="overview" aria-selected="true">Overview</button>
      <button type="button" class="pill-button" role="tab" data-tab="users" aria-selected="false">Users</button>
      <button type="button" class="pill-button" role="tab" data-tab="providers" aria-selected="false">Providers</button>
      <button type="button" class="pill-button" role="tab" data-tab="plans" aria-selected="false">Plans</button>
    </nav>

    <section class="admin-panel" data-panel="overview">
      <div class="admin-stats" id="overviewStats"></div>
      <h2 class="admin-heading">Messages, last 14 days</h2>
      <div class="admin-chart" id="overviewChart"></div>
      <h2 class="admin-heading">Models used, last 7 days</h2>
      <div class="table-wrap"><table class="admin-table" id="overviewModels"></table></div>
    </section>

    <section class="admin-panel" data-panel="users" hidden>
      <label class="library-search">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
        <span class="visually-hidden">Search users</span>
        <input type="search" id="userSearch" placeholder="Search by name or email" autocomplete="off">
      </label>
      <div class="table-wrap"><table class="admin-table" id="usersTable"></table></div>
    </section>

    <section class="admin-panel" data-panel="providers" hidden>
      <h2 class="admin-heading">Services on this server</h2>
      <div class="admin-stats" id="servicesList"></div>
      <h2 class="admin-heading">AI providers <small>in the order they are tried</small></h2>
      <div class="table-wrap"><table class="admin-table" id="providersTable"></table></div>
      <p class="admin-note" id="providerNote"></p>
    </section>

    <section class="admin-panel" data-panel="plans" hidden>
      <p class="admin-note">Limits apply straight away. Empty messages means unlimited. Prices and payments are not set up yet.</p>
      <div class="admin-plan-list" id="plansList"></div>
    </section>
<?php endif; ?>
  </main>

  <div class="toast" id="toast" role="status"></div>
<?php if ($isAdmin): ?>
  <script src="<?= $asset('assets/js/admin.js') ?>"></script>
<?php endif; ?>
</body>
</html>
