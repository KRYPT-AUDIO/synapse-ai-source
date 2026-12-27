<?php
declare(strict_types=1);

require __DIR__ . '/api/lib/llm.php';
$localModels = llm_local_models();
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
  <meta name="theme-color" content="#0d0d0d" media="(prefers-color-scheme: dark)">
  <meta name="description" content="Synapse AI — your intelligent creative companion.">
  <meta property="og:title" content="Synapse AI">
  <meta property="og:description" content="A sharper kind of assistant.">
  <meta property="og:type" content="website">
  <title>Synapse AI</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap">
  <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="assets/css/app.css?v=<?= (int) filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
<div class="app-shell">
  <aside class="rail">
    <a class="brand-mark" href="./" aria-label="Synapse AI home"><span class="brand-glyph">S</span></a>

    <nav class="app-navigation" aria-label="Main navigation">
      <button class="nav-item active" data-page="chat" aria-current="page">
        <svg viewBox="0 0 24 24"><path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H5l1.8-3.6A7.5 7.5 0 1 1 20 11.5Z"/><path d="M8 11h8M8 14h5"/></svg>
        <span>Chat</span>
      </button>
      <button class="nav-item" data-page="explore">
        <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2.2 4.8-4.8 2.2 2.2-4.8 4.8-2.2Z"/></svg>
        <span>Explore</span>
      </button>
      <button class="nav-item" data-page="library">
        <svg viewBox="0 0 24 24"><path d="M5 4.5A2.5 2.5 0 0 1 7.5 2H20v17H7.5A2.5 2.5 0 0 0 5 21.5v-17Z"/><path d="M5 5v16.5M9 6h7M9 10h7"/></svg>
        <span>Library</span>
      </button>
      <button class="nav-item" data-page="settings">
        <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.6a8 8 0 0 1-1.7 1l-.3 1.8h-2.8l-.3-1.8a8 8 0 0 1-1.7-1l-1.7.6-1.4-2.4 1.4-1.1a7 7 0 0 1 0-2l-1.4-1.1 1.4-2.4 1.7.6a8 8 0 0 1 1.7-1l.3-1.8h2.8l.3 1.8a8 8 0 0 1 1.7 1l1.7-.6 1.4 2.4-1.4 1.1a7 7 0 0 1 0 2Z"/></svg>
        <span>Settings</span>
      </button>
    </nav>

    <div class="rail-spacer"></div>
  </aside>

  <main class="main-panel">
    <header class="topbar">
      <div class="top-brand">
        <span class="mini-glyph">S</span>
        <span>Synapse <b>AI</b></span>
        <span class="version">BETA</span>
      </div>

      <div class="top-actions">
        <span class="connection"><i></i> Connected interface</span>
        <button class="account-label" id="accountLabel">Guest account</button>
        <button class="icon-button" id="shareButton" title="Share or export" aria-label="Share or export this conversation">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 15V3m0 0-4 4m4-4 4 4"/><path d="M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7"/></svg>
        </button>
        <button class="icon-button" id="clearChat" title="New chat" aria-label="New chat">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-6"/><path d="M17.5 3.5a2.1 2.1 0 0 1 3 3L12 15l-4 1 1-4 8.5-8.5Z"/></svg>
        </button>
      </div>
    </header>

    <section class="page-view chat-page active" id="chatPage" data-page-view="chat">
      <section class="chat-area" id="chatArea" aria-live="polite">
      <div class="welcome" id="welcome">
        <div class="orb-wrap">
          <div class="orb"><span>S</span></div>
          <div class="orb-ring ring-one"></div>
          <div class="orb-ring ring-two"></div>
        </div>
        <div class="eyebrow">SYNAPSE LABS · INTELLIGENCE SYSTEM</div>
        <h1>What's on your<br><span>mind today?</span></h1>
        <p class="welcome-copy">A little curiosity can turn into something extraordinary.</p>
        <div class="suggestions">
          <button class="suggestion" data-prompt="Help me plan and build a new project.">
            <span class="suggestion-icon">✳</span>
            <span><b>Build something</b><small>Turn an idea into a plan</small></span>
            <span class="suggestion-arrow">↗</span>
          </button>
          <button class="suggestion" data-prompt="Research this topic and give me a clear, useful breakdown.">
            <span class="suggestion-icon">⌕</span>
            <span><b>Explore an idea</b><small>Research and understand</small></span>
            <span class="suggestion-arrow">↗</span>
          </button>
          <button class="suggestion" data-prompt="Help me write or improve something.">
            <span class="suggestion-icon">✎</span>
            <span><b>Create something</b><small>Writing, music and concepts</small></span>
            <span class="suggestion-arrow">↗</span>
          </button>
        </div>
      </div>
      <div class="messages" id="messages"></div>
    </section>

    <footer class="composer-wrap">
      <div class="composer" id="composer">
        <div class="attachment-tray" id="attachmentTray" hidden></div>
        <textarea id="prompt" rows="1" maxlength="12000" placeholder="Message Synapse..." aria-label="Message Synapse AI"></textarea>
        <div class="composer-bottom">
          <div class="composer-tools">
          <button type="button" class="voice-button" id="attachButton" aria-label="Attach files" title="Attach images, PDFs or text files">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m21 11-8.5 8.5a5.5 5.5 0 0 1-7.8-7.8L13.2 3.2a3.7 3.7 0 0 1 5.2 5.2l-8.5 8.5a1.8 1.8 0 0 1-2.6-2.6L15 6.6"/></svg>
          </button>
          <button type="button" class="voice-button" id="webSearchButton" aria-pressed="false" aria-label="Search the web" title="Search the web">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/></svg>
          </button>
          <input type="file" id="fileInput" multiple hidden
            accept="image/png,image/jpeg,image/webp,image/gif,application/pdf,.txt,.md,.markdown,.csv,.tsv,.json,.xml,.html,.htm,.css,.js,.mjs,.ts,.tsx,.jsx,.py,.php,.java,.kt,.c,.h,.cpp,.hpp,.cs,.go,.rs,.rb,.swift,.sh,.bash,.sql,.yaml,.yml,.toml,.ini,.log,.r,.lua,.pl,.scala,.vue,.svelte">
          <label class="mode-picker" title="Choose how Synapse answers">
            <span class="sparkle" aria-hidden="true">✧</span>
            <span class="visually-hidden">Model</span>
            <select id="modelMode">
              <option value="auto">Auto</option>
              <option value="fast">Fast</option>
              <option value="smart">Smart</option>
