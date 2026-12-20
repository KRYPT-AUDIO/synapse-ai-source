<?php
declare(strict_types=1);

/*
 * Admin API. Only accounts listed in providers.ini [admin] user_ids.
 *   overview                     headline numbers and the last 14 days
 *   users {query?}               users with plan and activity
 *   set_plan {user_id, plan}     give a user a plan by hand ("free" removes it)
 *   providers                    AI providers, search and local model status
 *   test_provider {provider}     check a provider's key and response time now
 *   plans                        plans and their limits
 *   update_plan {plan, ...}      change a plan's description and limits
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/lib/llm.php';
require __DIR__ . '/lib/plans.php';
require __DIR__ . '/lib/mailer.php';

api_require_post();

try {
    $config = llm_provider_config();
    $adminId = current_user_id();

    if (!synapse_ai_is_admin($adminId, $config)) {
        api_respond(403, ['error' => 'This page is for Synapse administrators.']);
    }

    // Changes must come from this site's own pages.
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== ($_SERVER['HTTP_HOST'] ?? '')) {
        api_respond(403, ['error' => 'Request refused.']);
    }

    $pdo = db();
    $data = request_data();
    $action = (string)($data['action'] ?? '');

    switch ($action) {
        case 'overview':
            api_respond(200, ['ok' => true] + admin_overview($pdo));

        case 'users':
            api_respond(200, ['ok' => true, 'users' => admin_users($pdo, (string)($data['query'] ?? ''))]);

        case 'set_plan':
            admin_set_plan($pdo, (int)($data['user_id'] ?? 0), (string)($data['plan'] ?? ''));
            error_log(sprintf('Synapse admin: user %d set plan "%s" for user %d', $adminId, (string)$data['plan'], (int)$data['user_id']));
            api_respond(200, ['ok' => true]);

        case 'providers':
            api_respond(200, ['ok' => true] + admin_providers($pdo, $config));

        case 'test_provider':
            api_respond(200, ['ok' => true, 'result' => admin_test_provider($config, (string)($data['provider'] ?? ''))]);

        case 'plans':
            api_respond(200, ['ok' => true, 'plans' => admin_plans($pdo)]);

        case 'update_plan':
            admin_update_plan($pdo, $data);
            error_log(sprintf('Synapse admin: user %d updated plan "%s"', $adminId, (string)($data['plan'] ?? '')));
            api_respond(200, ['ok' => true, 'plans' => admin_plans($pdo)]);
    }

    api_respond(400, ['error' => 'Unknown admin action.']);

} catch (InvalidArgumentException $e) {
    api_respond(422, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Synapse admin error: ' . $e->getMessage());
    api_respond(500, ['error' => 'The admin service hit an error.']);
}

function admin_count(PDO $pdo, string $sql, array $params = []): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function admin_overview(PDO $pdo): array
{
    $totals = [
        'users' => admin_count($pdo, 'SELECT COUNT(*) FROM users'),
        'new_users_7d' => admin_count($pdo, 'SELECT COUNT(*) FROM users WHERE created_at > NOW() - INTERVAL 7 DAY'),
        'conversations' => admin_count($pdo, 'SELECT COUNT(DISTINCT conversation_id) FROM messages'),
        'messages_today' => admin_count($pdo, 'SELECT COUNT(*) FROM usage_records WHERE created_at >= CURDATE()'),
        'messages_7d' => admin_count($pdo, 'SELECT COUNT(*) FROM usage_records WHERE created_at > NOW() - INTERVAL 7 DAY'),
        'active_users_7d' => admin_count($pdo, 'SELECT COUNT(DISTINCT user_id) FROM usage_records WHERE user_id IS NOT NULL AND created_at > NOW() - INTERVAL 7 DAY'),
        'active_guests_7d' => admin_count($pdo, 'SELECT COUNT(DISTINCT device_token_hash) FROM usage_records WHERE user_id IS NULL AND created_at > NOW() - INTERVAL 7 DAY'),
        'shared_links' => admin_count($pdo, 'SELECT COUNT(*) FROM conversation_shares'),
        'files_7d' => admin_count($pdo, 'SELECT COUNT(*) FROM attachments WHERE created_at > NOW() - INTERVAL 7 DAY'),
    ];

    $days = [];
    for ($i = 13; $i >= 0; $i--) {
        $days[date('Y-m-d', strtotime("-$i days"))] = 0;
    }
    $rows = $pdo->query(
        'SELECT DATE(created_at) AS day, COUNT(*) AS n FROM usage_records
         WHERE created_at >= CURDATE() - INTERVAL 13 DAY GROUP BY DATE(created_at)'
    )->fetchAll();
    foreach ($rows as $row) {
        if (isset($days[$row['day']])) {
            $days[$row['day']] = (int)$row['n'];
        }
    }

    $models = $pdo->query(
        'SELECT COALESCE(model, "unknown") AS model, COUNT(*) AS replies,
                SUM(prompt_tokens) AS prompt_tokens, SUM(completion_tokens) AS completion_tokens
         FROM usage_records WHERE created_at > NOW() - INTERVAL 7 DAY
         GROUP BY model ORDER BY replies DESC LIMIT 12'
    )->fetchAll();

    return [
        'totals' => $totals,
        'days' => array_map(static fn ($day, $n) => ['day' => $day, 'messages' => $n], array_keys($days), $days),
        'models' => array_map(static fn ($m) => [
            'model' => $m['model'],
            'replies' => (int)$m['replies'],
            'prompt_tokens' => (int)$m['prompt_tokens'],
            'completion_tokens' => (int)$m['completion_tokens'],
        ], $models),
    ];
}

function admin_users(PDO $pdo, string $query): array
{
    $query = trim(mb_substr($query, 0, 100));
    $where = '';
    $params = [];
    if ($query !== '') {
        $where = 'WHERE u.email LIKE ? OR u.display_name LIKE ?';
        $like = '%' . addcslashes($query, '%_\\') . '%';
        $params = [$like, $like];
    }

    $stmt = $pdo->prepare(
        "SELECT u.id, u.email, u.display_name, u.created_at,
                (SELECT p.name FROM user_subscriptions s JOIN membership_plans p ON p.id = s.plan_id
                 WHERE s.user_id = u.id AND s.status IN ('active', 'trialing')
                   AND (s.current_period_end IS NULL OR s.current_period_end > NOW())
                 ORDER BY p.sort_order DESC LIMIT 1) AS plan,
                (SELECT COUNT(*) FROM usage_records r WHERE r.user_id = u.id AND r.created_at > NOW() - INTERVAL 7 DAY) AS messages_7d,
                (SELECT MAX(r.created_at) FROM usage_records r WHERE r.user_id = u.id) AS last_active,
                (SELECT COUNT(*) FROM conversations c WHERE c.user_id = u.id) AS conversations
         FROM users u $where
         ORDER BY u.created_at DESC
         LIMIT 200"
    );
    $stmt->execute($params);

    return array_map(static fn ($u) => [
        'id' => (int)$u['id'],
        'email' => $u['email'],
        'name' => $u['display_name'],
        'created_at' => $u['created_at'],
        'plan' => $u['plan'] ?? 'Free',
        'messages_7d' => (int)$u['messages_7d'],
        'last_active' => $u['last_active'],
        'conversations' => (int)$u['conversations'],
    ], $stmt->fetchAll());
}

/** Give a user a plan by hand. Payments (later) use their own subscription rows. */
function admin_set_plan(PDO $pdo, int $userId, string $planCode): void
{
    if (admin_count($pdo, 'SELECT COUNT(*) FROM users WHERE id = ?', [$userId]) === 0) {
        throw new InvalidArgumentException('That user doesn’t exist.');
    }

    $stmt = $pdo->prepare('SELECT id FROM membership_plans WHERE plan_code = ?');
    $stmt->execute([$planCode]);
    $planId = $stmt->fetchColumn();
    if ($planId === false) {
        throw new InvalidArgumentException('That plan doesn’t exist.');
    }

    $pdo->beginTransaction();
    try {
        // End any earlier hand-given plan.
        $pdo->prepare(
            'UPDATE user_subscriptions SET status = "canceled", canceled_at = NOW()
             WHERE user_id = ? AND provider = "manual" AND status IN ("active", "trialing")'
        )->execute([$userId]);

        if ($planCode !== 'free') {
            $pdo->prepare(
                'INSERT INTO user_subscriptions
                   (user_id, plan_id, provider, environment, provider_subscription_id, status, current_period_start)
                 VALUES (?, ?, "manual", "production", ?, "active", NOW())'
            )->execute([$userId, (int)$planId, 'manual-' . bin2hex(random_bytes(8))]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function admin_providers(PDO $pdo, array $config): array
{
    $health = llm_read_state('health');
    $usage = [];
    foreach ($pdo->query(
        'SELECT SUBSTRING_INDEX(model, "/", 1) AS provider, COUNT(*) AS n, MAX(created_at) AS last_used
         FROM usage_records WHERE created_at > NOW() - INTERVAL 7 DAY GROUP BY provider'
    )->fetchAll() as $row) {
        $usage[$row['provider']] = $row;
    }

    $providers = [];
    foreach ($config['providers'] as $id => $provider) {
        if ($provider['kind'] !== 'chat') {
            continue;
        }
        $restingUntil = (int)($health[$id] ?? 0);
        $providers[] = [
            'id' => $id,
            'label' => $provider['label'],
            'enabled' => (bool)$provider['enabled'],
            'has_key' => !$provider['requires_key'] || $provider['api_key'] !== '',
            'priority' => (int)$provider['priority'],
            'problem' => $provider['config_error'] ?? null,
            'resting_seconds' => max(0, $restingUntil - time()),
            'replies_7d' => (int)($usage[$id]['n'] ?? 0),
            'last_used' => $usage[$id]['last_used'] ?? null,
        ];
    }
    usort($providers, static fn ($a, $b) => $a['priority'] <=> $b['priority']);

    return [
        'providers' => $providers,
        'services' => [
            admin_ping('Local model (Ollama)', 'http://127.0.0.1:11434/api/tags'),
            admin_ping('Web search (SearXNG)', 'http://127.0.0.1:8888/healthz'),
            [
                'label' => 'Email',
                'ok' => mail_ready(),
                'detail' => mail_ready()
                    ? 'Sending through ' . mail_config()['host']
                    : 'Not set up: emails are written to the log (see /etc/synapse-ai/mail.ini)',
                'ms' => 0,
            ],
        ],
        'settings' => [
            'free_only' => (bool)$config['general']['free_only'],
            'local_fallback' => (bool)$config['general']['fallback_to_ollama'],
            'config_file' => $config['source']['path'],
        ],
    ];
}

function admin_ping(string $label, string $url): array
{
    $started = microtime(true);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4]);
    curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'label' => $label,
        'ok' => $status === 200,
        'detail' => $status === 200 ? 'Running' : ($status ? "HTTP $status" : 'Not responding'),
        'ms' => (int)round((microtime(true) - $started) * 1000),
    ];
}

/** Ask a provider for its model list right now: shows whether its key works. */
function admin_test_provider(array $config, string $id): array
{
    $provider = $config['providers'][$id] ?? null;
    if (!$provider || $provider['kind'] !== 'chat') {
        throw new InvalidArgumentException('Unknown provider.');
    }
    if ($id === 'ollama') {
        return admin_ping($provider['label'], $provider['base_url'] . '/api/tags');
    }
    if ($provider['api_key'] === '') {
        return ['label' => $provider['label'], 'ok' => false, 'detail' => 'No API key in providers.ini (add api_key = ...)', 'ms' => 0];
    }

    $started = microtime(true);
    $ch = curl_init($provider['base_url'] . '/models');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $provider['api_key']],
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $count = count((array)(json_decode((string)$body, true)['data'] ?? []));
    $detail = match (true) {
        $status === 200 => "Key works · $count models available",
        $status === 401, $status === 403 => 'The key was rejected (HTTP ' . $status . ')',
        $status === 429 => 'Rate limited right now (HTTP 429)',
        $status === 0 => 'Could not connect',
        default => 'HTTP ' . $status,
    };

    return ['label' => $provider['label'], 'ok' => $status === 200, 'detail' => $detail, 'ms' => (int)round((microtime(true) - $started) * 1000)];
}

