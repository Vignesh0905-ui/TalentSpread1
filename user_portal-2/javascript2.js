  /* ---------- Helpers ---------- */
  function refreshIcons() {
    if (window.lucide && typeof window.lucide.createIcons === 'function') {
      window.lucide.createIcons();
    }
  }

  /* ---------- Single-page navigation (hash based) ---------- */
  const PAGES = ['home', 'search', 'upload', 'message', 'application', 'profile', 'connection', 'settings'];

  function route() {
    let id = (location.hash || '#home').slice(1);
    if (id === 'wanted') id = 'application';
    if (!PAGES.includes(id)) id = 'home';
    PAGES.forEach(p => {
      const section = document.getElementById(p);
      if (section) section.hidden = (p !== id);
    });
    document.querySelectorAll('[data-nav]').forEach(a => {
      const on = a.dataset.nav === id;
      a.classList.toggle('active', on);
      if (on) {
        a.setAttribute('aria-current', 'page');
      } else {
        a.removeAttribute('aria-current');
      }
    });
    window.scrollTo(0, 0);
    if (id === 'message' && typeof window.__tsLoadConversations === 'function') {
      window.__tsLoadConversations();
    }
  }
  window.addEventListener('hashchange', route);

  /* ---------- Home: follow & like ---------- */
  function toggleFollow(btn) {
    if (!btn) return;
    const following = btn.textContent.trim() === 'Following';
    if (following) {
      btn.textContent = 'Follow';
      btn.className = 'btn btn-sm btn-violet fw-semibold flex-shrink-0';
    } else {
      btn.textContent = 'Following';
      btn.className = 'btn btn-sm btn-surface text-secondary flex-shrink-0';
    }
  }
  function toggleLike(btn, base) {
    if (!btn) return;
    const span = btn.querySelector('span');
    if (!span) return;
    const active = btn.classList.contains('text-secondary');
    if (active) {
      btn.classList.remove('text-secondary', 'bg-surface-container-high');
      btn.classList.add('text-on-surface-variant');
      span.textContent = base;
    } else {
      btn.classList.add('text-secondary', 'bg-surface-container-high');
      btn.classList.remove('text-on-surface-variant');
      span.textContent = base + 1;
    }
  }

  /* ---------- Application ---------- */
  function filterApps(status, btn) {
    if (!btn) return;
    document.querySelectorAll('.app-tab').forEach(el => {
      el.classList.remove('btn-violet');
      el.classList.add('btn-chip');
    });
    btn.classList.remove('btn-chip');
    btn.classList.add('btn-violet');
    document.querySelectorAll('.app-card').forEach(card => {
      card.hidden = !(status === 'all' || card.dataset.status === status);
    });
  }
  function openDetail(house, project, role, date, status) {
    const modal = document.getElementById('detail-modal');
    if (!modal) return;
    const modalHouse = document.getElementById('modal-house');
    const modalProject = document.getElementById('modal-project');
    const modalRole = document.getElementById('modal-role');
    const modalDate = document.getElementById('modal-date');
    if (modalHouse) modalHouse.textContent = house;
    if (modalProject) modalProject.textContent = project + ' · ' + status;
    if (modalRole) modalRole.textContent = role;
    if (modalDate) modalDate.textContent = date;
    modal.hidden = false;
  }

  /* ---------- Profile tabs ---------- */
  function switchProfileTab(tab, btn) {
    if (!btn) return;
    document.querySelectorAll('.prof-tab').forEach(el => {
      el.classList.remove('btn-violet');
      el.classList.add('btn-chip');
    });
    btn.classList.remove('btn-chip');
    btn.classList.add('btn-violet');
    const portfolioPanel = document.getElementById('panel-portfolio');
    const connectionsPanel = document.getElementById('panel-connections');
    if (portfolioPanel) portfolioPanel.hidden = (tab !== 'portfolio');
    if (connectionsPanel) connectionsPanel.hidden = (tab !== 'connections');
  }

  /* ---------- Connection ---------- */
  function toggleLocation(btn) {
    if (!btn) return;
    const span = btn.querySelector('span');
    if (!span) return;
    const granted = btn.textContent.includes('Granted');
    if (granted) {
      btn.className = 'btn btn-sm btn-surface text-on-surface-variant fw-semibold d-inline-flex align-items-center gap-2 flex-shrink-0';
      span.textContent = 'Enable Location Sharing';
    } else {
      btn.className = 'btn btn-sm bg-success-container text-on-success-container fw-semibold d-inline-flex align-items-center gap-2 flex-shrink-0 border-0';
      span.textContent = 'Location Permission Granted';
    }
  }
  function sendRequest(btn) {
    if (!btn) return;
    btn.textContent = 'Pending Acceptance';
    btn.className = 'btn btn-sm bg-secondary-container text-on-secondary-container fw-semibold';
    btn.disabled = true;
  }

  /* ---------- Single DOM initialization ---------- */
  document.addEventListener('DOMContentLoaded', () => {
    route();
    refreshIcons();

    /* Upload: live portfolio preview & media type sync */
    const titleInput = document.getElementById('item-title');
    const descInput = document.getElementById('item-description');
    const typeSelect = document.getElementById('item-media-type');
    const urlInput = document.getElementById('item-url');
    const fileInput = document.getElementById('item-file');
    const thumbFileInput = document.getElementById('item-thumbnail-file');
    const thumbUrlInput = document.getElementById('item-thumbnail-url');
    const previewTitle = document.getElementById('preview-title');
    const previewDesc = document.getElementById('preview-desc');
    const previewType = document.getElementById('preview-type');
    const previewIconWrap = document.getElementById('preview-icon-wrap');
    const previewNote = document.getElementById('preview-file-note');

    if (titleInput && descInput && typeSelect) {
      const labels = { image: 'Image', video: 'Video', audio: 'Audio', document: 'Document', link: 'Link' };
      const icons = { image: 'image', video: 'film', audio: 'audio-lines', document: 'file-text', link: 'external-link' };
      const acceptByType = {
        image: '.jpg,.jpeg,.png,.webp,.gif',
        video: '.mp4,.webm,.mov',
        audio: '.mp3,.wav,.ogg',
        document: '.pdf',
      };

      const updatePreview = () => {
        if (previewTitle) previewTitle.textContent = titleInput.value.trim() || 'Untitled portfolio item';
        if (previewDesc) previewDesc.textContent = descInput.value.trim() || 'Add a title and description to preview how your portfolio item will look.';
        const type = typeSelect.value;
        if (previewType) previewType.textContent = labels[type] || type;

        if (fileInput) {
          const isLink = type === 'link';
          fileInput.disabled = isLink;
          if (isLink) {
            fileInput.value = '';
            fileInput.removeAttribute('accept');
          } else if (acceptByType[type]) {
            fileInput.setAttribute('accept', acceptByType[type]);
          }
        }

        if (urlInput) {
          urlInput.required = (type === 'link');
        }

        if (previewIconWrap) {
          const icon = icons[type] || 'image';
          if (previewIconWrap.dataset.icon !== icon) {
            previewIconWrap.dataset.icon = icon;
            previewIconWrap.innerHTML = '<i data-lucide="' + icon + '" width="32" height="32"></i>';
            refreshIcons();
          }
        }

        if (previewNote) {
          let note = type === 'link'
            ? 'Paste an external http(s) URL for this link item.'
            : 'Choose a file or paste an external URL.';
          if (fileInput && !fileInput.disabled && fileInput.files && fileInput.files.length > 0) {
            note = 'Selected file: ' + fileInput.files[0].name;
          } else if (urlInput && urlInput.value.trim() !== '') {
            note = 'External link: ' + urlInput.value.trim();
          }
          if (thumbFileInput && thumbFileInput.files && thumbFileInput.files.length > 0) {
            note += ' · Thumbnail: ' + thumbFileInput.files[0].name;
          } else if (thumbUrlInput && thumbUrlInput.value.trim() !== '') {
            note += ' · Custom thumbnail URL set';
          }
          previewNote.textContent = note;
        }
      };

      [titleInput, descInput, typeSelect, urlInput, fileInput, thumbFileInput, thumbUrlInput].forEach((el) => {
        if (!el) return;
        el.addEventListener('input', updatePreview);
        el.addEventListener('change', updatePreview);
      });
      updatePreview();
    }

    /* Prevent duplicate submissions on state-changing portal forms */
    document.querySelectorAll('#upload form[method="post"], #profile form[method="post"]').forEach((form) => {
      form.addEventListener('submit', (event) => {
        if (event.defaultPrevented) {
          return;
        }
        if (form.dataset.submitting === '1') {
          event.preventDefault();
          return;
        }
        form.dataset.submitting = '1';
        form.setAttribute('aria-busy', 'true');
      });
    });

    /* Connection: client-side city, category, search filter + basic SVG city map + visual talent profile */
    const connSearch = document.getElementById('conn-search');
    const connCity = document.getElementById('conn-city-filter');
    const connCat = document.getElementById('conn-cat-filter');
    const connAvail = document.getElementById('conn-avail-filter');
    const connItems = document.querySelectorAll('.conn-card-item');
    const connGrid = document.getElementById('conn-grid');
    const connEmpty = document.getElementById('conn-empty-filter');
    const connCountBadge = document.getElementById('conn-count-badge');
    const connMapCard = document.getElementById('conn-map-card');
    const connMapCanvas = document.getElementById('conn-map-canvas');
    const connMapViewport = document.getElementById('conn-map-viewport');
    const connMapDefs = document.getElementById('conn-map-defs');
    const connZoomIn = document.getElementById('conn-zoom-in');
    const connZoomOut = document.getElementById('conn-zoom-out');
    const connZoomReset = document.getElementById('conn-zoom-reset');
    const connZoomReadout = document.getElementById('conn-zoom-readout');
    const connViewBtns = document.querySelectorAll('.conn-view-btn');
    const mapDataEl = document.getElementById('conn-map-data');
    const mapMarkersEl = document.getElementById('conn-map-markers');
    const mapPopup = document.getElementById('conn-map-popup');
    const mapPopupTitle = document.getElementById('conn-map-popup-title');
    const mapPopupList = document.getElementById('conn-map-popup-list');
    const mapPopupClose = document.getElementById('conn-map-popup-close');
    const mapUnmapped = document.getElementById('conn-map-unmapped');

    /* Map-first view switcher: map | both | list */
    const setConnView = (mode) => {
      if (connMapCard) connMapCard.hidden = (mode === 'list');
      if (connGrid) connGrid.hidden = (mode === 'map');
      connViewBtns.forEach((b) => {
        const on = b.dataset.connView === mode;
        b.classList.toggle('active', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
    };
    if (connViewBtns.length > 0) {
      connViewBtns.forEach((b) => b.addEventListener('click', () => setConnView(b.dataset.connView || 'map')));
      setConnView('map');
    }

    /* Interactive SVG Pan & Zoom (approximate city-level map) */
    let mapScale = 1, mapTx = 0, mapTy = 0;
    const applyMapTransform = () => {
      if (!connMapViewport) return;
      const maxPan = 220 * (mapScale - 1) + 90;
      mapTx = Math.max(-maxPan, Math.min(maxPan, mapTx));
      mapTy = Math.max(-maxPan, Math.min(maxPan, mapTy));
      connMapViewport.setAttribute('transform', `translate(${mapTx.toFixed(1)} ${mapTy.toFixed(1)}) scale(${mapScale.toFixed(2)})`);
      if (connZoomReadout) connZoomReadout.textContent = mapScale.toFixed(1) + 'x';
    };
    const zoomMap = (delta) => {
      const next = Math.max(1, Math.min(4, Math.round((mapScale + delta) * 10) / 10));
      if (next === mapScale) return;
      const ratio = next / mapScale;
      mapTx = (mapTx - 210) * ratio + 210;
      mapTy = (mapTy - 225) * ratio + 225;
      mapScale = next;
      if (mapScale === 1) { mapTx = 0; mapTy = 0; }
      applyMapTransform();
    };
    if (connZoomIn) connZoomIn.addEventListener('click', () => zoomMap(0.5));
    if (connZoomOut) connZoomOut.addEventListener('click', () => zoomMap(-0.5));
    if (connZoomReset) connZoomReset.addEventListener('click', () => { mapScale = 1; mapTx = 0; mapTy = 0; applyMapTransform(); });
    if (connMapCanvas && connMapViewport) {
      let dragging = false, startX = 0, startY = 0, origTx = 0, origTy = 0, moved = false;
      connMapCanvas.addEventListener('wheel', (e) => {
        e.preventDefault();
        zoomMap(e.deltaY < 0 ? 0.3 : -0.3);
      }, { passive: false });
      connMapCanvas.addEventListener('pointerdown', (e) => {
        if (e.target.closest('.conn-marker-group') || e.target.closest('#conn-map-popup')) return;
        dragging = true; moved = false;
        startX = e.clientX; startY = e.clientY;
        origTx = mapTx; origTy = mapTy;
        connMapCanvas.classList.add('is-panning');
        try { connMapCanvas.setPointerCapture(e.pointerId); } catch (_) {}
      });
      connMapCanvas.addEventListener('pointermove', (e) => {
        if (!dragging) return;
        const rect = connMapCanvas.getBoundingClientRect();
        const factor = rect.width ? (420 / rect.width) : 1;
        const dx = (e.clientX - startX) * factor;
        const dy = (e.clientY - startY) * factor;
        if (Math.abs(dx) > 2 || Math.abs(dy) > 2) moved = true;
        mapTx = origTx + dx;
        mapTy = origTy + dy;
        applyMapTransform();
      });
      const endDrag = (e) => {
        if (!dragging) return;
        dragging = false;
        connMapCanvas.classList.remove('is-panning');
        try { connMapCanvas.releasePointerCapture(e.pointerId); } catch (_) {}
      };
      connMapCanvas.addEventListener('pointerup', endDrag);
      connMapCanvas.addEventListener('pointercancel', endDrag);
      applyMapTransform();
    }

    let connProfiles = [];
    const connProfileById = new Map();
    if (mapDataEl) {
      try {
        connProfiles = JSON.parse(mapDataEl.textContent || '[]');
        if (Array.isArray(connProfiles)) {
          connProfiles.forEach((p) => {
            if (p && p.user_id) connProfileById.set(String(p.user_id), p);
          });
        }
      } catch (_) {
        connProfiles = [];
      }
    }

    const triggerChatWithPeer = (peerUserId) => {
      if (!peerUserId) return;
      if (typeof window.__tsStartTalentChat === 'function') {
        window.__tsStartTalentChat(peerUserId);
      } else {
        location.hash = '#message';
      }
    };

    const makeAvatarEl = (p, size) => {
      const makeFallback = () => {
        const sp = document.createElement('span');
        sp.className = 'rounded-circle border border-secondary bg-surface-container-high d-inline-flex align-items-center justify-content-center fw-semibold flex-shrink-0';
        sp.style.width = size + 'px';
        sp.style.height = size + 'px';
        sp.style.fontSize = Math.max(12, Math.round(size * 0.34)) + 'px';
        sp.textContent = p.initials || 'TS';
        return sp;
      };
      if (p.avatar && /^(https?:\/\/|\.\.\/uploads\/)/i.test(p.avatar)) {
        const img = document.createElement('img');
        img.src = p.avatar;
        img.alt = p.name || 'Talent';
        img.width = size;
        img.height = size;
        img.className = 'rounded-circle border border-secondary obj-cover flex-shrink-0';
        img.addEventListener('error', () => img.replaceWith(makeFallback()), { once: true });
        return img;
      }
      return makeFallback();
    };

    const openTalentProfileData = (p) => {
      const modalEl = document.getElementById('talentProfileModal');
      if (!p || !modalEl) return;

      const setTxt = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.textContent = val || '';
      };

      const avWrap = document.getElementById('tpModalAvatarWrap');
      if (avWrap) {
        avWrap.innerHTML = '';
        avWrap.appendChild(makeAvatarEl(p, 84));
      }
      setTxt('tpModalName', p.name);
      setTxt('tpModalCategory', p.category);
      setTxt('tpModalHeadline', p.headline || '');
      setTxt('tpModalBio', p.bio || 'No bio added yet.');

      const badges = document.getElementById('tpModalBadges');
      if (badges) {
        badges.innerHTML = '';
        const addBadge = (txt, cls) => {
          if (!txt) return;
          const b = document.createElement('span');
          b.className = 'badge rounded-pill ' + cls;
          b.textContent = txt;
          badges.appendChild(b);
        };
        if (p.location) addBadge(p.location, 'bg-surface-container-high border text-on-surface');
        if (p.availability) addBadge(p.availability, 'bg-success-container text-on-success-container');
        if (p.experience_years !== null && p.experience_years !== undefined) {
          addBadge(p.experience_years + (p.experience_years === 1 ? ' yr exp' : ' yrs exp'), 'bg-surface-container-high border text-on-surface-variant');
        }
      }

      const skWrap = document.getElementById('tpModalSkillsWrap');
      const skList = document.getElementById('tpModalSkills');
      if (skWrap && skList) {
        skList.innerHTML = '';
        if (Array.isArray(p.skills) && p.skills.length > 0) {
          p.skills.forEach((sk) => {
            const s = document.createElement('span');
            s.className = 'badge rounded-pill bg-secondary-container text-on-secondary-container fw-normal';
            s.textContent = sk;
            skList.appendChild(s);
          });
          skWrap.hidden = false;
        } else {
          skWrap.hidden = true;
        }
      }

      const srWrap = document.getElementById('tpModalShowreelWrap');
      const srLink = document.getElementById('tpModalShowreel');
      if (srWrap && srLink) {
        if (p.showreel_url && /^https?:\/\//i.test(p.showreel_url)) {
          srLink.href = p.showreel_url;
          srWrap.hidden = false;
        } else {
          srWrap.hidden = true;
        }
      }

      const pfWrap = document.getElementById('tpModalPortfolioWrap');
      const pfGrid = document.getElementById('tpModalPortfolio');
      if (pfWrap && pfGrid) {
        pfGrid.innerHTML = '';
        if (Array.isArray(p.portfolio) && p.portfolio.length > 0) {
          p.portfolio.forEach((item) => {
            if (!item || !item.url || !/^(https?:\/\/|\.\.\/uploads\/)/i.test(item.url)) return;
            const col = document.createElement('div');
            col.className = 'col-sm-6';
            const card = document.createElement('div');
            card.className = 'border rounded-3 p-2 bg-surface-container-high h-100 d-flex flex-column gap-2';
            if (item.media_type === 'image' && item.thumbnail_url && /^(https?:\/\/|\.\.\/uploads\/)/i.test(item.thumbnail_url)) {
              const img = document.createElement('img');
              img.src = item.thumbnail_url;
              img.alt = item.title || 'Portfolio image';
              img.className = 'rounded-2 w-100';
              img.style.height = '130px';
              img.style.objectFit = 'cover';
              img.addEventListener('error', () => img.remove(), { once: true });
              card.appendChild(img);
            } else if (item.media_type === 'video' && /^\.\.\/uploads\/portfolio\//i.test(item.url)) {
              const vid = document.createElement('video');
              vid.src = item.url;
              vid.controls = true;
              vid.preload = 'metadata';
              vid.className = 'rounded-2 w-100';
              vid.style.maxHeight = '140px';
              card.appendChild(vid);
            }
            const t = document.createElement('div');
            t.className = 'small fw-semibold text-on-surface text-truncate';
            t.textContent = item.title || item.media_type;
            const a = document.createElement('a');
            a.href = item.url;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            a.className = 'small text-secondary text-decoration-none mt-auto';
            a.textContent = 'Open ' + (item.media_type || 'item');
            card.appendChild(t);
            card.appendChild(a);
            col.appendChild(card);
            pfGrid.appendChild(col);
          });
          pfWrap.hidden = pfGrid.children.length === 0;
        } else {
          pfWrap.hidden = true;
        }
      }

      const msgBtn = document.getElementById('tpModalMessageBtn');
      if (msgBtn) {
        msgBtn.setAttribute('data-peer-user-id', String(p.user_id));
      }

      if (window.bootstrap && typeof window.bootstrap.Modal === 'function') {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    };
    const openTalentProfile = (peerUserId) => {
      const p = connProfileById.get(String(peerUserId));
      if (p) openTalentProfileData(p);
    };
    window.__tsOpenTalentProfileData = openTalentProfileData;

    const tpMsgBtn = document.getElementById('tpModalMessageBtn');
    if (tpMsgBtn) {
      tpMsgBtn.addEventListener('click', () => {
        const peerId = tpMsgBtn.getAttribute('data-peer-user-id');
        const modalEl = document.getElementById('talentProfileModal');
        if (modalEl && window.bootstrap && typeof window.bootstrap.Modal === 'function') {
          window.bootstrap.Modal.getInstance(modalEl)?.hide();
        }
        if (peerId) triggerChatWithPeer(peerId);
      });
    }

    document.querySelectorAll('.js-view-talent-profile').forEach((btn) => {
      btn.addEventListener('click', () => {
        const peerId = btn.getAttribute('data-peer-user-id');
        if (peerId) openTalentProfile(peerId);
      });
    });

    if (mapPopupClose && mapPopup) {
      mapPopupClose.addEventListener('click', () => {
        mapPopup.hidden = true;
        mapMarkersEl?.querySelectorAll('.conn-marker-group').forEach((g) => g.classList.remove('is-active'));
      });
    }

    let activeCityKey = '';
    const renderCityPopup = (cityLabel, list) => {
      if (!mapPopup || !mapPopupList || !mapPopupTitle) return;
      mapPopupTitle.textContent = cityLabel + ' (' + list.length + ')';
      mapPopupList.innerHTML = '';
      list.forEach((p) => {
        const row = document.createElement('div');
        row.className = 'border rounded-2 p-2 d-flex flex-column gap-2';
        row.style.backgroundColor = '#16171a';
        row.style.borderColor = '#282a2c';

        const top = document.createElement('div');
        top.className = 'd-flex align-items-center gap-2 min-w-0';
        top.appendChild(makeAvatarEl(p, 36));
        const info = document.createElement('div');
        info.className = 'min-w-0';
        const nm = document.createElement('div');
        nm.className = 'small fw-semibold text-on-surface';
        nm.textContent = p.name;
        const cat = document.createElement('div');
        cat.className = 'small text-secondary';
        cat.style.fontSize = '.75rem';
        cat.textContent = p.category + (p.location ? ' · ' + p.location : '');
        info.appendChild(nm);
        info.appendChild(cat);
        top.appendChild(info);
        row.appendChild(top);

        if (p.availability) {
          const av = document.createElement('span');
          av.className = 'badge rounded-pill bg-success-container text-on-success-container align-self-start';
          av.style.fontSize = '.68rem';
          av.textContent = p.availability;
          row.appendChild(av);
        }
        if (p.headline) {
          const hl = document.createElement('p');
          hl.className = 'small text-on-surface-variant mb-0';
          hl.style.fontSize = '.78rem';
          hl.textContent = p.headline;
          row.appendChild(hl);
        }

        const actions = document.createElement('div');
        actions.className = 'd-flex gap-2 flex-wrap';
        const vp = document.createElement('button');
        vp.type = 'button';
        vp.className = 'btn btn-sm btn-surface fw-semibold py-0 px-2';
        vp.textContent = 'View Profile';
        vp.addEventListener('click', () => openTalentProfile(p.user_id));
        const mt = document.createElement('button');
        mt.type = 'button';
        mt.className = 'btn btn-sm btn-violet fw-semibold py-0 px-2';
        mt.textContent = 'Message Talent';
        mt.addEventListener('click', () => triggerChatWithPeer(p.user_id));
        actions.appendChild(vp);
        actions.appendChild(mt);
        row.appendChild(actions);
        mapPopupList.appendChild(row);
      });
      mapPopup.hidden = false;
    };

    const renderMapMarkers = (visibleIds) => {
      if (!mapMarkersEl) return;
      mapMarkersEl.innerHTML = '';
      if (connMapDefs) connMapDefs.innerHTML = '';
      const groups = new Map();
      let unmapped = 0;

      connProfiles.forEach((p) => {
        if (!visibleIds.has(String(p.user_id))) return;
        if (!Array.isArray(p.coords) || p.coords.length !== 2) {
          unmapped++;
          return;
        }
        const key = p.city_key || (p.coords[0] + ',' + p.coords[1]);
        if (!groups.has(key)) {
          groups.set(key, { key, label: p.city || 'City', x: p.coords[0], y: p.coords[1], items: [] });
        }
        groups.get(key).items.push(p);
      });

      if (mapUnmapped) {
        if (unmapped > 0) {
          mapUnmapped.textContent = unmapped + ' not pinned on map';
          mapUnmapped.hidden = false;
        } else {
          mapUnmapped.hidden = true;
        }
      }

      const ns = 'http://www.w3.org/2000/svg';
      let activeGroupStillVisible = false;
      groups.forEach((g) => {
        const lead = g.items[0];
        const rPin = g.items.length > 1 ? 15 : 13;
        const grp = document.createElementNS(ns, 'g');
        grp.setAttribute('class', 'conn-marker-group' + (g.key === activeCityKey ? ' is-active' : ''));
        grp.setAttribute('tabindex', '0');
        grp.setAttribute('role', 'button');
        grp.setAttribute('data-city-key', g.key);
        grp.setAttribute('aria-label', g.label + ' — ' + g.items.length + (g.items.length === 1 ? ' creator' : ' creators'));

        const pulse = document.createElementNS(ns, 'circle');
        pulse.setAttribute('class', 'conn-marker-pulse');
        pulse.setAttribute('cx', String(g.x));
        pulse.setAttribute('cy', String(g.y));
        pulse.setAttribute('r', String(rPin + 5));
        grp.appendChild(pulse);

        const ring = document.createElementNS(ns, 'circle');
        ring.setAttribute('class', 'conn-marker-ring');
        ring.setAttribute('cx', String(g.x));
        ring.setAttribute('cy', String(g.y));
        ring.setAttribute('r', String(rPin));
        grp.appendChild(ring);

        // Initials fallback always sits underneath avatar image
        const initTxt = document.createElementNS(ns, 'text');
        initTxt.setAttribute('class', 'conn-marker-initials');
        initTxt.setAttribute('x', String(g.x));
        initTxt.setAttribute('y', String(g.y));
        initTxt.textContent = lead.initials || 'TS';
        grp.appendChild(initTxt);

        // Snap Map circular avatar clipPath if real avatar exists
        if (connMapDefs && lead.avatar && /^(https?:\/\/|\.\.\/uploads\/)/i.test(lead.avatar)) {
          const clipId = 'conn-clip-' + g.key.replace(/[^a-z0-9]/gi, '_') + '-' + lead.user_id;
          const cp = document.createElementNS(ns, 'clipPath');
          cp.setAttribute('id', clipId);
          const cc = document.createElementNS(ns, 'circle');
          cc.setAttribute('cx', String(g.x));
          cc.setAttribute('cy', String(g.y));
          cc.setAttribute('r', String(rPin - 1.5));
          cp.appendChild(cc);
          connMapDefs.appendChild(cp);

          const img = document.createElementNS(ns, 'image');
          img.setAttribute('href', lead.avatar);
          img.setAttribute('x', String(g.x - (rPin - 1.5)));
          img.setAttribute('y', String(g.y - (rPin - 1.5)));
          img.setAttribute('width', String((rPin - 1.5) * 2));
          img.setAttribute('height', String((rPin - 1.5) * 2));
          img.setAttribute('preserveAspectRatio', 'xMidYMid slice');
          img.setAttribute('clip-path', `url(#${clipId})`);
          img.addEventListener('error', () => img.remove(), { once: true });
          grp.appendChild(img);
        }

        // Cluster count badge when multiple users share the same city
        if (g.items.length > 1) {
          const bx = g.x + rPin - 2;
          const by = g.y - rPin + 2;
          const cbg = document.createElementNS(ns, 'circle');
          cbg.setAttribute('class', 'conn-marker-cluster-bg');
          cbg.setAttribute('cx', String(bx));
          cbg.setAttribute('cy', String(by));
          cbg.setAttribute('r', '7.5');
          const cnt = document.createElementNS(ns, 'text');
          cnt.setAttribute('class', 'conn-marker-count');
          cnt.setAttribute('x', String(bx));
          cnt.setAttribute('y', String(by));
          cnt.textContent = String(g.items.length);
          grp.appendChild(cbg);
          grp.appendChild(cnt);
        }

        const label = document.createElementNS(ns, 'text');
        label.setAttribute('class', 'conn-marker-label');
        label.setAttribute('x', String(g.x + (g.x > 205 ? rPin + 6 : -(rPin + 6))));
        label.setAttribute('y', String(g.y + 4));
        label.setAttribute('text-anchor', g.x > 205 ? 'start' : 'end');
        label.textContent = g.label;
        grp.appendChild(label);

        const activate = () => {
          activeCityKey = g.key;
          mapMarkersEl.querySelectorAll('.conn-marker-group').forEach((el) => el.classList.remove('is-active'));
          grp.classList.add('is-active');
          renderCityPopup(g.label, g.items);
        };
        grp.addEventListener('click', activate);
        grp.addEventListener('keydown', (e) => {
          if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            activate();
          }
        });
        if (g.key === activeCityKey) activeGroupStillVisible = true;
        mapMarkersEl.appendChild(grp);
      });

      if (activeCityKey && !activeGroupStillVisible && mapPopup) {
        activeCityKey = '';
        mapPopup.hidden = true;
      }
    };

    const CATEGORY_ALIASES = {
      actor: ['actor', 'acting'],
      actress: ['actress', 'acting'],
      'supporting actor': ['supporting actor', 'acting'],
      cinematographer: ['cinematographer', 'cinematography', 'dop', 'director of photography'],
      'director of photography': ['director of photography', 'cinematography', 'cinematographer'],
      cameraman: ['cameraman', 'camera operator', 'cinematography'],
      'video editor': ['video editor', 'editor', 'editing'],
      'film editor': ['film editor', 'editor', 'editing'],
      'sound designer': ['sound designer', 'sound design', 'sound'],
      'music composer': ['music composer', 'musician', 'music'],
      'music director': ['music director', 'music'],
    };

    const matchesCategory = (itemCat, selectedCat) => {
      if (!selectedCat) return true;
      if (itemCat === selectedCat) return true;
      const aliases = CATEGORY_ALIASES[selectedCat] || [];
      return aliases.includes(itemCat);
    };

    const applyConnFilter = () => {
      const term = connSearch ? connSearch.value.trim().toLowerCase() : '';
      const locVal = connCity ? connCity.value : '';
      const cat = connCat ? connCat.value : '';
      const avail = connAvail ? connAvail.value : '';
      const visibleIds = new Set();
      let visible = 0;
      connItems.forEach((item) => {
        let okLoc = true;
        if (locVal.startsWith('state:')) {
          okLoc = (item.dataset.connState || '') === locVal.slice(6);
        } else if (locVal.startsWith('city:')) {
          okLoc = (item.dataset.connCity || '') === locVal.slice(5);
        } else if (locVal) {
          okLoc = (item.dataset.connCity || '') === locVal;
        }
        const okCat = matchesCategory(item.dataset.connCat || '', cat);
        const okAvail = !avail || item.dataset.connAvail === avail;
        const okTerm = !term || (item.dataset.connSearch || '').includes(term);
        const show = okLoc && okCat && okAvail && okTerm;
        item.hidden = !show;
        if (show) {
          visible++;
          if (item.dataset.connUserId) visibleIds.add(item.dataset.connUserId);
        }
      });
      if (connEmpty) connEmpty.hidden = visible > 0;
      if (connCountBadge) {
        connCountBadge.textContent = visible + (visible === 1 ? ' creator' : ' creators');
      }
      renderMapMarkers(visibleIds);
    };

    if (connSearch) connSearch.addEventListener('input', applyConnFilter);
    if (connCity) connCity.addEventListener('change', applyConnFilter);
    if (connCat) connCat.addEventListener('change', applyConnFilter);
    if (connAvail) connAvail.addEventListener('change', applyConnFilter);
    applyConnFilter();

    /* Real Talent-to-Talent Messaging */
    const msgSection = document.getElementById('message');
    if (msgSection) {
      const csrf = msgSection.getAttribute('data-csrf') || '';
      const convList = document.getElementById('msg-conv-list');
      const thread = document.getElementById('chat-thread');
      const searchInput = document.getElementById('msg-talent-search');
      const searchResults = document.getElementById('msg-talent-results');
      const peerAvatar = document.getElementById('msg-peer-avatar');
      const peerName = document.getElementById('msg-peer-name');
      const peerMeta = document.getElementById('msg-peer-meta');
      const refreshBtn = document.getElementById('msg-refresh-btn');
      const sendForm = document.getElementById('msg-send-form');
      const chatInput = document.getElementById('chat-input');
      const sendBtn = document.getElementById('msg-send-btn');
      const feedback = document.getElementById('msg-feedback');

      let activeConvId = 0;
      let searchTimer = null;
      let pollTimer = null;

      const showFeedback = (msg) => {
        if (!feedback) return;
        if (!msg) {
          feedback.hidden = true;
          feedback.textContent = '';
          return;
        }
        feedback.textContent = msg;
        feedback.hidden = false;
      };

      const fetchJson = async (url, options = {}) => {
        const res = await fetch(url, Object.assign({ credentials: 'same-origin' }, options));
        const data = await res.json().catch(() => ({ ok: false, error: 'Unexpected server response.' }));
        if (!res.ok || !data.ok) {
          throw new Error(data.error || 'Request failed.');
        }
        return data;
      };

      const setAvatarEl = (container, avatarUrl, initials, altText) => {
        if (!container) return;
        const safeInit = (initials || 'TS').toString().trim() || 'TS';
        const url = (avatarUrl || '').toString().trim();
        container.innerHTML = '';
        if (url && /^(https?:\/\/|\.\.\/uploads\/)/i.test(url)) {
          const img = document.createElement('img');
          img.src = url;
          img.alt = altText || 'Talent avatar';
          img.className = 'w-100 h-100';
          img.style.objectFit = 'cover';
          img.style.objectPosition = 'center';
          img.style.display = 'block';
          img.addEventListener('error', () => {
            if (img.parentNode === container) {
              container.innerHTML = '';
              container.textContent = safeInit;
            }
          }, { once: true });
          container.appendChild(img);
        } else {
          container.textContent = safeInit;
        }
      };
      window.__tsSetAvatarEl = setAvatarEl;

      const renderConversations = (items) => {
        if (!convList) return;
        convList.innerHTML = '';
        if (!Array.isArray(items) || items.length === 0) {
          const empty = document.createElement('p');
          empty.className = 'small text-on-surface-variant mb-0 px-1 py-2';
          empty.textContent = 'No conversations yet. Search for a registered talent above.';
          convList.appendChild(empty);
          return;
        }
        items.forEach((c) => {
          const btn = document.createElement('button');
          btn.type = 'button';
          const isActive = c.id === activeConvId;
          btn.className = 'w-100 text-start d-flex align-items-center gap-3 p-3 rounded-2 transition-state ' + (isActive ? 'border border-violet-60' : 'hover-surface border border-transparent');
          if (isActive) btn.style.backgroundColor = '#18191a';

          const badge = document.createElement('span');
          badge.className = 'rounded-circle border border-secondary bg-surface-container-high d-inline-flex align-items-center justify-content-center small fw-semibold flex-shrink-0 overflow-hidden';
          badge.style.width = '40px';
          badge.style.height = '40px';
          setAvatarEl(badge, c.peer_avatar, c.peer_initials || 'TS', c.peer_name || 'Talent');

          const meta = document.createElement('div');
          meta.className = 'min-w-0 flex-fill';

          const top = document.createElement('div');
          top.className = 'd-flex align-items-center justify-content-between gap-2';
          const nameSpan = document.createElement('span');
          nameSpan.className = 'small fw-semibold text-on-surface text-truncate';
          nameSpan.textContent = c.peer_name;
          top.appendChild(nameSpan);
          if (c.unread_count > 0) {
            const unread = document.createElement('span');
            unread.className = 'badge rounded-pill bg-primary text-on-primary flex-shrink-0';
            unread.textContent = String(c.unread_count);
            top.appendChild(unread);
          }

          const preview = document.createElement('p');
          preview.className = 'small text-on-surface-variant text-truncate mb-0';
          preview.textContent = c.last_body || c.peer_category || 'Start chatting';

          meta.appendChild(top);
          meta.appendChild(preview);
          btn.appendChild(badge);
          btn.appendChild(meta);
          btn.addEventListener('click', () => openConversation(c.id));
          convList.appendChild(btn);
        });
      };

      const renderMessages = (messages) => {
        if (!thread) return;
        thread.innerHTML = '';
        if (!Array.isArray(messages) || messages.length === 0) {
          const empty = document.createElement('div');
          empty.className = 'text-center text-on-surface-variant small my-auto py-4';
          empty.textContent = 'No messages yet. Say hello!';
          thread.appendChild(empty);
          return;
        }
        messages.forEach((m) => {
          const wrap = document.createElement('div');
          wrap.className = m.is_mine
            ? 'd-flex align-items-end justify-content-end gap-2 align-self-end'
            : 'd-flex align-items-end gap-2 align-self-start';
          wrap.style.maxWidth = '28rem';

          const bubble = document.createElement('div');
          bubble.className = m.is_mine
            ? 'bg-primary text-on-primary rounded-3 px-3 py-2 shadow'
            : 'bg-surface-container-high border rounded-3 px-3 py-2';

          const p = document.createElement('p');
          p.className = 'mb-0 small';
          p.style.whiteSpace = 'pre-wrap';
          p.textContent = m.body;

          const time = document.createElement('span');
          time.className = 'd-block mt-1 small opacity-75 tabular-nums' + (m.is_mine ? ' text-end' : '');
          time.style.fontSize = '0.7rem';
          time.textContent = m.created_at || '';

          bubble.appendChild(p);
          bubble.appendChild(time);
          wrap.appendChild(bubble);
          thread.appendChild(wrap);
        });
        thread.scrollTop = thread.scrollHeight;
      };

      const loadConversations = async () => {
        try {
          const data = await fetchJson('message_actions.php?action=list_conversations');
          renderConversations(data.conversations);
        } catch (err) {
          showFeedback(err.message);
        }
      };

      const openConversation = async (convId) => {
        activeConvId = convId;
        showFeedback('');
        try {
          const data = await fetchJson('message_actions.php?action=get_messages&conversation_id=' + encodeURIComponent(convId));
          if (peerAvatar) setAvatarEl(peerAvatar, data.conversation.peer_avatar, data.conversation.peer_initials || 'TS', data.conversation.peer_name || 'Talent');
          if (peerName) peerName.textContent = data.conversation.peer_name;
          if (peerMeta) peerMeta.textContent = data.conversation.peer_category || 'Talent Member';
          if (refreshBtn) refreshBtn.hidden = false;
          if (chatInput) {
            chatInput.disabled = false;
            chatInput.placeholder = 'Write a message...';
          }
          if (sendBtn) sendBtn.disabled = false;
          renderMessages(data.messages);
          loadConversations();
        } catch (err) {
          showFeedback(err.message);
        }
      };

      const startConversation = async (peerUserId) => {
        showFeedback('');
        try {
          const fd = new FormData();
          fd.append('csrf_token', csrf);
          fd.append('action', 'start_conversation');
          fd.append('peer_user_id', String(peerUserId));
          const data = await fetchJson('message_actions.php', { method: 'POST', body: fd });
          if (searchResults) {
            searchResults.hidden = true;
            searchResults.innerHTML = '';
          }
          if (searchInput) searchInput.value = '';
          location.hash = '#message';
          await openConversation(data.conversation_id);
        } catch (err) {
          showFeedback(err.message);
        }
      };

      if (searchInput && searchResults) {
        searchInput.addEventListener('input', () => {
          if (searchTimer) clearTimeout(searchTimer);
          const q = searchInput.value.trim();
          searchTimer = setTimeout(async () => {
            if (q === '') {
              searchResults.hidden = true;
              searchResults.innerHTML = '';
              return;
            }
            try {
              const data = await fetchJson('message_actions.php?action=search_talents&q=' + encodeURIComponent(q));
              searchResults.innerHTML = '';
              if (!data.talents.length) {
                const none = document.createElement('p');
                none.className = 'small text-on-surface-variant mb-0 px-2 py-1';
                none.textContent = 'No matching talent users found.';
                searchResults.appendChild(none);
              } else {
                data.talents.forEach((t) => {
                  const row = document.createElement('button');
                  row.type = 'button';
                  row.className = 'btn btn-sm btn-surface text-start d-flex justify-content-between align-items-center gap-2';
                  const left = document.createElement('span');
                  left.className = 'd-flex align-items-center gap-2 min-w-0';
                  const av = document.createElement('span');
                  av.className = 'rounded-circle border border-secondary bg-surface-container-high d-inline-flex align-items-center justify-content-center fw-semibold flex-shrink-0 overflow-hidden';
                  av.style.width = '28px';
                  av.style.height = '28px';
                  av.style.fontSize = '0.7rem';
                  setAvatarEl(av, t.avatar, t.initials || 'TS', t.name || 'Talent');
                  const label = document.createElement('span');
                  label.className = 'text-truncate';
                  label.textContent = t.name + (t.category ? ' · ' + t.category : '');
                  left.appendChild(av);
                  left.appendChild(label);
                  const cta = document.createElement('span');
                  cta.className = 'small text-secondary flex-shrink-0';
                  cta.textContent = 'Chat';
                  row.appendChild(left);
                  row.appendChild(cta);
                  row.addEventListener('click', () => startConversation(t.id));
                  searchResults.appendChild(row);
                });
              }
              searchResults.hidden = false;
            } catch (err) {
              showFeedback(err.message);
            }
          }, 220);
        });
      }

      if (sendForm && chatInput) {
        sendForm.addEventListener('submit', async (event) => {
          event.preventDefault();
          const body = chatInput.value.trim();
          if (!activeConvId || !body) return;
          showFeedback('');
          if (sendBtn) sendBtn.disabled = true;
          try {
            const fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('action', 'send_message');
            fd.append('conversation_id', String(activeConvId));
            fd.append('body', body);
            await fetchJson('message_actions.php', { method: 'POST', body: fd });
            chatInput.value = '';
            await openConversation(activeConvId);
          } catch (err) {
            showFeedback(err.message);
          } finally {
            if (sendBtn) sendBtn.disabled = false;
          }
        });
      }

      if (refreshBtn) {
        refreshBtn.addEventListener('click', () => {
          if (activeConvId) openConversation(activeConvId);
          else loadConversations();
        });
      }

      document.querySelectorAll('.js-start-talent-chat').forEach((btn) => {
        btn.addEventListener('click', () => {
          const peerId = btn.getAttribute('data-peer-user-id');
          if (peerId) startConversation(peerId);
        });
      });

      window.__tsLoadConversations = loadConversations;
      window.__tsStartTalentChat = startConversation;
      if (!msgSection.hidden) {
        loadConversations();
      }
      pollTimer = setInterval(() => {
        if (!msgSection.hidden) {
          if (activeConvId) openConversation(activeConvId);
          else loadConversations();
        }
      }, 10000);
      window.addEventListener('beforeunload', () => clearInterval(pollTimer));
    }

    /* Sidebar Talent Account Search & Read-Only Profile Discovery */
    const tsSearchInput = document.getElementById('ts-talent-search-input');
    const tsSearchStatus = document.getElementById('ts-talent-search-status');
    const tsSearchResults = document.getElementById('ts-talent-search-results');
    if (tsSearchInput && tsSearchStatus && tsSearchResults) {
      let tsSearchTimer = null;
      let tsSearchSeq = 0;

      const setSearchStatus = (text, isError = false) => {
        tsSearchStatus.textContent = text;
        tsSearchStatus.className = 'small ' + (isError ? 'text-danger' : 'text-on-surface-variant');
      };

      const renderSearchResults = (items, query) => {
        tsSearchResults.innerHTML = '';
        if (!Array.isArray(items) || items.length === 0) {
          setSearchStatus(query ? `No talent accounts found matching "${query}".` : 'No other talent accounts are available right now.');
          return;
        }
        setSearchStatus(`${items.length} matching talent ${items.length === 1 ? 'account' : 'accounts'}${query ? ` for "${query}"` : ''}.`);
        items.forEach((t) => {
          const btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'ts-search-result-row w-100 text-start d-flex align-items-center gap-3 px-2 py-3 border-0 border-bottom bg-transparent';
          btn.setAttribute('data-talent-user-id', String(t.user_id));

          const avWrap = document.createElement('span');
          avWrap.className = 'rounded-circle border border-secondary bg-surface-container-high d-inline-flex align-items-center justify-content-center small fw-semibold text-on-surface flex-shrink-0 overflow-hidden';
          avWrap.style.width = '44px';
          avWrap.style.height = '44px';
          if (t.avatar && /^(https?:\/\/|\.\.\/uploads\/)/i.test(t.avatar)) {
            const img = document.createElement('img');
            img.src = t.avatar;
            img.alt = t.name || 'Talent avatar';
            img.className = 'w-100 h-100';
            img.style.objectFit = 'cover';
            img.addEventListener('error', () => {
              avWrap.innerHTML = '';
              avWrap.textContent = t.initials || 'TS';
            }, { once: true });
            avWrap.appendChild(img);
          } else {
            avWrap.textContent = t.initials || 'TS';
          }

          const meta = document.createElement('div');
          meta.className = 'min-w-0 flex-fill';
          const nameEl = document.createElement('div');
          nameEl.className = 'fw-semibold text-on-surface text-truncate';
          nameEl.textContent = t.name || 'Talent Member';
          const subEl = document.createElement('div');
          subEl.className = 'small text-on-surface-variant text-truncate';
          subEl.textContent = [t.category || 'Talent', t.location || ''].filter(Boolean).join(' · ');
          meta.appendChild(nameEl);
          meta.appendChild(subEl);
          if (t.headline) {
            const hlEl = document.createElement('div');
            hlEl.className = 'small text-on-surface-variant text-truncate mt-1';
            hlEl.textContent = t.headline;
            meta.appendChild(hlEl);
          }

          const action = document.createElement('span');
          action.className = 'small fw-semibold text-secondary flex-shrink-0';
          action.textContent = 'View Profile';

          btn.appendChild(avWrap);
          btn.appendChild(meta);
          btn.appendChild(action);
          btn.addEventListener('click', async () => {
            btn.disabled = true;
            try {
              const res = await fetch('message_actions.php?action=get_talent_profile&user_id=' + encodeURIComponent(String(t.user_id)), { credentials: 'same-origin' });
              const data = await res.json().catch(() => ({ ok: false, error: 'Unable to load profile.' }));
              if (!res.ok || !data.ok || !data.profile) {
                throw new Error(data.error || 'Unable to load profile.');
              }
              if (typeof window.__tsOpenTalentProfileData === 'function') {
                window.__tsOpenTalentProfileData(data.profile);
              }
            } catch (err) {
              setSearchStatus(err.message || 'Could not load that talent profile.', true);
            } finally {
              btn.disabled = false;
            }
          });
          tsSearchResults.appendChild(btn);
        });
      };

      const runTalentSearch = async () => {
        const q = tsSearchInput.value.trim();
        const mySeq = ++tsSearchSeq;
        if (q === '') {
          tsSearchResults.innerHTML = '';
          setSearchStatus('Start typing to search registered talent accounts.');
          return;
        }
        setSearchStatus('Searching...');
        try {
          const res = await fetch('message_actions.php?action=discover_talents&q=' + encodeURIComponent(q), { credentials: 'same-origin' });
          const data = await res.json().catch(() => ({ ok: false, error: 'Unexpected server response.' }));
          if (mySeq !== tsSearchSeq) return;
          if (!res.ok || !data.ok) {
            throw new Error(data.error || 'Search failed.');
          }
          renderSearchResults(data.talents, q);
        } catch (err) {
          if (mySeq !== tsSearchSeq) return;
          tsSearchResults.innerHTML = '';
          setSearchStatus(err.message || 'Search is temporarily unavailable. Please try again.', true);
        }
      };

      tsSearchInput.addEventListener('input', () => {
        if (tsSearchTimer) clearTimeout(tsSearchTimer);
        tsSearchTimer = setTimeout(runTalentSearch, 220);
      });
    }

    /* Cursor-following spotlight for portal cards */
    const cardSelector = [
      '.bg-surface-container.border.rounded-3',
      '.bg-surface-container.border.rounded-4',
      '.bg-surface-container.border.rounded-2',
      '.creator-hero'
    ].join(',');

    document.querySelectorAll(cardSelector).forEach((card) => {
      card.classList.add('light-card');

      if (!card.querySelector(':scope > .light-glass-sheen')) {
        const sheen = document.createElement('span');
        sheen.className = 'light-glass-sheen';
        sheen.setAttribute('aria-hidden', 'true');
        card.appendChild(sheen);
      }
      if (!card.querySelector(':scope > .light-border-beam')) {
        const beam = document.createElement('span');
        beam.className = 'light-border-beam';
        beam.setAttribute('aria-hidden', 'true');
        card.appendChild(beam);
      }

      card.addEventListener('pointermove', (event) => {
        const rect = card.getBoundingClientRect();
        if (!rect.width || !rect.height) return;
        const x = ((event.clientX - rect.left) / rect.width) * 100;
        const y = ((event.clientY - rect.top) / rect.height) * 100;
        card.style.setProperty('--spot-x', `${x}%`);
        card.style.setProperty('--spot-y', `${y}%`);
      }, { passive: true });
      card.addEventListener('pointerleave', () => {
        card.style.setProperty('--spot-x', '50%');
        card.style.setProperty('--spot-y', '50%');
      }, { passive: true });
    });

    /* Global Dark / Light theme toggle (shared talentspread_theme key) */
    const THEME_KEY = 'talentspread_theme';
    const applyPortalTheme = (theme, persist) => {
      const next = theme === 'light' ? 'light' : 'dark';
      document.documentElement.setAttribute('data-theme', next);
      document.documentElement.setAttribute('data-bs-theme', next);
      const meta = document.querySelector('meta[name="theme-color"]');
      if (meta) meta.setAttribute('content', next === 'light' ? '#ffffff' : '#07080a');
      const label = next === 'light' ? 'Switch to dark mode' : 'Switch to light mode';
      const textLabel = next === 'light' ? 'Dark Mode' : 'Light Mode';
      document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
        btn.setAttribute('aria-label', label);
        btn.setAttribute('title', label);
        btn.setAttribute('aria-pressed', next === 'light' ? 'true' : 'false');
        const span = btn.querySelector('.ts-theme-label');
        if (span) span.textContent = textLabel;
      });
      if (persist) {
        try { window.localStorage.setItem(THEME_KEY, next); } catch (_) {}
      }
    };
    const initialTheme = document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
    applyPortalTheme(initialTheme, false);
    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const cur = document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
        applyPortalTheme(cur === 'light' ? 'dark' : 'light', true);
      });
    });
    window.addEventListener('storage', (event) => {
      if (event.key === THEME_KEY) {
        applyPortalTheme(event.newValue === 'light' ? 'light' : 'dark', false);
      }
    });
  });
  
