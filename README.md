# Synapse AI — AION LABS integration

This version replaces the n8n webhook backend with the AION LABS OpenAI-compatible Chat Completions API. The existing frontend, authentication, MySQL conversations, conversation ownership and message history are retained.

## Requirements
- PHP 8.1+ with cURL and mbstring enabled
- HTTPS
- Existing Synapse AI MySQL database and `/etc/synapse-ai/database.ini`
- An active AION LABS API key

## Server configuration
Set these environment variables in the PHP-FPM pool or another protected server-side environment:

- `SYNAPSE_AION_API_KEY` — required; keep secret
- `SYNAPSE_AION_MODEL` — optional; defaults to `aion-labs/aion-3.5-mini`
- `SYNAPSE_AION_BASE_URL` — optional; defaults to `https://api.aionlabs.ai/v1`
- `SYNAPSE_TIMEOUT` — optional; defaults to `120`
- `SYNAPSE_SYSTEM_PROMPT` — optional system instruction for Synapse AI

Never put the API key in JavaScript, HTML, `config.php`, Git, or a publicly accessible file. Do not paste it into ChatGPT.

## Model selection
The default is `aion-labs/aion-3.5-mini` to limit token costs. To use the full model, set:

```sh
SYNAPSE_AION_MODEL=aion-labs/aion-3.5
```

The model catalogue and pricing can change. Check https://www.aionlabs.ai/docs/models/ before selecting a model. The documented rates at the time this integration was prepared are:

| Model | Input / 1M tokens | Output / 1M tokens |
|---|---:|---:|
| Aion 3.5 Mini | $0.70 | $1.40 |
| Aion 3.5 | $3.00 | $6.00 |

The documented Free tier has 15 requests/minute and 20,000 tokens/minute and 20,000 tokens/day. Its API keys require payment-card verification to activate (the documentation says the card is verified and not charged). Confirm the account's billing/credit status in the AION dashboard; do not assume model usage is free just because the account is on the Free tier.

## API behaviour
- PHP sends `POST /v1/chat/completions` with `model` and role-based `messages`.
- The API key is sent as `Authorization: Bearer ...` from the server only.
- The latest 24 messages are sent as context; all messages remain stored in MySQL.
- The browser-facing response remains `{ ok, reply, conversation_id }`, so the existing chat UI does not need to change.
- Replies stream by default. The frontend sends `stream: true` and `api/chat.php` answers with newline-delimited JSON (`application/x-ndjson`): one `start` event, a `delta` event for each piece of text, then `done` (the full reply and timing stats) or `error`. Requests without `stream` still get the single JSON response.
- `action` can be `send` (default), `regenerate` (answer the latest user message again, replacing the reply) or `edit` (replace the latest user message, then answer it).
- If the browser stops a reply, generation stops and whatever text had arrived is saved.
- Streaming turns off PHP output buffering and Apache gzip for that response and sends `X-Accel-Buffering: no` for nginx.

## Deployment safety
Deploy to `test.trysynapse.co.uk` only after backing up the current test directory and database. Configure the API key in the server environment, run `php -l` on the changed PHP files, then test a new conversation, follow-up turn, existing conversation, reset, missing key, invalid key and rate-limit response. Do not deploy to `chat.trysynapse.co.uk` until test approval.
