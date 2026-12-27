<?php
declare(strict_types=1);

/**
 * Synapse AI — model router.
 *
 * Sends a chat to the best available model and streams the reply. Cloud
 * providers (OpenAI-compatible: OpenRouter, Groq, Cerebras, Hugging Face) are
 * tried in the configured priority order; the local Ollama model is the last
 * resort. A provider that fails before any text arrives is skipped and the next
 * one is tried, so the user only sees an error when every option has failed.
 *
 * Provider keys and settings come from api/providers/config.php, which reads
 * /etc/synapse-ai/provider-config/providers.ini. Keys never leave the server.
 */

require_once dirname(__DIR__) . '/providers/config.php';

const LLM_MODES = ['auto', 'fast', 'smart'];

/**
 * Local Ollama models people can pick by name in the chat. Only the ones that
 * are installed (ollama pull <id>) are offered. The picker sends 'local:<id>'.
 */
const LLM_LOCAL_MODELS = [
    'qwen3.5:0.8b' => ['label' => 'Qwen 3.5 0.8B', 'note' => 'fastest', 'vision' => true],
    'qwen3.5:2b' => ['label' => 'Qwen 3.5 2B', 'note' => 'slower', 'vision' => true],
    'qwen3.5:4b' => ['label' => 'Qwen 3.5 4B', 'note' => 'best, slowest', 'vision' => true],
    'granite4:3b' => ['label' => 'Granite 4 3B', 'note' => 'slower, text only', 'vision' => false],
    'gemma3:4b' => ['label' => 'Gemma 3 4B', 'note' => 'slow', 'vision' => true],
];

/** Most attempts per request, so a bad day at the providers can't stall a reply. */
const LLM_MAX_ATTEMPTS = 5;

/** Seconds a provider is skipped after it rate-limits, rejects the key or errors. */
const LLM_COOLDOWN_SECONDS = 90;

/**
 * Default models for each mode. Every list can be replaced per provider in
 * providers.ini with fast_models / auto_models / smart_models. Models the
 * provider no longer lists are skipped automatically.
 */
function llm_default_models(): array
{
    return [
        'groq' => [
            'fast' => ['llama-3.1-8b-instant', 'openai/gpt-oss-20b'],
            'auto' => ['llama-3.3-70b-versatile', 'openai/gpt-oss-120b'],
            'smart' => ['openai/gpt-oss-120b', 'moonshotai/kimi-k2-instruct', 'llama-3.3-70b-versatile'],
            'vision' => ['meta-llama/llama-4-scout-17b-16e-instruct', 'meta-llama/llama-4-maverick-17b-128e-instruct'],
        ],
        'cerebras' => [
            'fast' => ['llama3.1-8b'],
            'auto' => ['llama-3.3-70b', 'gpt-oss-120b'],
            'smart' => ['gpt-oss-120b', 'qwen-3-235b-a22b-instruct-2507', 'llama-3.3-70b'],
        ],
        'openrouter' => [
            'fast' => ['meta-llama/llama-3.3-70b-instruct:free', 'mistralai/mistral-small-3.2-24b-instruct:free'],
            'auto' => ['meta-llama/llama-3.3-70b-instruct:free', 'deepseek/deepseek-chat-v3-0324:free'],
            'smart' => ['deepseek/deepseek-chat-v3-0324:free', 'qwen/qwen3-235b-a22b:free', 'meta-llama/llama-3.3-70b-instruct:free'],
            'vision' => ['meta-llama/llama-4-maverick:free', 'qwen/qwen2.5-vl-72b-instruct:free', 'google/gemma-3-27b-it:free', 'mistralai/mistral-small-3.2-24b-instruct:free'],
        ],
        'huggingface' => [
            'fast' => ['meta-llama/Llama-3.1-8B-Instruct'],
            'auto' => ['meta-llama/Llama-3.3-70B-Instruct'],
            'smart' => ['deepseek-ai/DeepSeek-V3-0324', 'meta-llama/Llama-3.3-70B-Instruct'],
        ],
        'ollama' => [
            'fast' => ['qwen3.5:0.8b'],
            'auto' => ['qwen3.5:4b'],
            'smart' => ['qwen3.5:4b'],
            'vision' => ['qwen3.5:0.8b'], // This local model can read images.
        ],
    ];
}

