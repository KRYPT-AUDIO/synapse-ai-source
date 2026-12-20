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

  /* ---------- Markdown ----------
     A small renderer for the markdown chat models write. Every piece of text
     is escaped before any tag is added, so model output can never inject HTML.
     It copes with unfinished input (an open code fence mid-stream). */

  function renderInline(text) {
    const codeSpans = [];
    let output = text.replace(/`([^`\n]+)`/g, (_, code) => {
      codeSpans.push(`<code>${esc(code)}</code>`);
      return `\u0000${codeSpans.length - 1}\u0000`;
    });

    output = esc(output);
    output = output.replace(
      /\[([^\]\n]+)\]\((https?:\/\/[^\s)]+|mailto:[^\s)]+)\)/g,
      '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>'
    );
    output = output.replace(
      /(^|[\s(])(https?:\/\/[^\s<)]+[^\s<).,;:!?'"])/g,
      '$1<a href="$2" target="_blank" rel="noopener noreferrer">$2</a>'
    );
    output = output.replace(/\*\*(?=\S)([\s\S]*?\S)\*\*/g, '<strong>$1</strong>');
    output = output.replace(/__(?=\S)([\s\S]*?\S)__/g, '<strong>$1</strong>');
    output = output.replace(/(^|[^*\w])\*(?=\S)([^*\n]*?\S)\*(?!\*)/g, '$1<em>$2</em>');
    output = output.replace(/(^|[^_\w])_(?=\S)([^_\n]*?\S)_(?![_\w])/g, '$1<em>$2</em>');
    output = output.replace(/~~(?=\S)([\s\S]*?\S)~~/g, '<del>$1</del>');

    return output.replace(/\u0000(\d+)\u0000/g, (_, index) => codeSpans[Number(index)]);
  }

  const keywordPattern = new RegExp('^(?:' + [
    'abstract', 'and', 'as', 'async', 'await', 'break', 'case', 'catch', 'class', 'const',
    'continue', 'def', 'default', 'del', 'do', 'echo', 'elif', 'else', 'enum', 'except',
    'export', 'extends', 'false', 'False', 'final', 'finally', 'fn', 'for', 'foreach',
    'from', 'func', 'function', 'global', 'go', 'if', 'impl', 'implements', 'import', 'in',
    'interface', 'is', 'lambda', 'let', 'match', 'mut', 'new', 'nil', 'None', 'not', 'null',
    'or', 'package', 'pass', 'private', 'protected', 'pub', 'public', 'raise', 'readonly',
    'require', 'return', 'self', 'static', 'struct', 'super', 'switch', 'this', 'throw',
    'true', 'True', 'try', 'type', 'typeof', 'undefined', 'use', 'var', 'void', 'while',
    'with', 'yield', 'SELECT', 'FROM', 'WHERE', 'INSERT', 'INTO', 'VALUES', 'UPDATE', 'SET',
    'DELETE', 'CREATE', 'TABLE', 'JOIN', 'ON', 'ORDER', 'BY', 'GROUP', 'LIMIT', 'AND', 'OR', 'NOT'
  ].join('|') + ')$');

  // Comments, strings, numbers and words, in that order of priority.
  const tokenPattern = /(\/\*[\s\S]*?(?:\*\/|$)|\/\/[^\n]*|<!--[\s\S]*?(?:-->|$)|#[^\n]*|--[^\n]*)|("(?:\\.|[^"\\\n])*"?|'(?:\\.|[^'\\\n])*'?|`(?:\\.|[^`\\])*`?)|(\b\d+(?:\.\d+)?\b)|([A-Za-z_$][\w$]*)/g;
  const hashCommentLanguages = /^(py|python|sh|bash|shell|zsh|rb|ruby|r|yaml|yml|toml|ini|conf|perl|php|dockerfile|makefile)$/i;
  const dashCommentLanguages = /^(sql|lua|haskell|hs)$/i;

  function highlightCode(code, language) {
    const allowHash = hashCommentLanguages.test(language);
    const allowDash = dashCommentLanguages.test(language);
    let output = '';
    let last = 0;

    code.replace(tokenPattern, (match, comment, string, number, word, offset) => {
      let className = '';

      if (comment) {
        const isHash = match.startsWith('#');
        const isDash = match.startsWith('--');
        if ((isHash && !allowHash) || (isDash && !allowDash)) return match;
        className = 'tok-comment';
      } else if (string) {
        className = 'tok-string';
      } else if (number) {
        className = 'tok-number';
      } else if (word && keywordPattern.test(word)) {
        className = 'tok-keyword';
      } else {
        return match;
      }

      output += esc(code.slice(last, offset)) + `<span class="${className}">${esc(match)}</span>`;
      last = offset + match.length;
      return match;
    });

    return output + esc(code.slice(last));
  }

  function renderCodeBlock(code, language) {
    const label = language ? esc(language) : 'code';
    return `<div class="code-block">
      <div class="code-head">
        <span class="code-language">${label}</span>
        <button type="button" class="code-copy" data-copy-code>Copy</button>
      </div>
      <pre><code>${highlightCode(code, language)}</code></pre>
    </div>`;
  }

  function renderList(lines) {
    // Each line: { indent, ordered, text, start }. Nesting follows indentation.
    let html = '';
    const stack = [];

    lines.forEach(line => {
      while (stack.length && line.indent < stack[stack.length - 1].indent) {
        html += `</li></${stack.pop().tag}>`;
      }

      const top = stack[stack.length - 1];
      const tag = line.ordered ? 'ol' : 'ul';

      if (!top || line.indent > top.indent) {
        const start = line.ordered && line.start !== 1 ? ` start="${line.start}"` : '';
        html += `<${tag}${start}>`;
        stack.push({ indent: line.indent, tag });
      } else {
        html += '</li>';
      }

      html += `<li>${renderInline(line.text)}`;
    });

    while (stack.length) html += `</li></${stack.pop().tag}>`;
    return html;
  }

  function renderTable(rows) {
    const cells = row => row.trim().replace(/^\||\|$/g, '').split('|').map(cell => cell.trim());
    const header = cells(rows[0]);
    const body = rows.slice(2).map(cells);

    return `<div class="table-wrap"><table>
      <thead><tr>${header.map(cell => `<th>${renderInline(cell)}</th>`).join('')}</tr></thead>
      <tbody>${body.map(row => `<tr>${header.map((_, i) => `<td>${renderInline(row[i] || '')}</td>`).join('')}</tr>`).join('')}</tbody>
    </table></div>`;
  }

  function renderMarkdown(source) {
    const lines = String(source).replace(/\r\n?/g, '\n').split('\n');
    const listItem = /^(\s*)([-*+]|(\d+)[.)])\s+(.*)$/;
    const tableDivider = /^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/;
    const tableStart = index => lines[index].includes('|') && index + 1 < lines.length && tableDivider.test(lines[index + 1]);
    let html = '';
    let i = 0;

    while (i < lines.length) {
      const line = lines[i];

      const fence = line.match(/^\s*(```|~~~)\s*([\w+#.-]*)/);
      if (fence) {
        const code = [];
        i++;
        while (i < lines.length && !lines[i].trim().startsWith(fence[1])) code.push(lines[i++]);
        i++;
        html += renderCodeBlock(code.join('\n'), fence[2]);
        continue;
      }

      if (!line.trim()) {
        i++;
        continue;
      }

      const heading = line.match(/^(#{1,6})\s+(.*?)\s*#*$/);
      if (heading) {
        const level = Math.min(heading[1].length + 2, 6);
        html += `<h${level}>${renderInline(heading[2])}</h${level}>`;
        i++;
        continue;
      }

      if (/^\s*([-*_])(\s*\1){2,}\s*$/.test(line)) {
        html += '<hr>';
        i++;
        continue;
      }

      if (/^\s*>/.test(line)) {
        const quote = [];
        while (i < lines.length && /^\s*>/.test(lines[i])) {
          quote.push(lines[i++].replace(/^\s*>\s?/, ''));
        }
        html += `<blockquote>${renderMarkdown(quote.join('\n'))}</blockquote>`;
        continue;
      }

      if (tableStart(i)) {
        const rows = [];
        while (i < lines.length && lines[i].includes('|')) rows.push(lines[i++]);
        html += renderTable(rows);
        continue;
      }

      if (listItem.test(line)) {
        const items = [];
        while (i < lines.length) {
          const match = lines[i].match(listItem);
          if (match) {
            items.push({
              indent: match[1].replace(/\t/g, '    ').length,
              ordered: Boolean(match[3]),
              start: Number(match[3] || 1),
              text: match[4]
            });
            i++;
          } else if (lines[i].trim() && /^\s{2,}/.test(lines[i]) && items.length) {
            // A wrapped continuation line belongs to the previous item.
            items[items.length - 1].text += ' ' + lines[i++].trim();
          } else {
            break;
          }
        }
        html += renderList(items);
        continue;
      }

      const paragraph = [];
      while (
        i < lines.length &&
        lines[i].trim() &&
        !/^\s*(```|~~~|>|#{1,6}\s)/.test(lines[i]) &&
        !listItem.test(lines[i]) &&
        !tableStart(i)
      ) {
        paragraph.push(lines[i++]);
      }
      if (!paragraph.length) paragraph.push(lines[i++]); // Always make progress.
      html +=`<p>${paragraph.map(renderInline).join('<br>')}</p>`;
    }

    return html;
  }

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
        <div class="message-content"></div>
        <div class="message-actions"></div>
      </div>`;

    element.dataset.role = role;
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
      content.innerHTML = '<span class="typing"><i></i><i></i><i></i></span>';
    } else if (element.dataset.role === 'assistant') {
      content.innerHTML = renderMarkdown(text);
    } else {
      content.innerHTML = renderPlain(text);
    }
  }

  const icons = {
    copy: '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h8"/></svg>',
    check: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5L20 7"/></svg>',
    regenerate: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/></svg>',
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
    sendButton.disabled = !busy && !prompt.value.trim();
    sendButton.classList.toggle('stop', busy);
    sendButton.setAttribute('aria-label', busy ? 'Stop generating' : 'Send message');
    sendButton.title = busy ? 'Stop generating' : '';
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
      throw new Error(data.error || `Request failed (${response.status})`);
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
  async function generate({ action = 'send', message = '' }) {
    if (busy) return;

    const value = message.trim();
    if (action !== 'regenerate' && !value) return;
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
        appendMessage('user', value);
        turns.push({ role: 'user', content: value });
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
          mode: modelMode()
        }, controller.signal, event => {
          if (event.type === 'delta') {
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
        setMessageText(pending, reply);
        if (finalData) {
          applyStats(pending, finalData);
          applyModelLabel(pending, finalData);
        }
        if (stopped) pending.classList.add('stopped');
        turns.push({ role: 'assistant', content: reply });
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

      appendMessage('error', error.message || 'Something went wrong. Please try again.');
      showToast('Message could not be sent');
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

    const value = (text ?? prompt.value).trim();
    if (!value) return;

    prompt.value = '';
    updateControls();
    generate({ action: 'send', message: value });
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
