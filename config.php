<?php
declare(strict_types=1);

/*
 * Synapse AI - Local Ollama configuration.
 * Test environment only.
 */
return [
    'provider' => 'ollama',
    'model' => 'qwen3.5:0.8b',
    'api_base_url' => 'http://127.0.0.1:11434',
    'timeout' => 120,
    'max_history_messages' => 24,
    'max_message_length' => 12000,
    'system_prompt' => getenv('SYNAPSE_SYSTEM_PROMPT') ?: '',
];