/** Friendly names shown under each reply. Unknown IDs fall back to the ID. */
function llm_model_label(string $model): string
{
    $labels = [
        'llama-3.1-8b-instant' => 'Llama 3.1 8B',
        'llama3.1-8b' => 'Llama 3.1 8B',
        'llama-3.3-70b-versatile' => 'Llama 3.3 70B',
        'llama-3.3-70b' => 'Llama 3.3 70B',
        'openai/gpt-oss-20b' => 'GPT-OSS 20B',
        'openai/gpt-oss-120b' => 'GPT-OSS 120B',
        'gpt-oss-120b' => 'GPT-OSS 120B',
        'moonshotai/kimi-k2-instruct' => 'Kimi K2',
        'qwen-3-235b-a22b-instruct-2507' => 'Qwen 3 235B',
        'meta-llama/llama-4-scout-17b-16e-instruct' => 'Llama 4 Scout',
        'meta-llama/llama-4-maverick-17b-128e-instruct' => 'Llama 4 Maverick',
    ];

    if (isset($labels[$model])) {
        return $labels[$model];
    }

    if (isset(LLM_LOCAL_MODELS[$model])) {
        return LLM_LOCAL_MODELS[$model]['label'];
    }

    $name = preg_replace('/:free$/', '', basename($model));
    return (string)$name;
}

function llm_provider_config(): array
{
    static $config = null;

    if ($config === null) {
        $appConfig = require dirname(__DIR__, 2) . '/config.php';
        $config = synapse_ai_load_provider_config(is_array($appConfig) ? $appConfig : []);
    }

    return $config;
}

/* ---------- Local models that can be picked by name ---------- */

/** The approved local models that are installed: [id => ['label', 'note', 'vision']]. */
function llm_local_models(): array
{
    static $models = null;

    if ($models !== null) {
        return $models;
    }

    $ollama = llm_provider_config()['providers']['ollama'] ?? null;
    if (!$ollama || !$ollama['enabled']) {
        return $models = [];
    }

    $ch = curl_init($ollama['base_url'] . '/api/tags');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 1,
        CURLOPT_TIMEOUT => 2,
    ]);
    $body = curl_exec($ch);
    $data = is_string($body) ? json_decode($body, true) : null;
    $installed = array_column(is_array($data['models'] ?? null) ? $data['models'] : [], 'name');

    return $models = array_diff_key(
        array_intersect_key(LLM_LOCAL_MODELS, array_flip($installed)),
        array_flip($ollama['disabled_models'] ?? [])
    );
}

/** The model ID in a 'local:<id>' choice, or null if it isn't one we offer. */
function llm_local_choice(string $mode): ?string
{
    if (!str_starts_with($mode, 'local:')) {
        return null;
    }

    $model = substr($mode, 6);
    return isset(llm_local_models()[$model]) ? $model : null;
}

/* ---------- Provider health: skip providers that just failed ---------- */

function llm_state_path(string $name): string
{
    $dir = sys_get_temp_dir() . '/synapse-ai';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir . '/' . $name . '.json';
}

function llm_read_state(string $name): array
{
    $raw = @file_get_contents(llm_state_path($name));
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

function llm_write_state(string $name, array $data): void
{
    @file_put_contents(llm_state_path($name), json_encode($data), LOCK_EX);
}

function llm_cooling_down(string $provider): bool
{
    $state = llm_read_state('health');
    return (int)($state[$provider] ?? 0) > time();
}

function llm_cool_down(string $provider, int $seconds = LLM_COOLDOWN_SECONDS): void
{
    $state = llm_read_state('health');
    $state[$provider] = time() + $seconds;
    llm_write_state('health', $state);
}

/**
 * The model IDs a provider currently offers, cached for a day. Returns null
 * when the list can't be fetched, in which case every candidate is tried.
 */
function llm_available_models(array $provider): ?array
{
    static $failed = [];

    $id = $provider['id'];
    if (isset($failed[$id])) {
        return null;
    }

    $cache = llm_read_state('models');

    if (isset($cache[$id]['at'], $cache[$id]['models']) && $cache[$id]['at'] > time() - 86400) {
        return $cache[$id]['models'];
    }

    $ch = curl_init($provider['base_url'] . '/models');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $provider['api_key'], 'Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($decoded['data'] ?? null)) {
        $failed[$id] = true; // Don't ask again during this request.
        return null;
    }

    $models = [];
    foreach ($decoded['data'] as $model) {
        if (is_array($model) && isset($model['id'])) {
            $models[] = (string)$model['id'];
        }
    }

    $cache[$id] = ['at' => time(), 'models' => $models];
    llm_write_state('models', $cache);

    return $models;
}

