(function () {
  'use strict';

  const tiles = document.querySelectorAll('[data-mw-photo-tile]');
  const panel = document.getElementById('mwReuseBottomPanel');
  const closeBtn = document.getElementById('mwPanelCloseBtn');

  if (!tiles.length || !panel) {
    return;
  }

  const panelThumb = document.getElementById('mwPanelThumb');
  const panelTitle = document.getElementById('mwPanelTitle');
  const panelStatusText = document.getElementById('mwPanelStatusText');

  const reuseBlock = document.getElementById('mwPanelReuseForm');
  const reusePhotoIdInput = document.getElementById('mwPanelReusePhotoId');
  const reuseConsentCheck = document.getElementById('mwPanelFreshConsent');
  const reuseSubmitBtn = document.getElementById('mwPanelShareBtn');

  const withdrawBlock = document.getElementById('mwPanelWithdrawForm');
  const withdrawAssocInput = document.getElementById('mwPanelWithdrawAssocId');

  const deleteBlock = document.getElementById('mwPanelDeleteForm');
  const deletePhotoIdInput = document.getElementById('mwPanelDeletePhotoId');

  let activeTile = null;

  function resetTileBadge(tile) {
    const badge = tile.querySelector('[data-mw-status-badge]');
    if (!badge) return;
    badge.textContent = tile.getAttribute('data-status-label') || '';
    badge.className = tile.getAttribute('data-status-class') || 'mw-badge mw-badge-neutral';
  }

  function closePanel() {
    panel.classList.remove('is-open');
    if (activeTile) {
      activeTile.classList.remove('is-selected');
      resetTileBadge(activeTile);
      activeTile = null;
    }
  }

  function openTile(tile) {
    if (activeTile && activeTile !== tile) {
      activeTile.classList.remove('is-selected');
      resetTileBadge(activeTile);
    }
    activeTile = tile;
    tile.classList.add('is-selected');

    const badge = tile.querySelector('[data-mw-status-badge]');
    if (badge) {
      badge.textContent = 'Selected';
      badge.className = 'mw-badge mw-badge-coral';
    }

    const photoId = tile.getAttribute('data-photo-id') || '';
    const assocId = tile.getAttribute('data-assoc-id') || '';
    const thumbSrc = tile.getAttribute('data-thumb-src') || '';
    const statusLabel = tile.getAttribute('data-status-label') || '';
    const canShare = tile.getAttribute('data-can-share') === '1';
    const canWithdraw = tile.getAttribute('data-can-withdraw') === '1';
    const canDelete = tile.getAttribute('data-can-delete') === '1';

    if (panelThumb) {
      if (thumbSrc) {
        panelThumb.src = thumbSrc;
        panelThumb.style.display = 'block';
      } else {
        panelThumb.removeAttribute('src');
        panelThumb.style.display = 'none';
      }
    }
    if (panelTitle) {
      panelTitle.textContent = 'Photo #' + photoId;
    }
    if (panelStatusText) {
      panelStatusText.textContent = 'Current event status: ' + statusLabel;
    }

    if (reuseBlock && reusePhotoIdInput) {
      reusePhotoIdInput.value = photoId;
      reuseBlock.style.display = canShare ? 'block' : 'none';
      if (reuseConsentCheck) {
        reuseConsentCheck.checked = false;
      }
      if (reuseSubmitBtn) {
        reuseSubmitBtn.disabled = true;
      }
    }

    if (withdrawBlock && withdrawAssocInput) {
      withdrawAssocInput.value = assocId;
      withdrawBlock.style.display = canWithdraw && assocId !== '' ? 'block' : 'none';
    }

    if (deleteBlock && deletePhotoIdInput) {
      deletePhotoIdInput.value = photoId;
      deleteBlock.style.display = canDelete ? 'block' : 'none';
    }

    panel.classList.add('is-open');
  }

  tiles.forEach(function (tile) {
    tile.addEventListener('click', function () {
      if (activeTile === tile) {
        closePanel();
      } else {
        openTile(tile);
      }
    });
  });

  if (reuseConsentCheck && reuseSubmitBtn) {
    reuseConsentCheck.addEventListener('change', function () {
      reuseSubmitBtn.disabled = !reuseConsentCheck.checked;
    });
  }

  if (closeBtn) {
    closeBtn.addEventListener('click', closePanel);
  }
})();
