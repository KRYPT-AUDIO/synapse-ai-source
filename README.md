# Synapse AI

An AI chat website. Replies come from cloud models (OpenRouter, Groq, Cerebras, Hugging Face) when they are configured, and from a small local Ollama model on this server when none is available.

## Requirements
- PHP 8.1+ with cURL and mbstring enabled
- HTTPS
- MySQL database, configured in `/etc/synapse-ai/database.ini`
- Ollama running on `127.0.0.1:11434` with `qwen3.5:0.8b` (the local fallback)

## Models and providers
`api/lib/llm.php` picks the model. It reads `/etc/synapse-ai/provider-config/providers.ini` (outside the web root) through `api/providers/config.php`.

- Providers are tried in the order set by `priority` in `[routing]`. A provider that rate-limits, rejects its key, times out or errors before any text arrives is skipped for that reply and rested for 90 seconds (10 minutes for a rejected key). The local model is the last resort.
- Each section such as `[provider_groq]` needs `enabled = true` and the key as `api_key = ...`. Leave `key_env` for the *name* of an environment variable only. Never put a key there.
- `free_only = true` keeps OpenRouter on `:free` models.
- The chat composer has a picker with three modes. **Auto** uses a strong general model (Llama 3.3 70B class). **Fast** uses a small quick model. **Smart** uses the largest available (GPT-OSS 120B, Qwen 3 235B, DeepSeek V3). Default model lists are in `llm_default_models()`. Override them per provider with `fast_models`, `auto_models` or `smart_models`, as comma-separated IDs. A model the provider no longer lists is skipped automatically.
- After the first reply, a fast cloud model writes a short conversation title. This is skipped when only the local model is available.
- Each reply shows the model that answered. Its performance panel names the provider.

Example section:

```ini
[provider_groq]
enabled = true
api_key = gsk_your_key_here
; optional
smart_models = openai/gpt-oss-120b, llama-3.3-70b-versatile
```

## API behaviour
- The latest 24 messages are sent to cloud models (8 to the local model). All messages stay stored in MySQL.
- API keys are sent only from the server, as `Authorization: Bearer ...`.
- The request may include `mode`: `auto` (default), `fast` or `smart`. The `done` event names the `model` and `provider` that answered. A `title` event may follow it with a new conversation title.
- The browser-facing response remains `{ ok, reply, conversation_id }`, so the existing chat UI does not need to change.
- Replies stream by default. The frontend sends `stream: true` and `api/chat.php` answers with newline-delimited JSON (`application/x-ndjson`): one `start` event, a `delta` event for each piece of text, then `done` (the full reply and timing stats) or `error`. Requests without `stream` still get the single JSON response.
- `action` can be `send` (default), `regenerate` (answer the latest user message again, replacing the reply) or `edit` (replace the latest user message, then answer it).
- If the browser stops a reply, generation stops and whatever text had arrived is saved.
- Streaming turns off PHP output buffering and Apache gzip for that response and sends `X-Accel-Buffering: no` for nginx.

## Deployment safety
Deploy to `test.trysynapse.co.uk` only after backing up the current test directory and database. Configure the API key in the server environment, run `php -l` on the changed PHP files, then test a new conversation, follow-up turn, existing conversation, reset, missing key, invalid key and rate-limit response. Do not deploy to `chat.trysynapse.co.uk` until test approval.
