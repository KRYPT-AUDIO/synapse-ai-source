(() => {
  'use strict';

  const $ = selector => document.querySelector(selector);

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

  function formatText(text) {
    let output = esc(text);
    output = output.replace(/```([\s\S]*?)```/g, '<pre><code>$1</code></pre>');
    output = output.replace(/`([^`]+)`/g, '<code>$1</code>');
    output = output.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>');
    output = output.replace(/\*(.*?)\*/g, '<em>$1</em>');
    output = output.replace(/\n/g, '<br>');
    return output;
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

  function appendMessage(role, text, pending = false) {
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
            ${role === 'assistant' ? '<button type="button" class="message-time" aria-label="Show response performance" aria-expanded="false" hidden>--</button>' : ''}
          </div>
          ${role === 'assistant' ? `
            <div class="message-stats" hidden>
              <div class="message-stats-heading">Performance details</div>
              <div class="message-stats-row"><span>Total request</span><strong data-stat="total">--</strong></div>
              <div class="message-stats-row"><span>Model loading</span><strong data-stat="load">--</strong></div>
              <div class="message-stats-row"><span>Prompt processing</span><strong data-stat="prompt">--</strong></div>
              <div class="message-stats-row"><span>Answer generation</span><strong data-stat="generation">--</strong></div>
              <div class="message-stats-row"><span>Input tokens</span><strong data-stat="input">--</strong></div>
              <div class="message-stats-row"><span>Output tokens</span><strong data-stat="output">--</strong></div>
              <div class="message-stats-row"><span>Generation speed</span><strong data-stat="speed">--</strong></div>
            </div>` : ''}
        </div>
        <div class="message-content">${
          pending
            ? '<span class="typing"><i></i><i></i><i></i></span>'
            : formatText(text)
        }</div>
      </div>`;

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
    scrollBottom();
    return element;
  }

  function scrollBottom() {
    $('#chatArea').scrollTo({
      top: $('#chatArea').scrollHeight,
      behavior: 'smooth'
    });
  }

  function resize() {
    prompt.style.height = 'auto';
    prompt.style.height = Math.min(prompt.scrollHeight, 180) + 'px';
  }

  function updateControls() {
    const length = prompt.value.length;
    charCount.textContent = `${length.toLocaleString()} / 12000`;
    sendButton.disabled = busy || !prompt.value.trim();
    sendButton.classList.toggle('loading', busy);
    resize();
  }

  function renderMessages(items) {
    messages.innerHTML = '';
    turns = [];

    if (!items || !items.length) {
      welcome.hidden = false;
      return;
    }

    welcome.hidden = true;

    items.forEach(item => {
      if (!['user', 'assistant'].includes(item.role)) return;
      turns.push({ role: item.role, content: item.content });
      appendMessage(item.role, item.content);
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
    updateAccountDisplay();
  }

  function updateAccountDisplay() {
    const button = $('#accountButton');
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
    ].filter(item => item.element);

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

  async function newChat() {
    if (busy) return;

    showPage('chat');

    try {
      await createConversation();
    } catch (error) {
      showToast(error.message || 'Could not create a conversation.');
    }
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

  async function send(text) {
    if (busy) return;

    const value = (text ?? prompt.value).trim();
    if (!value) return;

    busy = true;
    prompt.value = '';
    updateControls();

    try {
      if (!currentConversationId) {
        const created = await api('api/conversations.php', { action: 'create' });
        currentConversationId = created.conversation_id;
        localStorage.setItem('synapse_active_conversation', currentConversationId);
      }

      const conversationId = currentConversationId;

      appendMessage('user', value);
      turns.push({ role: 'user', content: value });

      cacheConversation({
        id: conversationId,
        title: value.replace(/\s+/g, ' ').slice(0, 65),
        messages: turns
      });

      const pending = appendMessage('assistant', '', true);

      const data = await api('api/chat.php', {
        message: value,
        conversation_id: conversationId,
        preferences: settings
      });

      if (data.conversation_id) {
        currentConversationId = data.conversation_id;
        localStorage.setItem('synapse_active_conversation', currentConversationId);
      }

      pending.classList.remove('pending');
      pending.querySelector('.message-content').innerHTML = formatText(data.reply);

      const timing = pending.querySelector('.message-time');
      const generationTime = Number(data.generation_time_ms);

      if (timing && Number.isFinite(generationTime) && generationTime >= 0) {
        const stats = data.ollama_stats || {};
        const panel = pending.querySelector('.message-stats');

        timing.textContent = `${(generationTime / 1000).toFixed(2)}s`;
        timing.hidden = false;

        if (panel) {
          const values = {
            total: `${(generationTime / 1000).toFixed(2)}s`,
            load: `${Number(stats.load_ms || 0).toFixed(2)} ms`,
            prompt: `${Number(stats.prompt_eval_ms || 0).toFixed(2)} ms`,
            generation: `${Number(stats.generation_ms || 0).toFixed(2)} ms`,
            input: Number(stats.prompt_tokens || 0).toLocaleString(),
            output: Number(stats.generated_tokens || 0).toLocaleString(),
            speed: `${Number(stats.tokens_per_second || 0).toFixed(2)} tokens/s`
          };

          Object.entries(values).forEach(([key, value]) => {
            const field = panel.querySelector(`[data-stat="${key}"]`);
            if (field) field.textContent = value;
          });
        }
      }

      turns.push({ role: 'assistant', content: data.reply });

      cacheConversation({
        id: currentConversationId,
        title: conversations.find(c => c.id === currentConversationId)?.title ||
          value.replace(/\s+/g, ' ').slice(0, 65),
        messages: turns
      });

      await refreshHistory();
      scrollBottom();
    } catch (error) {
      const pending = messages.querySelector('.message.pending');
      if (pending) pending.remove();

      appendMessage('error', error.message || 'Something went wrong. Please try again.');
      showToast('Message could not be sent');
    } finally {
      busy = false;
      updateControls();
      prompt.focus();
    }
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

    document.querySelectorAll('.auth-tab').forEach(tab => {
      tab.classList.toggle('active', tab.dataset.authMode === mode);
    });

    $('#authName').hidden = !registering;
    $('#nameLabel').hidden = !registering;
    $('#authName').required = registering;
    $('#authPassword').autocomplete = registering ? 'new-password' : 'current-password';
    $('#authPassword').placeholder = registering ? 'At least 10 characters' : 'Your password';
    $('#authSubmit').textContent = registering ? 'Create account' : 'Sign in';
    if ($('#authTitle')) $('#authTitle').textContent = registering ? 'Create your account' : 'Welcome back';
    $('#accountDescription').textContent = registering
      ? 'Your guest conversations will be added to your new account.'
      : 'Sign in to access your saved conversations.';
    $('#authError').textContent = '';
  }

  async function submitAuth(event) {
    event.preventDefault();

    const submit = $('#authSubmit');
    const errorBox = $('#authError');
    errorBox.textContent = '';
    submit.disabled = true;
    submit.textContent = 'Please wait...';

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
      updateAccountDisplay();
      await loadSettings();
      closeAccount();

      const claimed = Number(data.claimed_conversations || 0);
      showToast(
        authMode === 'register'
          ? `Account created. ${claimed} guest conversation(s) transferred.`
          : `Signed in. ${claimed} guest conversation(s) transferred.`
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
      submit.textContent = authMode === 'register' ? 'Create account' : 'Sign in';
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
    } catch (error) {
      console.error('Synapse initialisation failed:', error);
      showToast('Could not connect to Synapse. Please refresh.');
    }

    updateControls();
  }

  sendButton.addEventListener('click', () => send());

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
