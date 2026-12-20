/* Synapse AI — admin page. */
(() => {
  'use strict';

  const $ = selector => document.querySelector(selector);
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
  const number = value => Number(value || 0).toLocaleString();
  const toast = $('#toast');

  function showToast(text) {
    toast.textContent = text;
    toast.classList.add('show');
    setTimeout(() => toast.classList.remove('show'), 3200);
  }

  async function api(payload) {
    const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
    const device = localStorage.getItem('synapse_device_token');
    if (device) headers['X-Device-Token'] = device;

    const response = await fetch('api/admin.php', {
      method: 'POST', credentials: 'same-origin', headers, body: JSON.stringify(payload)
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok || data.error) throw new Error(data.error || `Request failed (${response.status})`);
    return data;
  }

  function when(value) {
    if (!value) return '—';
    const date = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return esc(value);
    const days = Math.floor((Date.now() - date.getTime()) / 86400000);
    if (days <= 0) return 'Today';
    if (days === 1) return 'Yesterday';
    if (days < 30) return `${days} days ago`;
    return date.toLocaleDateString();
  }

  function stat(label, value, hint = '') {
    return `<div class="admin-stat"><span>${esc(label)}</span><b>${esc(value)}</b>${hint ? `<small>${esc(hint)}</small>` : ''}</div>`;
  }

  /* ---------- Overview ---------- */

  async function loadOverview() {
    const data = await api({ action: 'overview' });
    const t = data.totals;
    $('#overviewStats').innerHTML = [
      stat('Users', number(t.users), `${number(t.new_users_7d)} new this week`),
      stat('Messages today', number(t.messages_today), `${number(t.messages_7d)} this week`),
      stat('Active this week', number(t.active_users_7d), `plus ${number(t.active_guests_7d)} guest${t.active_guests_7d === 1 ? '' : 's'}`),
      stat('Conversations', number(t.conversations)),
      stat('Shared links', number(t.shared_links)),
      stat('Files this week', number(t.files_7d))
    ].join('');

    const max = Math.max(1, ...data.days.map(d => d.messages));
    $('#overviewChart').innerHTML = data.days.map(d => {
      const label = new Date(d.day + 'T12:00:00').toLocaleDateString([], { weekday: 'short', day: 'numeric' });
      return `<div class="admin-bar" title="${esc(label)}: ${number(d.messages)} messages">
        <span class="admin-bar-track">
          <span class="admin-bar-value">${d.messages ? number(d.messages) : ''}</span>
          <i data-height="${Math.round((d.messages / max) * 100)}"></i>
        </span>
        <span class="admin-bar-label">${esc(label)}</span>
      </div>`;
    }).join('');
    // Heights are set here: the page's security policy blocks inline style attributes.
    document.querySelectorAll('#overviewChart [data-height]').forEach(bar => { bar.style.height = `${bar.dataset.height}%`; });

    $('#overviewModels').innerHTML = `<thead><tr><th>Model</th><th>Replies</th><th>Tokens in</th><th>Tokens out</th></tr></thead><tbody>` +
      (data.models.length ? data.models.map(m => `<tr><td>${esc(m.model)}</td><td>${number(m.replies)}</td><td>${number(m.prompt_tokens)}</td><td>${number(m.completion_tokens)}</td></tr>`).join('')
        : '<tr><td colspan="4">No replies this week.</td></tr>') + '</tbody>';
  }

  /* ---------- Users ---------- */

  let plans = [];

  async function loadUsers() {
    if (!plans.length) plans = (await api({ action: 'plans' })).plans;
    const data = await api({ action: 'users', query: $('#userSearch').value });
    const options = code => plans.map(p => `<option value="${esc(p.code)}"${p.name === code ? ' selected' : ''}>${esc(p.name)}</option>`).join('');

    $('#usersTable').innerHTML = `<thead><tr><th>User</th><th>Plan</th><th>Messages (7 days)</th><th>Chats</th><th>Last active</th><th>Joined</th></tr></thead><tbody>` +
      (data.users.length ? data.users.map(u => `<tr>
        <td><b>${esc(u.name || '—')}</b><br><small>${esc(u.email)} · #${u.id}</small></td>
        <td><select class="settings-select admin-plan-select" data-user="${u.id}" aria-label="Plan for ${esc(u.email)}">${options(u.plan)}</select></td>
        <td>${number(u.messages_7d)}</td>
        <td>${number(u.conversations)}</td>
        <td>${when(u.last_active)}</td>
        <td>${when(u.created_at)}</td>
      </tr>`).join('') : '<tr><td colspan="6">No users match.</td></tr>') + '</tbody>';
  }

  document.addEventListener('change', async event => {
    const select = event.target.closest('.admin-plan-select');
    if (!select) return;
    select.disabled = true;
    try {
      await api({ action: 'set_plan', user_id: Number(select.dataset.user), plan: select.value });
      showToast(`Plan changed to ${select.options[select.selectedIndex].text}.`);
    } catch (error) {
      showToast(error.message);
      loadUsers();
    } finally {
      select.disabled = false;
    }
  });

  let searchTimer = 0;
  $('#userSearch').addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => loadUsers().catch(error => showToast(error.message)), 250);
  });

  /* ---------- Providers ---------- */

  async function loadProviders() {
    const data = await api({ action: 'providers' });
    $('#servicesList').innerHTML = data.services.map(s =>
      s.label === 'Email'
        ? stat(s.label, s.ok ? 'Sending' : 'Log only', s.detail)
        : stat(s.label, s.ok ? 'Running' : 'Down', s.ok ? `${s.ms} ms` : s.detail)).join('');

    $('#providersTable').innerHTML = `<thead><tr><th>Provider</th><th>Status</th><th>Replies (7 days)</th><th>Last used</th><th></th></tr></thead><tbody>` +
      data.providers.map(p => {
        const status = !p.has_key ? 'No API key'
          : !p.enabled ? 'Switched off'
          : p.resting_seconds ? `Resting ${Math.ceil(p.resting_seconds / 60)} min after errors`
          : 'Ready';
        return `<tr>
          <td><b>${esc(p.label)}</b></td>
          <td><span class="admin-dot ${status === 'Ready' ? 'ok' : 'off'}"></span>${esc(status)}</td>
          <td>${number(p.replies_7d)}</td>
          <td>${when(p.last_used)}</td>
          <td><button type="button" class="pill-button admin-test" data-provider="${esc(p.id)}">Test</button></td>
        </tr>`;
      }).join('') + '</tbody>';

    const s = data.settings;
    $('#providerNote').textContent = `Settings file: ${s.config_file}. Free models only: ${s.free_only ? 'yes' : 'no'}. Local model as last resort: ${s.local_fallback ? 'yes' : 'no'}.`;
  }

  document.addEventListener('click', async event => {
    const button = event.target.closest('.admin-test');
    if (!button) return;
    button.disabled = true;
    button.textContent = 'Testing…';
    try {
      const { result } = await api({ action: 'test_provider', provider: button.dataset.provider });
      showToast(`${result.label}: ${result.detail}${result.ms ? ` (${result.ms} ms)` : ''}`);
    } catch (error) {
      showToast(error.message);
    } finally {
      button.disabled = false;
      button.textContent = 'Test';
    }
  });

  /* ---------- Plans ---------- */

  function renderPlans() {
    $('#plansList').innerHTML = plans.map(p => `
      <form class="settings-card admin-plan" data-plan="${esc(p.code)}">
        <div class="plan-card-head"><b>${esc(p.name)}</b><span class="plan-price">${p.price_pence ? `£${(p.price_pence / 100).toFixed(2)}/month` : 'Free'} · ${number(p.subscribers)} on it</span></div>
        <label>Description<input name="description" maxlength="300" value="${esc(p.description || '')}"></label>
        <div class="admin-plan-fields">
          <label>Messages<input name="messages" type="number" min="0" inputmode="numeric" value="${p.messages ?? ''}" placeholder="Unlimited"></label>
          <label>Every (hours)<input name="window_hours" type="number" min="1" max="168" inputmode="numeric" value="${p.window_hours}"></label>
          <label>Smart a day<input name="smart_per_day" type="number" min="0" inputmode="numeric" value="${p.smart_per_day}"></label>
        </div>
        <button type="submit" class="pill-button primary">Save ${esc(p.name)}</button>
      </form>`).join('');
  }

  async function loadPlans() {
    plans = (await api({ action: 'plans' })).plans;
    renderPlans();
  }

  document.addEventListener('submit', async event => {
    const form = event.target.closest('.admin-plan');
    if (!form) return;
    event.preventDefault();
    const fields = Object.fromEntries(new FormData(form));
    try {
      plans = (await api({ action: 'update_plan', plan: form.dataset.plan, ...fields })).plans;
      renderPlans();
      showToast('Plan saved. New limits apply straight away.');
    } catch (error) {
      showToast(error.message);
    }
  });

  /* ---------- Tabs ---------- */

  const loaders = { overview: loadOverview, users: loadUsers, providers: loadProviders, plans: loadPlans };

  function showTab(name) {
    document.querySelectorAll('[data-tab]').forEach(tab => {
      const active = tab.dataset.tab === name;
      tab.classList.toggle('primary', active);
      tab.setAttribute('aria-selected', String(active));
    });
    document.querySelectorAll('[data-panel]').forEach(panel => { panel.hidden = panel.dataset.panel !== name; });
    loaders[name]().catch(error => showToast(error.message));
    history.replaceState(null, '', `#${name}`);
  }

  document.querySelectorAll('[data-tab]').forEach(tab => tab.addEventListener('click', () => showTab(tab.dataset.tab)));
  showTab(loaders[location.hash.slice(1)] ? location.hash.slice(1) : 'overview');
})();