function admin_plans(PDO $pdo): array
{
    return array_map(static fn ($p) => [
        'code' => $p['plan_code'],
        'name' => $p['name'],
        'description' => $p['description'],
        'price_pence' => (int)$p['monthly_price_pence'],
        'messages' => $p['standard_message_limit'] !== null ? (int)$p['standard_message_limit'] : null,
        'window_hours' => (int)$p['standard_window_hours'],
        'smart_per_day' => (int)$p['reasoning_daily_limit'],
        'active' => (bool)$p['is_active'],
        'subscribers' => (int)$p['subscribers'],
    ], $pdo->query(
        'SELECT p.*, (SELECT COUNT(*) FROM user_subscriptions s WHERE s.plan_id = p.id AND s.status IN ("active", "trialing")) AS subscribers
         FROM membership_plans p ORDER BY p.sort_order, p.id'
    )->fetchAll());
}

function admin_update_plan(PDO $pdo, array $data): void
{
    $code = (string)($data['plan'] ?? '');
    if (admin_count($pdo, 'SELECT COUNT(*) FROM membership_plans WHERE plan_code = ?', [$code]) === 0) {
        throw new InvalidArgumentException('That plan doesn’t exist.');
    }

    $messages = $data['messages'] ?? null;
    $messages = ($messages === null || $messages === '') ? null : (int)$messages;
    $window = (int)($data['window_hours'] ?? 0);
    $smart = (int)($data['smart_per_day'] ?? 0);
    $description = trim(mb_substr((string)($data['description'] ?? ''), 0, 300));

    if ($messages !== null && ($messages < 0 || $messages > 100000)) {
        throw new InvalidArgumentException('Messages must be between 0 and 100,000, or empty for unlimited.');
    }
    if ($window < 1 || $window > 168) {
        throw new InvalidArgumentException('The window must be between 1 and 168 hours.');
    }
    if ($smart < 0 || $smart > 100000) {
        throw new InvalidArgumentException('Smart messages must be between 0 and 100,000.');
    }

    $pdo->prepare(
        'UPDATE membership_plans
         SET description = ?, standard_message_limit = ?, standard_window_hours = ?, reasoning_daily_limit = ?
         WHERE plan_code = ?'
    )->execute([$description, $messages, $window, $smart, $code]);
}
