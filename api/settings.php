<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

api_require_post();

$defaults = [
    'theme' => 'light',
    'response_length' => 'balanced',
    'response_tone' => 'natural',
    'custom_instructions' => '',
    'memory_enabled' => true,
];

function clean_preferences(array $input, array $defaults): array {
    $result = $defaults;

    if (isset($input['theme']) && in_array($input['theme'], ['dark', 'light'], true)) {
        $result['theme'] = $input['theme'];
    }

    if (isset($input['response_length']) &&
        in_array($input['response_length'], ['concise', 'balanced', 'detailed'], true)) {
        $result['response_length'] = $input['response_length'];
    }

    if (isset($input['response_tone']) &&
        in_array($input['response_tone'], ['natural', 'friendly', 'professional'], true)) {
        $result['response_tone'] = $input['response_tone'];
    }

    if (isset($input['custom_instructions'])) {
        $result['custom_instructions'] = mb_substr(
            trim((string)$input['custom_instructions']),
            0,
            1000
        );
    }

    if (array_key_exists('memory_enabled', $input)) {
        $result['memory_enabled'] = filter_var(
            $input['memory_enabled'],
            FILTER_VALIDATE_BOOLEAN
        );
    }

    return $result;
}

try {
    $data = request_data();
    $action = (string)($data['action'] ?? 'get');
    $userId = current_user_id();
    $pdo = db();

    if ($action === 'get') {
        $preferences = $defaults;

        if ($userId !== null) {
            $stmt = $pdo->prepare(
                'SELECT preferences_json FROM user_preferences WHERE user_id = ? LIMIT 1'
            );
            $stmt->execute([$userId]);
            $stored = $stmt->fetchColumn();

            if (is_string($stored)) {
                $decoded = json_decode($stored, true);
                if (is_array($decoded)) {
                    $preferences = clean_preferences($decoded, $defaults);
                }
            }
        }

        api_respond(200, [
            'ok' => true,
            'preferences' => $preferences,
            'synced' => $userId !== null,
        ]);
    }

    if ($action === 'save') {
        $preferences = clean_preferences(
            is_array($data['preferences'] ?? null) ? $data['preferences'] : [],
            $defaults
        );

        if ($userId !== null) {
            $json = json_encode($preferences, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if ($json === false) {
                api_respond(500, ['error' => 'Could not prepare your settings.']);
            }

            $stmt = $pdo->prepare(
                'INSERT INTO user_preferences (user_id, preferences_json)
                 VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE preferences_json = VALUES(preferences_json)'
            );
            $stmt->execute([$userId, $json]);
        }

        api_respond(200, [
            'ok' => true,
            'preferences' => $preferences,
            'synced' => $userId !== null,
        ]);
    }

    api_respond(400, ['error' => 'Unknown settings action.']);

} catch (Throwable $e) {
    error_log('Synapse settings error: ' . $e->getMessage());
    api_respond(500, ['error' => 'Could not load or save settings.']);
}
