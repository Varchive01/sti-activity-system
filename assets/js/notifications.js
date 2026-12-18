/**
 * notifications.js
 *
 * Shared notification drawer, modal, and API interaction handler.
 * Used across dashboard pages and accessible system-wide.
 */
(function () {
  'use strict';

  function initNotifications() {
    const bell = document.getElementById('notifBellBtn');
    const panel = document.getElementById('notifDropdown');
    const backdrop = document.getElementById('notifBackdrop');
    if (!bell || !panel) {
      return;
    }

    const closeBtn = document.getElementById('notifCloseBtn');
    const markAllBtn = document.getElementById('markAllBtn');
    const deleteAllBtn = document.getElementById('deleteAllBtn');
    const modal = document.getElementById('notifModal');
    const modalClose = document.getElementById('modalClose');
    const modalDismiss = document.getElementById('modalDismissBtn');

    let activeId = null;

    // Resolve Base URL dynamically if not explicitly provided
    const baseUrl = (function () {
      if (typeof window.BASE_URL === 'string' && window.BASE_URL) {
        return window.BASE_URL;
      }
      const script = document.querySelector('script[src*="notifications.js"]');
      if (script && script.src) {
        try {
          const u = new URL(script.src, window.location.href);
          const idx = u.pathname.indexOf('/assets/js/notifications.js');
          if (idx !== -1) {
            return u.origin + u.pathname.substring(0, idx);
          }
        } catch (e) {
          // Fallback
        }
      }
      const match = window.location.pathname.match(/^(.*)\/(faculty|program_head|admin1|admin2|dean|superadmin)\//);
      if (match) {
        return match[1];
      }
      return '';
    })();

    // Resolve user role context for activity view links
    const currentRole = (function () {
      if (typeof window.CURRENT_ROLE === 'string' && window.CURRENT_ROLE) {
        return window.CURRENT_ROLE;
      }
      const pathMatch = window.location.pathname.match(/\/(faculty|program_head|admin1|admin2|dean|superadmin)\//);
      if (pathMatch) {
        return pathMatch[1];
      }
      const body = document.body;
      if (body) {
        if (body.classList.contains('theme-faculty')) return 'faculty';
        if (body.classList.contains('theme-program-head')) return 'program_head';
        if (body.classList.contains('theme-arjay')) return 'admin1';
        if (body.classList.contains('theme-ian')) return 'admin2';
        if (body.classList.contains('theme-dean')) return 'dean';
      }
      return 'faculty';
    })();

    function getShortcutTargetUrl(activityIdVal, messageText) {
      const msg = String(messageText || '');
      const m = msg.match(/\/(faculty\/(?:proposal-view|proposal-edit)\.php\?id=\d+(?:&ref=[A-Za-z0-9_-]+)?)/i);
      if (m && m[1]) {
        return baseUrl + '/' + m[1];
      }
      if (!activityIdVal || activityIdVal === '0') return '';
      if (currentRole === 'admin1' || currentRole === 'admin2' || currentRole === 'dean') {
        if (/post[- ]event/i.test(msg)) {
          return baseUrl + '/' + currentRole + '/post-event-view.php?id=' + encodeURIComponent(activityIdVal);
        }
        return baseUrl + '/' + currentRole + '/review.php?id=' + encodeURIComponent(activityIdVal);
      }
      return baseUrl + '/faculty/view-activity.php?id=' + encodeURIComponent(activityIdVal);
    }

    function clampPopoverPosition() {
      if (!panel) return;
      panel.style.transform = '';
      if (typeof window !== 'undefined' && window.innerWidth < 1024) {
        // Mobile/tablet uses position: fixed anchored cleanly inside the viewport
        return;
      }
      if (typeof window !== 'undefined' && typeof panel.getBoundingClientRect === 'function') {
        const rect = panel.getBoundingClientRect();
        if (rect && typeof rect.right === 'number') {
          if (rect.right > window.innerWidth - 8) {
            const shiftLeft = rect.right - (window.innerWidth - 8);
            panel.style.transform = 'translateX(-' + Math.ceil(shiftLeft) + 'px)';
          } else if (rect.left < 8) {
            const shiftRight = 8 - rect.left;
            panel.style.transform = 'translateX(' + Math.ceil(shiftRight) + 'px)';
          }
        }
      }
    }

    function openPanel() {
      // Close profile popover if open
      const profPopover = document.getElementById('topbarProfilePopover');
      if (profPopover && profPopover.classList.contains('open')) {
        profPopover.classList.remove('open');
        const tp = document.getElementById('topbarProfile');
        if (tp && typeof tp.setAttribute === 'function') tp.setAttribute('aria-expanded', 'false');
      }
      panel.classList.add('open');
      if (typeof bell.setAttribute === 'function') bell.setAttribute('aria-expanded', 'true');
      clampPopoverPosition();
      if (backdrop) backdrop.classList.add('open');
    }

    function closePanel() {
      panel.classList.remove('open');
      if (typeof bell.setAttribute === 'function') bell.setAttribute('aria-expanded', 'false');
      panel.style.transform = '';
      if (backdrop) backdrop.classList.remove('open');
    }

    function openModal() {
      if (modal) modal.classList.add('open');
    }

    function closeModal() {
      if (modal) modal.classList.remove('open');
      activeId = null;
    }

    function escapeHtml(str) {
      return String(str || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }

    function formatRelativeTime(tsStr) {
      if (!tsStr) return '';
      const normalized = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(tsStr)
        ? tsStr.replace(' ', 'T') + '+08:00'
        : tsStr;
      const d = new Date(normalized);
      if (isNaN(d.getTime())) return '';
      const diff = Math.max(0, Math.floor((Date.now() - d.getTime()) / 1000));
      if (diff < 60) return 'Just now';
      if (diff < 3600) return Math.floor(diff / 60) + 'm ago';
      if (diff < 86400) return Math.floor(diff / 3600) + 'h ago';
      if (diff < 604800) return Math.floor(diff / 86400) + 'd ago';
      return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function refreshRelativeTimestamps() {
      document.querySelectorAll('.notif-time[data-timestamp], .page-notif-rel[data-timestamp]').forEach(function (el) {
        const ts = el.getAttribute('data-timestamp');
        const rel = formatRelativeTime(ts);
        if (rel) {
          el.textContent = rel;
        }
      });
    }

    function formatDate(str) {
      if (!str) return '';
      const d = new Date(str);
      if (isNaN(d.getTime())) return str;
      return d.toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric'
      }) + ', ' +
      d.toLocaleTimeString('en-US', {
        hour: 'numeric',
        minute: '2-digit'
      });
    }

    function renderEmptyState() {
      const list = document.getElementById('notifList');
      if (list) {
        list.innerHTML = `
          <div class="notif-empty">
            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6 6 0 00-5-5.917V4a1 1 0 10-2 0v1.083A6 6 0 006 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/>
            </svg>
            <p>You're all caught up!<br><span style="font-size:.75rem;">No notifications yet.</span></p>
          </div>
        `;
      }
    }

    // Toggle Panel (Guards against duplicate listeners when inline script is active)
    if (!bell.dataset.notifBound) {
      bell.dataset.notifBound = 'true';
      bell.addEventListener('click', function (e) {
        e.stopPropagation();
        if (panel.classList.contains('open')) {
          closePanel();
        } else {
          openPanel();
        }
      });
    }

    if (closeBtn) closeBtn.addEventListener('click', closePanel);
    if (backdrop) backdrop.addEventListener('click', closePanel);
    if (modalClose) modalClose.addEventListener('click', closeModal);
    if (modalDismiss) modalDismiss.addEventListener('click', closeModal);

    // Outside click closes floating popover
    document.addEventListener('click', function (e) {
      if (panel.classList.contains('open')) {
        if (!panel.contains(e.target) && !bell.contains(e.target)) {
          closePanel();
        }
      }
    });

    // Escape key closes floating popover
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && panel.classList.contains('open')) {
        closePanel();
      }
    });

    if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
      window.addEventListener('resize', function () {
        if (panel.classList.contains('open')) {
          clampPopoverPosition();
        }
      });
    }

    if (modal) {
      modal.addEventListener('click', function (e) {
        if (e.target === modal) closeModal();
      });
    }

    // Mark All As Read
    function handleMarkAllAsRead() {
      fetch(baseUrl + '/api/notifications.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'mark_all_read' })
      })
        .then(r => r.json())
        .then(d => {
          if (!d.success) return;
          // Topbar drawer items
          document.querySelectorAll('.notif-item.unread').forEach(el => {
            el.classList.remove('unread');
            el.querySelector('.notif-unread-dot')?.remove();
          });
          document.getElementById('notifBadge')?.remove();
          if (markAllBtn) markAllBtn.style.display = 'none';
          const hspan = document.getElementById('notifCountPill') || panel.querySelector('.notif-header h3 span');
          if (hspan) hspan.remove();

          // Dedicated notifications.php page items
          document.querySelectorAll('.page-notif-item.unread').forEach(el => {
            el.classList.remove('unread');
            el.querySelector('.badge-unread')?.remove();
            el.querySelector('.btn-mark-single-read')?.remove();
          });
          const pageUnreadPill = document.getElementById('pageUnreadCountPill');
          if (pageUnreadPill) pageUnreadPill.textContent = '0 Unread';
          const pageMarkAllBtn = document.getElementById('pageMarkAllBtn');
          if (pageMarkAllBtn) pageMarkAllBtn.style.display = 'none';
        })
        .catch(err => console.error('Error marking all as read:', err));
    }

    if (markAllBtn) {
      markAllBtn.addEventListener('click', handleMarkAllAsRead);
    }
    const pageMarkAllBtn = document.getElementById('pageMarkAllBtn');
    if (pageMarkAllBtn) {
      pageMarkAllBtn.addEventListener('click', handleMarkAllAsRead);
    }

    // Delete All
    if (deleteAllBtn) {
      deleteAllBtn.addEventListener('click', function () {
        fetch(baseUrl + '/api/notifications.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ action: 'delete_all' })
        })
          .then(r => r.json())
          .then(d => {
            if (!d.success) return;
            renderEmptyState();
            document.getElementById('notifBadge')?.remove();
            if (markAllBtn) markAllBtn.style.display = 'none';
            deleteAllBtn.style.display = 'none';
            const hspan = document.getElementById('notifCountPill') || panel.querySelector('.notif-header h3 span');
            if (hspan) hspan.remove();
          })
          .catch(err => console.error('Error deleting all notifications:', err));
      });
    }

    // Item Click (Delegated on #notifList so polled items work seamlessly): Mark read & open modal/link
    const notifListEl = document.getElementById('notifList');
    if (notifListEl) {
      notifListEl.addEventListener('click', function (e) {
        const itemEl = e.target.closest('.notif-item');
        if (!itemEl) return;

        activeId = itemEl.dataset.id;
        const actId = itemEl.dataset.activityId;
        const actTitle = itemEl.dataset.activityTitle;

        const subjEl = document.getElementById('modalSubject');
        if (subjEl) subjEl.textContent = actTitle || 'Activity Update';

        const timeEl = document.getElementById('modalTime');
        if (timeEl) timeEl.textContent = '@ ' + formatDate(itemEl.dataset.time);

        const iconEl = document.getElementById('modalIconWrap');
        if (iconEl) iconEl.textContent = itemEl.dataset.emoji || '🔔';

        const msgEl = document.getElementById('modalMessage');
        if (msgEl) msgEl.textContent = itemEl.dataset.message || '';

        const viewBtn = document.getElementById('modalViewBtn');
        const directShortcutUrl = itemEl.dataset.href || getShortcutTargetUrl(actId, itemEl.dataset.message);

        if (viewBtn) {
          if (directShortcutUrl) {
            viewBtn.style.display = 'inline-block';
            viewBtn.onclick = function () {
              window.location.href = directShortcutUrl;
            };
          } else {
            viewBtn.style.display = 'none';
          }
        }

        // Optimistic UI update for unread status
        if (itemEl.classList.contains('unread')) {
          itemEl.classList.remove('unread');
          itemEl.querySelector('.notif-unread-dot')?.remove();
          const badge = document.getElementById('notifBadge');
          if (badge) {
            const count = parseInt(badge.textContent, 10) - 1;
            if (isNaN(count) || count <= 0) {
              badge.remove();
            } else {
              badge.textContent = count > 99 ? '99+' : String(count);
            }
          }

          // Background sync
          fetch(baseUrl + '/api/notifications.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'mark_read', id: activeId }),
            keepalive: true
          }).catch(err => console.error('Error syncing read status:', err));
        }

        closePanel();
        if (directShortcutUrl) {
          window.location.href = directShortcutUrl;
          return;
        }
        openModal();
      });

      notifListEl.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        const itemEl = e.target.closest('.notif-item');
        if (!itemEl) return;
        e.preventDefault();
        itemEl.click();
      });
    }

    function getNotifMeta(message) {
      const msg = String(message || '').toLowerCase();
      if (msg.includes('submitted')) return { type: 'submitted', emoji: '📋' };
      if (msg.includes('approved') || msg.includes('congratulations')) return { type: 'approved', emoji: '✅' };
      if (msg.includes('forwarded')) return { type: 'forwarded', emoji: '📤' };
      if (msg.includes('revision') || msg.includes('returned')) return { type: 'returned', emoji: '↩️' };
      if (msg.includes('rejected')) return { type: 'rejected', emoji: '❌' };
      if (msg.includes('completed')) return { type: 'completed', emoji: '🎉' };
      return { type: 'default', emoji: '🔔' };
    }

    function syncNotifBadges(unreadCount, hasItems) {
      let badge = document.getElementById('notifBadge');
      if (unreadCount > 0) {
        if (!badge) {
          badge = document.createElement('span');
          badge.className = 'notif-badge';
          badge.id = 'notifBadge';
          badge.style.pointerEvents = 'none';
          bell.appendChild(badge);
        }
        badge.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
      } else if (badge) {
        badge.remove();
      }

      const headerTitle = panel.querySelector('.notif-header-title');
      let countPill = document.getElementById('notifCountPill');
      if (unreadCount > 0) {
        if (!countPill && headerTitle) {
          countPill = document.createElement('span');
          countPill.className = 'notif-count-pill';
          countPill.id = 'notifCountPill';
          headerTitle.appendChild(document.createTextNode(' '));
          headerTitle.appendChild(countPill);
        }
        if (countPill) {
          countPill.textContent = '(' + unreadCount + ' new)';
        }
      } else if (countPill) {
        countPill.remove();
      }

      if (markAllBtn) markAllBtn.style.display = unreadCount > 0 ? '' : 'none';
      if (deleteAllBtn) deleteAllBtn.style.display = hasItems ? '' : 'none';
    }

    let lastPollSignature = '';
    function pollNotifications() {
      fetch(baseUrl + '/api/notifications.php?action=fetch&_t=' + Date.now(), {
        method: 'GET',
        headers: { 'Accept': 'application/json' },
        cache: 'no-store'
      })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) {
          if (!d || !d.success || !Array.isArray(d.notifications)) return;
          const items = d.notifications;
          const unreadCount = parseInt(d.unread_count || 0, 10);
          syncNotifBadges(unreadCount, items.length > 0);

          const sig = unreadCount + '|' + items.map(function (it) {
            return it.id + ':' + it.is_read;
          }).join(',');

          if (sig !== lastPollSignature) {
            lastPollSignature = sig;
            const list = document.getElementById('notifList');
            if (list) {
              if (items.length === 0) {
                renderEmptyState();
              } else {
                list.innerHTML = items.map(function (n) {
                  const meta = getNotifMeta(n.message);
                  const unreadCls = n.is_read ? '' : ' unread';
                  const isoTs = n.iso_timestamp || n.created_at || '';
                  const relText = formatRelativeTime(isoTs) || 'Just now';
                  const dotHtml = n.is_read ? '' : '<div class="notif-unread-dot"></div>';
                  const shortcutHref = getShortcutTargetUrl(n.activity_id, n.message);
                  const hrefAttrs = shortcutHref
                    ? (' data-href="' + escapeHtml(shortcutHref) + '" role="link" tabindex="0"')
                    : '';
                  return (
                    '<div class="notif-item' + unreadCls + '"' +
                      ' data-id="' + escapeHtml(n.id) + '"' +
                      ' data-message="' + escapeHtml(n.message) + '"' +
                      ' data-time="' + escapeHtml(n.created_at) + '"' +
                      ' data-activity-id="' + escapeHtml(n.activity_id) + '"' +
                      ' data-activity-title="' + escapeHtml(n.activity_title) + '"' +
                      ' data-emoji="' + meta.emoji + '"' +
                      hrefAttrs + '>' +
                      '<div class="notif-icon type-' + meta.type + '">' + meta.emoji + '</div>' +
                      '<div class="notif-body">' +
                        '<p class="notif-msg">' + escapeHtml(n.message) + '</p>' +
                        '<div class="notif-time" data-timestamp="' + escapeHtml(isoTs) + '" title="' + escapeHtml(n.formatted_time || '') + '">' + escapeHtml(relText) + '</div>' +
                      '</div>' +
                      dotHtml +
                    '</div>'
                  );
                }).join('');
              }
            }
          }
          refreshRelativeTimestamps();
        })
        .catch(function () {
          // Silent retry on next poll
        });
    }

    // Run live relative-time ticker immediately & every 30s, and poll notifications every 12s + on tab focus
    refreshRelativeTimestamps();
    setInterval(refreshRelativeTimestamps, 30000);
    setInterval(pollNotifications, 12000);
    window.addEventListener('focus', pollNotifications);
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) pollNotifications();
    });

    // Delete Single Notification
    const modalDeleteBtn = document.getElementById('modalDeleteBtn');
    if (modalDeleteBtn) {
      modalDeleteBtn.addEventListener('click', function () {
        if (!activeId) return;
        fetch(baseUrl + '/api/notifications.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ action: 'delete', id: activeId })
        })
          .then(r => r.json())
          .then(d => {
            if (!d.success) {
              console.error('Delete action returned false');
              return;
            }
            const item = document.querySelector('.notif-item[data-id="' + activeId + '"]');
            if (item) item.remove();

            const list = document.getElementById('notifList');
            if (list && !list.querySelector('.notif-item')) {
              renderEmptyState();
            }
            closeModal();
          })
          .catch(err => console.error('Error deleting notification:', err));
      });
    }
  }

  // Auto-initialize when DOM is ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initNotifications);
  } else {
    initNotifications();
  }
})();

