/*
 * Synapse AI — Android app integration.
 *
 * Runs only inside the Android app, which exposes `window.SynapseAndroid` (see
 * android/app/src/main/java/.../MainActivity.kt). In a normal browser it does nothing.
 * It works through the page's existing DOM, so app.js needs no changes:
 *
 *  - adds voice typing and "text from a photo" buttons to the composer,
 *  - adds Copy / Share buttons under replies,
 *  - tells the app when a message is sent and when its reply arrives (haptics,
 *    background notifications),
 *  - handles text shared from other apps, launcher shortcuts and the keyboard.
 *
 * The app talks back through `synapse-native` events on window.
 */
(() => {
  'use strict';

  const native = window.SynapseAndroid;
  if (!native) return;

  const $ = selector => document.querySelector(selector);
  const prompt = $('#prompt');
  const messages = $('#messages');
  const controls = $('.composer-controls');
  const sendButton = $('#sendButton');
  const toastElement = $('#toast');
  if (!prompt || !messages || !controls || !sendButton) return;

  let capabilities = {};
  try {
    capabilities = JSON.parse(native.capabilities());
  } catch (error) {
    capabilities = {};
  }

  document.body.classList.add('native-app');

  const ICONS = {
    mic: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3a3 3 0 0 1 3 3v5a3 3 0 0 1-6 0V6a3 3 0 0 1 3-3Z"/><path d="M6 11a6 6 0 0 0 12 0M12 17v4M9 21h6"/></svg>',
    scan: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8V5a1 1 0 0 1 1-1h3M16 4h3a1 1 0 0 1 1 1v3M20 16v3a1 1 0 0 1-1 1h-3M8 20H5a1 1 0 0 1-1-1v-3M8 9h8M8 12h8M8 15h5"/></svg>',
    copy: '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"/></svg>',
    share: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 15V3m-4 4 4-4 4 4"/><path d="M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7"/></svg>'
  };

  let toastTimer = null;
  function toast(text) {
    if (!toastElement) return;
    toastElement.textContent = text;
    toastElement.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toastElement.classList.remove('show'), 3200);
  }

  /** Sets the composer text and lets app.js update its counter and send button. */
  function setPrompt(text) {
    prompt.value = text.slice(0, Number(prompt.maxLength) > 0 ? prompt.maxLength : undefined);
    prompt.dispatchEvent(new Event('input', { bubbles: true }));
  }

  function appendToPrompt(text, separator) {
    const base = prompt.value.replace(/\s+$/, '');
    setPrompt(base ? base + separator + text : text);
    prompt.focus();
    prompt.setSelectionRange(prompt.value.length, prompt.value.length);
  }

  function goToChat() {
    const chat = $('.nav-item[data-page="chat"]');
    if (chat && !chat.classList.contains('active')) chat.click();
  }

  function toolButton(name, label, icon) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = `composer-tool composer-tool-${name}`;
    button.setAttribute('aria-label', label);
    button.title = label;
    button.innerHTML = icon;
    controls.insertBefore(button, sendButton);
    return button;
  }

  // ---- Voice typing -----------------------------------------------------------------

  const micButton = capabilities.voice === false
    ? null
    : toolButton('voice', 'Voice typing', ICONS.mic);
  const placeholder = prompt.placeholder;
  let voiceBase = '';
  let listening = false;

  function setListening(on) {
    listening = on;
    if (!micButton) return;
    micButton.classList.toggle('active', on);
    micButton.setAttribute('aria-pressed', String(on));
    micButton.setAttribute('aria-label', on ? 'Stop voice typing' : 'Voice typing');
    prompt.placeholder = on ? 'Listening…' : placeholder;
  }

  function startVoice() {
    if (listening) return;
    goToChat();
    voiceBase = prompt.value.replace(/\s+$/, '');
    setListening(true);
    native.startVoice();
  }

  if (micButton) {
    micButton.addEventListener('click', () => {
      if (listening) native.stopVoice();
      else startVoice();
    });
  }

  function onVoice(detail) {
    switch (detail.state) {
      case 'listening':
        setListening(true);
        break;
      case 'partial':
      case 'final':
        setPrompt(voiceBase ? `${voiceBase} ${detail.text}` : detail.text);
        break;
      case 'error':
        if (detail.message) toast(detail.message);
        break;
      case 'end':
        setListening(false);
        prompt.focus();
        break;
    }
  }

  // ---- Text from a photo ------------------------------------------------------------

  const scanButton = toolButton('scan', 'Add text from a photo', ICONS.scan);
  scanButton.addEventListener('click', () => native.scanText());

  function onScan(detail) {
    if (detail.state === 'working') {
      toast('Reading text from your photo…');
    } else if (detail.state === 'done') {
      goToChat();
      appendToPrompt(detail.text, '\n\n');
      toast('Text added from your photo. Check it before sending.');
    } else if (detail.state === 'error') {
      toast(detail.message || 'Could not read that photo.');
    }
  }

  // ---- Copy / Share under replies -----------------------------------------------------

  function replyText(article) {
    const content = article.querySelector('.message-content');
    return content ? content.innerText.trim() : '';
  }

  function addReplyActions(article) {
    if (article.querySelector('.message-actions')) return;
    const body = article.querySelector('.message-body');
    if (!body) return;

    const row = document.createElement('div');
    row.className = 'message-actions';
    row.innerHTML =
      `<button type="button" data-action="copy">${ICONS.copy}<span>Copy</span></button>` +
      `<button type="button" data-action="share">${ICONS.share}<span>Share</span></button>`;
    row.addEventListener('click', event => {
      const button = event.target.closest('button[data-action]');
      if (!button) return;
      const text = replyText(article);
      if (!text) return;
      if (button.dataset.action === 'copy') native.copy(text);
      else native.share(text);
    });
    body.appendChild(row);
  }

  // ---- Sent / reply detection (drives haptics and notifications) ---------------------

  const waiting = new WeakSet();

  function inspect(article) {
    if (!(article instanceof HTMLElement) || !article.classList.contains('message')) return;
    if (!article.classList.contains('assistant')) return;

    if (article.classList.contains('pending')) {
      // app.js adds a pending assistant message only when a message is sent.
      if (!waiting.has(article)) {
        waiting.add(article);
        native.messageSent();
      }
      return;
    }

    if (waiting.has(article)) {
      waiting.delete(article);
      native.replyReceived(replyText(article));
    }
    addReplyActions(article);
  }

  new MutationObserver(records => {
    records.forEach(record => {
      if (record.type === 'childList') record.addedNodes.forEach(inspect);
      else inspect(record.target);
    });
  }).observe(messages, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });

  messages.querySelectorAll('.message.assistant').forEach(inspect);

  // ---- Events from the app ------------------------------------------------------------

  window.addEventListener('synapse-native', event => {
    const detail = event.detail || {};
    switch (detail.type) {
      case 'voice':
        onVoice(detail);
        break;
      case 'scan':
        onScan(detail);
        break;
      case 'keyboard':
        document.body.classList.toggle('native-keyboard-open', Boolean(detail.open));
        break;
      case 'shared-text':
        goToChat();
        appendToPrompt(detail.text || '', '\n\n');
        toast('Added to your message.');
        break;
      case 'shortcut':
        if (detail.action === 'new-chat') {
          const newChat = $('#clearChat');
          if (newChat) newChat.click();
          goToChat();
          prompt.focus();
        } else if (detail.action === 'voice' && micButton) {
          startVoice();
        } else if (detail.action === 'scan') {
          goToChat();
          native.scanText();
        }
        break;
    }
  });
})();
