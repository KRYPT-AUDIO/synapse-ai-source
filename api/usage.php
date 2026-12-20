<?php
declare(strict_types=1);

/*
 * Plan and usage for the Settings page.
 *   POST {action: "status"}  the current plan, messages left, and all plans
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/lib/plans.php';

api_require_post();

try {
    $pdo = db();
    $data = request_data();

    if (($data['action'] ?? 'status') !== 'status') {
        api_respond(400, ['error' => 'Unknown usage action.']);
    }

    $plans = [];
    try {
        $rows = $pdo->query(
            'SELECT plan_code, name, description, monthly_price_pence, currency,
                    standard_message_limit, standard_window_hours, reasoning_daily_limit
             FROM membership_plans WHERE is_active = 1 ORDER BY sort_order, id'
        )->fetchAll();

        foreach ($rows as $row) {
            $plans[] = [
                'code' => $row['plan_code'],
                'name' => $row['name'],
                'description' => $row['description'],
                'price_pence' => (int)$row['monthly_price_pence'],
                'currency' => $row['currency'],
                'messages' => $row['standard_message_limit'] !== null ? (int)$row['standard_message_limit'] : null,
                'window_hours' => (int)$row['standard_window_hours'],
                'smart_per_day' => $row['reasoning_daily_limit'] !== null ? (int)$row['reasoning_daily_limit'] : null,
            ];
        }
    } catch (PDOException) {
        $plans = [];
    }

    api_respond(200, [
        'ok' => true,
        'usage' => usage_status($pdo),
        'plans' => $plans,
        'signed_in' => current_user_id() !== null,
    ]);
} catch (Throwable $e) {
    error_log('Synapse usage error: ' . $e->getMessage());
    api_respond(500, ['error' => 'Usage details are unavailable right now.']);
}