/**
 * Every (provider, model) pair to try for a mode, best first: the mode's own
 * models on each provider, then the other modes' models as a fallback, then
 * the local model.
 */
function llm_candidates(string $mode): array
{
    $config = llm_provider_config();
    $defaults = llm_default_models();

    // Someone picked a local model by name: use that one and nothing else.
    $picked = llm_local_choice($mode);
    if ($picked !== null) {
        return [['provider' => $config['providers']['ollama'], 'model' => $picked, 'tier' => 'local']];
    }

    $freeOnly = (bool)$config['general']['free_only'];

    $providers = array_filter(
        $config['providers'],
        static fn (array $p): bool => $p['kind'] === 'chat'
            && $p['enabled']
            && $p['id'] !== 'ollama'
            && isset($defaults[$p['id']])
    );
    uasort($providers, static fn (array $a, array $b): int => $a['priority'] <=> $b['priority']);

    // Image requests may only go to models that can see images.
    $tiers = $mode === 'vision' ? ['vision'] : array_values(array_unique([$mode, 'auto', 'smart', 'fast']));
    $candidates = [];
    $seen = [];

    foreach ($tiers as $tier) {
        foreach ($providers as $provider) {
            if (llm_cooling_down($provider['id'])) {
                continue;
            }

            $models = ($provider[$tier . '_models'] ?? []) ?: ($defaults[$provider['id']][$tier] ?? []);
            $available = null;

            foreach ($models as $model) {
                $key = $provider['id'] . '|' . $model;
                if (isset($seen[$key]) || in_array($model, $provider['disabled_models'], true)) {
                    continue;
                }

                // OpenRouter only bills ':free' models nothing; honour free_only.
                if ($freeOnly && $provider['id'] === 'openrouter' && !str_ends_with($model, ':free')) {
                    continue;
                }

                $available ??= llm_available_models($provider) ?? false;
                if (is_array($available) && $available !== [] && !in_array($model, $available, true)) {
                    continue;
                }

                $seen[$key] = true;
                $candidates[] = ['provider' => $provider, 'model' => $model, 'tier' => $tier];
            }
        }
    }

    $ollama = $config['providers']['ollama'] ?? null;
    $useOllama = $ollama && $ollama['enabled']
        && ($candidates === [] || $config['general']['fallback_to_ollama']);

    if ($useOllama) {
        $model = $ollama[$mode . '_models'][0] ?? $defaults['ollama'][$mode][0] ?? $defaults['ollama']['auto'][0];
        $candidates[] = ['provider' => $ollama, 'model' => $model, 'tier' => 'local'];
    }

    return $candidates;
}

/**
 * Generate a reply.
 *
 * @param array $messages  Chat messages: [['role' => 'system'|'user'|'assistant', 'content' => string], ...]
 * @param array $options   mode (auto|fast|smart|local:<id>), max_tokens, temperature, stream (bool)
 * @param callable|null $onDelta  Receives each piece of text as it arrives (streaming only).
 *
 * @return array{text: string, error: ?string, aborted: bool, provider: ?string,
 *               provider_label: ?string, model: ?string, model_label: ?string,
 *               stats: array, attempts: array}
 */
