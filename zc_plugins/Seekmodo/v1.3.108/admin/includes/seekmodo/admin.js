(function () {
  'use strict';

  var boot = window.__SEEKMODO_ADMIN_BOOT__ || {};
  var root = document.getElementById('seekmodo-admin-root');
  if (!root) return;

  var NAV_ITEMS = [
    { id: 'overview', label: 'Overview', group: 'Workspace' },
    { id: 'analytics', label: 'Analytics', group: 'Workspace' },
    { id: 'settings', label: 'Settings', group: 'Workspace' },
    { id: 'search-ranking', label: 'Search & Ranking', group: 'Search & Discovery' },
    { id: 'typeahead', label: 'Typeahead / Suggest', group: 'Search & Discovery', feat: 'typeahead' },
    { id: 'recommendations', label: 'Recommendations', group: 'Search & Discovery', feat: 'recommendations' },
    { id: 'chat', label: 'Ask AI & Chat', group: 'Search & Discovery', feat: 'chat' },
    { id: 'vehicle-fitment', label: 'Vehicle Fitment', group: 'Search & Discovery', feat: 'fitment' },
    { id: 'merchandising', label: 'Merchandising', group: 'Search & Discovery' },
    { id: 'install', label: 'Installation setup', group: 'Manage' },
    { id: 'indexing', label: 'Indexing & Sync', group: 'Manage' }
  ];

  var PAGE_META = {
    'overview':        { group: 'Workspace', title: 'Overview', intro: 'Health, search mode, and live module status for your Zen Cart storefront.' },
    'analytics':       { group: 'Workspace', title: 'Analytics', intro: 'Search volume, click-through rate, zero-result queries, and conversion attribution.' },
    'settings':        { group: 'Workspace', title: 'Settings', intro: 'Connection, search mode, billing status, and indexing schedule.' },
    'search-ranking':  { group: 'Search & Discovery', title: 'Search & Ranking', intro: 'Configure SERP layout, ranking rules, stock policy, and zero-results copy.' },
    'typeahead':       { group: 'Search & Discovery', title: 'Typeahead / Suggest', intro: 'Choose a dropdown layout, tune colors and labels, and preview live.' },
    'recommendations': { group: 'Search & Discovery', title: 'Recommendations', intro: 'Enable product carousels across PDP, Cart, and Homepage placements.' },
    'chat':            { group: 'Search & Discovery', title: 'Ask AI & Shopper Chat', intro: 'Configure the storefront AI assistant and jump into centralized Inbox & Tickets.' },
    'vehicle-fitment': { group: 'Search & Discovery', title: 'Vehicle Fitment', intro: 'Configure Year / Make / Model fitment filtering and inspect catalog coverage.' },
    'merchandising':   { group: 'Search & Discovery', title: 'Merchandising', intro: 'Manage Synonyms, Pins, Deboosts, Redirects, and Promotional Banners.' },
    'install':         { group: 'Manage', title: 'Installation setup', intro: 'Verify PHP runtime, storefront shims, and gateway pairing step by step.' },
    'indexing':        { group: 'Manage', title: 'Indexing & Sync', intro: 'Trigger catalog pushes and review sync schedule and last-indexed status.' }
  };

  var VALID_PAGES = Object.keys(PAGE_META);
  function resolveHashPage() {
    var raw = (window.location.hash || '#overview').replace(/^#/, '').split('?')[0];
    return VALID_PAGES.indexOf(raw) !== -1 ? raw : 'overview';
  }

  var state = {
    page: resolveHashPage(),
    config: JSON.parse(JSON.stringify(boot.config || {})),
    mode: boot.mode || 'active',
    previewDevice: 'desktop',
    serpPreviewEmpty: false,
    analyticsWindow: '30d',
    analyticsData: null,
    analyticsErrors: null,
    analyticsError: null,
    analyticsLoading: false,
    unauthorized: !!boot.unauthorized,
    fitmentStats: null,
    fitmentError: null,
    fitmentLoading: false,
    merchTab: 'synonyms',
    merchItems: [],
    merchCounts: {},
    merchError: null,
    merchLoading: false,
    merchPrefill: null,
    merchEditing: null,
    installHealth: boot.installHealth || null,
    lastIndexedAt: boot.lastIndexedAt || '',
    fieldErrors: {},
    dirtySections: {},
    busy: false,
    reindexing: false,
    modeMenuOpen: false,
    modalOpen: false
  };

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function getPath(obj, path) {
    return path.split('.').reduce(function (a, k) { return a && a[k] !== undefined ? a[k] : undefined; }, obj);
  }
  function setPath(obj, path, val) {
    var parts = path.split('.');
    var cur = obj;
    for (var i = 0; i < parts.length - 1; i++) {
      if (!cur[parts[i]] || typeof cur[parts[i]] !== 'object') cur[parts[i]] = {};
      cur = cur[parts[i]];
    }
    cur[parts[parts.length - 1]] = val;
  }

  function showToast(msg, type) {
    var el = document.getElementById('sm-toast');
    if (!el) return;
    el.textContent = msg;
    el.className = 'sm-toast show ' + (type || 'ok');
    clearTimeout(showToast._t);
    showToast._t = setTimeout(function () { el.className = 'sm-toast'; }, 3400);
  }

  function apiCall(action, payload) {
    var body = { action: action, securityToken: boot.securityToken || '', payload: payload || {} };
    return fetch(boot.apiUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) {
      var ct = (r.headers.get('content-type') || '').toLowerCase();
      if (ct.indexOf('application/json') === -1) {
        if (r.status === 401 || r.status === 403 || r.redirected) {
          showToast('Admin session expired — reloading login page…', 'err');
          setTimeout(function () { window.location.reload(); }, 900);
          return Promise.reject(new Error('Admin session expired'));
        }
        return Promise.reject(new Error('Unexpected server response (' + r.status + ')'));
      }
      return r.json().then(function (data) {
        if (!r.ok && (!data || data.ok !== false)) {
          return Promise.reject(new Error((data && data.error) || ('HTTP ' + r.status)));
        }
        if (data && data.unauthorized) {
          state.unauthorized = true;
        }
        return data;
      });
    });
  }

  function hasDirty() {
    return Object.keys(state.dirtySections).some(function (k) { return !!state.dirtySections[k]; });
  }

  window.addEventListener('beforeunload', function (e) {
    if (hasDirty()) {
      e.preventDefault();
      e.returnValue = '';
    }
  });

  window.addEventListener('hashchange', function () {
    var next = resolveHashPage();
    if (next !== state.page) {
      if (hasDirty() && !window.confirm('You have unsaved changes. Leave this page anyway?')) {
        window.location.hash = '#' + state.page;
        return;
      }
      state.page = next;
      state.fieldErrors = {};
      render();
      loadPageData();
    }
  });

  function saveConfig(section, dataOverride) {
    if (state.busy) return;
    state.busy = true;
    state.fieldErrors = {};
    render();
    var payload = section && (dataOverride || state.config[section])
      ? { section: section, data: dataOverride || state.config[section] }
      : { config: state.config };
    apiCall('settings_save', payload).then(function (res) {
      state.busy = false;
      if (res && res.ok) {
        state.config = res.config || state.config;
        if (section) delete state.dirtySections[section];
        else state.dirtySections = {};
        if (state.config.settings && state.config.settings.mode) state.mode = state.config.settings.mode;
        var saveMsg = res.gateway_synced === true
          ? 'Saved & synced to Seekmodo Gateway'
          : (res.gateway_synced === null ? 'Saved' : 'Saved locally (not synced to Seekmodo yet)');
        showToast(saveMsg, 'ok');
      } else {
        state.fieldErrors = (res && res.errors) || {};
        showToast((res && res.error) || 'Failed to save settings', 'err');
      }
      render();
    }).catch(function (err) {
      state.busy = false;
      showToast('Error saving: ' + err.message, 'err');
      render();
    });
  }

  function restoreDefault(section) {
    var msg = section === 'settings'
      ? 'Restore default settings for this section? (Your current Search Mode and Auto-Promote setting will be preserved.)'
      : 'Restore default settings for this section?';
    if (!window.confirm(msg)) return;
    state.busy = true;
    render();
    apiCall('settings_restore_default', { section: section }).then(function (res) {
      state.busy = false;
      if (res && res.ok) {
        if (section && res.config && res.config[section]) {
          state.config[section] = res.config[section];
          delete state.dirtySections[section];
        } else if (res.config) {
          state.config = res.config;
          state.dirtySections = {};
        }
        state.fieldErrors = {};
        showToast('Restored defaults for ' + (section || 'all sections'), 'ok');
      } else {
        showToast((res && res.error) || 'Restore failed', 'err');
      }
      render();
    }).catch(function (err) {
      state.busy = false;
      showToast('Restore error: ' + err.message, 'err');
      render();
    });
  }

  function switchMode(newMode) {
    if (newMode === state.mode) {
      state.modeMenuOpen = false;
      render();
      return;
    }
    if (newMode === 'enforce' && !window.confirm('Switch storefront search to ENFORCE? Live shoppers will be served Seekmodo search results immediately.')) {
      return;
    }
    if (newMode === 'off' && !window.confirm('Turn Seekmodo search OFF? Storefront search will fall back to native Zen Cart search.')) {
      return;
    }
    state.modeMenuOpen = false;
    apiCall('mode_set', { mode: newMode }).then(function (res) {
      if (res && res.ok) {
        state.mode = res.mode;
        if (state.config.settings) state.config.settings.mode = res.mode;
        showToast('Search mode set to ' + res.mode.toUpperCase() + (res.gateway_synced ? '' : ' (saved locally — not synced to Seekmodo yet)'), 'ok');
        render();
      } else {
        showToast((res && res.error) || 'Failed to switch mode', 'err');
      }
    }).catch(function (err) {
      showToast('Mode switch failed: ' + err.message, 'err');
    });
  }

  function runConnectionCheck() {
    var body = document.getElementById('sm-modal-body');
    if (body) body.innerHTML = '<div style="padding:18px 0;color:#64748b"><span class="sm-spinner"></span>Checking connection, shims, and catalog index…</div>';
    apiCall('connection_check', {}).then(function (res) {
      if (res && res.ok && res.health) {
        state.installHealth = res.health;
        renderHealthModal(res.health);
      } else {
        if (body) body.innerHTML = '<div class="sm-banner warn">' + esc((res && res.error) || 'Connection check failed.') + '</div>';
      }
    }).catch(function (err) {
      if (body) body.innerHTML = '<div class="sm-banner warn">Connection check error: ' + esc(err.message) + '</div>';
    });
  }

  function openConnectionModal() {
    state.modalOpen = true;
    var modal = document.getElementById('sm-modal-backdrop');
    if (modal) modal.classList.add('open');
    runConnectionCheck();
  }

  function closeConnectionModal() {
    state.modalOpen = false;
    var modal = document.getElementById('sm-modal-backdrop');
    if (modal) modal.classList.remove('open');
  }

  function renderHealthModal(health) {
    var body = document.getElementById('sm-modal-body');
    if (!body) return;
    var rows = (health.checks || []).map(function (c) {
      var badge = c.status === 'ok' ? 'ok' : (c.status === 'warn' ? 'warn' : 'off');
      return '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;padding:12px 0;border-bottom:1px solid #f1f5f9">'
        + '<div><div style="font-weight:600;color:#111827">' + esc(c.title) + '</div><div style="font-size:12.5px;color:#64748b">' + esc(c.detail) + '</div></div>'
        + '<span class="sm-badge ' + badge + '">' + esc(c.status.toUpperCase()) + '</span></div>';
    }).join('');
    body.innerHTML = rows;
  }

  function isFeatureOn(feat) {
    var c = state.config;
    if (feat === 'typeahead') return !!(c.typeahead && c.typeahead.enabled);
    if (feat === 'recommendations') return !!(c.recommendations && c.recommendations.enabled);
    if (feat === 'chat') return !!((c.chat && c.chat.ask_ai_enabled) || (c.chat && c.chat.shopper_chat_enabled));
    if (feat === 'fitment') return !!(c.fitment && c.fitment.enabled);
    return false;
  }

  function errHtml(field) {
    return state.fieldErrors && state.fieldErrors[field]
      ? '<div class="sm-field-error">' + esc(state.fieldErrors[field]) + '</div>'
      : '';
  }

  function toggleRow(path, label, help, section) {
    var val = !!getPath(state.config, path);
    return '<div class="sm-toggle-row"><div><div style="font-weight:600;font-size:13.5px;color:#111827">' + esc(label) + '</div>'
      + (help ? '<div class="sm-help">' + esc(help) + '</div>' : '')
      + '</div><label class="sm-switch"><input type="checkbox" data-bind="' + esc(path) + '" data-section="' + esc(section || '') + '"' + (val ? ' checked' : '') + '><span class="sm-slider"></span></label></div>';
  }

  function colorField(path, label, section, errKey) {
    var val = getPath(state.config, path) || '#10b981';
    var hasErr = errKey && state.fieldErrors[errKey];
    return '<div class="sm-field"><label class="sm-label">' + esc(label) + '</label>'
      + '<div class="sm-color-wrap">'
      + '<input type="color" data-bind="' + esc(path) + '" data-section="' + esc(section || '') + '" value="' + esc(val) + '">'
      + '<input class="sm-input' + (hasErr ? ' sm-input-err' : '') + '" type="text" maxlength="7" data-color-hex="' + esc(path) + '" data-section="' + esc(section || '') + '" value="' + esc(val) + '">'
      + '</div>' + (errKey ? errHtml(errKey) : '') + '</div>';
  }

  function buildPreviewHtml(kind) {
    var c = state.config;
    var baseStyle = 'body{margin:0;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,sans-serif;background:#f8fafc;color:#111827;padding:14px;font-size:13px}';
    if (kind === 'serp') {
      var s = c.serp || {};
      var cols = state.previewDevice === 'mobile' ? (s.mobile_cols || 2) : (s.desktop_cols || 4);
      var customCss = String(s.custom_css || '').replace(/<\/style/gi, '<\\/style');
      var body = '';
      if (state.serpPreviewEmpty) {
        var fbs = String(s.fallback_queries || '').split(',').map(function (x) { return x.trim(); }).filter(Boolean);
        body = '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:24px;text-align:center">'
          + '<div style="font-weight:700;font-size:16px;margin-bottom:6px">' + esc(s.empty_headline || 'No products matched your search') + '</div>'
          + '<div style="color:#64748b;margin-bottom:14px">' + esc(s.empty_body || 'Try a different keyword or browse our popular categories.') + '</div>'
          + (fbs.length ? '<div style="display:flex;gap:6px;justify-content:center;flex-wrap:wrap">' + fbs.map(function (q) {
            return '<span style="background:#ecfdf5;color:#047857;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600">' + esc(q) + '</span>';
          }).join('') + '</div>' : '')
          + '</div>';
      } else {
        var cards = '';
        var hideOos = (s.stock_policy === 'exclude_all_oos' || s.stock_policy === 'exclude_unpurchasable');
        var demoteOos = (s.stock_policy === 'demote_unpurchasable' || s.stock_policy === 'demote_all_oos');
        var count = hideOos ? 3 : 4;
        for (var i = 1; i <= count; i++) {
          var isOos = (i === 4 && !hideOos);
          cards += '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px;opacity:' + (isOos && demoteOos ? '.55' : '1') + '">'
            + '<div style="height:64px;background:#e2e8f0;border-radius:6px;margin-bottom:8px"></div>'
            + '<div style="font-weight:600;margin-bottom:4px">Sample Product ' + i + (isOos ? ' <span style="font-size:10px;color:#b91c1c">(OOS)</span>' : '') + '</div>'
            + '<div style="color:#10b981;font-weight:700">$' + (29 + i * 10) + '.99</div></div>';
        }
        body = '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;font-size:12px;color:#64748b">'
          + '<span>Sort: <strong>' + esc(s.default_sort || 'relevance') + '</strong> · Stock: <strong>' + esc(s.stock_policy || 'demote_unpurchasable') + '</strong></span>'
          + (s.price_filter !== false ? '<span style="background:#fff;border:1px solid #cbd5e1;padding:2px 8px;border-radius:6px">Price filter: ON</span>' : '')
          + '</div>'
          + '<div style="display:grid;grid-template-columns:repeat(' + cols + ',minmax(0,1fr));gap:10px">' + cards + '</div>';
      }
      return '<!doctype html><html><head><style>' + baseStyle + customCss + '</style></head><body>' + body + '</body></html>';
    }
    if (kind === 'typeahead') {
      var t = c.typeahead || {};
      var maxP = Math.max(2, Math.min(15, Number(t.max_products || 6)));
      var layout = t.layout || 'split-rail';
      var shadowCss = t.shadow !== false ? 'box-shadow:0 12px 30px rgba(17,24,39,.14);' : 'box-shadow:none;';
      var prodCards = '';
      for (var p = 1; p <= Math.min(maxP, 6); p++) {
        prodCards += '<div style="display:flex;gap:8px;align-items:center;padding:6px;border:1px solid #f1f5f9;border-radius:8px;margin-bottom:6px">'
          + '<div style="width:34px;height:34px;border-radius:6px;background:#e2e8f0;flex-shrink:0"></div>'
          + '<div><div style="font-weight:600;font-size:12px">Sample Product ' + p + '</div><div style="color:' + esc(t.accent_color || '#10b981') + ';font-weight:700;font-size:11.5px">$' + (19 + p * 10) + '.00</div></div></div>';
      }
      var sideHtml = '';
      if (t.show_recent !== false) {
        sideHtml += '<div style="font-size:10px;text-transform:uppercase;color:#64748b;font-weight:700;margin-bottom:4px">Recent</div><div style="font-size:12px;margin-bottom:8px">brake pads</div>';
      }
      if (t.show_popular !== false) {
        sideHtml += '<div style="font-size:10px;text-transform:uppercase;color:#64748b;font-weight:700;margin-bottom:4px">' + esc(t.header_popular || 'Popular Searches') + '</div><div style="font-size:12px;margin-bottom:8px">oil filter · spark plugs</div>';
      }
      if (t.show_categories !== false) {
        sideHtml += '<div style="font-size:10px;text-transform:uppercase;color:#64748b;font-weight:700;margin-bottom:4px">' + esc(t.header_categories || 'Categories') + '</div><div style="font-size:12px">Brakes &amp; Rotors</div>';
      }
      var gridStyle = (layout === 'split-rail' && state.previewDevice !== 'mobile' && sideHtml)
        ? 'display:grid;grid-template-columns:130px 1fr;gap:12px'
        : 'display:block';
      var prodWrapStyle = (layout === 'grid-cards' || layout === 'visual-gallery')
        ? 'display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px'
        : 'display:block';
      return '<!doctype html><html><head><style>' + baseStyle + '</style></head><body>'
        + '<div style="background:' + esc(t.surface_color || '#ffffff') + ';color:' + esc(t.text_color || '#111827') + ';border:1px solid #e2e8f0;border-radius:' + Number(t.border_radius || 12) + 'px;' + shadowCss + 'padding:12px">'
        + '<div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #f1f5f9;padding-bottom:8px;margin-bottom:10px"><strong style="color:' + esc(t.accent_color || '#10b981') + '">Search: "brake"</strong><span style="font-size:11px;color:#64748b">' + esc(layout) + ' · max ' + maxP + '</span></div>'
        + '<div style="' + gridStyle + '">'
        + (sideHtml && layout !== 'minimal-bar' ? '<div style="border-right:1px solid #f1f5f9;padding-right:10px">' + sideHtml + '</div>' : '')
        + '<div><div style="font-size:10px;text-transform:uppercase;color:#64748b;font-weight:700;margin-bottom:6px">' + esc(t.header_products || 'Products') + '</div><div style="' + prodWrapStyle + '">' + prodCards + '</div></div>'
        + '</div></div></body></html>';
    }
    if (kind === 'recommendations') {
      var r = c.recommendations || {};
      var rPl = r.placements || {};
      var placements = [
        { k: 'pdp_related', label: 'PDP Related' },
        { k: 'pdp_also_bought', label: 'Also Bought' },
        { k: 'pdp_also_viewed', label: 'Also Viewed' },
        { k: 'cart_cross_sell', label: 'Cart Cross-Sell' },
        { k: 'home_trending', label: 'Home Trending' }
      ];
      var blocks = placements.filter(function (pl) { return rPl[pl.k] && rPl[pl.k].enabled; }).map(function (pl) {
        var cfg = rPl[pl.k] || {};
        var cols = state.previewDevice === 'mobile' ? (cfg.mobile_cols || 2) : (cfg.desktop_cols || 4);
        var items = Math.min(Number(cfg.max_items || 4), cols);
        var cells = '';
        for (var j = 1; j <= items; j++) {
          cells += '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:8px"><div style="height:44px;background:#e2e8f0;border-radius:5px;margin-bottom:6px"></div><div style="font-weight:600;font-size:11.5px">Item ' + j + '</div><div style="color:' + esc(r.accent_color || '#10b981') + ';font-weight:700;font-size:11px">$39.00</div></div>';
        }
        return '<div style="margin-bottom:14px"><div style="font-weight:700;font-size:13px;margin-bottom:6px">' + esc(cfg.heading || pl.label) + ' <span style="font-weight:400;font-size:11px;color:#64748b">(max ' + Number(cfg.max_items || 4) + ')</span></div>'
          + '<div style="display:grid;grid-template-columns:repeat(' + cols + ',minmax(0,1fr));gap:8px">' + cells + '</div></div>';
      }).join('');
      return '<!doctype html><html><head><style>' + baseStyle + '</style></head><body>'
        + '<div style="font-size:11.5px;color:#64748b;margin-bottom:8px">Exclude out-of-stock: <strong>' + (r.exclude_oos !== false ? 'Yes' : 'No') + '</strong></div>'
        + (blocks || '<div style="color:#64748b;padding:24px;text-align:center">All recommendation placements are currently disabled.</div>')
        + '</body></html>';
    }
    if (kind === 'fitment') {
      var f = c.fitment || {};
      return '<!doctype html><html><head><style>' + baseStyle + '</style></head><body>'
        + '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px">'
        + '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px"><strong style="font-size:13px">Select Your Vehicle</strong><span style="font-size:11px;color:#64748b">' + esc(f.picker_placement || 'header') + ' · ' + esc(f.filter_mode || 'strict') + '</span></div>'
        + '<div style="display:grid;grid-template-columns:' + (state.previewDevice === 'mobile' ? '1fr' : 'repeat(3,1fr) auto') + ';gap:8px">'
        + '<select style="padding:7px;border:1px solid #cbd5e1;border-radius:8px"><option>2024</option></select>'
        + '<select style="padding:7px;border:1px solid #cbd5e1;border-radius:8px"><option>Toyota</option></select>'
        + '<select style="padding:7px;border:1px solid #cbd5e1;border-radius:8px"><option>Tacoma</option></select>'
        + '<button style="background:#10b981;color:#fff;border:0;border-radius:8px;padding:7px 14px;font-weight:600">Find Parts</button>'
        + '</div></div></body></html>';
    }
    var ch = c.chat || {};
    var align = ch.corner === 'bottom-left' ? 'flex-start' : 'flex-end';
    var anyOn = ch.ask_ai_enabled || ch.shopper_chat_enabled;
    return '<!doctype html><html><head><style>' + baseStyle + 'body{display:flex;flex-direction:column;justify-content:flex-end;align-items:' + align + ';min-height:430px}</style></head><body>'
      + (!anyOn ? '<div style="align-self:center;color:#64748b">Both Ask AI and Shopper Chat are disabled.</div>' : (
        '<div style="width:280px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden;box-shadow:0 12px 30px rgba(17,24,39,.14)">'
        + '<div style="background:' + esc(ch.accent_color || '#10b981') + ';color:#fff;padding:12px 14px;font-weight:700;display:flex;justify-content:space-between;align-items:center"><span>' + (ch.ask_ai_enabled ? 'Ask AI Assistant' : 'Storefront Chat') + '</span>'
        + (ch.auto_open ? '<span style="font-size:10px;opacity:.9">Auto ' + Number(ch.auto_open_seconds || 15) + 's</span>' : '') + '</div>'
        + '<div style="padding:14px;font-size:13px;color:#334155">' + esc(ch.greeting_text || 'Hi! How can we help?') + '</div>'
        + (ch.order_lookup_enabled !== false ? '<div style="padding:0 14px 10px;font-size:11.5px;color:#047857">✓ Order status lookup enabled</div>' : '')
        + '<div style="padding:10px 14px;border-top:1px solid #f1f5f9"><div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:8px;color:#94a3b8">Ask a question…</div></div></div>'
      ))
      + '</body></html>';
  }

  function previewColumn(kind) {
    return '<div class="sm-card sm-preview-card"><div class="sm-preview-bar"><strong style="font-size:13.5px">Live Preview</strong>'
      + '<div style="display:flex;gap:8px;align-items:center">'
      + (kind === 'serp' ? '<button class="sm-btn" type="button" data-toggle-empty-preview>' + (state.serpPreviewEmpty ? 'Show Results' : 'Preview Empty State') + '</button>' : '')
      + '<div class="sm-seg">'
      + '<button type="button" data-device="desktop" class="' + (state.previewDevice === 'desktop' ? 'active' : '') + '">Desktop</button>'
      + '<button type="button" data-device="mobile" class="' + (state.previewDevice === 'mobile' ? 'active' : '') + '">Mobile (350px)</button>'
      + '</div></div></div><div class="sm-preview-stage">'
      + '<iframe class="sm-preview-iframe ' + (state.previewDevice === 'mobile' ? 'mobile' : '') + '" sandbox="allow-same-origin" srcdoc="' + esc(buildPreviewHtml(kind)) + '"></iframe>'
      + '</div></div>';
  }

  function renderOverview() {
    var html = '';
    if (boot.updateAvailable) {
      html += '<div class="sm-banner warn"><div><strong>Connector update available:</strong> v' + esc(boot.currentVersion) + ' → v' + esc(boot.latestVersion) + '</div>'
        + '<form method="post" data-confirm="Upgrade Seekmodo connector files from v' + esc(boot.currentVersion) + ' to v' + esc(boot.latestVersion) + '?"><input type="hidden" name="securityToken" value="' + esc(boot.securityToken) + '"><input type="hidden" name="action" value="apply_update"><button class="sm-btn sm-btn-primary" type="submit">Upgrade now</button></form></div>';
    }
    if (!boot.isPaired) {
      html += '<div class="sm-hero"><h2>Connect your Zen Cart store to Seekmodo</h2>'
        + '<p>Pair in one click to unlock AI-powered search, instant typeahead, merchandising rules, product recommendations, and live conversion analytics.</p>'
        + '<form method="post"><input type="hidden" name="securityToken" value="' + esc(boot.securityToken) + '"><input type="hidden" name="action" value="pair"><button class="sm-btn sm-btn-primary" type="submit">Pair with Seekmodo →</button></form></div>';
    }
    var hasHealth = !!(state.installHealth && state.installHealth.present_shims);
    var presentShims = hasHealth ? state.installHealth.present_shims.length : 0;
    var totalShims = hasHealth ? (presentShims + ((state.installHealth.missing_shims || []).length)) : 0;
    var shimsVal = hasHealth && totalShims > 0 ? (presentShims + '/' + totalShims) : '—';

    html += '<div class="sm-grid sm-grid-4" style="margin-bottom:18px">'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Search Mode</div><div class="sm-kpi-val" style="text-transform:uppercase">' + esc(state.mode) + '</div>'
      + '<div class="sm-kpi-meta"><select class="sm-select" style="padding:4px 8px;font-size:12px;margin-top:4px" data-quick-mode>'
      + ['off', 'shadow', 'active', 'enforce'].map(function (m) { return '<option value="' + m + '"' + (state.mode === m ? ' selected' : '') + '>' + m.toUpperCase() + '</option>'; }).join('')
      + '</select></div></div>'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Connection</div><div class="sm-kpi-val">' + (boot.isPaired ? 'Paired' : 'Unpaired') + '</div><div class="sm-kpi-meta">' + esc(boot.tenantId || 'No tenant ID') + '</div></div>'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Storefront Shims</div><div class="sm-kpi-val">' + shimsVal + '</div><div class="sm-kpi-meta">Zero core template edits</div></div>'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Billing Status</div><div class="sm-kpi-val">' + esc(boot.billingStatus === 'cancelled' ? 'Paused' : (boot.isPaired ? 'Active' : 'Unpaired')) + '</div><div class="sm-kpi-meta">Connector v' + esc(boot.currentVersion) + '</div></div>'
      + '</div>';

    html += '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Storefront Features</h3><p class="sm-card-sub">Toggle modules on/off or jump directly into each editor.</p></div></div>'
      + '<div class="sm-grid sm-grid-3">'
      + featureTile('Typeahead / Suggest', 'typeahead', 'typeahead.enabled', 'Instant search dropdown with 5 layouts.')
      + featureTile('Recommendations', 'recommendations', 'recommendations.enabled', 'PDP, Cart, and Homepage product carousels.')
      + featureTile('Ask AI & Chat', 'chat', 'chat.ask_ai_enabled', 'AI shopping assistant + centralized Inbox & Tickets.')
      + featureTile('Vehicle Fitment', 'vehicle-fitment', 'fitment.enabled', 'Year / Make / Model fitment picker and filtering.')
      + '<div class="sm-kpi"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px"><strong>Merchandising</strong><span class="sm-badge ' + (boot.isPaired ? 'ok' : 'off') + '">' + (boot.isPaired ? 'Ready' : 'Unpaired') + '</span></div>'
      + '<div class="sm-help" style="margin-bottom:12px">Synonyms, Pins, Deboosts, Redirects, and Banners.</div>'
      + '<button class="sm-btn" type="button" data-nav="merchandising">Configure →</button></div>'
      + '</div></div>';

    html += '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Centralized Support &amp; Inbox</h3><p class="sm-card-sub">Chat Inbox and Support Tickets are hosted in the Seekmodo Portal.</p></div></div>'
      + '<div style="display:flex;gap:10px;flex-wrap:wrap">'
      + '<a class="sm-btn sm-btn-primary" href="' + esc(boot.portalInboxUrl) + '" target="_blank" rel="noopener">Open Seekmodo Chat Inbox ↗</a>'
      + '<a class="sm-btn" href="' + esc(boot.portalTicketsUrl) + '" target="_blank" rel="noopener">Open Seekmodo Tickets ↗</a>'
      + '</div></div>';
    return html;
  }

  function featureTile(title, nav, bindPath, desc) {
    var on = !!getPath(state.config, bindPath);
    var sec = bindPath.split('.')[0];
    return '<div class="sm-kpi"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px"><strong>' + esc(title) + '</strong>'
      + '<label class="sm-switch"><input type="checkbox" data-tile-toggle="' + esc(bindPath) + '" data-section="' + esc(sec) + '"' + (on ? ' checked' : '') + '><span class="sm-slider"></span></label></div>'
      + '<div class="sm-help" style="margin-bottom:12px">' + esc(desc) + '</div>'
      + '<button class="sm-btn" type="button" data-nav="' + esc(nav) + '">Configure →</button></div>';
  }

  function renderAnalytics() {
    var d = state.analyticsData;
    var errBanner = '';
    if (state.analyticsError) {
      errBanner = '<div class="sm-banner warn">' + esc(state.analyticsError) + '</div>';
    } else if (state.analyticsErrors && Object.keys(state.analyticsErrors).length > 0) {
      errBanner = '<div class="sm-banner warn">Some analytics calls failed: ' + esc(Object.keys(state.analyticsErrors).join(', ')) + '</div>';
    }
    var html = '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Search Analytics (' + esc(state.analyticsWindow) + ')</h3><p class="sm-card-sub">Live metrics from Seekmodo Gateway</p></div>'
      + '<div style="display:flex;gap:8px;align-items:center"><div class="sm-seg">'
      + ['7d', '30d', '90d'].map(function (w) { return '<button type="button" data-window="' + w + '" class="' + (state.analyticsWindow === w ? 'active' : '') + '">' + w + '</button>'; }).join('')
      + '</div><a class="sm-btn" href="' + esc(boot.portalUrl) + '/analytics" target="_blank" rel="noopener">Full Analytics ↗</a></div></div>'
      + errBanner;

    if (!boot.isPaired) {
      html += '<div class="sm-help">Pair your store to load live analytics.</div></div>';
      return html;
    }
    if (state.analyticsLoading && !d) {
      html += '<div class="sm-help" style="padding:20px 0"><span class="sm-spinner"></span>Loading live analytics from Seekmodo Gateway…</div></div>';
      return html;
    }
    if (!d) {
      html += '<div class="sm-help" style="padding:20px 0">No analytics data available.</div></div>';
      return html;
    }

    var topQ = (d.top_queries && (d.top_queries.rows || d.top_queries.queries)) || [];
    var zeroQ = (d.zero_results && (d.zero_results.rows || d.zero_results.queries)) || [];
    var topP = (d.top_products && (d.top_products.rows || d.top_products.products)) || [];
    var revRows = (d.revenue && (d.revenue.rows || d.revenue.queries)) || [];
    var revTotals = (d.revenue && d.revenue.totals) || {};
    var st = d.search_types || {};
    var ctrPoints = (d.ctr_trend && (d.ctr_trend.points || d.ctr_trend.rows)) || [];

    var kwCount = Number((st.keyword && typeof st.keyword === 'object') ? (st.keyword.search_count || 0) : (st.keyword || 0));
    var vehCount = Number((st.vehicle && typeof st.vehicle === 'object') ? (st.vehicle.search_count || 0) : (st.vehicle || 0));
    var hybCount = Number((st.hybrid && typeof st.hybrid === 'object') ? (st.hybrid.search_count || 0) : (st.hybrid || 0));
    var totalSearches = Number(st.total_searches || (kwCount + vehCount + hybCount));

    // Prefer ctr_trend totals (full window) over top-20 sum (SM-173 QA #10)
    var trendSearches = ctrPoints.reduce(function (a, p) { return a + Number(p.searches || 0); }, 0);
    var trendClicks = ctrPoints.reduce(function (a, p) { return a + Number(p.clicks || 0); }, 0);
    var totalClicks = trendClicks > 0 ? trendClicks : topQ.reduce(function (a, q) { return a + Number(q.clicks || 0); }, 0);
    var ctrDenom = trendSearches > 0 ? trendSearches : totalSearches;
    var ctrPct = ctrDenom > 0 ? ((totalClicks / ctrDenom) * 100).toFixed(1) + '%' : '0.0%';

    var zeroTotal = Number((d.zero_results && d.zero_results.total_zero_searches) || zeroQ.reduce(function (a, q) { return a + Number(q.count || q.searches || 0); }, 0));
    var zeroRate = totalSearches > 0 ? ((zeroTotal / totalSearches) * 100).toFixed(1) + '%' : '0.0%';
    var revCents = Number(revTotals.revenue_cents || 0);
    var revOrders = Number(revTotals.orders || 0);

    html += '<div class="sm-grid sm-grid-4" style="margin-bottom:20px">'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Total Searches</div><div class="sm-kpi-val">' + totalSearches.toLocaleString() + '</div><div class="sm-kpi-meta">Keyword: ' + kwCount.toLocaleString() + ' · Vehicle: ' + vehCount.toLocaleString() + ' · Hybrid: ' + hybCount.toLocaleString() + '</div></div>'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Click-Through Rate</div><div class="sm-kpi-val">' + ctrPct + '</div><div class="sm-kpi-meta">' + totalClicks.toLocaleString() + ' tracked clicks</div></div>'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Zero-Result Rate</div><div class="sm-kpi-val">' + zeroRate + '</div><div class="sm-kpi-meta">' + zeroQ.length + ' unique zero-result queries</div></div>'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Attributed Revenue</div><div class="sm-kpi-val">$' + (revCents / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</div><div class="sm-kpi-meta">' + revOrders.toLocaleString() + ' orders attributed</div></div>'
      + '</div>';

    html += '<div class="sm-grid sm-grid-2" style="margin-bottom:20px">'
      + '<div><h4 style="margin:0 0 10px">Top Search Queries</h4><div class="sm-table-wrap"><table class="sm-table"><thead><tr><th>Query</th><th>Searches</th><th>Clicks</th><th>CTR</th></tr></thead><tbody>'
      + (topQ.length ? topQ.slice(0, 10).map(function (q) {
        var ctrVal = q.ctr != null ? (Number(q.ctr) * 100).toFixed(1) + '%' : '0.0%';
        return '<tr><td><strong>' + esc(q.keyword || q.query || '—') + '</strong></td><td>' + Number(q.searches || q.count || 0).toLocaleString() + '</td><td>' + Number(q.clicks || 0).toLocaleString() + '</td><td>' + ctrVal + '</td></tr>';
      }).join('') : '<tr><td colspan="4" class="sm-help">No data for this window yet.</td></tr>')
      + '</tbody></table></div></div>'
      + '<div><h4 style="margin:0 0 10px">Zero-Result Queries</h4><div class="sm-table-wrap"><table class="sm-table"><thead><tr><th>Query</th><th>Count</th><th>Quick Fix</th></tr></thead><tbody>'
      + (zeroQ.length ? zeroQ.slice(0, 10).map(function (q) {
        var kw = String(q.keyword || q.query || '');
        return '<tr><td><strong>' + esc(kw || '—') + '</strong></td><td>' + Number(q.count || q.searches || 0).toLocaleString() + '</td>'
          + '<td style="white-space:nowrap"><button class="sm-btn" style="padding:3px 8px;font-size:11.5px;margin-right:4px" type="button" data-quick-fix="synonyms" data-q="' + esc(kw) + '">+ Synonym</button>'
          + '<button class="sm-btn" style="padding:3px 8px;font-size:11.5px" type="button" data-quick-fix="redirects" data-q="' + esc(kw) + '">+ Redirect</button></td></tr>';
      }).join('') : '<tr><td colspan="3" class="sm-help">No zero-result queries in this window.</td></tr>')
      + '</tbody></table></div></div></div>';

    html += '<div class="sm-grid sm-grid-2">'
      + '<div><h4 style="margin:0 0 10px">Top Clicked Products</h4><div class="sm-table-wrap"><table class="sm-table"><thead><tr><th>Product</th><th>Clicks</th><th>Top Query</th></tr></thead><tbody>'
      + (topP.length ? topP.slice(0, 10).map(function (p) {
        return '<tr><td><strong>' + esc(p.product_name || p.name || ('#' + (p.product_id || ''))) + '</strong></td><td>' + Number(p.clicks || 0).toLocaleString() + '</td><td>' + esc(p.top_keyword || '—') + '</td></tr>';
      }).join('') : '<tr><td colspan="3" class="sm-help">No product click data yet.</td></tr>')
      + '</tbody></table></div></div>'
      + '<div><h4 style="margin:0 0 10px">Revenue by Query</h4><div class="sm-table-wrap"><table class="sm-table"><thead><tr><th>Query</th><th>Orders</th><th>Revenue</th></tr></thead><tbody>'
      + (revRows.length ? revRows.slice(0, 10).map(function (r) {
        return '<tr><td><strong>' + esc(r.keyword || r.query || '—') + '</strong></td><td>' + Number(r.orders || 0).toLocaleString() + '</td><td>$' + (Number(r.revenue_cents || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</td></tr>';
      }).join('') : '<tr><td colspan="3" class="sm-help">No attributed revenue yet.</td></tr>')
      + '</tbody></table></div></div></div></div>';
    return html;
  }

  function renderSettings() {
    var s = state.config.settings || {};
    var saveBtnLabel = state.busy ? '<span class="sm-spinner"></span>Saving…' : 'Save Settings';
    return '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Search Mode &amp; Schedule</h3><p class="sm-card-sub">Control storefront search rollout and automatic catalog sync.</p></div></div>'
      + '<div class="sm-grid sm-grid-2">'
      + '<div class="sm-field"><label class="sm-label">Search Mode</label><select class="sm-select" data-bind="settings.mode" data-section="settings">'
      + ['off', 'shadow', 'active', 'enforce'].map(function (m) { return '<option value="' + m + '"' + (s.mode === m ? ' selected' : '') + '>' + m.toUpperCase() + '</option>'; }).join('')
      + '</select>' + errHtml('mode') + '</div>'
      + '<div class="sm-field"><label class="sm-label">Indexing Schedule</label><select class="sm-select" data-bind="settings.index_schedule" data-section="settings">'
      + ['hourly', 'every_4h', 'every_12h', 'daily', 'manual'].map(function (v) { return '<option value="' + v + '"' + (s.index_schedule === v ? ' selected' : '') + '>' + v + '</option>'; }).join('')
      + '</select>' + errHtml('index_schedule') + '</div></div>'
      + toggleRow('settings.auto_promote', 'Auto-promote after catalog sync', 'Automatically move from Shadow to Active once indexing completes.', 'settings')
      + toggleRow('settings.enhanced_native', 'Enhanced native search fallback', 'Use improved Zen Cart SQL ranking whenever Seekmodo is in Off/Shadow mode.', 'settings')
      + toggleRow('settings.show_branding', 'Show "Powered by Seekmodo" badge', 'Display subtle attribution inside the search dropdown.', 'settings')
      + '<div class="sm-card-foot"><button class="sm-btn" type="button" data-restore="settings">Restore default</button><button class="sm-btn sm-btn-primary" type="button" data-save="settings"' + (state.busy ? ' disabled' : '') + '>' + saveBtnLabel + '</button></div></div>'
      + '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Billing &amp; Connection</h3><p class="sm-card-sub">Plan: <strong>' + esc(boot.plan || 'Active') + '</strong> · Status: <strong>' + esc(boot.billingStatus || 'active') + '</strong> · Tenant: <code>' + esc(boot.tenantId || 'unpaired') + '</code></p></div></div>'
      + '<div style="display:flex;gap:10px;flex-wrap:wrap">'
      + '<a class="sm-btn" href="' + esc(boot.portalUrl) + '/billing" target="_blank" rel="noopener">Manage Billing ↗</a>'
      + '<button class="sm-btn" type="button" data-restore="">Reset all plugin settings</button>'
      + '<button class="sm-btn sm-btn-danger" type="button" id="sm-disconnect-btn">Disconnect Store</button>'
      + '</div></div>';
  }

  function renderSearchRanking() {
    var s = state.config.serp || {};
    var saveBtnLabel = state.busy ? '<span class="sm-spinner"></span>Saving…' : 'Save Search & Ranking';
    var left = '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">SERP Layout &amp; Ranking</h3></div></div>'
      + '<div class="sm-grid sm-grid-2">'
      + '<div class="sm-field"><label class="sm-label">Stock Policy</label><select class="sm-select" data-bind="serp.stock_policy" data-section="serp">'
      + '<option value="demote_unpurchasable"' + (s.stock_policy === 'demote_unpurchasable' ? ' selected' : '') + '>Demote unpurchasable (default)</option>'
      + '<option value="demote_all_oos"' + (s.stock_policy === 'demote_all_oos' ? ' selected' : '') + '>Demote all out-of-stock</option>'
      + '<option value="exclude_unpurchasable"' + (s.stock_policy === 'exclude_unpurchasable' ? ' selected' : '') + '>Hide unpurchasable</option>'
      + '<option value="exclude_all_oos"' + (s.stock_policy === 'exclude_all_oos' ? ' selected' : '') + '>Hide all out-of-stock</option>'
      + '<option value="off"' + (s.stock_policy === 'off' ? ' selected' : '') + '>Treat equally (off)</option></select>' + errHtml('stock_policy') + '</div>'
      + '<div class="sm-field"><label class="sm-label">Default Sort</label><select class="sm-select" data-bind="serp.default_sort" data-section="serp">'
      + ['relevance', 'price_asc', 'price_desc', 'popular'].map(function (v) { return '<option value="' + v + '"' + (s.default_sort === v ? ' selected' : '') + '>' + v + '</option>'; }).join('')
      + '</select>' + errHtml('default_sort') + '</div></div>'
      + '<div class="sm-grid sm-grid-2">'
      + '<div class="sm-field"><label class="sm-label">Desktop Columns <span class="sm-badge" style="font-size:10px;margin-left:4px">Preview only</span></label><input class="sm-input" type="number" min="1" max="6" data-bind="serp.desktop_cols" data-section="serp" value="' + Number(s.desktop_cols || 4) + '">' + errHtml('desktop_cols') + '</div>'
      + '<div class="sm-field"><label class="sm-label">Mobile Columns <span class="sm-badge" style="font-size:10px;margin-left:4px">Preview only</span></label><input class="sm-input" type="number" min="1" max="4" data-bind="serp.mobile_cols" data-section="serp" value="' + Number(s.mobile_cols || 2) + '">' + errHtml('mobile_cols') + '</div></div>'
      + toggleRow('serp.typo_tolerance', 'Typo tolerance', 'Automatically match misspellings and close variants.', 'serp')
      + toggleRow('serp.price_filter', 'Price range filter', 'Show price slider/buckets in SERP facets.', 'serp')
      + '<div class="sm-field" style="margin-top:12px"><label class="sm-label">No-results Headline <span class="sm-badge" style="font-size:10px;margin-left:4px">Preview only</span></label><input class="sm-input" type="text" data-bind="serp.empty_headline" data-section="serp" value="' + esc(s.empty_headline || '') + '"></div>'
      + '<div class="sm-field"><label class="sm-label">No-results Body <span class="sm-badge" style="font-size:10px;margin-left:4px">Preview only</span></label><textarea class="sm-textarea" data-bind="serp.empty_body" data-section="serp">' + esc(s.empty_body || '') + '</textarea></div>'
      + '<div class="sm-field"><label class="sm-label">Fallback Queries (comma-separated) <span class="sm-badge" style="font-size:10px;margin-left:4px">Preview only</span></label><input class="sm-input" type="text" placeholder="e.g. brakes, filters, oil" data-bind="serp.fallback_queries" data-section="serp" value="' + esc(s.fallback_queries || '') + '"></div>'
      + '<p class="sm-help" style="margin:0 0 10px">Column counts and empty-state copy are saved for live preview; storefront SERP styling wiring is coming soon.</p>'
      + '<div class="sm-field"><label class="sm-label">Custom SERP CSS</label><textarea class="sm-textarea" data-bind="serp.custom_css" data-section="serp">' + esc(s.custom_css || '') + '</textarea>' + errHtml('custom_css') + '</div>'
      + '<div class="sm-card-foot"><button class="sm-btn" type="button" data-restore="serp">Restore default</button><button class="sm-btn sm-btn-primary" type="button" data-save="serp"' + (state.busy ? ' disabled' : '') + '>' + saveBtnLabel + '</button></div></div>';
    return '<div class="sm-split-preview">' + left + previewColumn('serp') + '</div>';
  }

  function renderTypeahead() {
    var t = state.config.typeahead || {};
    var saveBtnLabel = state.busy ? '<span class="sm-spinner"></span>Saving…' : 'Save Typeahead';
    var layouts = [
      { id: 'split-rail', name: 'Split Rail' },
      { id: 'cinema-grid', name: 'Cinema Grid' },
      { id: 'command-bar', name: 'Command Bar' },
      { id: 'magazine', name: 'Magazine' },
      { id: 'classic', name: 'Classic' }
    ];
    var left = '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Typeahead / Suggest</h3></div></div>'
      + toggleRow('typeahead.enabled', 'Enable instant typeahead', 'Attach Seekmodo live dropdown to your storefront search box.', 'typeahead')
      + '<div class="sm-field" style="margin-top:14px"><label class="sm-label">Layout Preset</label><div class="sm-layout-grid">'
      + layouts.map(function (l) {
        return '<div class="sm-layout-card ' + (t.layout === l.id ? 'active' : '') + '" data-layout="' + l.id + '"><div class="sm-layout-thumb"><span></span><span></span></div>' + esc(l.name) + '</div>';
      }).join('')
      + '</div></div>'
      + '<div class="sm-grid sm-grid-3">' + colorField('typeahead.surface_color', 'Background', 'typeahead', 'surface_color') + colorField('typeahead.accent_color', 'Accent', 'typeahead', 'accent_color') + colorField('typeahead.text_color', 'Text', 'typeahead', 'text_color') + '</div>'
      + '<div class="sm-grid sm-grid-2">'
      + '<div class="sm-field"><label class="sm-label">Border Radius (px)</label><input class="sm-input" type="number" min="0" max="24" data-bind="typeahead.border_radius" data-section="typeahead" value="' + Number(t.border_radius || 10) + '">' + errHtml('border_radius') + '</div>'
      + '<div class="sm-field"><label class="sm-label">Max Products</label><input class="sm-input" type="number" min="2" max="15" data-bind="typeahead.max_products" data-section="typeahead" value="' + Number(t.max_products || 6) + '">' + errHtml('max_products') + '</div></div>'
      + '<div class="sm-grid sm-grid-3">'
      + '<div class="sm-field"><label class="sm-label">Products Heading</label><input class="sm-input" type="text" data-bind="typeahead.header_products" data-section="typeahead" value="' + esc(t.header_products || 'Products') + '"></div>'
      + '<div class="sm-field"><label class="sm-label">Categories Heading</label><input class="sm-input" type="text" data-bind="typeahead.header_categories" data-section="typeahead" value="' + esc(t.header_categories || 'Categories') + '"></div>'
      + '<div class="sm-field"><label class="sm-label">Popular Heading</label><input class="sm-input" type="text" data-bind="typeahead.header_popular" data-section="typeahead" value="' + esc(t.header_popular || 'Popular Searches') + '"></div></div>'
      + toggleRow('typeahead.shadow', 'Drop shadow', 'Display elevation shadow around the dropdown panel.', 'typeahead')
      + toggleRow('typeahead.show_categories', 'Show Categories block', 'Include matching categories alongside products.', 'typeahead')
      + toggleRow('typeahead.show_popular', 'Show Popular Searches', 'Suggest trending searches before typing.', 'typeahead')
      + toggleRow('typeahead.show_recent', 'Show Recent Searches', 'Show the shopper’s recent queries.', 'typeahead')
      + '<div class="sm-card-foot"><button class="sm-btn" type="button" data-restore="typeahead">Restore default</button><button class="sm-btn sm-btn-primary" type="button" data-save="typeahead"' + (state.busy ? ' disabled' : '') + '>' + saveBtnLabel + '</button></div></div>';
    return '<div class="sm-split-preview">' + left + previewColumn('typeahead') + '</div>';
  }

  function renderRecommendations() {
    var r = state.config.recommendations || {};
    var rPl = r.placements || {};
    var saveBtnLabel = state.busy ? '<span class="sm-spinner"></span>Saving…' : 'Save Recommendations';
    var placements = [
      { k: 'pdp_related', label: 'PDP Related Products' },
      { k: 'pdp_also_bought', label: 'PDP Frequently Bought Together' },
      { k: 'pdp_also_viewed', label: 'PDP Customers Also Viewed' },
      { k: 'cart_cross_sell', label: 'Cart Page Cross-Sells' },
      { k: 'home_trending', label: 'Homepage Trending' }
    ];
    var left = '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Recommendations</h3><p class="sm-card-sub">Preview only — per-placement storefront styling wiring is coming soon (Enable toggle is live).</p></div></div>'
      + toggleRow('recommendations.enabled', 'Enable Recommendations', 'Render Seekmodo product carousels on enabled placements.', 'recommendations')
      + toggleRow('recommendations.exclude_oos', 'Exclude out-of-stock products', 'Hide unavailable SKUs from carousels.', 'recommendations')
      + colorField('recommendations.accent_color', 'Accent Color', 'recommendations', 'accent_color')
      + placements.map(function (pl) {
        var cfg = rPl[pl.k] || {};
        return '<div style="border:1px solid #e2e8f0;border-radius:12px;padding:12px;margin-top:12px">'
          + toggleRow('recommendations.placements.' + pl.k + '.enabled', pl.label, '', 'recommendations')
          + '<div class="sm-grid sm-grid-2" style="margin-top:8px">'
          + '<div class="sm-field"><label class="sm-label">Heading</label><input class="sm-input" type="text" data-bind="recommendations.placements.' + pl.k + '.heading" data-section="recommendations" value="' + esc(cfg.heading || '') + '"></div>'
          + '<div class="sm-field"><label class="sm-label">Max Items</label><input class="sm-input" type="number" min="1" max="24" data-bind="recommendations.placements.' + pl.k + '.max_items" data-section="recommendations" value="' + Number(cfg.max_items || 8) + '">' + errHtml('placements.' + pl.k + '.max_items') + '</div></div>'
          + '<div class="sm-grid sm-grid-2">'
          + '<div class="sm-field"><label class="sm-label">Desktop Columns</label><input class="sm-input" type="number" min="1" max="6" data-bind="recommendations.placements.' + pl.k + '.desktop_cols" data-section="recommendations" value="' + Number(cfg.desktop_cols || 4) + '">' + errHtml('placements.' + pl.k + '.desktop_cols') + '</div>'
          + '<div class="sm-field"><label class="sm-label">Mobile Columns</label><input class="sm-input" type="number" min="1" max="4" data-bind="recommendations.placements.' + pl.k + '.mobile_cols" data-section="recommendations" value="' + Number(cfg.mobile_cols || 2) + '">' + errHtml('placements.' + pl.k + '.mobile_cols') + '</div></div>'
          + '</div>';
      }).join('')
      + '<div class="sm-card-foot"><button class="sm-btn" type="button" data-restore="recommendations">Restore default</button><button class="sm-btn sm-btn-primary" type="button" data-save="recommendations"' + (state.busy ? ' disabled' : '') + '>' + saveBtnLabel + '</button></div></div>';
    return '<div class="sm-split-preview">' + left + previewColumn('recommendations') + '</div>';
  }

  function renderChat() {
    var ch = state.config.chat || {};
    var saveBtnLabel = state.busy ? '<span class="sm-spinner"></span>Saving…' : 'Save Ask AI & Chat';
    var left = '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Ask AI &amp; Shopper Chat</h3><p class="sm-card-sub">Reply to live conversations and tickets in the centralized Seekmodo Portal. Accent color syncs to Seekmodo Gateway; remaining visual controls are preview-only (storefront styling coming soon).</p></div></div>'
      + '<div style="display:flex;gap:10px;margin-bottom:16px;flex-wrap:wrap">'
      + '<a class="sm-btn sm-btn-primary" href="' + esc(boot.portalInboxUrl) + '" target="_blank" rel="noopener">Open Seekmodo Chat Inbox ↗</a>'
      + '<a class="sm-btn" href="' + esc(boot.portalTicketsUrl) + '" target="_blank" rel="noopener">Open Seekmodo Tickets ↗</a></div>'
      + toggleRow('chat.ask_ai_enabled', 'Enable Ask AI', 'Catalog-grounded answers with citations and add-to-cart.', 'chat')
      + toggleRow('chat.shopper_chat_enabled', 'Enable Shopper Chat widget', 'Floating storefront chat launcher with human handoff.', 'chat')
      + toggleRow('chat.order_lookup_enabled', 'Enable Order Status Lookup', 'Allow shoppers to check order status inside chat.', 'chat')
      + toggleRow('chat.auto_open', 'Auto-open greeting', 'Automatically open the chat launcher after a delay.', 'chat')
      + '<div class="sm-grid sm-grid-2" style="margin-top:12px">'
      + colorField('chat.accent_color', 'Widget Accent Color', 'chat', 'accent_color')
      + '<div class="sm-field"><label class="sm-label">Widget Corner</label><select class="sm-select" data-bind="chat.corner" data-section="chat">'
      + '<option value="bottom-right"' + (ch.corner === 'bottom-right' ? ' selected' : '') + '>Bottom right</option>'
      + '<option value="bottom-left"' + (ch.corner === 'bottom-left' ? ' selected' : '') + '>Bottom left</option></select></div></div>'
      + '<div class="sm-grid sm-grid-2">'
      + '<div class="sm-field"><label class="sm-label">Auto-open Delay (seconds)</label><input class="sm-input" type="number" min="0" max="300" data-bind="chat.auto_open_seconds" data-section="chat" value="' + Number(ch.auto_open_seconds || 15) + '">' + errHtml('auto_open_seconds') + '</div>'
      + '<div class="sm-field"><label class="sm-label">Avatar URL (optional)</label><input class="sm-input" type="text" placeholder="https://…" data-bind="chat.avatar_url" data-section="chat" value="' + esc(ch.avatar_url || '') + '">' + errHtml('avatar_url') + '</div></div>'
      + '<div class="sm-field"><label class="sm-label">Greeting Message</label><input class="sm-input" type="text" data-bind="chat.greeting_text" data-section="chat" value="' + esc(ch.greeting_text || '') + '"></div>'
      + '<div class="sm-field"><label class="sm-label">Escalation Email</label><input class="sm-input" type="email" data-bind="chat.escalation_email" data-section="chat" value="' + esc(ch.escalation_email || '') + '">' + errHtml('escalation_email') + '</div>'
      + '<div class="sm-card-foot"><button class="sm-btn" type="button" data-restore="chat">Restore default</button><button class="sm-btn sm-btn-primary" type="button" data-save="chat"' + (state.busy ? ' disabled' : '') + '>' + saveBtnLabel + '</button></div></div>';
    return '<div class="sm-split-preview">' + left + previewColumn('chat') + '</div>';
  }

  function renderFitment() {
    var f = state.config.fitment || {};
    var saveBtnLabel = state.busy ? '<span class="sm-spinner"></span>Saving…' : 'Save Vehicle Fitment';
    var cov = state.fitmentStats && state.fitmentStats.coverage;
    var orp = (state.fitmentStats && state.fitmentStats.orphans && (state.fitmentStats.orphans.rows || state.fitmentStats.orphans)) || [];
    var statsCard = '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Fitment Coverage &amp; Orphans</h3><p class="sm-card-sub">Live catalog fitment telemetry from Seekmodo Gateway.</p></div></div>'
      + (state.fitmentError ? '<div class="sm-banner warn">' + esc(state.fitmentError) + '</div>' : '')
      + (state.fitmentLoading ? '<div class="sm-help"><span class="sm-spinner"></span>Loading fitment stats…</div>' : (
        cov ? '<div class="sm-grid sm-grid-3" style="margin-bottom:12px">'
          + '<div class="sm-kpi"><div class="sm-kpi-label">Covered Products</div><div class="sm-kpi-val">' + Number(cov.covered_products || cov.covered || 0).toLocaleString() + '</div></div>'
          + '<div class="sm-kpi"><div class="sm-kpi-label">Total Products</div><div class="sm-kpi-val">' + Number(cov.total_products || cov.total || 0).toLocaleString() + '</div></div>'
          + '<div class="sm-kpi"><div class="sm-kpi-label">Orphan SKUs</div><div class="sm-kpi-val">' + (Array.isArray(orp) ? orp.length : 0) + '</div></div></div>'
          : '<div class="sm-help">No fitment coverage data returned for this store yet.</div>'
      )) + '</div>';

    var left = '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Vehicle Fitment (Y/M/M)</h3><p class="sm-card-sub">Preview only — storefront picker styling wiring is coming soon. Coverage stats below are live from Seekmodo Gateway.</p></div></div>'
      + toggleRow('fitment.enabled', 'Enable Vehicle Fitment picker', 'Show Year / Make / Model selector on the storefront.', 'fitment')
      + '<div class="sm-grid sm-grid-2" style="margin-top:12px">'
      + '<div class="sm-field"><label class="sm-label">Filter Mode</label><select class="sm-select" data-bind="fitment.filter_mode" data-section="fitment">'
      + '<option value="oem"' + (f.filter_mode === 'oem' ? ' selected' : '') + '>OEM (default)</option>'
      + '<option value="strict"' + (f.filter_mode === 'strict' ? ' selected' : '') + '>Strict (matching parts only)</option>'
      + '<option value="boost"' + (f.filter_mode === 'boost' ? ' selected' : '') + '>Boost matching parts</option>'
      + '<option value="warn"' + (f.filter_mode === 'warn' ? ' selected' : '') + '>Show fitment badge</option></select>' + errHtml('filter_mode') + '</div>'
      + '<div class="sm-field"><label class="sm-label">Picker Placement</label><select class="sm-select" data-bind="fitment.picker_placement" data-section="fitment">'
      + '<option value="header_bar"' + (f.picker_placement === 'header_bar' ? ' selected' : '') + '>Header bar</option>'
      + '<option value="below_nav"' + (f.picker_placement === 'below_nav' ? ' selected' : '') + '>Below navigation</option>'
      + '<option value="sidebar"' + (f.picker_placement === 'sidebar' ? ' selected' : '') + '>Sidebar</option>'
      + '<option value="custom"' + (f.picker_placement === 'custom' ? ' selected' : '') + '>Custom</option></select>' + errHtml('picker_placement') + '</div></div>'
      + '<div class="sm-card-foot"><button class="sm-btn" type="button" data-restore="fitment">Restore default</button><button class="sm-btn sm-btn-primary" type="button" data-save="fitment"' + (state.busy ? ' disabled' : '') + '>' + saveBtnLabel + '</button></div></div>'
      + statsCard;
    return '<div class="sm-split-preview">' + left + previewColumn('fitment') + '</div>';
  }

  function merchFormHtml() {
    var tab = state.merchTab;
    var pre = state.merchPrefill || '';
    var ed = state.merchEditing || {};
    var p = (ed && ed.payload && typeof ed.payload === 'object') ? ed.payload : ed;
    var fields = '';
    if (tab === 'synonyms') {
      fields = '<div class="sm-field"><label class="sm-label">Root / Term</label><input class="sm-input" name="root" value="' + esc(p.root || pre) + '" placeholder="e.g. brake pad"></div>'
        + '<div class="sm-field"><label class="sm-label">Synonyms (comma-separated)</label><input class="sm-input" name="synonyms" value="' + esc(Array.isArray(p.synonyms) ? p.synonyms.join(', ') : (p.synonyms || '')) + '" placeholder="brake pads, disc pads"></div>';
    } else if (tab === 'redirects') {
      fields = '<div class="sm-field"><label class="sm-label">Search Terms (comma-separated)</label><input class="sm-input" name="terms" value="' + esc(Array.isArray(p.terms) ? p.terms.join(', ') : (p.query || pre)) + '" placeholder="e.g. shipping policy, returns"></div>'
        + '<div class="sm-field"><label class="sm-label">Target URL</label><input class="sm-input" name="target_url" value="' + esc(p.target_url || p.url || '') + '" placeholder="https://… or /shipping"></div>';
    } else if (tab === 'pins') {
      fields = '<div class="sm-field"><label class="sm-label">Query</label><input class="sm-input" name="query" value="' + esc(p.query || pre) + '" placeholder="e.g. oil filter"></div>'
        + '<div class="sm-field"><label class="sm-label">Pinned Doc IDs (comma-separated)</label><input class="sm-input" name="pinned_doc_ids" value="' + esc(Array.isArray(p.pinned_doc_ids) ? p.pinned_doc_ids.join(', ') : '') + '" placeholder="123, 456"></div>'
        + '<div class="sm-field"><label class="sm-label">Excluded Doc IDs (optional)</label><input class="sm-input" name="excluded_doc_ids" value="' + esc(Array.isArray(p.excluded_doc_ids) ? p.excluded_doc_ids.join(', ') : '') + '" placeholder="789"></div>';
    } else if (tab === 'deboosts') {
      var dScope = p.scope || ed.scope || 'query';
      var dVal = p.scope_value || ed.scope_value || p.query || pre;
      fields = '<div class="sm-field"><label class="sm-label">Query (when Scope = Query)</label><input class="sm-input" name="scope_value" value="' + esc(dVal) + '" placeholder="e.g. oil filter"></div>'
        + '<div class="sm-field"><label class="sm-label">Doc IDs (comma-separated)</label><input class="sm-input" name="doc_ids" value="' + esc(Array.isArray(p.doc_ids) ? p.doc_ids.join(', ') : '') + '" placeholder="123, 456"></div>'
        + '<div class="sm-field"><label class="sm-label">Factor (0.1–0.9)</label><input class="sm-input" type="number" step="0.1" min="0.1" max="0.9" name="factor" value="' + esc(p.factor || 0.3) + '"></div>'
        + '<div class="sm-field"><label class="sm-label">Scope</label><select class="sm-select" name="scope"><option value="query"' + (dScope !== 'global' ? ' selected' : '') + '>Query</option><option value="global"' + (dScope === 'global' ? ' selected' : '') + '>Global</option></select></div>';
    } else {
      var bScope = p.scope || ed.scope || 'query';
      var bVal = p.scope_value || ed.scope_value || p.query || pre;
      var bPos = p.position || 'top';
      fields = '<div class="sm-field"><label class="sm-label">Query / Trigger (when Scope = Query)</label><input class="sm-input" name="scope_value" value="' + esc(bVal) + '" placeholder="e.g. winter"></div>'
        + '<div class="sm-field"><label class="sm-label">Banner HTML</label><input class="sm-input" name="html" value="' + esc(p.html || p.title || '') + '" placeholder="<strong>Winter Sale — 20% Off</strong>"></div>'
        + '<div class="sm-field"><label class="sm-label">Position</label><select class="sm-select" name="position">'
        + '<option value="top"' + (bPos === 'top' ? ' selected' : '') + '>Top</option>'
        + '<option value="sidebar"' + (bPos === 'sidebar' ? ' selected' : '') + '>Sidebar</option>'
        + '</select></div>'
        + '<div class="sm-field"><label class="sm-label">Scope</label><select class="sm-select" name="scope"><option value="query"' + (bScope !== 'global' ? ' selected' : '') + '>Query</option><option value="global"' + (bScope === 'global' ? ' selected' : '') + '>Global</option></select></div>';
    }
    return '<form class="sm-merch-form" id="sm-merch-form">' + fields
      + '<button class="sm-btn sm-btn-primary" type="submit">' + (state.merchEditing ? 'Update Rule' : '+ Add Rule') + '</button>'
      + (state.merchEditing ? '<button class="sm-btn" type="button" id="sm-merch-cancel">Cancel</button>' : '')
      + '</form>';
  }

  function renderMerchandising() {
    var tabs = ['synonyms', 'pins', 'deboosts', 'redirects', 'banners'];
    var items = Array.isArray(state.merchItems) ? state.merchItems : [];
    var tableHtml = '';
    if (state.merchError) {
      tableHtml = '<div class="sm-banner warn">' + esc(state.merchError) + '</div>';
    } else if (state.merchLoading) {
      tableHtml = '<div class="sm-help" style="padding:16px 0"><span class="sm-spinner"></span>Loading ' + esc(state.merchTab) + '…</div>';
    } else if (!items.length) {
      tableHtml = '<div class="sm-help" style="padding:16px 0">No ' + esc(state.merchTab) + ' configured yet. Add one above.</div>';
    } else {
      tableHtml = '<div class="sm-table-wrap"><table class="sm-table"><thead><tr><th>Rule / Query</th><th>Details</th><th style="width:140px">Actions</th></tr></thead><tbody>'
        + items.map(function (it, idx) {
          var p = (it && it.payload && typeof it.payload === 'object') ? it.payload : it;
          var scopeStr = it.scope || p.scope || '';
          var scopeVal = it.scope_value || p.scope_value || '';
          var keyLabel = p.query || p.root || (Array.isArray(p.terms) && p.terms.length ? p.terms.join(', ') : '') || (scopeStr === 'global' ? '(Global)' : scopeVal) || it.rule_id || it.id || ('Rule #' + (idx + 1));
          var detail = '';
          if (state.merchTab === 'synonyms') {
            detail = Array.isArray(p.synonyms) ? p.synonyms.join(', ') : (p.synonyms || '—');
          } else if (state.merchTab === 'redirects') {
            detail = p.target_url || p.url || '—';
          } else if (state.merchTab === 'pins') {
            var pins = Array.isArray(p.pinned_doc_ids) ? p.pinned_doc_ids.join(', ') : '';
            var excls = Array.isArray(p.excluded_doc_ids) ? p.excluded_doc_ids.join(', ') : '';
            detail = (pins ? ('Pin: ' + pins) : '') + (pins && excls ? ' · ' : '') + (excls ? ('Exclude: ' + excls) : '') || '—';
          } else if (state.merchTab === 'deboosts') {
            var docs = Array.isArray(p.doc_ids) ? p.doc_ids.join(', ') : '';
            detail = 'Docs: ' + (docs || '—') + ' · Factor: ' + (p.factor !== undefined ? p.factor : '0.3') + (scopeStr ? (' · ' + scopeStr) : '');
          } else {
            detail = (p.position ? ('[' + p.position + '] ') : '') + String(p.html || p.title || '—').replace(/<[^>]+>/g, '').slice(0, 120);
          }
          return '<tr><td><strong>' + esc(keyLabel) + '</strong></td><td>' + esc(detail) + '</td>'
            + '<td style="white-space:nowrap"><button class="sm-btn" style="padding:4px 8px;font-size:12px;margin-right:4px" type="button" data-merch-edit="' + idx + '">Edit</button>'
            + '<button class="sm-btn sm-btn-danger" style="padding:4px 8px;font-size:12px" type="button" data-merch-del="' + idx + '">Delete</button></td></tr>';
        }).join('')
        + '</tbody></table></div>';
    }

    return '<div class="sm-card"><div class="sm-tabs">'
      + tabs.map(function (t) {
        var cnt = state.merchCounts[t];
        return '<button type="button" class="sm-tab ' + (state.merchTab === t ? 'active' : '') + '" data-merch-tab="' + t + '">'
          + t.charAt(0).toUpperCase() + t.slice(1)
          + (cnt !== undefined ? '<span class="sm-tab-count">' + cnt + '</span>' : '')
          + '</button>';
      }).join('')
      + '</div>'
      + (!boot.isPaired ? '<div class="sm-help">Pair your store to manage merchandising rules.</div>' : (merchFormHtml() + tableHtml))
      + '</div>';
  }

  function renderInstall() {
    var checks = (state.installHealth && state.installHealth.checks) || [];
    return '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Guided Installation Setup</h3><p class="sm-card-sub">Step-by-step verification for your Zen Cart storefront.</p></div>'
      + '<button class="sm-btn" type="button" id="sm-check-conn-inline">Run Health Check</button></div>'
      + '<div class="sm-grid sm-grid-3" style="margin-bottom:16px">'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Step 1</div><div class="sm-kpi-val" style="font-size:16px">Runtime &amp; Shims</div><div class="sm-kpi-meta">' + (boot.sodiumOk ? 'PHP sodium OK' : 'PHP sodium missing') + '</div></div>'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Step 2</div><div class="sm-kpi-val" style="font-size:16px">Gateway Pairing</div><div class="sm-kpi-meta">' + (boot.isPaired ? 'Paired (' + esc(boot.tenantId) + ')' : 'Not paired yet') + '</div></div>'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Step 3</div><div class="sm-kpi-val" style="font-size:16px">Rollout Mode</div><div class="sm-kpi-meta">' + esc(state.mode.toUpperCase()) + '</div></div></div>'
      + (checks.length ? '<div style="margin-bottom:16px">' + checks.map(function (c) {
        var badge = c.status === 'ok' ? 'ok' : (c.status === 'warn' ? 'warn' : 'off');
        return '<div style="display:flex;justify-content:space-between;align-items:center;padding:8px 0;border-bottom:1px solid #f1f5f9"><div><strong>' + esc(c.title) + '</strong> <span class="sm-help">' + esc(c.detail) + '</span></div><span class="sm-badge ' + badge + '">' + esc(c.status.toUpperCase()) + '</span></div>';
      }).join('') + '</div>' : '')
      + '<div style="display:flex;gap:10px;flex-wrap:wrap">'
      + '<button class="sm-btn" type="button" data-mode="shadow">Switch to Shadow</button>'
      + '<button class="sm-btn sm-btn-primary" type="button" data-mode="active">Switch to Active</button>'
      + '<button class="sm-btn" type="button" data-mode="enforce">Switch to Enforce</button>'
      + '</div></div>';
  }

  function renderIndexing() {
    var sched = (state.config.settings && state.config.settings.index_schedule) || 'daily';
    return '<div class="sm-card"><div class="sm-card-head"><div><h3 class="sm-card-title">Catalog Indexing &amp; Sync</h3><p class="sm-card-sub">Keep your Zen Cart catalog synchronized with Seekmodo.</p></div></div>'
      + '<div class="sm-grid sm-grid-2" style="margin-bottom:16px">'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Last Indexed</div><div class="sm-kpi-val" style="font-size:18px">' + esc(state.lastIndexedAt || 'Not recorded yet') + '</div><div class="sm-kpi-meta">From NUMINIX_TYPESENSE_LAST_INDEXED_AT</div></div>'
      + '<div class="sm-kpi"><div class="sm-kpi-label">Schedule</div><div class="sm-kpi-val" style="font-size:18px;text-transform:capitalize">' + esc(sched) + '</div><div class="sm-kpi-meta">Auto-sync cadence</div></div></div>'
      + '<div style="display:flex;gap:10px;flex-wrap:wrap">'
      + '<button class="sm-btn sm-btn-primary" type="button" id="sm-reindex-btn"' + (state.reindexing ? ' disabled' : '') + '>' + (state.reindexing ? '<span class="sm-spinner"></span>Triggering…' : 'Run Full Reindex') + '</button>'
      + '<button class="sm-btn" type="button" id="sm-refresh-snap-btn">Refresh Gateway Snapshot</button>'
      + '</div></div>';
  }

  function renderPageBody() {
    if (state.unauthorized && state.page !== 'overview' && state.page !== 'install') {
      return '<div class="sm-banner warn"><div><strong>Gateway authorization failed (401).</strong> Your store credentials may have been rotated. Re-pair your store to restore access.</div>'
        + '<form method="post"><input type="hidden" name="securityToken" value="' + esc(boot.securityToken) + '"><input type="hidden" name="action" value="pair"><button class="sm-btn sm-btn-primary" type="submit">Re-pair Store</button></form></div>';
    }
    var unpairedBanner = (!boot.isPaired && state.page !== 'overview')
      ? '<div class="sm-banner warn"><div><strong>Not connected to Seekmodo.</strong> Pair your store to sync settings, analytics, and merchandising rules.</div>'
        + '<form method="post"><input type="hidden" name="securityToken" value="' + esc(boot.securityToken) + '"><input type="hidden" name="action" value="pair"><button class="sm-btn sm-btn-primary" type="submit">Pair Now</button></form></div>'
      : '';

    var body = '';
    switch (state.page) {
      case 'overview': body = renderOverview(); break;
      case 'analytics': body = renderAnalytics(); break;
      case 'settings': body = renderSettings(); break;
      case 'search-ranking': body = renderSearchRanking(); break;
      case 'typeahead': body = renderTypeahead(); break;
      case 'recommendations': body = renderRecommendations(); break;
      case 'chat': body = renderChat(); break;
      case 'vehicle-fitment': body = renderFitment(); break;
      case 'merchandising': body = renderMerchandising(); break;
      case 'install': body = renderInstall(); break;
      case 'indexing': body = renderIndexing(); break;
      default: body = renderOverview(); break;
    }
    return unpairedBanner + body;
  }

  function render() {
    var meta = PAGE_META[state.page] || PAGE_META.overview;
    var groups = ['Workspace', 'Search & Discovery', 'Manage'];
    var initials = (boot.storeName || 'ZC').split(/\s+/).map(function (w) { return w[0]; }).join('').slice(0, 2).toUpperCase();

    var navHtml = groups.map(function (g) {
      return '<div class="sm-nav-group">' + esc(g) + '</div>' + NAV_ITEMS.filter(function (i) { return i.group === g; }).map(function (i) {
        var pill = i.feat
          ? '<span class="sm-nav-pill ' + (isFeatureOn(i.feat) ? 'on' : '') + '">' + (isFeatureOn(i.feat) ? 'On' : 'Off') + '</span>'
          : '';
        var isActive = state.page === i.id;
        return '<button type="button" class="sm-nav-item ' + (isActive ? 'active' : '') + '"' + (isActive ? ' aria-current="page"' : '') + ' data-nav="' + i.id + '">' + esc(i.label) + pill + '</button>';
      }).join('');
    }).join('');

    var logoSvg = '<svg width="32" height="32" viewBox="0 0 32 32" fill="none" aria-hidden="true">'
      + '<defs><linearGradient id="sm-g" x1="0" y1="0" x2="32" y2="32" gradientUnits="userSpaceOnUse"><stop stop-color="#10B981"/><stop offset="1" stop-color="#06B6D4"/></linearGradient></defs>'
      + '<rect width="32" height="32" rx="9" fill="url(#sm-g)"/>'
      + '<circle cx="14.5" cy="14.5" r="5.5" stroke="#fff" stroke-width="2.4"/>'
      + '<path d="M19 19l4.5 4.5" stroke="#fff" stroke-width="2.4" stroke-linecap="round"/></svg>';

    root.innerHTML = '<div class="sm-shell">'
      + '<aside class="sm-sidebar">'
      + '<div class="sm-brand">' + logoSvg + '<div><div class="sm-wordmark">Seek<span>modo</span></div></div></div>'
      + '<div class="sm-tenant"><div class="sm-tenant-av">' + esc(initials) + '</div><div style="min-width:0"><div class="sm-tenant-name">' + esc(boot.storeName) + '</div><div class="sm-tenant-sub">' + esc(boot.tenantId || 'Unpaired') + '</div></div></div>'
      + navHtml + '</aside>'
      + '<main class="sm-content">'
      + '<div class="sm-page-head"><div><div class="sm-breadcrumb">' + esc(meta.group) + '</div><h1 class="sm-title">' + esc(meta.title) + '</h1><p class="sm-intro">' + esc(meta.intro) + '</p></div>'
      + '<div class="sm-actions">'
      + '<button class="sm-btn" type="button" id="sm-check-conn-btn">Check connection</button>'
      + '<div class="sm-mode-pill" id="sm-mode-pill" role="button" tabindex="0" aria-haspopup="menu" aria-expanded="' + (state.modeMenuOpen ? 'true' : 'false') + '">Search Mode <span class="sm-mode-tag">' + esc(state.mode.toUpperCase()) + '</span>'
      + '<div class="sm-mode-menu ' + (state.modeMenuOpen ? 'open' : '') + '" role="menu">'
      + ['off', 'shadow', 'active', 'enforce'].map(function (m) { return '<button type="button" role="menuitem" data-mode="' + m + '"><strong>' + m.toUpperCase() + '</strong></button>'; }).join('')
      + '</div></div></div></div>'
      + renderPageBody()
      + '</main></div>'
      + '<div class="sm-toast" id="sm-toast"></div>'
      + '<div class="sm-modal-backdrop' + (state.modalOpen ? ' open' : '') + '" id="sm-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="sm-modal-title">'
      + '<div class="sm-modal"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px"><h3 id="sm-modal-title" style="margin:0">Connection &amp; Health Check</h3>'
      + '<div style="display:flex;gap:8px"><button class="sm-btn" type="button" id="sm-modal-recheck">Re-check</button><button class="sm-btn" type="button" id="sm-modal-close">Close</button></div></div>'
      + '<div id="sm-modal-body"></div></div></div>';

    bindEvents();
  }

  function loadPageData() {
    if (state.page === 'analytics' && boot.isPaired) {
      state.analyticsLoading = true;
      state.analyticsError = null;
      render();
      apiCall('analytics', { window: state.analyticsWindow }).then(function (res) {
        state.analyticsLoading = false;
        if (res && res.ok) {
          state.analyticsData = res.data;
          state.analyticsErrors = res.errors || {};
        } else {
          state.analyticsError = (res && res.error) || 'Failed to load analytics from gateway.';
        }
        render();
      }).catch(function (err) {
        state.analyticsLoading = false;
        state.analyticsError = 'Analytics request failed: ' + err.message;
        render();
      });
    } else if (state.page === 'merchandising' && boot.isPaired) {
      state.merchLoading = true;
      state.merchError = null;
      render();
      apiCall('merchandising_list', { kind: state.merchTab }).then(function (res) {
        state.merchLoading = false;
        if (res && res.ok) {
          var items = (res.data && (res.data.rows || res.data.items || res.data[state.merchTab])) || (Array.isArray(res.data) ? res.data : []);
          state.merchItems = items;
          state.merchCounts[state.merchTab] = items.length;
        } else {
          state.merchItems = [];
          state.merchError = (res && res.error) || 'Failed to load ' + state.merchTab + '.';
        }
        render();
      }).catch(function (err) {
        state.merchLoading = false;
        state.merchError = 'Failed to load ' + state.merchTab + ': ' + err.message;
        render();
      });
    } else if (state.page === 'vehicle-fitment' && boot.isPaired && !state.fitmentStats) {
      state.fitmentLoading = true;
      state.fitmentError = null;
      render();
      apiCall('fitment_stats', {}).then(function (res) {
        state.fitmentLoading = false;
        if (res && res.ok) {
          state.fitmentStats = { coverage: res.coverage, orphans: res.orphans };
        } else {
          state.fitmentError = (res && res.error) || 'Failed to load fitment stats.';
        }
        render();
      }).catch(function (err) {
        state.fitmentLoading = false;
        state.fitmentError = 'Failed to load fitment stats: ' + err.message;
        render();
      });
    }
  }

  function updatePreviewIframe() {
    var iframe = root.querySelector('.sm-preview-iframe');
    if (!iframe) return;
    var kindMap = { 'search-ranking': 'serp', 'typeahead': 'typeahead', 'recommendations': 'recommendations', 'chat': 'chat', 'vehicle-fitment': 'fitment' };
    var k = kindMap[state.page];
    if (k) iframe.setAttribute('srcdoc', buildPreviewHtml(k));
  }

  function bindEvents() {
    root.querySelectorAll('[data-nav]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var target = btn.getAttribute('data-nav');
        if (target === state.page) return;
        if (hasDirty() && !window.confirm('You have unsaved changes. Leave this page anyway?')) return;
        state.page = target;
        state.fieldErrors = {};
        window.location.hash = '#' + state.page;
        render();
        loadPageData();
      });
    });

    root.querySelectorAll('[data-bind]').forEach(function (el) {
      var ev = (el.type === 'checkbox' || el.tagName === 'SELECT') ? 'change' : 'input';
      el.addEventListener(ev, function () {
        var path = el.getAttribute('data-bind');
        var sec = el.getAttribute('data-section');
        var val = el.type === 'checkbox' ? el.checked : (el.type === 'number' ? Number(el.value) : el.value);
        if (path === 'settings.mode' && (val === 'enforce' || val === 'off')) {
          var prev = getPath(state.config, 'settings.mode') || state.mode;
          if (val !== prev) {
            var confirmMsg = val === 'enforce'
              ? 'Switch storefront search to ENFORCE? Live shoppers will be served Seekmodo search results.'
              : 'Turn Seekmodo search OFF? Storefront search will fall back to native Zen Cart search.';
            if (!window.confirm(confirmMsg)) {
              el.value = prev;
              return;
            }
          }
        }
        setPath(state.config, path, val);
        if (sec) state.dirtySections[sec] = true;
        if (el.type === 'color') {
          var hexEl = root.querySelector('[data-color-hex="' + path + '"]');
          if (hexEl) hexEl.value = val;
        }
        updatePreviewIframe();
      });
    });

    root.querySelectorAll('[data-color-hex]').forEach(function (el) {
      el.addEventListener('input', function () {
        var path = el.getAttribute('data-color-hex');
        var sec = el.getAttribute('data-section');
        var v = el.value.trim();
        if (/^#[0-9a-fA-F]{6}$/.test(v)) {
          el.classList.remove('sm-input-err');
          setPath(state.config, path, v);
          if (sec) state.dirtySections[sec] = true;
          var picker = root.querySelector('input[type="color"][data-bind="' + path + '"]');
          if (picker) picker.value = v;
          updatePreviewIframe();
        } else {
          el.classList.add('sm-input-err');
        }
      });
    });

    root.querySelectorAll('[data-tile-toggle]').forEach(function (el) {
      el.addEventListener('change', function () {
        var path = el.getAttribute('data-tile-toggle');
        var sec = el.getAttribute('data-section');
        setPath(state.config, path, el.checked);
        if (sec === 'chat' && path && path.indexOf('chat.') === 0) {
          var partial = {};
          partial[path.slice(5)] = el.checked;
          saveConfig(sec, partial);
        } else {
          saveConfig(sec);
        }
      });
    });

    var quickMode = root.querySelector('[data-quick-mode]');
    if (quickMode) {
      quickMode.addEventListener('change', function () { switchMode(quickMode.value); });
    }

    root.querySelectorAll('form[data-confirm]').forEach(function (f) {
      f.addEventListener('submit', function (e) {
        if (!window.confirm(f.getAttribute('data-confirm'))) e.preventDefault();
      });
    });

    root.querySelectorAll('[data-layout]').forEach(function (el) {
      el.addEventListener('click', function () {
        setPath(state.config, 'typeahead.layout', el.getAttribute('data-layout'));
        state.dirtySections.typeahead = true;
        render();
      });
    });

    root.querySelectorAll('[data-device]').forEach(function (el) {
      el.addEventListener('click', function () {
        state.previewDevice = el.getAttribute('data-device');
        render();
      });
    });

    var toggleEmpty = root.querySelector('[data-toggle-empty-preview]');
    if (toggleEmpty) {
      toggleEmpty.addEventListener('click', function () {
        state.serpPreviewEmpty = !state.serpPreviewEmpty;
        render();
      });
    }

    root.querySelectorAll('[data-save]').forEach(function (el) {
      el.addEventListener('click', function () { saveConfig(el.getAttribute('data-save')); });
    });
    root.querySelectorAll('[data-restore]').forEach(function (el) {
      el.addEventListener('click', function () { restoreDefault(el.getAttribute('data-restore')); });
    });

    root.querySelectorAll('[data-mode]').forEach(function (el) {
      el.addEventListener('click', function (e) {
        e.stopPropagation();
        switchMode(el.getAttribute('data-mode'));
      });
    });

    root.querySelectorAll('[data-window]').forEach(function (el) {
      el.addEventListener('click', function () {
        state.analyticsWindow = el.getAttribute('data-window');
        loadPageData();
      });
    });

    root.querySelectorAll('[data-quick-fix]').forEach(function (el) {
      el.addEventListener('click', function () {
        state.merchTab = el.getAttribute('data-quick-fix');
        state.merchPrefill = el.getAttribute('data-q') || '';
        state.merchEditing = null;
        state.page = 'merchandising';
        window.location.hash = '#merchandising';
        render();
        loadPageData();
      });
    });

    root.querySelectorAll('[data-merch-tab]').forEach(function (el) {
      el.addEventListener('click', function () {
        state.merchTab = el.getAttribute('data-merch-tab');
        state.merchEditing = null;
        state.merchPrefill = null;
        loadPageData();
      });
    });

    var merchForm = document.getElementById('sm-merch-form');
    if (merchForm) {
      merchForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var fd = new FormData(merchForm);
        var item = {};
        fd.forEach(function (v, k) {
          var val = String(v).trim();
          if (k === 'synonyms' || k === 'terms' || k === 'pinned_doc_ids' || k === 'excluded_doc_ids' || k === 'doc_ids') {
            var arr = val.split(',').map(function (x) { return x.trim(); }).filter(Boolean);
            if (arr.length || k !== 'excluded_doc_ids') item[k] = arr;
          } else if (k === 'factor') {
            item[k] = parseFloat(val) || 0.3;
          } else {
            item[k] = val;
          }
        });
        if (item.scope === 'global') {
          delete item.scope_value;
        }
        if (state.merchEditing) {
          var editId = state.merchEditing.rule_id || state.merchEditing.id;
          if (editId) item.id = editId;
        }
        apiCall('merchandising_save', { kind: state.merchTab, item: item }).then(function (res) {
          if (res && res.ok) {
            state.merchEditing = null;
            state.merchPrefill = null;
            showToast('Merchandising rule saved', 'ok');
            loadPageData();
          } else {
            showToast((res && res.error) || 'Failed to save rule', 'err');
          }
        }).catch(function (err) {
          showToast('Save error: ' + err.message, 'err');
        });
      });
    }

    var merchCancel = document.getElementById('sm-merch-cancel');
    if (merchCancel) {
      merchCancel.addEventListener('click', function () { state.merchEditing = null; render(); });
    }

    root.querySelectorAll('[data-merch-edit]').forEach(function (el) {
      el.addEventListener('click', function () {
        var idx = Number(el.getAttribute('data-merch-edit'));
        state.merchEditing = state.merchItems[idx] || null;
        render();
      });
    });

    root.querySelectorAll('[data-merch-del]').forEach(function (el) {
      el.addEventListener('click', function () {
        var idx = Number(el.getAttribute('data-merch-del'));
        var item = state.merchItems[idx];
        if (!item || !window.confirm('Delete this ' + state.merchTab + ' rule?')) return;
        var delId = item.rule_id || item.id;
        apiCall('merchandising_delete', { kind: state.merchTab, item: { id: delId } }).then(function (res) {
          if (res && res.ok) {
            showToast('Rule deleted', 'ok');
            loadPageData();
          } else {
            showToast((res && res.error) || 'Delete failed', 'err');
          }
        }).catch(function (err) {
          showToast('Delete error: ' + err.message, 'err');
        });
      });
    });

    var reindexBtn = document.getElementById('sm-reindex-btn');
    if (reindexBtn) {
      reindexBtn.addEventListener('click', function () {
        if (state.reindexing) return;
        if (!window.confirm('Start a full catalog push to Seekmodo?')) return;
        state.reindexing = true;
        render();
        apiCall('reindex_trigger', {}).then(function (res) {
          state.reindexing = false;
          if (res && res.last_indexed_at) state.lastIndexedAt = res.last_indexed_at;
          showToast((res && (res.message || res.error)) || (res && res.ok ? 'Catalog push started' : 'Catalog push failed'), (res && res.ok) ? 'ok' : 'err');
          render();
        }).catch(function (err) {
          state.reindexing = false;
          showToast('Reindex failed: ' + err.message, 'err');
          render();
        });
      });
    }

    var snapBtn = document.getElementById('sm-refresh-snap-btn');
    if (snapBtn) {
      snapBtn.addEventListener('click', function () {
        apiCall('snapshot_refresh', {}).then(function (res) {
          showToast((res && (res.message || res.error)) || (res && res.ok ? 'Snapshot refreshed' : 'Snapshot refresh failed'), (res && res.ok) ? 'ok' : 'err');
        }).catch(function (err) {
          showToast('Refresh failed: ' + err.message, 'err');
        });
      });
    }

    var pill = document.getElementById('sm-mode-pill');
    if (pill) {
      pill.addEventListener('click', function (e) {
        e.stopPropagation();
        state.modeMenuOpen = !state.modeMenuOpen;
        render();
      });
      pill.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          state.modeMenuOpen = !state.modeMenuOpen;
          render();
        }
      });
    }

    var connBtn = document.getElementById('sm-check-conn-btn');
    if (connBtn) connBtn.addEventListener('click', openConnectionModal);
    var connInline = document.getElementById('sm-check-conn-inline');
    if (connInline) connInline.addEventListener('click', openConnectionModal);

    var modalClose = document.getElementById('sm-modal-close');
    if (modalClose) modalClose.addEventListener('click', closeConnectionModal);
    var modalRecheck = document.getElementById('sm-modal-recheck');
    if (modalRecheck) modalRecheck.addEventListener('click', runConnectionCheck);
    var modalBackdrop = document.getElementById('sm-modal-backdrop');
    if (modalBackdrop) {
      modalBackdrop.addEventListener('click', function (e) {
        if (e.target === modalBackdrop) closeConnectionModal();
      });
    }

    var discBtn = document.getElementById('sm-disconnect-btn');
    if (discBtn) {
      discBtn.addEventListener('click', function () {
        if (!window.confirm('Disconnect this store from Seekmodo? Search will fall back to native Zen Cart search.')) return;
        apiCall('disconnect', {}).then(function (res) {
          if (res && res.ok) {
            window.location.reload();
          } else {
            showToast((res && res.error) || 'Disconnect failed', 'err');
          }
        }).catch(function (err) {
          showToast('Disconnect failed: ' + err.message, 'err');
        });
      });
    }
  }

  document.addEventListener('click', function () {
    if (state.modeMenuOpen) {
      state.modeMenuOpen = false;
      render();
    }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      if (state.modalOpen) closeConnectionModal();
      if (state.modeMenuOpen) { state.modeMenuOpen = false; render(); }
    }
  });

  render();
  loadPageData();
  if (Array.isArray(boot.flashMessages) && boot.flashMessages.length) {
    var last = boot.flashMessages[boot.flashMessages.length - 1];
    showToast(last.text || '', last.type === 'error' ? 'err' : 'ok');
  }
})();
