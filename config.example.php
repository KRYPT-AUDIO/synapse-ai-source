<?php
declare(strict_types=1);

/*
 * Synapse AI configuration template.
 * Copy this file to config.php and configure for your environment.
 */

return [
    'provider' => 'ollama',
    'model' => 'qwen3.5:0.8b',
    'api_base_url' => 'http://127.0.0.1:11434/api/chat',
    'timeout' => 120,
    'max_history_messages' => 20,
    'max_message_length' => 4000,
    'system_prompt' => 'You are Synapse AI, a helpful and concise assistant.'
];
