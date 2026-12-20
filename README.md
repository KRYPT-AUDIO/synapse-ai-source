Synapse AI — Technical Documentation

Overview

Synapse AI is an AI-powered conversational platform developed by Synapse Labs UK Ltd.

The application provides an interactive chat interface with persistent conversation management, user authentication, message history and server-side AI processing.

The existing application architecture supports multiple AI providers through a centralised provider configuration, allowing backend model integrations to be managed independently of the frontend.

The platform retains its existing authentication system, MySQL database, conversation ownership, message history and streaming chat functionality.

System Requirements

* PHP 8.5+ (PHP 8.1+ compatibility where supported by the codebase).
* MySQL or MariaDB.
* PHP cURL extension.
* PHP mbstring extension.
* Apache or nginx web server.
* HTTPS enabled.
* Existing Synapse AI database configuration.
* Valid credentials for any enabled AI providers.

Server Configuration

Synapse AI uses protected server-side configuration for database connectivity, AI provider credentials and application settings.

Provider configuration should remain outside the publicly accessible web directory.

The existing provider configuration is maintained separately from the application source code.

Configuration requirements:

* API credentials must remain server-side.
* Provider credentials must never be exposed to browser-side JavaScript or HTML.
* Sensitive configuration files must be excluded from Git.
* Production and testing environments should maintain separate configurations.
* Changes to provider settings should not require unnecessary frontend modifications.

AI Provider Architecture

Synapse AI uses a centralised provider architecture to manage communication with supported AI services.

The architecture is designed to support:

* Multiple AI providers.
* Provider-specific API configuration.
* Model selection.
* Secure API authentication.
* Configurable request timeouts.
* Context-aware conversations.
* Consistent response handling.
* Provider-specific error handling.

Provider integrations should remain modular, allowing individual providers to be enabled, disabled, configured or replaced without rebuilding the entire application.

Conversation Management

Synapse AI maintains persistent conversation records using its existing MySQL database.

Core functionality includes:

* Creating new conversations.
* Retrieving existing conversations.
* Maintaining conversation ownership.
* Persisting user and assistant messages.
* Loading previous conversation history.
* Continuing existing conversations.
* Resetting conversations.
* Regenerating assistant responses.
* Editing previously submitted user messages.

Conversation data must remain associated with the authenticated user to prevent unauthorised access.

Message Processing

Messages are processed server-side before being forwarded to the configured AI provider.

The application maintains role-based conversation context, allowing the AI to reference previous messages when generating responses.

The frontend and backend communicate using the application’s existing response format.

Where streaming is enabled, responses are delivered incrementally rather than waiting for the entire generation to finish.

Streaming Protocol

The streaming implementation uses newline-delimited JSON (NDJSON).

Supported events include:

* start — initialises the response.
* delta — delivers incremental response content.
* done — signals completion and returns final response information.
* error — communicates generation or processing failures.

Non-streaming requests continue to support standard JSON responses.

Message Actions

The chat system supports the following actions:

* send — submits a new message.
* regenerate — generates a replacement response to the latest user message.
* edit — replaces the latest user message and generates a new response.

If a generation is interrupted by the browser, the application should preserve any response content already received, where supported by the existing implementation.

Security Requirements

Security must be maintained across all application components.

* Enforce authenticated access to conversation endpoints.
* Verify conversation ownership before retrieving or modifying messages.
* Protect API credentials and database credentials.
* Validate and sanitise incoming requests.
* Use secure database queries.
* Avoid exposing internal errors, credentials or sensitive configuration.
* Maintain HTTPS across all environments.
* Keep sensitive files outside the public webroot.
* Ensure configuration files and generated data are excluded from source control.

Deployment and Testing

All application changes must be tested in the staging environment before production deployment.

Staging environment: test.trysynapse.co.uk

Production environment: chat.trysynapse.co.uk

Deployment Procedure

1. Back up the existing staging application directory.
2. Back up the staging database.
3. Apply the required application changes.
4. Verify PHP syntax using php -l.
5. Check file ownership and permissions.
6. Verify provider configuration.
7. Test authentication and conversation access.
8. Test new conversations and existing conversation history.
9. Test message submission and streaming.
10. Test regeneration and message editing.
11. Test interrupted generations.
12. Test provider errors, missing credentials and rate limits.
13. Review application and server logs.

Production Deployment

Production deployment must only proceed after staging verification and approval.

Do not deploy unverified changes directly to chat.trysynapse.co.uk.

Maintain a recoverable backup before every production release.

Development Principles

All future Synapse AI development should follow these principles:

* Preserve existing application functionality unless a change is explicitly required.
* Keep backend integrations modular and maintainable.
* Avoid unnecessary external dependencies.
* Keep frontend and backend responsibilities clearly separated.
* Maintain compatibility with the existing database structure.
* Prioritise security, reliability and performance.
* Avoid duplicating existing functionality.
* Keep documentation aligned with the actual deployed codebase.

Project ownership: Synapse Labs UK Ltd
Application: Synapse AI
Staging: test.trysynapse.co.uk
Production: chat.trysynapse.co.uk
Model Routing and Provider Setup

Replies are chosen by api/lib/llm.php, which reads /etc/synapse-ai/provider-config/providers.ini through api/providers/config.php.

* Providers are tried in the order given by priority in the [routing] section. A provider that rate-limits, rejects its key, times out or fails before any text arrives is skipped, and the next one answers. The local Ollama model is the last resort.
* Each provider section, for example [provider_groq], needs enabled = true and its key as api_key = .... The key_env setting holds only the name of an environment variable, never a key.
* free_only = true keeps OpenRouter on its :free models.
* The composer offers Auto, Fast and Smart. Default models for each are in llm_default_models(). They can be overridden per provider with fast_models, auto_models or smart_models (comma-separated model IDs).
* After the first reply, a fast cloud model writes a short conversation title.

File Attachments

Images, PDFs and text or code files can be attached to messages (paperclip, drag and drop, or paste).

* Files are stored outside the web root in /var/lib/synapse-ai/uploads (owned by www-data, mode 0750) and listed in the attachments table. They are only served to the owner of their conversation, through api/uploads.php.
* Images are re-encoded on upload, which removes metadata such as location, and scaled to at most 2048 px. PDF text is extracted with pdftotext (package poppler-utils), up to 100 pages.
* Limits: images 10 MB, PDFs 20 MB, text files 2 MB, 6 files per message, 10 unsent uploads per person. Unsent uploads are deleted after a day.
* Messages with images are answered by models that can read images (Llama 4 on Groq, free vision models on OpenRouter, or the local model). Document text is included in the conversation, up to about 120,000 characters.
* Shared links list file names but never expose the files.

Web Search

Web search uses a private SearXNG instance on the same server. No search API key is needed, and searches are not shared with a search company.

* SearXNG is installed in /usr/local/searxng (its own searxng user and Python virtual environment), configured in /etc/searxng/settings.yml, and runs as the systemd service searxng, listening only on 127.0.0.1:8888. Manage it with: sudo systemctl status|restart searxng. Update it with: sudo -u searxng git -C /usr/local/searxng/searxng-src pull, then reinstall into the venv and restart.
* A search runs when the user presses the globe button for a message, or automatically when the message is clearly about something current (news, weather, prices, "latest", "today", recent years).
* With a cloud model available, a fast model first rewrites follow-up questions into a proper search query, and the top 3 result pages are read (public internet addresses only; private and internal addresses are refused). With only the local model, result snippets are used.
* Results go to the model as numbered sources it is told to cite as [1], [2]; page text is treated as untrusted. Sources are saved in the message_sources table, shown under the reply (and on share links), and citations become links.

Admin Page

admin.php (with api/admin.php) is for the accounts listed in /etc/synapse-ai/provider-config/providers.ini under [admin], e.g. user_ids = "4". Everyone else sees a "for administrators" message, and the API refuses them.

* Overview: users, messages today and this week, active users and guests, shared links, files, a 14-day chart and the models used.
* Users: search, activity, and a plan picker that gives a user a plan by hand (stored as a "manual" row in user_subscriptions; choosing Free ends it).
* Providers: whether Ollama and SearXNG are running, each AI provider's key/enabled/resting status and use, and a Test button that checks a key live.
* Plans: edit each plan's description, messages per window, window length and Smart messages per day. Changes apply immediately.

Email Verification and Password Reset

* New accounts get an email with a link to confirm their address (valid 24 hours). Signed-in users can resend it from their account panel. The confirmation status is only shown once real sending is set up.
* "Forgot your password?" on the sign-in screen emails a reset link (valid 1 hour). The reply is the same whether or not the account exists. Opening the link shows a form; the link is used up only when the new password is saved.
* Links carry a random 256-bit token; only its SHA-256 hash is stored (auth_tokens). Each works once. At most 3 emails per account and 10 per IP address per hour. Links always use app_url from mail.ini, never the request's host.
* Email settings: /etc/synapse-ai/mail.ini (root:www-data, 0640). mode = log writes emails to /var/lib/synapse-ai/mail.log instead of sending (the current setting). For real sending set mode = smtp and fill in host, port, encryption, username and password from an email provider (e.g. Brevo, Resend, or Gmail with an app password), and from_email. The admin page's Providers tab shows whether email is sending.