function llm_generate(array $messages, array $options = [], ?callable $onDelta = null): array
{
    $mode = (string)($options['mode'] ?? 'auto');
    $picked = llm_local_choice($mode);
    $mode = $picked !== null || in_array($mode, LLM_MODES, true) ? $mode : 'auto';
    // A picked model that can read images keeps the job; otherwise one that can takes over.
    if (llm_has_images($messages) && !($picked !== null && LLM_LOCAL_MODELS[$picked]['vision'])) {
        $mode = 'vision';
    }
    $config = llm_provider_config();
    $attempts = [];
    $last = null;
    $skip = [];

    foreach (llm_candidates($mode) as $candidate) {
        $provider = $candidate['provider'];

        if (isset($skip[$provider['id']])) {
            continue;
        }
        if (count($attempts) >= LLM_MAX_ATTEMPTS) {
            break;
        }
        $startedAt = microtime(true);

        $result = $provider['id'] === 'ollama'
            ? llm_call_ollama($provider, $candidate['model'], $messages, $options, $onDelta, $config)
            : llm_call_openai_compatible($provider, $candidate['model'], $messages, $options, $onDelta, $config);

        $result['provider'] = $provider['id'];
        $result['provider_label'] = $provider['label'];
        $result['model'] = $candidate['model'];
        $result['model_label'] = llm_model_label($candidate['model']);
        $result['stats']['total_ms'] = (int)round((microtime(true) - $startedAt) * 1000);

        $attempts[] = [
            'provider' => $provider['id'],
            'model' => $candidate['model'],
            'status' => $result['status'] ?? 0,
            'error' => $result['error'],
        ];
        $result['attempts'] = $attempts;
        $last = $result;

        // Done, stopped by the user, or already showing text: no retry.
        if ($result['error'] === null || $result['aborted'] || $result['text'] !== '') {
            return $result;
        }

        error_log(sprintf(
            'Synapse router: %s/%s failed (HTTP %d): %s',
            $provider['id'],
            $candidate['model'],
            (int)($result['status'] ?? 0),
            synapse_ai_redact_secrets((string)$result['detail'], $config)
        ));

        // Rate limits, auth problems and outages affect every model of a provider.
        $status = (int)($result['status'] ?? 0);
        if ($provider['id'] !== 'ollama' && ($status === 0 || $status === 401 || $status === 403 || $status === 429 || $status >= 500)) {
            llm_cool_down($provider['id'], $status === 401 || $status === 403 ? 600 : LLM_COOLDOWN_SECONDS);
            $skip[$provider['id']] = true;
        }
    }

    return $last ?? [
        'text' => '',
        'error' => 'No AI model is available right now. Please try again shortly.',
        'aborted' => false,
        'provider' => null,
        'provider_label' => null,
        'model' => null,
        'model_label' => null,
        'stats' => [],
        'attempts' => $attempts,
    ];
}

/** True when any message carries an image part. */
function llm_has_images(array $messages): bool
{
    foreach ($messages as $message) {
        if (is_array($message['content'] ?? null)) {
            foreach ($message['content'] as $part) {
                if (($part['type'] ?? '') === 'image_url') {
                    return true;
                }
            }
        }
    }

    return false;
}

/**
 * Hides <think>…</think> reasoning that some open models put at the start of
 * their answer, so only the answer itself is shown and saved.
 */
final class LlmThinkFilter
{
    private string $pending = '';
    private bool $decided = false;
    private bool $inThink = false;

    public function push(string $text): string
    {
        if ($this->decided && !$this->inThink) {
            return $text;
        }

        $this->pending .= $text;

        if (!$this->decided) {
            $trimmed = ltrim($this->pending);
            if (strlen($trimmed) < 7 && str_starts_with('<think>', $trimmed)) {
                return ''; // Not enough text yet to tell.
            }
            $this->decided = true;
            $this->inThink = str_starts_with($trimmed, '<think>');
            if (!$this->inThink) {
                $out = $this->pending;
                $this->pending = '';
                return $out;
            }
        }

        $end = strpos($this->pending, '</think>');
        if ($end === false) {
            return '';
        }

        $out = ltrim(substr($this->pending, $end + 8));
        $this->pending = '';
        $this->inThink = false;
        return $out;
    }

    /** Text held back at the end (an unfinished check), unless it was reasoning. */
    public function flush(): string
    {
        $out = $this->inThink ? '' : $this->pending;
        $this->pending = '';
        return $out;
    }
}

/**
 * Run a cURL request whose response arrives line by line. $onLine gets each
 * line; returning false from it stops the request.
 */
