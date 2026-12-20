<?php
declare(strict_types=1);

/**
 * Synapse AI — provider configuration.
 *
 * Provider credentials live outside the web root in
 * /etc/synapse-ai/providers.ini. An optional providers.local.ini can be used
 * for credential rotation (for example when the main file is root-owned).
 *
 * This file never exposes credentials to callers outside the server process.
 */

function synapse_ai_provider_definitions(): array
{
    return [
        'openrouter' => [
            'label' => 'OpenRouter',
            'kind' => 'chat',
            'default_base_url' => 'https://openrouter.ai/api/v1',
            'allowed_hosts' => ['openrouter.ai'],
            'default_priority' => 10,
            'requires_key' => true,
            'free_all_default' => false,
            'docs_url' => 'https://openrouter.ai/docs',
        ],
        'gemini' => [
            'label' => 'Google Gemini',
            'kind' => 'chat',
            'default_base_url' => 'https://generativelanguage.googleapis.com',
            'allowed_hosts' => ['generativelanguage.googleapis.com'],
            'default_priority' => 20,
            'requires_key' => true,
            'free_all_default' => false,
            'docs_url' => 'https://ai.google.dev/gemini-api/docs',
        ],
        'groq' => [
            'label' => 'Groq',
            'kind' => 'chat',
            'default_base_url' => 'https://api.groq.com/openai/v1',
            'allowed_hosts' => ['api.groq.com'],
            'default_priority' => 30,
            'requires_key' => true,
            'free_all_default' => true,
            'docs_url' => 'https://console.groq.com/docs',
        ],
        'cerebras' => [
            'label' => 'Cerebras',
            'kind' => 'chat',
            'default_base_url' => 'https://api.cerebras.ai/v1',
            'allowed_hosts' => ['api.cerebras.ai'],
            'default_priority' => 40,
            'requires_key' => true,
            'free_all_default' => true,
            'docs_url' => 'https://inference-docs.cerebras.ai',
        ],
        'huggingface' => [
            'label' => 'Hugging Face',
            'kind' => 'chat',
            'default_base_url' => 'https://router.huggingface.co/v1',
            'allowed_hosts' => [
                'router.huggingface.co',
                'api-inference.huggingface.co',
                'huggingface.co',
            ],
            'default_priority' => 50,
            'requires_key' => true,
            'free_all_default' => false,
            'docs_url' => 'https://huggingface.co/docs/inference-providers',
        ],
        'ollama' => [
            'label' => 'Ollama (local)',
            'kind' => 'chat',
            'default_base_url' => 'http://127.0.0.1:11434',
            'allowed_hosts' => ['127.0.0.1', 'localhost', '::1'],
            'default_priority' => 60,
            'requires_key' => false,
            'free_all_default' => true,
            'docs_url' => 'https://docs.ollama.com',
        ],
        'elevenlabs' => [
            'label' => 'ElevenLabs',
            'kind' => 'audio',
            'default_base_url' => 'https://api.elevenlabs.io',
            'allowed_hosts' => ['api.elevenlabs.io'],
            'default_priority' => 70,
            'requires_key' => true,
            'free_all_default' => false,
            'docs_url' => 'https://elevenlabs.io/docs',
        ],
    ];
}

function synapse_ai_config_bool(mixed $value, bool $default = false): bool
{
    if ($value === null) {
        return $default;
    }

    if (is_bool($value)) {
        return $value;
    }

    return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
}

