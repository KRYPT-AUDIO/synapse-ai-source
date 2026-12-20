<?php
declare(strict_types=1);

/**
 * Synapse AI — plans and usage limits.
 *
 * Plans live in membership_plans. Each has:
 *   standard_message_limit / standard_window_hours  messages per rolling window
 *                                                    (e.g. 20 every 5 hours)
 *   reasoning_daily_limit                            Smart-mode messages per 24 hours
 * A NULL limit means unlimited.
 *
 * Someone's plan is their active row in user_subscriptions (set by an admin
 * for now, by payments later), otherwise Free. Guests are on Free, counted by
 * their device.
 *
 * Every reply is recorded in usage_records ('message', or 'smart' for Smart
 * mode, which counts towards both limits). While a reply is being written a
 * row in usage_reservations holds its place, so two tabs can't both use the
 * last message.
 */

/** The current user's plan (a membership_plans row), or null if plans aren't set up. */
function plan_current(PDO $pdo): ?array
{
    static $cache = [];
    $userId = current_user_id();
    $key = $userId ?? 'guest';

    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        if ($userId !== null) {
            $stmt = $pdo->prepare(
                'SELECT p.*, s.provider AS subscription_source, s.current_period_end
                 FROM user_subscriptions s
                 JOIN membership_plans p ON p.id = s.plan_id
                 WHERE s.user_id = ?
                   AND s.status IN ("active", "trialing")
                   AND (s.current_period_end IS NULL OR s.current_period_end > NOW())
                 ORDER BY p.sort_order DESC
                 LIMIT 1'
            );
            $stmt->execute([$userId]);
            $plan = $stmt->fetch();
            if ($plan) {
                return $cache[$key] = $plan;
            }
        }

        $plan = $pdo->query('SELECT * FROM membership_plans WHERE plan_code = "free" AND is_active = 1 LIMIT 1')->fetch();
        return $cache[$key] = ($plan ?: null);
    } catch (PDOException $e) {
        error_log('Synapse plans: ' . $e->getMessage());
        return $cache[$key] = null; // Plans not set up: no limits.
    }
}

/** SQL condition and value that select the current user's (or guest device's) usage. */
function usage_owner(): array
{
    $userId = current_user_id();

    return $userId !== null
        ? ['user_id = ?', $userId]
        : ['user_id IS NULL AND device_token_hash = ?', device_token_hash()];
}

function plan_limit(?array $plan, string $column): ?int
{
    if ($plan === null || !array_key_exists($column, $plan) || $plan[$column] === null) {
        return null;
    }

    return max(0, (int)$plan[$column]);
}

/** ISO 8601 time in UTC for a database timestamp plus some hours. */
function usage_time_after(string $timestamp, int $hours, PDO $pdo): string
{
    // UNIX_TIMESTAMP reads the value in the database's own time zone.
    $stmt = $pdo->prepare('SELECT UNIX_TIMESTAMP(?)');
    $stmt->execute([$timestamp]);
    $epoch = (int)$stmt->fetchColumn();

    return gmdate('Y-m-d\TH:i:s\Z', ($epoch ?: time()) + $hours * 3600);
}

/**
 * The plan and what is left of it:
 * [
 *   'plan'     => ['code', 'name', 'description'],
 *   'messages' => ['limit', 'used', 'remaining', 'window_hours', 'resets_at'],
 *   'smart'    => ['limit', 'used', 'remaining', 'resets_at'],
 * ]
 * limit/remaining are null when unlimited; resets_at is when the next
 * message frees up (null if nothing has been used).
 */
function usage_status(PDO $pdo): array
{
    $plan = plan_current($pdo);
    [$ownerSql, $ownerValue] = usage_owner();

    $limit = plan_limit($plan, 'standard_message_limit');
    $windowHours = max(1, (int)($plan['standard_window_hours'] ?? 24));
    $smartLimit = plan_limit($plan, 'reasoning_daily_limit');

    $count = static function (string $types, int $hours) use ($pdo, $ownerSql, $ownerValue): array {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS used, MIN(created_at) AS oldest FROM usage_records
             WHERE $ownerSql AND usage_type IN ($types) AND created_at > NOW() - INTERVAL ? HOUR"
        );
        $stmt->execute([$ownerValue, $hours]);
        $row = $stmt->fetch();

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM usage_reservations
             WHERE $ownerSql AND usage_type IN ($types) AND expires_at > NOW()"
        );
        $stmt->execute([$ownerValue]);

        return [(int)$row['used'] + (int)$stmt->fetchColumn(), $row['oldest']];
    };

    [$used, $oldest] = $count('"message", "smart"', $windowHours);
    [$smartUsed, $smartOldest] = $count('"smart"', 24);

    return [
        'plan' => $plan ? [
            'code' => $plan['plan_code'],
            'name' => $plan['name'],
            'description' => $plan['description'],
        ] : null,
        'messages' => [
            'limit' => $limit,
            'used' => $used,
            'remaining' => $limit === null ? null : max(0, $limit - $used),
            'window_hours' => $windowHours,
            'resets_at' => $oldest ? usage_time_after((string)$oldest, $windowHours, $pdo) : null,
        ],
        'smart' => [
            'limit' => $smartLimit,
            'used' => $smartUsed,
            'remaining' => $smartLimit === null ? null : max(0, $smartLimit - $smartUsed),
            'resets_at' => $smartOldest ? usage_time_after((string)$smartOldest, 24, $pdo) : null,
        ],
    ];
}

/** Hold a place for a reply while it is written. Returns the reservation ID. */
function usage_reserve(PDO $pdo, string $type): int
{
    $userId = current_user_id();
    $stmt = $pdo->prepare(
        'INSERT INTO usage_reservations (user_id, device_token_hash, request_reference, usage_type, expires_at)
         VALUES (?, ?, ?, ?, NOW() + INTERVAL 10 MINUTE)'
    );
    $stmt->execute([$userId, $userId === null ? device_token_hash() : null, bin2hex(random_bytes(16)), $type]);

    // Clear out old reservations now and then (crashed or abandoned requests).
    if (random_int(1, 50) === 1) {
        $pdo->exec('DELETE FROM usage_reservations WHERE expires_at < NOW() - INTERVAL 1 DAY');
    }

    return (int)$pdo->lastInsertId();
}

function usage_release(PDO $pdo, int $reservationId): void
{
    $pdo->prepare('DELETE FROM usage_reservations WHERE id = ?')->execute([$reservationId]);
}

/** Record one reply against the user's allowance. */
function usage_record(PDO $pdo, string $type, string $conversationId, ?string $model, array $stats): void
{
    $userId = current_user_id();
    $stmt = $pdo->prepare(
        'INSERT INTO usage_records
           (user_id, device_token_hash, conversation_id, usage_type, model, prompt_tokens, completion_tokens, usage_units, request_reference)
         VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)'
    );
    $stmt->execute([
        $userId,
        $userId === null ? device_token_hash() : null,
        $conversationId,
        $type,
        $model !== null ? mb_substr($model, 0, 150) : null,
        (int)($stats['prompt_tokens'] ?? 0),
        (int)($stats['generated_tokens'] ?? 0),
        bin2hex(random_bytes(16)),
    ]);
}

/** A short explanation of the limit that was reached, for error messages. */
function usage_limit_message(array $status): string
{
    $limit = (int)$status['messages']['limit'];
    $hours = (int)$status['messages']['window_hours'];
    $plan = $status['plan']['name'] ?? 'your';

    return sprintf(
        'You’ve used all %d messages in your %s plan’s %d-hour allowance.',
        $limit,
        $plan,
        $hours
    );
}