<?php if ($localModels !== []): ?>
              <optgroup label="Models on this server">
<?php foreach ($localModels as $id => $model): ?>
                <option value="local:<?= htmlspecialchars($id, ENT_QUOTES) ?>" data-name="<?= htmlspecialchars($model['label'], ENT_QUOTES) ?>"><?= htmlspecialchars($model['label'] . ' (' . $model['note'] . ')') ?></option>
<?php endforeach; ?>
              </optgroup>
<?php endif; ?>
            </select>
          </label>
          </div>
          <div class="composer-controls">
            <span class="char-count" id="charCount">0 / 12000</span>
            <button type="button" class="voice-button" id="voiceButton" aria-label="Speak your message" title="Speak your message" hidden>
              <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg>
            </button>
            <button class="send-button" id="sendButton" aria-label="Send message" disabled>
              <svg viewBox="0 0 24 24"><path d="M12 19V5m-7 7 7-7 7 7"/></svg>
            </button>
          </div>
        </div>
      </div>
      <div class="footer-note usage-note" id="usageNote" hidden></div>
      <div class="footer-note" id="mistakesNote">Synapse AI can make mistakes. Check important information.</div>
      </footer>
    </section>

    <section class="page-view content-page" id="explorePage" data-page-view="explore" hidden>
      <div class="page-heading">
        <div class="eyebrow">SYNAPSE AI · DISCOVER</div>
        <h1>Explore</h1>
        <p>Find a starting point. See where your ideas take you.</p>
      </div>

      <div class="explore-grid">
        <button class="explore-item" data-explore-prompt="Help me develop a new idea into a practical project plan.">
          <span class="explore-symbol">✳</span>
          <b>Ideas & planning</b>
          <small>Turn a rough idea into something real.</small>
          <span class="explore-action">Start exploring ↗</span>
        </button>
        <button class="explore-item" data-explore-prompt="Help me research a topic thoroughly. Explain the key ideas, evidence and things I should know.">
          <span class="explore-symbol">⌕</span>
          <b>Research & learning</b>
          <small>Understand topics and explore new knowledge.</small>
          <span class="explore-action">Start researching ↗</span>
        </button>
        <button class="explore-item" data-explore-prompt="Help me build a software project. Let's work through the architecture and implementation step by step.">
          <span class="explore-symbol">⌘</span>
          <b>Coding & building</b>
          <small>Develop software, solve problems and debug.</small>
          <span class="explore-action">Start building ↗</span>
        </button>
        <button class="explore-item" data-explore-prompt="Let's create something original. Help me brainstorm creative concepts and develop the strongest one.">
          <span class="explore-symbol">✧</span>
          <b>Creative studio</b>
          <small>Writing, music, concepts and creative work.</small>
          <span class="explore-action">Start creating ↗</span>
        </button>
      </div>
    </section>

    <section class="page-view content-page" id="libraryPage" data-page-view="library" hidden>
      <div class="page-heading">
        <div class="eyebrow">YOUR SYNAPSE SPACE</div>
        <h1>Library</h1>
        <p>Your conversations, ready whenever you need them.</p>
        <button class="page-primary-button" id="libraryNewChat">＋ New conversation</button>
      </div>
      <div class="library-section">
        <label class="library-search">
          <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
          <span class="visually-hidden">Search conversations</span>
          <input type="search" id="librarySearch" placeholder="Search your conversations" autocomplete="off" maxlength="100">
        </label>
        <div class="library-section-heading">
          <h2 id="libraryHeading">Recent conversations</h2>
          <span id="libraryCount">0 conversations</span>
        </div>
        <div id="libraryItems">
          <div class="history-empty">Loading conversations...</div>
        </div>
      </div>
    </section>

    <section class="page-view content-page" id="settingsPage" data-page-view="settings" hidden>
      <div class="page-heading">
        <div class="eyebrow">MAKE IT YOURS</div>
        <h1>Settings</h1>
        <p>Personalise how Synapse looks and responds.</p>
      </div>

      <div class="settings-layout">
        <section class="settings-section" id="planSection">
          <div class="settings-section-heading">
            <span class="settings-section-icon">◇</span>
            <div>
              <h2>Plan &amp; usage</h2>
              <p>What your plan includes and how much is left.</p>
            </div>
          </div>
          <div class="settings-card">
            <div class="settings-control-row">
              <div class="settings-control-copy">
                <b id="planName">Your plan</b>
                <small id="planSummary">Loading…</small>
              </div>
            </div>
            <div class="usage-meter">
              <div class="usage-meter-row"><span>Messages</span><span id="messagesLeft">–</span></div>
              <div class="usage-bar"><i id="messagesBar"></i></div>
              <small id="messagesReset"></small>
            </div>
            <div class="usage-meter" id="smartMeter" hidden>
              <div class="usage-meter-row"><span>Smart messages today</span><span id="smartLeft">–</span></div>
              <div class="usage-bar"><i id="smartBar"></i></div>
              <small id="smartReset"></small>
            </div>
          </div>
          <div class="plan-list" id="planList"></div>
        </section>

        <section class="settings-section">
          <div class="settings-section-heading">
            <span class="settings-section-icon">◐</span>
            <div>
              <h2>Appearance</h2>
              <p>Choose the look that feels right for you.</p>
            </div>
          </div>
          <div class="settings-card">
            <div class="settings-control-row">
              <div class="settings-control-copy">
                <b>Colour theme</b>
                <small>Switch between dark and light appearance.</small>
              </div>
              <select class="settings-select" id="themeSelect" aria-label="Colour theme">
                <option value="light">Light</option>
                <option value="dark">Dark</option>
              </select>
            </div>
          </div>
        </section>

        <section class="settings-section">
          <div class="settings-section-heading">
            <span class="settings-section-icon">✧</span>
            <div>
              <h2>Personalisation</h2>
              <p>Shape the way Synapse communicates with you.</p>
            </div>
          </div>
          <div class="settings-card">
            <div class="settings-control-row">
              <div class="settings-control-copy">
                <b>Response length</b>
                <small>Choose how much detail you usually want.</small>
              </div>
              <select class="settings-select" id="responseLength">
                <option value="concise">Concise</option>
                <option value="balanced">Balanced</option>
                <option value="detailed">Detailed</option>
              </select>
            </div>
            <div class="settings-control-row">
              <div class="settings-control-copy">
                <b>Conversation tone</b>
                <small>Set the default tone for responses.</small>
              </div>
              <select class="settings-select" id="responseTone">
                <option value="natural">Natural</option>
                <option value="friendly">Friendly</option>
                <option value="professional">Professional</option>
              </select>
            </div>
            <div class="settings-textarea-row">
              <label for="customInstructions">Custom instructions</label>
              <small>Tell Synapse what you'd like it to know or how you'd like it to respond.</small>
              <textarea id="customInstructions" maxlength="1000" rows="4"
                placeholder="For example: Use UK English, keep answers practical, and explain technical terms clearly."></textarea>
              <div class="settings-character-count"><span id="instructionCount">0</span>/1000</div>
            </div>
          </div>
        </section>

        <section class="settings-section">
          <div class="settings-section-heading">
            <span class="settings-section-icon">◎</span>
            <div>
              <h2>Memory</h2>
              <p>Control whether saved information is used in conversations.</p>
            </div>
          </div>
          <div class="settings-card">
            <div class="settings-control-row">
              <div class="settings-control-copy">
                <b>Use saved memories</b>
                <small>When enabled, relevant saved memories can help personalise replies. Turning this off does not delete them.</small>
              </div>
              <label class="settings-switch">
                <input type="checkbox" id="memoryEnabled" checked>
                <span class="settings-switch-track"></span>
              </label>
            </div>
          </div>
        </section>

        <section class="settings-section">
          <div class="settings-section-heading">
            <span class="settings-section-icon">◷</span>
            <div>
              <h2>Your account</h2>
              <p>Manage your account and conversation history.</p>
            </div>
          </div>
          <div class="settings-card">
            <div class="settings-control-row">
              <div class="settings-control-copy">
                <b>Account and synchronisation</b>
                <small>Sign in to sync your preferences and conversations.</small>
              </div>
              <button class="settings-action" id="settingsAccountButton" type="button">Manage account</button>
            </div>
            <div class="settings-control-row">
              <div class="settings-control-copy">
                <b>Conversation history</b>
                <small>Browse and reopen previous conversations.</small>
              </div>
              <button class="settings-action" id="historyToggle" type="button">View history</button>
            </div>
          </div>
        </section>

        <section class="settings-section">
          <div class="settings-section-heading">
            <span class="settings-section-icon">⌘</span>
            <div>
              <h2>About Synapse</h2>
              <p>Information about the AI currently powering your assistant.</p>
            </div>
          </div>
          <div class="settings-card">
            <div class="settings-control-row">
              <div class="settings-control-copy">
                <b>Active model</b>
                <small>Change it with the picker beside the message box.</small>
              </div>
              <span class="settings-value" id="activeModel">Auto</span>
            </div>
            <div class="settings-control-row">
              <div class="settings-control-copy">
                <b>AI provider</b>
                <small>Self-hosted inference through Ollama.</small>
              </div>
              <span class="settings-value">Ollama</span>
            </div>
          </div>
        </section>

        <div class="settings-footer">
          <span id="settingsSaveStatus" role="status">Settings are stored on this device.</span>
          <button class="settings-action settings-reset" id="resetSettings" type="button">Reset preferences</button>
        </div>
      </div>
    </section>
  </main>

  <aside class="history-panel" id="historyPanel" aria-hidden="true">
    <div class="history-head">
      <b>Your conversations</b>
      <button class="icon-button" id="closeHistory" aria-label="Close history">×</button>
    </div>
    <p id="historyDescription">Your conversations are saved to this device.</p>
    <div id="historyItems"><div class="history-empty">Loading conversations...</div></div>
  </aside>