function llm_curl_lines(string $url, array $headers, string $body, int $timeout, callable $onLine, bool $stream, int $stallSeconds = 25): array
{
    $buffer = '';
    $raw = '';
    $aborted = false;

    $ch = curl_init($url);
    $options = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT => max(30, $timeout),
        // Give up on a connection that stalls, so the next provider can answer.
        CURLOPT_LOW_SPEED_LIMIT => 1,
        CURLOPT_LOW_SPEED_TIME => $stallSeconds,
        CURLOPT_FOLLOWLOCATION => false,
    ];

    if ($stream) {
        // While waiting for a slow model, send the browser a blank line every few
        // seconds. The browser ignores it, but writing it is how PHP learns that the
        // user pressed Stop or left, so the model can be stopped straight away.
        $lastPing = microtime(true);
        $options[CURLOPT_NOPROGRESS] = false;
        $options[CURLOPT_XFERINFOFUNCTION] = static function () use (&$lastPing, &$aborted): int {
            if (microtime(true) - $lastPing < 3) {
                return 0;
            }
            $lastPing = microtime(true);
            echo "\n";
            flush();
            if (connection_aborted()) {
                $aborted = true;
                return 1; // Non-zero stops the transfer.
            }
            return 0;
        };
    }

    $options[CURLOPT_WRITEFUNCTION] = static function ($ch, string $chunk) use (&$buffer, &$raw, &$aborted, $onLine, $stream): int {
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($stream && connection_aborted()) {
            $aborted = true;
            return 0;
        }

        // Error bodies and non-streamed replies are collected whole.
        if (!$stream || $status >= 300) {
            if (strlen($raw) < 2_000_000) {
                $raw .= $chunk;
            }
            return strlen($chunk);
        }

        $buffer .= $chunk;
        while (($newline = strpos($buffer, "\n")) !== false) {
            $line = rtrim(substr($buffer, 0, $newline), "\r");
            $buffer = substr($buffer, $newline + 1);
            if ($onLine($line) === false) {
                return 0;
            }
        }

        return strlen($chunk);
    };

    curl_setopt_array($ch, $options);
    $ok = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($stream && trim($buffer) !== '' && $status < 300) {
        $onLine(rtrim($buffer, "\r"));
    }

    return [
        'ok' => $ok !== false,
        'status' => $status,
        'curl_error' => $error,
        'raw' => $raw,
        'aborted' => $aborted || ($stream && connection_aborted()),
    ];
}

function llm_failure(int $status, string $message, string $detail, string $text = ''): array
{
    return [
        'text' => $text,
        'error' => $message,
        'detail' => $detail,
        'status' => $status,
        'aborted' => false,
        'stats' => [],
    ];
}

