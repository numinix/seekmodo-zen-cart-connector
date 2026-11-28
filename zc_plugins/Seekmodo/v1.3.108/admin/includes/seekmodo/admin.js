(function () {
  'use strict';

  var boot = window.__SEEKMODO_ADMIN__ || {};
  var state = {
    page: (window.location.hash || '#overview').replace('#', '') || 'overview',
    config: JSON.parse(JSON.stringify(boot.config || {})),
    previewDevice: 'desktop',
    analyticsWindow: '30d',
    analyticsData: null,
    merchTab: 'synonyms',
    merchItems: [],
    installHealth: boot.installHealth || null,
    fitmentStats: null,
    busy: false
  };

  var NAV_GROUPS = [
    {
      label: 'Workspace',
      items: [
        { id: 'overview',  label: 'Overview' },
        { id: 'analytics', label: 'Analytics' },
        { id: 'settings',  label: 'Settings' }
      ]
    },
    {
      label: 'Search & Discovery',
      items: [
        { id: 'serp',            label: 'Search & Ranking' },
        { id: 'typeahead',       label: 'Typeahead / Suggest', dotKey: 'typeahead.enabled' },
        { id: 'recommendations', label: 'Recommendations',     dotKey: 'recommendations.enabled' },
        { id: 'chat',            label: 'Ask AI & Chat',       dotKey: 'chat.shopper_chat_enabled' },
        { id: 'fitment',         label: 'Vehicle Fitment',     dotKey: 'fitment.enabled' },
        { id: 'merchandising',   label: 'Merchandising' }
      ]
    },
    {
      label: 'Manage',
      items: [
        { id: 'install',  label: 'Installation setup' },
        { id: 'indexing', label: 'Indexing & Sync' }
      ]
    }
  ];

  var PAGE_META = {
    overview:        { crumb: 'Workspace',          title: 'Overview',              intro: 'Storefront search status, pairing health, and quick actions for your Zen Cart store.' },
    analytics:       { crumb: 'Workspace',          title: 'Analytics',             intro: 'Search volume, click-through rate, zero-result queries, and conversion attribution.' },
    settings:        { crumb: 'Workspace',          title: 'Settings',              intro: 'Storefront origin, search rollout mode, billing status, and connection controls.' },
    serp:            { crumb: 'Search & Discovery', title: 'Search & Ranking',      intro: 'Customize storefront search results layout, stock availability policy, and empty-state copy.' },
    typeahead:       { crumb: 'Search & Discovery', title: 'Typeahead / Suggest',   intro: 'Choose a visual layout, tune colors and labels, and preview the live suggest dropdown.' },
    recommendations: { crumb: 'Search & Discovery', title: 'Recommendations',       intro: 'Configure related products, cross-sells, and trending carousels across PDP, cart, and homepage.' },
    chat:            { crumb: 'Search & Discovery', title: 'Ask AI & Shopper Chat', intro: 'Configure the storefront AI assistant and launcher. Live Inbox & Tickets run in the centralized Seekmodo Portal.' },
    fitment:         { crumb: 'Search & Discovery', title: 'Vehicle Fitment',       intro: 'Optional Year / Make / Model / Submodel picker, VIN lookup, and VLP SEO sitemap.' },
    merchandising:   { crumb: 'Search & Discovery', title: 'Merchandising',         intro: 'Manage synonyms, pinned products, deboosts, query redirects, and promotional banners.' },
    install:         { crumb: 'Manage',             title: 'Installation setup',    intro: 'Live health checklist for PHP extensions, gateway pairing, storefront shims, and Search Mode rollout.' },
    indexing:        { crumb: 'Manage',             title: 'Indexing & Sync',       intro: 'Control catalog sync schedule, trigger manual full reindexes, and inspect FSM history.' }
  };

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function getPath(obj, path) {
    return path.split('.').reduce(function (o, k) { return o && o[k] !== undefined ? o[k] : undefined; }, obj);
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

  function toast(msg, kind) {
    var el = document.getElementById('sm-toast');
    if (!el) return;
    el.textContent = msg;
    el.className = 'sm-toast show ' + (kind || 'ok');
    clearTimeout(el._t);
    el._t = setTimeout(function () { el.className = 'sm-toast'; }, 3400);
  }

  function apiCall(action, payload) {
    return fetch(boot.apiUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({
        securityToken: boot.securityToken || '',
        action: action,
        payload: payload || {}
      })
    }).then(function (r) { return r.json(); });
  }

  function saveConfig(sectionLabel) {
    state.busy = true;
    return apiCall('settings_save', { config: state.config })
      .then(function (res) {
        state.busy = false;
        if (res && res.ok) {
          if (res.config) state.config = res.config;
          toast((sectionLabel || 'Settings') + ' saved' + (res.gateway_synced ? ' & synced to Seekmodo.' : ' locally.'), 'ok');
          render();
        } else {
          toast((res && res.error) || 'Failed to save settings.', 'err');
        }
      })
      .catch(function (e) {
        state.busy = false;
        toast('Network error: ' + e.message, 'err');
      });
  }

  function restoreDefault(section) {
    if (!window.confirm('Restore default settings for this section?')) return;
    apiCall('settings_restore_default', { section: section })
      .then(function (res) {
        if (res && res.ok && res.config) {
          state.config = res.config;
          toast('Restored defaults.', 'ok');
          render();
        } else {
          toast((res && res.error) || 'Restore failed.', 'err');
        }
      });
  }

  function switchMode(mode) {
    apiCall('mode_set', { mode: mode }).then(function (res) {
      if (res && res.ok) {
        if (res.config) state.config = res.config;
        boot.mode = mode;
        toast('Search Mode set to ' + mode.toUpperCase() + '.', 'ok');
        render();
      } else {
        toast((res && res.error) || 'Failed to update mode.', 'err');
      }
    });
  }

  function openConnectionModal() {
    var modal = document.getElementById('sm-conn-modal');
    var body = document.getElementById('sm-conn-modal-body');
    if (!modal || !body) return;
    body.innerHTML = '<p style="color:#64748b">Checking PHP extensions, Seekmodo Gateway pairing, and storefront shims...</p>';
    modal.classList.add('open');
    apiCall('connection_check', {}).then(function (res) {
      if (!res || !res.ok || !res.health) {
        body.innerHTML = '<div class="sm-banner err">Connection check failed.</div>';
        return;
      }
      state.installHealth = res.health;
      body.innerHTML = renderHealthList(res.health.checks || []);
    });
  }

  function renderHealthList(checks) {
    return checks.map(function (c) {
      var cls = c.status === 'ok' ? 'sm-badge-ok' : (c.status === 'warn' ? 'sm-badge-warn' : 'sm-badge-err');
      var lbl = c.status === 'ok' ? 'Healthy' : (c.status === 'warn' ? 'Attention' : 'Error');
      return '<div class="sm-toggle-row">'
        + '<div><div class="sm-toggle-title">' + esc(c.title) + '</div><div class="sm-toggle-desc">' + esc(c.detail) + '</div></div>'
        + '<span class="sm-badge ' + cls + '">' + lbl + '</span>'
        + '</div>';
    }).join('');
  }

  function renderToggle(path, title, desc) {
    var val = !!getPath(state.config, path);
    return '<div class="sm-toggle-row">'
      + '<div><div class="sm-toggle-title">' + esc(title) + '</div>'
      + (desc ? '<div class="sm-toggle-desc">' + esc(desc) + '</div>' : '') + '</div>'
      + '<label class="sm-switch"><input type="checkbox" data-bind="' + esc(path) + '" ' + (val ? 'checked' : '') + '><span class="sm-slider"></span></label>'
      + '</div>';
  }

  function renderColorField(path, label) {
    var val = getPath(state.config, path) || '#10B981';
    return '<div class="sm-field"><label>' + esc(label) + '</label>'
      + '<div class="sm-color-row">'
      + '<input type="color" data-bind="' + esc(path) + '" value="' + esc(val) + '">'
      + '<input type="text" class="sm-input sm-mono" data-bind="' + esc(path) + '" value="' + esc(val) + '">'
      + '</div></div>';
  }

  function renderPreviewCard(kind) {
    var mobile = state.previewDevice === 'mobile';
    return '<div class="sm-card sm-preview-card">'
      + '<div class="sm-preview-bar">'
      + '<div><div class="sm-card-title">Live Storefront Preview</div><div class="sm-card-sub">Updates as you customize</div></div>'
      + '<div class="sm-seg">'
      + '<button type="button" data-preview-device="desktop" class="' + (!mobile ? 'active' : '') + '">Desktop</button>'
      + '<button type="button" data-preview-device="mobile" class="' + (mobile ? 'active' : '') + '">Mobile (350px)</button>'
      + '</div></div>'
      + '<div class="sm-preview-stage">'
      + '<iframe id="sm-live-preview" class="sm-preview-iframe ' + (mobile ? 'mobile' : '') + '" sandbox="allow-same-origin" title="Live preview"></iframe>'
      + '</div></div>';
  }

  function buildPreviewHtml(kind) {
    var baseCss = '*{box-sizing:border-box}body{margin:0;padding:14px;font-family:Inter,system-ui,sans-serif;font-size:13px;color:#111827;background:#f8fafc}';
    if (kind === 'serp') {
      var s = state.config.serp || {};
      var cols = state.previewDevice === 'mobile' ? (s.mobile_cols || 2) : (s.desktop_cols || 4);
      var cards = ['Brake Pad Kit — Ceramic', 'Oil Filter OEM Spec', 'LED Headlight Pair', 'All-Weather Floor Mats', 'Spark Plug Set (4pk)', 'Cabin Air Filter']
        .map(function (t, i) {
          return '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px">'
            + '<div style="height:62px;border-radius:6px;background:linear-gradient(135deg,#ecfdf5,#ecfeff);margin-bottom:8px"></div>'
            + '<div style="font-weight:600;font-size:12px;line-height:1.3">' + esc(t) + '</div>'
            + '<div style="color:#047857;font-weight:700;margin-top:4px">$' + (24 + i * 11) + '.99</div></div>';
        }).join('');
      return '<!doctype html><html><head><style>' + baseCss + (s.custom_css || '') + '</style></head><body>'
        + '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">'
        + '<strong>Search results (24)</strong><span style="font-size:11px;color:#64748b">Sort: ' + esc(s.default_sort || 'relevance') + '</span></div>'
        + '<div style="display:grid;grid-template-columns:repeat(' + cols + ',minmax(0,1fr));gap:8px">' + cards + '</div>'
        + (s.show_more ? '<div style="text-align:center;margin-top:12px"><span style="display:inline-block;padding:6px 14px;border-radius:8px;background:#111827;color:#fff;font-size:12px;font-weight:600">Show more</span></div>' : '')
        + '</body></html>';
    }
    if (kind === 'typeahead') {
      var t = state.config.typeahead || {};
      var accent = t.accent_color || '#10B981';
      var surface = t.surface_color || '#FFFFFF';
      var rad = (t.border_radius != null ? t.border_radius : 12) + 'px';
      var rows = [
        { name: 'Ceramic Brake Pads', sku: 'BRK-402', price: '$49.99' },
        { name: 'OEM Oil Filter', sku: 'FLT-118', price: '$14.50' },
        { name: 'LED Headlight Kit', sku: 'LED-900', price: '$89.00' }
      ].map(function (p) {
        return '<div style="display:flex;align-items:center;gap:10px;padding:7px 0;border-bottom:1px solid #f1f5f9">'
          + (t.show_thumbnails ? '<div style="width:36px;height:36px;border-radius:6px;background:#ecfdf5;flex:none"></div>' : '')
          + '<div style="flex:1;min-width:0"><div style="font-weight:600">' + esc(p.name) + '</div>'
          + (t.show_sku ? '<div style="font-size:11px;color:#64748b">SKU: ' + p.sku + '</div>' : '') + '</div>'
          + (t.show_prices ? '<div style="font-weight:700;color:' + esc(accent) + '">' + p.price + '</div>' : '')
          + '</div>';
      }).join('');
      return '<!doctype html><html><head><style>' + baseCss + '</style></head><body>'
        + '<input readonly value="' + esc(t.placeholder || 'Search...') + '" style="width:100%;padding:9px 12px;border:2px solid ' + esc(accent) + ';border-radius:' + rad + ';font:inherit;background:#fff;margin-bottom:8px">'
        + '<div style="background:' + esc(surface) + ';border:1px solid #e2e8f0;border-radius:' + rad + ';padding:12px;box-shadow:0 8px 24px rgba(17,24,39,.08)">'
        + '<div style="font-size:10.5px;text-transform:uppercase;letter-spacing:.08em;color:#64748b;font-weight:700;margin-bottom:6px">' + esc(t.header_products || 'Products') + ' · ' + esc(t.layout || 'split-rail') + '</div>'
        + rows
        + '<div style="display:flex;justify-content:space-between;align-items:center;margin-top:10px">'
        + '<span style="background:' + esc(accent) + ';color:#fff;padding:6px 12px;border-radius:8px;font-weight:600;font-size:12px">' + esc(t.view_all_label || 'View all results') + '</span>'
        + (t.show_branding ? '<span style="font-size:11px;color:#94a3b8">Powered by Seekmodo</span>' : '')
        + '</div></div></body></html>';
    }
    if (kind === 'recommendations') {
      var r = state.config.recommendations || {};
      var p = (r.placements && r.placements.pdp_related) || {};
      var colsR = state.previewDevice === 'mobile' ? (p.mobile_cols || 2) : (p.desktop_cols || 4);
      var accentR = r.accent_color || '#10B981';
      var items = ['Synthetic Motor Oil', 'Wiper Blade Set', 'Battery Tender', 'Tire Pressure Gauge'].map(function (n, i) {
        return '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px">'
          + '<div style="height:56px;border-radius:6px;background:#f1f5f9;margin-bottom:8px"></div>'
          + '<div style="font-weight:600;font-size:12px">' + esc(n) + '</div>'
          + '<div style="color:' + esc(accentR) + ';font-weight:700;margin-top:4px">$' + (19 + i * 9) + '.95</div></div>';
      }).join('');
      return '<!doctype html><html><head><style>' + baseCss + '</style></head><body>'
        + '<h3 style="margin:0 0 10px;font-size:15px">' + esc(p.heading || 'Related Products') + '</h3>'
        + '<div style="display:grid;grid-template-columns:repeat(' + colsR + ',minmax(0,1fr));gap:8px">' + items + '</div>'
        + '</body></html>';
    }
    if (kind === 'chat') {
      var c = state.config.chat || {};
      var lCol = c.launcher_color || '#111827';
      var aCol = c.accent_color || '#10B981';
      var align = c.corner === 'bottom-left' ? 'flex-start' : 'flex-end';
      return '<!doctype html><html><head><style>' + baseCss + '</style></head><body style="display:flex;flex-direction:column;justify-content:flex-end;min-height:440px;align-items:' + align + '">'
        + '<div style="width:100%;max-width:310px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden;box-shadow:0 10px 26px rgba(17,24,39,.12);margin-bottom:10px">'
        + '<div style="background:' + esc(lCol) + ';color:#fff;padding:12px 14px;font-weight:700">Shopper Assistant</div>'
        + '<div style="padding:12px;font-size:12.5px;background:#f8fafc">'
        + '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:9px 11px;margin-bottom:8px">' + esc(c.greeting_text || 'Hi! How can I help?') + '</div>'
        + '<div style="background:' + esc(aCol) + ';color:#fff;border-radius:10px;padding:8px 11px;margin-left:36px">Do you have ceramic brake pads in stock?</div>'
        + '</div></div>'
        + '<div style="width:46px;height:46px;border-radius:999px;background:' + esc(lCol) + ';color:#fff;display:grid;place-items:center;font-weight:800;box-shadow:0 6px 16px rgba(17,24,39,.2)">AI</div>'
        + '</body></html>';
    }
    return '';
  }

  function updatePreviewIframe() {
    var iframe = document.getElementById('sm-live-preview');
    if (!iframe) return;
    if (['serp', 'typeahead', 'recommendations', 'chat'].indexOf(state.page) !== -1) {
      iframe.srcdoc = buildPreviewHtml(state.page);
    }
  }

  function renderPageBody() {
    var cfg = state.config;
    var paired = !!boot.isPaired;

    if (state.page === 'overview') {
      var mode = (cfg.settings && cfg.settings.mode) || boot.mode || 'off';
      return (boot.updateAvailable ? '<div class="sm-banner ok"><div><strong>Update available:</strong> Seekmodo ' + esc(boot.latestVersion) + ' is ready (installed: ' + esc(boot.currentVersion) + ').</div>'
        + '<form method="post" style="margin:0"><input type="hidden" name="securityToken" value="' + esc(boot.securityToken) + '"><input type="hidden" name="action" value="apply_update"><button class="sm-btn sm-btn-primary sm-btn-sm" type="submit">Upgrade now</button></form></div>' : '')
        + (!boot.sodiumOk ? '<div class="sm-banner err"><div><strong>PHP sodium extension missing:</strong> Required for Seekmodo pairing. Install <code>php-sodium</code> on this server.</div></div>' : '')
        + '<div class="sm-card">'
        + '<div class="sm-card-head"><div><div class="sm-card-title">' + (paired ? 'Connected to Seekmodo' : 'Connect your Zen Cart store to Seekmodo') + '</div>'
        + '<div class="sm-card-sub">' + (paired ? ('Tenant ID: <span class="sm-mono">' + esc(boot.tenantId) + '</span> · Plan: <strong>' + esc(boot.plan || 'Active') + '</strong>') : 'Pair in one click to enable AI search, typeahead, recommendations, and Ask AI. Enhanced Native search works even before pairing.') + '</div></div>'
        + '<div style="display:flex;gap:8px;flex-wrap:wrap">'
        + (paired
          ? '<a class="sm-btn" href="' + esc(boot.portalInboxUrl) + '" target="_blank" rel="noopener">Seekmodo Chat Inbox ↗</a>'
            + '<a class="sm-btn" href="' + esc(boot.portalTicketsUrl) + '" target="_blank" rel="noopener">Seekmodo Tickets ↗</a>'
            + '<a class="sm-btn sm-btn-primary" href="' + esc(boot.portalUrl) + '" target="_blank" rel="noopener">Open Seekmodo Portal ↗</a>'
          : '<form method="post" style="margin:0"><input type="hidden" name="securityToken" value="' + esc(boot.securityToken) + '"><input type="hidden" name="action" value="pair"><button class="sm-btn sm-btn-gradient" type="submit">Connect to Seekmodo</button></form>')
        + '</div></div></div>'
        + '<div class="sm-grid-4" style="margin-top:18px">'
        + '<div class="sm-kpi" data-nav="settings"><div class="sm-kpi-label">Search Mode</div><div class="sm-kpi-val">' + esc(mode.toUpperCase()) + '</div><div class="sm-kpi-meta">FSM: ' + esc(boot.autoState || 'bootstrap') + '</div></div>'
        + '<div class="sm-kpi" data-nav="indexing"><div class="sm-kpi-label">Index Schedule</div><div class="sm-kpi-val">' + esc((cfg.settings && cfg.settings.index_schedule) || 'daily') + '</div><div class="sm-kpi-meta">Click to run full reindex</div></div>'
        + '<div class="sm-kpi" data-nav="install"><div class="sm-kpi-label">Storefront Shims</div><div class="sm-kpi-val">' + esc((state.installHealth && state.installHealth.present_shims ? state.installHealth.present_shims.length : 4) + '/4') + '</div><div class="sm-kpi-meta">Zero core template edits</div></div>'
        + '<div class="sm-kpi" data-nav="analytics"><div class="sm-kpi-label">Connector Version</div><div class="sm-kpi-val">' + esc(boot.currentVersion) + '</div><div class="sm-kpi-meta">' + (boot.apcuOk ? 'APCu cache active' : 'APCu not loaded') + '</div></div>'
        + '</div>'
        + '<div class="sm-card" style="margin-top:18px"><div class="sm-card-head"><div><div class="sm-card-title">Active Features</div><div class="sm-card-sub">Click any feature to customize appearance and behavior</div></div></div>'
        + '<div class="sm-grid-3">'
        + featureTile('Typeahead / Suggest', !!(cfg.typeahead && cfg.typeahead.enabled), 'typeahead', 'Layout: ' + ((cfg.typeahead && cfg.typeahead.layout) || 'split-rail'))
        + featureTile('Recommendations', !!(cfg.recommendations && cfg.recommendations.enabled), 'recommendations', 'PDP, Cart & Trending placements')
        + featureTile('Ask AI & Shopper Chat', !!(cfg.chat && (cfg.chat.ask_ai_enabled || cfg.chat.shopper_chat_enabled)), 'chat', 'Storefront assistant + centralized Inbox')
        + featureTile('Vehicle Fitment', !!(cfg.fitment && cfg.fitment.enabled), 'fitment', 'YMM picker & VIN lookup')
        + featureTile('Enhanced Native', !!(cfg.settings && cfg.settings.enhanced_native), 'settings', 'Automatic local fallback')
        + featureTile('Merchandising', paired, 'merchandising', 'Synonyms, Pins, Redirects & Banners')
        + '</div></div>';
    }

    if (state.page === 'analytics') {
      var d = state.analyticsData;
      var loadingA = paired && d === null;
      var dataA = d || {};
      var tq = (dataA.top_queries && (dataA.top_queries.rows || dataA.top_queries.queries || dataA.top_queries.items || (Array.isArray(dataA.top_queries) ? dataA.top_queries : []))) || [];
      var zr = (dataA.zero_results && (dataA.zero_results.rows || dataA.zero_results.queries || dataA.zero_results.items || (Array.isArray(dataA.zero_results) ? dataA.zero_results : []))) || [];
      var tp = (dataA.top_products && (dataA.top_products.rows || dataA.top_products.products || dataA.top_products.items || (Array.isArray(dataA.top_products) ? dataA.top_products : []))) || [];
      var revRows = (dataA.revenue && (dataA.revenue.rows || dataA.revenue.queries || [])) || [];
      var st = dataA.search_types || {};
      var totalSearches = Number(st.total || 0) || tq.reduce(function (a, x) { return a + Number(x.search_count || x.count || x.searches || 0); }, 0);
      var totalClicks = tq.reduce(function (a, x) { return a + Number(x.click_count || x.clicks || 0); }, 0);
      var avgCtr = totalSearches > 0 ? ((totalClicks / totalSearches) * 100).toFixed(1) + '%' : '0.0%';
      var totalZero = zr.reduce(function (a, x) { return a + Number(x.count || x.search_count || 0); }, 0);
      var zeroRate = totalSearches > 0 ? ((totalZero / totalSearches) * 100).toFixed(1) + '%' : '0.0%';
      var revCents = (dataA.revenue && dataA.revenue.totals && dataA.revenue.totals.revenue_cents != null)
        ? Number(dataA.revenue.totals.revenue_cents)
        : revRows.reduce(function (a, r) { return a + Number(r.revenue_cents || 0); }, 0);
      var revOrders = (dataA.revenue && dataA.revenue.totals && dataA.revenue.totals.orders != null)
        ? Number(dataA.revenue.totals.orders)
        : revRows.reduce(function (a, r) { return a + Number(r.orders || r.conversions || 0); }, 0);
      var revStr = '$' + (revCents / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      return '<div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">Search Analytics (' + esc(state.analyticsWindow) + ')</div><div class="sm-card-sub">Live metrics from Seekmodo Gateway</div></div>'
        + '<div style="display:flex;gap:8px;align-items:center">'
        + '<div class="sm-seg">'
        + ['7d', '30d', '90d'].map(function (w) { return '<button type="button" data-analytics-window="' + w + '" class="' + (state.analyticsWindow === w ? 'active' : '') + '">' + w + '</button>'; }).join('')
        + '</div>'
        + '<a class="sm-btn sm-btn-sm" href="' + esc(boot.portalUrl) + '/analytics" target="_blank" rel="noopener">Full Analytics ↗</a>'
        + '</div></div>'
        + (!paired ? '<div class="sm-banner warn">Pair your store with Seekmodo to view live search analytics.</div>' : '')
        + (loadingA ? '<p style="color:#64748b;padding:12px 0">Loading live analytics from Seekmodo Gateway...</p>' : (
          '<div class="sm-grid-4" style="margin-bottom:20px">'
          + '<div class="sm-kpi"><div class="sm-kpi-label">Total Searches</div><div class="sm-kpi-val">' + totalSearches.toLocaleString() + '</div><div class="sm-kpi-meta">Keyword: ' + Number((st.keyword && typeof st.keyword === 'object') ? (st.keyword.search_count || 0) : (st.keyword || 0)).toLocaleString() + ' · Vehicle: ' + Number((st.vehicle && typeof st.vehicle === 'object') ? (st.vehicle.search_count || 0) : (st.vehicle || 0)).toLocaleString() + ' · Hybrid: ' + Number((st.hybrid && typeof st.hybrid === 'object') ? (st.hybrid.search_count || 0) : (st.hybrid || 0)).toLocaleString() + '</div></div>'
          + '<div class="sm-kpi"><div class="sm-kpi-label">Click-Through Rate</div><div class="sm-kpi-val">' + esc(avgCtr) + '</div><div class="sm-kpi-meta">' + totalClicks.toLocaleString() + ' tracked clicks</div></div>'
          + '<div class="sm-kpi"><div class="sm-kpi-label">Zero-Result Rate</div><div class="sm-kpi-val">' + esc(zeroRate) + '</div><div class="sm-kpi-meta">' + zr.length + ' unique zero-result queries</div></div>'
          + '<div class="sm-kpi"><div class="sm-kpi-label">Attributed Revenue</div><div class="sm-kpi-val">' + esc(revStr) + '</div><div class="sm-kpi-meta">' + revOrders.toLocaleString() + ' orders attributed</div></div>'
          + '</div>'
          + '<div class="sm-grid-2">'
          + '<div><h4 style="margin-bottom:10px">Top Search Queries</h4>' + renderSimpleTable(['Query', 'Searches', 'Clicks', 'CTR'], tq.slice(0, 10).map(function (x) {
            var ctrN = Number(x.ctr || 0);
            var ctrPct = (ctrN <= 1 ? ctrN * 100 : ctrN).toFixed(1) + '%';
            return [x.keyword || x.query || x.q || '-', Number(x.search_count || x.count || x.searches || 0).toLocaleString(), Number(x.click_count || x.clicks || 0).toLocaleString(), ctrPct];
          })) + '</div>'
          + '<div><h4 style="margin-bottom:10px">Zero-Result Queries</h4>' + renderSimpleTable(['Query', 'Count', 'Last Seen'], zr.slice(0, 10).map(function (x) {
            return [x.keyword || x.query || x.q || '-', Number(x.count || x.search_count || x.searches || 0).toLocaleString(), (x.last_seen_at || '').slice(0, 10) || '-'];
          })) + '</div>'
          + '</div>'
          + '<div class="sm-grid-2" style="margin-top:22px">'
          + '<div><h4 style="margin-bottom:10px">Top Clicked Products</h4>' + renderSimpleTable(['Product', 'SKU', 'Clicks'], tp.slice(0, 10).map(function (x) {
            return [x.title || ('Product #' + (x.product_id || '')), x.sku || '-', Number(x.click_count || x.clicks || 0).toLocaleString()];
          })) + '</div>'
          + '<div><h4 style="margin-bottom:10px">Revenue by Query</h4>' + renderSimpleTable(['Query', 'Orders', 'Revenue'], revRows.slice(0, 10).map(function (x) {
            return [x.keyword || x.query || '-', Number(x.orders || x.conversions || 0).toLocaleString(), '$' + (Number(x.revenue_cents || 0) / 100).toFixed(2)];
          })) + '</div>'
          + '</div>'
        ))
        + '</div>';
    }

    if (state.page === 'settings') {
      return '<div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">General & Search Rollout</div><div class="sm-card-sub">Core connector settings synced with Zen Cart configuration and Seekmodo Gateway</div></div></div>'
        + '<div class="sm-grid-2">'
        + '<div class="sm-field"><label>Storefront Origin URL</label><input class="sm-input" type="text" data-bind="settings.storefront_origin" value="' + esc(cfg.settings.storefront_origin) + '"></div>'
        + '<div class="sm-field"><label>Search Mode</label><select class="sm-select" data-bind="settings.mode">'
        + ['off', 'shadow', 'active', 'enforce'].map(function (m) { return '<option value="' + m + '" ' + (cfg.settings.mode === m ? 'selected' : '') + '>' + m.toUpperCase() + '</option>'; }).join('')
        + '</select></div></div>'
        + renderToggle('settings.auto_promote', 'Auto-promote (Shadow → Enforce)', 'Automatically promote when gateway health is verified and auto-demote on sustained failures.')
        + renderToggle('settings.enhanced_native', 'Enhanced Native (Free Fallback)', 'Use local Zen Cart catalog suggest when unpaired or if the gateway is unreachable.')
        + renderToggle('settings.show_branding', 'Show Seekmodo Branding', 'Display subtle Powered by Seekmodo attribution in widgets.')
        + '<div class="sm-card-foot"><button type="button" class="sm-btn" data-restore="settings">Restore default</button>'
        + '<button type="button" class="sm-btn sm-btn-primary" data-save="Settings">Save settings</button></div></div>'
        + '<div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">Danger Zone</div><div class="sm-card-sub">Disconnect this Zen Cart store from Seekmodo</div></div></div>'
        + '<button type="button" class="sm-btn sm-btn-danger" id="sm-btn-disconnect">Disconnect Seekmodo Tenant</button></div>';
    }

    if (state.page === 'serp') {
      return '<div class="sm-split-preview"><div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">SERP Layout & Ranking</div><div class="sm-card-sub">Customize storefront search results grid, stock policy, and empty state</div></div></div>'
        + '<div class="sm-grid-2">'
        + '<div class="sm-field"><label>Desktop Columns</label><select class="sm-select" data-bind-int="serp.desktop_cols">' + [2, 3, 4, 5].map(function (n) { return '<option value="' + n + '" ' + (cfg.serp.desktop_cols == n ? 'selected' : '') + '>' + n + ' columns</option>'; }).join('') + '</select></div>'
        + '<div class="sm-field"><label>Mobile Columns</label><select class="sm-select" data-bind-int="serp.mobile_cols">' + [1, 2].map(function (n) { return '<option value="' + n + '" ' + (cfg.serp.mobile_cols == n ? 'selected' : '') + '>' + n + ' column' + (n > 1 ? 's' : '') + '</option>'; }).join('') + '</select></div>'
        + '<div class="sm-field"><label>Default Sort</label><select class="sm-select" data-bind="serp.default_sort">' + ['relevance', 'price_asc', 'price_desc', 'newest', 'best_selling'].map(function (v) { return '<option value="' + v + '" ' + (cfg.serp.default_sort === v ? 'selected' : '') + '>' + v.replace('_', ' ') + '</option>'; }).join('') + '</select></div>'
        + '<div class="sm-field"><label>Stock Availability Policy</label><select class="sm-select" data-bind="serp.stock_policy">' + ['demote_unpurchasable', 'demote_all_oos', 'exclude_unpurchasable', 'exclude_all_oos', 'off'].map(function (v) { return '<option value="' + v + '" ' + (cfg.serp.stock_policy === v ? 'selected' : '') + '>' + v + '</option>'; }).join('') + '</select></div>'
        + '</div>'
        + renderToggle('serp.typo_tolerance', 'Typo Tolerance', 'Automatically recover from shopper misspellings.')
        + renderToggle('serp.semantic_search', 'Semantic / Vector Search', 'Blend conceptual relevance with keyword matching.')
        + renderToggle('serp.price_filter', 'Price Range Filter', 'Show interactive price range facet on SERP.')
        + renderToggle('serp.show_more', 'Show More Pagination', 'Load additional results inline without full page reloads.')
        + '<div class="sm-field" style="margin-top:12px"><label>No-Results Headline</label><input class="sm-input" type="text" data-bind="serp.empty_headline" value="' + esc(cfg.serp.empty_headline) + '"></div>'
        + '<div class="sm-field"><label>No-Results Body Copy</label><textarea class="sm-textarea" data-bind="serp.empty_body">' + esc(cfg.serp.empty_body) + '</textarea></div>'
        + '<div class="sm-field"><label>Custom CSS Override</label><textarea class="sm-textarea sm-mono" data-bind="serp.custom_css" placeholder=".seekmodo-serp { ... }">' + esc(cfg.serp.custom_css) + '</textarea></div>'
        + '<div class="sm-card-foot"><button type="button" class="sm-btn" data-restore="serp">Restore default</button>'
        + '<button type="button" class="sm-btn sm-btn-primary" data-save="Search & Ranking">Save changes</button></div></div>'
        + renderPreviewCard('serp') + '</div>';
    }

    if (state.page === 'typeahead') {
      var layouts = ['split-rail', 'cinema-grid', 'command-bar', 'magazine', 'classic'];
      return '<div class="sm-split-preview"><div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">Typeahead / Suggest Widget</div><div class="sm-card-sub">Visual layout picker, theme tokens, and content toggles</div></div></div>'
        + renderToggle('typeahead.enabled', 'Enable Storefront Typeahead', 'Show instant product & category suggestions as shoppers type.')
        + '<div class="sm-field" style="margin-top:14px"><label>Visual Layout</label><div class="sm-layout-grid">'
        + layouts.map(function (l) {
          return '<button type="button" class="sm-layout-card ' + (cfg.typeahead.layout === l ? 'active' : '') + '" data-layout="' + l + '">'
            + '<div class="sm-layout-thumb"><span></span><span></span></div><b>' + l + '</b></button>';
        }).join('')
        + '</div></div>'
        + '<div class="sm-grid-2">'
        + renderColorField('typeahead.accent_color', 'Accent Color')
        + renderColorField('typeahead.surface_color', 'Surface Color')
        + '<div class="sm-field"><label>Input Placeholder</label><input class="sm-input" type="text" data-bind="typeahead.placeholder" value="' + esc(cfg.typeahead.placeholder) + '"></div>'
        + '<div class="sm-field"><label>View All Button Label</label><input class="sm-input" type="text" data-bind="typeahead.view_all_label" value="' + esc(cfg.typeahead.view_all_label) + '"></div>'
        + '<div class="sm-field"><label>Max Products</label><input class="sm-input" type="number" min="2" max="15" data-bind-int="typeahead.max_products" value="' + esc(cfg.typeahead.max_products) + '"></div>'
        + '<div class="sm-field"><label>Border Radius (px)</label><input class="sm-input" type="number" min="0" max="24" data-bind-int="typeahead.border_radius" value="' + esc(cfg.typeahead.border_radius) + '"></div>'
        + '</div>'
        + renderToggle('typeahead.show_prices', 'Show Prices', '')
        + renderToggle('typeahead.show_thumbnails', 'Show Product Thumbnails', '')
        + renderToggle('typeahead.show_sku', 'Show SKU / Model', '')
        + renderToggle('typeahead.show_categories', 'Show Categories', '')
        + renderToggle('typeahead.show_popular', 'Show Popular Searches', '')
        + renderToggle('typeahead.show_branding', 'Show Seekmodo Branding', '')
        + '<div class="sm-card-foot"><button type="button" class="sm-btn" data-restore="typeahead">Restore default</button>'
        + '<button type="button" class="sm-btn sm-btn-primary" data-save="Typeahead">Save changes</button></div></div>'
        + renderPreviewCard('typeahead') + '</div>';
    }

    if (state.page === 'recommendations') {
      var pl = (cfg.recommendations && cfg.recommendations.placements) || {};
      var placementKeys = [
        ['pdp_related', 'PDP — Related Products'],
        ['pdp_also_bought', 'PDP — Frequently Bought Together'],
        ['pdp_also_viewed', 'PDP — Customers Also Viewed'],
        ['cart_cross_sell', 'Cart — Cross-Sell'],
        ['home_trending', 'Homepage / Category — Trending']
      ];
      return '<div class="sm-split-preview"><div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">Recommendations Placements</div><div class="sm-card-sub">Enable and customize each storefront carousel</div></div></div>'
        + renderToggle('recommendations.enabled', 'Enable Storefront Recommendations', 'Render recommendation carousels via numinix_seekmodo_recommend.php.')
        + renderToggle('recommendations.exclude_oos', 'Exclude Out-of-Stock Products', 'Hide unavailable items from recommendation rails.')
        + '<div style="margin-top:12px">' + renderColorField('recommendations.accent_color', 'Accent Color') + '</div>'
        + placementKeys.map(function (pair) {
          var k = pair[0], title = pair[1], item = pl[k] || {};
          return '<div style="border:1px solid #e2e9ee;border-radius:12px;padding:12px 14px;margin-top:12px">'
            + renderToggle('recommendations.placements.' + k + '.enabled', title, '')
            + '<div class="sm-grid-2" style="margin-top:8px">'
            + '<div class="sm-field" style="margin-bottom:0"><label>Heading</label><input class="sm-input" type="text" data-bind="recommendations.placements.' + k + '.heading" value="' + esc(item.heading || '') + '"></div>'
            + '<div class="sm-field" style="margin-bottom:0"><label>Max Items</label><input class="sm-input" type="number" min="2" max="16" data-bind-int="recommendations.placements.' + k + '.max_items" value="' + esc(item.max_items || 4) + '"></div>'
            + '</div></div>';
        }).join('')
        + '<div class="sm-card-foot"><button type="button" class="sm-btn" data-restore="recommendations">Restore default</button>'
        + '<button type="button" class="sm-btn sm-btn-primary" data-save="Recommendations">Save changes</button></div></div>'
        + renderPreviewCard('recommendations') + '</div>';
    }

    if (state.page === 'chat') {
      return '<div class="sm-split-preview"><div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">Storefront Ask AI & Shopper Chat</div><div class="sm-card-sub">Live agent replies & ticket management live in the centralized Seekmodo Portal</div></div>'
        + '<div style="display:flex;gap:8px;flex-wrap:wrap">'
        + '<a class="sm-btn sm-btn-sm" href="' + esc(boot.portalInboxUrl) + '" target="_blank" rel="noopener">Seekmodo Chat Inbox ↗</a>'
        + '<a class="sm-btn sm-btn-sm" href="' + esc(boot.portalTicketsUrl) + '" target="_blank" rel="noopener">Seekmodo Tickets ↗</a>'
        + '</div></div>'
        + renderToggle('chat.ask_ai_enabled', 'Enable Ask AI (Product Q&A)', 'Let shoppers ask natural-language questions on product and search pages.')
        + renderToggle('chat.shopper_chat_enabled', 'Enable Shopper Chat Widget', 'Show the floating storefront conversational assistant.')
        + '<div class="sm-grid-2" style="margin-top:12px">'
        + renderColorField('chat.launcher_color', 'Launcher Color')
        + renderColorField('chat.accent_color', 'Accent Color')
        + '<div class="sm-field"><label>Corner Position</label><select class="sm-select" data-bind="chat.corner"><option value="bottom-right" ' + (cfg.chat.corner === 'bottom-right' ? 'selected' : '') + '>Bottom Right</option><option value="bottom-left" ' + (cfg.chat.corner === 'bottom-left' ? 'selected' : '') + '>Bottom Left</option></select></div>'
        + '<div class="sm-field"><label>Escalation Email</label><input class="sm-input" type="email" data-bind="chat.escalation_email" value="' + esc(cfg.chat.escalation_email) + '" placeholder="support@yourstore.com"></div>'
        + '</div>'
        + '<div class="sm-field"><label>Greeting Text</label><input class="sm-input" type="text" data-bind="chat.greeting_text" value="' + esc(cfg.chat.greeting_text) + '"></div>'
        + '<div class="sm-field"><label>Store Context Brief</label><textarea class="sm-textarea" data-bind="chat.store_context_brief" placeholder="Brand voice, shipping policy, return window...">' + esc(cfg.chat.store_context_brief) + '</textarea></div>'
        + '<div class="sm-card-foot"><button type="button" class="sm-btn" data-restore="chat">Restore default</button>'
        + '<button type="button" class="sm-btn sm-btn-primary" data-save="Ask AI & Chat">Save changes</button></div></div>'
        + renderPreviewCard('chat') + '</div>';
    }

    if (state.page === 'fitment') {
      return '<div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">Vehicle Fitment (YMM / VIN)</div><div class="sm-card-sub">Optional automotive fitment picker & SEO landing pages</div></div>'
        + '<a class="sm-btn sm-btn-sm" href="' + esc(boot.portalUrl) + '/fitment" target="_blank" rel="noopener">Open Fitment Manager ↗</a></div>'
        + renderToggle('fitment.enabled', 'Enable Vehicle Fitment Module', 'Show Year / Make / Model / Submodel picker on the storefront.')
        + renderToggle('fitment.vin_lookup', 'Enable VIN Lookup', 'Allow shoppers to decode a 17-character VIN.')
        + renderToggle('fitment.vlp_sitemap', 'Enable VLP Sitemap', 'Publish Vehicle Landing Pages for SEO indexing.')
        + '<div class="sm-grid-2" style="margin-top:12px">'
        + '<div class="sm-field"><label>Fitment Filter Mode</label><select class="sm-select" data-bind="fitment.filter_mode">' + ['oem', 'fccid', 'universal'].map(function (m) { return '<option value="' + m + '" ' + (cfg.fitment.filter_mode === m ? 'selected' : '') + '>' + m.toUpperCase() + '</option>'; }).join('') + '</select></div>'
        + '<div class="sm-field"><label>Picker Placement</label><select class="sm-select" data-bind="fitment.picker_placement">' + ['header_bar', 'serp_top', 'sidebar'].map(function (m) { return '<option value="' + m + '" ' + (cfg.fitment.picker_placement === m ? 'selected' : '') + '>' + m + '</option>'; }).join('') + '</select></div>'
        + '<div class="sm-field"><label>Year Label</label><input class="sm-input" type="text" data-bind="fitment.label_year" value="' + esc(cfg.fitment.label_year) + '"></div>'
        + '<div class="sm-field"><label>Make Label</label><input class="sm-input" type="text" data-bind="fitment.label_make" value="' + esc(cfg.fitment.label_make) + '"></div>'
        + '<div class="sm-field"><label>Model Label</label><input class="sm-input" type="text" data-bind="fitment.label_model" value="' + esc(cfg.fitment.label_model) + '"></div>'
        + '<div class="sm-field"><label>Submodel Label</label><input class="sm-input" type="text" data-bind="fitment.label_submodel" value="' + esc(cfg.fitment.label_submodel) + '"></div>'
        + '</div>'
        + '<div class="sm-card-foot"><button type="button" class="sm-btn" data-restore="fitment">Restore default</button>'
        + '<button type="button" class="sm-btn sm-btn-primary" data-save="Vehicle Fitment">Save changes</button></div></div>';
    }

    if (state.page === 'merchandising') {
      var tabs = [
        ['synonyms', 'Synonyms'],
        ['pins', 'Pinned Products'],
        ['deboosts', 'Deboosts'],
        ['redirects', 'Redirects'],
        ['banners', 'Banners']
      ];
      return '<div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">Merchandising Rules</div><div class="sm-card-sub">Synced directly with Seekmodo Gateway</div></div>'
        + '<a class="sm-btn sm-btn-sm" href="' + esc(boot.portalUrl) + '/merchandising" target="_blank" rel="noopener">Open in Portal ↗</a></div>'
        + '<div class="sm-tabs">' + tabs.map(function (t) { return '<button type="button" class="sm-tab ' + (state.merchTab === t[0] ? 'active' : '') + '" data-merch-tab="' + t[0] + '">' + t[1] + '</button>'; }).join('') + '</div>'
        + (!paired ? '<div class="sm-banner warn">Pair your store with Seekmodo to manage ' + esc(state.merchTab) + '.</div>' : '')
        + '<div id="sm-merch-list">' + (state.merchItems.length ? '<pre class="sm-mono" style="background:#f6f9fb;padding:12px;border-radius:10px;overflow:auto">' + esc(JSON.stringify(state.merchItems, null, 2)) + '</pre>' : '<p style="color:#64748b">No ' + esc(state.merchTab) + ' configured yet.</p>') + '</div></div>';
    }

    if (state.page === 'install') {
      var modeNow = (cfg.settings && cfg.settings.mode) || boot.mode || 'off';
      var checks = (state.installHealth && state.installHealth.checks) || [];
      return '<div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">Installation Health Checklist</div><div class="sm-card-sub">Live verification of PHP runtime, gateway pairing, and Zen Cart storefront hooks</div></div>'
        + '<button type="button" class="sm-btn sm-btn-sm" id="sm-btn-recheck">Re-check</button></div>'
        + (checks.length ? renderHealthList(checks) : '<p style="color:#64748b">Click Re-check to inspect installation health.</p>')
        + '</div>'
        + '<div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">Search Mode Rollout</div><div class="sm-card-sub">Safely transition from Off → Shadow → Active → Enforce</div></div></div>'
        + '<div class="sm-seg">'
        + ['off', 'shadow', 'active', 'enforce'].map(function (m) { return '<button type="button" data-mode-set="' + m + '" class="' + (modeNow === m ? 'active' : '') + '">' + m.toUpperCase() + '</button>'; }).join('')
        + '</div></div>';
    }

    if (state.page === 'indexing') {
      return '<div class="sm-card"><div class="sm-card-head"><div><div class="sm-card-title">Catalog Indexing & Sync</div><div class="sm-card-sub">Configure automated sync schedule or trigger an immediate full catalog push</div></div>'
        + '<form method="post" style="margin:0"><input type="hidden" name="securityToken" value="' + esc(boot.securityToken) + '"><input type="hidden" name="action" value="push_catalog"><button class="sm-btn sm-btn-primary" type="submit" ' + (!paired ? 'disabled' : '') + '>Run Full Reindex</button></form></div>'
        + '<div class="sm-grid-2">'
        + '<div class="sm-field"><label>Index Schedule</label><select class="sm-select" data-bind="settings.index_schedule">'
        + ['hourly', 'every_4h', 'every_12h', 'daily', 'manual'].map(function (s) { return '<option value="' + s + '" ' + (cfg.settings.index_schedule === s ? 'selected' : '') + '>' + s + '</option>'; }).join('')
        + '</select></div>'
        + '<div class="sm-field"><label>Snapshot Sync</label><form method="post" style="margin:0"><input type="hidden" name="securityToken" value="' + esc(boot.securityToken) + '"><input type="hidden" name="action" value="refresh"><button class="sm-btn" type="submit" ' + (!paired ? 'disabled' : '') + '>Refresh Gateway Snapshot</button></form></div>'
        + '</div>'
        + '<div class="sm-card-foot"><span style="font-size:12.5px;color:#64748b">FSM state: <strong>' + esc(boot.autoState || 'bootstrap') + '</strong></span>'
        + '<button type="button" class="sm-btn sm-btn-primary" data-save="Indexing">Save schedule</button></div></div>';
    }

    return '<div class="sm-card">Unknown section.</div>';
  }

  function featureTile(title, on, nav, desc) {
    return '<div class="sm-kpi" data-nav="' + nav + '">'
      + '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px">'
      + '<strong style="font-size:13.5px;color:#111827">' + esc(title) + '</strong>'
      + '<span class="sm-badge ' + (on ? 'sm-badge-ok' : 'sm-badge-muted') + '">' + (on ? 'On' : 'Off') + '</span></div>'
      + '<div class="sm-kpi-meta" style="margin-top:6px">' + esc(desc) + '</div></div>';
  }

  function renderSimpleTable(headers, rows) {
    if (!rows.length) return '<p style="color:#64748b;font-size:13px">No data for this window yet.</p>';
    return '<table class="sm-table"><thead><tr>' + headers.map(function (h) { return '<th>' + esc(h) + '</th>'; }).join('') + '</tr></thead><tbody>'
      + rows.map(function (r) { return '<tr>' + r.map(function (c) { return '<td>' + esc(c) + '</td>'; }).join('') + '</tr>'; }).join('')
      + '</tbody></table>';
  }

  function render() {
    var root = document.getElementById('sm-admin-root');
    if (!root) return;
    var meta = PAGE_META[state.page] || PAGE_META.overview;
    var mode = (state.config.settings && state.config.settings.mode) || boot.mode || 'off';
    var storeHost = (state.config.settings && state.config.settings.storefront_origin) || boot.storeName || 'Zen Cart Store';
    var initials = (boot.storeName || 'ZC').slice(0, 2).toUpperCase();

    var sidebarHtml = '<aside class="sm-sidebar">'
      + '<div class="sm-sb-head">'
      + '<div class="sm-sb-brand"><div class="sm-sb-logo">S</div><div><div class="sm-sb-title">Seek<span class="sm-modo">modo</span></div><div class="sm-sb-sub">Developed by Numinix</div></div></div>'
      + '<div class="sm-sb-store"><div class="sm-avatar">' + esc(initials) + '</div><div><div>' + esc(boot.storeName || 'Zen Cart') + '</div><small>' + esc(storeHost) + '</small></div></div>'
      + '</div>'
      + '<nav class="sm-sb-nav">'
      + NAV_GROUPS.map(function (g) {
        return '<div class="sm-sb-group"><div class="sm-sb-group-label">' + esc(g.label) + '</div>'
          + g.items.map(function (it) {
            var dot = it.dotKey ? '<span class="sm-sb-dot ' + (getPath(state.config, it.dotKey) ? 'on' : '') + '"></span>' : '';
            return '<button type="button" class="sm-sb-link ' + (state.page === it.id ? 'active' : '') + '" data-nav="' + it.id + '">' + esc(it.label) + dot + '</button>';
          }).join('')
          + '</div>';
      }).join('')
      + '</nav>'
      + '<div class="sm-sb-foot"><span><span class="sm-dot ' + (boot.isPaired ? 'ok' : 'warn') + '"></span>' + (boot.isPaired ? 'Paired' : 'Unpaired') + '</span>'
      + '<span class="sm-ver">' + esc(boot.currentVersion || 'v1.3.108') + '</span></div>'
      + '</aside>';

    var headerHtml = '<header class="sm-page-head">'
      + '<div><div class="sm-crumbs">' + esc(meta.crumb) + '</div><h1 class="sm-page-title">' + esc(meta.title) + '</h1><p class="sm-page-intro">' + esc(meta.intro) + '</p></div>'
      + '<div class="sm-ph-actions">'
      + '<button type="button" class="sm-btn sm-btn-sm" id="sm-btn-check-conn">Check connection</button>'
      + '<div class="sm-mode-pill" id="sm-mode-pill"><span>Search Mode</span><span class="sm-mode-chip sm-mode-' + esc(mode) + '">' + esc(mode) + '</span>'
      + '<div class="sm-mode-menu">'
      + '<button type="button" data-mode-set="off"><b>Off</b><span>Bypass Seekmodo, use native Zen Cart search.</span></button>'
      + '<button type="button" data-mode-set="shadow"><b>Shadow</b><span>Observe &amp; log in background; shoppers see native search.</span></button>'
      + '<button type="button" data-mode-set="active"><b>Active (Recommended)</b><span>Auto-promotes Shadow → Enforce when healthy.</span></button>'
      + '<button type="button" data-mode-set="enforce"><b>Enforce</b><span>Always serve Seekmodo results with native fallback.</span></button>'
      + '</div></div></div></header>';

    root.innerHTML = '<div class="sm-shell">' + sidebarHtml + '<main class="sm-content">' + headerHtml + renderPageBody() + '</main></div>'
      + '<div id="sm-toast" class="sm-toast"></div>'
      + '<div id="sm-conn-modal" class="sm-modal-backdrop"><div class="sm-modal">'
      + '<div class="sm-card-head"><div><div class="sm-card-title">Connection &amp; Health Check</div><div class="sm-card-sub">Live diagnostic probe</div></div>'
      + '<button type="button" class="sm-btn sm-btn-sm" id="sm-conn-modal-close">Close</button></div>'
      + '<div id="sm-conn-modal-body"></div></div></div>';

    bindEvents();
    updatePreviewIframe();
  }

  function loadPageData() {
    if (state.page === 'analytics' && boot.isPaired) {
      apiCall('analytics', { window: state.analyticsWindow }).then(function (res) {
        if (res && res.ok) { state.analyticsData = res.data || {}; render(); }
      });
    } else if (state.page === 'merchandising' && boot.isPaired) {
      apiCall('merchandising_list', { kind: state.merchTab }).then(function (res) {
        if (res && res.ok) { var md = res.data || {}; state.merchItems = Array.isArray(md) ? md : (md.rows || md.items || md[state.merchTab] || []); render(); }
      });
    } else if (state.page === 'install' && !state.installHealth) {
      apiCall('install_status', {}).then(function (res) {
        if (res && res.ok && res.health) { state.installHealth = res.health; render(); }
      });
    }
  }

  function bindEvents() {
    var root = document.getElementById('sm-admin-root');
    if (!root) return;

    root.querySelectorAll('[data-nav]').forEach(function (el) {
      el.addEventListener('click', function () {
        state.page = el.getAttribute('data-nav');
        window.location.hash = state.page;
        render();
        loadPageData();
      });
    });

    root.querySelectorAll('[data-bind]').forEach(function (el) {
      var evt = (el.type === 'checkbox' || el.tagName === 'SELECT') ? 'change' : 'input';
      el.addEventListener(evt, function () {
        var val = el.type === 'checkbox' ? el.checked : el.value;
        setPath(state.config, el.getAttribute('data-bind'), val);
        updatePreviewIframe();
      });
    });

    root.querySelectorAll('[data-bind-int]').forEach(function (el) {
      el.addEventListener('change', function () {
        setPath(state.config, el.getAttribute('data-bind-int'), parseInt(el.value, 10) || 0);
        updatePreviewIframe();
      });
    });

    root.querySelectorAll('[data-layout]').forEach(function (el) {
      el.addEventListener('click', function () {
        setPath(state.config, 'typeahead.layout', el.getAttribute('data-layout'));
        render();
      });
    });

    root.querySelectorAll('[data-preview-device]').forEach(function (el) {
      el.addEventListener('click', function () {
        state.previewDevice = el.getAttribute('data-preview-device');
        render();
      });
    });

    root.querySelectorAll('[data-save]').forEach(function (el) {
      el.addEventListener('click', function () { saveConfig(el.getAttribute('data-save')); });
    });

    root.querySelectorAll('[data-restore]').forEach(function (el) {
      el.addEventListener('click', function () { restoreDefault(el.getAttribute('data-restore')); });
    });

    root.querySelectorAll('[data-mode-set]').forEach(function (el) {
      el.addEventListener('click', function (e) {
        e.stopPropagation();
        switchMode(el.getAttribute('data-mode-set'));
      });
    });

    root.querySelectorAll('[data-analytics-window]').forEach(function (el) {
      el.addEventListener('click', function () {
        state.analyticsWindow = el.getAttribute('data-analytics-window');
        state.analyticsData = null;
        render();
        loadPageData();
      });
    });

    root.querySelectorAll('[data-merch-tab]').forEach(function (el) {
      el.addEventListener('click', function () {
        state.merchTab = el.getAttribute('data-merch-tab');
        state.merchItems = [];
        render();
        loadPageData();
      });
    });

    var pill = document.getElementById('sm-mode-pill');
    if (pill) {
      pill.addEventListener('click', function () { pill.classList.toggle('open'); });
    }

    var checkBtn = document.getElementById('sm-btn-check-conn');
    if (checkBtn) checkBtn.addEventListener('click', openConnectionModal);

    var recheckBtn = document.getElementById('sm-btn-recheck');
    if (recheckBtn) {
      recheckBtn.addEventListener('click', function () {
        apiCall('install_status', {}).then(function (res) {
          if (res && res.ok && res.health) {
            state.installHealth = res.health;
            toast('Installation health refreshed.', 'ok');
            render();
          }
        });
      });
    }

    var discBtn = document.getElementById('sm-btn-disconnect');
    if (discBtn) {
      discBtn.addEventListener('click', function () {
        if (!window.confirm('Disconnect this store from Seekmodo? Search will fall back to native Zen Cart search.')) return;
        apiCall('disconnect', {}).then(function (res) {
          if (res && res.ok) {
            toast('Disconnected from Seekmodo.', 'ok');
            window.location.reload();
          }
        });
      });
    }

    var closeModal = document.getElementById('sm-conn-modal-close');
    if (closeModal) {
      closeModal.addEventListener('click', function () {
        var m = document.getElementById('sm-conn-modal');
        if (m) m.classList.remove('open');
      });
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    render();
    loadPageData();
  });
})();