</div>

<div class="modal-backdrop" id="accountModal" hidden>
  <section class="account-modal" role="dialog" aria-modal="true" aria-labelledby="accountTitle">
    <button class="modal-close" id="closeAccount" aria-label="Close">×</button>
    <div class="modal-mark">S</div>
    <div class="eyebrow">SYNAPSE LABS · ACCOUNT</div>
    <h2 id="accountTitle">Your Synapse account</h2>
    <p class="modal-description" id="accountDescription">Create an account to sync your conversations across devices.</p>

    <div id="accountForms">
      <div class="auth-tabs">
        <button type="button" class="auth-tab active" data-auth-mode="login">Sign in</button>
        <button type="button" class="auth-tab" data-auth-mode="register">Create account</button>
      </div>

      <form id="authForm">
        <label for="authName" id="nameLabel" hidden>Display name</label>
        <input id="authName" name="display_name" type="text" maxlength="100" placeholder="Your name" autocomplete="name" hidden>

        <label for="authEmail">Email address</label>
        <input id="authEmail" name="email" type="email" placeholder="you@example.com" autocomplete="email" required>

        <label for="authPassword">Password</label>
        <input id="authPassword" name="password" type="password" placeholder="At least 10 characters" minlength="10" autocomplete="current-password" required>

        <button class="auth-submit" id="authSubmit" type="submit">Sign in</button>
        <p class="auth-error" id="authError" role="alert"></p>
      </form>
    </div>

    <div id="accountDetails" hidden>
      <div class="account-profile">
        <div class="account-profile-avatar" id="profileAvatar">S</div>
        <div><b id="profileName"></b><small id="profileEmail"></small></div>
      </div>
      <p class="account-sync-note">Your conversations are saved to your Synapse account and can be accessed on other devices.</p>
      <button class="auth-submit logout-button" id="logoutButton" type="button">Sign out</button>
    </div>

    <p class="guest-note" id="guestNote">You can continue using Synapse as a guest. Your conversations will remain linked to this browser.</p>
  </section>
