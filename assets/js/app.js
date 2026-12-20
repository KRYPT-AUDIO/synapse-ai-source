(() => {
  'use strict';

  const $ = selector => document.querySelector(selector);

  // iPhone/iPad Safari zooms in when a text box is tapped if its text looks smaller
  // than 16px (for example with Safari's Page Zoom below 100%), and doesn't zoom back
  // out. maximum-scale stops that auto-zoom; on iOS people can still pinch to zoom.
  // Other systems are left alone, because there it would block pinch-zoom.
  const isAppleTouch = /iPad|iPhone|iPod/.test(navigator.userAgent) ||
    (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  const viewportMeta = document.querySelector('meta[name="viewport"]');
  if (isAppleTouch && viewportMeta && !/maximum-scale/.test(viewportMeta.content)) {
    viewportMeta.content += ', maximum-scale=1';
  }

  const prompt = $('#prompt');
  const messages = $('#messages');
  const welcome = $('#welcome');
  const sendButton = $('#sendButton');
  const charCount = $('#charCount');
  const toast = $('#toast');

  let busy = false;
  let turns = [];
  let currentConversationId = null;
  let conversations = [];
  let currentUser = null;
  let deviceToken = localStorage.getItem('synapse_device_token') || '';
  let authMode = 'login';
  let database = null;

  const esc = value => String(value).replace(/[&<>"']/g, character => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;'
  })[character]);

  function showToast(text) {
    toast.textContent = text;
    toast.classList.add('show');
    setTimeout(() => toast.classList.remove('show'), 3200);
  }

  // Markdown rendering lives in markdown.js, shared with the public share page.
  const renderMarkdown = window.SynapseMarkdown.render;

  function renderPlain(text) {
    return esc(text).replace(/\n/g, '<br>');
  }

  async function copyText(text) {
    try {
      await navigator.clipboard.writeText(text);
      return true;
    } catch {
      // Clipboard API needs a secure context; fall back to a hidden textarea.
      const area = document.createElement('textarea');
      area.value = text;
      area.setAttribute('readonly', '');
      area.style.position = 'fixed';
      area.style.opacity = '0';
      document.body.appendChild(area);
      area.select();
      const copied = document.execCommand('copy');
      area.remove();
      return copied;
    }
  }

  function apiHeaders() {
    const headers = {
      'Content-Type': 'application/json',
      'Accept': 'application/json'
    };

    if (deviceToken) headers['X-Device-Token'] = deviceToken;
    return headers;
  }

  async function api(url, payload = {}) {
    const response = await fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: apiHeaders(),
      body: JSON.stringify(payload)
    });

    const data = await response.json().catch(() => ({}));

    if (!response.ok || data.ok === false || data.error) {
      throw new Error(data.error || `Request failed (${response.status})`);
    }

    return data;
  }

  const defaultSettings = {
    theme: 'light',
    response_length: 'balanced',
    response_tone: 'natural',
    custom_instructions: '',
    memory_enabled: true
  };

  let settings = { ...defaultSettings };

  // Auto, Fast or Smart: remembered on this device.
  const modeSelect = $('#modelMode');
  const savedMode = localStorage.getItem('synapse_model_mode');
  if (modeSelect && ['auto', 'fast', 'smart'].includes(savedMode)) modeSelect.value = savedMode;
  modeSelect?.addEventListener('change', () => {
    localStorage.setItem('synapse_model_mode', modeSelect.value);
  });

  function modelMode() {
    return modeSelect ? modeSelect.value : 'auto';
  }

  function applyTheme(theme, persist = true) {
    const light = theme === 'light';
    document.body.classList.toggle('light', light);

    if (persist) {
      localStorage.setItem('synapse_theme', light ? 'light' : 'dark');
    }
  }

  function renderSettings() {
    $('#themeSelect').value = settings.theme;
    $('#responseLength').value = settings.response_length;
    $('#responseTone').value = settings.response_tone;
    $('#customInstructions').value = settings.custom_instructions;
    $('#memoryEnabled').checked = settings.memory_enabled;
    $('#instructionCount').textContent = String(settings.custom_instructions.length);
    applyTheme(settings.theme);
  }

  async function loadSettings() {
    try {
      if (currentUser) {
        const data = await api('api/settings.php', { action: 'get' });
        settings = { ...defaultSettings, ...(data.preferences || {}) };
        localStorage.setItem('synapse_preferences', JSON.stringify(settings));
      } else {
        const stored = JSON.parse(localStorage.getItem('synapse_preferences') || '{}');
        const validStored = stored && typeof stored === 'object' ? stored : {};
        settings = { ...defaultSettings, ...validStored };

        // Use the legacy theme value only when no theme exists in saved preferences.
        if (validStored.theme !== 'light' && validStored.theme !== 'dark') {
          const localTheme = localStorage.getItem('synapse_theme');
          if (localTheme === 'light' || localTheme === 'dark') {
            settings.theme = localTheme;
          }
        }
      }

      renderSettings();
      $('#settingsSaveStatus').textContent = currentUser
        ? 'Your settings are synced to your account.'
        : 'Your settings are stored on this device.';
    } catch (error) {
      console.warn('Could not load settings:', error);
      renderSettings();
      $('#settingsSaveStatus').textContent = 'Using settings stored on this device.';
    }
  }

  async function saveSettings(showConfirmation = false) {
    settings = {
      theme: $('#themeSelect').value,
      response_length: $('#responseLength').value,
      response_tone: $('#responseTone').value,
      custom_instructions: $('#customInstructions').value.slice(0, 1000),
      memory_enabled: $('#memoryEnabled').checked
    };

    applyTheme(settings.theme);
    $('#instructionCount').textContent = String(settings.custom_instructions.length);
    localStorage.setItem('synapse_preferences', JSON.stringify(settings));

    const status = $('#settingsSaveStatus');
    status.textContent = currentUser ? 'Saving to your account…' : 'Saved on this device.';

    if (currentUser) {
      try {
        const data = await api('api/settings.php', {
          action: 'save',
          preferences: settings
        });
        settings = { ...defaultSettings, ...(data.preferences || settings) };
        localStorage.setItem('synapse_preferences', JSON.stringify(settings));
        status.textContent = 'All settings synced to your account.';
      } catch (error) {
        status.textContent = 'Could not sync. Your settings remain saved on this device.';
        console.error('Settings sync failed:', error);
      }
    } else if (showConfirmation) {
      status.textContent = 'Settings saved on this device.';
    }
  }

  function openDatabase() {
    return new Promise((resolve, reject) => {
      if (!('indexedDB' in window)) {
        resolve(null);
        return;
      }

      const request = indexedDB.open('synapse-ai-local', 1);

      request.onupgradeneeded = () => {
        const db = request.result;

        if (!db.objectStoreNames.contains('conversations')) {
          db.createObjectStore('conversations', { keyPath: 'id' });
        }
      };

      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
  }

  function cacheConversation(conversation) {
    if (!database || !conversation || !conversation.id) return;

    try {
      const transaction = database.transaction('conversations', 'readwrite');
      transaction.objectStore('conversations').put({
        ...conversation,
        cached_at: new Date().toISOString()
      });
    } catch (error) {
      console.warn('Local conversation cache failed:', error);
    }
  }

  function getCachedConversation(id) {
    return new Promise(resolve => {
      if (!database || !id) return resolve(null);

      try {
        const request = database
          .transaction('conversations', 'readonly')
          .objectStore('conversations')
          .get(id);

        request.onsuccess = () => resolve(request.result || null);
        request.onerror = () => resolve(null);
      } catch {
        resolve(null);
      }
    });
  }

  function deleteCachedConversation(id) {
    if (!database || !id) return;

    try {
      database
        .transaction('conversations', 'readwrite')
        .objectStore('conversations')
        .delete(id);
    } catch (error) {
      console.warn('Local cache deletion failed:', error);
    }
  }

  function appendMessage(role, text, pending = false, attachments = [], sources = []) {
    welcome.hidden = true;

    const element = document.createElement('article');
    element.className = `message ${role}${pending ? ' pending' : ''}`;

    const label = role === 'user' ? 'YOU' : role === 'assistant' ? 'SYNAPSE' : 'NOTICE';
    const avatar = role === 'user' ? 'H' : role === 'assistant' ? 'S' : '!';

    element.innerHTML = `
      <div class="message-avatar ${role}">${avatar}</div>
      <div class="message-body">
        <div class="message-meta">
          <div class="message-label">
            ${label}
            ${role === 'assistant' ? '<span class="message-model" hidden></span>' : ''}
            ${role === 'assistant' ? '<button type="button" class="message-time" aria-label="Show response performance" aria-expanded="false" hidden>--</button>' : ''}
          </div>
          ${role === 'assistant' ? `
            <div class="message-stats" hidden>
              <div class="message-stats-heading">Performance details</div>
              <div class="message-stats-row"><span>Model</span><strong data-stat="model">--</strong></div>
              <div class="message-stats-row"><span>Total request</span><strong data-stat="total">--</strong></div>
              <div class="message-stats-row"><span>Model loading</span><strong data-stat="load">--</strong></div>
              <div class="message-stats-row"><span>Prompt processing</span><strong data-stat="prompt">--</strong></div>
              <div class="message-stats-row"><span>Answer generation</span><strong data-stat="generation">--</strong></div>
              <div class="message-stats-row"><span>Input tokens</span><strong data-stat="input">--</strong></div>
              <div class="message-stats-row"><span>Output tokens</span><strong data-stat="output">--</strong></div>
              <div class="message-stats-row"><span>Generation speed</span><strong data-stat="speed">--</strong></div>
            </div>` : ''}
        </div>
        ${attachments.length ? `<div class="message-files">${attachments.map(renderAttachment).join('')}</div>` : ''}
        <div class="message-content"></div>
        <div class="message-sources" hidden></div>
        <div class="message-actions"></div>
      </div>`;

    element.dataset.role = role;
    element.sources = sources;
    setMessageText(element, text, pending);

    const timerButton = element.querySelector('.message-time');
    if (timerButton) {
      timerButton.addEventListener('click', () => {
        const panel = element.querySelector('.message-stats');
        if (!panel) return;

        const opening = panel.hidden;
        panel.hidden = !opening;
        timerButton.setAttribute('aria-expanded', String(opening));
      });
    }

    messages.appendChild(element);
    refreshMessageActions();
    scrollBottom();
    return element;
  }

  // The raw text is kept on the element, so Copy and Edit use the original markdown.
  function setMessageText(element, text, pending = false) {
    const content = element.querySelector('.message-content');
    element.rawText = text;

    if (pending && !text) {
      const status = element.statusText ? `<span class="message-status">${esc(element.statusText)}</span>` : '';
      content.innerHTML = `${status}<span class="typing"><i></i><i></i><i></i></span>`;
    } else if (element.dataset.role === 'assistant') {
      content.innerHTML = renderMarkdown(text);
      linkCitations(content, element.sources || []);
    } else {
      content.innerHTML = renderPlain(text);
    }

    renderSources(element);
  }

  /* ---------- Web sources ---------- */

  // Turn "[2]" in a reply into a link to source 2 (never inside code).
  function linkCitations(container, sources) {
    if (!sources.length) return;
    const byNumber = new Map(sources.map(source => [String(source.n), source]));
    const walker = document.createTreeWalker(container, NodeFilter.SHOW_TEXT, {
      acceptNode: node => (node.parentElement.closest('pre, code, a') ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT)
    });
    const nodes = [];
    while (walker.nextNode()) {
      if (/\[\d{1,2}\]/.test(walker.currentNode.nodeValue)) nodes.push(walker.currentNode);
    }

    nodes.forEach(node => {
      const fragment = document.createDocumentFragment();
      node.nodeValue.split(/(\[\d{1,2}\])/).forEach(part => {
        const source = byNumber.get(part.slice(1, -1));
        if (/^\[\d{1,2}\]$/.test(part) && source) {
          const link = document.createElement('a');
          link.className = 'citation';
          link.href = source.url;
          link.target = '_blank';
          link.rel = 'noopener noreferrer';
          link.title = `${source.title} (${source.domain})`;
          link.textContent = source.n;
          fragment.append(link);
        } else if (part) {
          fragment.append(part);
        }
      });
      node.replaceWith(fragment);
    });
  }

  function renderSources(element) {
    const box = element.querySelector('.message-sources');
    const sources = element.sources || [];
    if (!box) return;

    box.hidden = !sources.length;
    if (!sources.length) {
      box.innerHTML = '';
      return;
    }

    box.innerHTML = `<div class="message-sources-heading">Sources</div><div class="source-list">` + sources.map(source => `
      <a class="source-chip" href="${esc(source.url)}" target="_blank" rel="noopener noreferrer" title="${esc(source.title)}">
        <span class="source-number">${esc(source.n)}</span>
        <span class="source-text"><span class="source-title">${esc(source.title)}</span><span class="source-domain">${esc(source.domain)}</span></span>
      </a>`).join('') + '</div>';
  }

  /* ---------- Plan & usage ---------- */

  let lastUsage = null;

  // "at 15:42", or "on Tuesday at 09:10" when it's not today.
  function formatResetTime(iso) {
    if (!iso) return '';
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return '';
    const time = date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    const sameDay = date.toDateString() === new Date().toDateString();
    return sameDay ? `at ${time}` : `on ${date.toLocaleDateString([], { weekday: 'long' })} at ${time}`;
  }

  function meter(left, bar, reset, part) {
    if (part.limit === null) {
      $(left).textContent = 'Unlimited';
      $(bar).style.width = '0';
      $(reset).textContent = '';
      return;
    }
    $(left).textContent = `${part.remaining} of ${part.limit} left`;
    $(bar).style.width = `${part.limit ? Math.min(100, (part.used / part.limit) * 100) : 100}%`;
    $(reset).textContent = part.used && part.resets_at
      ? `${part.remaining ? 'Next message frees up' : 'More messages'} ${formatResetTime(part.resets_at)}`
      : '';
  }

  function renderUsage(usage, plans) {
    if (!usage) return;
    lastUsage = usage;
    const messagesPart = usage.messages;

    if (usage.plan) {
      $('#planName').textContent = `${usage.plan.name} plan`;
      $('#planSummary').textContent = messagesPart.limit === null
        ? 'Unlimited messages'
        : `${messagesPart.limit} messages every ${messagesPart.window_hours} hours` +
          (usage.smart.limit ? `, plus ${usage.smart.limit} Smart messages a day` : '');
    } else {
      $('#planName').textContent = 'Unlimited';
      $('#planSummary').textContent = 'No plan limits are set up.';
    }

    meter('#messagesLeft', '#messagesBar', '#messagesReset', messagesPart);
    $('#smartMeter').hidden = !usage.smart.limit;
    if (usage.smart.limit) meter('#smartLeft', '#smartBar', '#smartReset', usage.smart);

    if (plans) {
      $('#planList').innerHTML = plans.map(plan => {
        const current = usage.plan && usage.plan.code === plan.code;
        const price = plan.price_pence ? `£${(plan.price_pence / 100).toFixed(2)}/month` : 'Free';
        const features = [
          plan.messages === null ? 'Unlimited messages' : `${plan.messages} messages every ${plan.window_hours} hours`,
          plan.smart_per_day ? `${plan.smart_per_day} Smart messages a day` : 'Auto and Fast models',
          plan.description
        ].filter(Boolean);
        return `<div class="plan-card${current ? ' current' : ''}">
          <div class="plan-card-head"><b>${esc(plan.name)}</b><span class="plan-price">${esc(price)}</span></div>
          <ul>${features.map(item => `<li>${esc(item)}</li>`).join('')}</ul>
          <span class="plan-tag">${current ? 'Your plan' : 'Upgrades coming soon'}</span>
        </div>`;
      }).join('');
    }

    // A quiet note under the message box when only a few messages are left.
    const note = $('#usageNote');
    const left = messagesPart.remaining;
    if (left !== null && left <= 5) {
      note.textContent = left === 0
        ? `You’ve used all your messages for now. More ${formatResetTime(messagesPart.resets_at)}.`
        : `${left} message${left === 1 ? '' : 's'} left in this ${messagesPart.window_hours}-hour window.`;
      note.hidden = false;
    } else {
      note.hidden = true;
    }
  }

  async function loadUsage() {
    try {
      const data = await api('api/usage.php', { action: 'status' });
      renderUsage(data.usage, data.plans);
    } catch (error) {
      console.warn('Could not load usage:', error);
    }
  }

  const icons = {
    copy: '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h8"/></svg>',
    check: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5L20 7"/></svg>',
    regenerate: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/></svg>',
    speak: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9v6h4l5 4V5L8 9H4Z"/><path d="M16.5 8.5a5 5 0 0 1 0 7M19 6a8.5 8.5 0 0 1 0 12"/></svg>',
    stopSpeaking: '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="7" width="10" height="10" rx="1.5"/></svg>',
    edit: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4Z"/><path d="m13.5 6.5 4 4"/></svg>'
  };

  function actionButton(name, label, handler) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'message-action';
    button.dataset.action = name;
    button.title = label;
    button.setAttribute('aria-label', label);
    button.innerHTML = icons[name];
    button.addEventListener('click', handler);
    return button;
  }

  function flashCopied(button) {
    button.innerHTML = icons.check;
    button.title = 'Copied';
    setTimeout(() => {
      button.innerHTML = icons.copy;
      button.title = 'Copy';
    }, 1500);
  }

  /* Copy sits on every finished message. Regenerate sits on the reply to the
     latest user message (or on the error shown in its place), and Edit on the
     latest user message, because those are the turns the server can redo. */
  function refreshMessageActions() {
    const all = [...messages.querySelectorAll('.message')];
    const lastUser = all.filter(item => item.dataset.role === 'user').pop();
    const lastReply = lastUser && all.slice(all.indexOf(lastUser) + 1)
      .find(item => item.dataset.role === 'assistant' || item.dataset.role === 'error');

    all.forEach(element => {
      const bar = element.querySelector('.message-actions');
      if (!bar) return;
      bar.innerHTML = '';

      if (busy || element.classList.contains('pending') || element.classList.contains('editing')) return;

      const role = element.dataset.role;

      if (role !== 'error') {
        bar.append(actionButton('copy', 'Copy', async event => {
          const button = event.currentTarget;
          if (await copyText(element.rawText || '')) flashCopied(button);
          else showToast('Could not copy.');
        }));
      }

      if (role === 'assistant' && 'speechSynthesis' in window) {
        const speaking = speakingElement === element;
        const button = actionButton(speaking ? 'stopSpeaking' : 'speak', speaking ? 'Stop reading' : 'Read aloud', () => toggleSpeech(element));
        button.classList.toggle('speaking', speaking);
        bar.append(button);
      }

      if (element === lastReply) {
        bar.append(actionButton('regenerate', role === 'error' ? 'Try again' : 'Regenerate', () => {
          generate({ action: 'regenerate' });
        }));
      }

      if (element === lastUser) {
        bar.append(actionButton('edit', 'Edit message', () => startEditing(element)));
      }
    });
  }

  /* ---------- Voice ---------- */

  // Read aloud with the device's own voices. Code blocks are announced, not read out.
  let speakingElement = null;

  function speechText(markdown) {
    const holder = document.createElement('div');
    holder.innerHTML = renderMarkdown(markdown);
    holder.querySelectorAll('.code-block').forEach(block => block.replaceWith(' Code block. '));
    holder.querySelectorAll('li').forEach(item => item.append('. '));
    return holder.textContent.replace(/\[\d{1,2}\]/g, '').replace(/\s+/g, ' ').trim();
  }

  function stopSpeech() {
    if (!('speechSynthesis' in window)) return;
    window.speechSynthesis.cancel();
    speakingElement = null;
    refreshMessageActions();
  }

  function toggleSpeech(element) {
    if (speakingElement === element) {
      stopSpeech();
      return;
    }

    window.speechSynthesis.cancel();
    const utterance = new SpeechSynthesisUtterance(speechText(element.rawText || ''));
    utterance.lang = document.documentElement.lang || navigator.language || 'en-GB';
    utterance.onend = utterance.onerror = () => {
      if (speakingElement === element) {
        speakingElement = null;
        refreshMessageActions();
      }
    };

    speakingElement = element;
    window.speechSynthesis.speak(utterance);
    refreshMessageActions();
  }

  // Speak a message: the browser turns speech into text in the composer.
  const SpeechRecognitionApi = window.SpeechRecognition || window.webkitSpeechRecognition;
  const voiceButton = $('#voiceButton');
  let recognition = null;

  function setListening(listening) {
    voiceButton.classList.toggle('listening', listening);
    voiceButton.setAttribute('aria-pressed', String(listening));
    voiceButton.title = listening ? 'Stop listening' : 'Speak your message';
    voiceButton.setAttribute('aria-label', voiceButton.title);
  }

  function toggleListening() {
    if (recognition) {
      recognition.stop();
      return;
    }

    recognition = new SpeechRecognitionApi();
    recognition.lang = navigator.language || 'en-GB';
    recognition.interimResults = true;
    recognition.continuous = true;

    // Whatever was already typed stays; speech is added after it.
    const before = prompt.value.trim();
    let finalText = '';

    recognition.onresult = event => {
      let interim = '';
      for (let i = event.resultIndex; i < event.results.length; i++) {
        const result = event.results[i];
        if (result.isFinal) finalText += result[0].transcript;
        else interim += result[0].transcript;
      }
      prompt.value = [before, (finalText + interim).trim()].filter(Boolean).join(' ').slice(0, 12000);
      updateControls();
    };

    recognition.onerror = event => {
      const messages = {
        'not-allowed': 'Microphone access is blocked. Allow it in your browser’s site settings.',
        'service-not-allowed': 'Microphone access is blocked. Allow it in your browser’s site settings.',
        'no-speech': 'No speech heard. Try again.',
        'audio-capture': 'No microphone was found.',
        network: 'Speech recognition needs an internet connection.'
      };
      if (event.error !== 'aborted') showToast(messages[event.error] || 'Speech recognition stopped.');
    };

    recognition.onend = () => {
      recognition = null;
      setListening(false);
      prompt.focus();
    };

    try {
      recognition.start();
      setListening(true);
    } catch {
      recognition = null;
      showToast('Speech recognition could not start.');
    }
  }

  if (SpeechRecognitionApi && voiceButton) {
    voiceButton.hidden = false;
    voiceButton.addEventListener('click', toggleListening);
  }

  function startEditing(element) {
    if (busy) return;

    element.classList.add('editing');
    refreshMessageActions();

    const content = element.querySelector('.message-content');
    content.innerHTML = `
      <textarea class="message-edit-input" aria-label="Edit your message" maxlength="12000"></textarea>
      <div class="message-edit-controls">
        <button type="button" class="button-secondary" data-edit-cancel>Cancel</button>
        <button type="button" class="button-primary" data-edit-save>Send</button>
      </div>`;

    const input = content.querySelector('textarea');
    input.value = element.rawText || '';

    const fit = () => {
      input.style.height = 'auto';
      input.style.height = input.scrollHeight + 'px';
    };

    const finish = () => {
      element.classList.remove('editing');
      setMessageText(element, element.rawText);
      refreshMessageActions();
    };

    const save = () => {
      const value = input.value.trim();
      if (!value) return showToast('Write a message first.');
      element.classList.remove('editing');
      if (value === element.rawText) return finish();
      generate({ action: 'edit', message: value });
    };

    input.addEventListener('input', fit);
    input.addEventListener('keydown', event => {
      if (event.key === 'Enter' && !event.shiftKey) {
        event.preventDefault();
        save();
      } else if (event.key === 'Escape') {
        event.stopPropagation();
        finish();
      }
    });
    content.querySelector('[data-edit-cancel]').addEventListener('click', finish);
    content.querySelector('[data-edit-save]').addEventListener('click', save);

    fit();
    input.focus();
    input.setSelectionRange(input.value.length, input.value.length);
  }

  function nearBottom() {
    const area = $('#chatArea');
    return area.scrollHeight - area.scrollTop - area.clientHeight < 120;
  }

  function scrollBottom(smooth = true) {
    $('#chatArea').scrollTo({
      top: $('#chatArea').scrollHeight,
      behavior: smooth ? 'smooth' : 'auto'
    });
  }

  function resize() {
    prompt.style.height = 'auto';
    prompt.style.height = Math.min(prompt.scrollHeight, 180) + 'px';
  }

  function updateControls() {
    const length = prompt.value.length;
    charCount.textContent = `${length.toLocaleString()} / 12000`;
    // While a reply is streaming, the send button becomes a Stop button.
    sendButton.disabled = !busy && !prompt.value.trim() && !readyFiles().length;
    sendButton.classList.toggle('stop', busy);
    sendButton.setAttribute('aria-label', busy ? 'Stop generating' : 'Send message');
    sendButton.title = busy ? 'Stop generating' : '';
    resize();
  }

  function renderMessages(items) {
    stopSpeech();
    messages.innerHTML = '';
    turns = [];

    if (!items || !items.length) {
      welcome.hidden = false;
      return;
    }

    welcome.hidden = true;

    items.forEach(item => {
      if (!['user', 'assistant'].includes(item.role)) return;
      turns.push({ role: item.role, content: item.content, attachments: item.attachments || [], sources: item.sources || [] });
      appendMessage(item.role, item.content, false, item.attachments || [], item.sources || []);
    });
  }

  function resetView() {
    turns = [];
    messages.innerHTML = '';
    welcome.hidden = false;
    prompt.value = '';
    updateControls();
  }

  async function initialiseIdentity() {
    const identity = await api('api/auth.php', { action: 'me' });

    if (identity.device_token) {
      deviceToken = identity.device_token;
      localStorage.setItem('synapse_device_token', deviceToken);
    }

    currentUser = identity.user || null;
    mailReady = Boolean(identity.mail_ready);
    updateAccountDisplay();
  }

  // Whether the server really sends emails (otherwise verification isn't offered).
  let mailReady = false;

  function updateAccountDisplay() {
    const button = $('#accountButton');

    // Email confirmation status, shown once emails can actually be sent.
    const status = $('#verifyStatus');
    const resend = $('#resendVerify');
    const unverified = Boolean(currentUser && !currentUser.email_verified);
    status.hidden = !currentUser || !mailReady;
    resend.hidden = !(unverified && mailReady);
    if (currentUser) {
      status.innerHTML = currentUser.email_verified
        ? '<b>Email confirmed.</b>'
        : '<b>Email not confirmed yet.</b> Check your inbox for the link, or send it again.';
    }
    const label = $('#accountLabel');

    if (currentUser) {
      const initial = (currentUser.display_name || currentUser.email || 'S')
        .trim().charAt(0).toUpperCase();

      if (button) button.textContent = initial;
      label.textContent = currentUser.display_name || currentUser.email;
      $('#profileAvatar').textContent = initial;
      $('#profileName').textContent = currentUser.display_name || 'Synapse user';
      $('#profileEmail').textContent = currentUser.email || '';
      $('#accountForms').hidden = true;
      $('#accountDetails').hidden = false;
      $('#guestNote').hidden = true;
      $('#accountDescription').textContent = 'Your Synapse account is ready.';
    } else {
      if (button) button.textContent = '?';
      label.textContent = 'Guest account';
      $('#accountForms').hidden = false;
      $('#accountDetails').hidden = true;
      $('#guestNote').hidden = false;
      $('#accountDescription').textContent =
        'Create an account to sync your conversations across devices.';
    }
  }

  async function refreshHistory() {
    const data = await api('api/conversations.php', { action: 'list' });
    conversations = data.conversations || [];
    renderHistory();
  }

  function renderHistory() {
    const targets = [
      { element: $('#historyItems'), className: 'history-entry-wrap' },
      { element: $('#libraryItems'), className: 'history-entry-wrap library-entry-wrap' }
    ].filter(item => item.element && !(item.element.id === 'libraryItems' && searchActive()));

    const count = $('#libraryCount');
    if (count) {
      count.textContent = `${conversations.length} ${conversations.length === 1 ? 'conversation' : 'conversations'}`;
    }

    targets.forEach(({ element: target, className }) => {
      target.innerHTML = '';

      if (!conversations.length) {
        target.innerHTML = '<div class="history-empty">No conversations yet. Start a new chat!</div>';
        return;
      }

      conversations.forEach(conversation => {
        const item = document.createElement('div');
        item.className = className;

        const open = document.createElement('button');
        open.className = 'history-entry' +
          (conversation.id === currentConversationId ? ' selected' : '');

        open.textContent = conversation.title || conversation.last_message || 'New conversation';
        open.title = conversation.title || 'Open conversation';

        const actions = document.createElement('div');
        actions.className = 'history-entry-actions';

        const rename = document.createElement('button');
        rename.type = 'button';
        rename.textContent = '✎';
        rename.title = 'Rename conversation';
        rename.setAttribute('aria-label', 'Rename conversation');
        rename.addEventListener('click', event => {
          event.stopPropagation();
          renameConversation(conversation);
        });

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.textContent = '×';
        remove.title = 'Delete conversation';
        remove.setAttribute('aria-label', 'Delete conversation');
        remove.addEventListener('click', event => {
          event.stopPropagation();
          removeConversation(conversation);
        });

        open.addEventListener('click', () => loadConversation(conversation.id));

        actions.append(rename, remove);
        item.append(open, actions);
        target.appendChild(item);
      });
    });
  }

  function showPage(page) {
    const validPages = ['chat', 'explore', 'library', 'settings'];
    if (!validPages.includes(page)) return;

    document.querySelectorAll('[data-page-view]').forEach(view => {
      const active = view.dataset.pageView === page;
      view.hidden = !active;
      view.classList.toggle('active', active);
    });

    document.querySelectorAll('.nav-item[data-page]').forEach(button => {
      const active = button.dataset.page === page;
      button.classList.toggle('active', active);

      if (active) {
        button.setAttribute('aria-current', 'page');
      } else {
        button.removeAttribute('aria-current');
      }
    });

    localStorage.setItem('synapse_active_page', page);
    if (page === 'settings') loadUsage();
  }

  async function createConversation() {
    const data = await api('api/conversations.php', { action: 'create' });

    currentConversationId = data.conversation_id;

    cacheConversation({
      id: currentConversationId,
      title: 'New conversation',
      messages: []
    });

    localStorage.setItem('synapse_active_conversation', currentConversationId);

    await refreshHistory();
    resetView();
    $('#historyPanel').classList.remove('open');
    $('#historyPanel').setAttribute('aria-hidden', 'true');
    prompt.focus();
  }

  // A new chat is only created on the server when its first message is sent,
  // so tapping "New chat" no longer leaves empty conversations in the Library.
  function newChat() {
    if (busy) return;

    showPage('chat');
    currentConversationId = null;
    localStorage.removeItem('synapse_active_conversation');
    resetView();
    renderHistory();
    $('#historyPanel').classList.remove('open');
    $('#historyPanel').setAttribute('aria-hidden', 'true');
    prompt.focus();
  }

  async function loadConversation(id) {
    if (busy) return;

    try {
      const data = await api('api/conversations.php', {
        action: 'get',
        conversation_id: id
      });

      currentConversationId = id;
      localStorage.setItem('synapse_active_conversation', id);
      showPage('chat');

      const items = data.messages || [];
      renderMessages(items);

      cacheConversation({
        id,
        title: data.conversation.title || 'Conversation',
        messages: items
      });

      $('#historyPanel').classList.remove('open');
      $('#historyPanel').setAttribute('aria-hidden', 'true');
      scrollBottom();
    } catch (error) {
      const cached = await getCachedConversation(id);

      if (cached) {
        currentConversationId = id;
        renderMessages(cached.messages || []);
        showToast('Showing locally cached conversation.');
      } else {
        showToast(error.message || 'Could not load conversation.');
      }
    }
  }

  async function renameConversation(conversation) {
    const title = window.prompt('Enter a new conversation title:', conversation.title || '');

    if (title === null) return;

    const cleanTitle = title.trim();
    if (!cleanTitle) return showToast('Please enter a title.');

    try {
      await api('api/conversations.php', {
        action: 'rename',
        conversation_id: conversation.id,
        title: cleanTitle
      });

      await refreshHistory();

      const cached = await getCachedConversation(conversation.id);
      if (cached) cacheConversation({ ...cached, title: cleanTitle });

      showToast('Conversation renamed.');
    } catch (error) {
      showToast(error.message || 'Could not rename conversation.');
    }
  }

  async function removeConversation(conversation) {
    if (!window.confirm(`Delete "${conversation.title || 'this conversation'}"? This cannot be undone.`)) {
      return;
    }

    try {
      await api('api/conversations.php', {
        action: 'delete',
        conversation_id: conversation.id
      });

      deleteCachedConversation(conversation.id);

      if (currentConversationId === conversation.id) {
        currentConversationId = null;
        localStorage.removeItem('synapse_active_conversation');
        resetView();
      }

      await refreshHistory();
      showToast('Conversation deleted.');
    } catch (error) {
      showToast(error.message || 'Could not delete conversation.');
    }
  }

  function applyStats(element, data) {
    const timing = element.querySelector('.message-time');
    const generationTime = Number(data.generation_time_ms);

    if (!timing || !Number.isFinite(generationTime) || generationTime < 0) return;

    const stats = data.ollama_stats || {};
    const panel = element.querySelector('.message-stats');

    timing.textContent = `${(generationTime / 1000).toFixed(2)}s`;
    timing.hidden = false;

    if (!panel) return;

    // Cloud providers report tokens only; the local model also reports timings.
    // A row with nothing to show is hidden rather than showing zero.
    const ms = value => (Number(value) > 0 ? `${Number(value).toFixed(2)} ms` : null);
    const count = value => (Number(value) > 0 ? Number(value).toLocaleString() : null);
    const values = {
      model: data.model ? (data.provider ? `${data.model} · ${data.provider}` : data.model) : null,
      total: `${(generationTime / 1000).toFixed(2)}s`,
      load: ms(stats.load_ms),
      prompt: ms(stats.prompt_eval_ms),
      generation: ms(stats.generation_ms),
      input: count(stats.prompt_tokens),
      output: count(stats.generated_tokens),
      speed: Number(stats.tokens_per_second) > 0 ? `${Number(stats.tokens_per_second).toFixed(2)} tokens/s` : null
    };

    Object.entries(values).forEach(([key, value]) => {
      const field = panel.querySelector(`[data-stat="${key}"]`);
      if (!field) return;
      field.textContent = value ?? '--';
      field.parentElement.hidden = value === null;
    });
  }

  function applyModelLabel(element, data) {
    const label = element.querySelector('.message-model');
    if (!label || !data.model) return;
    label.textContent = data.model;
    label.title = data.provider ? `Answered by ${data.model} via ${data.provider}` : data.model;
    label.hidden = false;
  }

  /* Read the chat endpoint's newline-delimited JSON stream, calling onEvent for
     each event. Errors raised before streaming starts arrive as plain JSON. */
  async function streamChat(payload, signal, onEvent) {
    const response = await fetch('api/chat.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { ...apiHeaders(), Accept: 'application/x-ndjson' },
      body: JSON.stringify({ ...payload, stream: true }),
      signal
    });

    const type = response.headers.get('Content-Type') || '';

    if (!response.ok || !type.includes('ndjson') || !response.body) {
      const data = await response.json().catch(() => ({}));
      const error = new Error(data.error || `Request failed (${response.status})`);
      if (data.limit_reached) {
        error.limitReached = true;
        error.resetsAt = data.resets_at;
        if (data.usage) renderUsage(data.usage);
      }
      throw error;
    }

    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';

    for (;;) {
      const { value, done } = await reader.read();
      buffer += decoder.decode(value || new Uint8Array(), { stream: !done });

      let newline;
      while ((newline = buffer.indexOf('\n')) !== -1) {
        const line = buffer.slice(0, newline).trim();
        buffer = buffer.slice(newline + 1);
        if (line) onEvent(JSON.parse(line));
      }

      if (done) break;
    }
  }

  let activeRequest = null;

  function stopGenerating() {
    if (activeRequest) activeRequest.abort();
  }

  // Remove every message shown after the given one (replies being redone).
  function removeMessagesAfter(element) {
    while (element && element.nextElementSibling) element.nextElementSibling.remove();
  }

  /**
   * Ask for a reply and stream it into the chat.
   *   send:       a new user message
   *   regenerate: answer the latest user message again
   *   edit:       replace the latest user message, then answer it
   */
  async function generate({ action = 'send', message = '', attachments = [], webSearch = false }) {
    if (busy) return;

    const value = message.trim();
    if (action !== 'regenerate' && !value && !(action === 'send' && attachments.length)) return;
    if (action !== 'send' && !currentConversationId) return;

    // Close any edit box left open: once a new turn starts it would edit the wrong message.
    messages.querySelectorAll('.message.editing').forEach(element => {
      element.classList.remove('editing');
      setMessageText(element, element.rawText);
    });

    busy = true;
    updateControls();
    refreshMessageActions();

    let pending = null;
    let reply = '';
    let stopped = false;
    let frame = 0;
    const controller = new AbortController();
    activeRequest = controller;

    const paint = () => {
      frame = 0;
      const follow = nearBottom();
      setMessageText(pending, reply, true);
      if (follow) scrollBottom(false);
    };

    try {
      if (!currentConversationId) {
        const created = await api('api/conversations.php', { action: 'create' });
        currentConversationId = created.conversation_id;
        localStorage.setItem('synapse_active_conversation', currentConversationId);
      }

      const conversationId = currentConversationId;
      const userElements = [...messages.querySelectorAll('.message[data-role="user"]')];
      const lastUser = userElements[userElements.length - 1];

      if (action === 'send') {
        appendMessage('user', value, false, attachments);
        turns.push({ role: 'user', content: value, attachments });
      } else {
        if (!lastUser) throw new Error('There is no message to answer again.');
        removeMessagesAfter(lastUser);

        const lastUserTurn = turns.map(turn => turn.role).lastIndexOf('user');
        turns = turns.slice(0, lastUserTurn + 1);

        if (action === 'edit') {
          setMessageText(lastUser, value);
          turns[turns.length - 1] = { role: 'user', content: value };
        }
      }

      cacheConversation({
        id: conversationId,
        title: conversations.find(c => c.id === conversationId)?.title ||
          (turns.find(turn => turn.role === 'user')?.content || value).replace(/\s+/g, ' ').slice(0, 65),
        messages: turns
      });

      pending = appendMessage('assistant', '', true);
      let finalData = null;

      try {
        await streamChat({
          action,
          message: value,
          conversation_id: conversationId,
          preferences: settings,
          mode: modelMode(),
          attachment_ids: action === 'send' ? attachments.map(file => file.id) : [],
          web_search: action === 'send' && webSearch
        }, controller.signal, event => {
          if (event.type === 'status') {
            pending.statusText = event.text;
            if (!reply) setMessageText(pending, '', true);
          } else if (event.type === 'sources') {
            pending.sources = event.sources || [];
            if (!reply) setMessageText(pending, '', true);
          } else if (event.type === 'delta') {
            reply += event.text;
            if (!frame) frame = requestAnimationFrame(paint);
          } else if (event.type === 'done') {
            finalData = event;
          } else if (event.type === 'title') {
            // A model-written title arrives just after the reply.
            const entry = conversations.find(c => c.id === conversationId);
            if (entry) entry.title = event.title;
          } else if (event.type === 'error') {
            throw new Error(event.error || 'The reply could not be completed.');
          }
        });
      } catch (error) {
        if (error.name !== 'AbortError') throw error;
        stopped = true;
      }

      if (frame) cancelAnimationFrame(frame);

      if (!finalData && !stopped) {
        throw new Error('The connection closed before the reply finished.');
      }

      reply = finalData ? finalData.reply : reply.trim();

      // Stopped before any text arrived: the server saved nothing, so show nothing.
      if (!reply) {
        pending.remove();
        pending = null;
        showToast('Reply stopped.');
      } else {
        pending.classList.remove('pending');
        if (finalData) pending.sources = finalData.sources || pending.sources || [];
        setMessageText(pending, reply);
        if (finalData) {
          applyStats(pending, finalData);
          applyModelLabel(pending, finalData);
          if (finalData.usage) renderUsage(finalData.usage);
          if (finalData.notice) showToast(finalData.notice);
        }
        if (stopped) pending.classList.add('stopped');
        turns.push({ role: 'assistant', content: reply, sources: pending.sources || [] });
      }

      cacheConversation({
        id: conversationId,
        title: conversations.find(c => c.id === conversationId)?.title ||
          (turns.find(turn => turn.role === 'user')?.content || value).replace(/\s+/g, ' ').slice(0, 65),
        messages: turns
      });

      await refreshHistory();
    } catch (error) {
      if (frame) cancelAnimationFrame(frame);
      if (pending) pending.remove();

      if (error.limitReached) {
        // Nothing was saved: put the message (and its files) back to send later.
        if (action === 'send') {
          const lastUser = [...messages.querySelectorAll('.message[data-role="user"]')].pop();
          if (lastUser) lastUser.remove();
          turns.pop();
          if (!messages.querySelector('.message')) welcome.hidden = false;
          prompt.value = value;
          if (attachments.length) {
            pendingFiles.push(...attachments.map(file => ({ ...file, status: 'ready', previewUrl: '' })));
            renderTray();
          }
        }
        const when = formatResetTime(error.resetsAt);
        appendMessage('error', `${error.message}${when ? ` You can send more ${when}.` : ''}`);
        showToast('Message limit reached');
      } else {
        appendMessage('error', error.message || 'Something went wrong. Please try again.');
        showToast('Message could not be sent');
      }
    } finally {
      activeRequest = null;
      busy = false;
      updateControls();
      refreshMessageActions();
      prompt.focus();
    }
  }

  function send(text) {
    if (busy) return;
    if (recognition) recognition.stop();

    // Suggestions and Explore prompts pass text and never carry files.
    const value = (text ?? prompt.value).trim();
    const files = text === undefined ? readyFiles() : [];

    if (text === undefined && pendingFiles.some(item => item.status === 'uploading')) {
      showToast('Wait for your files to finish uploading.');
      return;
    }
    if (!value && !files.length) return;

    if (text === undefined) {
      prompt.value = '';
      pendingFiles.forEach(item => item.previewUrl && URL.revokeObjectURL(item.previewUrl));
      pendingFiles = pendingFiles.filter(item => item.status === 'uploading');
      renderTray();
    }
    updateControls();
    const searchThisMessage = webSearchOn;
    setWebSearch(false);
    generate({
      action: 'send',
      webSearch: searchThisMessage,
      message: value,
      attachments: files.map(({ id, kind, name, size, mime }) => ({ id, kind, name, size, mime }))
    });
  }

  /* ---------- Web search toggle ---------- */

  // Forces a web search for the next message. (Questions about current things
  // such as news, weather or prices are searched automatically anyway.)
  let webSearchOn = false;
  const webButton = $('#webSearchButton');

  function setWebSearch(on) {
    webSearchOn = on;
    webButton.classList.toggle('active', on);
    webButton.setAttribute('aria-pressed', String(on));
    webButton.title = on ? 'Web search on for this message' : 'Search the web';
  }

  webButton.addEventListener('click', () => {
    setWebSearch(!webSearchOn);
    prompt.focus();
  });

  /* ---------- Attachments ---------- */

  let pendingFiles = [];
  const tray = $('#attachmentTray');
  const fileInput = $('#fileInput');

  function readyFiles() {
    return pendingFiles.filter(item => item.status === 'ready');
  }

  function formatSize(bytes) {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
  }

  function fileUrl(id) {
    return `api/uploads.php?action=view&id=${encodeURIComponent(id)}`;
  }

  function extensionLabel(name) {
    const extension = String(name).split('.').pop();
    return extension && extension !== name ? extension.slice(0, 4).toUpperCase() : 'FILE';
  }

  // A file inside a sent message: images show inline, documents as a chip that opens the file.
  function renderAttachment(file) {
    if (file.kind === 'image') {
      return `<a href="${fileUrl(file.id)}" target="_blank" rel="noopener" title="${esc(file.name)}">
        <img class="message-image" src="${fileUrl(file.id)}" alt="${esc(file.name)}" loading="lazy">
      </a>`;
    }
    return `<a class="file-chip" href="${fileUrl(file.id)}" target="_blank" rel="noopener">
      <span class="file-chip-kind">${esc(extensionLabel(file.name))}</span>${esc(file.name)}
    </a>`;
  }

  function renderTray() {
    tray.hidden = pendingFiles.length === 0;
    tray.innerHTML = '';

    pendingFiles.forEach(item => {
      const chip = document.createElement('div');
      chip.className = `attachment-chip${item.status === 'error' ? ' error' : ''}`;

      const thumb = item.previewUrl
        ? `<img src="${item.previewUrl}" alt="">`
        : esc(extensionLabel(item.name));
      const meta = item.status === 'uploading' ? 'Uploading…'
        : item.status === 'error' ? esc(item.error)
        : esc(formatSize(item.size));

      chip.innerHTML = `
        <span class="attachment-thumb">${thumb}</span>
        <span class="attachment-text">
          <span class="attachment-name" title="${esc(item.name)}">${esc(item.name)}</span>
          <span class="attachment-meta">${meta}</span>
        </span>
        <button type="button" class="attachment-remove" aria-label="Remove ${esc(item.name)}">×</button>`;

      chip.querySelector('.attachment-remove').addEventListener('click', () => removeFile(item));
      tray.appendChild(chip);
    });

    updateControls();
  }

  async function uploadFile(file) {
    if (pendingFiles.length >= 6) {
      showToast('Attach up to 6 files per message.');
      return;
    }

    const item = {
      name: file.name || 'pasted-image.png',
      size: file.size,
      status: 'uploading',
      previewUrl: file.type.startsWith('image/') ? URL.createObjectURL(file) : ''
    };
    pendingFiles.push(item);
    renderTray();

    const form = new FormData();
    form.append('file', file, item.name);

    try {
      const headers = { Accept: 'application/json' };
      if (deviceToken) headers['X-Device-Token'] = deviceToken;

      const response = await fetch('api/uploads.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers,
        body: form
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok || !data.attachment) throw new Error(data.error || `Upload failed (${response.status})`);

      Object.assign(item, data.attachment, { status: 'ready' });
    } catch (error) {
      Object.assign(item, { status: 'error', error: error.message || 'Upload failed.' });
    }

    // The item may have been removed while uploading.
    if (!pendingFiles.includes(item)) {
      if (item.status === 'ready') api('api/uploads.php', { action: 'delete', id: item.id }).catch(() => {});
      return;
    }
    renderTray();
  }

  function removeFile(item) {
    pendingFiles = pendingFiles.filter(other => other !== item);
    if (item.previewUrl) URL.revokeObjectURL(item.previewUrl);
    if (item.status === 'ready') api('api/uploads.php', { action: 'delete', id: item.id }).catch(() => {});
    renderTray();
  }

  function addFiles(list) {
    [...list].forEach(uploadFile);
  }

  $('#attachButton').addEventListener('click', () => fileInput.click());
  fileInput.addEventListener('change', () => {
    addFiles(fileInput.files);
    fileInput.value = '';
  });

  // Paste images (for example screenshots) straight into the message box.
  prompt.addEventListener('paste', event => {
    const files = [...(event.clipboardData?.files || [])];
    if (files.length) {
      event.preventDefault();
      addFiles(files);
    }
  });

  // Drop files anywhere on the chat page.
  const dropZone = $('#chatPage');
  let dragDepth = 0;
  dropZone.addEventListener('dragenter', event => {
    if (![...(event.dataTransfer?.types || [])].includes('Files')) return;
    event.preventDefault();
    dragDepth++;
    $('#composer').classList.add('dragging');
  });
  dropZone.addEventListener('dragover', event => {
    if ([...(event.dataTransfer?.types || [])].includes('Files')) event.preventDefault();
  });
  dropZone.addEventListener('dragleave', () => {
    dragDepth = Math.max(0, dragDepth - 1);
    if (!dragDepth) $('#composer').classList.remove('dragging');
  });
  dropZone.addEventListener('drop', event => {
    if (!event.dataTransfer?.files?.length) return;
    event.preventDefault();
    dragDepth = 0;
    $('#composer').classList.remove('dragging');
    addFiles(event.dataTransfer.files);
  });

  /* ---------- Library search ---------- */

  const librarySearch = $('#librarySearch');
  let searchTimer = 0;
  let searchSequence = 0;

  function searchActive() {
    return Boolean(librarySearch && librarySearch.value.trim().length >= 2);
  }

  function highlight(text, query) {
    const safe = esc(text);
    const pattern = esc(query).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return safe.replace(new RegExp(pattern, 'gi'), match => `<mark>${match}</mark>`);
  }

  function renderSearchResults(results, query) {
    const target = $('#libraryItems');
    $('#libraryHeading').textContent = 'Search results';
    $('#libraryCount').textContent = `${results.length}${results.length === 30 ? '+' : ''} ${results.length === 1 ? 'match' : 'matches'}`;
    target.innerHTML = '';

    if (!results.length) {
      target.innerHTML = `<div class="history-empty">No conversations mention “${esc(query)}”.</div>`;
      return;
    }

    results.forEach(result => {
      const item = document.createElement('div');
      item.className = 'history-entry-wrap library-entry-wrap';

      const open = document.createElement('button');
      open.type = 'button';
      open.className = 'history-entry search-result';
      open.innerHTML = `<span class="search-result-title">${highlight(result.title || 'New conversation', query)}</span>` +
        (result.snippet ? `<span class="search-result-snippet">${highlight(result.snippet, query)}</span>` : '');
      open.addEventListener('click', () => loadConversation(result.id));

      item.append(open);
      target.appendChild(item);
    });
  }

  async function runSearch() {
    const query = librarySearch.value.trim();
    const sequence = ++searchSequence;

    if (query.length < 2) {
      $('#libraryHeading').textContent = 'Recent conversations';
      renderHistory();
      return;
    }

    try {
      const data = await api('api/conversations.php', { action: 'search', query });
      // Ignore answers to older keystrokes that arrive late.
      if (sequence === searchSequence) renderSearchResults(data.results || [], query);
    } catch (error) {
      if (sequence === searchSequence) showToast(error.message || 'Search failed.');
    }
  }

  librarySearch?.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(runSearch, 250);
  });

  librarySearch?.addEventListener('keydown', event => {
    if (event.key === 'Escape' && librarySearch.value) {
      event.stopPropagation();
      librarySearch.value = '';
      runSearch();
    }
  });

  /* ---------- Share & export ---------- */

  function currentTitle() {
    return conversations.find(c => c.id === currentConversationId)?.title || 'Synapse conversation';
  }

  function renderShare(share) {
    const status = $('#shareStatus');
    const create = $('#createShare');

    $('#shareLinkRow').hidden = !share;
    $('#stopShare').hidden = !share;
    $('#shareUrl').value = share ? share.url : '';
    create.textContent = share ? 'Update link' : 'Create link';
    create.disabled = Boolean(share) && share.newer_messages === 0;

    if (!share) {
      status.textContent = 'Anyone with the link can read this conversation as it is now. Messages you send later stay private unless you update the link.';
    } else if (share.newer_messages > 0) {
      const count = share.newer_messages;
      status.textContent = `The link shows this conversation up to when you shared it. ${count} newer ${count === 1 ? 'message isn’t' : 'messages aren’t'} included: update the link to add ${count === 1 ? 'it' : 'them'}.`;
    } else {
      status.textContent = 'Anyone with this link can read this conversation. It is up to date.';
    }
  }

  async function openShare() {
    if (busy) return;
    if (!currentConversationId || !turns.length) {
      showToast('Start a conversation first.');
      return;
    }

    $('#shareTitle').textContent = currentTitle();
    renderShare(null);
    $('#createShare').disabled = true;
    $('#shareModal').hidden = false;

    try {
      const data = await api('api/conversations.php', { action: 'get', conversation_id: currentConversationId });
      renderShare(data.share || null);
    } catch (error) {
      showToast(error.message || 'Could not load sharing details.');
      $('#createShare').disabled = false;
    }
  }

  function closeShare() {
    $('#shareModal').hidden = true;
  }

  async function updateShare(action) {
    const button = action === 'share' ? $('#createShare') : $('#stopShare');
    button.disabled = true;

    try {
      const data = await api('api/conversations.php', { action, conversation_id: currentConversationId });
      renderShare(data.share || null);

      if (action === 'share' && data.share && await copyText(data.share.url)) {
        showToast('Link copied.');
      } else if (action === 'unshare') {
        showToast('The link no longer works.');
      }
    } catch (error) {
      showToast(error.message || 'Could not update the link.');
      button.disabled = false;
    }

    // renderShare() set Create/Update; Stop is shown fresh each time it appears.
    $('#stopShare').disabled = false;
  }

  function slugify(text) {
    return text.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60) || 'conversation';
  }

  function exportMarkdown() {
    const title = currentTitle();
    const parts = [`# ${title}`, ''];

    turns.forEach(turn => {
      parts.push(turn.role === 'user' ? '## You' : '## Synapse', '', turn.content.trim(), '');
    });

    const blob = new Blob([parts.join('\n')], { type: 'text/markdown;charset=utf-8' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = `${slugify(title)}.md`;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
  }

  function exportPdf() {
    // Opens a print-ready copy; the browser's print dialog offers "Save as PDF".
    window.open(`share.php?c=${encodeURIComponent(currentConversationId)}&print=1`, '_blank', 'noopener');
  }

  function openAccount() {
    $('#accountModal').hidden = false;
    $('#authError').textContent = '';
  }

  function closeAccount() {
    $('#accountModal').hidden = true;
  }

  function setAuthMode(mode) {
    authMode = mode;
    const registering = mode === 'register';
    const forgot = mode === 'forgot';

    // "Forgot your password?" only needs the email address.
    $('#authPassword').hidden = forgot;
    $('label[for="authPassword"]').hidden = forgot;
    $('#authPassword').required = !forgot;
    $('#forgotLink').hidden = mode !== 'login';
    $('#authError').classList.remove('info');

    document.querySelectorAll('.auth-tab').forEach(tab => {
      tab.classList.toggle('active', tab.dataset.authMode === mode);
    });

    $('#authName').hidden = !registering;
    $('#nameLabel').hidden = !registering;
    $('#authName').required = registering;
    $('#authPassword').autocomplete = registering ? 'new-password' : 'current-password';
    $('#authPassword').placeholder = registering ? 'At least 10 characters' : 'Your password';
    $('#authSubmit').textContent = submitLabel();
    if ($('#authTitle')) $('#authTitle').textContent = registering ? 'Create your account' : forgot ? 'Reset your password' : 'Welcome back';
    $('#accountDescription').textContent = registering
      ? 'Your guest conversations will be added to your new account.'
      : forgot
        ? 'Enter your account’s email and we’ll send you a link to choose a new password.'
        : 'Sign in to access your saved conversations.';
    $('#authError').textContent = '';
  }

  function submitLabel() {
    return authMode === 'register' ? 'Create account' : authMode === 'forgot' ? 'Send reset link' : 'Sign in';
  }

  async function submitAuth(event) {
    event.preventDefault();

    const submit = $('#authSubmit');
    const errorBox = $('#authError');
    errorBox.textContent = '';
    submit.disabled = true;
    submit.textContent = 'Please wait...';

    if (authMode === 'forgot') {
      try {
        const data = await api('api/auth.php', { action: 'forgot_password', email: $('#authEmail').value.trim() });
        errorBox.classList.add('info');
        errorBox.textContent = data.message;
      } catch (error) {
        errorBox.classList.remove('info');
        errorBox.textContent = error.message || 'Could not send the link.';
      } finally {
        submit.disabled = false;
        submit.textContent = submitLabel();
      }
      return;
    }

    const payload = {
      action: authMode,
      email: $('#authEmail').value.trim(),
      password: $('#authPassword').value
    };

    if (authMode === 'register') {
      payload.display_name = $('#authName').value.trim();
    }

    try {
      const data = await api('api/auth.php', payload);

      currentUser = data.user || null;
      mailReady = Boolean(data.mail_ready);
      updateAccountDisplay();
      await loadSettings();
      loadUsage();
      closeAccount();

      const claimed = Number(data.claimed_conversations || 0);
      const moved = claimed ? ` ${claimed} guest conversation${claimed === 1 ? '' : 's'} moved to your account.` : '';
      showToast(
        authMode === 'register'
          ? `Account created.${moved}${mailReady ? ' Check your inbox to confirm your email.' : ''}`
          : `Signed in.${moved}`
      );

      await refreshHistory();

      const activeId = localStorage.getItem('synapse_active_conversation');

      if (activeId && conversations.some(c => c.id === activeId)) {
        await loadConversation(activeId);
      } else if (conversations.length) {
        await loadConversation(conversations[0].id);
      } else {
        currentConversationId = null;
        resetView();
      }
    } catch (error) {
      errorBox.textContent = error.message || 'Authentication failed.';
    } finally {
      submit.disabled = false;
      submit.textContent = submitLabel();
    }
  }

  async function logout() {
    if (!window.confirm('Sign out of your Synapse account? Your server conversations will remain saved to your account.')) {
      return;
    }

    try {
      await api('api/auth.php', { action: 'logout' });

      currentUser = null;
      currentConversationId = null;
      localStorage.removeItem('synapse_active_conversation');

      updateAccountDisplay();
      await loadSettings();
      loadUsage();
      resetView();
      await refreshHistory();
      closeAccount();
      showToast('You have signed out.');
    } catch (error) {
      showToast(error.message || 'Could not sign out.');
    }
  }

  async function restoreLastConversation() {
    const activeId = localStorage.getItem('synapse_active_conversation');

    if (activeId && conversations.some(c => c.id === activeId)) {
      await loadConversation(activeId);
      return;
    }

    if (conversations.length) {
      await loadConversation(conversations[0].id);
      return;
    }

    currentConversationId = null;
    resetView();
  }

  async function initialise() {
    try {
      database = await openDatabase();
    } catch (error) {
      console.warn('IndexedDB unavailable:', error);
    }

    try {
      await initialiseIdentity();
      await loadSettings();
      await refreshHistory();
      await restoreLastConversation();
      loadUsage();
    } catch (error) {
      console.error('Synapse initialisation failed:', error);
      showToast('Could not connect to Synapse. Please refresh.');
    }

    updateControls();
  }

  sendButton.addEventListener('click', () => (busy ? stopGenerating() : send()));

  // Copy buttons on code blocks (rendered as HTML, so handled by delegation).
  messages.addEventListener('click', async event => {
    const button = event.target.closest('[data-copy-code]');
    if (!button) return;

    const code = button.closest('.code-block')?.querySelector('code');
    if (code && await copyText(code.textContent)) {
      button.textContent = 'Copied';
      setTimeout(() => { button.textContent = 'Copy'; }, 1500);
    } else {
      showToast('Could not copy.');
    }
  });

  prompt.addEventListener('input', updateControls);

  prompt.addEventListener('keydown', event => {
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault();
      send();
    }
  });

  $('#clearChat').addEventListener('click', newChat);

  document.querySelectorAll('.nav-item[data-page]').forEach(button => {
    button.addEventListener('click', () => showPage(button.dataset.page));
  });

  document.querySelectorAll('[data-explore-prompt]').forEach(button => {
    button.addEventListener('click', () => {
      const promptText = button.dataset.explorePrompt;
      showPage('chat');
      send(promptText);
    });
  });

  $('#libraryNewChat').addEventListener('click', async () => {
    await newChat();
    showPage('chat');
  });

  document.querySelectorAll('.suggestion').forEach(button => {
    button.addEventListener('click', () => send(button.dataset.prompt));
  });

  $('#historyToggle').addEventListener('click', () => {
    const panel = $('#historyPanel');
    panel.classList.toggle('open');
    panel.setAttribute('aria-hidden', String(!panel.classList.contains('open')));
  });

  $('#closeHistory').addEventListener('click', () => {
    $('#historyPanel').classList.remove('open');
    $('#historyPanel').setAttribute('aria-hidden', 'true');
  });

  $('#themeSelect').addEventListener('change', () => saveSettings(true));
  $('#responseLength').addEventListener('change', () => saveSettings(true));
  $('#responseTone').addEventListener('change', () => saveSettings(true));
  $('#memoryEnabled').addEventListener('change', () => saveSettings(true));
  $('#customInstructions').addEventListener('input', () => {
    $('#instructionCount').textContent = String($('#customInstructions').value.length);
  });
  $('#customInstructions').addEventListener('blur', () => saveSettings(true));

  $('#resetSettings').addEventListener('click', async () => {
    settings = { ...defaultSettings };
    renderSettings();
    await saveSettings(true);
    showToast('Settings reset to defaults.');
  });

  $('#settingsAccountButton').addEventListener('click', openAccount);

  $('#accountButton')?.addEventListener('click', openAccount);
  $('#accountLabel').addEventListener('click', openAccount);
  $('#closeAccount').addEventListener('click', closeAccount);
  $('#forgotLink').addEventListener('click', () => {
    setAuthMode('forgot');
    $('#authEmail').focus();
  });
  $('#resendVerify').addEventListener('click', async () => {
    const button = $('#resendVerify');
    button.disabled = true;
    try {
      const data = await api('api/auth.php', { action: 'resend_verification' });
      showToast(data.message || 'Confirmation email sent.');
    } catch (error) {
      showToast(error.message || 'Could not send the email.');
    } finally {
      button.disabled = false;
    }
  });
  $('#shareButton').addEventListener('click', openShare);
  $('#closeShare').addEventListener('click', closeShare);
  $('#createShare').addEventListener('click', () => updateShare('share'));
  $('#stopShare').addEventListener('click', () => updateShare('unshare'));
  $('#copyShareUrl').addEventListener('click', async () => {
    if (await copyText($('#shareUrl').value)) showToast('Link copied.');
  });
  $('#exportMarkdown').addEventListener('click', exportMarkdown);
  $('#exportPdf').addEventListener('click', exportPdf);
  $('#shareModal').addEventListener('click', event => {
    if (event.target === $('#shareModal')) closeShare();
  });
  $('#logoutButton').addEventListener('click', logout);
  $('#authForm').addEventListener('submit', submitAuth);

  document.querySelectorAll('.auth-tab').forEach(tab => {
    tab.addEventListener('click', () => setAuthMode(tab.dataset.authMode));
  });

  $('#accountModal').addEventListener('click', event => {
    if (event.target === $('#accountModal')) closeAccount();
  });

  document.addEventListener('keydown', event => {
    if (event.key === 'Escape') {
      closeShare();
      closeAccount();
      $('#historyPanel').classList.remove('open');
      $('#historyPanel').setAttribute('aria-hidden', 'true');
    }

    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      prompt.focus();
    }
  });

  applyTheme(localStorage.getItem('synapse_theme') || 'light', false);

  setAuthMode('login');

  const savedPage = localStorage.getItem('synapse_active_page');
  showPage(['chat', 'explore', 'library', 'settings'].includes(savedPage) ? savedPage : 'chat');

  initialise();
})();
