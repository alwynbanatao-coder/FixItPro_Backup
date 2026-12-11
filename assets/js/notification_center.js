(() => {
  'use strict';
  const cfg = window.FIXITPRO_NOTIFICATIONS, button = document.getElementById('notifBtn');
  if (!cfg || !button) return;
  let lastId = Number(cfg.latest_id), sequence = 0, applied = 0, opening = false, acknowledging = false, polling = false, stopped = false, timer = null, lastPollTime = Date.now();
  const api = `${window.APP_BASE_URL || ''}/api/notify.php`;
  const chatUnreadApi = `${window.APP_BASE_URL || ''}/api/chat.php?action=unread_count`;
  const isOnline = () => typeof navigator === 'undefined' || navigator.onLine !== false;
  const escapeHtml = typeof window.escapeHtml === 'function'
    ? window.escapeHtml
    : s => String(s ?? '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
  const safeUrl = url => { try { const parsed = new URL(url, location.origin); return parsed.origin === location.origin ? parsed.pathname + parsed.search + parsed.hash : '#'; } catch (_) { return '#'; } };

  // Multi-tab / cross-window instant notification badge synchronization
  const syncChannel = typeof BroadcastChannel !== 'undefined' ? new BroadcastChannel('fixitpro_notif_sync') : null;
  function syncBadge(unreadCount, newLatestId) {
    const unreadNum = Math.max(0, Number(unreadCount) || 0);
    const badge = document.getElementById('notifBadge');
    if (badge) {
      badge.textContent = String(unreadNum);
      badge.style.display = unreadNum > 0 ? 'inline-flex' : 'none';
    }
    if (Number(newLatestId) > lastId) lastId = Number(newLatestId);
    window.dispatchEvent(new CustomEvent('notificationsRefreshed', { detail: { unread: unreadNum, latest_id: lastId } }));
  }
  function broadcastUpdate(unreadCount, newLatestId) {
    const unreadNum = Math.max(0, Number(unreadCount) || 0);
    const lid = Number(newLatestId) || 0;
    if (syncChannel) {
      try { syncChannel.postMessage({ type: 'sync', unread: unreadNum, latest_id: lid }); } catch (_) {}
    }
    if (typeof localStorage !== 'undefined') {
      try {
        localStorage.setItem('fixitpro_notif_state', Date.now() + ':' + unreadNum + ':' + lid);
      } catch (_) {}
    }
  }
  if (syncChannel) {
    syncChannel.onmessage = e => {
      if (e?.data?.type === 'sync') syncBadge(e.data.unread, e.data.latest_id);
    };
  }
  if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
    window.addEventListener('storage', e => {
      if (e.key === 'fixitpro_notif_state' && e.newValue) {
        const parts = e.newValue.split(':');
        if (parts.length >= 3) syncBadge(parts[1], parts[2]);
      }
    });
  }

  function update(data, serial, announce = false, broadcast = true) {
    if (stopped || serial < applied || !data || data.success !== true) return;
    applied = serial;
    const badge = document.getElementById('notifBadge');
    if (badge) {
      badge.textContent = String(data.unread);
      badge.style.display = Number(data.unread) ? 'inline-flex' : 'none';
    }
    const fresh = (data.notifications || []).filter(n => Number(n.id) > lastId && Number(n.is_read) === 0);
    lastId = Math.max(lastId, Number(data.latest_id) || 0);
    window.dispatchEvent(new CustomEvent('notificationsRefreshed', { detail: data }));
    if (broadcast) {
      broadcastUpdate(data.unread, data.latest_id);
    }
    if (announce && fresh.length) {
      if (typeof Audio !== 'undefined') {
        try {
          const audio = new Audio(`${window.APP_BASE_URL || ''}/assets/sounds/notification.mp3`);
          audio.volume = 0.5;
          audio.play().catch(() => {});
        } catch (_) {}
      }
      if (window.FixItToast) {
        const newest = fresh[0];
        const toast = window.FixItToast.show({ type: 'info', title: newest.title, message: newest.message || '', duration: 8000 });
        const content = toast.querySelector('.fixit-toast-content'), existing = content?.querySelector?.('.notification-toast-link');
        const link = existing || document.createElement('a');
        link.className = 'notification-toast-link';
        link.href = safeUrl(newest.url);
        link.textContent = 'Open';
        link.style.cssText = 'display:inline-block;margin-top:.35rem;text-decoration:underline';
        if (!existing) content?.appendChild(link);
      }
    }
  }

  async function request(options = {}) {
    const serial = ++sequence, controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 12000);
    lastPollTime = Date.now();
    try {
      const response = await fetch(api, { ...options, credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
      const data = await response.json();
      if (!response.ok || data.success !== true) {
        if (response.status === 401) stopped = true;
        throw new Error('Notifications could not be confirmed.');
      }
      return { data, serial };
    } finally {
      clearTimeout(timeout);
    }
  }

  function syncChatUnreadBadge(total) {
    const count = Math.max(0, Number(total) || 0);
    const label = count > 99 ? '99+' : String(count);
    document.querySelectorAll('[data-chat-unread-badge]').forEach(el => {
      el.textContent = label;
      el.hidden = count <= 0;
      if (el.hasAttribute('aria-label')) {
        el.setAttribute('aria-label', `${count} unread messages`);
      }
    });
    const summary = document.getElementById('inboxUnreadSummary');
    if (summary) {
      const totalThreads = document.querySelectorAll('.chat-thread-item').length;
      summary.textContent = count > 0 ? `${count} unread` : `${totalThreads} threads`;
    }
  }

  async function refreshChatUnread() {
    if (stopped || document.hidden || !isOnline()) return;
    if (!document.querySelector('[data-chat-unread-badge]')) return;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 10000);
    try {
      const response = await fetch(chatUnreadApi, {
        credentials: 'same-origin',
        cache: 'no-store',
        signal: controller.signal
      });
      if (response.status === 401) {
        stopped = true;
        return;
      }
      if (!response.ok) return;
      const data = await response.json();
      if (data && data.success === true && typeof data.unread_total !== 'undefined') {
        syncChatUnreadBadge(data.unread_total);
      }
    } catch (_) {}
    finally {
      clearTimeout(timeout);
    }
  }

  async function poll() {
    if (polling || acknowledging || stopped || document.hidden || !isOnline()) return;
    polling = true;
    try {
      const [notifResult] = await Promise.allSettled([request(), refreshChatUnread()]);
      if (notifResult.status === 'fulfilled') {
        update(notifResult.value.data, notifResult.value.serial, true);
      }
    } catch (_) {}
    finally {
      polling = false;
    }
  }

  function formatTimeAgo(dateStr) {
    if (!dateStr) return '';
    const parsed = Date.parse(dateStr.replace(' ', 'T') + '+08:00') || Date.parse(dateStr);
    if (isNaN(parsed)) return dateStr;
    const diffSec = Math.max(0, Math.floor((Date.now() - parsed) / 1000));
    if (diffSec < 60) return 'Just now';
    const diffMin = Math.floor(diffSec / 60);
    if (diffMin < 60) return `${diffMin}m ago`;
    const diffHours = Math.floor(diffMin / 60);
    if (diffHours < 24) return `${diffHours}h ago`;
    const diffDays = Math.floor(diffHours / 24);
    if (diffDays === 1) return 'Yesterday';
    if (diffDays < 7) return `${diffDays}d ago`;
    try {
      const d = new Date(parsed);
      return d.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', timeZone: 'Asia/Manila' });
    } catch (_) {
      return dateStr.slice(0, 10);
    }
  }

  function getNotifVisual(title = '', type = '') {
    const t = String(title || '').toLowerCase();
    const tp = String(type || '').toLowerCase();
    if (t.includes('chat') || t.includes('message')) {
      return { kind: 'chat', icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>' };
    }
    if (t.includes('en route') || t.includes('travel') || t.includes('arrival') || t.includes('arrived') || tp === 'arrival') {
      return { kind: 'travel', icon: '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5a2.5 2.5 0 0 1 0-5 2.5 2.5 0 0 1 0 5z"/></svg>' };
    }
    if (t.includes('accepted') || t.includes('completed') || t.includes('approved') || t.includes('verified')) {
      return { kind: 'success', icon: '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>' };
    }
    if (t.includes('unavailable') || t.includes('declined') || t.includes('cancelled') || t.includes('rejected') || t.includes('expired')) {
      return { kind: 'alert', icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>' };
    }
    if (t.includes('request') || t.includes('schedule') || t.includes('reschedule') || t.includes('booking')) {
      return { kind: 'booking', icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>' };
    }
    return { kind: 'general', icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>' };
  }

  let panelBackdrop = null;
  let panelEl = null;

  function closePanel(restoreFocus = false) {
    if (panelEl) {
      panelEl.classList.remove('is-open');
      panelEl.hidden = true;
    }
    if (panelBackdrop) {
      panelBackdrop.classList.remove('is-open');
      panelBackdrop.hidden = true;
    }
    button.setAttribute('aria-expanded', 'false');
    if (restoreFocus) button.focus();
  }

  function ensurePanel() {
    if (panelEl && panelBackdrop) return { panel: panelEl, backdrop: panelBackdrop };
    panelBackdrop = document.createElement('div');
    panelBackdrop.className = 'fx-notif-backdrop';
    panelBackdrop.hidden = true;
    panelBackdrop.addEventListener('click', () => closePanel(true));

    panelEl = document.createElement('section');
    panelEl.className = 'fx-notif-panel';
    panelEl.setAttribute('role', 'dialog');
    panelEl.setAttribute('aria-label', 'Notifications');
    panelEl.hidden = true;

    document.body.appendChild(panelBackdrop);
    document.body.appendChild(panelEl);

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && panelEl && !panelEl.hidden) {
        e.preventDefault();
        closePanel(true);
      }
    });
    return { panel: panelEl, backdrop: panelBackdrop };
  }

  function renderPanel(panel, data) {
    const unreadCount = Number(data.unread) || 0;
    const list = data.notifications || [];
    const items = list.map(n => {
      const unread = Number(n.is_read) === 0;
      const visual = getNotifVisual(n.title, n.type);
      const timeAgo = formatTimeAgo(n.created_at);
      return `<li class="notif-modal-item${unread ? ' is-unread' : ''}">
        <div class="notif-item-icon-col">
          <div class="notif-icon-box notif-icon-${visual.kind}">${visual.icon}</div>
        </div>
        <div class="notif-item-body">
          <div class="notif-item-header">
            <a class="notif-item-title" href="${escapeHtml(safeUrl(n.url))}">${escapeHtml(n.title)}</a>
            ${unread ? '<span class="notif-unread-pill"><span class="notif-pulse-dot"></span>Unread</span>' : ''}
          </div>
          ${n.message ? `<p class="notif-item-message">${escapeHtml(n.message)}</p>` : ''}
          <div class="notif-item-meta">
            <span class="notif-time tabular-nums" title="${escapeHtml(n.created_at)}">${escapeHtml(timeAgo)}</span>
            <a class="notif-item-action-link" href="${escapeHtml(safeUrl(n.url))}">Open →</a>
          </div>
        </div>
      </li>`;
    }).join('');

    const feed = items
      ? `<ul class="notif-modal-list" role="list">${items}</ul>`
      : `<div class="notif-modal-empty">
          <div class="notif-empty-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="28" height="28"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
          </div>
          <h4>You're all caught up</h4>
          <p>New booking updates and messages will appear here.</p>
        </div>`;

    panel.innerHTML = `
      <div class="fx-notif-sheet-handle" aria-hidden="true"></div>
      <div class="fx-notif-header">
        <div>
          <h3 class="fx-notif-title">Notifications</h3>
          <span class="notif-modal-count tabular-nums">${list.length} recent · ${unreadCount} unread</span>
        </div>
        <button type="button" class="icon-btn fx-notif-close" aria-label="Close notifications">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      </div>
      <div class="fx-notif-toolbar">
        <div class="notif-modal-filters" role="group" aria-label="Filter notifications">
          <button type="button" class="is-active" data-notif-filter="all" aria-pressed="true">All</button>
          <button type="button" data-notif-filter="unread" aria-pressed="false">Unread${unreadCount > 0 ? ` (${unreadCount})` : ''}</button>
        </div>
        ${unreadCount > 0 ? '<button type="button" class="btn btn-ghost btn-sm fx-notif-mark-all">Mark all read</button>' : ''}
      </div>
      <div class="fx-notif-body">
        ${feed}
        <p class="notif-modal-filter-empty" hidden>No unread notifications right now.</p>
      </div>
    `;

    panel.querySelector('.fx-notif-close')?.addEventListener('click', () => closePanel(true));

    panel.querySelectorAll('[data-notif-filter]').forEach(filterButton => {
      filterButton.addEventListener('click', () => {
        const unreadOnly = filterButton.dataset.notifFilter === 'unread';
        let visible = 0;
        panel.querySelectorAll('.notif-modal-item').forEach(item => {
          item.hidden = unreadOnly && !item.classList.contains('is-unread');
          if (!item.hidden) visible++;
        });
        panel.querySelectorAll('[data-notif-filter]').forEach(btn => {
          const active = btn === filterButton;
          btn.classList.toggle('is-active', active);
          btn.setAttribute('aria-pressed', String(active));
        });
        const empty = panel.querySelector('.notif-modal-filter-empty');
        if (empty) empty.hidden = !unreadOnly || visible > 0;
      });
    });

    const markAllBtn = panel.querySelector('.fx-notif-mark-all');
    if (markAllBtn && Number(data.latest_id) > 0) {
      markAllBtn.addEventListener('click', async () => {
        if (acknowledging) return;
        acknowledging = true;
        markAllBtn.disabled = true;
        markAllBtn.textContent = 'Marking…';
        try {
          const body = new URLSearchParams({ action: 'read', through_id: String(data.latest_id), csrf_token: window.APP_CSRF_TOKEN || '' });
          const ack = await request({ method: 'POST', body });
          update(ack.data, ack.serial, false, true);
          renderPanel(panel, ack.data);
        } catch (_) {
          window.FixItToast?.error('Notifications unavailable', 'Could not mark notifications as read.');
          markAllBtn.disabled = false;
          markAllBtn.textContent = 'Mark all read';
        } finally {
          acknowledging = false;
        }
      });
    }
  }

  button.addEventListener('click', async () => {
    if (panelEl && !panelEl.hidden) {
      closePanel(false);
      return;
    }
    if (opening) return;
    opening = true;
    const { panel, backdrop } = ensurePanel();
    panel.innerHTML = '<div class="fx-notif-sheet-handle" aria-hidden="true"></div><div class="fx-notif-loading">Loading notifications…</div>';
    backdrop.hidden = false;
    panel.hidden = false;
    button.setAttribute('aria-expanded', 'true');
    requestAnimationFrame(() => {
      backdrop.classList.add('is-open');
      panel.classList.add('is-open');
    });
    try {
      const { data, serial } = await request();
      update(data, serial);
      renderPanel(panel, data);
    } catch (_) {
      closePanel(false);
      window.FixItToast?.error('Notifications unavailable', 'Read state was not confirmed. Please try again.');
    } finally {
      opening = false;
    }
  });

  const start = () => {
    clearInterval(timer);
    if (!stopped && !document.hidden) timer = setInterval(poll, 15000);
  };

  document.addEventListener('visibilitychange', () => {
    clearInterval(timer);
    if (!document.hidden) {
      poll();
      start();
    }
  });

  // Window focus recovery (switching back from external applications or other windows)
  window.addEventListener('focus', () => {
    if (Date.now() - lastPollTime > 8000 && !stopped && !document.hidden && isOnline()) {
      poll();
    }
  });

  // Reconnection recovery when network restores
  window.addEventListener('online', () => {
    if (!stopped && !document.hidden) {
      poll();
      start();
    }
  });

  window.addEventListener('pagehide', () => {
    stopped = true;
    clearInterval(timer);
    try { syncChannel?.close(); } catch (_) {}
  });

  window.addEventListener('pageshow', e => {
    if (e.persisted) {
      stopped = false;
      start();
      poll();
    }
  });

  window.FixItNotifications = { refresh: poll };
  start();
})();
