(function () {
  'use strict';

  const form = document.getElementById('mwUploadForm');
  const fileInput = document.getElementById('photosInput');
  const dropzone = document.getElementById('mwDropzone');
  const previewGrid = document.getElementById('mwPreviewGrid');
  const validationBox = document.getElementById('mwClientValidation');
  const consentCheckbox = document.getElementById('eventConsent');
  const submitBtn = document.getElementById('mwUploadSubmitBtn');
  const itemIdContainer = document.getElementById('itemIdContainer');
  const reqIdInput = document.getElementById('clientRequestId');

  const step1 = document.getElementById('mwStepChoose');
  const step2 = document.getElementById('mwStepConsent');
  const step3 = document.getElementById('mwStepDone');

  if (!form || !fileInput) {
    return;
  }

  const cfgEl = document.getElementById('mwUploadConfig');
  let cfg = {
    isBatchRetry: false,
    isBatchTerminal: false,
    hasResult: false,
    preservedItemIds: [],
    batchNonce: '',
    maxBytes: 10485760,
    maxFiles: 15
  };
  if (cfgEl && cfgEl.textContent) {
    try {
      cfg = Object.assign(cfg, JSON.parse(cfgEl.textContent));
    } catch (e) {}
  }

  let objectUrls = [];
  const allowedExts = new Set(['jpg', 'jpeg', 'png', 'webp', 'gif']);

  function createNonce() {
    return Date.now().toString(36) + '_' + Math.random().toString(16).slice(2, 10);
  }

  function clearObjectUrls() {
    for (let i = 0; i < objectUrls.length; i++) {
      try {
        URL.revokeObjectURL(objectUrls[i]);
      } catch (e) {}
    }
    objectUrls = [];
  }

  function updateStepsAndButton() {
    const hasFiles = Boolean(fileInput.files && fileInput.files.length > 0);
    const hasConsent = Boolean(consentCheckbox && consentCheckbox.checked);

    if (submitBtn) {
      submitBtn.disabled = !(hasFiles && hasConsent);
    }

    if (!step1 || !step2 || !step3) {
      return;
    }

    if (cfg.hasResult && !hasFiles) {
      step1.className = 'mw-step is-done';
      step2.className = 'mw-step is-done';
      step3.className = 'mw-step is-active';
      return;
    }

    if (!hasFiles) {
      step1.className = 'mw-step is-active';
      step2.className = 'mw-step';
      step3.className = 'mw-step';
    } else if (!hasConsent) {
      step1.className = 'mw-step is-done';
      step2.className = 'mw-step is-active';
      step3.className = 'mw-step';
    } else {
      step1.className = 'mw-step is-done';
      step2.className = 'mw-step is-done';
      step3.className = 'mw-step is-active';
    }
  }

  function syncItemIds(allowPreserved) {
    if (!itemIdContainer) {
      return;
    }
    itemIdContainer.innerHTML = '';
    if (!fileInput.files) {
      return;
    }
    const usePreserved = Boolean(allowPreserved)
      && cfg.isBatchRetry
      && !cfg.isBatchTerminal
      && Array.isArray(cfg.preservedItemIds)
      && cfg.preservedItemIds.length === fileInput.files.length;
    const selectionPrefix = usePreserved ? cfg.batchNonce : createNonce();

    for (let i = 0; i < fileInput.files.length; i++) {
      const f = fileInput.files[i];
      const hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = 'client_item_ids[' + i + ']';
      if (usePreserved && typeof cfg.preservedItemIds[i] === 'string' && cfg.preservedItemIds[i] !== '') {
        hidden.value = cfg.preservedItemIds[i];
      } else {
        const safeName = (f.name || 'file').replace(/[^A-Za-z0-9._-]/g, '_').slice(0, 48);
        hidden.value = 'item_' + i + '_' + selectionPrefix + '_' + safeName;
      }
      itemIdContainer.appendChild(hidden);
    }
  }

  function renderPreviewsAndWarnings() {
    clearObjectUrls();
    if (previewGrid) {
      previewGrid.innerHTML = '';
    }
    if (validationBox) {
      validationBox.style.display = 'none';
      validationBox.textContent = '';
    }

    if (!fileInput.files || fileInput.files.length === 0) {
      updateStepsAndButton();
      return;
    }

    const warnings = [];
    if (fileInput.files.length > cfg.maxFiles) {
      warnings.push('You selected ' + fileInput.files.length + ' files. Maximum allowed per batch is ' + cfg.maxFiles + '.');
    }

    for (let i = 0; i < fileInput.files.length; i++) {
      const f = fileInput.files[i];
      const name = f.name || 'photo';
      const dotIdx = name.lastIndexOf('.');
      const ext = dotIdx >= 0 ? name.slice(dotIdx + 1).toLowerCase() : '';
      const sizeMb = (f.size / (1024 * 1024)).toFixed(2);

      if (!allowedExts.has(ext)) {
        warnings.push(name + ': unsupported file type. Allowed: JPG, JPEG, PNG, WEBP, GIF.');
      }
      if (f.size <= 0 || f.size > cfg.maxBytes) {
        warnings.push(name + ': file size (' + sizeMb + ' MB) exceeds the 10 MB limit.');
      }

      if (previewGrid) {
        const tile = document.createElement('div');
        tile.className = 'mw-preview-tile';

        if (f.type && f.type.startsWith('image/')) {
          const img = document.createElement('img');
          const url = URL.createObjectURL(f);
          objectUrls.push(url);
          img.src = url;
          img.alt = name;
          tile.appendChild(img);
        }

        const meta = document.createElement('div');
        meta.className = 'mw-preview-meta';
        meta.textContent = name + ' (' + sizeMb + ' MB)';
        tile.appendChild(meta);
        previewGrid.appendChild(tile);
      }
    }

    if (warnings.length > 0 && validationBox) {
      validationBox.textContent = warnings.join(' ');
      validationBox.style.display = 'flex';
    }

    updateStepsAndButton();
  }

  fileInput.addEventListener('change', function () {
    const sameCountAsRetry = cfg.isBatchRetry
      && !cfg.isBatchTerminal
      && Array.isArray(cfg.preservedItemIds)
      && fileInput.files
      && cfg.preservedItemIds.length === fileInput.files.length;

    if (!sameCountAsRetry && reqIdInput) {
      reqIdInput.value = 'req_' + createNonce();
    }
    syncItemIds(sameCountAsRetry);
    renderPreviewsAndWarnings();
  });

  if (consentCheckbox) {
    consentCheckbox.addEventListener('change', updateStepsAndButton);
  }

  if (dropzone) {
    ['dragenter', 'dragover'].forEach(function (evName) {
      dropzone.addEventListener(evName, function (e) {
        e.preventDefault();
        dropzone.classList.add('is-dragover');
      });
    });
    ['dragleave', 'drop'].forEach(function (evName) {
      dropzone.addEventListener(evName, function (e) {
        e.preventDefault();
        dropzone.classList.remove('is-dragover');
      });
    });
    dropzone.addEventListener('drop', function (e) {
      if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
        try {
          fileInput.files = e.dataTransfer.files;
          fileInput.dispatchEvent(new Event('change'));
        } catch (err) {}
      }
    });
  }

  form.addEventListener('submit', function () {
    if (reqIdInput && !reqIdInput.value) {
      reqIdInput.value = 'req_' + createNonce();
    }
    if (submitBtn && !submitBtn.disabled) {
      submitBtn.classList.add('is-loading');
      submitBtn.textContent = 'Uploading...';
    }
  });

  updateStepsAndButton();
})();