</div>

<div class="modal-backdrop" id="shareModal" hidden>
  <section class="account-modal share-modal" role="dialog" aria-modal="true" aria-labelledby="shareTitle">
    <button class="modal-close" id="closeShare" aria-label="Close">×</button>
    <div class="eyebrow">SHARE &amp; EXPORT</div>
    <h2 id="shareTitle">Share this conversation</h2>

    <div class="share-block">
      <h3>Public link</h3>
      <p class="modal-description" id="shareStatus">Anyone with the link can read this conversation as it is now. Messages you send later stay private unless you update the link.</p>
      <div class="share-link" id="shareLinkRow" hidden>
        <input type="text" id="shareUrl" readonly aria-label="Share link">
        <button type="button" class="pill-button" id="copyShareUrl">Copy</button>
      </div>
      <div class="share-actions">
        <button type="button" class="pill-button primary" id="createShare">Create link</button>
        <button type="button" class="pill-button" id="stopShare" hidden>Stop sharing</button>
      </div>
    </div>

    <div class="share-block">
      <h3>Export</h3>
      <div class="share-actions">
        <button type="button" class="pill-button" id="exportMarkdown">Download Markdown</button>
        <button type="button" class="pill-button" id="exportPdf">Save as PDF</button>
      </div>
    </div>
  </section>
</div>

<div class="toast" id="toast" role="status"></div>

<script src="assets/js/markdown.js?v=<?= (int) filemtime(__DIR__ . '/assets/js/markdown.js') ?>" defer></script>
<script src="assets/js/app.js?v=<?= (int) filemtime(__DIR__ . '/assets/js/app.js') ?>" defer></script>

<script>
(() => {
    let previousVersion = null;
    let refreshing = false;

    async function checkForChanges() {
        if (refreshing) return;

        try {
            const response = await fetch(
                '/dev-watch.php?t=' + Date.now(),
                { cache: 'no-store', credentials: 'same-origin' }
            );

            if (!response.ok) return;

            const data = await response.json();
            if (!data.version) return;

            if (previousVersion === null) {
                previousVersion = data.version;
                return;
            }

            if (data.version !== previousVersion) {
                refreshing = true;

                const url = new URL(window.location.href);
                url.searchParams.set('__dev_reload', data.version);

                window.location.replace(url.toString());
            }
        } catch (error) {
            // Keep checking if the watcher is temporarily unavailable.
        }
    }

    checkForChanges();
    setInterval(checkForChanges, 2000);
})();
</script>

</body>
</html>