// ============================================================
// Light/Dark Theme Switcher Module (Phase 1B)
// ============================================================
(function () {
  'use strict';

  function getSavedTheme() {
    try {
      if (typeof window !== 'undefined' && window.localStorage) {
        var saved = window.localStorage.getItem('sti-theme');
        if (saved === 'dark' || saved === 'light') return saved;
      }
      if (typeof document !== 'undefined' && document.cookie) {
        var m = document.cookie.match(/(?:^|;\s*)sti-theme=([^;]+)/);
        if (m && (m[1] === 'dark' || m[1] === 'light')) return m[1];
      }
      if (typeof window !== 'undefined' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
        return 'dark';
      }
    } catch (e) {}
    return 'light';
  }

  function applyTheme(theme) {
    if (typeof document === 'undefined' || !document.documentElement) return;
    var finalTheme = (theme === 'dark') ? 'dark' : 'light';
    document.documentElement.dataset.theme = finalTheme;
    try {
      if (typeof window !== 'undefined' && window.localStorage) {
        window.localStorage.setItem('sti-theme', finalTheme);
      }
      if (typeof document !== 'undefined') {
        document.cookie = 'sti-theme=' + encodeURIComponent(finalTheme) + '; path=/; max-age=31536000; SameSite=Lax';
      }
    } catch (e) {}
    updateToggleButtons(finalTheme);
  }

  function updateToggleButtons(theme) {
    if (typeof document === 'undefined' || typeof document.querySelectorAll !== 'function') return;
    var btns = document.querySelectorAll('#themeToggleBtn, .theme-toggle-btn');
    if (!btns || typeof btns.forEach !== 'function') return;
    btns.forEach(function (btn) {
      if (theme === 'dark') {
        btn.setAttribute('title', 'Switch to light mode');
        btn.setAttribute('aria-label', 'Switch to light mode');
      } else {
        btn.setAttribute('title', 'Switch to dark mode');
        btn.setAttribute('aria-label', 'Switch to dark mode');
      }
    });
  }

  function toggleTheme(e) {
    if (e && typeof e.stopPropagation === 'function') e.stopPropagation();
    var current = (document.documentElement && document.documentElement.dataset.theme === 'dark') ? 'dark' : 'light';
    var next = (current === 'dark') ? 'light' : 'dark';
    try {
      if (typeof window !== 'undefined' && window.localStorage) {
        window.localStorage.setItem('sti-theme', next);
      }
    } catch (e) {}
    applyTheme(next);
  }

  function initThemeToggle() {
    if (typeof document === 'undefined' || !document.documentElement) return;

    var theme = getSavedTheme();
    applyTheme(theme);

    var toggleBtn = document.getElementById('themeToggleBtn');
    if (!toggleBtn && typeof document.createElement === 'function') {
      var bell = document.getElementById('notifBellBtn');
      if (bell && bell.parentNode) {
        toggleBtn = document.createElement('button');
        toggleBtn.type = 'button';
        toggleBtn.className = 'theme-toggle-btn';
        toggleBtn.id = 'themeToggleBtn';
        toggleBtn.setAttribute('title', theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode');
        toggleBtn.setAttribute('aria-label', theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode');
        toggleBtn.innerHTML =
          '<svg class="theme-icon-moon" fill="none" stroke="currentColor" viewBox="0 0 24 24">' +
            '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/>' +
          '</svg>' +
          '<svg class="theme-icon-sun" fill="none" stroke="currentColor" viewBox="0 0 24 24">' +
            '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/>' +
          '</svg>';
        bell.parentNode.insertBefore(toggleBtn, bell);
      }
    }

    if (toggleBtn) {
      updateToggleButtons(theme);
      toggleBtn.removeEventListener('click', toggleTheme);
      toggleBtn.addEventListener('click', toggleTheme);
    }
  }

  if (typeof document !== 'undefined' && document.documentElement) {
    applyTheme(getSavedTheme());
  }

  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', initThemeToggle);
    } else {
      initThemeToggle();
    }
  }
})();