function synapse_ai_config_list(mixed $value): array
{
    if (is_array($value)) {
        $items = $value;
    } else {
        $items = preg_split('/[\s,]+/', (string)$value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    $result = [];
    foreach ($items as $item) {
        $item = trim((string)$item);
        if ($item !== '') {
            $result[] = $item;
        }
    }

    return array_values(array_unique($result));
}

function synapse_ai_default_config_path(): string
{
    $override = getenv('SYNAPSE_AI_PROVIDERS_INI');
    if (is_string($override) && $override !== '') {
        return $override;
    }

    // The server keeps its file in a provider-config folder; older installs used the parent folder.
    foreach (['/etc/synapse-ai/provider-config/providers.ini', '/etc/synapse-ai/providers.ini'] as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return '/etc/synapse-ai/provider-config/providers.ini';
}

function synapse_ai_default_local_config_path(): string
{
    $override = getenv('SYNAPSE_AI_PROVIDERS_LOCAL_INI');
    if (is_string($override) && $override !== '') {
        return $override;
    }

    foreach (['/etc/synapse-ai/provider-config/providers.local.ini', '/etc/synapse-ai/providers.local.ini'] as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return '/etc/synapse-ai/provider-config/providers.local.ini';
}

function synapse_ai_parse_ini(string $path): array
{
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        return [];
    }

    $parsed = @parse_ini_file($path, true, INI_SCANNER_RAW);

    if (!is_array($parsed)) {
        error_log('Synapse AI: provider configuration could not be parsed: ' . $path);
        return [];
    }

    return $parsed;
}

/**
 * Merge section-based and legacy flat INI keys.
 */
function synapse_ai_normalise_ini(array $parsed, array &$flat): array
{
    $sections = [];

    foreach ($parsed as $key => $value) {
        if (is_array($value)) {
            // Accept both [groq] and [provider_groq].
            $name = preg_replace('/^provider_/', '', strtolower((string)$key));
            $sections[$name] = array_merge($sections[$name] ?? [], $value);
        } else {
            $flat[(string)$key] = $value;
        }
    }

    return $sections;
}

function synapse_ai_flat_lookup(array $flat, array $keys, mixed $default = null): mixed
{
    foreach ($keys as $key) {
        if (array_key_exists($key, $flat)) {
            return $flat[$key];
        }
    }

    return $default;
}

function synapse_ai_load_provider_config(
    array $appConfig = [],
    ?string $path = null,
    ?string $localPath = null
): array {
    $definitions = synapse_ai_provider_definitions();
    $defaultPath = $path ?? synapse_ai_default_config_path();
    $localDefault = $localPath;

    if ($path === null && $localPath === null) {
        $localDefault = synapse_ai_default_local_config_path();
    }

    $flat = [];
    $sections = [];

    foreach ([$defaultPath, $localDefault] as $iniPath) {
        if (!is_string($iniPath) || $iniPath === '') {
            continue;
        }

        $parsed = synapse_ai_parse_ini($iniPath);
        if ($parsed === []) {
            continue;
        }

        // Merge each section independently so providers.local.ini can rotate
        // just an api_key without discarding the main file's policy settings.
        foreach (synapse_ai_normalise_ini($parsed, $flat) as $section => $values) {
            $sections[$section] = array_merge(
                is_array($sections[$section] ?? null) ? $sections[$section] : [],
                is_array($values) ? $values : []
            );
        }
    }

    $generalRaw = is_array($sections['general'] ?? null) ? $sections['general'] : [];

    // The [routing] section uses shorter names for the same settings.
    $routingAliases = [
        'automatic' => 'auto_routing',
        'free_only' => 'free_only',
        'ollama_fallback' => 'fallback_to_ollama',
        'max_retries' => 'max_retries',
        'timeout' => 'request_timeout',
        'default_model' => 'default_model',
        'allow_paid' => 'paid_models_enabled',
    ];
    foreach ((array)($sections['routing'] ?? []) as $key => $value) {
        $target = $routingAliases[strtolower((string)$key)] ?? null;
        if ($target !== null && !array_key_exists($target, $generalRaw) && trim((string)$value) !== '') {
            $generalRaw[$target] = $value;
        }
    }
    // [admin] user_ids = "4, 7" lists the accounts that can open the admin page.
    $adminIds = trim((string)($sections['admin']['user_ids'] ?? ''));
    if ($adminIds !== '' && !array_key_exists('admin_user_ids', $generalRaw)) {
        $generalRaw['admin_user_ids'] = $adminIds;
    }

    $routingPriority = trim((string)($sections['routing']['priority'] ?? ''));
    if ($routingPriority !== '' && synapse_ai_flat_lookup($flat, ['PROVIDER_PRIORITY', 'AI_PROVIDER_PRIORITY']) === null) {
        $flat['PROVIDER_PRIORITY'] = $routingPriority;
    }

    $general = [
        'auto_routing' => true,
        'free_only' => true,
        'fallback_to_ollama' => true,
        'max_retries' => 2,
        'request_timeout' => 60,
        'connect_timeout' => 10,
        'spending_limit_usd' => 0.0,
        'paid_models_enabled' => false,
        'audio_enabled' => false,
        'default_model' => '',
        'cache_dir' => '',
        'model_cache_ttl' => 86400,
        'health_cache_ttl' => 300,
        'max_response_bytes' => 2097152,
        'admin_user_ids' => [],
        'tool_fallback' => false,
    ];

    $generalMap = [
        'auto_routing' => ['AUTO_ROUTING', 'AI_AUTO_ROUTING'],
        'free_only' => ['FREE_ONLY', 'AI_FREE_ONLY'],
        'fallback_to_ollama' => ['FALLBACK_TO_OLLAMA', 'AI_FALLBACK_TO_OLLAMA'],
        'max_retries' => ['MAX_RETRIES', 'AI_MAX_RETRIES'],
        'request_timeout' => ['REQUEST_TIMEOUT', 'AI_REQUEST_TIMEOUT'],
        'connect_timeout' => ['CONNECT_TIMEOUT', 'AI_CONNECT_TIMEOUT'],
        'spending_limit_usd' => ['SPENDING_LIMIT_USD', 'AI_SPENDING_LIMIT_USD'],
        'paid_models_enabled' => ['PAID_MODELS_ENABLED', 'AI_PAID_MODELS_ENABLED'],
        'audio_enabled' => ['AUDIO_ENABLED', 'AI_AUDIO_ENABLED'],
        'default_model' => ['DEFAULT_MODEL', 'AI_DEFAULT_MODEL'],
        'cache_dir' => ['CACHE_DIR', 'AI_CACHE_DIR'],
        'model_cache_ttl' => ['MODEL_CACHE_TTL', 'AI_MODEL_CACHE_TTL'],
        'health_cache_ttl' => ['HEALTH_CACHE_TTL', 'AI_HEALTH_CACHE_TTL'],
        'admin_user_ids' => ['ADMIN_USER_IDS', 'AI_ADMIN_USER_IDS'],
        'tool_fallback' => ['TOOL_FALLBACK', 'AI_TOOL_FALLBACK'],
    ];

    foreach ($generalMap as $target => $keys) {
        $raw = array_key_exists($target, $generalRaw)
            ? $generalRaw[$target]
            : synapse_ai_flat_lookup($flat, $keys);

        if ($raw === null) {
            continue;
        }

        if (in_array($target, [
            'auto_routing',
            'free_only',
            'fallback_to_ollama',
            'paid_models_enabled',
            'audio_enabled',
            'tool_fallback',
        ], true)) {
            $general[$target] = synapse_ai_config_bool($raw);
        } elseif ($target === 'admin_user_ids') {
            $general[$target] = array_values(array_filter(
                array_map('intval', synapse_ai_config_list($raw)),
                static fn (int $id): bool => $id > 0
            ));
        } elseif ($target === 'default_model' || $target === 'cache_dir') {
            $general[$target] = trim((string)$raw);
        } elseif ($target === 'spending_limit_usd') {
            $general[$target] = max(0.0, (float)$raw);
        } else {
            $general[$target] = max(0, (int)$raw);
        }
    }

    // Application-level defaults; INI values always win when present.
    if (isset($appConfig['admin_user_ids']) && $general['admin_user_ids'] === []) {
        $general['admin_user_ids'] = array_values(array_filter(
            array_map('intval', (array)$appConfig['admin_user_ids']),
            static fn (int $id): bool => $id > 0
        ));
    }

    if (isset($appConfig['gateway']) && is_array($appConfig['gateway'])) {
        foreach ($appConfig['gateway'] as $key => $value) {
            if (array_key_exists($key, $general) && $value !== null) {
                $general[$key] = $value;
            }
        }
    }

    if (isset($appConfig['timeout']) && !isset($generalRaw['request_timeout'])
        && synapse_ai_flat_lookup($flat, ['REQUEST_TIMEOUT', 'AI_REQUEST_TIMEOUT']) === null) {
        $general['request_timeout'] = max(10, (int)$appConfig['timeout']);
    }

    // Cache/model TTL values have sensible bounds.
    $general['max_retries'] = max(0, min(5, (int)$general['max_retries']));
    $general['request_timeout'] = max(5, min(300, (int)$general['request_timeout']));
    $general['connect_timeout'] = max(2, min(60, (int)$general['connect_timeout']));
    $general['model_cache_ttl'] = max(300, (int)$general['model_cache_ttl']);
    $general['health_cache_ttl'] = max(30, (int)$general['health_cache_ttl']);
    $general['max_response_bytes'] = max(65536, min(8 * 1024 * 1024, (int)$general['max_response_bytes']));

    // Provider ordering override, for example:
    // PROVIDER_PRIORITY=openrouter,gemini,groq,cerebras,huggingface,ollama
    $priorityOrder = synapse_ai_config_list(
        synapse_ai_flat_lookup($flat, ['PROVIDER_PRIORITY', 'AI_PROVIDER_PRIORITY'], '')
    );

    $priorityMap = [];
    foreach ($priorityOrder as $index => $providerId) {
        $providerId = strtolower($providerId);
        if (isset($definitions[$providerId])) {
            $priorityMap[$providerId] = 10 + ($index * 10);
        }
    }

    $providers = [];

    foreach ($definitions as $id => $definition) {
        $section = is_array($sections[$id] ?? null) ? $sections[$id] : [];
        $upper = strtoupper($id);
        $flatKeys = static function (array $names) use ($flat, $upper): mixed {
            foreach ($names as $name) {
                $key = str_replace('{P}', $upper, $name);
                if (array_key_exists($key, $flat)) {
                    return $flat[$key];
                }
            }
            return null;
        };

        $apiKey = trim((string)(
            $section['api_key']
            ?? $section['apikey']
            ?? $section['key']
            ?? $flatKeys(['{P}_API_KEY'])
            ?? (getenv($upper . '_API_KEY') ?: '')
        ));

        $baseUrl = trim((string)(
            $section['base_url']
            ?? $flatKeys(['{P}_BASE_URL'])
            ?? (getenv($upper . '_BASE_URL') ?: '')
            ?? $definition['default_base_url']
        ));

        if ($id === 'ollama' && $baseUrl === '' && isset($appConfig['api_base_url'])) {
            $baseUrl = (string)$appConfig['api_base_url'];
        }

        $baseUrl = rtrim($baseUrl, '/');

        $freeModelsRaw = $section['free_models']
            ?? $flatKeys(['{P}_FREE_MODELS'])
            ?? getenv($upper . '_FREE_MODELS')
            ?? '';

        $freeAllRaw = array_key_exists('free_all', $section)
            ? $section['free_all']
            : $flatKeys(['{P}_FREE_ALL']);

        $enabledRaw = array_key_exists('enabled', $section)
            ? $section['enabled']
            : $flatKeys(['{P}_ENABLED']);

        $priorityRaw = array_key_exists('priority', $section)
            ? $section['priority']
            : $flatKeys(['{P}_PRIORITY']);

        $configured = !$definition['requires_key'] || $apiKey !== '';
        $enabled = $enabledRaw !== null
            ? synapse_ai_config_bool($enabledRaw)
            : $configured;

        $priority = $priorityRaw !== null
            ? (int)$priorityRaw
            : (int)($priorityMap[$id] ?? $definition['default_priority']);

        $providers[$id] = [
            'id' => $id,
            'label' => $definition['label'],
            'kind' => $definition['kind'],
            'enabled' => $enabled,
            'configured' => $configured,
            'api_key' => $apiKey,
            'base_url' => $baseUrl !== '' ? $baseUrl : $definition['default_base_url'],
            'allowed_hosts' => $definition['allowed_hosts'],
            'default_priority' => $definition['default_priority'],
            'priority' => max(1, min(999, $priority)),
            'requires_key' => $definition['requires_key'],
            'free_models' => synapse_ai_config_list($freeModelsRaw),
            'free_all' => $freeAllRaw !== null
                ? synapse_ai_config_bool($freeAllRaw)
                : (bool)$definition['free_all_default'],
            'docs_url' => $definition['docs_url'],
            // Optional per-tier model lists, e.g. smart_models = model-a, model-b
            'fast_models' => synapse_ai_config_list($section['fast_models'] ?? ''),
            'auto_models' => synapse_ai_config_list($section['auto_models'] ?? ''),
            'smart_models' => synapse_ai_config_list($section['smart_models'] ?? ''),
            'disabled_models' => synapse_ai_config_list($section['disabled_models'] ?? ''),
            'free_tier_eligible' => (bool)$definition['free_all_default'],
        ];

        if ($enabled && $definition['requires_key'] && $apiKey === '') {
            $providers[$id]['enabled'] = false;
            $providers[$id]['config_error'] = 'No API key configured.';
        }
    }

    $priorityMapFinal = [];
    foreach ($providers as $id => $provider) {
        $priorityMapFinal[$id] = (int)$provider['priority'];
    }

    return [
        'general' => $general,
        'providers' => $providers,
        'source' => [
            'path' => $defaultPath,
            'local_path' => $localDefault,
            'loaded' => is_file($defaultPath) || (is_string($localDefault) && is_file($localDefault)),
        ],
        'priority' => $priorityMapFinal,
    ];
}

function synapse_ai_provider_config(array $config, string $provider): ?array
{
    $provider = strtolower($provider);

    return is_array($config['providers'][$provider] ?? null)
        ? $config['providers'][$provider]
        : null;
}

function synapse_ai_public_provider_config(array $config, string $provider): array
{
    $providerConfig = synapse_ai_provider_config($config, $provider);

    if ($providerConfig === null) {
        return [];
    }

    unset($providerConfig['api_key']);

    return $providerConfig;
}

function synapse_ai_mask_secret(string $secret): string
{
    if ($secret === '') {
        return '';
    }

    $length = strlen($secret);
    $suffix = $length >= 4 ? substr($secret, -4) : '';

    return '••••' . $suffix;
}

/**
 * Remove configured credentials from log/error text.
 */
function synapse_ai_redact_secrets(string $text, array $config): string
{
    $secrets = [];

    foreach (($config['providers'] ?? []) as $provider) {
        $key = (string)($provider['api_key'] ?? '');
        if (strlen($key) >= 4) {
            $secrets[] = $key;
        }
    }

    foreach ($secrets as $secret) {
        $text = str_replace($secret, '[redacted]', $text);
    }

    // Generic bearer token and API-key shaped values.
    $text = preg_replace('/(Bearer\s+)[A-Za-z0-9._~+\/=-]{8,}/i', '$1[redacted]', $text) ?? $text;
    $text = preg_replace('/([?&](?:key|api_key|token)=)[^&\s]+/i', '$1[redacted]', $text) ?? $text;

    return $text;
}

function synapse_ai_is_admin(?int $userId, array $config): bool
{
    if ($userId === null) {
        return false;
    }

    $adminIds = $config['general']['admin_user_ids'] ?? [];

    if (is_array($adminIds) && in_array($userId, array_map('intval', $adminIds), true)) {
        return true;
    }

    // Preserve the existing Synapse platform account used for central
    // services when no explicit administrator list is configured.
    if ($adminIds === [] && function_exists('synapse_suno_platform_user_id')) {
        return $userId === synapse_suno_platform_user_id();
    }

    return false;
}

function synapse_ai_require_admin(array $config): int
{
    $userId = current_user_id();

    if ($userId === null || !synapse_ai_is_admin($userId, $config)) {
        api_respond(403, ['error' => 'Administrator access is required.']);
    }

    return $userId;
}

/**
 * Write/rotate a provider credential into providers.local.ini.
 *
 * Returns [ok, message]. The credential is never returned to the caller and
 * is never written to logs. The directory must already be writable by the
 * PHP-FPM account; the recommended setup is root:www-data 0750 with the file
 * root:www-data 0640, managed via the CLI helper.
 */
function synapse_ai_write_provider_secret(
    string $provider,
    string $apiKey,
    ?string $path = null
): array {
    $provider = strtolower(trim($provider));
    $definitions = synapse_ai_provider_definitions();

    if (!isset($definitions[$provider]) || $definitions[$provider]['kind'] === 'chat' && !$definitions[$provider]['requires_key']) {
        return ['ok' => false, 'message' => 'That provider does not accept an API key.'];
    }

    $apiKey = trim($apiKey);
    if ($apiKey === '' || strlen($apiKey) > 512 || preg_match('/[\r\n\0]/', $apiKey)) {
        return ['ok' => false, 'message' => 'Enter a valid API key.'];
    }

    $path = $path ?? synapse_ai_default_local_config_path();
    $dir = dirname($path);

    if (!is_dir($dir)) {
        return ['ok' => false, 'message' => 'The provider configuration directory does not exist.'];
    }

    if (!is_writable($dir)) {
        return [
            'ok' => false,
            'message' => 'The configuration directory is not writable by the web process. Use scripts/provider-config.php on the server to rotate credentials.',
        ];
    }

    $existing = [];
    if (is_file($path)) {
        $parsed = @parse_ini_file($path, true, INI_SCANNER_RAW);
        if (is_array($parsed)) {
            $existing = $parsed;
        }
    }

    $existing[$provider] = is_array($existing[$provider] ?? null) ? $existing[$provider] : [];
    $existing[$provider]['api_key'] = $apiKey;

    $lines = ["; Synapse AI provider credentials. Never commit this file.", ''];
    foreach ($existing as $section => $values) {
        if (!is_array($values)) {
            continue;
        }
        $sectionName = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$section));
        if ($sectionName === '') {
            continue;
        }
        $lines[] = '[' . $sectionName . ']';
        foreach ($values as $key => $value) {
            $key = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$key));
            if ($key === '' || !is_scalar($value)) {
                continue;
            }
            $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$value);
            $lines[] = $key . ' = "' . $escaped . '"';
        }
        $lines[] = '';
    }

    $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($temp, implode("\n", $lines), LOCK_EX) === false) {
        return ['ok' => false, 'message' => 'Could not write the provider configuration.'];
    }

    @chmod($temp, 0640);
    if (!@rename($temp, $path)) {
        @unlink($temp);
        return ['ok' => false, 'message' => 'Could not replace the provider configuration.'];
    }

    return ['ok' => true, 'message' => 'Credential saved. The provider configuration will be reloaded on the next request.'];
}

function synapse_ai_csrf_token(bool $rotate = false): string
{
    if ($rotate || empty($_SESSION['synapse_ai_admin_csrf'])) {
        $_SESSION['synapse_ai_admin_csrf'] = bin2hex(random_bytes(32));
    }

    return (string)$_SESSION['synapse_ai_admin_csrf'];
}

function synapse_ai_require_csrf(array $data): void
{
    $provided = (string)($data['csrf_token'] ?? '');
    $expected = (string)($_SESSION['synapse_ai_admin_csrf'] ?? '');

    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        api_respond(403, ['error' => 'Security token expired. Reload and try again.']);
    }
}
