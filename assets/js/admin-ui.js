(function () {
  'use strict';

  // Mobile/tablet sidebar drawer toggle + backdrop dismiss
  const toggleBtn = document.getElementById('mwSidebarToggle');
  const sidebar = document.getElementById('mwAdminSidebar');
  const backdrop = document.getElementById('mwSidebarBackdrop');

  function setSidebarOpen(open) {
    if (!sidebar) return;
    sidebar.classList.toggle('is-open', open);
    if (backdrop) {
      backdrop.classList.toggle('is-open', open);
    }
    if (toggleBtn) {
      toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
  }

  if (toggleBtn && sidebar) {
    toggleBtn.addEventListener('click', function () {
      setSidebarOpen(!sidebar.classList.contains('is-open'));
    });
  }
  if (backdrop) {
    backdrop.addEventListener('click', function () {
      setSidebarOpen(false);
    });
  }

  // Copy-to-clipboard buttons (supports data-copy-target + data-copy-status)
  document.addEventListener('click', function (e) {
    const btn = e.target.closest('[data-copy-target]');
    if (!btn) {
      return;
    }
    const inputEl = document.getElementById(btn.getAttribute('data-copy-target') || '');
    const statusEl = document.getElementById(btn.getAttribute('data-copy-status') || '');
    if (!inputEl) {
      return;
    }
    const text = inputEl.value;
    function setCopied(ok) {
      if (!statusEl) return;
      statusEl.textContent = ok
        ? 'Link copied to clipboard.'
        : 'Select the link field and press Ctrl+C to copy.';
    }

    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function' && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(function () {
        setCopied(true);
      }).catch(function () {
        inputEl.focus();
        inputEl.select();
        let copied = false;
        try { copied = document.execCommand('copy'); } catch (err) { copied = false; }
        setCopied(copied);
      });
    } else {
      inputEl.focus();
      inputEl.select();
      let copied = false;
      try { copied = document.execCommand('copy'); } catch (err) { copied = false; }
      setCopied(copied);
    }
  });

  // Photo detail modal on admin/event_photos.php ("View" action)
  const modal = document.getElementById('mwPhotoDetailModal');
  const modalClose = document.getElementById('mwModalCloseBtn');
  const modalImg = document.getElementById('mwModalImg');
  const modalTitle = document.getElementById('mwModalTitle');
  const modalMeta = document.getElementById('mwModalMeta');
  const modalLogs = document.getElementById('mwModalLogs');

  if (modal) {
    document.addEventListener('click', function (e) {
      const trigger = e.target.closest('[data-mw-view-photo]');
      if (!trigger) {
        return;
      }
      const imgSrc = trigger.getAttribute('data-img-src') || '';
      const title = trigger.getAttribute('data-title') || 'Photo Details';
      const meta = trigger.getAttribute('data-meta') || '';
      const logsRaw = trigger.getAttribute('data-logs') || '[]';

      if (modalTitle) modalTitle.textContent = title;
      if (modalMeta) modalMeta.textContent = meta;
      if (modalImg) {
        if (imgSrc) {
          modalImg.src = imgSrc;
          modalImg.style.display = 'block';
        } else {
          modalImg.removeAttribute('src');
          modalImg.style.display = 'none';
        }
      }
      if (modalLogs) {
        modalLogs.innerHTML = '';
        let logs = [];
        try { logs = JSON.parse(logsRaw); } catch (err) { logs = []; }
        if (!Array.isArray(logs) || logs.length === 0) {
          const li = document.createElement('li');
          li.textContent = 'No action log entries yet.';
          modalLogs.appendChild(li);
        } else {
          logs.forEach(function (entry) {
            const li = document.createElement('li');
            li.textContent = (entry.actor_type || '') + ': ' + (entry.action_type || '') + ' (' + (entry.created_at || '') + ')';
            modalLogs.appendChild(li);
          });
        }
      }

      modal.classList.add('is-open');
    });

    if (modalClose) {
      modalClose.addEventListener('click', function () {
        modal.classList.remove('is-open');
      });
    }
    modal.addEventListener('click', function (e) {
      if (e.target === modal) {
        modal.classList.remove('is-open');
      }
    });
  }

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      if (sidebar && sidebar.classList.contains('is-open')) {
        setSidebarOpen(false);
      }
      if (modal && modal.classList.contains('is-open')) {
        modal.classList.remove('is-open');
      }
    }
  });
})();
