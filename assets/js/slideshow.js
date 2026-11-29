(function () {
  'use strict';

  const bootEl = document.getElementById('mwSlideshowBoot');
  if (!bootEl || !bootEl.textContent) {
    return;
  }

  let boot;
  try {
    boot = JSON.parse(bootEl.textContent);
  } catch (e) {
    return;
  }

  const displayId = Number(boot.displayId || 0);
  if (!displayId) {
    return;
  }

  let eventStatus = String(boot.eventStatus || 'active');
  let slideDurationSeconds = Number(boot.slideDurationSeconds || 10);
  let eligibleOrder = Array.isArray(boot.initialItems) ? boot.initialItems : [];

  let pendingQueue = eligibleOrder.slice();
  let currentSlide = null;
  const displayedIds = new Set();
  let slideTimer = null;
  let pollInFlight = false;

  const imgEl = document.getElementById('slideImage');
  const overlayEl = document.getElementById('slideOverlay');
  const emptyEl = document.getElementById('emptyState');
  const emptyHeadingEl = document.getElementById('emptyHeading');
  const emptyMsgEl = document.getElementById('emptyMessage');
  const sharedByEl = document.getElementById('slideSharedBy');
  const progressFillEl = document.getElementById('slideProgressFill');
  const upNextListEl = document.getElementById('upNextList');
  const upNextCountEl = document.getElementById('upNextCount');
  const fullscreenBtn = document.getElementById('fullscreenBtn');

  function startProgressBar(seconds) {
    if (!progressFillEl) return;
    progressFillEl.style.transition = 'none';
    progressFillEl.style.width = '0%';
    // Force reflow so browser restarts animation from 0%
    void progressFillEl.offsetWidth;
    progressFillEl.style.transition = 'width ' + Math.max(1, seconds) + 's linear';
    progressFillEl.style.width = '100%';
  }

  function renderUpNext() {
    if (!upNextListEl) return;
    upNextListEl.innerHTML = '';

    const items = pendingQueue.slice(0, 5);
    if (upNextCountEl) {
      upNextCountEl.textContent = String(pendingQueue.length);
    }

    if (items.length === 0) {
      const emptyNote = document.createElement('div');
      emptyNote.style.fontSize = '0.82rem';
      emptyNote.style.color = '#B7B4CA';
      emptyNote.textContent = eligibleOrder.length > 0 ? 'Repeating cycle next' : 'No queued photos';
      upNextListEl.appendChild(emptyNote);
      return;
    }

    for (let i = 0; i < items.length; i++) {
      const item = items[i];
      const row = document.createElement('div');
      row.className = 'mw-tv-upnext-item';

      const thumb = document.createElement('img');
      thumb.src = 'media.php?display_id=' + encodeURIComponent(displayId) + '&association_id=' + encodeURIComponent(item.association_id);
      thumb.alt = 'Upcoming photo shared by ' + (item.visitor_display_name || 'Visitor');
      row.appendChild(thumb);

      const label = document.createElement('div');
      label.className = 'mw-tv-upnext-name';
      label.textContent = item.visitor_display_name || 'Visitor';
      row.appendChild(label);

      upNextListEl.appendChild(row);
    }
  }

  function showEmpty(heading, message) {
    if (slideTimer !== null) {
      clearTimeout(slideTimer);
      slideTimer = null;
    }
    currentSlide = null;
    if (imgEl) {
      imgEl.style.display = 'none';
      imgEl.removeAttribute('src');
    }
    if (overlayEl) {
      overlayEl.style.display = 'none';
    }
    if (emptyHeadingEl) emptyHeadingEl.textContent = heading;
    if (emptyMsgEl) emptyMsgEl.textContent = message;
    if (emptyEl) emptyEl.style.display = 'block';
    renderUpNext();
  }

  function displaySlide(slide) {
    if (slideTimer !== null) {
      clearTimeout(slideTimer);
      slideTimer = null;
    }
    currentSlide = slide;
    displayedIds.add(slide.association_id);

    if (emptyEl) emptyEl.style.display = 'none';
    if (overlayEl) overlayEl.style.display = 'block';
    if (imgEl) {
      imgEl.style.display = 'block';
      imgEl.src = 'media.php?display_id=' + encodeURIComponent(displayId) + '&association_id=' + encodeURIComponent(slide.association_id) + '&t=' + Date.now();
    }
    if (sharedByEl) {
      sharedByEl.textContent = 'Shared by ' + (slide.visitor_display_name || 'Visitor');
    }

    renderUpNext();
    startProgressBar(slideDurationSeconds);

    slideTimer = setTimeout(function () {
      advanceSlide();
    }, Math.max(1, slideDurationSeconds) * 1000);
  }

  function advanceSlide() {
    if (eventStatus !== 'active') {
      if (eventStatus === 'paused') {
        showEmpty('Slideshow paused', 'Waiting for the administrator to resume this event.');
      } else if (eventStatus === 'draft') {
        showEmpty('Slideshow unavailable', 'This event is currently in draft mode.');
      } else if (eventStatus === 'revoked') {
        showEmpty('Display access revoked', 'This slideshow link was regenerated or revoked.');
      } else {
        showEmpty('Event ended', 'This event has ended. Slideshow playback is closed.');
      }
      return;
    }

    if (pendingQueue.length > 0) {
      const next = pendingQueue.shift();
      displaySlide(next);
      return;
    }

    if (eligibleOrder.length === 0) {
      showEmpty('Waiting for the first photo', 'Scan the QR code to upload and share your photo to this event.');
      return;
    }

    // Start a new repeat cycle only after all pending photos have been shown
    displayedIds.clear();
    pendingQueue = eligibleOrder.slice();
    const nextCycleSlide = pendingQueue.shift();
    displaySlide(nextCycleSlide);
  }

  function getKnownIds() {
    const known = new Set(displayedIds);
    if (currentSlide !== null) {
      known.add(currentSlide.association_id);
    }
    for (let i = 0; i < pendingQueue.length; i++) {
      known.add(pendingQueue[i].association_id);
    }
    return Array.from(known);
  }

  function applyPollUpdate(data) {
    if (!data || !data.ok) {
      if (data && data.error === 'REVOKED') {
        eventStatus = 'revoked';
        eligibleOrder = [];
        pendingQueue = [];
        displayedIds.clear();
        showEmpty('Display access revoked', 'This slideshow link was regenerated or revoked.');
      }
      return;
    }

    eventStatus = data.event_status || eventStatus;
    if (typeof data.slide_duration_seconds === 'number' && data.slide_duration_seconds > 0) {
      slideDurationSeconds = data.slide_duration_seconds;
    }
    eligibleOrder = Array.isArray(data.eligible_order) ? data.eligible_order : [];

    const newlyIneligible = new Set(Array.isArray(data.newly_ineligible_ids) ? data.newly_ineligible_ids : []);
    if (newlyIneligible.size > 0) {
      pendingQueue = pendingQueue.filter(function (item) {
        return !newlyIneligible.has(item.association_id);
      });
      newlyIneligible.forEach(function (id) {
        displayedIds.delete(id);
      });
      if (currentSlide !== null && newlyIneligible.has(currentSlide.association_id)) {
        currentSlide = null;
        if (slideTimer !== null) {
          clearTimeout(slideTimer);
          slideTimer = null;
        }
        if (imgEl) {
          imgEl.style.display = 'none';
          imgEl.removeAttribute('src');
        }
        advanceSlide();
        return;
      }
    }

    if (eventStatus !== 'active') {
      if (currentSlide !== null || pendingQueue.length > 0) {
        pendingQueue = [];
        displayedIds.clear();
        advanceSlide();
        return;
      }
      renderUpNext();
      return;
    }

    const newlyEligible = Array.isArray(data.newly_eligible) ? data.newly_eligible : [];
    if (newlyEligible.length > 0) {
      const existingPendingIds = new Set(pendingQueue.map(function (item) { return item.association_id; }));
      const toPrepend = newlyEligible.filter(function (item) {
        if (currentSlide !== null && currentSlide.association_id === item.association_id) {
          return false;
        }
        return !existingPendingIds.has(item.association_id);
      });
      if (toPrepend.length > 0) {
        // New arrivals join the front of the pending queue without interrupting the current photo
        pendingQueue = toPrepend.concat(pendingQueue);
      }
    }

    if (currentSlide === null && pendingQueue.length > 0) {
      advanceSlide();
    } else {
      renderUpNext();
    }
  }

  function pollServer() {
    if (pollInFlight || eventStatus === 'revoked' || eventStatus === 'ended') {
      return;
    }
    pollInFlight = true;
    const knownParam = getKnownIds().join(',');
    fetch('poll.php?display_id=' + encodeURIComponent(displayId) + '&known_ids=' + encodeURIComponent(knownParam), {
      credentials: 'same-origin',
      cache: 'no-store'
    })
      .then(function (resp) {
        return resp.json().catch(function () { return null; });
      })
      .then(function (data) {
        applyPollUpdate(data);
      })
      .catch(function () {})
      .finally(function () {
        pollInFlight = false;
      });
  }

  if (imgEl) {
    imgEl.addEventListener('error', function () {
      if (currentSlide !== null) {
        advanceSlide();
      }
    });
  }

  if (fullscreenBtn) {
    fullscreenBtn.addEventListener('click', function () {
      if (!document.fullscreenElement && document.documentElement.requestFullscreen) {
        document.documentElement.requestFullscreen().catch(function () {});
      } else if (document.fullscreenElement && document.exitFullscreen) {
        document.exitFullscreen().catch(function () {});
      }
    });
  }

  advanceSlide();
  setInterval(pollServer, 3000);
})();