function llm_call_openai_compatible(
    array $provider,
    string $model,
    array $messages,
    array $options,
    ?callable $onDelta,
    array $config
): array {
    $stream = $onDelta !== null;
    $payload = [
        'model' => $model,
        'messages' => $messages,
        'stream' => $stream,
        'max_tokens' => (int)($options['max_tokens'] ?? 4096),
        'temperature' => (float)($options['temperature'] ?? 0.7),
    ];

    $headers = [
        'Content-Type: application/json',
        'Accept: ' . ($stream ? 'text/event-stream' : 'application/json'),
        'Authorization: Bearer ' . $provider['api_key'],
    ];

    if ($provider['id'] === 'openrouter') {
        // OpenRouter asks apps to identify themselves; no user data is sent here.
        $headers[] = 'HTTP-Referer: https://trysynapse.co.uk';
        $headers[] = 'X-Title: Synapse AI';
    }

    $text = '';
    $usage = [];
    $filter = new LlmThinkFilter();
    $streamError = null;

    $emit = static function (string $piece) use (&$text, $onDelta): void {
        if ($text === '') {
            $piece = ltrim($piece);
        }
        if ($piece !== '') {
            $text .= $piece;
            $onDelta($piece);
        }
    };

    $result = llm_curl_lines(
        $provider['base_url'] . '/chat/completions',
        $headers,
        (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        (int)$config['general']['request_timeout'] + 60,
        static function (string $line) use (&$usage, &$streamError, $filter, $emit): bool {
            if (!str_starts_with($line, 'data:')) {
                return true; // Comments (": keep-alive") and blank lines.
            }

            $data = trim(substr($line, 5));
            if ($data === '[DONE]') {
                return true;
            }

            $event = json_decode($data, true);
            if (!is_array($event)) {
                return true;
            }

            if (isset($event['error'])) {
                $streamError = is_array($event['error'])
                    ? (string)($event['error']['message'] ?? 'Provider error')
                    : (string)$event['error'];
                return false;
            }

            $usage = $event['usage'] ?? $event['x_groq']['usage'] ?? $usage;
            $piece = $event['choices'][0]['delta']['content'] ?? '';

            if (is_string($piece) && $piece !== '') {
                $emit($filter->push($piece));
            }

            return true;
        },
        $stream
    );

    if ($result['aborted']) {
        return ['text' => $text, 'error' => 'The reply was stopped.', 'detail' => '', 'status' => 200, 'aborted' => true, 'stats' => []];
    }

    if (!$result['ok'] && $streamError === null) {
        return llm_failure(0, 'Could not reach ' . $provider['label'] . '.', $result['curl_error'], $text);
    }

    if ($result['status'] < 200 || $result['status'] >= 300) {
        return llm_failure($result['status'], $provider['label'] . ' returned an error.', substr($result['raw'], 0, 500));
    }

    if ($streamError !== null) {
        return llm_failure(502, $provider['label'] . ' stopped with an error.', $streamError, $text);
    }

    if ($stream) {
        $emit($filter->flush());
    } else {
        $decoded = json_decode($result['raw'], true);
        $content = $decoded['choices'][0]['message']['content'] ?? '';
        $text = trim((string)preg_replace('/^\s*<think>.*?<\/think>/s', '', is_string($content) ? $content : ''));
        $usage = $decoded['usage'] ?? [];
    }

    if (trim($text) === '') {
        return llm_failure(502, $provider['label'] . ' returned an empty reply.', 'empty content');
    }

    return [
        'text' => trim($text),
        'error' => null,
        'detail' => '',
        'status' => $result['status'],
        'aborted' => false,
        'stats' => [
            'prompt_tokens' => (int)($usage['prompt_tokens'] ?? 0),
            'generated_tokens' => (int)($usage['completion_tokens'] ?? 0),
        ],
    ];
}

/** The local model. It is small and slow, so it gets a shorter history and reply. */
function llm_call_ollama(
    array $provider,
    string $model,
    array $messages,
    array $options,
    ?callable $onDelta,
    array $config
): array {
    $stream = $onDelta !== null;

    // Keep the system messages and only the latest turns.
    $system = array_values(array_filter($messages, static fn ($m) => $m['role'] === 'system'));
    $turns = array_values(array_filter($messages, static fn ($m) => $m['role'] !== 'system'));
    $messages = array_merge($system, array_slice($turns, -8));

    // Ollama takes images as a separate base64 list, not as content parts.
    // Its context is small, so very long text (attached documents) is shortened.
    $messages = array_map(static function (array $message): array {
        $images = [];
        if (is_array($message['content'])) {
            $text = '';
            foreach ($message['content'] as $part) {
                if (($part['type'] ?? '') === 'text') {
                    $text .= $part['text'];
                } elseif (($part['type'] ?? '') === 'image_url') {
                    $images[] = preg_replace('/^data:[^,]+,/', '', (string)$part['image_url']['url']);
                }
            }
            $message['content'] = $text;
        }
        if ($message['role'] !== 'system' && mb_strlen($message['content']) > 8000) {
            $message['content'] = mb_substr($message['content'], 0, 8000) . "\n[Shortened: the rest was too long for this model.]";
        }
        if ($images !== []) {
            $message['images'] = $images;
        }
        return $message;
    }, $messages);

    $payload = [
        'model' => $model,
        'messages' => $messages,
        'think' => false,
        'stream' => $stream,
        'keep_alive' => '10m',
        'options' => [
            'num_thread' => 2,
            'num_predict' => min(1024, (int)($options['max_tokens'] ?? 1024)),
            'temperature' => (float)($options['temperature'] ?? 0.6),
        ],
    ];

    $text = '';
    $final = [];

    $result = llm_curl_lines(
        $provider['base_url'] . '/api/chat',
        ['Content-Type: application/json', 'Accept: application/json'],
        (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        max(240, (int)$config['general']['request_timeout']),
        static function (string $line) use (&$text, &$final, $onDelta): bool {
            $event = json_decode(trim($line), true);
            if (!is_array($event)) {
                return true;
            }

            $piece = (string)($event['message']['content'] ?? '');
            if ($text === '') {
                $piece = ltrim($piece);
            }
            if ($piece !== '') {
                $text .= $piece;
                $onDelta($piece);
            }

            if (!empty($event['done'])) {
                $final = $event;
            }
            return true;
        },
        $stream,
        // Local models run on the CPU: reading an image or a
        // long conversation can take a minute or more before the first word.
        180
    );

    if ($result['aborted']) {
        return ['text' => $text, 'error' => 'The reply was stopped.', 'detail' => '', 'status' => 200, 'aborted' => true, 'stats' => []];
    }

    if (!$result['ok']) {
        return llm_failure(0, 'Could not reach the local Synapse model. Please try again.', $result['curl_error'], $text);
    }

    if ($result['status'] < 200 || $result['status'] >= 300) {
        return llm_failure($result['status'], 'The local Synapse model returned an error (HTTP ' . $result['status'] . ').', substr($result['raw'], 0, 500));
    }

    if (!$stream) {
        $final = json_decode($result['raw'], true) ?: [];
        $text = (string)($final['message']['content'] ?? '');
    }

    if (trim($text) === '') {
        return llm_failure(502, 'The local Synapse model returned an empty response.', 'empty content');
    }

    return [
        'text' => trim($text),
        'error' => null,
        'detail' => '',
        'status' => $result['status'],
        'aborted' => false,
        'stats' => [
            'load_ms' => round(($final['load_duration'] ?? 0) / 1000000, 2),
            'prompt_eval_ms' => round(($final['prompt_eval_duration'] ?? 0) / 1000000, 2),
            'generation_ms' => round(($final['eval_duration'] ?? 0) / 1000000, 2),
            'prompt_tokens' => (int)($final['prompt_eval_count'] ?? 0),
            'generated_tokens' => (int)($final['eval_count'] ?? 0),
            'tokens_per_second' => !empty($final['eval_duration'])
                ? round(($final['eval_count'] ?? 0) / ($final['eval_duration'] / 1000000000), 2)
                : 0,
        ],
    ];
}

/**
 * A short title for a new conversation, written by a fast cloud model.
 * Returns null when no cloud model is available (the local model is too slow
 * to spend on this) or the answer isn't usable.
 */
function llm_conversation_title(string $userMessage, string $reply): ?string
{
    if (!llm_has_cloud()) {
        return null;
    }

    $result = llm_generate([
        [
            'role' => 'system',
            'content' => 'Write a title of 2 to 6 words for this conversation. Use the language of the conversation. '
                . 'Reply with the title only: no quotes, no full stop, no emoji.',
        ],
        [
            'role' => 'user',
            'content' => "User: " . mb_substr($userMessage, 0, 1500) . "\n\nAssistant: " . mb_substr($reply, 0, 1500),
        ],
    ], ['mode' => 'fast', 'max_tokens' => 24, 'temperature' => 0.3]);

    if ($result['error'] !== null || $result['provider'] === 'ollama') {
        return null;
    }

    $title = trim(preg_replace('/\s+/', ' ', strip_tags($result['text'])) ?? '');
    $title = trim($title, " \t\"'“”‘’.*#");

    return ($title !== '' && mb_strlen($title) <= 80) ? $title : null;
}

/** Whether any cloud model is available right now (not just the local one). */
function llm_has_cloud(): bool
{
    static $hasCloud = null;

    if ($hasCloud === null) {
        $hasCloud = false;
        foreach (llm_candidates('fast') as $candidate) {
            if ($candidate['provider']['id'] !== 'ollama') {
                $hasCloud = true;
                break;
            }
        }
    }

    return $hasCloud;
}

/**
 * A web search query for the latest user message, using earlier turns for
 * context ("what about tomorrow?" -> "Edinburgh weather forecast tomorrow").
 * Returns null when the message can be searched as it is, or no fast cloud
 * model is available.
 *
 * @param array $history rows with role and content, oldest first
 */
function llm_search_query(array $history): ?string
{
    $turns = array_values(array_filter($history, static fn ($t) => in_array($t['role'] ?? '', ['user', 'assistant'], true)));
    $userTurns = array_filter($turns, static fn ($t) => $t['role'] === 'user');

    if (count($userTurns) < 2 || !llm_has_cloud()) {
        return null;
    }

    $transcript = '';
    foreach (array_slice($turns, -6) as $turn) {
        $transcript .= ($turn['role'] === 'user' ? 'User: ' : 'Assistant: ')
            . mb_substr(trim((string)$turn['content']), 0, 600) . "\n\n";
    }

    $result = llm_generate([
        [
            'role' => 'system',
            'content' => 'Write the best web search query, at most 12 words, for finding what is needed to answer '
                . 'the user\'s latest message. Use the conversation for names, places and dates it refers to. '
                . 'Reply with the query only.',
        ],
        ['role' => 'user', 'content' => trim($transcript)],
    ], ['mode' => 'fast', 'max_tokens' => 40, 'temperature' => 0.2]);

    if ($result['error'] !== null || $result['provider'] === 'ollama') {
        return null;
    }

    $query = trim(preg_replace('/\s+/', ' ', strip_tags($result['text'])) ?? '', " \t\"'“”");
    return ($query !== '' && mb_strlen($query) <= 200) ? $query : null;
}
