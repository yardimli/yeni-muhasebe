(() => {
  'use strict';

  const desktop = document.getElementById('desktop');
  if (!desktop) return;
  const taskbar = document.getElementById('taskbar');
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const permissions = new Set(JSON.parse(document.getElementById('access-permissions').textContent));
  const windows = new Map();
  let topZ = 100;
  let sequence = 0;
  let activeRelationMenu = null;
  let activeRelationTrigger = null;
  let restoringWindows = false;
  let persistenceTimer = null;
  const windowStorageKey = `cinius.desktop.windows.v1:${desktop.dataset.userId || 'default'}`;

  const escapeHtml = (value) => String(value ?? '')
    .replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;').replaceAll("'", '&#039;');

  const integerFormatter = new Intl.NumberFormat('tr-TR', {maximumFractionDigits: 0});
  const formatMoney = (value, currency = 'TL') => {
    if (value === null || value === undefined || value === '') return '—';
    const number = Number(value);
    if (!Number.isFinite(number)) return String(value);
    return `${integerFormatter.format(Math.round(number))} ${currency || 'TL'}`;
  };

  const ledgerNumber = new Intl.NumberFormat('tr-TR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  const ledgerMoney = (value, currency) => `${ledgerNumber.format(Number(value))} ${currency || 'TL'}`;
  const moneyColumnSet = data => new Set(data.money_columns || []);
  const displayedCellValue = (data, column, value) => moneyColumnSet(data).has(column)
    ? (data.money_columns.includes('Bakiye') ? ledgerMoney : formatMoney)(value, data.currency)
    : String(value ?? '');

  function windowGeometry(win) {
    return {
      left: win.el.style.left,
      top: win.el.style.top,
      width: win.el.style.width,
      height: win.el.style.height,
    };
  }

  function serializeWindow(win) {
    const base = {
      kind: win.kind,
      key: win.key,
      geometry: windowGeometry(win),
      restoreRect: win.restoreRect || null,
      minimized: Boolean(win.minimized),
      maximized: Boolean(win.maximized),
      z: Number(win.el.style.zIndex) || 0,
    };
    const s = win.state || {};
    if (win.kind === 'submissions') return {...base, state: {form: s.form, label: s.label, page: s.page, filter: s.filter}};
    if (win.kind === 'table') return {...base, state: {table: s.table, label: s.label, filter: s.filter || null, periodFilter: s.periodFilter || null, titleLookup: s.titleLookup || null, page: s.page, perPage: s.perPage, q: s.q || '', sort: s.sort, dir: s.dir}};
    if (win.kind === 'report') return {...base, state: {report: s.report, id: s.id, label: s.label, titleLookup: s.titleLookup || null, page: s.page, perPage: s.perPage, q: s.q || '', sort: s.sort, dir: s.dir}};
    if (win.kind === 'business_report') return {...base, state: {report: s.report, label: s.label, page: s.page, perPage: s.perPage, sort: s.sort, dir: s.dir, grouping: s.grouping, preset: s.preset, start: s.start || '', end: s.end || '', chartExpanded: Boolean(s.chartExpanded)}};
    if (win.kind === 'invoice') return {...base, state: {id: s.id, page: s.page, perPage: s.perPage, q: s.q || '', sort: s.sort, dir: s.dir}};
    if (win.kind === 'editor') return {...base, state: {table: s.table, label: s.label, id: s.id || null, parentKey: s.parentKey || null}};
    if (win.kind === 'settings') return {...base, state: {section: s.section}};
    if (win.kind === 'production_list') return {...base, state: {view: s.view, label: s.label, page: s.page, perPage: s.perPage, q: s.q || '', sort: s.sort, dir: s.dir}};
    if (win.kind === 'production_report') return {...base, state: {report: s.report, label: s.label, page: s.page, perPage: s.perPage, sort: s.sort, dir: s.dir, grouping: s.grouping, preset: s.preset, start: s.start || '', end: s.end || '', chartExpanded: Boolean(s.chartExpanded)}};
    if (win.kind === 'production_project') return {...base, state: {id: s.id || null}};
    return null;
  }

  function saveOpenWindows() {
    if (restoringWindows) return;
    const descriptors = [...windows.values()].map(serializeWindow).filter(Boolean);
    try { localStorage.setItem(windowStorageKey, JSON.stringify(descriptors)); } catch (_) {}
  }

  function scheduleSaveOpenWindows() {
    if (restoringWindows) return;
    clearTimeout(persistenceTimer);
    persistenceTimer = setTimeout(saveOpenWindows, 120);
  }

  function storedWindowDescriptors() {
    try {
      const parsed = JSON.parse(localStorage.getItem(windowStorageKey) || '[]');
      return Array.isArray(parsed) ? parsed.filter(item => item && ['table', 'report', 'business_report', 'invoice', 'editor', 'settings', 'production_list', 'production_report', 'production_project', 'submissions'].includes(item.kind) && item.state)
        .filter(item => item.kind !== 'production_list' || ['all','balances'].includes(item.state.view)) : [];
    } catch (_) {
      return [];
    }
  }

  const toast = (message, type = 'success') => {
    const el = document.createElement('div');
    el.className = `rounded-lg border px-4 py-3 text-sm shadow-xl ${type === 'error' ? 'border-red-300 bg-red-50 text-red-800' : 'border-emerald-300 bg-emerald-50 text-emerald-800'}`;
    el.textContent = message;
    document.getElementById('toast-region').append(el);
    setTimeout(() => el.remove(), 4500);
  };

  function closeRelationMenu() {
    activeRelationMenu?.remove();
    activeRelationMenu = null;
    activeRelationTrigger = null;
  }

  function openRelationMenu(trigger, items, onSelect) {
    if (activeRelationTrigger === trigger) {
      closeRelationMenu();
      return;
    }
    closeRelationMenu();
    const menu = document.createElement('div');
    menu.dataset.relationFloatingMenu = 'true';
    menu.className = 'fixed z-[30000] min-w-56 max-w-80 overflow-auto rounded-lg border border-slate-300 bg-white py-1 shadow-2xl';
    menu.style.maxHeight = `${Math.max(120, Math.min(288, window.innerHeight - 16))}px`;
    menu.innerHTML = items.map((item, index) => `<button type="button" data-floating-relation="${index}" class="block w-full whitespace-nowrap px-3 py-2 text-left text-xs text-slate-700 hover:bg-blue-50 hover:text-blue-800">${escapeHtml(item.action.label)}</button>`).join('');
    document.body.append(menu);
    activeRelationMenu = menu;
    activeRelationTrigger = trigger;

    const triggerRect = trigger.getBoundingClientRect();
    const gap = 6;
    const edge = 8;
    const menuWidth = menu.offsetWidth;
    const menuHeight = menu.offsetHeight;
    let left = triggerRect.right + gap;
    if (left + menuWidth > window.innerWidth - edge) left = triggerRect.left - menuWidth - gap;
    left = Math.max(edge, Math.min(left, window.innerWidth - menuWidth - edge));
    let top = triggerRect.top;
    if (top + menuHeight > window.innerHeight - edge) top = window.innerHeight - menuHeight - edge;
    top = Math.max(edge, top);
    menu.style.left = `${left}px`;
    menu.style.top = `${top}px`;

    menu.querySelectorAll('[data-floating-relation]').forEach(button => button.onclick = event => {
      event.preventDefault(); event.stopPropagation();
      const item = items[Number(button.dataset.floatingRelation)];
      closeRelationMenu();
      onSelect(item);
    });
  }

  document.addEventListener('pointerdown', event => {
    if (!activeRelationMenu) return;
    if (activeRelationMenu.contains(event.target) || activeRelationTrigger?.contains(event.target)) return;
    closeRelationMenu();
  });
  window.addEventListener('resize', closeRelationMenu);

  const api = async (url, options = {}) => {
    const response = await fetch(`api.php${url}`, {
      ...options,
      cache: 'no-store',
      headers: { 'Accept': 'application/json', ...(options.body ? {'Content-Type': 'application/json', 'X-CSRF-Token': csrf} : {}), ...(options.headers || {}) }
    });
    const data = await response.json().catch(() => ({error: 'Invalid server response.'}));
    if (response.status === 401) location.reload();
    if (!response.ok) throw new Error(data.error || 'Request failed.');
    return data;
  };

  const productionApi = async (url, options = {}) => {
    const response = await fetch(`production_api.php${url}`, {
      ...options,
      cache: 'no-store',
      headers: { 'Accept': 'application/json', ...(options.body ? {'Content-Type': 'application/json', 'X-CSRF-Token': csrf} : {}), ...(options.headers || {}) }
    });
    const data = await response.json().catch(() => ({error: 'Geçersiz WebCin sunucu yanıtı.'}));
    if (response.status === 401) location.reload();
    if (!response.ok) throw new Error(data.error || 'WebCin isteği tamamlanamadı.');
    return data;
  };

  function refreshAfterCascadeDelete(table, id, sourceWin) {
    [...windows.values()].forEach(win => {
      const isDeletedEditor = win.kind === 'editor' && win.state?.table === table && Number(win.state?.id) === Number(id);
      const isDeletedInvoice = table === 'faturabaslik' && win.kind === 'invoice' && Number(win.state?.id) === Number(id);
      const isDeletedReport = win.kind === 'report' && Number(win.state?.id) === Number(id) &&
        ((table === 'asp_urun' && win.state?.report === 'product_sales') || (table === 'adresdefteri' && win.state?.report === 'author_sales'));
      if (win === sourceWin || isDeletedEditor || isDeletedInvoice || isDeletedReport) {
        win.dirty = false;
        closeWindow(win);
      } else if (win.kind === 'table') {
        loadGrid(win);
      } else if (win.kind === 'invoice') {
        loadInvoice(win);
      } else if (win.kind === 'report') {
        loadReport(win);
      } else if (win.kind === 'business_report') {
        loadBusinessReport(win);
      }
    });
  }

  async function requestPublisherDelete(id) {
    const send = confirm => api('?action=publisher_delete', {method:'POST', body:JSON.stringify({id,confirm})});
    try {
      const plan = await send();
      const message = [
        `“${plan.name || 'Adsız yayınevi'}” (#${id}) ve ${plan.products} ürün kalıcı olarak silinsin mi?`,
        plan.lines && `DİKKAT! Bu ürünler ${plan.invoices} faturada kullanılıyor. ${plan.lines} fatura satırı eşleşmesiz kalacak.`,
        plan.cash && `${plan.cash} kasa hareketinin ürün bağlantısı kaldırılacak.`,
        plan.warehouse && `${plan.warehouse} depo satırının ürün bağlantısı kaldırılacak.`,
        'Faturalar, kasa ve depo kayıtları ile tutarları korunacak.',
        Number(id) === 1 && 'Bu yayınevi yeni ürünler için varsayılan olabilir.',
        'Bu işlem geri alınamaz.'
      ].filter(Boolean).join('\n\n');
      if (!window.confirm(message)) return;
      const result = await send(plan.token);
      if (!result.deleted) throw new Error('Silme işlemi tamamlanamadı.');
      refreshAfterCascadeDelete('ureticiler', id);
      toast(`Yayınevi ve ${result.products} ürün silindi. ${result.lines} fatura satırının ürün bağlantısı kaldırıldı.`);
    } catch (error) {
      toast(error.message, 'error');
    }
  }

  async function requestCascadeDelete(table, id, sourceWin) {
    let preview;
    try {
      preview = await api(`?action=delete_preview&table=${encodeURIComponent(table)}&id=${encodeURIComponent(id)}`);
    } catch (error) {
      toast(error.message, 'error');
      return;
    }
    const overlay = document.createElement('div');
    overlay.className = 'fixed inset-0 flex items-center justify-center bg-slate-950/60 p-4';
    overlay.style.zIndex = '50000';
    const groups = preview.groups.map(group => {
      const ids = group.ids.length ? group.ids.map(value => `#${escapeHtml(value)}`).join(', ') : '—';
      const actionLabel = group.action === 'update' ? 'yeniden hesaplanacak' : 'silinecek';
      return `<div class="rounded border border-slate-200 bg-slate-50 p-3"><div class="flex items-start gap-3"><div class="min-w-0 flex-1"><div class="font-medium text-slate-800">${escapeHtml(group.label)}</div><div class="text-xs text-slate-500">${escapeHtml(group.table)} · ${actionLabel}</div></div><strong class="rounded bg-white px-2 py-1 text-sm text-slate-800">${Number(group.count).toLocaleString('tr-TR')}</strong></div><div class="mt-2 break-words text-xs text-slate-500">${ids}${group.truncated ? ' … (ilk 200 ID gösteriliyor)' : ''}</div></div>`;
    }).join('');
    overlay.innerHTML = `<div class="flex max-h-[90vh] w-full max-w-3xl flex-col overflow-hidden rounded-xl border border-slate-300 bg-white shadow-2xl"><div class="border-b border-slate-200 px-5 py-4"><h2 class="text-lg font-semibold text-slate-900">${escapeHtml(preview.title)} silinsin mi?</h2><p class="mt-1 text-sm text-red-700">${escapeHtml(preview.warning)}</p></div><div class="min-h-0 flex-1 overflow-auto p-5"><div class="mb-4 rounded-lg border border-red-200 bg-red-50 p-4"><span class="text-sm text-red-800"><strong>${Number(preview.delete_group_count).toLocaleString('tr-TR')}</strong> silme grubundaki kayıtlar kaldırılacak. Her grubun kesin sayısı aşağıda gösterilir; plan onay anında veritabanında yeniden doğrulanır.</span></div><div class="space-y-2">${groups || '<p class="text-sm text-slate-500">İlişkili kayıt bulunamadı.</p>'}</div></div><div class="flex shrink-0 justify-end gap-2 border-t border-slate-200 bg-slate-50 px-5 py-4"><button type="button" class="toolbar-button" data-cancel>Vazgeç</button><button type="button" class="toolbar-button bg-red-600 text-white hover:bg-red-700" data-confirm>İlişkili Kayıtlarla Birlikte Sil</button></div></div>`;
    document.body.append(overlay);
    const cancel = () => overlay.remove();
    overlay.querySelector('[data-cancel]').onclick = cancel;
    overlay.addEventListener('pointerdown', event => { if (event.target === overlay) cancel(); });
    overlay.querySelector('[data-confirm]').onclick = async event => {
      const button = event.currentTarget;
      button.disabled = true;
      button.textContent = 'Siliniyor…';
      try {
        const result = await api('?action=delete_record', {method: 'POST', body: JSON.stringify({table, id})});
        overlay.remove();
        toast(`${Number(result.total || 0).toLocaleString('tr-TR')} kayıt silindi.`);
        refreshAfterCascadeDelete(table, id, sourceWin);
      } catch (error) {
        toast(error.message, 'error');
        button.disabled = false;
        button.textContent = 'İlişkili Kayıtlarla Birlikte Sil';
      }
    };
  }

  function activateWindow(win) {
    topZ += 1;
    win.el.style.zIndex = topZ;
    windows.forEach(item => item.task.classList.remove('bg-blue-600'));
    win.task.classList.add('bg-blue-600');
    scheduleSaveOpenWindows();
  }

  function updateEmptyState() {
    document.getElementById('empty-desktop').classList.toggle('hidden', windows.size > 0);
  }

  function closeWindow(win) {
    if (win.dirty && !confirm('Kaydedilmemiş değişiklikler kaybolacak. Pencere kapatılsın mı?')) return;
    win.el.remove();
    win.task.remove();
    windows.delete(win.key);
    updateEmptyState();
    scheduleSaveOpenWindows();
  }

  function minimizeWindow(win) {
    win.el.classList.add('hidden');
    win.minimized = true;
    win.task.classList.remove('bg-blue-600');
    scheduleSaveOpenWindows();
  }

  function restoreWindow(win) {
    win.el.classList.remove('hidden');
    win.minimized = false;
    activateWindow(win);
    scheduleSaveOpenWindows();
  }

  function maximizeWindow(win) {
    if (!win.maximized) {
      win.restoreRect = {left: win.el.style.left, top: win.el.style.top, width: win.el.style.width, height: win.el.style.height};
      Object.assign(win.el.style, {left: '0px', top: '0px', width: `${desktop.clientWidth}px`, height: `${desktop.clientHeight}px`});
    } else {
      Object.assign(win.el.style, win.restoreRect);
    }
    win.maximized = !win.maximized;
    scheduleSaveOpenWindows();
  }

  const pixelValue = (value, fallback) => {
    const parsed = Number.parseFloat(String(value ?? ''));
    return Number.isFinite(parsed) ? parsed : fallback;
  };

  function fitRectInsideDesktop(rect = {}, fallback = {}) {
    const desktopWidth = Math.max(1, desktop.clientWidth);
    const desktopHeight = Math.max(1, desktop.clientHeight);
    const minimumWidth = Math.min(280, desktopWidth);
    const minimumHeight = Math.min(180, desktopHeight);
    const width = Math.max(minimumWidth, Math.min(pixelValue(rect.width, fallback.width ?? 960), desktopWidth));
    const height = Math.max(minimumHeight, Math.min(pixelValue(rect.height, fallback.height ?? 620), desktopHeight));
    const left = Math.max(0, Math.min(pixelValue(rect.left, fallback.left ?? 0), desktopWidth - width));
    const top = Math.max(0, Math.min(pixelValue(rect.top, fallback.top ?? 0), desktopHeight - height));
    return {left: `${left}px`, top: `${top}px`, width: `${width}px`, height: `${height}px`};
  }

  function fitWindowInsideDesktop(win) {
    if (win.maximized) {
      Object.assign(win.el.style, {left: '0px', top: '0px', width: `${desktop.clientWidth}px`, height: `${desktop.clientHeight}px`});
      return;
    }
    Object.assign(win.el.style, fitRectInsideDesktop(windowGeometry(win)));
  }

  function makeDraggable(win, handle) {
    handle.addEventListener('pointerdown', event => {
      if (event.target.closest('button') || win.maximized) return;
      activateWindow(win);
      const startX = event.clientX, startY = event.clientY;
      const startLeft = win.el.offsetLeft, startTop = win.el.offsetTop;
      handle.setPointerCapture(event.pointerId);
      const move = e => {
        const left = startLeft + e.clientX - startX;
        const top = startTop + e.clientY - startY;
        win.el.style.left = `${left}px`; win.el.style.top = `${top}px`;
      };
      const up = () => { handle.removeEventListener('pointermove', move); handle.removeEventListener('pointerup', up); scheduleSaveOpenWindows(); };
      handle.addEventListener('pointermove', move); handle.addEventListener('pointerup', up);
    });
  }

  function updateWindowTitle(win, title) {
    win.title = title;
    win.el.querySelector('[data-window-title]').textContent = title;
    win.el.querySelector('[data-window-title]').title = title;
    win.task.textContent = title;
    win.task.title = title;
  }

  function createWindow(key, title, width = 960, height = 620, options = {}) {
    if (windows.has(key)) { restoreWindow(windows.get(key)); return windows.get(key); }
    sequence += 1;
    const el = document.createElement('section');
    el.className = `desktop-window${options.relationship ? ' relationship-window' : ''}`;
    const initialRect = fitRectInsideDesktop({
      width,
      height,
      left: 20 + (sequence % 9) * 24,
      top: 16 + (sequence % 7) * 22,
    }, {width, height});
    Object.assign(el.style, initialRect, {resize: 'both'});
    el.innerHTML = `<header class="window-titlebar"><span class="mr-1 text-blue-300">◆</span><span class="min-w-0 flex-1 truncate font-medium" data-window-title title="${escapeHtml(title)}">${escapeHtml(title)}</span><button class="window-button" data-action="min" title="Küçült">—</button><button class="window-button" data-action="max" title="Büyüt">□</button><button class="window-button hover:bg-red-600" data-action="close" title="Kapat">×</button></header><div class="window-body min-h-0 flex-1 overflow-hidden bg-slate-100"><div class="flex h-full items-center justify-center text-sm text-slate-500">Yükleniyor…</div></div>`;
    desktop.append(el);
    const task = document.createElement('button');
    task.className = 'max-w-56 truncate rounded bg-slate-700 px-3 py-1.5 text-xs hover:bg-slate-600';
    task.textContent = title; taskbar.append(task);
    const win = {key, title, el, task, body: el.querySelector('.window-body'), minimized: false, maximized: false, dirty: false};
    windows.set(key, win); updateEmptyState(); activateWindow(win);
    makeDraggable(win, el.querySelector('.window-titlebar'));
    el.addEventListener('pointerdown', () => activateWindow(win));
    el.querySelector('[data-action="min"]').onclick = () => minimizeWindow(win);
    el.querySelector('[data-action="max"]').onclick = () => maximizeWindow(win);
    el.querySelector('[data-action="close"]').onclick = () => closeWindow(win);
    el.querySelector('.window-titlebar').ondblclick = event => { if (!event.target.closest('button')) maximizeWindow(win); };
    task.onclick = () => win.minimized ? restoreWindow(win) : (Number(win.el.style.zIndex) === topZ ? minimizeWindow(win) : activateWindow(win));
    new ResizeObserver(() => scheduleSaveOpenWindows()).observe(el);
    return win;
  }

  function dataUrlForWindow(win, page, perPage) {
    const s = win.state;
    if (win.kind === 'production_list') {
      return `?action=list&view=${encodeURIComponent(s.view)}&page=${page}&per_page=${perPage}&q=${encodeURIComponent(s.q)}&sort=${encodeURIComponent(s.sort)}&dir=${s.dir}`;
    }
    if (win.kind === 'production_report') {
      return `?action=report&report=${encodeURIComponent(s.report)}&grouping=${encodeURIComponent(s.grouping)}&preset=${encodeURIComponent(s.preset)}&start=${encodeURIComponent(s.start || '')}&end=${encodeURIComponent(s.end || '')}&page=${page}&per_page=${perPage}&sort=${encodeURIComponent(s.sort || '')}&dir=${s.dir}`;
    }
    if (win.kind === 'invoice') {
      return `?action=invoice&id=${encodeURIComponent(s.id)}&page=${page}&per_page=${perPage}&q=${encodeURIComponent(s.q)}&sort=${encodeURIComponent(s.sort)}&dir=${s.dir}`;
    }
    if (win.kind === 'report') {
      return `?action=report&report=${encodeURIComponent(s.report)}&id=${encodeURIComponent(s.id)}&page=${page}&per_page=${perPage}&q=${encodeURIComponent(s.q)}&sort=${encodeURIComponent(s.sort)}&dir=${s.dir}`;
    }
    if (win.kind === 'business_report') {
      return `?action=business_report&report=${encodeURIComponent(s.report)}&grouping=${encodeURIComponent(s.grouping)}&preset=${encodeURIComponent(s.preset)}&start=${encodeURIComponent(s.start || '')}&end=${encodeURIComponent(s.end || '')}&page=${page}&per_page=${perPage}&sort=${encodeURIComponent(s.sort || '')}&dir=${s.dir}`;
    }
    const filterQuery = s.filter ? `&filter_column=${encodeURIComponent(s.filter.column)}&filter_value=${encodeURIComponent(s.filter.value)}` : '';
    const periodQuery = s.periodFilter ? `&period_start=${encodeURIComponent(s.periodFilter.start)}&period_end=${encodeURIComponent(s.periodFilter.end)}` : '';
    const balanceQuery = s.table === 'adresdefteri' && s.balance ? `&balance=${encodeURIComponent(s.balance)}` : '';
    return `?action=list&table=${encodeURIComponent(s.table)}&page=${page}&per_page=${perPage}&q=${encodeURIComponent(s.q)}&sort=${encodeURIComponent(s.sort)}&dir=${s.dir}${filterQuery}${periodQuery}${balanceQuery}`;
  }

  async function fetchAllWindowRows(win) {
    const rows = [];
    let columns = [];
    let page = 1;
    let pages = 1;
    let moneyColumns = [];
    let currency = 'TL';
    let totals = {};
    let numericColumns = [];
    do {
      const data = ['production_list', 'production_report'].includes(win.kind)
        ? await productionApi(dataUrlForWindow(win, page, 1000))
        : await api(dataUrlForWindow(win, page, 1000));
      columns = data.columns;
      moneyColumns = data.money_columns || [];
      currency = data.currency || currency;
      totals = data.totals || totals;
      numericColumns = data.numeric_columns || numericColumns;
      rows.push(...data.rows);
      pages = data.pages;
      page += 1;
    } while (page <= pages);
    return {columns, rows, money_columns: moneyColumns, currency, totals, numeric_columns:numericColumns};
  }

  const salesColumnLabels = {
    ID:'Satır No', faturaNo:'Fatura No', FaturaTarih:'Tarih', Musteri:'Müşteri',
    urunAD:'Kitap', FaturaTuru:'Tür', miktar:'Adet', urunEder:'Birim Fiyat',
    urunIndirim:'İndirim %', urunKDV:'KDV %', urunKDVsizToplam:'KDV’siz Birim', SatirToplami:'Toplam'
  };
  function columnLabel(win, column) {
    return win.kind === 'report' && ['product_sales','author_sales'].includes(win.state.report)
      ? salesColumnLabels[column] ?? column : column;
  }

  function reportTotalRow(data) {
    if (!data.totals || Object.keys(data.totals).length === 0 || !data.columns?.length) return null;
    const row={};
    data.columns.forEach(column=>{row[column]=Object.prototype.hasOwnProperty.call(data.totals,column)?data.totals[column]:'';});
    row[data.columns[0]]='TOPLAM';
    return row;
  }

  const safeFilename = title => String(title).replace(/[\\/:*?"<>|]+/g, '-').replace(/\s+/g, ' ').trim() || 'tablo';
  const csvCell = value => `"${String(value ?? '').replaceAll('"', '""')}"`;

  async function exportWindowToExcel(win, button) {
    const original = button.textContent;
    button.disabled = true;
    button.textContent = 'Hazırlanıyor…';
    try {
      const data = await fetchAllWindowRows(win);
      const {columns, rows} = data;
      const totalRow=reportTotalRow(data);
      const exportRows=totalRow?[...rows,totalRow]:rows;
      const csv = '\uFEFF' + [columns.map(column => csvCell(columnLabel(win, column))).join(';'), ...exportRows.map(row => columns.map(column => csvCell(displayedCellValue(data, column, row[column]))).join(';'))].join('\r\n');
      const url = URL.createObjectURL(new Blob([csv], {type: 'text/csv;charset=utf-8'}));
      const link = document.createElement('a');
      link.href = url;
      link.download = `${safeFilename(win.title)}.csv`;
      document.body.append(link);
      link.click();
      link.remove();
      URL.revokeObjectURL(url);
      toast(`${rows.length.toLocaleString('tr-TR')} satır Excel uyumlu CSV olarak dışa aktarıldı.`);
    } catch (error) {
      toast(error.message, 'error');
    } finally {
      button.disabled = false;
      button.textContent = original;
    }
  }

  async function printWindowTable(win, button) {
    const printTab = window.open('about:blank', '_blank');
    if (!printTab) {
      toast('Yazdırma sekmesi açılamadı. Tarayıcının açılır pencere iznini kontrol edin.', 'error');
      return;
    }
    printTab.document.write('<!doctype html><html><head><meta charset="utf-8"><title>Tablo hazırlanıyor…</title></head><body style="font-family:Arial,sans-serif;padding:24px">Tablo hazırlanıyor…</body></html>');
    const original = button.textContent;
    button.disabled = true;
    button.textContent = 'Hazırlanıyor…';
    try {
      const data = await fetchAllWindowRows(win);
      const {columns, rows} = data;
      const moneyColumns = moneyColumnSet(data);
      const header = columns.map(column => `<th${moneyColumns.has(column) ? ' style="text-align:right"' : ''}>${escapeHtml(columnLabel(win, column))}</th>`).join('');
      const totalRow=reportTotalRow(data);
      const body = rows.map(row => `<tr>${columns.map(column => `<td${moneyColumns.has(column) ? ' style="text-align:right;white-space:nowrap"' : ''}>${escapeHtml(displayedCellValue(data, column, row[column]))}</td>`).join('')}</tr>`).join('')+(totalRow?`<tr style="font-weight:bold;background:#dbeafe">${columns.map(column=>`<td${moneyColumns.has(column)?' style="text-align:right;white-space:nowrap"':''}>${escapeHtml(displayedCellValue(data,column,totalRow[column]))}</td>`).join('')}</tr>`:'');
      printTab.document.open();
      printTab.document.write(`<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>${escapeHtml(win.title)}</title><style>body{font-family:Arial,sans-serif;color:#0f172a;margin:24px}header{display:flex;align-items:center;gap:16px;margin-bottom:18px}h1{font-size:20px;margin:0;flex:1}button{border:1px solid #94a3b8;border-radius:5px;background:#fff;padding:8px 14px;cursor:pointer}table{width:100%;border-collapse:collapse;font-size:10px}th,td{border:1px solid #cbd5e1;padding:5px;text-align:left;vertical-align:top}th{background:#e2e8f0}tr:nth-child(even){background:#f8fafc}@media print{body{margin:0}header button{display:none}thead{display:table-header-group}tr{break-inside:avoid}}</style></head><body><header><h1>${escapeHtml(win.title)}</h1><span>${rows.length.toLocaleString('tr-TR')} kayıt</span><button type="button" onclick="window.print()">Yazdır / PDF</button></header><table><thead><tr>${header}</tr></thead><tbody>${body}</tbody></table></body></html>`);
      printTab.document.close();
    } catch (error) {
      printTab.document.body.innerHTML = `<p style="color:#b91c1c">${escapeHtml(error.message)}</p>`;
    } finally {
      button.disabled = false;
      button.textContent = original;
    }
  }

  function initializeOutputButtons(win) {
    win.body.querySelector('[data-export]').onclick = event => exportWindowToExcel(win, event.currentTarget);
    win.body.querySelector('[data-print]').onclick = event => printWindowTable(win, event.currentTarget);
  }

  async function parasutApi(action, body = null, query = {}) {
    const response = await fetch(`parasut_api.php?${new URLSearchParams({action, ...query})}`, {
      method: body === null ? 'GET' : 'POST', cache: 'no-store',
      headers: {'Accept': 'application/json', ...(body === null ? {} : {'Content-Type': 'application/json', 'X-CSRF-Token': csrf})},
      ...(body === null ? {} : {body: JSON.stringify(body)})
    });
    const data = await response.json().catch(() => ({error: 'Sunucu yanıtı okunamadı.'}));
    if (!response.ok) throw new Error(data.error || 'Paraşüt işlemi başarısız.');
    return data;
  }

  async function openParasutSettings() {
    const win = createWindow('parasut-settings', 'Paraşüt — Bağlantı / API Ayarları', 720, 720);
    if (!win) return;
    try {
      const data = await parasutApi('settings');
      const suggested = new URL('/oauth/callback', location.origin).href;
      win.body.innerHTML = `<form class="flex h-full flex-col"><div class="flex-1 overflow-auto space-y-4 p-5">
        <p class="rounded border p-3 text-sm" data-status>${data.connected ? 'Hesap bağlı.' : 'Hesap henüz bağlı değil.'} Firma ID: ${escapeHtml(data.company_id || 'Seçilmedi')}</p>
        <label class="block text-sm">Client ID / API anahtarı<input class="form-input" name="client_id" required maxlength="255" value="${escapeHtml(data.client_id)}"></label>
        <label class="block text-sm">Client Secret<input class="form-input" type="password" name="client_secret" autocomplete="new-password" placeholder="${data.has_secret ? 'Kayıtlı — değiştirmek için girin' : 'Confidential client için gerekli'}"><span class="text-xs text-slate-500">Boş bırakırsanız kayıtlı secret korunur. Secret ve tokenlar tarayıcıya geri gönderilmez.</span></label>
        <label class="block text-sm">Callback URL<input class="form-input" name="callback_url" type="url" required value="${escapeHtml(data.callback_url || suggested)}"><span class="text-xs text-slate-500">Paraşüt’te kayıtlı adresle birebir aynı olmalı. Önerilen adres: ${escapeHtml(suggested)}</span></label>
        <label class="block text-sm">OAuth yöntemi<select class="form-input" name="auth_mode"><option value="pkce" ${data.auth_mode === 'pkce' ? 'selected' : ''}>DevHub — Authorization Code + PKCE</option><option value="legacy" ${data.auth_mode === 'legacy' ? 'selected' : ''}>Eski API istemcisi — api.parasut.com OAuth</option></select></label>
        <label class="block text-sm">Firma ID<input class="form-input" name="company_id" inputmode="numeric" pattern="[1-9][0-9]*" value="${escapeHtml(data.company_id)}" placeholder="Bağlandıktan sonra firma listesinden seçebilirsiniz"></label>
        <div class="flex flex-wrap gap-2"><button class="toolbar-button" type="button" data-companies>Firmaları Getir</button><select class="form-input hidden" aria-label="Paraşüt firması" data-company-list></select></div>
        <p class="text-xs text-slate-500">Ayar değişiklikleri mevcut bağlantıyı sıfırlar. Kaydettikten sonra hesabı yeniden bağlayın. Ürün eşleştirmeleri firma bazında korunur.</p>
        <p class="text-sm text-red-700" data-error role="alert"></p>
        </div><div class="flex flex-wrap justify-end gap-2 border-t p-3"><button class="toolbar-button" type="button" data-disconnect>Bağlantıyı Kaldır</button><button class="toolbar-button" type="submit">Kaydet</button><button class="toolbar-button" type="button" data-connect>Kaydet ve Paraşüt’e Bağlan</button></div></form>`;
      const form = win.body.querySelector('form'), error = form.querySelector('[data-error]');
      const save = async () => {
        if (!form.reportValidity()) return false;
        const saved = await parasutApi('save_settings', Object.fromEntries(new FormData(form)));
        win.dirty = false; form.elements.client_secret.value = '';
        form.elements.client_secret.placeholder = saved.has_secret ? 'Kayıtlı — değiştirmek için girin' : 'Confidential client için gerekli';
        form.querySelector('[data-status]').textContent = saved.connected ? 'Hesap bağlı.' : 'Ayarlar kaydedildi. Hesabı bağlayın.';
        return true;
      };
      let busy = false;
      const run = async task => {
        if (busy) return;
        busy = true; error.textContent = ''; form.querySelectorAll('button').forEach(button => button.disabled = true);
        try { await task(); } catch (failure) { error.textContent = failure.message; }
        finally { busy = false; form.querySelectorAll('button').forEach(button => button.disabled = false); }
      };
      form.oninput = () => { win.dirty = true; };
      form.onsubmit = event => { event.preventDefault(); run(save); };
      form.querySelector('[data-connect]').onclick = () => run(async () => { if (await save()) { const result = await parasutApi('authorize', {}); location.assign(result.url); } });
      form.querySelector('[data-disconnect]').onclick = () => run(async () => { await parasutApi('disconnect', {}); form.querySelector('[data-status]').textContent = 'Yerel bağlantı kaldırıldı.'; });
      form.querySelector('[data-companies]').onclick = () => run(async () => {
        const result = await parasutApi('companies');
        const select = form.querySelector('[data-company-list]');
        select.innerHTML = '<option value="">Firma seçin…</option>' + result.companies.map(company => `<option value="${escapeHtml(company.id)}">${escapeHtml(company.name)} (#${escapeHtml(company.id)})</option>`).join('');
        select.classList.remove('hidden');
        if (!result.companies.length) error.textContent = 'Bu hesap için firma bulunamadı.';
        select.onchange = () => { if (select.value) { form.elements.company_id.value = select.value; win.dirty = true; } };
      });
    } catch (error) { win.body.innerHTML = `<div class="p-5 text-red-700" role="alert">${escapeHtml(error.message)}</div>`; }
  }

  function openParasutSyncPreview(plan) {
    const win = createWindow(`parasut-sync:${plan.plan_id}`, 'Paraşüt — Aktarım Önizlemesi', 1000, 700);
    if (!win) return;
    win.body.innerHTML = `<div class="flex h-full flex-col"><div class="space-y-2 overflow-auto border-b p-3 text-sm"><p><strong>${plan.total} ürün</strong> · ${plan.full ? 'Tam aktarım' : 'Yeni ürünler'} · ${plan.already} ürün daha önce aktarıldı. Eşleşen stok kodları güncellenir; bulunmayanlar oluşturulur. Kod olarak barkod/ISBN kullanılır. Boş veya katalogda tekrarlanan barkod/ISBN aktarılmaz.</p><p>Yerel fiyata %${plan.discount} indirim uygulanır. KDV hariç fiyat en yakın tam sayıya yuvarlanır. Alış fiyatı 0; stok miktarları gönderilmez.</p><div class="flex gap-2"><button class="toolbar-button" data-start>Aktarımı Başlat</button><button class="toolbar-button" data-stop disabled>Duraklat</button><span class="ml-auto" data-progress aria-live="polite">Hazır</span></div><p class="text-red-700" data-error role="alert"></p></div><div class="min-h-0 flex-1 overflow-auto"><table class="w-full text-sm"><thead><tr class="bg-slate-200"><th class="p-2 text-left">Kod</th><th class="p-2 text-left">Ürün</th><th class="p-2 text-right">KDV dahil fiyat</th><th class="p-2 text-right">Gönderilecek fiyat (KDV hariç)</th><th class="p-2 text-left">Durum</th></tr></thead><tbody>${plan.rows.map((row,index) => `<tr class="border-b" data-sync-row="${index}"><td class="p-2">${escapeHtml(row.code)}</td><td class="p-2">${escapeHtml(row.name)}</td><td class="p-2 text-right">${escapeHtml(row.price)} ${escapeHtml(plan.currency)}</td><td class="p-2 text-right">${Number(row.api_price).toLocaleString('tr-TR', {minimumFractionDigits:2})}</td><td class="p-2" data-result>${row.remote_id ? 'Güncellenecek #' + escapeHtml(row.remote_id) : 'Kodla aranacak / oluşturulacak'}</td></tr>`).join('')}</tbody></table></div></div>`;
    const start = win.body.querySelector('[data-start]'), stop = win.body.querySelector('[data-stop]');
    start.disabled = plan.total === 0;
    if (plan.skipped?.length) {
      const skipped = document.createElement('details');
      skipped.className = 'border-b p-3 text-sm';
      skipped.innerHTML = `<summary>${plan.skipped.length} ürün atlandı</summary>${plan.skipped.map(row => `<p>#${escapeHtml(row.id)} ${escapeHtml(row.name)}: ${escapeHtml(row.reason)}</p>`).join('')}`;
      start.parentElement.before(skipped);
    }
    const progress = win.body.querySelector('[data-progress]'), error = win.body.querySelector('[data-error]');
    const resultText = result => result.action === 'skipped' ? `Atlandı: ${result.reason}` : `${result.action === 'created' ? 'Oluşturuldu' : 'Güncellendi'} #${result.remote_id}`;
    let running = false, stopped = false, index = plan.results.length;
    const cells = win.body.querySelectorAll('[data-result]');
    plan.results.forEach((result, i) => cells[i].textContent = resultText(result));
    if (index) {
      start.disabled = index === plan.total;
      start.textContent = start.disabled ? 'Aktarım Tamamlandı' : 'Devam Et';
      progress.textContent = `${index} / ${plan.total} tamamlandı`;
      cells[index]?.scrollIntoView({block:'nearest'});
    }
    stop.onclick = () => { stopped = true; stop.disabled = true; progress.textContent = 'Geçerli ürün tamamlanınca duracak…'; };
    start.onclick = async () => {
      if (running) return;
      running = true; stopped = false; win.dirty = true; error.textContent = ''; start.disabled = true; stop.disabled = false;
      try {
        while (index < plan.total && !stopped && win.el.isConnected) {
          const cell = win.body.querySelector(`[data-sync-row="${index}"] [data-result]`);
          cell.textContent = 'Gönderiliyor…';
          try {
            const result = await parasutApi('sync', {plan_id:plan.plan_id, index});
            cell.textContent = resultText(result);
          } catch (failure) { cell.textContent = 'Tamamlanamadı'; throw failure; }
          index++; progress.textContent = `${index} / ${plan.total} tamamlandı`;
        }
      } catch (failure) { error.textContent = failure.message + ' İşlem durdu. Sorunu giderdikten sonra devam edebilirsiniz.'; }
      finally {
        running = false; win.dirty = false; stop.disabled = true;
        start.textContent = index === plan.total ? 'Aktarım Tamamlandı' : 'Devam Et'; start.disabled = index === plan.total;
        progress.textContent = `${index} / ${plan.total} tamamlandı`;
      }
    };
  }

  function parasutDocumentLabel({document_type, scenario, print_status, item_type}) {
    if (document_type === 'e_archives' || print_status === 'e_archive_sent') return 'e-Arşiv Fatura';
    if (document_type === 'e_invoices' || print_status === 'e_invoice_sent') {
      if (scenario === 'commercial') return 'Ticari e-Fatura';
      if (scenario === 'basic') return 'Temel e-Fatura';
      return 'e-Fatura';
    }
    return print_status || item_type || 'Satış faturası';
  }

  async function openParasutInvoiceDetail(id) {
    const win = createWindow('parasut-invoice:' + id, 'Paraşüt — Fatura Detayı #' + id, 1060, 720);
    if (!win) return;
    win.body.innerHTML = '<div class="p-6">Fatura yükleniyor…</div>';
    try {
      const {header:h, customer:c, lines, document_type, scenario, tags} = await parasutApi('invoice_detail', null, {id});
      const show = value => escapeHtml(String(value ?? '') || '—');
      const number = (value, decimals = 2) => value == null || value === '' || !Number.isFinite(Number(value))
        ? '—' : Number(value).toLocaleString('tr-TR', {minimumFractionDigits:decimals, maximumFractionDigits:Math.max(6, decimals)});
      const currency = show(h.currency === 'TRL' ? 'TL' : h.currency);
      const type = parasutDocumentLabel({document_type, scenario});
      const address = [h.billing_address || c.address, h.district || c.district, h.city || c.city].filter(Boolean).join(', ');
      const totals = [['Ara toplam',h.gross_total], ['İndirim',h.total_discount], ['Vergiler hariç',h.before_taxes_total],
        ['ÖTV',h.total_excise_duty], ['ÖİV',h.total_communications_tax], ['KDV',h.total_vat],
        ['KDV tevkifatı',h.total_vat_withholding], ['Stopaj',h.withholding], ['Genel toplam',h.net_total], ['Kalan',h.remaining]];
      win.body.innerHTML = `<div class="h-full overflow-auto bg-white p-5 text-sm">
        <div class="flex flex-wrap justify-between gap-3 border-b pb-3">
          <div><h2 class="text-lg font-semibold">${show(c.name)}</h2>
            <p class="whitespace-pre-line">${show(address)}</p>
            <p>Vergi dairesi: ${show(h.tax_office || c.tax_office)} · VKN/TCKN: ${show(h.tax_number || c.tax_number)}</p>
            <p>${show(c.email)}</p>
            ${tags.length ? `<p>Etiketler: ${show(tags.map(tag => tag.name).join(', '))}</p>` : ''}</div>
          <div class="text-right"><h2 class="text-lg font-semibold">${show(type)} ${show(h.invoice_no)}</h2>
            <p>${h.item_type === 'refund' ? 'İade · ' : ''}Tarih: ${show(h.issue_date)} · Vade: ${show(h.due_date)}</p>
            <p>${show(({paid:'Ödendi',unpaid:'Ödenmedi',partially_paid:'Kısmen ödendi'})[h.payment_status] || h.payment_status)} · ${currency}</p></div>
        </div>
        ${h.description ? `<p class="whitespace-pre-line py-3">${show(h.description)}</p>` : ''}
        <table class="mt-3 w-full"><thead class="bg-slate-200"><tr><th class="p-2 text-left">Ürün / Hizmet</th>
          ${['Miktar','Birim fiyat','İndirim','KDV','Toplam'].map(label => `<th class="p-2 text-right">${label}</th>`).join('')}</tr></thead>
          <tbody>${lines.map(line => {
            const p = line.product;
            const extras = [['Tevkifat',line.vat_withholding_rate],['ÖTV',line.excise_duty_value],['ÖİV',line.communications_tax_rate]]
              .filter(([,v]) => Number(v)).map(([k,v]) => k + ': ' + number(v,0)).join(' · ');
            return `<tr class="border-b"><td class="p-2"><strong>${show(p.name || line.description)}</strong>
              <div class="text-xs text-slate-500">${show([...new Set([p.code,p.barcode].filter(Boolean))].join(' · '))}</div>
              ${p.name && line.description ? show(line.description) : ''}<div>${extras}</div></td>
              <td class="p-2 text-right">${number(line.quantity,0)} ${escapeHtml(p.unit || '')}</td>
              <td class="p-2 text-right">${number(line.unit_price)}</td>
              <td class="p-2 text-right">${line.discount_type === 'amount' ? number(line.discount_value) + ' ' + currency : '%' + number(line.discount_value ?? 0,0)}</td>
              <td class="p-2 text-right">${line.vat_rate == null ? '—' : '%' + number(line.vat_rate,0)}</td>
              <td class="p-2 text-right">${number(line.net_total)}</td></tr>`;
          }).join('') || '<tr><td class="p-3" colspan="6">Fatura satırı yok.</td></tr>'}</tbody>
        </table>
        <table class="ml-auto mt-3">${totals.filter(([,v]) => v != null).map(([label,v]) =>
          `<tr class="${label === 'Genel toplam' ? 'bg-slate-200 font-semibold' : ''}"><td class="p-2">${label}</td><td class="p-2 text-right">${number(v)} ${currency}</td></tr>`).join('')}</table>
      </div>`;
    } catch (error) { win.body.innerHTML = `<p class="p-5 text-red-700" role="alert">${escapeHtml(error.message)}</p>`; }
  }

  function chooseInvoiceCustomer(number, result) {
    return new Promise(resolve => {
      const dialog = document.createElement('dialog');
      dialog.className = 'invoice-customer-picker';
      dialog.setAttribute('aria-labelledby', 'customer-picker-title');
      const date = value => value ? escapeHtml(value.slice(0,10).split('-').reverse().join('.')) : '—';
      dialog.innerHTML = `<form method="dialog">
        <header>
          <h2 id="customer-picker-title">Fatura için cari seçin</h2>
          <p><strong>${escapeHtml(number)}</strong> · ${escapeHtml(result.account)}</p>
        </header>
        <details open>
          <summary>${result.candidates.length} eşleşen cari kart</summary>
          <div class="customer-choices" role="radiogroup" aria-label="Eşleşen cari kartlar">
            ${result.candidates.map(item => `<label>
              <input type="radio" required name="customer" value="${Number(item.id)}">
              <span class="customer-identity"><strong>${escapeHtml(item.name)}</strong>
                <small>#${Number(item.id)}${item.office ? ' · ' + escapeHtml(item.office) : ''}</small>
              </span>
              <span class="customer-history">
                <span>Son aktarım <b>${date(item.last_sync)}</b></span>
                <span>Son fatura <b>${date(item.last_invoice)}</b></span>
              </span>
            </label>`).join('')}
          </div>
        </details>
        <footer>
          <p>Başarılı aktarımdan sonra seçiminiz hatırlanır.</p>
          <button type="button" class="toolbar-button" value="skip">Bu faturayı atla</button>
          <button type="submit" class="toolbar-button bg-blue-600 text-white" value="import" disabled>Seç ve içe aktar</button>
        </footer>
      </form>`;
      const finish = choice => {
        dialog.close();
        dialog.remove();
        resolve(choice);
      };
      const form = dialog.querySelector('form');
      form.querySelector('[value="skip"]').onclick = () => finish(null);
      form.onchange = () => {
        const selected = form.querySelector('input:checked');
        form.querySelector('[value="import"]').disabled = !selected;
        form.querySelector('summary').textContent = 'Seçilen cari #' + selected.value + ' · ' + selected.closest('label').querySelector('strong').textContent;
      };
      form.onsubmit = event => {
        event.preventDefault();
        if (form.elements.customer.value) finish(Number(form.elements.customer.value));
      };
      dialog.oncancel = event => { event.preventDefault(); finish(null); };
      document.body.append(dialog);
      dialog.showModal();
    });
  }

  async function openParasutInvoices() {
    const win = createWindow('parasut-invoices', 'Paraşüt — Faturaları Karşılaştır', 1180, 720);
    if (!win) return;
    const titlebar = win.el.querySelector('.window-titlebar');
    if (!titlebar.querySelector('[data-invoice-help]')) {
      titlebar.querySelector('[data-action="min"]').insertAdjacentHTML('beforebegin', `
        <button type="button" class="window-button font-bold" data-invoice-help aria-label="Fatura aktarımı hakkında yardım" aria-describedby="invoice-import-help">?</button>
        <div role="tooltip" id="invoice-import-help" class="pointer-events-none absolute right-2 top-9 z-20 rounded bg-slate-800 p-3 text-sm text-white shadow-lg" style="width:min(26rem, 95%)" hidden>Detaylar için müşteri adına tıklayın. e-Faturalar vergi numarasıyla, e-Arşiv faturaları seçilen etiketin carisiyle eşleştirilir. Etiketsiz e-Arşiv faturaları e-Arşiv Trendyol hesabına aktarılır. Eksik cariler yetkiniz varsa oluşturulur.</div>`);
      const help = titlebar.querySelector('[data-invoice-help]');
      const tip = titlebar.querySelector('[role="tooltip"]');
      help.onmouseenter = help.onfocus = help.onclick = () => tip.hidden = false;
      help.onmouseleave = help.onblur = () => tip.hidden = true;
      help.onkeydown = event => { if (event.key === 'Escape') tip.hidden = true; };
    }
    win.body.innerHTML = `<div class="flex h-full flex-col">
      <div class="flex flex-wrap items-center gap-2 border-b p-2">
        <select class="form-input" style="width:auto;height:2.25rem;padding-block:0" aria-label="Belge türü" data-status>
          <option value="">Tüm satış faturaları</option>
          <option value="e_invoice_sent" title="Gönderilmiş tüm e-Fatura senaryolarını içerir">Ticari e-Fatura</option>
          <option value="e_archive_sent">e-Arşiv Fatura</option>
        </select>
        <select class="form-input" style="width:auto;height:2.25rem;padding-block:0" aria-label="Bu sayfadaki yerel durum" data-match>
          <option value="">Tümü</option><option value="exists">Bizde var</option>
          <option value="missing">Bizde yok</option><option value="review">Kontrol gerekli</option>
        </select>
        <button type="button" class="toolbar-button" data-refresh title="Faturaları yenile">↻ Yenile</button>
      </div>
      <div class="min-h-0 flex-1 overflow-auto" data-grid></div>
      <footer class="flex flex-wrap items-center gap-3 border-t p-3">
        <span data-summary class="ml-auto text-sm" aria-live="polite"></span>
        <button class="toolbar-button" data-prev>←</button><button class="toolbar-button" data-next>→</button>
      </footer></div>`;
    const selected = new Set();
    const importButton = document.createElement('button');
    importButton.className = 'toolbar-button';
    importButton.textContent = 'Seçilen Faturaları İçe Aktar';
    importButton.disabled = true;
    if (permissions.has('table:faturabaslik')) win.body.querySelector('footer').prepend(importButton);
    const importErrors = new Map();
    let page = 1, pages = 1, rows = [], busy = false;
    const canImport = row => permissions.has('table:faturabaslik') && row.importable && row.match.status === 'missing';
    const eligible = row => canImport(row) && (row.document_type !== 'e_archives' || row.tags.length < 2 || !!row.tagId);
    const accountPreview = row => {
      if (row.document_type !== 'e_archives' || !canImport(row)) return '';
      if (!row.tags.length) return '<div class="text-xs text-slate-500">e-Arşiv Trendyol</div>';
      if (row.tags.length === 1) return `<div class="text-xs text-slate-500">e-Arşiv ${escapeHtml(row.tags[0].name)}</div>`;
      return `<select class="form-input" aria-label="Cari etiketi" data-tag-for="${escapeHtml(row.id)}">
        <option value="">Cari etiketi seçin</option>
        ${row.tags.map(tag => `<option value="${escapeHtml(tag.id)}" ${tag.id === row.tagId ? 'selected' : ''}>e-Arşiv ${escapeHtml(tag.name)}</option>`).join('')}
      </select>`;
    };
    const amount = new Intl.NumberFormat('tr-TR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const formatTotal = (value, currency) => {
      if (value == null || value === '' || !Number.isFinite(Number(value))) return '—';
      return `${amount.format(Number(value))} ${currency === 'TRL' || currency === 'TRY' ? 'TL' : currency || ''}`.trim();
    };
    const controls = () => {
      win.body.querySelectorAll('button,select,input').forEach(input => input.disabled = busy);
      importButton.disabled = busy || selected.size === 0;
      win.body.querySelector('[data-prev]').disabled = busy || page <= 1;
      win.body.querySelector('[data-next]').disabled = busy || page >= pages;
    };
    const grid = win.body.querySelector('[data-grid]');
    const render = () => {
      const filter = win.body.querySelector('[data-match]').value;
      const visible = rows.filter(row => !filter || row.match.status === filter);
      grid.innerHTML = `<table class="w-full text-sm"><thead><tr class="bg-slate-200"><th class="p-2"><input type="checkbox" data-select-invoices aria-label="Bu sayfadaki uygun faturaları seç"></th>${['Fatura No','Tarih','Müşteri','Tutar','Paraşüt durumu','Yerel durum','Yerel fatura'].map(label => `<th class="p-2 ${label === 'Tutar' ? 'text-right' : 'text-left'}">${label}</th>`).join('')}</tr></thead><tbody>${visible.map(row => `<tr class="border-b"><td class="p-2">${eligible(row) ? `<input type="checkbox" data-import-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(row.number)} seç" ${selected.has(String(row.id)) ? 'checked' : ''}>` : ''}</td><td class="p-2">${escapeHtml(row.number || '—')}<div class="text-xs text-slate-500">#${escapeHtml(row.id)}</div></td><td class="p-2 whitespace-nowrap">${escapeHtml(row.date)}</td><td class="p-2"><button type="button" class="text-left text-blue-700 underline" data-remote-invoice="${escapeHtml(row.id)}" title="Paraşüt faturasını aç">${escapeHtml(row.customer || 'Faturayı aç')}</button>${accountPreview(row)}</td><td class="p-2 whitespace-nowrap text-right">${escapeHtml(formatTotal(row.total, row.currency))}</td><td class="p-2">${escapeHtml(parasutDocumentLabel(row))}</td><td class="p-2"><strong>${({exists:'Bizde var', missing:'Bizde yok', review:'Kontrol gerekli'})[row.match.status]}</strong><div aria-live="polite" class="text-xs ${importErrors.has(String(row.id)) ? 'text-red-700' : 'text-slate-500'}">${escapeHtml(importErrors.get(String(row.id)) || row.match.reason)}</div></td><td class="p-2">${row.match.local_ids.map(id => permissions.has('table:faturabaslik') ? `<button class="toolbar-button" data-local-invoice="${Number(id)}">#${Number(id)} Aç</button>` : `#${Number(id)}`).join(' ')}</td></tr>`).join('') || '<tr><td colspan="8" class="p-6 text-center">Bu sayfada eşleşen fatura yok.</td></tr>'}</tbody></table>`;
      grid.querySelectorAll('[data-tag-for]').forEach(input => input.onchange = () => {
        const row = rows.find(item => String(item.id) === input.dataset.tagFor);
        row.tagId = input.value;
        importErrors.delete(String(row.id));
        selected.delete(String(row.id));
        render();
      });
      grid.querySelectorAll('[data-remote-invoice]').forEach(button => button.onclick = () => openParasutInvoiceDetail(button.dataset.remoteInvoice));
      grid.querySelectorAll('[data-local-invoice]').forEach(button => button.onclick = () => openInvoice(Number(button.dataset.localInvoice)));
      const eligibleRows = visible.filter(eligible);
      const all = grid.querySelector('[data-select-invoices]');
      all.checked = eligibleRows.length > 0 && eligibleRows.every(row => selected.has(String(row.id)));
      all.onchange = () => { eligibleRows.forEach(row => all.checked ? selected.add(String(row.id)) : selected.delete(String(row.id))); render(); };
      grid.querySelectorAll('[data-import-id]').forEach(input => input.onchange = () => {
        input.checked ? selected.add(input.dataset.importId) : selected.delete(input.dataset.importId); render();
      });
      controls();
      all.disabled = busy || !eligibleRows.length;

    };
    const load = async target => {
      if (busy) return;
      busy = true; selected.clear();
      win.body.querySelectorAll('button,select').forEach(input => input.disabled = true);
      grid.innerHTML = '<div class="p-6">Paraşüt faturaları yükleniyor…</div>';
      try {
        const data = await parasutApi('invoices', null, {page:target, print_status:win.body.querySelector('[data-status]').value});
        page = data.page; pages = data.pages; rows = data.rows;
        for (const row of rows) if (!row.importable) importErrors.delete(String(row.id));
        render();
        win.body.querySelector('[data-summary]').textContent = `Sayfa ${page} / ${pages} · Toplam ${data.total} fatura`;
      } catch (error) { grid.innerHTML = `<p class="p-6 text-red-700" role="alert">${escapeHtml(error.message)}</p>`; }
      finally {
        busy = false; controls();
      }
    };
    win.body.querySelector('[data-refresh]').onclick = () => load(page);
    win.body.querySelector('[data-status]').onchange = () => load(1);
    win.body.querySelector('[data-match]').onchange = () => { selected.clear(); render(); };
    importButton.onclick = async () => {
      if (busy || !selected.size) return;
      const ids = [...selected];
      busy = true; win.dirty = true; controls();
      try {
        for (const id of ids) {
          const row = rows.find(item => String(item.id) === id);
          importErrors.delete(id);
          row.match.reason = 'İçe aktarılıyor…';
          render();
          try {
            const tag_id = row.document_type === 'e_archives' ? (row.tagId || row.tags[0]?.id || '') : undefined;
            let result = await parasutApi('import_invoice', {id, tag_id});
            if (result.status === 'choose_customer') {
              const customer_id = await chooseInvoiceCustomer(row.number || id, result);
              if (!customer_id) {
                selected.delete(id);
                row.match.reason = 'Cari seçilmedi. Fatura atlandı.';
                render();
                continue;
              }
              result = await parasutApi('import_invoice', {id, tag_id, customer_id});
            }
            row.match = {status:'exists', reason:result.status === 'imported' ? 'İçe aktarıldı' : 'Zaten kayıtlı', local_ids:[result.local_id]};
            row.importable = false; selected.delete(id);
            if (result.customer_id) row.match.reason += ` · Cari #${result.customer_id}`;
            if (result.archive_status === 'reporting') row.match.reason += ' · Raporlama sürüyor';
            row.match.reason += `${result.archive_account ? ` · ${result.archive_account}` : ''}${result.created_customer ? ' · Yeni cari oluşturuldu' : ''}${result.unlinked_products ? ` · ${result.unlinked_products} satır stok kartına bağlanamadı` : ''}`;
          } catch (error) { importErrors.set(id, error.message); row.match.reason = 'İçe aktarılamadı.'; }
          render();
        }
      } finally { busy = false; win.dirty = false; render(); }
    };
    win.body.querySelector('[data-prev]').onclick = () => load(page - 1);
    win.body.querySelector('[data-next]').onclick = () => load(page + 1);
    await load(1);
  }

  async function openParasutExport(producerId = null, syncMode = false) {
    const win = createWindow(syncMode ? 'parasut-products' : 'parasut-export', syncMode ? 'Paraşüt — Stok Kartlarını Eşitle' : 'Paraşüt’e Ürün Aktar', 680, 700);
    if (!win) return;
    try {
      const response = await fetch(syncMode ? 'parasut_api.php?action=producers' : 'parasut_export.php');
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Üreticiler yüklenemedi.');
      win.body.innerHTML = `<form class="flex h-full flex-col gap-3 p-4">
        ${syncMode ? '<div data-last-export class="text-sm"></div><p class="text-xs text-slate-600">En az 10 ürünü olan üreticiler listelenir. Yeni bir aktarım başlatmak firmanın son aktarımının yerini alır.</p>' : '<p class="text-sm text-slate-600">Excel aktarımı önceki aktarımlardan bağımsızdır.</p>'}
        <input class="form-input" data-producer-search aria-label="Üretici ara" placeholder="Üretici adı veya ID ara…">
        <div class="flex gap-2"><button type="button" class="toolbar-button" data-select-all>Görünenleri seç</button><button type="button" class="toolbar-button" data-clear>Tümünü temizle</button><span class="ml-auto text-sm" data-count aria-live="polite"></span></div>
        <fieldset class="min-h-0 flex-1 overflow-auto rounded border border-slate-300 bg-white p-2" aria-label="Aktarılacak üreticiler" data-producers></fieldset>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="exclude_zero">Fiyatı sıfır olan ürünleri hariç tut</label>
        ${syncMode ? '<label class="flex items-center gap-2 text-sm"><input type="checkbox" name="full">Tam aktarım (daha önce aktarılan ürünleri de güncelle)</label>' : ''}
        <div class="flex gap-3"><label class="flex-1 text-sm">İndirim (%)<input class="form-input" type="number" name="discount" min="0" max="100" step="0.01" value="0" required></label><label class="flex-1 text-sm">KDV oranı (tüm ürünler)<select class="form-input" name="vat"><option value="0">%0</option><option value="1">%1</option><option value="10">%10</option><option value="20">%20</option></select></label><label class="flex-1 text-sm">Birim (tüm ürünler)<input class="form-input" name="unit" value="Adet" required maxlength="100"></label></div>
        <p class="text-xs text-slate-500">Satış fiyatı: eder · ${syncMode ? 'Kod ve barkod: barkod1 (boşsa ISBN); boş veya tekrarlanan kodlar atlanır.' : 'Kod: ürün ID · Barkod: barkod1 (boşsa ISBN).'} KDV oranı ve birim tüm ürünlere uygulanır. ${syncMode ? 'KDV hariç' : 'KDV dahil'} indirimli fiyat tam sayıya yuvarlanır. · Alış fiyatı: 0. Döviz uygulama ayarından alınır. Stok alanları boş bırakılır.</p>
        <div class="text-sm text-red-700" data-error role="alert"></div>
        ${syncMode ? '' : '<div data-downloads class="text-sm" hidden></div>'}
        <div class="flex justify-end gap-2"><button type="button" class="toolbar-button" data-cancel>Vazgeç</button><button type="submit" class="toolbar-button">${syncMode ? 'Aktarımı Önizle' : '⇩ Paraşüt Excel İndir'}</button></div>
      </form>`;
      const form = win.body.querySelector('form');
      const list = form.querySelector('[data-producers]');
      list.innerHTML = data.producers.length ? data.producers.map(producer => {
        const name = producer.name || (Number(producer.ID) === 0 ? 'Üretici bağlantısı yok' : 'Üretici bulunamadı');
        return `<label class="flex items-center gap-2 p-2 text-sm" data-producer-row><input type="checkbox" name="producer" value="${escapeHtml(producer.ID)}" ${producerId !== null && Number(producer.ID) === Number(producerId) ? 'checked' : ''}><span>#${escapeHtml(producer.ID)} — ${escapeHtml(name)} (${escapeHtml(producer.product_count)} ürün)</span></label>`;
      }).join('') : '<p class="p-3 text-sm">Aktarılabilecek ürün bulunamadı.</p>';
      const button = form.querySelector('[type="submit"]');
      let downloading = false;
      const update = () => {
        const count = list.querySelectorAll('input:checked').length;
        form.querySelector('[data-count]').textContent = `${count} üretici seçili`;
        button.disabled = downloading || count === 0;
      };
      list.onchange = update;
      form.querySelector('[data-producer-search]').oninput = event => {
        const query = event.target.value.toLocaleLowerCase('tr-TR');
        list.querySelectorAll('[data-producer-row]').forEach(row => { row.hidden = !row.textContent.toLocaleLowerCase('tr-TR').includes(query); row.style.display = row.hidden ? 'none' : ''; });
      };
      form.querySelector('[data-select-all]').onclick = () => { list.querySelectorAll('[data-producer-row]').forEach(row => { if (!row.hidden) row.querySelector('input').checked = true; }); update(); };
      form.querySelector('[data-clear]').onclick = () => { list.querySelectorAll('input').forEach(input => { input.checked = false; }); update(); };
      const downloads = data.downloads || [];
      const renderDownloads = () => {
        const panel = form.querySelector('[data-downloads]');
        if (!panel) return;
        panel.hidden = !downloads.length;
        if (panel.hidden) return;
        panel.innerHTML = `<p class="text-xs text-slate-600">Paraşüt’e yüklediğiniz dosyaları seçin. İşaretlenen ürünler yalnızca tam aktarımda tekrar gönderilir.</p>
          <div class="overflow-auto" style="max-height: 5rem">${downloads.map((file,i) => `<label class="flex items-center gap-2"><input type="checkbox" value="${escapeHtml(file.token)}" ${i === 0 ? 'checked' : ''}>${new Date(file.time * 1000).toLocaleString('tr-TR')} · ${file.count} ürün · Firma #${escapeHtml(file.company)}</label>`).join('')}</div>
          <button type="button" class="toolbar-button" data-mark>İndirilen Ürünleri Eklendi Olarak İşaretle</button>`;
        const mark = panel.querySelector('[data-mark]');
        panel.onchange = () => mark.disabled = !panel.querySelector('input:checked');
        mark.onclick = async () => {
          if (downloading) return;
          const tokens = [...panel.querySelectorAll('input:checked')].map(input => input.value);
          const error = form.querySelector('[data-error]');
          error.textContent = '';
          downloading = true; update();
          panel.querySelectorAll('button,input').forEach(control => control.disabled = true);
          try {
            const response = await fetch('parasut_export.php?action=mark_added', {method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}, body:JSON.stringify({tokens})});
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || 'İşaretleme başarısız.');
            for (const token of tokens) downloads.splice(downloads.findIndex(file => file.token === token), 1);
            renderDownloads();
            toast(`${result.count} ürün eklendi olarak işaretlendi.`);
          } catch (failure) { error.textContent = failure.message; }
          finally {
            downloading = false; update();
            panel.querySelectorAll('button,input').forEach(control => control.disabled = false);
          }
        };
      };
      renderDownloads();
      if (syncMode && data.last) {
        const last = data.last, settings = last.settings;
        const panel = form.querySelector('[data-last-export]');
        panel.innerHTML = `<p>Son aktarım · ${new Date(last.updated * 1000).toLocaleString('tr-TR')} · ${last.done} / ${last.total} işlendi · ${last.skipped} atlandı</p>
          <div class="flex gap-2 mt-2"><button type="button" class="toolbar-button" data-resume>${last.done === last.total ? 'Sonuçları Gör' : 'Kaldığım Yerden Devam Et'}</button>
          <button type="button" class="toolbar-button" data-restart>Yeniden Başlat</button></div>`;
        panel.querySelector('[data-resume]').onclick = async event => {
          const resume = event.currentTarget;
          resume.disabled = true;
          try {
            openParasutSyncPreview(await parasutApi('resume', null, {plan_id:last.plan_id}));
            closeWindow(win);
          } catch (error) { form.querySelector('[data-error]').textContent = error.message; }
          finally { resume.disabled = false; }
        };
        panel.querySelector('[data-restart]').onclick = () => {
          const ids = new Set(settings.producer_ids.map(String));
          list.querySelectorAll('input').forEach(input => input.checked = ids.has(input.value));
          for (const key of ['vat','discount','unit']) form.elements[key].value = settings[key];
          form.elements.exclude_zero.checked = settings.exclude_zero;
          update();
          form.querySelector('[data-error]').textContent = list.querySelectorAll('input:checked').length === ids.size
            ? '' : 'Bazı üreticiler artık listede değil. Seçimi kontrol edin.';
          if (!button.disabled && !form.querySelector('[data-error]').textContent) form.requestSubmit();
        };
      }
      form.querySelector('[data-cancel]').onclick = () => closeWindow(win);
      form.onsubmit = async event => {
        event.preventDefault();
        if (downloading) return;
        downloading = true; update();
        const errorBox = form.querySelector('[data-error]'); errorBox.textContent = '';
        button.textContent = 'Hazırlanıyor…';
        try {
          const payload = {producer_ids: [...list.querySelectorAll('input:checked')].map(input => input.value), exclude_zero: form.elements.exclude_zero.checked, vat: Number(form.elements.vat.value), unit: form.elements.unit.value.trim()};
          payload.discount = form.elements.discount.valueAsNumber;
          if (syncMode) {
            payload.full = form.elements.full.checked;
            const plan = await parasutApi('preview', payload);
            openParasutSyncPreview(plan);
            if (plan.total) closeWindow(win);
            return;
          }
          const response = await fetch('parasut_export.php', {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf}, body: JSON.stringify(payload)});
          if (!response.ok) { const error = await response.json(); throw new Error(error.error || 'Dışa aktarım başarısız.'); }
          const url = URL.createObjectURL(await response.blob());
          const link = document.createElement('a'); link.href = url; link.download = 'parasut_hizmet_ve_urunler.xlsx';
          document.body.append(link); link.click(); link.remove(); setTimeout(() => URL.revokeObjectURL(url), 10000);
          const info = response.headers.get('X-Parasut-Download');
          if (info) {
            const file = JSON.parse(info);
            downloads.splice(0, downloads.length, file, ...downloads.filter(old => old.company === file.company).slice(0, 9));
            renderDownloads();
          }
          toast('Paraşüt Excel dosyası indirildi.');
        } catch (error) { errorBox.textContent = error.message; }
        finally { downloading = false; button.textContent = syncMode ? 'Aktarımı Önizle' : '⇩ Paraşüt Excel İndir'; update(); }
      };
      update();
    } catch (error) { win.body.innerHTML = `<div class="p-4 text-red-700" role="alert">${escapeHtml(error.message)}</div>`; }
  }

  async function openTable(table, label, filter = null, relationshipContext = null, restoredState = null, periodFilter = null) {
    periodFilter = periodFilter || restoredState?.periodFilter || null;
    const filterKey = filter ? `:${filter.column}:${filter.value}` : '';
    const periodKey = periodFilter ? `:${periodFilter.start}:${periodFilter.end}` : '';
    const relationshipTitle = relationshipContext?.title || '';
    const context = relationshipTitle ? `${relationshipTitle} (#${filter.value})` : `#${filter?.value}`;
    const windowTitle = filter ? `${label} — ${context}` : periodFilter ? `${label} — ${periodFilter.start} / ${periodFilter.end}` : label;
    const win = createWindow(`table:${table}${filterKey}${periodKey}`, windowTitle, 960, 620, {relationship: Boolean(filter || periodFilter)});
    if (win.loaded) return win;
    win.loaded = true;
    win.kind = 'table';
    win.state = {...{page: 1, perPage: 250, q: '', sort: 'ID', dir: 'desc'}, ...(restoredState || {}), table, label, filter, periodFilter, titleLookup: relationshipContext?.lookup || restoredState?.titleLookup || null};
    scheduleSaveOpenWindows();
    win.body.innerHTML = `<div class="flex h-full flex-col"><div class="flex shrink-0 items-center gap-2 border-b border-slate-300 bg-slate-200 p-2"><button class="toolbar-button" data-new>＋ Yeni</button><button class="toolbar-button" data-refresh>↻ Yenile</button><button class="toolbar-button" data-export>⇩ Excel</button><button class="toolbar-button" data-print>▧ Yazdır / PDF</button>${filter ? `<span class="rounded-full border border-blue-300 bg-blue-50 px-3 py-1 text-xs font-medium text-blue-800">${escapeHtml(filter.column)} = #${escapeHtml(filter.value)}</span>` : ''}${periodFilter ? `<span class="rounded-full border border-indigo-300 bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-800">${escapeHtml(periodFilter.start)} → ${escapeHtml(periodFilter.end)}</span>` : ''}<div class="ml-auto relative"><input class="form-input w-72 pr-9" data-search placeholder="Ara…"><span class="absolute right-3 top-2 text-slate-400">⌕</span></div></div><div class="min-h-0 flex-1 overflow-auto bg-white" data-grid></div><div class="flex h-11 shrink-0 items-center gap-3 border-t border-slate-300 bg-slate-100 px-3 text-sm"><span data-summary class="whitespace-nowrap text-slate-500"></span><label class="flex items-center gap-1 whitespace-nowrap text-xs text-slate-600">Satır <select data-per-page class="rounded border border-slate-300 bg-white px-2 py-1 text-xs"><option value="50">50</option><option value="100">100</option><option value="250" selected>250</option><option value="500">500</option><option value="1000">1000</option></select></label><span data-join-legend class="hidden text-xs text-blue-700">* İlişkili tablodan gösterilen değer</span><div class="ml-auto flex items-center gap-2"><button class="toolbar-button h-8" data-prev>←</button><span data-page></span><button class="toolbar-button h-8" data-next>→</button></div></div></div>`;
    const search = win.body.querySelector('[data-search]');
    let searchTimer;
    search.value = win.state.q;
    search.oninput = () => { clearTimeout(searchTimer); searchTimer = setTimeout(() => { win.state.q = search.value; win.state.page = 1; scheduleSaveOpenWindows(); loadGrid(win); }, 300); };
    win.body.querySelector('[data-refresh]').onclick = () => loadGrid(win);
    win.body.querySelector('[data-new]').onclick = () => openEditor(table, label, null, win);
    if (table === 'faturabaslik') {
      const button = document.createElement('button'); button.className = 'toolbar-button'; button.textContent = '⇧ PDF İçe Aktar';
      win.body.querySelector('[data-new]').after(button);
      button.onclick = () => importInvoicePdf(win, button);
    }
    initializeOutputButtons(win);
    win.body.querySelector('[data-per-page]').onchange = event => { win.state.perPage = Number(event.target.value); win.state.page = 1; scheduleSaveOpenWindows(); loadGrid(win); };
    win.body.querySelector('[data-prev]').onclick = () => { if (win.state.page > 1) { win.state.page--; scheduleSaveOpenWindows(); loadGrid(win); } };
    win.body.querySelector('[data-next]').onclick = () => { if (win.state.page < (win.state.pages || 1)) { win.state.page++; scheduleSaveOpenWindows(); loadGrid(win); } };
    await loadGrid(win);
    return win;
  }

  function invoiceReceiverCell(row) {
    const clean = name => String(name ?? '').trim().replace(/\s+/g, ' ');
    const cari = clean(row.__cari_name), receiver = clean(row.AliciAd);
    const primary = cari || receiver || '—';
    const different = cari && receiver && cari.localeCompare(receiver, 'tr', {sensitivity:'accent'}) !== 0;
    const suffix = different ? ` (${receiver})` : '';
    return `<td class="max-w-md truncate whitespace-nowrap border-r border-slate-100 px-3 py-2 text-xs" title="${escapeHtml(primary + suffix)}">${escapeHtml(primary)}${suffix ? `<span class="text-slate-500">${escapeHtml(suffix)}</span>` : ''}</td>`;
  }

  async function loadGrid(win) {
    const grid = win.body.querySelector('[data-grid]');
    grid.innerHTML = '<div class="p-8 text-center text-sm text-slate-500">Kayıtlar yükleniyor…</div>';
    try {
      const s = win.state;
      const data = await api(dataUrlForWindow(win,s.page,s.perPage));
      const balanceIndex = s.table === 'adresdefteri' ? data.columns.indexOf('Bakiye') : -1;
      if (balanceIndex >= 0 && !win.body.querySelector('[data-balance-filter]')) {
        grid.insertAdjacentHTML('beforebegin', `<div class="flex items-center gap-3 border-b border-slate-300 bg-slate-50 px-3 py-2 text-xs">
          <select data-balance-filter aria-label="Bakiye filtresi" class="rounded border border-slate-300 bg-white px-2 py-1">
            <option value="">Tüm cariler</option><option value="debit">Borçlu (+)</option>
            <option value="credit">Alacaklı (−)</option><option value="zero">Bakiyesi sıfır</option>
          </select>Ekstreyi açmak için bakiyeye tıklayın. (+) Cari borçlu, (−) cari alacaklı.</div>`);
        const filter = win.body.querySelector('[data-balance-filter]');
        filter.value = s.balance || '';
        filter.onchange = () => { s.balance = filter.value; s.page = 1; scheduleSaveOpenWindows(); loadGrid(win); };
      }
      s.pages = data.pages;
      s.perPage = data.per_page;
      const joinedColumns = new Set(data.joined_columns || []);
      const moneyColumns = moneyColumnSet(data);
      const openPrimaryRow = (row, rowId) => {
        const invoiceId = invoiceIdForTableRow(s.table, row);
        if (invoiceId > 0) openInvoice(invoiceId);
        else openEditor(s.table, s.label, Number(rowId), win);
      };
      const actionsForRow = row => {
        const invoiceId = invoiceIdForTableRow(s.table, row);
        const primary = {action: {label: invoiceId > 0 ? 'Faturayı Aç' : 'Kaydı Aç'}, primary: true};
        const relations = (data.row_actions || []).map((action, index) => ({action, index, value: row[`__raw_${action.value}`], title: row[`__title_${action.value}`]})).filter(item => item.value !== null && item.value !== '' && String(item.value) !== '0');
        if (s.table === 'ureticiler' && permissions.has('table:asp_urun')) {
          relations.push({action:{label:'Yayınevini ve Ürünlerini Sil'}, deletePublisher:true});
        }
        return [primary, ...relations];
      };
      const header = data.columns.map(column => `<th data-sort="${escapeHtml(column)}" title="${joinedColumns.has(column) ? 'İlişkili tablodan gösterilen değer' : ''}" class="sticky top-0 cursor-pointer whitespace-nowrap border-b border-r border-slate-300 bg-slate-200 px-3 py-2 ${moneyColumns.has(column) ? 'text-right' : 'text-left'} text-xs font-semibold text-slate-700 hover:bg-slate-300">${escapeHtml(column)}${joinedColumns.has(column) ? '<span class="ml-0.5 text-blue-700">*</span>' : ''}${data.sort === column ? (data.dir === 'asc' ? ' ↑' : ' ↓') : ''}</th>`).join('');
      const rows = data.rows.map((row, rowIndex) => {
        const availableActions = actionsForRow(row);
        const actionCell = `<td class="sticky left-0 z-10 w-4 border-r border-slate-200 bg-slate-50 px-2 py-1 text-xs"><button type="button" data-row-action-trigger="${rowIndex}" class="w-full select-none rounded border border-slate-300 bg-white px-2 py-1 text-center font-medium text-blue-700 hover:bg-blue-50 disabled:cursor-not-allowed disabled:text-slate-400" ${availableActions.length ? '' : 'disabled'}>+</button></td>`;
        return `<tr data-id="${escapeHtml(row.ID)}" class="cursor-pointer border-b border-slate-200 hover:bg-blue-50">${actionCell}${data.columns.map(column => { if (s.table === 'faturabaslik' && column === 'AliciAd') return invoiceReceiverCell(row); const rawValue = row[column]; const value = displayedCellValue(data, column, rawValue); const stateClass = joinedColumns.has(column) && value.startsWith('Silinmiş kayıt') ? ' font-medium italic text-red-700' : joinedColumns.has(column) && value === '—' ? ' text-slate-400' : ''; const moneyClass = moneyColumns.has(column) ? ' text-right tabular-nums' : ''; return `<td class="max-w-72 truncate whitespace-nowrap border-r border-slate-100 px-3 py-2 text-xs${stateClass}${moneyClass}" title="${escapeHtml(value)}">${escapeHtml(value)}${s.table === 'faturabaslik' && column === 'faturaNo' && row.__pdf_url ? ` <a href="${escapeHtml(row.__pdf_url)}" target="_blank" rel="noopener" data-invoice-pdf title="Orijinal PDF dosyasını aç" aria-label="Orijinal PDF dosyasını aç" class="ml-2 text-red-700">▤ PDF</a>` : ''}</td>`; }).join('')}</tr>`;
      }).join('');
      grid.innerHTML = `<table class="min-w-full border-collapse"><thead><tr><th class="sticky left-0 top-0 z-30 border-b border-r border-slate-300 bg-slate-200 px-2 py-2 text-left text-xs font-semibold"></th>${header}</tr></thead><tbody>${rows || `<tr><td colspan="${data.columns.length + 1}" class="p-10 text-center text-sm text-slate-500">Kayıt bulunamadı.</td></tr>`}</tbody></table>`;
      grid.querySelectorAll('[data-invoice-pdf]').forEach(link => { link.onclick = event => event.stopPropagation(); link.ondblclick = event => event.stopPropagation(); });
      grid.querySelectorAll('th[data-sort]').forEach(th => th.onclick = () => { const name = th.dataset.sort; s.dir = s.sort === name && s.dir === 'asc' ? 'desc' : 'asc'; s.sort = name; s.page = 1; scheduleSaveOpenWindows(); loadGrid(win); });
      grid.querySelectorAll('tr[data-id]').forEach((tableRow, rowIndex) => {
        const row = data.rows[rowIndex];
        if (s.table==='asp_urun' && data.covers?.[row.ID]) {
          const column = data.columns.indexOf('kitapadi');
          if (column>=0) tableRow.cells[column+1].insertAdjacentHTML('afterbegin',bookCover(data.covers[row.ID]));
        }
        const invoiceId = invoiceIdForTableRow(s.table, row);
        if (invoiceId > 0) tableRow.title = 'Çift tıklayın: faturayı aç';
        tableRow.ondblclick = () => openPrimaryRow(row, tableRow.dataset.id);
        if (balanceIndex >= 0) {
          const cell = tableRow.cells[balanceIndex + 1];
          const button = document.createElement('button');
          button.className = 'text-blue-700 underline';
          button.textContent = cell.textContent;
          button.title = 'Cari Hesap Ekstresi';
          button.ondblclick = event => event.stopPropagation();
          button.onclick = () => openReport('cari_statement', row.ID, button.title, {
            title: row.FirmaAd || [row.Ad,row.Soyad].join(' '), lookup:{table:'adresdefteri',label:'FirmaAd',id:row.ID}
          });
          cell.replaceChildren(button);
        }
      });
      grid.querySelectorAll('[data-row-action-trigger]').forEach(trigger => trigger.onclick = event => {
        event.preventDefault(); event.stopPropagation();
        const row = data.rows[Number(trigger.dataset.rowActionTrigger)];
        const items = actionsForRow(row);
        openRelationMenu(trigger, items, item => {
          if (item.deletePublisher) return requestPublisherDelete(row.ID);
          if (item.primary) {
            openPrimaryRow(row, row.ID);
            return;
          }
          const context = {title: item.title, lookup: item.action.title_lookup ? {...item.action.title_lookup, id: item.value} : null};
          if (item.action.report) openReport(item.action.report, item.value, item.action.label, context);
          else if (item.action.target === 'faturabaslik' && item.action.filter === 'ID') openInvoice(item.value);
          else openTable(item.action.target, item.action.label, {column: item.action.filter, value: item.value}, context);
        });
      });
      grid.addEventListener('scroll', closeRelationMenu, {passive: true});
      const firstVisible = data.total === 0 ? 0 : ((data.page - 1) * data.per_page) + 1;
      const lastVisible = data.total === 0 ? 0 : firstVisible + data.rows.length - 1;
      win.body.querySelector('[data-summary]').textContent = `${firstVisible.toLocaleString('tr-TR')}–${lastVisible.toLocaleString('tr-TR')} / ${data.total.toLocaleString('tr-TR')} kayıt`;
      win.body.querySelector('[data-per-page]').value = String(data.per_page);
      win.body.querySelector('[data-join-legend]').classList.toggle('hidden', joinedColumns.size === 0);
      win.body.querySelector('[data-page]').textContent = `${data.page} / ${data.pages}`;
      win.body.querySelector('[data-prev]').disabled = data.page <= 1;
      win.body.querySelector('[data-next]').disabled = data.page >= data.pages;
    } catch (error) { grid.innerHTML = `<div class="p-8 text-center text-sm text-red-700">${escapeHtml(error.message)}</div>`; }
  }

  function invoiceIdForTableRow(table, row) {
    const fields = {
      faturabaslik: 'ID',
      faturadetay: '__raw_faturaID',
      kasa: '__raw_FaturaID',
      banka_kasa: '__raw_faturaID',
    };
    const field = fields[table];
    return field ? Number(row?.[field] || 0) : 0;
  }

  function invoiceProductButton(productId) {
    const id = Number(productId);
    return `<button type="button" data-open-invoice-product="${id > 0 ? id : ''}" class="mr-2 inline-flex h-6 w-6 shrink-0 items-center justify-center rounded border border-slate-300 bg-white font-semibold text-blue-700 hover:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-40" title="${id > 0 ? 'Ürün kartını aç' : 'Bu satır bir ürüne bağlı değil'}" aria-label="Ürün kartını aç" ${id > 0 ? '' : 'disabled'}>+</button>`;
  }

  function bindInvoiceProductButtons(container) {
    container.querySelectorAll('[data-open-invoice-product]').forEach(button => button.onclick = event => {
      event.stopPropagation();
      const id = Number(button.dataset.openInvoiceProduct);
      if (id > 0) openEditor('asp_urun', 'Ürünler / Kitaplar', id, null);
    });
  }

  function invoiceDraftTotals(lines) {
    const round = value => Math.round((value + Number.EPSILON) * 100) / 100;
    return lines.reduce((totals, line) => {
      const gross = round(line.miktar * round(line.urunEder));
      const discount = round(gross * line.urunIndirim / 100);
      const tax = round((gross - discount) * line.urunKDV / 100);
      totals.OnToplam += gross; totals.Indirim += discount; totals.KDV += tax;
      totals.Toplam += gross - discount + tax;
      return totals;
    }, {OnToplam:0, Indirim:0, KDV:0, Toplam:0});
  }

  async function importInvoicePdf(parentWin, button) {
    const picker = document.createElement('input'); picker.type = 'file'; picker.accept = '.pdf,application/pdf';
    picker.onchange = async () => {
      const file = picker.files[0]; if (!file) return;
      button.disabled = true;
      const loading = document.createElement('dialog');
      loading.className = 'invoice-import-loading';
      loading.setAttribute('aria-label', 'PDF içe aktarılıyor');
      loading.innerHTML = '<div class="invoice-import-loading-card" role="status" aria-live="polite" aria-busy="true"><span class="invoice-import-spinner" aria-hidden="true"></span><strong>PDF yükleniyor ve işleniyor…</strong><span>Lütfen bekleyin.</span></div>';
      loading.addEventListener('cancel', event => event.preventDefault());
      document.body.append(loading);
      loading.showModal();
      let importError = null;
      try {
        const body = new FormData(); body.append('pdf', file);
        const response = await fetch('api.php?action=invoice_pdf_import', {method:'POST', headers:{'X-CSRF-Token':csrf, Accept:'application/json'}, body});
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'PDF içe aktarılamadı.');
        await openNewInvoice(parentWin, data);
      } catch (error) { importError = error; }
      finally { loading.close(); loading.remove(); button.disabled = false; }
      if (importError) toast(importError.message, 'error');
    };
    picker.click();
  }

  function shouldOfferInvoiceCariCreation(match) {
    return !match || (match.method !== 'vergi_no' && Number(match.score) < 90);
  }

  function invoiceWindowLayout(win) {
    return {geometry:windowGeometry(win), maximized:win.maximized, restoreRect:win.restoreRect};
  }

  async function openNewInvoice(parentWin, imported = null, editId = null) {
    const viewer = editId && windows.get(`invoice:${editId}`);
    const win = createWindow(editId ? `invoice-edit:${editId}` : `invoice-new:${Date.now()}`, editId ? `Faturayı Düzenle #${editId}` : 'Yeni Fatura', 1180, 760);
    if (win.loaded) return win;
    win.loaded = true;
    if (viewer) {
      applyStoredWindowLayout(win, invoiceWindowLayout(viewer));
      closeWindow(viewer);
    }
    const returnToInvoice = (id, state = null) => {
      const layout = invoiceWindowLayout(win);
      closeWindow(win);
      if (!win.el.isConnected) return openInvoice(id, state, layout);
    };
    const removed = [];
    const now = new Date();
    const date = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0,16);
    try {
      const [metadata, existing] = await Promise.all([api('?action=metadata&table=faturabaslik'),
        editId ? api(`?action=invoice_edit&id=${editId}`) : null]);
      const initial = existing || imported;
      const lines = initial ? initial.lines.map(line => ({...line})) : [];
      const field = name => metadata.fields.find(item => item.name === name);
      const customerField = inputForField(field('MusteriID'), '', 'faturabaslik');
      const typeField = inputForField(field('FaturaTuru'), 1, 'faturabaslik');
      const currency = metadata.currency || 'TL';
      win.body.innerHTML = `<form class="flex h-full flex-col" data-invoice-create>
        <div class="flex shrink-0 items-center gap-2 border-b border-slate-300 bg-slate-200 p-2"><button type="submit" class="toolbar-button bg-blue-600 text-white">✓ Faturayı Kaydet</button><button type="button" class="toolbar-button" data-cancel>İptal</button><button type="button" class="toolbar-button" data-import-pdf>⇧ PDF İçe Aktar</button></div>
        <div class="invoice-entry-head border-b border-slate-300 bg-white">
          <div class="invoice-entry-fields">
          <label>Fatura No<input name="faturaNo" class="form-input" maxlength="45"></label>
          <label>Tarih<input name="FaturaTarih" type="datetime-local" step="1" class="form-input" required value="${date}"></label>
          <label>Vade<input name="FaturaVade" type="datetime-local" step="1" class="form-input" required value="${date}"></label>
          <div>Cari / Alıcı${customerField}</div>
          <label>Tür${typeField}</label>
          <label>Ödeme<select name="odemeYapildi" class="form-input"><option value="0">Ödenmedi</option><option value="1">Ödendi</option></select></label>
          </div>
          <div class="invoice-entry-info">
            <strong data-customer-name></strong>
            <span>Vergi No: <span data-customer-tax-number>—</span></span>
            <span>Vergi Dairesi: <span data-customer-tax-office>—</span></span>
            <span>Teslimat adresi: <span data-address>—</span></span>
          </div>
          <details ${initial?.header.FaturaNotlar ? 'open' : ''}>
            <summary class="cursor-pointer font-semibold text-blue-700">Notlar</summary>
            <textarea name="FaturaNotlar" aria-label="Notlar" rows="2" class="form-input" ${imported ? '' : 'maxlength="255"'}></textarea>
          </details>
        </div>
        <div class="min-h-0 flex-1 overflow-auto bg-white"><table class="invoice-line-table min-w-full border-collapse"><thead><tr class="bg-slate-200 text-left text-xs">${['No','ISBN','Ürün / Kitap','Miktar','Birim Fiyat','İndirim %','KDV %','Satır Toplamı',''].map(label => `<th class="p-2 border-b border-r border-slate-300">${label}</th>`).join('')}</tr></thead><tbody data-lines></tbody></table>
          <div class="relative p-2"><input class="form-input" data-product-search placeholder="ISBN veya ürün adı ile yeni satır ekle…" autocomplete="off" role="combobox" aria-label="ISBN veya ürün adı" aria-expanded="false"><div data-product-results role="listbox" class="hidden border border-slate-300 bg-white shadow-lg"></div></div>
        </div>
        <div class="invoice-entry-footer border-t border-slate-300 bg-slate-100 text-xs text-slate-600 tabular-nums">
          <span data-line-count></span>
          <span>Ara toplam / İndirim / KDV <strong data-subtotals></strong></span>
          <span class="rounded bg-emerald-50 px-3 py-1 text-emerald-800">Genel Toplam <strong class="text-lg" data-total></strong></span>
        </div>
      </form>`;
      const form = win.body.querySelector('form');
      if (existing) {
        form.querySelector('[data-import-pdf]').remove();
        form.querySelector('[type=submit]').textContent = '✓ Değişiklikleri Kaydet';
        for (const key of ['faturaNo','FaturaTarih','FaturaVade','MusteriID','FaturaTuru','odemeYapildi','FaturaNotlar']) {
          const input = form.elements.namedItem(key);
          const raw = existing.header[key] ?? (key === 'odemeYapildi' ? 0 : '');
          input.value = input.type === 'datetime-local' ? String(raw).replace(' ','T') : raw;
        }
        const notes = form.elements.FaturaNotlar;
        if (notes.value.startsWith('Parasut e-')) notes.readOnly = true;
        const notice = document.createElement('span');
        notice.className = 'text-xs text-slate-600';
        notice.textContent = 'Yalnızca yerel kayıt güncellenir.';
        form.firstElementChild.append(notice);
      } else form.querySelector('[data-import-pdf]').onclick = event => importInvoicePdf(parentWin, event.currentTarget);
      if (imported) {
        for (const [key, value] of Object.entries(imported.header)) { const input = form.elements.namedItem(key); if (input) input.value = value ?? ''; }
        win.dirty = true;
        const match = imported.receiver_match;
        const method = {vergi_no:'Vergi numarası', name_exact:'Tam ad', name_fuzzy:'En yakın ad'};
        const banner = document.createElement('div'); banner.className = 'shrink-0 border-b border-blue-200 bg-blue-50 p-3 text-sm';
        banner.textContent = `PDF: ${imported.header.faturaNo} · Alıcı: ${imported.header.AliciAd} · Vergi No: ${imported.header.AliciVergiNo} · ${match ? `${method[match.method]} eşleşmesi: ${match.name} (%${match.score})` : 'Cari bulunamadı; cari seçin.'} · ${lines.filter(line => line.urunID).length}/${lines.length} ürün eşleşti. ${(imported.warnings || []).join(' ')}`;
        if (shouldOfferInvoiceCariCreation(match)) {
          const createCari = document.createElement('button');
          createCari.type = 'button'; createCari.className = 'toolbar-button ml-2';
          createCari.textContent = '＋ Yeni Cari Oluştur'; createCari.dataset.createInvoiceCari = '';
          createCari.disabled = !permissions.has('table:adresdefteri');
          if (createCari.disabled) createCari.title = 'Cari oluşturmak için Cari Kartlar yetkisi gereklidir.';
          createCari.onclick = () => openEditor('adresdefteri', 'Cari Kartlar', null, null, {
            key: `invoice-cari:${win.key}`,
            initialRecord: {FirmaAd: imported.header.AliciAd || '', VergiNo: imported.header.AliciVergiNo || '', VergiD: imported.header.AliciVergiD || '', Adres: imported.header.AliciAdres || '', Kisisel: 0},
            onSaved: data => {
              if (!win.el.isConnected) return;
              const relation = form.querySelector('[name="MusteriID"]').closest('[data-relation]');
              const name = data.record.FirmaAd || imported.header.AliciAd;
              relation.dispatchEvent(new CustomEvent('lookup-select', {detail: {ID:data.id, label:name}}));
              win.dirty = true;
              createCari.disabled = true; createCari.textContent = '✓ Yeni cari faturaya bağlandı';
              const status = document.createElement('span'); status.className = 'ml-2 font-semibold';
              status.textContent = `Seçilen cari: #${data.id} — ${name}`; banner.append(status);
            }
          });
          banner.append(createCari);
        }
        form.firstElementChild.after(banner);
      }
      const invoiceNumber = form.elements.namedItem('faturaNo');
      const numberWarning = document.createElement('span');
      numberWarning.className = 'block mt-1 text-xs text-red-700'; numberWarning.setAttribute('role', 'status');
      numberWarning.dataset.invoiceNumberWarning = ''; invoiceNumber.after(numberWarning);
      let numberCheckVersion = 0, numberCheckTimer;
      const showNumberWarning = message => { numberWarning.textContent = message; invoiceNumber.setCustomValidity(message); };
      const duplicateMessage = 'Bu fatura numarası zaten kayıtlı. İçe aktarmak için farklı, kullanılmamış bir numara girin; aynı numarayla zorla içe aktarılamaz.';
      const checkInvoiceNumber = async () => {
        if (!imported) return true;
        const number = invoiceNumber.value.trim(), version = ++numberCheckVersion;
        if (!number) { showNumberWarning('Fatura numarası girin.'); return false; }
        if (imported.duplicate_invoice_id && number === imported.header.faturaNo.trim()) { showNumberWarning(duplicateMessage); return false; }
        try {
          const result = await api(`?action=invoice_number_check&number=${encodeURIComponent(number)}`);
          if (version !== numberCheckVersion || number !== invoiceNumber.value.trim()) return false;
          showNumberWarning(result.duplicate_invoice_id ? duplicateMessage : '');
          return !result.duplicate_invoice_id;
        } catch (error) {
          if (version === numberCheckVersion) { numberWarning.textContent = 'Fatura numarası kontrol edilemedi. Tekrar deneyin.'; invoiceNumber.setCustomValidity(''); }
          return false;
        }
      };
      if (imported) {
        invoiceNumber.required = true;
        if (imported.duplicate_invoice_id) showNumberWarning(duplicateMessage);
        invoiceNumber.addEventListener('input', () => {
          numberCheckVersion++; clearTimeout(numberCheckTimer); invoiceNumber.setCustomValidity('');
          numberWarning.textContent = 'Fatura numarası kontrol ediliyor…';
          numberCheckTimer = setTimeout(checkInvoiceNumber, 300);
        });
      }
      await initializeRelations(form);
      form.querySelector('[data-cancel]').onclick = () => editId ? returnToInvoice(editId, viewer?.state) : closeWindow(win);
      form.addEventListener('input', () => { win.dirty = true; });
      const customer = form.querySelector('[name="MusteriID"]');
      const clearCustomer = () => {
        form.querySelector('[data-customer-name]').textContent = '';
        form.querySelector('[data-address]').textContent = '—';
        form.querySelector('[data-customer-tax-number]').textContent = '—';
        form.querySelector('[data-customer-tax-office]').textContent = '—';
      };
      if (initial) {
        form.querySelector('[data-customer-name]').textContent = initial.header.AliciAd;
        form.querySelector('[data-address]').textContent = initial.header.AliciAdres || '—';
        form.querySelector('[data-customer-tax-number]').textContent = initial.header.AliciVergiNo || '—';
        form.querySelector('[data-customer-tax-office]').textContent = initial.header.AliciVergiD || '—';
      }
      customer.addEventListener('change', async () => {
        const id = customer.value;
        clearCustomer();
        if (!Number(id)) return;
        try {
          const data = await api(`?action=invoice_customer&id=${encodeURIComponent(id)}`);
          if (id !== customer.value || !data.record) return;
          form.querySelector('[data-customer-name]').textContent = data.record.AliciAd;
          form.querySelector('[data-customer-tax-number]').textContent = data.record.AliciVergiNo || '—';
          form.querySelector('[data-customer-tax-office]').textContent = data.record.AliciVergiD || '—';
          form.querySelector('[data-address]').textContent = [data.record.AliciAdres, data.record.AliciIlce, data.record.AliciSehir].filter(Boolean).join(' / ');
        } catch (error) { toast(error.message, 'error'); }
      });
      const updateTotals = () => {
        const unchanged = existing && lines.length === existing.lines.length && lines.every((line,i) =>
          ['ID','miktar','urunEder','urunIndirim','urunKDV'].every(key => Number(line[key]) === Number(existing.lines[i][key])));
        const totals = unchanged ? existing.header : invoiceDraftTotals(lines);
        form.querySelector('[data-subtotals]').textContent = ['OnToplam','Indirim','KDV'].map(key => invoiceMoney(totals[key], currency)).join(' / ');
        form.querySelector('[data-total]').textContent = invoiceMoney(totals.Toplam, currency);
        form.querySelector('[data-line-count]').textContent = `${lines.length} fatura satırı`;
        form.querySelectorAll('[data-line-total]').forEach((cell, index) => { cell.textContent = invoiceMoney(invoiceDraftTotals([lines[index]]).Toplam, currency); });
      };
      const renderLines = () => {
        const body = form.querySelector('[data-lines]');
        body.innerHTML = lines.map((line, index) => `<tr data-line="${index}" class="border-b border-slate-200 hover:bg-blue-50"><td class="p-2 text-xs text-right tabular-nums">${index + 1}</td><td class="p-2 text-xs whitespace-nowrap">${invoiceProductButton(line.urunID)}${escapeHtml(line.urunBarKod)}</td><td class="p-2"><input aria-label="Ürün adı" data-line-field="urunAD" class="form-input" value="${escapeHtml(line.urunAD)}" required maxlength="255"></td>${['miktar','urunEder','urunIndirim','urunKDV'].map(key => `<td class="p-1"><input aria-label="${key}" data-line-field="${key}" type="number" class="form-input text-right" style="min-width:75px" required min="${key === 'miktar' ? 1 : 0}" ${['urunIndirim','urunKDV'].includes(key) ? 'max="100"' : ''} step="${key === 'urunEder' ? '0.01' : '1'}" value="${line[key]}"></td>`).join('')}<td data-line-total class="p-2 text-right whitespace-nowrap"></td><td><button type="button" data-remove class="toolbar-button" aria-label="Satırı kaldır">×</button></td></tr>`).join('');
        body.querySelectorAll('[data-line]').forEach(row => {
          const index = Number(row.dataset.line);
          row.querySelectorAll('[data-line-field]').forEach(input => input.oninput = () => { lines[index][input.dataset.lineField] = input.dataset.lineField === 'urunAD' ? input.value : Number(input.value); updateTotals(); });
          row.querySelector('[data-remove]').onclick = () => {
            if (existing && lines[index].ID) removed.push(lines[index].ID);
            lines.splice(index, 1); win.dirty = true; renderLines();
          };

        });
        bindInvoiceProductButtons(body);
        updateTotals();
      };
      const search = form.querySelector('[data-product-search]');
      const results = form.querySelector('[data-product-results]');
      let timer, version = 0, pending = null, options = [], active = 0, adding = false;
      const hideResults = () => { results.classList.add('hidden'); search.setAttribute('aria-expanded', 'false'); };
      const addLine = product => {
        if (!search.value.trim()) return;
        lines.push({urunID:product ? Number(product.ID) : null, urunBarKod:product?.isbn || '', urunAD:product?.kitapadi || search.value.trim(), miktar:1, urunEder:Number(product?.eder || 0), urunIndirim:50, urunKDV:0});
        win.dirty = true; version++; clearTimeout(timer); pending = null; options = []; search.value = ''; hideResults(); renderLines(); search.focus();
      };
      const lookup = async () => {
        const query = search.value.trim(), requestVersion = ++version;
        options = []; hideResults();
        if (!query) return [];
        results.textContent = 'Aranıyor…'; results.classList.remove('hidden');
        const data = await api(`?action=invoice_products&q=${encodeURIComponent(query)}`);
        if (version !== requestVersion || search.value.trim() !== query) return null;
        options = data.options; active = 0;
        results.innerHTML = options.length ? options.map((product, index) => `<button type="button" role="option" aria-selected="${index === 0}" data-result="${index}" class="block w-full p-2 text-left text-sm hover:bg-blue-50">${escapeHtml(product.isbn || '—')} — ${escapeHtml(product.kitapadi)} · ${escapeHtml(invoiceMoney(product.eder, currency))}</button>`).join('') : '<div class="p-3 text-sm text-slate-500">Sonuç yok. Enter ile bağımsız satır ekleyin.</div>';
        results.classList.remove('hidden'); search.setAttribute('aria-expanded', 'true');
        results.querySelectorAll('[data-result]').forEach(button => button.onclick = () => addLine(options[Number(button.dataset.result)]));
        return options;
      };
      search.oninput = () => {
        version++; options = []; pending = null; hideResults(); clearTimeout(timer);
        timer = setTimeout(() => { pending = lookup(); pending.catch(error => { hideResults(); toast(error.message, 'error'); }); }, 200);
      };
      search.onkeydown = async event => {
        if (event.key === 'Escape') { hideResults(); return; }
        if (['ArrowDown','ArrowUp'].includes(event.key) && options.length) {
          event.preventDefault(); active = (active + (event.key === 'ArrowDown' ? 1 : -1) + options.length) % options.length;
          results.querySelectorAll('[data-result]').forEach((button, index) => { button.setAttribute('aria-selected', String(index === active)); button.classList.toggle('bg-blue-50', index === active); });
          return;
        }
        if (event.key !== 'Enter') return;
        event.preventDefault();
        if (adding || !search.value.trim()) return;
        adding = true; clearTimeout(timer);
        const query = search.value.trim();
        try {
          if (!pending) pending = lookup();
          const matches = await pending;
          if (matches && search.value.trim() === query) addLine(matches[active] || null);
        } catch (error) { toast(error.message, 'error'); }
        finally { adding = false; }
      };
      form.onsubmit = async event => {
        event.preventDefault();
        if (!Number(customer.value)) { toast('Cari seçin.', 'error'); return; }
        if (!lines.length) { toast('En az bir fatura satırı ekleyin.', 'error'); return; }
        if (search.value.trim()) { toast('Arama alanındaki ürünü Enter ile ekleyin veya aramayı temizleyin.', 'error'); search.focus(); return; }
        const button = form.querySelector('[type="submit"]'); button.disabled = true;
        try {
          clearTimeout(numberCheckTimer);
          if (!await checkInvoiceNumber()) { button.disabled = false; invoiceNumber.focus(); invoiceNumber.reportValidity(); return; }
          const payload = {header:Object.fromEntries(new FormData(form)), lines, pdf_token:imported?.pdf_token || ''};
          if (existing) Object.assign(payload, {id:editId, version:existing.version, removed});
          form.inert = true;
          const data = await api(existing ? '?action=invoice_update' : '?action=invoice_create', {method:'POST', body:JSON.stringify(payload)});
          win.dirty = false;
          for (const view of windows.values()) {
            if (view.kind === 'table' && ['faturabaslik','asp_urun','adresdefteri'].includes(view.state.table)) loadGrid(view);
            if (view.kind === 'report') loadReport(view);
          }
          if (existing) toast(`Fatura #${editId} güncellendi.`);
          if (win.el.isConnected) await returnToInvoice(data.id);
        } catch (error) { toast(error.message, 'error'); button.disabled = false; form.inert = false; }
      };
      renderLines();
    } catch (error) {
      if (editId && win.el.isConnected) {
        toast(error.message, 'error');
        return returnToInvoice(editId, viewer?.state);
      }
      win.body.innerHTML = `<div class="p-8 text-red-700">${escapeHtml(error.message)}</div>`;
    }
    return win;
  }


  const invoiceMoney = (value, currency) => formatMoney(value ?? 0, currency);

  async function openInvoice(id, restoredState = null, layout = null) {
    id = Number(id);
    if (!Number.isInteger(id) || id < 1) return;
    const editor = windows.get(`invoice-edit:${id}`);
    if (editor) { restoreWindow(editor); return editor; }
    const win = createWindow(`invoice:${id}`, `Fatura #${id}`, 1180, 760);
    if (layout) applyStoredWindowLayout(win, layout);
    if (win.loaded) return win;
    win.loaded = true;
    win.kind = 'invoice';
    win.state = {...{page: 1, perPage: 250, q: '', sort: 'ID', dir: 'asc'}, ...(restoredState || {}), id};
    scheduleSaveOpenWindows();
    win.body.innerHTML = `<div class="flex h-full flex-col"><div class="flex shrink-0 items-center gap-2 border-b border-slate-300 bg-slate-200 p-2"><button class="toolbar-button" data-edit-invoice>✎ Faturayı Düzenle</button><button class="toolbar-button bg-red-600 text-white hover:bg-red-700" data-delete-invoice>⌫ Sil</button><button class="toolbar-button" data-refresh>↻ Yenile</button><button class="toolbar-button" data-export>⇩ Excel</button><button class="toolbar-button" data-print>▧ Yazdır / PDF</button><div class="ml-auto relative"><input class="form-input w-72 pr-9" data-search placeholder="Fatura satırlarında ara…"><span class="absolute right-3 top-2 text-slate-400">⌕</span></div></div><div class="shrink-0 border-b border-slate-300 bg-white p-3" data-invoice-header><div class="text-sm text-slate-500">Fatura başlığı yükleniyor…</div></div><div class="min-h-0 flex-1 overflow-auto bg-white" data-grid></div><div class="flex h-11 shrink-0 items-center gap-3 border-t border-slate-300 bg-slate-100 px-3 text-sm"><span data-summary class="whitespace-nowrap text-slate-500"></span><label class="flex items-center gap-1 whitespace-nowrap text-xs text-slate-600">Satır <select data-per-page class="rounded border border-slate-300 bg-white px-2 py-1 text-xs"><option value="50">50</option><option value="100">100</option><option value="250" selected>250</option><option value="500">500</option><option value="1000">1000</option></select></label><div class="ml-auto flex items-center gap-2"><button class="toolbar-button h-8" data-prev>←</button><span data-page></span><button class="toolbar-button h-8" data-next>→</button></div></div></div>`;
    const search = win.body.querySelector('[data-search]');
    search.value = win.state.q;
    let searchTimer;
    search.oninput = () => { clearTimeout(searchTimer); searchTimer = setTimeout(() => { win.state.q = search.value; win.state.page = 1; scheduleSaveOpenWindows(); loadInvoice(win); }, 300); };
    win.body.querySelector('[data-refresh]').onclick = () => loadInvoice(win);
    win.body.querySelector('[data-edit-invoice]').onclick = () => {
      clearTimeout(searchTimer);
      openNewInvoice(win, null, id);
    };
    win.body.querySelector('[data-delete-invoice]').onclick = () => requestCascadeDelete('faturabaslik', id, win);
    initializeOutputButtons(win);
    win.body.querySelector('[data-per-page]').onchange = event => { win.state.perPage = Number(event.target.value); win.state.page = 1; scheduleSaveOpenWindows(); loadInvoice(win); };
    win.body.querySelector('[data-prev]').onclick = () => { if (win.state.page > 1) { win.state.page--; scheduleSaveOpenWindows(); loadInvoice(win); } };
    win.body.querySelector('[data-next]').onclick = () => { if (win.state.page < (win.state.pages || 1)) { win.state.page++; scheduleSaveOpenWindows(); loadInvoice(win); } };
    await loadInvoice(win);
    return win;
  }

  async function loadInvoice(win) {
    const grid = win.body.querySelector('[data-grid]');
    grid.innerHTML = '<div class="p-8 text-center text-sm text-slate-500">Fatura satırları yükleniyor…</div>';
    try {
      const s = win.state;
      const data = await api(dataUrlForWindow(win, s.page, s.perPage));
      s.pages = data.pages;
      s.perPage = data.per_page;
      updateWindowTitle(win, data.title);
      const h = data.header;
      win.body.querySelector('[data-original-pdf]')?.remove();
      if (data.pdf_url) {
        const link = document.createElement('a'); link.dataset.originalPdf = ''; link.className = 'toolbar-button'; link.textContent = '▤ Orijinal PDF';
        link.href = data.pdf_url; link.target = '_blank'; link.rel = 'noopener';
        win.body.querySelector('[data-edit-invoice]').after(link);
      }
      const address = [h.AliciAdres, h.AliciIlce, h.AliciSehir].filter(Boolean).join(' / ') || '—';
      win.body.querySelector('[data-invoice-header]').innerHTML = `<div class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm md:grid-cols-4"><div><span class="block text-xs text-slate-500">Fatura No / ID</span><strong>${escapeHtml(h.faturaNo || '—')} <span class="font-normal text-slate-400">#${escapeHtml(h.ID)}</span></strong></div><div><span class="block text-xs text-slate-500">Tarih / Vade</span><strong>${escapeHtml(h.FaturaTarih || '—')}</strong><span class="ml-2 text-xs text-slate-500">${escapeHtml(h.FaturaVade || '')}</span></div><div><span class="block text-xs text-slate-500">Cari / Alıcı</span><strong>${escapeHtml(h.Musteri || '—')}</strong><span class="ml-2 text-xs text-slate-500">${escapeHtml(h.AliciTelefon || '')}</span><div class="mt-2 text-xs"><span class="text-slate-500">Vergi No: </span><span>${escapeHtml(h.AliciVergiNo || '—')}</span></div><div class="text-xs"><span class="text-slate-500">Vergi Dairesi: </span><span>${escapeHtml(h.AliciVergiD || '—')}</span></div></div><div><span class="block text-xs text-slate-500">Tür / Ödeme</span><strong>${escapeHtml(h.FaturaTuruAdi || '—')}</strong><span class="ml-2 text-xs text-slate-500">${Number(h.odemeYapildi) ? 'Ödendi' : 'Ödenmedi'}</span></div><div class="md:col-span-2"><span class="block text-xs text-slate-500">Teslimat adresi</span><span>${escapeHtml(address)}</span></div><div class="text-right tabular-nums"><span class="block text-xs text-slate-500">Ara toplam / İndirim / KDV</span><span>${invoiceMoney(h.OnToplam, data.currency)} / ${invoiceMoney(h.Indirim, data.currency)} / ${invoiceMoney(h.KDV, data.currency)}</span></div><div class="rounded bg-emerald-50 px-3 py-1 text-right tabular-nums text-emerald-800"><span class="block text-xs">Genel Toplam</span><strong class="text-lg">${invoiceMoney(h.Toplam, data.currency)}</strong></div>${h.FaturaNotlar ? `<div class="md:col-span-4"><span class="block text-xs text-slate-500">${h.FaturaNotlar.startsWith('Parasut e-Arsiv ') ? 'Açıklama' : 'Notlar'}</span><span class="whitespace-pre-line break-words">${escapeHtml(h.FaturaNotlar)}</span></div>` : ''}</div>`;
      const moneyColumns = moneyColumnSet(data);
      const header = data.columns.map(column => `<th data-sort="${escapeHtml(column)}" class="sticky top-0 cursor-pointer whitespace-nowrap border-b border-r border-slate-300 bg-slate-200 px-3 py-2 ${moneyColumns.has(column) ? 'text-right' : 'text-left'} text-xs font-semibold text-slate-700 hover:bg-slate-300">${escapeHtml(column)}${data.sort === column ? (data.dir === 'asc' ? ' ↑' : ' ↓') : ''}</th>`).join('');
      const rows = data.rows.map((row, index) => `<tr data-id="${escapeHtml(row.ID)}" class="border-b border-slate-200 hover:bg-blue-50"><td class="border-r border-slate-100 px-3 py-2 text-xs text-right tabular-nums">${(data.page - 1) * data.per_page + index + 1}</td>${data.columns.map(column => { const value=moneyColumns.has(column)?formatMoney(row[column],data.currency):String(row[column]??''); return `<td class="max-w-80 truncate whitespace-nowrap border-r border-slate-100 px-3 py-2 text-xs${moneyColumns.has(column)?' text-right tabular-nums':''}" title="${escapeHtml(value)}">${column === 'ISBN' ? invoiceProductButton(row.__urunID) : ''}${escapeHtml(value)}</td>`; }).join('')}</tr>`).join('');
      grid.innerHTML = `<table class="invoice-line-table min-w-full border-collapse"><thead><tr><th class="border-b border-r border-slate-300 px-3 py-2 text-xs text-right font-semibold text-slate-700">No</th>${header}</tr></thead><tbody>${rows || `<tr><td colspan="${data.columns.length + 1}" class="p-10 text-center text-sm text-slate-500">Fatura satırı bulunamadı.</td></tr>`}</tbody></table>`;
      grid.querySelectorAll('th[data-sort]').forEach(th => th.onclick = () => { const name = th.dataset.sort; s.dir = s.sort === name && s.dir === 'asc' ? 'desc' : 'asc'; s.sort = name; s.page = 1; scheduleSaveOpenWindows(); loadInvoice(win); });
      bindInvoiceProductButtons(grid);
      const titleColumn = data.columns.indexOf('urunAD');
      if (titleColumn>=0 && data.covers) grid.querySelectorAll('tr[data-id]').forEach((tr,i)=>{
        const cover=data.covers[data.rows[i].__urunID];
        if (cover) tr.cells[titleColumn+1].insertAdjacentHTML('afterbegin',bookCover(cover));
      });
      const firstVisible = data.total === 0 ? 0 : ((data.page - 1) * data.per_page) + 1;
      const lastVisible = data.total === 0 ? 0 : firstVisible + data.rows.length - 1;
      win.body.querySelector('[data-summary]').textContent = `${firstVisible.toLocaleString('tr-TR')}–${lastVisible.toLocaleString('tr-TR')} / ${data.total.toLocaleString('tr-TR')} fatura satırı`;
      win.body.querySelector('[data-page]').textContent = `${data.page} / ${data.pages}`;
      win.body.querySelector('[data-per-page]').value = String(data.per_page);
      win.body.querySelector('[data-prev]').disabled = data.page <= 1;
      win.body.querySelector('[data-next]').disabled = data.page >= data.pages;
    } catch (error) {
      grid.innerHTML = `<div class="p-8 text-center text-sm text-red-700">${escapeHtml(error.message)}</div>`;
    }
  }

  function refreshPaymentWindows(parent = null) {
    for (const win of windows.values()) {
      if (win === parent || !win.loaded) continue;
      if (win.kind === 'report' && ['product_sales','author_sales','cari_statement'].includes(win.state.report)) loadReport(win);
      if (win.kind === 'table' && ['kasa','adresdefteri'].includes(win.state.table)) loadGrid(win);
    }
  }

  function openAuthorPayment(book, currency) {
    const dialog = document.createElement('dialog');
    dialog.className = 'author-payment-dialog';
    dialog.setAttribute('aria-labelledby', 'payment-title');
    const today = new Intl.DateTimeFormat('sv-SE', {timeZone:'Europe/Istanbul'}).format(new Date());
    dialog.innerHTML = `<form>
      <h2 id="payment-title">Yazar ödemesi kaydet</h2>
      <div><strong>${escapeHtml(book.author)} (#${Number(book.author_id)})</strong><br>${escapeHtml(book.title)}</div>
      <label>Ödeme tarihi<input class="form-input" name="date" type="date" value="${today}" required></label>
      <div class="flex gap-3">
        <label>Ödenen adet<input class="form-input" name="quantity" type="number" min="1" step="1" required autofocus></label>
        <label>Ödenen tutar (${escapeHtml(currency)})<input class="form-input" name="amount" type="number" min="0.01" max="99999999.99" step="0.01" required></label>
      </div>
      <label>Açıklama<textarea class="form-input" name="note" rows="2"></textarea></label>
      <p class="text-xs text-slate-600">Kasa Hareketleri’ne gider olarak kaydedilir. Banka işlemi yapılmaz.</p>
      <p role="alert" class="text-red-700"></p>
      <div class="flex justify-end gap-2"><button type="button" class="toolbar-button">İptal</button>
        <button type="submit" class="toolbar-button bg-blue-600 text-white">Ödemeyi kaydet</button></div>
    </form>`;
    const form = dialog.querySelector('form');
    const submit = form.querySelector('[type=submit]');
    form.querySelector('[type=button]').onclick = () => dialog.close();
    dialog.oncancel = event => { if (submit.disabled) event.preventDefault(); };
    dialog.onclose = () => dialog.remove();
    form.onsubmit = async event => {
      event.preventDefault();
      if (submit.disabled) return;
      const payment = {...Object.fromEntries(new FormData(form)), book_id:book.id, author_id:book.author_id};
      submit.disabled = true;
      form.inert = true;
      try {
        const saved = await api('?action=save&table=kasa', {method:'POST', body:JSON.stringify({author_payment:payment})});
        dialog.close();
        toast(`Kasa ödemesi #${saved.id} kaydedildi.`);
        refreshPaymentWindows();
      } catch (error) {
        form.querySelector('[role=alert]').textContent = error.message;
        form.inert = false;
        submit.disabled = false;
      }
    };
    document.body.append(dialog);
    dialog.showModal();
  }

  function renderAuthorPayments(win, data) {
    const panel = win.body.querySelector('[data-author-payments]');
    const payments = data.payments;
    if (!panel || !payments) return;
    const product = win.state.report === 'product_sales';
    const {rows, book} = payments;
    const amount = value => escapeHtml(ledgerMoney(value, data.currency));
    const groups = new Map();
    for (const row of rows) {
      const key = product ? 'all' : row.book_id || row.book;
      if (!groups.has(key)) groups.set(key, []);
      groups.get(key).push(row);
    }
    panel.innerHTML = `<header>
      <strong>Yazar ödemeleri</strong>
      <span>Ödenen adet <b>${integerFormatter.format(payments.quantity)}</b></span>
      <span>Toplam ödeme <b>${amount(payments.amount)}</b></span>
      <small>Tüm dönemler · Kasa</small>
      ${product ? book ? '<button type="button" class="toolbar-button" data-pay>＋ Yazara ödeme yap</button>' : '<small>Ödeme için kitaba yazar bağlayın.</small>' : ''}
    </header>
    ${rows.length ? `<div class="overflow-auto"><table>
      <thead><tr><th>Tarih</th><th>Ödeme yapılan cari</th><th>Adet</th><th>Tutar</th><th>Açıklama</th><th>Kasa</th></tr></thead>
      ${[...groups.values()].map(group => `<tbody>
        ${product ? '' : `<tr><th colspan="6">${escapeHtml(group[0].book)} · ${integerFormatter.format(group.reduce((n,r)=>n+r.quantity,0))} adet</th></tr>`}
        ${group.map(row => `<tr>
          <td>${escapeHtml(row.date)}</td>
          <td>${escapeHtml(row.recipient)}${row.review ? ' <span class="text-amber-800">· Yazar eşleşmedi</span>' : ''}</td>
          <td>${integerFormatter.format(row.quantity)}</td><td>${amount(row.amount)}</td>
          <td>${escapeHtml(row.note)}</td>
          <td><button type="button" class="text-blue-700 underline" data-payment="${Number(row.id)}">#${Number(row.id)} Aç</button></td>
        </tr>`).join('')}</tbody>`).join('')}
      </table></div>` : '<p>Adet bilgisi bulunan kasa ödemesi yok.</p>'}`;
    panel.hidden = false;
    if (book) panel.querySelector('[data-pay]').onclick = () => openAuthorPayment(book, data.currency);
    panel.querySelectorAll('[data-payment]').forEach(button => {
      button.onclick = () => openEditor('kasa', 'Kasa Hareketleri', Number(button.dataset.payment), null);
    });
  }

  async function openReport(report, id, label, relationshipContext = null, restoredState = null) {
    const relationshipTitle = relationshipContext?.title || '';
    const initialTitle = `${label} — ${relationshipTitle ? `${relationshipTitle} ` : ''}(#${id})`;
    const win = createWindow(`report:${report}:${id}`, initialTitle, 1100, 680, {relationship: true});
    if (win.loaded) return win;
    win.loaded = true;
    win.kind = 'report';
    const statement = report === 'cari_statement';
    win.state = {...{page: 1, perPage: 250, q: '', sort: statement ? 'Tarih' : 'FaturaTarih', dir: 'desc'}, ...(restoredState || {}), report, id, label, titleLookup: relationshipContext?.lookup || restoredState?.titleLookup || null};
    scheduleSaveOpenWindows();
    win.body.innerHTML = `<div class="flex h-full flex-col"><div class="flex shrink-0 items-center gap-2 border-b border-slate-300 bg-slate-200 p-2"><button class="toolbar-button" data-refresh>↻ Yenile</button><button class="toolbar-button" data-export>⇩ Excel</button><button class="toolbar-button" data-print>▧ Yazdır / PDF</button><span class="rounded-full border border-blue-300 bg-blue-50 px-3 py-1 text-xs font-medium text-blue-800">Kayıt #${escapeHtml(id)}</span><div class="ml-auto relative"><input class="form-input w-72 pr-9" data-search placeholder="Fatura, cari veya ürün ara…"><span class="absolute right-3 top-2 text-slate-400">⌕</span></div></div><div class="grid grid-cols-2 gap-px border-b border-slate-300 bg-slate-300 text-sm"><div class="bg-emerald-50 px-4 py-2 text-emerald-800"><span class="text-xs">Net Satış Adedi</span><strong class="ml-2" data-net-quantity>—</strong></div><div class="bg-emerald-50 px-4 py-2 text-emerald-800"><span class="text-xs">Net Satış Tutarı</span><strong class="ml-2" data-net-total>—</strong></div></div><div class="min-h-0 flex-1 overflow-auto bg-white" data-grid></div><div class="flex h-11 shrink-0 items-center gap-3 border-t border-slate-300 bg-slate-100 px-3 text-sm"><span data-summary class="whitespace-nowrap text-slate-500"></span><label class="flex items-center gap-1 whitespace-nowrap text-xs text-slate-600">Satır <select data-per-page class="rounded border border-slate-300 bg-white px-2 py-1 text-xs"><option value="50">50</option><option value="100">100</option><option value="250" selected>250</option><option value="500">500</option><option value="1000">1000</option></select></label><div class="ml-auto flex items-center gap-2"><button class="toolbar-button h-8" data-prev>←</button><span data-page></span><button class="toolbar-button h-8" data-next>→</button></div></div></div>`;
    const search = win.body.querySelector('[data-search]');
    let searchTimer;
    search.value = win.state.q;
    search.oninput = () => { clearTimeout(searchTimer); searchTimer = setTimeout(() => { win.state.q = search.value; win.state.page = 1; scheduleSaveOpenWindows(); loadReport(win); }, 300); };
    if (!statement) win.body.querySelector('[data-grid]').insertAdjacentHTML('beforebegin','<section data-author-payments hidden></section>');
    if (report === 'product_sales') {
      const summary = win.body.querySelector('[data-net-total]').closest('.grid');
      const toolbar = summary.previousElementSibling;
      const heading = document.createElement('div');
      heading.className = 'sales-heading';
      toolbar.before(heading);
      const controls = document.createElement('div');
      controls.className = 'min-w-0 flex-1';
      heading.append(controls);
      controls.append(toolbar, summary);
      summary.classList.remove('grid-cols-2');
      summary.classList.add('shrink-0', 'overflow-x-auto', 'whitespace-nowrap');
      summary.style.gridTemplateColumns = 'repeat(4, minmax(max-content, 1fr))';
      summary.insertAdjacentHTML('beforeend', `
        <div class="bg-blue-50 px-4 py-2 text-blue-800"><span class="text-xs">Cinius Shop Net Satış Adedi</span><strong class="ml-2" data-shop-quantity>—</strong></div>
        <div class="bg-blue-50 px-4 py-2 text-blue-800"><span class="text-xs">Cinius Shop Net Satış Tutarı</span><strong class="ml-2" data-shop-total>—</strong></div>`);
    }
    if (statement) {
      search.placeholder = 'Tarih, işlem veya açıklama ara…';
      const summary = win.body.querySelector('[data-net-total]').closest('.grid');
      summary.className = 'flex flex-wrap items-center gap-3 border-b border-slate-300 bg-blue-50 px-3 py-2 text-sm';
      summary.innerHTML = 'Toplam borç <strong data-debit></strong> Toplam alacak <strong data-credit></strong> Bakiye <strong data-balance></strong><span class="text-xs text-slate-500">Arama, ekstre toplamlarını değiştirmez.</span>';
    }
    win.body.querySelector('[data-refresh]').onclick = () => loadReport(win);
    initializeOutputButtons(win);
    win.body.querySelector('[data-per-page]').onchange = event => { win.state.perPage = Number(event.target.value); win.state.page = 1; scheduleSaveOpenWindows(); loadReport(win); };
    win.body.querySelector('[data-prev]').onclick = () => { if (win.state.page > 1) { win.state.page--; scheduleSaveOpenWindows(); loadReport(win); } };
    win.body.querySelector('[data-next]').onclick = () => { if (win.state.page < (win.state.pages || 1)) { win.state.page++; scheduleSaveOpenWindows(); loadReport(win); } };
    await loadReport(win);
    return win;
  }

  async function loadReport(win) {
    const request = win.reportRequest = (win.reportRequest || 0) + 1;
    const panel = win.body.querySelector('[data-author-payments]');
    const grid = win.body.querySelector('[data-grid]');
    grid.innerHTML = '<div class="p-8 text-center text-sm text-slate-500">Hareketler yükleniyor…</div>';
    try {
      const s = win.state;
      const data = await api(`?action=report&report=${encodeURIComponent(s.report)}&id=${encodeURIComponent(s.id)}&page=${s.page}&per_page=${s.perPage}&q=${encodeURIComponent(s.q)}&sort=${encodeURIComponent(s.sort)}&dir=${s.dir}`);
      if (request !== win.reportRequest) return;
      if (panel) panel.hidden = true;
      const heading = win.body.querySelector('.sales-heading');
      heading?.querySelector('header')?.remove();
      heading?.querySelector('.book-cover-history')?.remove();
      renderAuthorPayments(win, data);
      if (heading) {
        const paymentsHeader = panel.querySelector('header');
        if (!panel.hidden && paymentsHeader) heading.firstElementChild.append(paymentsHeader);
        if (data.cover) heading.insertAdjacentHTML('beforeend',bookCover(data.cover,'history'));
      }
      s.pages = data.pages; s.perPage = data.per_page;
      updateWindowTitle(win, `${data.title} (#${s.id})`);
      const moneyColumns = moneyColumnSet(data);
      const header = data.columns.map(column => `<th data-sort="${escapeHtml(column)}" class="sticky top-0 cursor-pointer whitespace-nowrap border-b border-r border-slate-300 bg-slate-200 px-3 py-2 ${moneyColumns.has(column) ? 'text-right' : 'text-left'} text-xs font-semibold text-slate-700 hover:bg-slate-300">${escapeHtml(columnLabel(win, column))}${data.sort === column ? (data.dir === 'asc' ? ' ↑' : ' ↓') : ''}</th>`).join('');
      const rows = data.rows.map(row => `<tr data-id="${escapeHtml(row.ID)}" class="cursor-pointer border-b border-slate-200 hover:bg-blue-50">${data.columns.map(column => { const value=displayedCellValue(data, column, row[column]); return `<td class="max-w-80 truncate whitespace-nowrap border-r border-slate-100 px-3 py-2 text-xs${moneyColumns.has(column)?' text-right tabular-nums':''}" title="${escapeHtml(value)}">${escapeHtml(value)}</td>`; }).join('')}</tr>`).join('');
      grid.innerHTML = `<table class="min-w-full border-collapse"><thead><tr>${header}</tr></thead><tbody>${rows || `<tr><td colspan="${data.columns.length}" class="p-10 text-center text-sm text-slate-500">Hareket bulunamadı.</td></tr>`}</tbody>${reportTotalsFooter(data)}</table>`;
      grid.querySelectorAll('th[data-sort]').forEach(th => th.onclick = () => { const name = th.dataset.sort; s.dir = s.sort === name && s.dir === 'asc' ? 'desc' : 'asc'; s.sort = name; s.page = 1; scheduleSaveOpenWindows(); loadReport(win); });
      grid.querySelectorAll('tr[data-id]').forEach((reportRow, rowIndex) => {
        const invoiceId = Number(data.rows[rowIndex]?.__faturaID || 0);
        if (!invoiceId && s.report === 'cari_statement') return;
        if (invoiceId > 0) reportRow.title = 'Çift tıklayın: faturayı aç';
        reportRow.ondblclick = () => {
          if (invoiceId > 0) openInvoice(invoiceId);
          else toast('Bu satırın bağlı faturası bulunamadı.', 'error');
        };
      });
      const firstVisible = data.total === 0 ? 0 : ((data.page - 1) * data.per_page) + 1;
      const lastVisible = data.total === 0 ? 0 : firstVisible + data.rows.length - 1;
      win.body.querySelector('[data-summary]').textContent = `${firstVisible.toLocaleString('tr-TR')}–${lastVisible.toLocaleString('tr-TR')} / ${data.total.toLocaleString('tr-TR')} kayıt`;
      win.body.querySelector('[data-page]').textContent = `${data.page} / ${data.pages}`;
      win.body.querySelector('[data-per-page]').value = String(data.per_page);
      win.body.querySelector('[data-prev]').disabled = data.page <= 1;
      win.body.querySelector('[data-next]').disabled = data.page >= data.pages;
      if (s.report === 'cari_statement') {
        const {debit, credit, balance} = data.summary;
        win.body.querySelector('[data-debit]').textContent = ledgerMoney(debit, data.currency);
        win.body.querySelector('[data-credit]').textContent = ledgerMoney(credit, data.currency);
        win.body.querySelector('[data-balance]').textContent = ledgerMoney(balance, data.currency) + (balance > 0 ? ' (Borçlu)' : balance < 0 ? ' (Alacaklı)' : '');
        return;
      }
      win.body.querySelector('[data-net-quantity]').textContent = Number(data.summary.net_quantity || 0).toLocaleString('tr-TR');
      const product = s.report === 'product_sales';
      win.body.querySelector('[data-net-total]').textContent = (product ? ledgerMoney : formatMoney)(data.summary.net_total || 0, data.currency);
      if (product) {
        win.body.querySelector('[data-shop-quantity]').textContent = Number(data.summary.shop_quantity).toLocaleString('tr-TR');
        win.body.querySelector('[data-shop-total]').textContent = ledgerMoney(data.summary.shop_total, data.currency);
      }
    } catch (error) {
      if (request !== win.reportRequest) return;
      if (panel) panel.hidden = true;
      grid.innerHTML = `<div class="p-8 text-center text-sm text-red-700">${escapeHtml(error.message)}</div>`;
    }
  }

  const reportNumber = value => {
    const number = Number(value);
    if (!Number.isFinite(number)) return escapeHtml(value);
    return number.toLocaleString('tr-TR', {minimumFractionDigits: Number.isInteger(number) ? 0 : 2, maximumFractionDigits: 2});
  };

  function reportTotalsFooter(data, leadingCells = 0) {
    const totalRow=reportTotalRow(data);
    if(!totalRow)return '';
    const moneyColumns=moneyColumnSet(data),numericColumns=new Set(data.numeric_columns||Object.keys(data.totals||{}));
    const leading=Array.from({length:leadingCells},()=>'<td class="sticky bottom-0 border-r border-blue-300 bg-blue-100 px-2 py-2"></td>').join('');
    const cells=data.columns.map((column,index)=>{
      const raw=totalRow[column];
      const value=index===0?'TOPLAM':raw===''?'':moneyColumns.has(column)?formatMoney(raw,data.currency):numericColumns.has(column)?reportNumber(raw):String(raw??'');
      const align=moneyColumns.has(column)||numericColumns.has(column)?' text-right tabular-nums':' text-left';
      return `<td class="sticky bottom-0 whitespace-nowrap border-t-2 border-r border-blue-300 bg-blue-100 px-3 py-2 text-xs font-bold text-blue-950${align}">${escapeHtml(value)}</td>`;
    }).join('');
    return `<tfoot><tr>${leading}${cells}</tr></tfoot>`;
  }

  function renderBusinessChart(container, data) {
    const series = data.chart_series || [];
    const rows = (data.chart_rows || []).slice(0, 40);
    if (!series.length || rows.length < 2) { container.classList.add('hidden'); container.innerHTML = ''; return false; }
    const values = rows.flatMap(row => series.map(name => Math.abs(Number(row[name]) || 0)));
    const maximum = Math.max(1, ...values);
    const colors = ['#2563eb','#059669','#dc2626','#d97706','#7c3aed'];
    const width = 960, height = 190, left = 48, right = 16, top = 18, bottom = 32;
    const plotWidth = width - left - right, plotHeight = height - top - bottom;
    const lines = series.map((name, seriesIndex) => {
      const points = rows.map((row, index) => {
        const x = left + (rows.length === 1 ? plotWidth / 2 : index * plotWidth / (rows.length - 1));
        const y = top + plotHeight - ((Number(row[name]) || 0) / maximum) * plotHeight;
        return `${x.toFixed(1)},${Math.max(top, Math.min(top + plotHeight, y)).toFixed(1)}`;
      }).join(' ');
      return `<polyline fill="none" stroke="${colors[seriesIndex % colors.length]}" stroke-width="2.5" points="${points}"/>`;
    }).join('');
    const legends = series.map((name, index) => `<span class="flex items-center gap-1"><i style="display:inline-block;width:10px;height:10px;border-radius:2px;background:${colors[index % colors.length]}"></i>${escapeHtml(name)}</span>`).join('');
    container.innerHTML = `<div class="flex items-center gap-4 border-b border-slate-200 px-3 py-2 text-xs text-slate-600">${legends}<span class="ml-auto">İlk ${rows.length} satır</span></div><svg class="block h-48 w-full bg-white" viewBox="0 0 ${width} ${height}" preserveAspectRatio="none"><line x1="${left}" y1="${top + plotHeight}" x2="${width-right}" y2="${top + plotHeight}" stroke="#cbd5e1"/><line x1="${left}" y1="${top}" x2="${left}" y2="${top+plotHeight}" stroke="#cbd5e1"/>${lines}</svg>`;
    return true;
  }

  function updateBusinessChartVisibility(win, hasChart = true) {
    const chart = win.body.querySelector('[data-chart]');
    const button = win.body.querySelector('[data-chart-toggle]');
    if (!hasChart) win.state.chartExpanded = false;
    chart.classList.toggle('hidden', !hasChart || !win.state.chartExpanded);
    button.disabled = !hasChart;
    button.textContent = win.state.chartExpanded && hasChart ? '▴ Grafiği gizle' : '▾ Grafiği göster';
  }

  async function openBusinessReport(report, label, restoredState = null) {
    const win = createWindow(`business-report:${report}`, label, 1240, 760);
    if (win.loaded) return win;
    win.loaded = true;
    win.kind = 'business_report';
    win.state = {...{page:1,perPage:250,sort:'',dir:'asc',grouping:'monthly',preset:'this_year',start:'',end:'',chartExpanded:false}, ...(restoredState || {}), report, label};
    scheduleSaveOpenWindows();
    win.body.innerHTML = `<div class="flex h-full flex-col"><div class="flex shrink-0 flex-wrap items-center gap-2 border-b border-slate-300 bg-slate-200 p-2"><button class="toolbar-button" data-refresh>↻ Yenile</button><label class="text-xs text-slate-600">Görünüm <select class="rounded border border-slate-300 bg-white px-2 py-2 text-xs" data-grouping><option value="daily">Günlük</option><option value="monthly">Aylık</option></select></label><label class="text-xs text-slate-600">Aralık <select class="rounded border border-slate-300 bg-white px-2 py-2 text-xs" data-preset><option value="current_month">Bu ay</option><option value="last_month">Geçen ay</option><option value="last_3_months">Son 3 ay</option><option value="this_year">Bu yıl</option><option value="last_year">Geçen yıl</option><option value="custom">Serbest aralık</option></select></label><label class="hidden text-xs text-slate-600" data-custom-date>Başlangıç <input class="rounded border border-slate-300 bg-white px-2 py-1.5 text-xs" type="date" data-start></label><label class="hidden text-xs text-slate-600" data-custom-date>Bitiş <input class="rounded border border-slate-300 bg-white px-2 py-1.5 text-xs" type="date" data-end></label><span class="rounded-full border border-blue-300 bg-blue-50 px-3 py-1 text-xs text-blue-800" data-range-label></span><div class="ml-auto flex gap-2"><button class="toolbar-button" data-chart-toggle>▾ Grafiği göster</button><button class="toolbar-button" data-export>⇩ Excel</button><button class="toolbar-button" data-print>▧ Yazdır / PDF</button></div></div><div class="hidden shrink-0 border-b border-slate-300 bg-white" data-chart></div><div class="min-h-0 flex-1 overflow-auto bg-white" data-grid></div><div class="flex h-11 shrink-0 items-center gap-3 border-t border-slate-300 bg-slate-100 px-3 text-sm"><span data-summary class="whitespace-nowrap text-slate-500"></span><label class="flex items-center gap-1 whitespace-nowrap text-xs text-slate-600">Satır <select data-per-page class="rounded border border-slate-300 bg-white px-2 py-1 text-xs"><option value="50">50</option><option value="100">100</option><option value="250">250</option><option value="500">500</option><option value="1000">1000</option></select></label><div class="ml-auto flex items-center gap-2"><button class="toolbar-button h-8" data-prev>←</button><span data-page></span><button class="toolbar-button h-8" data-next>→</button></div></div></div>`;
    const s = win.state;
    const grouping = win.body.querySelector('[data-grouping]');
    const preset = win.body.querySelector('[data-preset]');
    const start = win.body.querySelector('[data-start]');
    const end = win.body.querySelector('[data-end]');
    grouping.value = s.grouping; preset.value = s.preset; start.value = s.start; end.value = s.end;
    const toggleCustom = () => win.body.querySelectorAll('[data-custom-date]').forEach(item => item.classList.toggle('hidden', preset.value !== 'custom'));
    toggleCustom();
    grouping.onchange = () => { s.grouping=grouping.value; s.page=1; scheduleSaveOpenWindows(); loadBusinessReport(win); };
    preset.onchange = () => { s.preset=preset.value; s.page=1; toggleCustom(); if(s.preset!=='custom'){s.start='';s.end='';loadBusinessReport(win);} scheduleSaveOpenWindows(); };
    const customChanged = () => { s.start=start.value;s.end=end.value;if(s.start&&s.end){s.page=1;scheduleSaveOpenWindows();loadBusinessReport(win);} };
    start.onchange=customChanged; end.onchange=customChanged;
    win.body.querySelector('[data-refresh]').onclick=()=>loadBusinessReport(win);
    win.body.querySelector('[data-chart-toggle]').onclick=()=>{s.chartExpanded=!s.chartExpanded;updateBusinessChartVisibility(win,Boolean(win.body.querySelector('[data-chart]').innerHTML));scheduleSaveOpenWindows();};
    initializeOutputButtons(win);
    win.body.querySelector('[data-per-page]').value=String(s.perPage);
    win.body.querySelector('[data-per-page]').onchange=e=>{s.perPage=Number(e.target.value);s.page=1;scheduleSaveOpenWindows();loadBusinessReport(win);};
    win.body.querySelector('[data-prev]').onclick=()=>{if(s.page>1){s.page--;scheduleSaveOpenWindows();loadBusinessReport(win);}};
    win.body.querySelector('[data-next]').onclick=()=>{if(s.page<(s.pages||1)){s.page++;scheduleSaveOpenWindows();loadBusinessReport(win);}};
    await loadBusinessReport(win);
    return win;
  }

  const executivePeriodSections = [
    {table:'faturabaslik',label:'Faturalar'},
    {table:'kasa',label:'Kasa Hareketleri'},
    {table:'banka_kasa',label:'Banka Hareketleri'},
    {table:'hesaplar',label:'Banka Hesapları'},
    {table:'kategoriler',label:'Finans Kategorileri'},
    {table:'cek_senet_kasa',label:'Çek / Senet'},
  ];

  function executivePeriodRange(period, grouping) {
    const value=String(period||'');
    if(grouping==='daily'&&/^\d{4}-\d{2}-\d{2}$/.test(value)) return {start:value,end:value};
    const match=value.match(/^(\d{4})-(\d{2})$/);
    if(!match) return null;
    const year=Number(match[1]),month=Number(match[2]);
    const lastDay=new Date(Date.UTC(year,month,0)).getUTCDate();
    return {start:value+'-01',end:`${value}-${String(lastDay).padStart(2,'0')}`};
  }

  function openExecutivePeriodSection(section, period, grouping) {
    const range=executivePeriodRange(period,grouping);
    if(!range){toast('Rapor dönemi açılamadı.','error');return;}
    openTable(section.table,section.label,null,null,null,range);
  }

  async function loadBusinessReport(win) {
    const grid=win.body.querySelector('[data-grid]');
    grid.innerHTML='<div class="p-8 text-center text-sm text-slate-500">Rapor hazırlanıyor…</div>';
    try {
      const s=win.state;
      const data=await api(dataUrlForWindow(win,s.page,s.perPage));
      s.pages=data.pages;s.perPage=data.per_page;s.sort=data.sort;s.dir=data.dir;s.preset=data.range.preset;s.start=data.range.start;s.end=data.range.end;
      updateWindowTitle(win,`${data.title} — ${data.range.start} / ${data.range.end}`);
      win.body.querySelector('[data-range-label]').textContent=`${data.range.start} → ${data.range.end}`;
      win.body.querySelector('[data-start]').value=s.start;win.body.querySelector('[data-end]').value=s.end;
      const moneyColumns=moneyColumnSet(data);
      const hasExecutiveDrilldown=s.report==='executive_overview';
      const header=data.columns.map(column=>`<th data-sort="${escapeHtml(column)}" class="sticky top-0 cursor-pointer whitespace-nowrap border-b border-r border-slate-300 bg-slate-200 px-3 py-2 ${moneyColumns.has(column)?'text-right':'text-left'} text-xs font-semibold text-slate-700 hover:bg-slate-300">${escapeHtml(column)}${data.sort===column?(data.dir==='asc'?' ↑':' ↓'):''}</th>`).join('');
      const rows=data.rows.map((row,rowIndex)=>`<tr ${hasExecutiveDrilldown?`data-executive-period="${escapeHtml(row['Dönem']||'')}" title="Çift tıklayın: dönemin faturalarını aç"`:''} class="${hasExecutiveDrilldown?'cursor-pointer ':''}border-b border-slate-200 hover:bg-blue-50">${hasExecutiveDrilldown?`<td class="sticky left-0 z-10 w-4 border-r border-slate-200 bg-slate-50 px-2 py-1 text-xs"><button type="button" data-executive-row-action="${rowIndex}" class="w-full select-none rounded border border-slate-300 bg-white px-2 py-1 text-center font-medium text-blue-700 hover:bg-blue-50">+</button></td>`:''}${data.columns.map(column=>{const value=moneyColumns.has(column)?formatMoney(row[column],data.currency):(typeof row[column]==='number'?reportNumber(row[column]):String(row[column]??''));return `<td class="max-w-80 truncate whitespace-nowrap border-r border-slate-100 px-3 py-2 text-xs${moneyColumns.has(column)?' text-right tabular-nums':''}" title="${escapeHtml(value)}">${escapeHtml(value)}</td>`;}).join('')}</tr>`).join('');
      grid.innerHTML=`<table class="min-w-full border-collapse"><thead><tr>${hasExecutiveDrilldown?'<th class="sticky left-0 top-0 z-30 border-b border-r border-slate-300 bg-slate-200 px-2 py-2"></th>':''}${header}</tr></thead><tbody>${rows||`<tr><td colspan="${data.columns.length+(hasExecutiveDrilldown?1:0)}" class="p-10 text-center text-sm text-slate-500">Seçilen aralıkta veri bulunamadı.</td></tr>`}</tbody>${reportTotalsFooter(data,hasExecutiveDrilldown?1:0)}</table>`;
      grid.querySelectorAll('th[data-sort]').forEach(th=>th.onclick=()=>{const name=th.dataset.sort;s.dir=s.sort===name&&s.dir==='asc'?'desc':'asc';s.sort=name;s.page=1;scheduleSaveOpenWindows();loadBusinessReport(win);});
      if(hasExecutiveDrilldown){
        grid.querySelectorAll('[data-executive-period]').forEach(row=>row.ondblclick=()=>openExecutivePeriodSection(executivePeriodSections[0],row.dataset.executivePeriod,s.grouping));
        grid.querySelectorAll('[data-executive-row-action]').forEach(trigger=>trigger.onclick=event=>{
          event.preventDefault();event.stopPropagation();
          const row=data.rows[Number(trigger.dataset.executiveRowAction)];
          const period=row['Dönem'];
          const items=executivePeriodSections.map(section=>({action:{label:section.label},section}));
          openRelationMenu(trigger,items,item=>openExecutivePeriodSection(item.section,period,s.grouping));
        });
        grid.addEventListener('scroll',closeRelationMenu,{passive:true});
      }
      const hasChart=renderBusinessChart(win.body.querySelector('[data-chart]'),data);
      updateBusinessChartVisibility(win,hasChart);
      const first=data.total===0?0:(data.page-1)*data.per_page+1,last=data.total===0?0:first+data.rows.length-1;
      win.body.querySelector('[data-summary]').textContent=`${first.toLocaleString('tr-TR')}–${last.toLocaleString('tr-TR')} / ${data.total.toLocaleString('tr-TR')} satır`;
      win.body.querySelector('[data-page]').textContent=`${data.page} / ${data.pages}`;
      win.body.querySelector('[data-per-page]').value=String(data.per_page);
      win.body.querySelector('[data-prev]').disabled=data.page<=1;win.body.querySelector('[data-next]').disabled=data.page>=data.pages;
    } catch(error){grid.innerHTML=`<div class="p-8 text-center text-sm text-red-700">${escapeHtml(error.message)}</div>`;updateBusinessChartVisibility(win,false);}
  }

  function inputForField(field, value, table = '') {
    const name = escapeHtml(field.name), raw = value ?? field.default ?? '';
    if (field.extra.toLowerCase().includes('auto_increment')) return `<input class="form-input bg-slate-100" value="${escapeHtml(raw)}" disabled>`;
    if (field.value_labels && Object.keys(field.value_labels).length) {
      const options = Object.entries(field.value_labels).map(([stored, label]) => `<option value="${escapeHtml(stored)}" ${String(raw) === String(stored) ? 'selected' : ''}>${escapeHtml(label)}</option>`).join('');
      return `<select class="form-input" name="${name}">${options}</select>`;
    }
    if (table === 'adresdefteri' && field.name === 'Kisisel') {
      const personal = Number(raw) === 1;
      return `<div class="flex gap-4 rounded border border-slate-300 bg-white px-3 py-2"><label class="flex items-center gap-2"><input type="radio" name="Kisisel" value="0" ${personal ? '' : 'checked'}> Kurumsal</label><label class="flex items-center gap-2"><input type="radio" name="Kisisel" value="1" ${personal ? 'checked' : ''}> Kişisel</label></div>`;
    }
    if (table === 'adresdefteri' && ['ulkeID', 'Sehir', 'Ilce'].includes(field.name)) {
      return `<select class="form-input" name="${name}" data-location="${name}" data-current="${escapeHtml(raw)}"><option value="">Yükleniyor…</option></select>`;
    }
    if (table === 'adresdefteri' && field.name === 'gizle') {
      const enabled = Number(raw) === 1;
      return `<button type="button" class="toolbar-button ${enabled ? 'bg-red-700 text-white' : ''}" data-toggle-input data-on-label="Gizli: Açık" data-off-label="Gizli: Kapalı">${enabled ? 'Gizli: Açık' : 'Gizli: Kapalı'}</button><input type="hidden" name="gizle" value="${enabled ? 1 : 0}">`;
    }
    if (field.relation) {
      const [target, label] = field.relation;
      if (table === 'asp_urun' && ['ureticiID', 'birimID', 'urunGrupID', 'CinYazarID'].includes(field.name)) {
        return `<div class="flex items-center gap-3 py-2" data-product-lookup data-target="${escapeHtml(target)}" data-label="${escapeHtml(label)}" data-field-name="${name}" data-nullable="${field.nullable ? 'true' : 'false'}" data-missing="${escapeHtml(field.missing_label || 'Bağlantı bulunamadı')}"><input type="hidden" name="${name}" value="${escapeHtml(raw)}"><span class="min-w-0 flex-1 break-words text-sm" data-lookup-label>${raw && Number(raw) !== 0 ? escapeHtml(`#${raw}`) : 'Seçilmedi'}</span><button type="button" class="shrink-0 text-sm text-blue-700 underline" data-edit-lookup aria-label="${name} seçimini düzenle">Düzenle</button></div>`;
      }
      const stored = value === null ? '' : raw;
      const empty = field.nullable ? '' : '0';
      return `<div class="relation-control relative" data-relation data-target="${escapeHtml(target)}" data-label="${escapeHtml(label)}" data-empty="${empty}">
        <input type="hidden" name="${name}" value="${escapeHtml(stored === '' ? empty : stored)}">
        <input class="form-input" style="padding-right:2.5rem" data-relation-search role="combobox" aria-label="${name}" aria-expanded="false" aria-autocomplete="list" placeholder="Seçilmedi" autocomplete="off">
        <button type="button" data-lookup-toggle tabindex="-1" aria-label="${name} seçeneklerini göster" class="absolute top-0 flex h-full items-center justify-center text-slate-600" style="right:0;width:2.5rem">
          <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m5 7 5 5 5-5"/></svg>
        </button>
        <div hidden role="listbox" data-options class="rounded border border-slate-300 bg-white text-sm shadow-xl" style="position:fixed;inset:auto;margin:0;padding:0;overflow:auto;z-index:10000"></div>
      </div>`;
    }
    if (table === 'kasa' && field.name === 'Aciklama') return `<textarea class="form-input" rows="2" name="${name}">${escapeHtml(raw)}</textarea>`;
    if (/longtext|text/i.test(field.type) || /varchar\(([3-9]\d\d|\d{4,})\)/i.test(field.type)) return `<textarea class="form-input min-h-24" name="${name}">${escapeHtml(raw)}</textarea>`;
    if (/datetime|timestamp/i.test(field.type)) { const formatted = String(raw).startsWith('0000-00-00') ? '' : String(raw).replace(' ', 'T').slice(0, 16); return `<input class="form-input" type="datetime-local" name="${name}" value="${escapeHtml(formatted)}">`; }
    if (/^date/i.test(field.type)) return `<input class="form-input" type="date" name="${name}" value="${escapeHtml(String(raw).startsWith('0000-00-00') ? '' : raw)}">`;
    if (/int|double|float|decimal/i.test(field.type)) return `<input class="form-input" type="number" step="any" name="${name}" value="${escapeHtml(raw)}">`;
    return `<input class="form-input" name="${name}" value="${escapeHtml(raw)}">`;
  }

  const additionalEditorFlags = new Set([
    'asp_urun.satistayok', 'asp_urun.fiyatKDVDahil',
    'birimler.ondalikVar', 'cari_duzeltme_kayitlari.CariSifirla',
    'cek_senet_kasa.cek_notAvailable', 'adresgruplari.urunIndirimKullan',
  ]);

  function editorField(field, value, table) {
    const name = escapeHtml(field.name);
    const label = `<span>${name}</span><span class="font-normal text-slate-400">${escapeHtml(field.type)}</span>${field.nullable ? '' : '<span class="text-red-500">*</span>'}`;
    const comment = field.comment ? `<span class="mt-1 block text-xs text-slate-400">${escapeHtml(field.comment)}</span>` : '';
    const raw = value === undefined ? field.default : value;
    const flag = (/^tinyint\b/i.test(field.type) || additionalEditorFlags.has(`${table}.${field.name}`))
      && !field.relation && !field.value_labels
      && !/auto_increment/i.test(field.extra) && (raw == null || ['0','1'].includes(String(raw)));
    if (flag) {
      return `<div data-field="${name}">
        <label class="flex cursor-pointer items-center gap-2 py-2 text-xs font-semibold text-slate-600">
          <input type="checkbox" data-flag name="${name}" value="1" class="h-4 w-4 shrink-0" ${String(raw) === '1' ? 'checked' : ''}>
          ${label}
        </label>${comment}
      </div>`;
    }
    return `<div class="block ${/longtext|text/i.test(field.type) ? 'md:col-span-2' : ''}" data-field="${name}"><span class="mb-1 flex items-center gap-2 text-xs font-semibold text-slate-600">${label}</span>${inputForField(field, value, table)}${comment}</div>`;
  }

  function editorValues(form) {
    const values = Object.fromEntries(new FormData(form).entries());
    // Browsers omit unchecked checkboxes from FormData.
    form.querySelectorAll('input[data-flag]:enabled').forEach(box => {
      values[box.name] = box.checked ? '1' : '0';
    });
    return values;
  }

  async function initializeCariEditor(form) {
    const country = form.querySelector('[data-location="ulkeID"]');
    const city = form.querySelector('[data-location="Sehir"]');
    const district = form.querySelector('[data-location="Ilce"]');
    if (!country || !city || !district) return;
    const cityRow = city.closest('[data-field]');
    const districtRow = district.closest('[data-field]');
    const foreignCityRow = form.querySelector('[data-field="sehirAD"]');
    const optionHtml = (items, selected, placeholder) => `<option value="0">${escapeHtml(placeholder)}</option>` + items.map(item => `<option value="${escapeHtml(item.ID)}" ${String(item.ID) === String(selected) ? 'selected' : ''}>${escapeHtml(item.label ?? '')}</option>`).join('');
    const loadLocations = async (countryId, cityId, preserveDistrict = false) => {
      const data = await api(`?action=locations&table=adresdefteri&country_id=${encodeURIComponent(countryId)}&city_id=${encodeURIComponent(cityId)}`);
      if (!country.options.length || country.options[0]?.textContent === 'Yükleniyor…') country.innerHTML = optionHtml(data.countries, country.dataset.current || countryId, 'Ülke seçin');
      city.innerHTML = optionHtml(data.cities, cityId, 'Şehir seçin');
      district.innerHTML = optionHtml(data.districts, preserveDistrict ? district.dataset.current : 0, 'İlçe seçin');
      const domestic = Number(countryId) === 1;
      cityRow?.classList.toggle('hidden', !domestic);
      districtRow?.classList.toggle('hidden', !domestic);
      foreignCityRow?.classList.toggle('hidden', domestic);
    };
    const initialCountry = Number(country.dataset.current || 1);
    const initialCity = Number(city.dataset.current || 0);
    await loadLocations(initialCountry, initialCity, true);
    country.onchange = async () => { await loadLocations(Number(country.value), 0); form.dispatchEvent(new Event('input', {bubbles: true})); };
    city.onchange = async () => { await loadLocations(Number(country.value), Number(city.value)); form.dispatchEvent(new Event('input', {bubbles: true})); };
    form.querySelectorAll('input[name="Kisisel"]').forEach(radio => radio.onchange = () => {
      const personal = radio.value === '1' && radio.checked;
      form.querySelector('[data-field="FirmaAd"]')?.classList.toggle('hidden', personal);
      form.querySelector('[data-field="Ad"]')?.classList.toggle('hidden', !personal);
      form.querySelector('[data-field="Soyad"]')?.classList.toggle('hidden', !personal);
    });
    form.querySelector('input[name="Kisisel"]:checked')?.dispatchEvent(new Event('change'));
    form.querySelectorAll('[data-toggle-input]').forEach(button => button.onclick = () => {
      const hidden = button.nextElementSibling;
      hidden.value = hidden.value === '1' ? '0' : '1';
      button.textContent = hidden.value === '1' ? button.dataset.onLabel : button.dataset.offLabel;
      button.classList.toggle('bg-red-700', hidden.value === '1');
      button.classList.toggle('text-white', hidden.value === '1');
      form.dispatchEvent(new Event('input', {bubbles: true}));
    });
  }

  function openProductLookup(control) {
    const hidden = control.querySelector('input[type="hidden"]');
    const label = control.querySelector('[data-lookup-label]');
    const trigger = control.querySelector('[data-edit-lookup]');
    const parentTitle = control.closest('.desktop-window').querySelector('[data-window-title]').textContent;
    const dialog = document.createElement('dialog');
    dialog.className = 'product-lookup-dialog rounded-lg border border-slate-400 bg-white p-0 text-slate-900 shadow-2xl';
    dialog.setAttribute('aria-labelledby', 'product-lookup-title');
    dialog.innerHTML = `<div class="flex h-full flex-col"><header class="flex shrink-0 items-center gap-3 border-b border-slate-300 bg-slate-100 p-3"><div class="min-w-0 flex-1"><h2 id="product-lookup-title" class="font-semibold">${escapeHtml(control.dataset.fieldName)} — Seçim</h2><p class="truncate text-xs text-slate-500">${escapeHtml(parentTitle)}</p></div><button type="button" class="toolbar-button" data-cancel aria-label="Kapat">×</button></header><div class="shrink-0 p-3"><label class="text-sm">İsim veya ID ile filtrele<input type="search" class="form-input mt-1" data-search autocomplete="off"></label></div><div class="min-h-0 flex-1 overflow-auto border-y border-slate-200 p-2" data-options></div><p class="shrink-0 px-3 py-2 text-xs text-slate-500" role="status" aria-live="polite" data-status></p><footer class="flex shrink-0 flex-wrap items-center gap-2 p-3"><button type="button" class="toolbar-button" data-prev>← Önceki</button><button type="button" class="toolbar-button" data-next>Sonraki →</button><div class="ml-auto flex gap-2"><button type="button" class="toolbar-button" data-cancel>Vazgeç</button><button type="button" class="toolbar-button" data-choose disabled>Seç</button></div></footer></div>`;
    const search = dialog.querySelector('[data-search]');
    const options = dialog.querySelector('[data-options]');
    const status = dialog.querySelector('[data-status]');
    const choose = dialog.querySelector('[data-choose]');
    const previous = dialog.querySelector('[data-prev]');
    const next = dialog.querySelector('[data-next]');
    let page = 1, selected = null, requestVersion = 0, timer, controller;
    const load = async () => {
      const version = ++requestVersion;
      controller?.abort();
      controller = new AbortController();
      selected = null; choose.disabled = true; previous.disabled = true; next.disabled = true;
      options.textContent = 'Yükleniyor…'; status.textContent = '';
      try {
        const data = await api(`?action=lookup&table=${encodeURIComponent(control.dataset.target)}&label=${encodeURIComponent(control.dataset.label)}&q=${encodeURIComponent(search.value.trim())}&page=${page}`, {signal:controller.signal});
        if (!dialog.open || version !== requestVersion) return;
        const items = [...(control.dataset.nullable === 'true' ? [{ID:'', label:'Seçilmedi'}] : []), ...data.options];
        options.innerHTML = items.map((item, index) => `<label class="flex cursor-pointer items-center gap-3 rounded border-b border-slate-100 p-3 text-sm hover:bg-blue-50"><input type="radio" name="product-lookup-choice" value="${index}" ${String(item.ID) === hidden.value ? 'checked' : ''}><span>${escapeHtml(item.label || `#${item.ID}`)}</span>${item.ID !== '' ? `<span class="ml-auto text-xs text-slate-500">#${escapeHtml(item.ID)}</span>` : ''}</label>`).join('') || '<p class="p-3 text-sm text-slate-500">Sonuç yok.</p>';
        const checked = options.querySelector('input:checked');
        if (checked) { selected = items[Number(checked.value)]; choose.disabled = false; }
        options.querySelectorAll('input').forEach(input => input.onchange = () => { selected = items[Number(input.value)]; choose.disabled = false; });
        previous.disabled = page <= 1; next.disabled = !data.has_more;
        status.textContent = `Sayfa ${page} · ${data.options.length} seçenek`;
      } catch (error) {
        if (version !== requestVersion || !dialog.open || error.name === 'AbortError') return;
        options.textContent = 'Liste yüklenemedi.'; status.textContent = error.message;
        previous.disabled = page <= 1;
      }
    };
    search.oninput = () => {
      clearTimeout(timer); controller?.abort(); ++requestVersion;
      selected = null; choose.disabled = true; previous.disabled = true; next.disabled = true;
      options.textContent = 'Yükleniyor…'; page = 1;
      timer = setTimeout(load, 250);
    };
    previous.onclick = () => { page--; load(); };
    next.onclick = () => { page++; load(); };
    choose.onclick = () => {
      if (!selected) return;
      const changed = hidden.value !== String(selected.ID);
      hidden.value = String(selected.ID);
      label.textContent = selected.label || (selected.ID === '' ? 'Seçilmedi' : `#${selected.ID}`);
      if (changed) hidden.dispatchEvent(new Event('input', {bubbles:true}));
      dialog.close();
    };
    dialog.querySelectorAll('[data-cancel]').forEach(button => button.onclick = () => dialog.close());
    dialog.addEventListener('close', () => {
      clearTimeout(timer); controller?.abort(); ++requestVersion;
      dialog.remove(); trigger.focus();
    }, {once:true});
    document.body.append(dialog);
    dialog.showModal();
    search.focus();
    load();
  }

  async function initializeRelations(container) {
    container.querySelectorAll('[data-product-lookup]').forEach(async control => {
      const hidden = control.querySelector('input[type="hidden"]');
      const label = control.querySelector('[data-lookup-label]');
      const initialValue = hidden.value;
      control.querySelector('[data-edit-lookup]').onclick = () => openProductLookup(control);
      if (!initialValue || Number(initialValue) === 0) return;
      try {
        const data = await api(`?action=lookup&table=${encodeURIComponent(control.dataset.target)}&label=${encodeURIComponent(control.dataset.label)}&id=${encodeURIComponent(initialValue)}`);
        if (hidden.value === initialValue) label.textContent = data.options[0]?.label || `#${initialValue} — ${control.dataset.missing}`;
      } catch (error) {
        if (hidden.value === initialValue) label.textContent = `#${initialValue} — ${error.message}`;
      }
    });
    container.querySelectorAll('[data-relation]').forEach(initializeLookup);
  }

  let lookupSequence = 0;
  function initializeLookup(control) {
    const input = control.querySelector('[data-relation-search]');
    const hidden = control.querySelector('input[type="hidden"]');
    const toggle = control.querySelector('[data-lookup-toggle]');
    const list = control.querySelector('[data-options]');
    let nativePopover = typeof list.showPopover === 'function' && typeof list.hidePopover === 'function';
    if (nativePopover) list.setAttribute('popover', 'manual');
    const url = '?action=lookup&table=' + encodeURIComponent(control.dataset.target) + '&label=' + encodeURIComponent(control.dataset.label);
    list.id = 'lookup-' + (++lookupSequence);
    input.setAttribute('aria-controls', list.id);
    let display = '', editing = false, opened = false, request = 0, timer, active = -1;
    const label = item => '#' + item.ID + ' — ' + (String(item.label ?? '').trim() || 'Adsız kayıt');

    function restore() {
      input.value = display;
      input.title = display;
      input.placeholder = 'Seçilmedi';
      input.setCustomValidity('');
      editing = false;
    }

    function close() {
      clearTimeout(timer);
      request++;
      opened = false;
      if (nativePopover && !list.hidden) {
        try { list.hidePopover(); }
        catch {
          nativePopover = false;
          list.removeAttribute('popover');
        }
      }
      list.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      restore();
    }

    function choose(item) {
      hidden.value = item ? String(item.ID) : control.dataset.empty;
      display = item ? label(item) : '';
      close();
      hidden.dispatchEvent(new Event('input', {bubbles:true}));
      hidden.dispatchEvent(new Event('change', {bubbles:true}));
    }
    control.addEventListener('lookup-select', event => choose(event.detail));

    function position() {
      const rect = input.getBoundingClientRect();
      const below = window.innerHeight - rect.bottom;
      const above = below < 215 && rect.top > below;
      Object.assign(list.style, {
        width:rect.width + 'px', left:rect.left + 'px',
        top:above ? 'auto' : (rect.bottom + 3) + 'px',
        bottom:above ? (window.innerHeight - rect.top + 3) + 'px' : 'auto',
        maxHeight:Math.min(240, Math.max(60, (above ? rect.top : below) - 8)) + 'px'
      });
    }
    function highlight(index) {
      const items = list.querySelectorAll('[role=option]');
      if (!items.length) return;
      active = Math.max(0, Math.min(index, items.length - 1));
      items.forEach((option,i) => option.classList.toggle('bg-blue-100', i === active));
      input.setAttribute('aria-activedescendant', items[active].id);
      items[active].scrollIntoView({block:'nearest'});
    }
    function show(items) {
      list.replaceChildren();
      const choices = [...items, null];
      if (!items.length) list.textContent = 'Eşleşme yok.';
      choices.forEach((item,i) => {
        const option = document.createElement('button');
        option.type = 'button';
        option.tabIndex = -1;
        option.id = list.id + '-' + i;
        option.setAttribute('role','option');
        const selected = item ? String(item.ID) === hidden.value : !Number(hidden.value);
        option.setAttribute('aria-selected', String(selected));
        option.className = 'block w-full px-3 py-2 text-left text-sm hover:bg-blue-50';
        option.textContent = (selected ? '✓ ' : '') + (item ? label(item) : 'Seçimi temizle');
        option.onclick = () => choose(item);
        list.append(option);
      });
      list.scrollTop = 0;
    }
    function search(delay = 0) {
      const version = ++request;
      clearTimeout(timer);
      active = -1;
      input.removeAttribute('aria-activedescendant');
      input.setAttribute('aria-expanded','true');
      input.placeholder = 'İsim veya ID ara…';
      list.textContent = 'Yükleniyor…';
      position();
      if (!opened) {
        opened = true;
        list.hidden = false;
        if (nativePopover) {
          try { list.showPopover(); }
          catch {
            // Keep the positioned list usable if native popovers are unavailable.
            nativePopover = false;
            list.removeAttribute('popover');
          }
        }
      }
      const term = editing ? input.value.trim().replace(/^#/, '') : '';
      timer = setTimeout(async () => {
        try {
          const data = await api(url + '&q=' + encodeURIComponent(term));
          if (version === request) show(data.options);
        } catch (error) {
          if (version === request) list.textContent = error.message;
        }
      }, delay);
    }

    list.onmousedown = event => event.preventDefault();
    toggle.onmousedown = event => event.preventDefault();
    toggle.onclick = () => {
      if (opened) close();
      else if (document.activeElement === input) search();
      else input.focus();
    };
    input.onfocus = () => { input.select(); search(); };
    input.onclick = () => { if (!opened) search(); if (!editing) input.select(); };
    input.oninput = () => {
      editing = true;
      input.setCustomValidity('Listeden bir kayıt seçin veya Esc ile geri dönün.');
      search(220);
    };
    input.onblur = close;
    input.onkeydown = event => {
      if (event.key === 'Escape' && opened) {
        event.preventDefault(); event.stopPropagation(); close();
      } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        if (!opened) search();
        else highlight(active + (event.key === 'ArrowDown' ? 1 : -1));
      } else if (event.key === 'Enter' && opened) {
        event.preventDefault();
        if (active >= 0) list.querySelectorAll('[role=option]')[active]?.click();
      }
    };
    control.closest('form')?.addEventListener('scroll', event => {
      if (opened && event.target.contains(control)) close();
    }, true);
    const initial = hidden.value;
    if (Number(initial) > 0) {
      input.placeholder = 'Yükleniyor…';
      api(url + '&id=' + encodeURIComponent(initial)).then(data => {
        if (hidden.value !== initial) return;
        display = data.options.length ? label(data.options[0]) : 'Eşleşme yok (#' + initial + ')';
        if (!editing) { restore(); if (opened) input.select(); }
      }).catch(() => {
        if (hidden.value !== initial) return;
        display = 'Yüklenemedi (#' + initial + ')';
        if (!editing) restore();
      });
    }
  }

  async function openEditor(table, label, id, parentWin, restoreOptions = {}) {
    if (table === 'faturabaslik') return openNewInvoice(parentWin, null, id);
    const key = restoreOptions.key || (id ? `edit:${table}:${id}` : `new:${table}:${Date.now()}`);
    const win = createWindow(key, `${id ? 'Düzenle' : 'Yeni'} — ${label}`, 820, 680);
    if (win.loaded) return win;
    win.loaded = true;
    win.kind = 'editor';
    win.state = {table, label, id: id || null, parentKey: parentWin?.key || restoreOptions.parentKey || null};
    scheduleSaveOpenWindows();
    try {
      const [metadata, recordData] = await Promise.all([api(`?action=metadata&table=${encodeURIComponent(table)}`), id ? api(`?action=record&table=${encodeURIComponent(table)}&id=${id}`) : Promise.resolve({record: {}})]);
      const record = id ? recordData.record : {...recordData.record, ...(restoreOptions.initialRecord || {})};
      const fields = metadata.fields.filter(field => (id && table !== 'kasa') || !/auto_increment/i.test(field.extra))
        .map(field => editorField(field, record[field.name], table)).join('');
      const deleteButton = id && ['adresdefteri', 'asp_urun'].includes(table) ? '<button class="toolbar-button bg-red-600 text-white hover:bg-red-700" type="button" data-delete-record>⌫ Sil</button>' : '';
      const editorActions = id && table === 'adresdefteri' ? (metadata.row_actions || []).map((action, index) => {
        const value = action.value === 'ID' ? id : record[action.value];
        return value !== null && value !== '' && String(value) !== '0' ? {...action, value, index} : null;
      }).filter(Boolean) : [];
      const shortcutBar = editorActions.length ? `<div class="flex shrink-0 items-center gap-2 overflow-x-auto border-b border-slate-300 bg-blue-50 px-2 py-1.5"><span class="shrink-0 text-xs font-semibold text-blue-800">Bağlantılar</span>${editorActions.map((action, index) => `<button class="toolbar-button h-8 shrink-0" type="button" data-editor-shortcut="${index}">${escapeHtml(action.label)}</button>`).join('')}</div>` : '';
      win.body.innerHTML = `<form class="flex h-full flex-col" data-editor><div class="flex shrink-0 items-center gap-2 border-b border-slate-300 bg-slate-200 p-2"><button class="toolbar-button bg-blue-600 text-white hover:bg-blue-700" type="submit">✓ Kaydet</button><button class="toolbar-button" type="button" data-close>İptal</button>${deleteButton}${metadata.transactional ? '<span class="ml-auto rounded bg-amber-100 px-2 py-1 text-xs text-amber-800">İşlem tablosu: dikkatli düzenleyin</span>' : ''}</div>${shortcutBar}<div class="min-h-0 flex-1 overflow-auto p-4"><div class="grid grid-cols-1 gap-4 md:grid-cols-2">${fields}</div></div></form>`;
      const form = win.body.querySelector('form');
      await initializeRelations(form);
      if (table === 'adresdefteri') await initializeCariEditor(form);
      if (table === 'asp_urun' && permissions.has('table:asp_urun')) {
        const toolbar = form.querySelector('[data-close]').parentElement;
        toolbar.classList.add('book-editor-toolbar');
        if (id) {
          const sales = document.createElement('button');
          sales.type = 'button';
          sales.className = 'toolbar-button';
          sales.textContent = 'Satış Geçmişi';
          sales.onclick = () => openReport('product_sales', id, 'Satış Geçmişi', {
            title:record.kitapadi, lookup:{table:'asp_urun',label:'kitapadi',id}
          });
          toolbar.append(sales);
        }
        if (recordData.cover) toolbar.insertAdjacentHTML('beforeend',bookCover(recordData.cover,'card'));
        toolbar.insertAdjacentHTML('beforeend', '<button type="submit" class="toolbar-button text-blue-700" data-sync-book>↻ Paraşüt’e Ekle / Eşitle</button>');
      }
      form.addEventListener('input', () => win.dirty = true);
      form.querySelector('[data-close]').onclick = () => closeWindow(win);
      if (form.querySelector('[data-delete-record]')) form.querySelector('[data-delete-record]').onclick = () => requestCascadeDelete(table, id, win);
      form.querySelectorAll('[data-editor-shortcut]').forEach(button => button.onclick = async () => {
        const action = editorActions[Number(button.dataset.editorShortcut)];
        const title = String(record.FirmaAd || `${record.Ad || ''} ${record.Soyad || ''}`.trim() || `Kayıt #${id}`);
        const titleLookup = action.title_lookup ? {...action.title_lookup, id:action.value} : null;
        const context = titleLookup ? await resolveStoredRelationshipContext(titleLookup) : {title, lookup:null};
        if (action.report) openReport(action.report, action.value, action.label, context);
        else if (action.target === 'faturabaslik' && action.filter === 'ID') openInvoice(action.value);
        else openTable(action.target, action.label, {column:action.filter, value:action.value}, context);
      });
      form.onsubmit = async event => {
        event.preventDefault();
        const sync = event.submitter?.hasAttribute('data-sync-book');
        if (sync && !confirm('Ürün yerel olarak kaydedilecek. Paraşüt’te eşleşen kartın adı ve satış fiyatı güncellenecek. Eşleşme yoksa yeni kart açılacak (KDV %0, birim Adet). Devam edilsin mi?')) return;
        const button = form.querySelector('[type="submit"]'); button.disabled = true; button.textContent = 'Kaydediliyor…';
        const payload = editorValues(form);
        if (table === 'asp_urun') form.inert = true;
        if (id) payload.ID = id;
        try {
          const data = await api(`?action=save&table=${encodeURIComponent(table)}`, {method: 'POST', body: JSON.stringify({record: payload})});
          win.dirty = false;
          if (!sync) toast(`Kayıt #${data.id} kaydedildi.`);
          if (restoreOptions.onSaved) restoreOptions.onSaved(data);
          if (table === 'kasa') refreshPaymentWindows(parentWin);
          if (parentWin?.kind === 'invoice') loadInvoice(parentWin);
          else if (parentWin) loadGrid(parentWin);
          if (sync) {
            button.textContent = 'Eşitleniyor…';
            try {
              const result = await parasutApi('sync_book', {id:Number(data.id)});
              toast(`Ürün kaydedildi. Paraşüt kartı #${result.remote_id} ${result.action === 'created' ? 'oluşturuldu' : 'güncellendi'}.`);
            } catch (error) {
              toast(`Ürün #${data.id} yerel olarak kaydedildi. Paraşüt eşitlemesi tamamlanamadı. ${error.message}`, 'error');
              if (!id && win.el.isConnected) {
                closeWindow(win);
                await openEditor(table, label, Number(data.id), parentWin);
              }
              return;
            }
          }
          closeWindow(win);
        } catch (error) { toast(error.message, 'error'); }
        finally {
          form.inert = false;
          button.disabled = false;
          button.textContent = '✓ Kaydet';
        }
      };
    } catch (error) { win.body.innerHTML = `<div class="p-8 text-center text-red-700">${escapeHtml(error.message)}</div>`; }
    return win;
  }

  function applyStoredWindowLayout(win, descriptor) {
    const geometry = descriptor.geometry || {};
    const fittedGeometry = fitRectInsideDesktop(geometry, windowGeometry(win));
    const restoreRect = fitRectInsideDesktop(descriptor.restoreRect || geometry, fittedGeometry);
    win.restoreRect = restoreRect;
    win.maximized = false;
    Object.assign(win.el.style, fittedGeometry);
    if (descriptor.maximized) {
      Object.assign(win.el.style, restoreRect);
      maximizeWindow(win);
    }
    if (descriptor.minimized) minimizeWindow(win);
  }

  async function openCurrencySettings(restoredState = null) {
    const win = createWindow('settings:currency', 'Para Birimi Ayarı', 520, 300);
    if (win.loaded) return win;
    win.loaded = true;
    win.kind = 'settings';
    win.state = {...(restoredState || {}), section: 'currency'};
    scheduleSaveOpenWindows();
    try {
      const data = await api('?action=settings&section=currency');
      const options = data.options.map(item => `<option value="${escapeHtml(item.value)}" ${item.value === data.currency ? 'selected' : ''}>${escapeHtml(item.label)}</option>`).join('');
      win.body.innerHTML = `<form class="flex h-full flex-col" data-settings-form><div class="flex-1 space-y-4 overflow-auto p-6"><div><h2 class="text-lg font-semibold text-slate-800">Varsayılan para birimi</h2><p class="mt-1 text-sm text-slate-500">Uygulamadaki tüm finansal işlemler için tek bir para birimi kullanılır.</p></div><label class="block"><span class="mb-1 block text-sm font-medium text-slate-700">Para birimi</span><select name="currency" class="form-input">${options}</select></label></div><div class="flex shrink-0 justify-end gap-2 border-t border-slate-300 bg-slate-100 p-3"><button type="button" class="toolbar-button" data-cancel>Vazgeç</button><button type="submit" class="rounded bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">Kaydet</button></div></form>`;
      const form = win.body.querySelector('[data-settings-form]');
      form.querySelector('[data-cancel]').onclick = () => closeWindow(win);
      form.onsubmit = async event => {
        event.preventDefault();
        const submit = form.querySelector('[type="submit"]');
        submit.disabled = true;
        try {
          const result = await api('?action=save_settings', {method: 'POST', body: JSON.stringify({section: 'currency', currency: form.elements.currency.value})});
          toast(`Varsayılan para birimi ${result.currency} olarak kaydedildi.`);
        } catch (error) {
          toast(error.message, 'error');
        } finally {
          submit.disabled = false;
        }
      };
    } catch (error) {
      win.body.innerHTML = `<div class="p-8 text-center text-red-700">${escapeHtml(error.message)}</div>`;
    }
    return win;
  }

  const productionInput = (name, definition, value) => {
    const label = escapeHtml(definition.label || name);
    const common = `name="${escapeHtml(name)}" data-production-field="${escapeHtml(name)}"`;
    let control = '';
    if (definition.type === 'boolean') {
      control = `<label class="flex h-9 items-center gap-2 rounded border border-slate-300 bg-white px-3"><input type="checkbox" ${common} value="1" ${Number(value) !== 0 ? 'checked' : ''}><span class="text-sm">Evet / Açık</span></label>`;
    } else if (definition.type === 'select') {
      const options = [''].concat(definition.options || []).map(option => `<option value="${escapeHtml(option)}" ${String(value ?? '') === option ? 'selected' : ''}>${escapeHtml(option || '— Seçiniz —')}</option>`).join('');
      control = `<select ${common} class="form-input">${options}</select>`;
    } else if (definition.type === 'textarea') {
      control = `<textarea ${common} class="form-input min-h-24">${escapeHtml(value ?? '')}</textarea>`;
    } else {
      const type = definition.type === 'money' || definition.type === 'number' ? 'number' : definition.type === 'email' ? 'email' : definition.type === 'date' ? 'date' : 'text';
      const step = definition.type === 'money' ? ' step="0.01"' : definition.type === 'number' ? ' step="1"' : '';
      const shown = definition.type === 'date' && value ? String(value).slice(0, 10) : value ?? '';
      control = `<input ${common} type="${type}"${step} value="${escapeHtml(shown)}" class="form-input" ${definition.required ? 'required' : ''}>`;
    }
    return `<label class="block ${definition.type === 'textarea' ? 'md:col-span-2' : ''}"><span class="mb-1 block text-xs font-semibold text-slate-600">${label}${definition.required ? ' <span class="text-red-500">*</span>' : ''}</span>${control}</label>`;
  };

  async function openProductionReport(report, label, restoredState = null) {
    const win = createWindow(`production-report:${report}`, label, 1240, 760);
    if (win.loaded) return win;
    win.loaded = true;
    win.kind = 'production_report';
    win.state = {...{page:1,perPage:250,sort:'',dir:'asc',grouping:'monthly',preset:'this_year',start:'',end:'',chartExpanded:false}, ...(restoredState || {}), report, label};
    scheduleSaveOpenWindows();
    win.body.innerHTML = `<div class="flex h-full flex-col"><div class="flex shrink-0 flex-wrap items-center gap-2 border-b border-slate-300 bg-slate-200 p-2"><button class="toolbar-button" data-refresh>↻ Yenile</button><label class="text-xs text-slate-600">Görünüm <select class="rounded border border-slate-300 bg-white px-2 py-2 text-xs" data-grouping><option value="monthly">Aylık</option><option value="yearly">Yıllık</option></select></label><label class="text-xs text-slate-600">Aralık <select class="rounded border border-slate-300 bg-white px-2 py-2 text-xs" data-preset><option value="current_month">Bu ay</option><option value="last_month">Geçen ay</option><option value="last_3_months">Son 3 ay</option><option value="this_year">Bu yıl</option><option value="last_year">Geçen yıl</option><option value="custom">Serbest aralık</option></select></label><label class="hidden text-xs text-slate-600" data-custom-date>Başlangıç <input class="rounded border border-slate-300 bg-white px-2 py-1.5 text-xs" type="date" data-start></label><label class="hidden text-xs text-slate-600" data-custom-date>Bitiş <input class="rounded border border-slate-300 bg-white px-2 py-1.5 text-xs" type="date" data-end></label><span class="rounded-full border border-blue-300 bg-blue-50 px-3 py-1 text-xs text-blue-800" data-range-label></span><div class="ml-auto flex gap-2"><button class="toolbar-button" data-chart-toggle>▾ Grafiği göster</button><button class="toolbar-button" data-export>⇩ Excel</button><button class="toolbar-button" data-print>▧ Yazdır / PDF</button></div></div><div class="hidden shrink-0 border-b border-slate-300 bg-white" data-chart></div><div class="min-h-0 flex-1 overflow-auto bg-white" data-grid></div><div class="flex h-11 shrink-0 items-center gap-3 border-t border-slate-300 bg-slate-100 px-3 text-sm"><span data-summary class="whitespace-nowrap text-slate-500"></span><label class="flex items-center gap-1 whitespace-nowrap text-xs text-slate-600">Satır <select data-per-page class="rounded border border-slate-300 bg-white px-2 py-1 text-xs"><option value="50">50</option><option value="100">100</option><option value="250">250</option><option value="500">500</option><option value="1000">1000</option></select></label><div class="ml-auto flex items-center gap-2"><button class="toolbar-button h-8" data-prev>←</button><span data-page></span><button class="toolbar-button h-8" data-next>→</button></div></div></div>`;
    const s = win.state;
    const grouping = win.body.querySelector('[data-grouping]');
    const preset = win.body.querySelector('[data-preset]');
    const start = win.body.querySelector('[data-start]');
    const end = win.body.querySelector('[data-end]');
    grouping.value=s.grouping; preset.value=s.preset; start.value=s.start; end.value=s.end;
    const toggleCustom=()=>win.body.querySelectorAll('[data-custom-date]').forEach(item=>item.classList.toggle('hidden',preset.value!=='custom'));
    toggleCustom();
    grouping.onchange=()=>{s.grouping=grouping.value;s.page=1;scheduleSaveOpenWindows();loadProductionReport(win);};
    preset.onchange=()=>{s.preset=preset.value;s.page=1;toggleCustom();if(s.preset!=='custom'){s.start='';s.end='';loadProductionReport(win);}scheduleSaveOpenWindows();};
    const customChanged=()=>{s.start=start.value;s.end=end.value;if(s.start&&s.end){s.page=1;scheduleSaveOpenWindows();loadProductionReport(win);}};
    start.onchange=customChanged;end.onchange=customChanged;
    win.body.querySelector('[data-refresh]').onclick=()=>loadProductionReport(win);
    win.body.querySelector('[data-chart-toggle]').onclick=()=>{s.chartExpanded=!s.chartExpanded;updateBusinessChartVisibility(win,Boolean(win.body.querySelector('[data-chart]').innerHTML));scheduleSaveOpenWindows();};
    initializeOutputButtons(win);
    win.body.querySelector('[data-per-page]').value=String(s.perPage);
    win.body.querySelector('[data-per-page]').onchange=event=>{s.perPage=Number(event.target.value);s.page=1;scheduleSaveOpenWindows();loadProductionReport(win);};
    win.body.querySelector('[data-prev]').onclick=()=>{if(s.page>1){s.page--;scheduleSaveOpenWindows();loadProductionReport(win);}};
    win.body.querySelector('[data-next]').onclick=()=>{if(s.page<(s.pages||1)){s.page++;scheduleSaveOpenWindows();loadProductionReport(win);}};
    await loadProductionReport(win);
    return win;
  }

  async function loadProductionReport(win) {
    const grid=win.body.querySelector('[data-grid]');
    grid.innerHTML='<div class="p-8 text-center text-sm text-slate-500">Rapor hazırlanıyor…</div>';
    try {
      const s=win.state;
      const data=await productionApi(dataUrlForWindow(win,s.page,s.perPage));
      s.pages=data.pages;s.perPage=data.per_page;s.sort=data.sort;s.dir=data.dir;s.preset=data.range.preset;s.start=data.range.start;s.end=data.range.end;
      updateWindowTitle(win,`${data.title} — ${data.range.start} / ${data.range.end}`);
      win.body.querySelector('[data-range-label]').textContent=`${data.range.start} → ${data.range.end}`;
      win.body.querySelector('[data-start]').value=s.start;win.body.querySelector('[data-end]').value=s.end;
      const numericColumns=new Set(data.columns.filter(column=>(data.rows||[]).some(row=>typeof row[column]==='number')));
      const header=data.columns.map(column=>`<th data-sort="${escapeHtml(column)}" class="sticky top-0 cursor-pointer whitespace-nowrap border-b border-r border-slate-300 bg-slate-200 px-3 py-2 ${numericColumns.has(column)?'text-right':'text-left'} text-xs font-semibold text-slate-700 hover:bg-slate-300">${escapeHtml(column)}${data.sort===column?(data.dir==='asc'?' ↑':' ↓'):''}</th>`).join('');
      const rows=data.rows.map(row=>`<tr class="border-b border-slate-200 hover:bg-blue-50">${data.columns.map(column=>{const numeric=typeof row[column]==='number';const value=numeric?reportNumber(row[column]):String(row[column]??'');return `<td class="max-w-80 truncate whitespace-nowrap border-r border-slate-100 px-3 py-2 text-xs${numeric?' text-right tabular-nums':''}" title="${escapeHtml(value)}">${escapeHtml(value)}</td>`;}).join('')}</tr>`).join('');
      grid.innerHTML=`<table class="min-w-full border-collapse"><thead><tr>${header}</tr></thead><tbody>${rows||`<tr><td colspan="${data.columns.length}" class="p-10 text-center text-sm text-slate-500">Seçilen aralıkta veri bulunamadı.</td></tr>`}</tbody>${reportTotalsFooter(data)}</table>`;
      grid.querySelectorAll('th[data-sort]').forEach(th=>th.onclick=()=>{const name=th.dataset.sort;s.dir=s.sort===name&&s.dir==='asc'?'desc':'asc';s.sort=name;s.page=1;scheduleSaveOpenWindows();loadProductionReport(win);});
      const hasChart=renderBusinessChart(win.body.querySelector('[data-chart]'),data);
      updateBusinessChartVisibility(win,hasChart);
      const first=data.total===0?0:(data.page-1)*data.per_page+1,last=data.total===0?0:first+data.rows.length-1;
      win.body.querySelector('[data-summary]').textContent=`${first.toLocaleString('tr-TR')}–${last.toLocaleString('tr-TR')} / ${data.total.toLocaleString('tr-TR')} satır`;
      win.body.querySelector('[data-page]').textContent=`${data.page} / ${data.pages}`;
      win.body.querySelector('[data-per-page]').value=String(data.per_page);
      win.body.querySelector('[data-prev]').disabled=data.page<=1;win.body.querySelector('[data-next]').disabled=data.page>=data.pages;
    } catch(error){grid.innerHTML=`<div class="p-8 text-center text-sm text-red-700">${escapeHtml(error.message)}</div>`;updateBusinessChartVisibility(win,false);}
  }

  async function submissionsApi(action, values = null) {
    const response = await fetch(`submissions_api.php?action=${action}`, {
      cache: 'no-store', method: values ? 'POST' : 'GET',
      headers: values ? {'Content-Type':'application/json', 'X-CSRF-Token':csrf} : {},
      ...(values ? {body: JSON.stringify(values)} : {})
    });
    const data = await response.json().catch(() => ({error:'Geçersiz başvuru sunucu yanıtı.'}));
    if (response.status === 401) location.reload();
    if (!response.ok) throw new Error(data.error || 'Başvurular yüklenemedi.');
    return data;
  }

  async function refreshSubmissionCounts() {
    try {
      const data = await submissionsApi('forms');
      document.querySelectorAll('[data-open-submissions]').forEach(button => {
        const form = data.forms.find(form => String(form.id) === button.dataset.openSubmissions);
        button.textContent = button.dataset.label + (form && Number(form.unread) > 0 ? ` (${form.unread})` : '');
        button.style.display = form && Number(form.total) > 0 ? '' : 'none';
        button.title = form ? '' : 'Bu forma erişim artık mevcut değil.';
      });
    } catch (error) {
      document.querySelectorAll('[data-open-submissions]').forEach(button => {
        button.textContent = `${button.dataset.label} (?)`;
        button.title = error.message;
      });
    }
  }

  async function openSubmissions(form, label, restoredState = null) {
    const win = createWindow(`submissions:${form}`, label, 1150, 680);
    if (win.loaded) return win;
    win.loaded = true; win.kind = 'submissions';
    win.state = {page:1, filter:'', ...restoredState, form, label};
    win.body.innerHTML = `<div class="flex h-full flex-col"><div class="flex shrink-0 items-center gap-3 border-b border-slate-300 bg-slate-200 p-2"><button class="toolbar-button" data-refresh>↻ Yenile</button><label class="text-xs">Durum <select data-filter class="rounded border border-slate-300 p-2"><option value="">Tümü</option><option value="unread">Okunmamış</option><option value="read">Okunmuş</option><option value="trash">Çöp kutusu</option></select></label><span class="text-xs text-slate-600">Çift tıklayarak veya + menüsünden açın. Kalın yazılar okunmamış başvurulardır.</span></div><div data-grid class="min-h-0 flex-1 overflow-auto bg-white"></div><div class="flex shrink-0 items-center gap-3 border-t border-slate-300 p-2 text-xs"><span data-status role="status"></span><div class="ml-auto flex items-center gap-2"><button class="toolbar-button" data-prev>←</button><span data-page></span><button class="toolbar-button" data-next>→</button></div></div>`;
    win.body.querySelector('[data-filter]').value = win.state.filter;
    win.body.querySelector('[data-filter]').onchange = e => { win.state.filter=e.target.value; win.state.page=1; loadSubmissions(win); };
    win.body.querySelector('[data-refresh]').onclick = () => { loadSubmissions(win); refreshSubmissionCounts(); };
    win.body.querySelector('[data-prev]').onclick = () => { if(win.state.page>1) {win.state.page--;loadSubmissions(win);} };
    win.body.querySelector('[data-next]').onclick = () => { if(win.state.page<win.state.pages) {win.state.page++;loadSubmissions(win);} };
    await loadSubmissions(win);
    return win;
  }

  async function loadSubmissions(win) {
    const generation = win.submissionGeneration = (win.submissionGeneration || 0) + 1;
    const status = win.body.querySelector('[data-status]');
    status.textContent = 'Yükleniyor…';
    win.body.querySelector('[data-prev]').disabled = win.body.querySelector('[data-next]').disabled = true;
    try {
      const s=win.state;
      const data=await submissionsApi('list&'+new URLSearchParams({form:s.form,page:s.page,filter:s.filter}));
      if (generation !== win.submissionGeneration) return;
      s.page=data.page; s.pages=data.pages;
      const grid=win.body.querySelector('[data-grid]');
      closeRelationMenu();
      grid.innerHTML=`<table class="w-full text-left text-xs"><thead class="sticky top-0 bg-slate-100"><tr><th class="w-4 border-b border-r px-2 py-2" aria-label="Başvuru seçenekleri"></th>${['Tarih (UTC)','Başvuru','Ekler'].map(label=>`<th class="border-b p-3">${label}</th>`).join('')}</tr></thead><tbody>${data.rows.map(row=>`<tr data-submission="${Number(row.id)}" class="border-b cursor-pointer hover:bg-blue-100 ${row.read_at ? '' : 'font-bold bg-blue-50'}"><td class="w-4 border-r border-slate-200 bg-slate-50 px-2 py-1"><button type="button" data-submission-menu aria-label="Başvuru seçenekleri" aria-haspopup="true" class="w-full select-none rounded border border-slate-300 bg-white px-2 py-1 text-center font-medium text-blue-700 hover:bg-blue-50">+</button></td><td class="whitespace-nowrap p-3">${escapeHtml(row.created_at)}</td><td class="p-3"><div class="break-words">${escapeHtml(row.summary)}</div>${row.preview ? `<p class="submission-body-preview">${escapeHtml(row.preview)}</p>` : ''}</td><td class="whitespace-nowrap p-3">${Number(row.attachments) ? Number(row.attachments)+' dosya' : '—'}</td></tr>`).join('') || '<tr><td colspan="4" class="p-8 text-center text-slate-500">Başvuru bulunamadı.</td></tr>'}</tbody></table>`;
      grid.querySelectorAll('[data-submission]').forEach(row=>{
        const id=Number(row.dataset.submission);
        row.ondblclick=e=>{if(!e.target.closest('button,a'))openSubmission(id, s.form);};
        const trigger=row.querySelector('[data-submission-menu]');
        trigger.onclick=event=>{
          event.preventDefault(); event.stopPropagation();
          const items=[{action:{label:'Başvuruyu Aç'}, command:'open'}];
          if(s.filter==='trash') items.push({action:{label:'Geri yükle'},command:'restore'},{action:{label:'Kalıcı sil'},command:'purge'});
          openRelationMenu(trigger,items,item=>{
            if(item.command==='open')openSubmission(id,s.form);
            else submissionAction(item.command,id,trigger);
          });
        };
      });
      grid.onscroll=closeRelationMenu;
      status.textContent=`${data.total} başvuru`;
      win.body.querySelector('[data-page]').textContent=`${data.page} / ${data.pages}`;
      win.body.querySelector('[data-prev]').disabled=data.page<=1;
      win.body.querySelector('[data-next]').disabled=data.page>=data.pages;
      scheduleSaveOpenWindows();
    } catch(error) { if(generation===win.submissionGeneration) status.textContent=error.message; }
  }

  async function refreshSubmissionWindows() {
    await Promise.all([refreshSubmissionCounts(), ...[...windows.values()].filter(win=>win.kind==='submissions').map(loadSubmissions)]);
  }

  async function submissionAction(action, id, button) {
    if (action === 'purge' && !confirm('Bu başvuru ve yüklenen ekleri kalıcı olarak silinecek. Bu işlem geri alınamaz. Devam edilsin mi?')) return;
    button.disabled = true;
    try {
      await submissionsApi(action, {id, ...(action === 'read' ? {read:false} : {})});
      const detail = windows.get(`submission:${id}`);
      if (detail) closeWindow(detail);
      await refreshSubmissionWindows();
      toast(({read:'Başvuru okunmamış olarak işaretlendi.',trash:'Başvuru çöp kutusuna taşındı.',restore:'Başvuru geri yüklendi.',purge:'Başvuru kalıcı olarak silindi.'})[action]);
    } catch(error) { toast(error.message,'error'); }
    finally { button.disabled = false; }
  }

  async function openSubmission(id, form) {
    const win=createWindow(`submission:${id}`,`Başvuru #${id}`,900,740,{relationship:true});
    if(win.opening) return;
    win.opening=true;
    try {
      const {submission:item}=await submissionsApi('open',{id});
      const trashed=Boolean(item.deleted_at);
      const valueText=value=>value && typeof value==='object' ? Object.values(value).map(valueText).join(', ') : String(value??'');
      const fileCards=item.files.map(file=>{
        const unavailable=Number(file.is_placeholder) || trashed;
        const extension=String(file.original_name).split('.').pop().slice(0,6).toUpperCase();
        return `<li class="submission-file"><span class="submission-file-icon">${escapeHtml(extension)}</span><div class="submission-file-info"><div class="submission-file-name">${escapeHtml(file.original_name)}</div><span class="submission-muted">${Number(file.is_placeholder) ? 'Dosya aktarılmamış' : trashed ? 'İndirmek için başvuruyu geri yükleyin' : Number(file.size) ? Math.ceil(Number(file.size)/1024)+' KB' : 'Ek dosya'}</span></div>${unavailable ? '' : `<a class="submission-download" href="submissions_api.php?action=download&id=${Number(file.id)}">İndir ↓</a>`}</li>`;
      }).join('');
      win.body.innerHTML=`<article class="submission-detail"><header class="submission-hero"><div class="submission-eyebrow">WEB SİTESİ BAŞVURUSU <span class="submission-badge ${trashed?'is-trash':''}">${trashed?'Çöp kutusunda':'Okundu'}</span></div><h2>${escapeHtml(item.title)}</h2><div class="submission-meta"><span>#${Number(item.id)}</span><span>${escapeHtml(item.created_at)} UTC</span></div><div class="submission-actions">${trashed ? '<button class="toolbar-button" data-detail-action="restore">↶ Geri yükle</button><button class="toolbar-button submission-danger" data-detail-action="purge">Kalıcı olarak sil</button>' : '<button class="toolbar-button" data-detail-action="read">✉ Okunmamış işaretle</button><button class="toolbar-button submission-danger" data-detail-action="trash">Çöp kutusuna taşı</button>'}</div></header><div class="submission-content">${trashed?'<div class="submission-trash-note">Bu başvuru çöp kutusunda. Geri yükleyebilir veya kalıcı olarak silebilirsiniz.</div>':''}<section class="submission-card"><h3>Başvuru bilgileri</h3><dl class="submission-detail-fields">${Object.entries(item.data).map(([label,value])=>`<div class="submission-detail-row"><dt>${escapeHtml(label)}</dt><dd>${escapeHtml(valueText(value)) || '<span class="submission-muted">—</span>'}</dd></div>`).join('')}</dl></section><section class="submission-card"><h3>Ekler <span class="submission-count">${item.files.length}</span></h3><ul class="submission-files">${fileCards || '<li class="submission-empty">Bu başvuruya dosya eklenmemiş.</li>'}</ul></section></div></article>`;
      win.body.querySelectorAll('[data-detail-action]').forEach(button=>button.onclick=()=>submissionAction(button.dataset.detailAction,id,button));
      await refreshSubmissionWindows();
    } catch(error) {win.body.innerHTML=`<div class="p-4 text-red-700">${escapeHtml(error.message)}</div>`;}
    finally {win.opening=false;}
  }

  document.querySelectorAll('[data-open-submissions]').forEach(button=>button.onclick=()=>openSubmissions(button.dataset.openSubmissions,button.dataset.label));
  if(document.querySelector('[data-open-submissions]')) {
    window.addEventListener('focus',refreshSubmissionCounts);
    setInterval(()=>{if(!document.hidden)refreshSubmissionCounts();},60000);
  }

  async function openProductionList(view = 'all', label = 'WebCin Projeleri', restoredState = null) {
    const win = createWindow(`production-list:${view}`, label, 1240, 720);
    if (win.loaded) return win;
    win.loaded = true;
    win.kind = 'production_list';
    win.state = {...{view, label, page: 1, perPage: 250, q: '', sort: 'ID', dir: 'desc'}, ...(restoredState || {}), view, label};
    scheduleSaveOpenWindows();
    win.body.innerHTML = `<div class="flex h-full flex-col"><div class="flex shrink-0 items-center gap-2 border-b border-slate-300 bg-slate-200 p-2"><button class="toolbar-button" data-new>＋ Yeni</button><button class="toolbar-button" data-refresh>↻ Yenile</button><button class="toolbar-button" data-export>⇩ Excel</button><button class="toolbar-button" data-print>▧ Yazdır / PDF</button><div class="ml-auto relative"><input class="form-input w-80 pr-9" data-search placeholder="Kitap, yazar, e-posta, ISBN veya sorumlu ara…"><span class="absolute right-3 top-2 text-slate-400">⌕</span></div></div><div class="min-h-0 flex-1 overflow-auto bg-white" data-grid></div><div class="flex h-11 shrink-0 items-center gap-3 border-t border-slate-300 bg-slate-100 px-3 text-sm"><span data-summary class="whitespace-nowrap text-slate-500"></span><label class="flex items-center gap-1 whitespace-nowrap text-xs text-slate-600">Satır <select data-per-page class="rounded border border-slate-300 bg-white px-2 py-1 text-xs"><option>50</option><option>100</option><option selected>250</option><option>500</option><option>1000</option></select></label><span class="text-xs text-blue-700">E-posta → Cari Kart → Ürün bağlantısı</span><div class="ml-auto flex items-center gap-2"><button class="toolbar-button h-8" data-prev>←</button><span data-page></span><button class="toolbar-button h-8" data-next>→</button></div></div></div>`;
    const search = win.body.querySelector('[data-search]');
    search.value = win.state.q;
    let timer;
    search.oninput = () => { clearTimeout(timer); timer = setTimeout(() => { win.state.q = search.value; win.state.page = 1; scheduleSaveOpenWindows(); loadProductionList(win); }, 300); };
    win.body.querySelector('[data-new]').hidden = !permissions.has('production:new');
    win.body.querySelector('[data-new]').onclick = () => openProductionProject(null);
    win.body.querySelector('[data-refresh]').onclick = () => loadProductionList(win);
    initializeOutputButtons(win);
    win.body.querySelector('[data-per-page]').onchange = event => { win.state.perPage = Number(event.target.value); win.state.page = 1; scheduleSaveOpenWindows(); loadProductionList(win); };
    win.body.querySelector('[data-prev]').onclick = () => { if (win.state.page > 1) { win.state.page--; scheduleSaveOpenWindows(); loadProductionList(win); } };
    win.body.querySelector('[data-next]').onclick = () => { if (win.state.page < (win.state.pages || 1)) { win.state.page++; scheduleSaveOpenWindows(); loadProductionList(win); } };
    await loadProductionList(win);
    return win;
  }

  async function loadProductionList(win) {
    const grid = win.body.querySelector('[data-grid]');
    grid.innerHTML = '<div class="p-8 text-center text-sm text-slate-500">WebCin kayıtları yükleniyor…</div>';
    try {
      const s = win.state;
      const data = await productionApi(dataUrlForWindow(win, s.page, s.perPage));
      s.pages = data.pages; s.perPage = data.per_page;
      const money = moneyColumnSet(data);
      const sortable = new Set(data.sortable_columns || []);
      const header = data.columns.map(column => `<th ${sortable.has(column) ? `data-sort="${escapeHtml(column)}"` : ''} class="sticky top-0 whitespace-nowrap border-b border-r border-slate-300 bg-slate-200 px-3 py-2 text-xs font-semibold text-slate-700 ${sortable.has(column) ? 'cursor-pointer hover:bg-slate-300' : ''} ${money.has(column) ? 'text-right' : 'text-left'}">${escapeHtml(column)}${data.sort === column ? (data.dir === 'asc' ? ' ↑' : ' ↓') : ''}</th>`).join('');
      const rows = data.rows.map((row, rowIndex) => `<tr data-production-id="${escapeHtml(row.ID)}" class="cursor-pointer border-b border-slate-200 hover:bg-blue-50"><td class="sticky left-0 z-10 w-4 border-r border-slate-200 bg-slate-50 px-2 py-1 text-xs"><button type="button" data-production-row-action="${rowIndex}" class="w-full select-none rounded border border-slate-300 bg-white px-2 py-1 text-center font-medium text-blue-700 hover:bg-blue-50">+</button></td>${data.columns.map(column => { const value = money.has(column) ? formatMoney(row[column], data.currency) : String(row[column] ?? ''); const state = (column === 'CariBaglantisi' || column === 'UrunBaglantisi') && Number(row[column]) === 0 ? ' text-red-700' : ''; return `<td class="max-w-72 truncate whitespace-nowrap border-r border-slate-100 px-3 py-2 text-xs${money.has(column) ? ' text-right tabular-nums' : ''}${state}" title="${escapeHtml(value)}">${escapeHtml(value)}</td>`; }).join('')}</tr>`).join('');
      grid.innerHTML = `<table class="min-w-full border-collapse"><thead><tr><th class="sticky left-0 top-0 z-30 border-b border-r border-slate-300 bg-slate-200 px-2 py-2 text-left text-xs font-semibold"></th>${header}</tr></thead><tbody>${rows || `<tr><td colspan="${data.columns.length + 1}" class="p-10 text-center text-sm text-slate-500">WebCin kaydı bulunamadı.</td></tr>`}</tbody></table>`;
      grid.querySelectorAll('[data-sort]').forEach(th => th.onclick = () => { const name = th.dataset.sort; s.dir = s.sort === name && s.dir === 'asc' ? 'desc' : 'asc'; s.sort = name; s.page = 1; scheduleSaveOpenWindows(); loadProductionList(win); });
      grid.querySelectorAll('[data-production-id]').forEach(row => row.ondblclick = () => openProductionProject(Number(row.dataset.productionId)));
      grid.querySelectorAll('[data-production-row-action]').forEach(trigger => trigger.onclick = event => {
        event.preventDefault(); event.stopPropagation();
        const row = data.rows[Number(trigger.dataset.productionRowAction)];
        const accounts = Array.isArray(row.__accounts) ? row.__accounts : [];
        const items = [
          {action:{label:'WebCin Kaydını Aç'}, primary:true},
          ...accounts.map(account => ({action:{label:accounts.length === 1 ? 'Cari Kartlar' : `Cari Kartlar — ${account.name || `#${account.ID}`}`}, accountId:Number(account.ID)})),
        ];
        openRelationMenu(trigger, items, item => {
          if (item.primary) openProductionProject(Number(row.ID));
          else if (item.accountId > 0) openEditor('adresdefteri', 'Cari Kartlar', item.accountId, null);
        });
      });
      grid.addEventListener('scroll', closeRelationMenu, {passive:true});
      const first = data.total ? (data.page - 1) * data.per_page + 1 : 0;
      const last = data.total ? first + data.rows.length - 1 : 0;
      win.body.querySelector('[data-summary]').textContent = `${first.toLocaleString('tr-TR')}–${last.toLocaleString('tr-TR')} / ${data.total.toLocaleString('tr-TR')} kayıt`;
      win.body.querySelector('[data-page]').textContent = `${data.page} / ${data.pages}`;
      win.body.querySelector('[data-per-page]').value = String(data.per_page);
      win.body.querySelector('[data-prev]').disabled = data.page <= 1;
      win.body.querySelector('[data-next]').disabled = data.page >= data.pages;
    } catch (error) { grid.innerHTML = `<div class="p-8 text-center text-sm text-red-700">${escapeHtml(error.message)}</div>`; }
  }

  function productionTransactionTable(type, rows, projectId, currency) {
    const label = type === 'expense' ? 'WebCin Maliyeti' : 'Alınan Ödemeler';
    const body = rows.map(row => `<tr data-production-transaction data-type="${type}" data-id="${escapeHtml(row.ID)}"><td class="p-1"><input type="date" data-date class="form-input" value="${escapeHtml(String(row.tarih || '').slice(0,10))}"></td><td class="p-1"><input data-description class="form-input" value="${escapeHtml(row.aciklama || '')}"></td><td class="p-1"><input type="number" step="0.01" data-amount class="form-input text-right" value="${escapeHtml(row.tutar || 0)}"></td><td class="p-1"><button type="button" class="toolbar-button h-8" data-save-transaction>Kaydet</button></td></tr>`).join('');
    return `<section class="rounded border border-slate-300 bg-white"><header class="flex items-center border-b border-slate-300 bg-slate-100 px-3 py-2"><strong>${label}</strong><span class="ml-auto text-xs text-slate-500">${rows.length.toLocaleString('tr-TR')} hareket · ${escapeHtml(currency)}</span></header><div class="overflow-auto"><table class="min-w-full text-xs"><thead><tr class="bg-slate-50"><th class="p-2 text-left">Tarih</th><th class="p-2 text-left">Açıklama</th><th class="p-2 text-right">Tutar</th><th></th></tr></thead><tbody>${body}<tr data-production-transaction data-type="${type}" data-id="0" class="border-t border-blue-200 bg-blue-50"><td class="p-1"><input type="date" data-date class="form-input" value="${new Date().toISOString().slice(0,10)}"></td><td class="p-1"><input data-description class="form-input" placeholder="Yeni hareket açıklaması"></td><td class="p-1"><input type="number" step="0.01" data-amount class="form-input text-right" value="0"></td><td class="p-1"><button type="button" class="toolbar-button h-8 bg-blue-600 text-white" data-save-transaction>Ekle</button></td></tr></tbody></table></div></section>`;
  }

  async function openProductionProject(id = null, restoredState = null) {
    id = id ? Number(id) : null;
    const key = id ? `production-project:${id}` : `production-project:new:${Date.now()}`;
    const win = createWindow(key, id ? `WebCin Kaydı #${id}` : 'Yeni WebCin Kaydı', 1180, 780, {relationship: Boolean(id)});
    if (win.loaded) return win;
    win.loaded = true; win.kind = 'production_project'; win.state = {...(restoredState || {}), id};
    scheduleSaveOpenWindows();
    await loadProductionProject(win);
    return win;
  }

  async function loadProductionProject(win) {
    win.body.innerHTML = '<div class="p-8 text-center text-sm text-slate-500">WebCin kaydı yükleniyor…</div>';
    try {
      const data = win.state.id ? await productionApi(`?action=detail&id=${win.state.id}`) : {...await productionApi('?action=metadata'), record: {}, expenses: [], payments: [], summary: {cost:0,payment:0,balance:0}, main_links: {accounts:[],products:[]}};
      const record = data.record || {};
      if (win.state.id) updateWindowTitle(win, `WebCin — ${record.KitabinAdi || 'Adsız kitap'} (#${win.state.id})`);
      const groups = Object.entries(data.groups || {}).map(([group, fields], index) => `<details class="rounded border border-slate-300 bg-white" ${index < 3 ? 'open' : ''}><summary class="cursor-pointer bg-slate-100 px-3 py-2 text-sm font-semibold">${escapeHtml(group)}</summary><div class="grid grid-cols-1 gap-3 p-3 md:grid-cols-2">${Object.entries(fields).map(([name, definition]) => productionInput(name, definition, record[name])).join('')}</div></details>`).join('');
      const accounts = (data.main_links?.accounts || []).map(account => `<div class="flex flex-wrap items-center gap-2 rounded border border-blue-200 bg-blue-50 p-2 text-xs"><strong>#${escapeHtml(account.ID)} — ${escapeHtml(account.name || 'Adsız cari')}</strong><span class="text-slate-500">${escapeHtml(account.eposta || '')}</span><button type="button" class="toolbar-button h-8 ml-auto" data-open-main-account="${escapeHtml(account.ID)}">Cariyi Aç</button><button type="button" class="toolbar-button h-8" data-open-main-products="${escapeHtml(account.ID)}" data-account-name="${escapeHtml(account.name || '')}">Ürünleri Aç</button><button type="button" class="toolbar-button h-8" data-open-author-sales="${escapeHtml(account.ID)}" data-account-name="${escapeHtml(account.name || '')}">Tüm Satışlar</button></div>`).join('');
      const products = (data.main_links?.products || []).map(product => `<tr class="border-t border-slate-200"><td class="p-2">#${escapeHtml(product.ID)}</td><td class="p-2">${escapeHtml(product.isbn || '')}</td><td class="p-2 font-medium">${escapeHtml(product.kitapadi || '')}</td><td class="p-2 text-right">${Number(product.metrics?.['Satış'] || 0).toLocaleString('tr-TR')}</td><td class="p-2 text-right">${Number(product.metrics?.['İade'] || 0).toLocaleString('tr-TR')}</td><td class="p-2 text-right">${Number(product.metrics?.['Yazara Verilen'] || 0).toLocaleString('tr-TR')}</td><td class="p-2 text-right whitespace-nowrap">${escapeHtml(formatMoney(product.payments?.total || 0, data.currency))}</td><td class="p-2 whitespace-nowrap">${escapeHtml(product.payments?.last_date || '—')}</td><td class="p-2"><button type="button" class="toolbar-button h-8" data-open-product-sales="${escapeHtml(product.ID)}" data-product-name="${escapeHtml(product.kitapadi || '')}">Satış Geçmişi</button></td></tr>`).join('');
      const placeholderEmail = String(record.YazarinEpostasi || '').trim().toLocaleLowerCase('tr-TR') === 'admin@ciniusyayinlari.com';
      const linksPanel = placeholderEmail ? '' : `<section class="rounded border border-blue-300 bg-white"><div class="space-y-2 p-2">${accounts || '<div class="rounded border border-amber-200 bg-amber-50 p-2 text-sm text-amber-900">Bu e-posta ile eşleşen cari kart bulunamadı.</div>'}</div><div class="overflow-auto"><table class="min-w-full text-xs"><thead><tr class="bg-slate-100"><th class="p-2 text-left">ID</th><th class="p-2 text-left">ISBN</th><th class="p-2 text-left">Ürün</th><th class="p-2 text-right">Satış</th><th class="p-2 text-right">İade</th><th class="p-2 text-right">Yazara verilen</th><th class="p-2 text-right">Yapılan Ödeme</th><th class="p-2 text-left">Son Ödeme Tarihi</th><th></th></tr></thead><tbody>${products || '<tr><td colspan="9" class="p-5 text-center text-slate-500">Bağlı ürün bulunamadı.</td></tr>'}</tbody></table></div></section>`;
      const showFinancialSummary = [data.summary?.cost, data.summary?.payment, data.summary?.balance].some(value => Number(value || 0) !== 0);
      const financialSummary = showFinancialSummary ? `<div class="flex items-center gap-5 overflow-x-auto whitespace-nowrap rounded border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs"><span class="text-slate-600">WebCin maliyeti <strong class="ml-1 text-slate-900">${formatMoney(data.summary.cost,data.currency)}</strong></span><span class="text-emerald-700">Alınan ödeme <strong class="ml-1">${formatMoney(data.summary.payment,data.currency)}</strong></span><span class="text-amber-800">Kalan <strong class="ml-1">${formatMoney(data.summary.balance,data.currency)}</strong></span></div>` : '';
      const transactions = win.state.id ? `<div class="grid grid-cols-1 gap-4 xl:grid-cols-2">${productionTransactionTable('expense', data.expenses || [], win.state.id, data.currency)}${productionTransactionTable('payment', data.payments || [], win.state.id, data.currency)}</div>` : '';
      win.body.innerHTML = `<div class="flex h-full flex-col"><div class="flex shrink-0 items-center gap-2 border-b border-slate-300 bg-slate-200 p-2"><button class="toolbar-button bg-blue-600 text-white" data-save-project>✓ Kaydet</button>${win.state.id ? '<button class="toolbar-button" data-refresh>↻ Yenile</button>' : ''}<span class="ml-auto text-xs text-slate-500">CUP veritabanı: ayrı bağlantı</span></div><div class="min-h-0 flex-1 space-y-4 overflow-auto p-4">${win.state.id ? `${financialSummary}${linksPanel}` : ''}<form data-production-form class="space-y-3">${groups}</form>${transactions}</div></div>`;
      const form = win.body.querySelector('[data-production-form]');
      form.addEventListener('input', () => win.dirty = true);
      win.body.querySelector('[data-save-project]').onclick = async () => {
        const recordPayload = Object.fromEntries(new FormData(form).entries());
        form.querySelectorAll('input[type="checkbox"][data-production-field]').forEach(input => { recordPayload[input.name] = input.checked ? 1 : 0; });
        if (win.state.id) recordPayload.ID = win.state.id;
        try {
          const saved = await productionApi('?action=save', {method:'POST',body:JSON.stringify({record:recordPayload})});
          win.dirty = false; toast(`WebCin kaydı #${saved.id} kaydedildi.`);
          [...windows.values()].filter(item => item.kind === 'production_list').forEach(loadProductionList);
          if (!win.state.id) { closeWindow(win); openProductionProject(saved.id); } else loadProductionProject(win);
        } catch (error) { toast(error.message,'error'); }
      };
      if (win.body.querySelector('[data-refresh]')) win.body.querySelector('[data-refresh]').onclick = () => loadProductionProject(win);
      win.body.querySelectorAll('[data-save-transaction]').forEach(button => button.onclick = async () => {
        const row = button.closest('[data-production-transaction]');
        try {
          await productionApi('?action=save_transaction',{method:'POST',body:JSON.stringify({type:row.dataset.type,record:{ID:Number(row.dataset.id),yazarID:win.state.id,tarih:row.querySelector('[data-date]').value,aciklama:row.querySelector('[data-description]').value,tutar:row.querySelector('[data-amount]').value}})});
          toast('WebCin hareketi kaydedildi.'); loadProductionProject(win);
        } catch (error) { toast(error.message,'error'); }
      });
      win.body.querySelectorAll('[data-open-main-account]').forEach(button => button.onclick = () => openEditor('adresdefteri','Cari Kartlar',Number(button.dataset.openMainAccount),null));
      win.body.querySelectorAll('[data-open-main-products]').forEach(button => button.onclick = () => openTable('asp_urun','Ürünler / Kitaplar',{column:'CinYazarID',value:Number(button.dataset.openMainProducts)},{title:button.dataset.accountName,lookup:{table:'adresdefteri',label:'FirmaAd',id:Number(button.dataset.openMainProducts)}}));
      win.body.querySelectorAll('[data-open-author-sales]').forEach(button => button.onclick = () => openReport('author_sales',Number(button.dataset.openAuthorSales),'Satış Geçmişi',{title:button.dataset.accountName,lookup:{table:'adresdefteri',label:'FirmaAd',id:Number(button.dataset.openAuthorSales)}}));
      win.body.querySelectorAll('[data-open-product-sales]').forEach(button => button.onclick = () => openReport('product_sales',Number(button.dataset.openProductSales),'Satış Geçmişi',{title:button.dataset.productName,lookup:{table:'asp_urun',label:'kitapadi',id:Number(button.dataset.openProductSales)}}));
    } catch (error) { win.body.innerHTML = `<div class="p-8 text-center text-red-700">${escapeHtml(error.message)}</div>`; }
  }

  async function resolveStoredRelationshipContext(titleLookup) {
    if (!titleLookup?.table || !titleLookup?.label || !titleLookup?.id) return null;
    try {
      const data = await api(`?action=lookup&table=${encodeURIComponent(titleLookup.table)}&label=${encodeURIComponent(titleLookup.label)}&id=${encodeURIComponent(titleLookup.id)}`);
      const item = data.options?.[0];
      return {title: item ? (item.label || `Adsız kayıt (#${titleLookup.id})`) : `Silinmiş kayıt (#${titleLookup.id})`, lookup: titleLookup};
    } catch (_) {
      return {title: `Kayıt #${titleLookup.id}`, lookup: titleLookup};
    }
  }

  async function restoreOpenWindows() {
    const unavailableTables = new Set(['adres_agac', 'adres_defter_agac_iliskileri', 'depolar', 'depobaslik', 'depodetay', 'faturadetay', 'kurlar', 'kurhareketleri', 'odemeler', 'odemefatura', 'adresdefteri2', 'faturabaski', 'gelir', 'gider', 'nakitakis', 'stoktablo']);
    const descriptors = storedWindowDescriptors().sort((a, b) => (Number(a.z) || 0) - (Number(b.z) || 0));
    if (descriptors.length === 0) return;
    restoringWindows = true;
    try {
      for (const descriptor of descriptors) {
        const s = descriptor.state;
        if (descriptor.kind === 'submissions') {
          if (permissions.has(`submissions:${s.form}`)) applyStoredWindowLayout(await openSubmissions(s.form, s.label, s), descriptor);
          continue;
        }
        let permission = ({table:`table:${s.table}`, editor:`table:${s.table}`, invoice:'table:faturabaslik', report:`table:${s.report === 'product_sales' ? 'asp_urun' : 'adresdefteri'}`, business_report:`report:${s.report}`, settings:'settings:currency', production_list:`production:${s.view === 'balances' ? 'balances' : 'all'}`, production_report:`production:report:${s.report}`, production_project:s.id ? (permissions.has('production:all') ? 'production:all' : permissions.has('production:balances') ? 'production:balances' : 'production:new') : 'production:new'})[descriptor.kind];
        if (permission && !permissions.has(permission)) continue;
        if (typeof s.label === 'string') s.label = s.label.replaceAll('Üretim', 'WebCin');
        let win = null;
        if (descriptor.kind === 'table' && s.table && s.label) {
          if (unavailableTables.has(s.table)) continue;
          const context = await resolveStoredRelationshipContext(s.titleLookup);
          win = await openTable(s.table, s.label, s.filter || null, context, s);
        } else if (descriptor.kind === 'report' && s.report && s.id && s.label) {
          const context = await resolveStoredRelationshipContext(s.titleLookup);
          win = await openReport(s.report, s.id, s.label, context, s);
        } else if (descriptor.kind === 'business_report' && s.report && s.label) {
          win = await openBusinessReport(s.report, s.label, s);
        } else if (descriptor.kind === 'invoice' && s.id) {
          win = await openInvoice(s.id, s);
        } else if (descriptor.kind === 'editor' && s.table && s.label) {
          if (unavailableTables.has(s.table)) continue;
          win = await openEditor(s.table, s.label, s.id || null, s.parentKey ? windows.get(s.parentKey) || null : null, {key: descriptor.key, parentKey: s.parentKey || null});
        } else if (descriptor.kind === 'settings' && s.section === 'currency') {
          win = await openCurrencySettings(s);
        } else if (descriptor.kind === 'production_list') {
          win = await openProductionList(s.view || 'all', s.label || 'WebCin Projeleri', s);
        } else if (descriptor.kind === 'production_report' && s.report && s.label) {
          win = await openProductionReport(s.report, s.label, s);
        } else if (descriptor.kind === 'production_project') {
          win = await openProductionProject(s.id || null, s);
        }
        if (win) applyStoredWindowLayout(win, descriptor);
      }
    } finally {
      restoringWindows = false;
      saveOpenWindows();
    }
  }

  async function usersApi(payload) {
    const response = await fetch('users_api.php', {
      method: payload ? 'POST' : 'GET', cache: 'no-store',
      headers: {'Accept':'application/json', ...(payload ? {'Content-Type':'application/json', 'X-CSRF-Token':csrf} : {})},
      ...(payload ? {body:JSON.stringify(payload)} : {})
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error || 'Kullanıcı işlemi başarısız.');
    return data;
  }

  async function openUsers() {
    const win = createWindow('users', 'Kullanıcı Yönetimi', 850, 550);
    try {
      const data = await usersApi();
      win.body.innerHTML = `<div class="flex h-full flex-col"><div class="flex gap-2 border-b border-slate-300 p-2"><button class="toolbar-button" data-add-user>+ Yeni Kullanıcı</button><button class="toolbar-button" data-refresh-users>Yenile</button></div><div class="flex-1 overflow-auto"><table class="min-w-full text-left text-sm"><thead class="bg-slate-200"><tr><th class="p-3">Kullanıcı Adı</th><th class="p-3">Rol</th><th class="p-3">Hesap</th></tr></thead><tbody>${data.users.map((user, i) => `<tr class="cursor-pointer border-b border-slate-200 hover:bg-blue-50" data-user-row="${i}"><td class="p-3"><button class="text-blue-700 underline">${escapeHtml(user.username)}</button></td><td class="p-3">${user.role === 'administrator' ? 'Yönetici' : 'Kullanıcı'}</td><td class="p-3">${user.protected ? 'Ana yönetici' : ''}</td></tr>`).join('')}</tbody></table></div></div>`;
      win.body.querySelector('[data-add-user]').onclick = () => openUserEditor(null, data.menus);
      win.body.querySelector('[data-refresh-users]').onclick = openUsers;
      const heading = document.createElement('th');
      heading.className = 'p-3 text-right';
      heading.textContent = 'Oturum';
      win.body.querySelector('thead tr').append(heading);
      win.body.querySelectorAll('[data-user-row]').forEach(row => {
        const user = data.users[Number(row.dataset.userRow)];
        row.onclick = () => openUserEditor(user, data.menus);
        const cell = row.insertCell();
        cell.className = 'p-2 text-right';
        if (user.role !== 'user' || user.protected || String(user.id) === desktop.dataset.userId) return;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'toolbar-button whitespace-nowrap text-blue-700';
        button.textContent = 'Kullanıcı olarak giriş yap';
        cell.append(button);
        button.onclick = async event => {
          event.stopPropagation();
          const warning = [...windows.values()].some(view => view.dirty) ? 'Kaydedilmemiş değişiklikler kaybolacak. ' : '';
          if (!confirm(`${warning}Yönetici oturumunuz kapatılacak. Yönetici olarak geri dönmek için tekrar giriş yapmanız gerekecek.\n\n“${user.username}” olarak giriş yapılsın mı?`)) return;
          button.disabled = true;
          try {
            const result = await usersApi({action:'login_as_user', id:user.id});
            if (!result.switched) throw new Error('Hesap değiştirilemedi.');
            location.replace('./');
          } catch (error) {
            button.disabled = false;
            toast(error.message,'error');
          }
        };
      });
    } catch (error) { win.body.textContent = error.message; }
  }

  function openUserEditor(user, menus) {
    const key = `user:${user?.id || 'new'}`;
    if (windows.has(key)) { restoreWindow(windows.get(key)); return; }
    const win = createWindow(key, user ? `Kullanıcı — ${user.username}` : 'Yeni Kullanıcı', 700, 700);
    if (user?.id === 'environment') {
      win.body.innerHTML = '<p class="p-5 text-sm">Ana yönetici tüm menülere erişebilir ve normal kullanıcı yapılamaz. Kullanıcı adı ve parola sunucudaki .env dosyasından yönetilir.</p>';
      return;
    }
    const selected = new Set(user?.permissions || []);
    const checkbox = (key, label) => `<label class="flex items-center gap-2 py-1 text-sm"><input type="checkbox" name="permissions" value="${escapeHtml(key)}" ${selected.has(key) ? 'checked' : ''}>${escapeHtml(label)}</label>`;
    win.body.innerHTML = `<form class="flex h-full flex-col" data-user-form><div class="flex-1 space-y-4 overflow-auto p-4"><label class="block text-sm">Kullanıcı Adı<input class="mt-1 w-full rounded border border-slate-300 p-2" name="username" required minlength="3" maxlength="80" autocomplete="off" value="${escapeHtml(user?.username || '')}"></label><label class="block text-sm">${user ? 'Yeni Parola (değiştirmemek için boş bırakın)' : 'Parola'}<input class="mt-1 w-full rounded border border-slate-300 p-2" name="password" type="password" minlength="12" ${user ? '' : 'required'} autocomplete="new-password"></label><label class="flex items-center gap-2 text-sm"><input type="checkbox" name="admin" ${user?.role === 'administrator' ? 'checked' : ''} ${user?.protected ? 'disabled' : ''}>Yönetici${user?.protected ? ' (ana yönetici, değiştirilemez)' : ''}</label><p class="text-xs text-slate-500">Yöneticiler tüm menüleri görür. Normal kullanıcılar için ana menüyü ve erişilecek alt menüleri seçin.</p><div data-permission-fields>${Object.entries(menus).map(([group, items]) => {
      const available = Object.entries(items).filter(([, item]) => !item.admin);
      if (!available.length) return '';
      return `<fieldset class="mb-3 rounded border border-slate-300 p-3"><legend class="px-1 font-semibold">${escapeHtml(group)}</legend>${checkbox(`menu:${group}`, `${group} menüsünü göster`)}<div class="ml-4" data-menu-children>${available.map(([key, item]) => checkbox(key, `${item.subgroup ? item.subgroup + ' / ' : ''}${item.label}`)).join('')}</div></fieldset>`;
    }).join('')}</div><p class="text-sm text-red-700" data-user-error role="alert"></p></div><div class="border-t border-slate-300 p-3"><button class="toolbar-button" type="submit">Kaydet</button></div></form>`;
    const form = win.body.querySelector('form');
    const admin = form.elements.admin;
    const updatePermissions = () => {
      form.querySelector('[data-permission-fields]').hidden = admin.checked;
      form.querySelectorAll('fieldset').forEach(fieldset => {
        const parent = fieldset.querySelector('input');
        fieldset.querySelectorAll('[data-menu-children] input').forEach(input => { input.disabled = !parent.checked; });
      });
    };
    form.oninput = () => { win.dirty = true; updatePermissions(); };
    updatePermissions();
    form.onsubmit = async event => {
      event.preventDefault();
      const button = form.querySelector('[type="submit"]');
      button.disabled = true;
      try {
        await usersApi({id:user?.id || '', username:form.elements.username.value, password:form.elements.password.value, role:admin.checked ? 'administrator' : 'user', permissions:[...form.querySelectorAll('[name="permissions"]:checked')].filter(input => !input.disabled).map(input => input.value)});
        win.dirty = false; closeWindow(win); toast('Kullanıcı kaydedildi.');
        // Refresh navigation when editing the currently signed-in account.
        if (String(user?.id) === desktop.dataset.userId) location.reload();
        else await openUsers();
      } catch (error) { form.querySelector('[data-user-error]').textContent = error.message; }
      finally { button.disabled = false; }
    };
  }

  function openBackup() {
    const win = createWindow('admin-backup', 'Yedek Oluştur ve İndir', 530, 270);
    if (win.body.querySelector('form')) return;
    win.body.innerHTML = `<form class="flex h-full flex-col gap-3 overflow-auto p-4 text-sm">
      <p>Muhasebe veritabanı, uygulama ayarları, kullanıcılar, Paraşüt bağlantısı ve kayıtlı fatura dosyaları ZIP’e eklenir.</p>
      <label class="flex items-center gap-2"><input type="checkbox" name="webcin">WebCin veritabanını da ekle</label>
      <p class="text-xs text-slate-600">ZIP şifresizdir ve giriş bilgileri içerir. Güvenli bir yerde saklayın.</p>
      <div role="alert" class="text-red-700"></div>
      <div class="mt-auto flex justify-end gap-2"><button type="button" class="toolbar-button">Vazgeç</button><button type="submit" class="toolbar-button">Yedek Oluştur ve İndir</button></div>
    </form>`;
    const form = win.body.querySelector('form');
    const submit = form.querySelector('[type="submit"]');
    const error = form.querySelector('[role="alert"]');
    form.querySelector('[type="button"]').onclick = () => closeWindow(win);
    form.onsubmit = async event => {
      event.preventDefault();
      if (submit.disabled) return;
      error.textContent = '';
      const webcin = form.elements.webcin.checked;
      form.querySelectorAll('input,button').forEach(control => control.disabled = true);
      submit.textContent = 'Yedek hazırlanıyor…';
      try {
        const response = await fetch('backup.php', {method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}, body:JSON.stringify({webcin})});
        if (!response.ok || !response.headers.get('content-type')?.includes('application/zip')) {
          const data = await response.json().catch(() => ({}));
          throw new Error(data.error || 'Yedek indirilemedi.');
        }
        const url = URL.createObjectURL(await response.blob());
        const link = document.createElement('a');
        link.href = url;
        link.download = response.headers.get('content-disposition')?.match(/filename="([^"]+)"/)?.[1] || 'muhasebe-yedek.zip';
        document.body.append(link); link.click(); link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 60000);
        form.reset();
        if (win.el.isConnected) closeWindow(win);
        toast('Yedek hazır. İndirme başlatıldı.');
      } catch (failure) { error.textContent = failure.message; }
      finally {
        form.querySelectorAll('input,button').forEach(control => control.disabled = false);
        submit.textContent = 'Yedek Oluştur ve İndir';
      }
    };
  }

  function bookCover(cover, size = 'line') {
    const valid = url => typeof url === 'string' && url.startsWith('https://cinius.shop/wp-content/uploads/');
    if (!valid(cover?.original)) return '';
    const thumb = valid(cover.thumbnail) ? cover.thumbnail : cover.original;
    return `<span class="book-cover book-cover-${size}" title=""><img loading="lazy" decoding="async" fetchpriority="low" referrerpolicy="no-referrer" alt="Kitap kapağı" src="${escapeHtml(thumb)}" data-cover-full="${escapeHtml(cover.original)}"></span>`;
  }

  let coverPreview, coverTarget;
  function hideCover() {
    coverPreview?.remove();
    coverPreview = coverTarget = null;
  }
  document.addEventListener('error', event => {
    const img = event.target;
    if (!img.dataset?.coverFull) return;
    if (img.src !== img.dataset.coverFull) img.src = img.dataset.coverFull;
    else { img.parentElement.remove(); if (coverTarget === img) hideCover(); }
  }, true);
  document.addEventListener('pointerover', event => {
    const img = event.target;
    if (!img.dataset?.coverFull || event.pointerType === 'touch') return;
    hideCover();
    coverTarget = img;
    const rect = img.getBoundingClientRect();
    const width = Math.min(280,innerWidth-20), height = Math.min(410,innerHeight-20);
    const preview = coverPreview = document.createElement('img');
    preview.className = 'cover-preview';
    preview.alt = 'Kitap kapağı';
    preview.referrerPolicy = 'no-referrer';
    preview.onerror = () => { if (preview === coverPreview) hideCover(); };
    const left = rect.right+width+16 < innerWidth ? rect.right+10 : rect.left-width-10;
    Object.assign(preview.style, {width:width+'px',height:height+'px',left:Math.max(8,left)+'px',
      top:Math.max(8,Math.min(innerHeight-height-8,rect.top-height/3))+'px'});
    preview.src = img.dataset.coverFull;
    document.body.append(preview);
  });
  document.addEventListener('pointerout', event => { if (event.target === coverTarget) hideCover(); });
  document.addEventListener('scroll', hideCover, true);
  document.addEventListener('keydown', event => { if (event.key==='Escape') hideCover(); });
  window.addEventListener('blur', hideCover);

  async function catalogRequest(mode, params = {}, body = null) {
    const response = await fetch('catalog_api.php?' + new URLSearchParams({mode, ...params}), {
      cache: 'no-store', method: body ? 'POST' : 'GET',
      headers: {'Content-Type':'application/json', 'X-CSRF-Token':csrf},
      body: body ? JSON.stringify(body) : undefined
    });
    const data = await response.json();
    if (!response.ok || data.error) throw new Error(data.error || 'İşlem tamamlanamadı.');
    return data;
  }

  function pickInvoiceProduct(row, reload) {
    const dialog = document.createElement('dialog');
    dialog.className = 'invoice-customer-picker';
    dialog.setAttribute('aria-label','Fatura satırını eşleştir');
    dialog.innerHTML = `<form>
      <header><h2>Fatura #${Number(row.faturaID)} · Ürün seçin</h2>
        <p>${escapeHtml(row.urunAD)} · ${escapeHtml(row.urunBarKod || 'Barkod yok')}</p>
        <div class="mt-3 flex gap-2"><input type="search" class="form-input flex-1" placeholder="Ürün adı, ID, ISBN veya barkod" aria-label="Ürün ara">
        <button class="toolbar-button">Ara</button><button type="button" class="toolbar-button" data-reset>Öneriler</button></div>
      </header>
      <details open><summary></summary><div class="customer-choices"></div></details>
      <footer><p>Yalnızca bu satırın ürün bağlantısı değişir.</p>
        <button type="button" class="toolbar-button" data-cancel>İptal</button>
        <button type="button" class="toolbar-button" value="import" disabled>Eşleştir</button></footer></form>`;
    const find = selector => dialog.querySelector(selector);
    const choices = find('.customer-choices'), save = find('[value=import]'), search = find('input');
    let request = 0, items = [], saving = false;
    async function lookup() {
      if (saving) return;
      const seq = ++request;
      save.disabled = true;
      choices.replaceChildren();
      find('details').open = true;
      find('summary').textContent = 'Aranıyor…';
      try {
        const result = await catalogRequest('links',{line:row.ID,q:search.value.trim()});
        if (seq !== request) return;
        items = result.candidates;
        find('summary').textContent = items.length ? `${result.source} · ${items.length} ürün` : 'Eşleşme yok. Başka bir ad veya kod arayın.';
        choices.innerHTML = items.map((b,i) => `<label><input type="radio" name="product" value="${i}">
          <span class="customer-identity"><strong>${escapeHtml(b.kitapadi || '—')}</strong>
          <small>#${Number(b.ID)} · ${escapeHtml([...new Set([b.isbn,b.barkod1].filter(Boolean))].join(' / '))} · ${ledgerMoney(b.eder)}</small></span>
          <span class="customer-history"><span>Fatura sayısı <b>${b.count}</b></span>
          <span>Son fatura <b>${escapeHtml(b.latest || '—')}</b></span></span></label>`).join('');
      } catch (error) { if (seq === request) find('summary').textContent = error.message; }
    }
    choices.onchange = () => { if (!saving) save.disabled = false; };
    find('form').onsubmit = e => { e.preventDefault(); lookup(); };
    find('[data-reset]').onclick = () => { search.value = ''; lookup(); };
    find('[data-cancel]').onclick = () => dialog.close();
    save.onclick = async () => {
      const book = items[find('input:checked').value];
      saving = save.disabled = true;
      try {
        await catalogRequest('links',{}, {id:row.ID,product:book.ID,token:book.token});
        dialog.close();
        toast('Fatura satırı eşleştirildi.');
        reload();
        const invoice = windows.get('invoice:' + row.faturaID);
        if (invoice) loadInvoice(invoice);
      } catch (error) { find('footer p').textContent = error.message; saving = save.disabled = false; }
    };
    dialog.onclose = () => dialog.remove();
    document.body.append(dialog);
    dialog.showModal();
    lookup();
  }

  function unmatchedInvoiceCell(row) {
    const id = Number(row.faturaID);
    const label = `#${id}<br>${escapeHtml(row.faturaNo)}`;
    if (!permissions.has('table:faturabaslik')) return label;
    return `<button type="button" class="text-left text-blue-700 underline" title="Faturayı aç" data-source-invoice="${id}">${label}</button>`;
  }

  function openCatalog(button) {
    const mode = button.dataset.openCatalog, links = mode === 'links', prices = mode === 'prices';
    const win = createWindow('catalog:'+mode, button.dataset.label, 1120, 700);
    if (win.loaded) return;
    win.loaded = true;
    const action = prices ? 'Fiyatları güncelle' : 'Seçilenleri aktar';
    const authorChoices = new Map();
    function authorCell(row) {
      if (row.coverOnly || !row.token || !row.details) return '—';
      const author = authorChoices.get(row.id) || row.details.author;
      const label = author?.id ? `#${author.id} · ${author.label}` : 'Seçilmedi';
      return `<div data-author-choice="${row.id}" data-field-name="Yazar" data-target="adresdefteri" data-label="FirmaAd" data-nullable="true">
        <small class="block text-slate-500">${escapeHtml(row.details.writer || 'Yazar bilgisi yok')}</small>
        <input type="hidden" value="${author?.id || ''}">
        <span data-lookup-label>${escapeHtml(label)}</span>
        <button type="button" class="text-blue-700 underline" data-edit-lookup>${author?.id?'Değiştir':'Yazar seç'}</button></div>`;
    }
    win.body.innerHTML = `<div class="flex h-full flex-col text-sm">
      <form class="flex flex-wrap items-center gap-2 border-b bg-slate-200 p-2">
        ${links ? '<input type="search" class="form-input flex-1" placeholder="Fatura no, ID, ürün veya barkod ara…">' :
          (prices ? '<strong>Stok → cinius.shop</strong>' : `<select class="form-input" aria-label="Ürün aralığı">${[50,100,250,500,1000,0].map(n=>`<option value="${n}">${n ? 'Son '+n+' ürün' : 'Tüm ürünler'}</option>`).join('')}</select>`)}
        <button class="toolbar-button">${links ? 'Ara / Yenile' : '↻ Önizlemeyi yenile'}</button>
        ${links ? '' : `<label><input data-skipped type="checkbox"> Atlananları göster</label>
          ${prices?'':'<button type="button" class="toolbar-button" data-covers disabled>Kapakları seç</button>'}
          <button type="button" data-apply class="toolbar-button ml-auto bg-blue-600 text-white" disabled>${action}</button>`}
      </form>
      ${links ? '' : `<p class="border-b bg-white p-2 text-slate-600">${prices
        ? 'Yalnızca liste fiyatı güncellenir. İndirimli fiyat ve indirim tarihleri korunur. İndirimle çakışan ürünler atlanır.'
        : 'Mevcut kartlarda yalnızca kapak güncellenir. Yeni kitaplar liste fiyatıyla aktarılır (indirim ve KDV %0). Yazarı daha sonra seçebilirsiniz.'}</p>`}
      <div class="min-h-0 flex-1 overflow-auto bg-white" data-list></div>
      <div class="flex items-center gap-2 border-t p-2"><span role="status" class="mr-auto"></span>
        <button class="toolbar-button" data-prev>←</button><span data-page></span><button class="toolbar-button" data-next>→</button></div></div>`;
    const find = selector => win.body.querySelector(selector);
    const list = find('[data-list]'), status = find('[role=status]'), apply = find('[data-apply]');
    const prev = find('[data-prev]'), next = find('[data-next]'), skipped = find('[data-skipped]');
    let rows = [], page = 1, pages = 1, total = 0, busy = false, query = '';
    const selected = new Set();
    function render() {
      const active = rows.filter(r=>r.token);
      const visible = links || skipped.checked ? rows : active;
      if (!links) pages = Math.max(1,Math.ceil(visible.length/50));
      page = Math.min(page,pages);
      const slice = links ? rows : visible.slice((page-1)*50,page*50);
      const headings = links ? ['Fatura','Tarih','Ürün','Barkod','Adet','Kod eşleşmesi',''] :
        ['<input type="checkbox" data-all aria-label="Tüm sayfalardaki uygun ürünleri seç">','Mağaza ürünü','Kod / ISBN','Liste fiyatı','Stok kartı',prices?'Yeni fiyat':'Yazar (Cari)','Durum'];
      list.innerHTML = `<table class="w-full text-left"><thead class="sticky top-0 bg-slate-200"><tr>${headings.map(h=>`<th class="whitespace-nowrap p-2">${h}</th>`).join('')}</tr></thead>
        <tbody>${slice.map((r,i)=>{
          const cells = links ? [
            unmatchedInvoiceCell(r),escapeHtml(r.FaturaTarih?.slice(0,10)),escapeHtml(r.urunAD),escapeHtml(r.urunBarKod),Number(r.miktar),r.matches,
            `<button class="toolbar-button" data-pick="${i}">Eşleştir</button>`
          ] : [
            r.token ? `<input type="checkbox" aria-label="Ürün #${r.id}" data-row="${r.id}" ${selected.has(r.id)?'checked':''}>` : '',
            `${r.cover ? bookCover(r.cover) : ''}<strong>${escapeHtml(r.name)}</strong><br><small>#${r.id} · ${escapeHtml(r.date)}</small>`,escapeHtml(r.codes.join(' / ')),r.regular ? ledgerMoney(r.regular) : '—',
            r.book ? `#${Number(r.book.ID)} · ${escapeHtml(r.book.kitapadi)}` : '—',prices ? (r.book ? ledgerMoney(r.book.eder) : '—') : authorCell(r),
            escapeHtml(r.reason || (prices ? (r.sale ? 'İndirim korunacak' : 'Güncellenecek') : r.coverOnly ? 'Yalnızca kapak' : 'Yeni ürün'))
          ];
          return `<tr class="border-b hover:bg-blue-50">${cells.map(c=>`<td class="p-2">${c}</td>`).join('')}</tr>`;
        }).join('')}</tbody></table>${slice.length?'':'<p class="p-4 text-slate-500">Gösterilecek kayıt yok.</p>'}`;
      list.scrollTop = 0;
      prev.disabled = page<=1;
      next.disabled = page>=pages;
      find('[data-page]').textContent = page+' / '+pages;
      if (links) {
        status.textContent = total+' eşleşmeyen satır';
        list.querySelectorAll('[data-source-invoice]').forEach(b=>b.onclick=()=>openInvoice(Number(b.dataset.sourceInvoice)));
        list.querySelectorAll('[data-pick]').forEach(b=>b.onclick=()=>pickInvoiceProduct(rows[b.dataset.pick],load));
      } else {
        const all = find('[data-all]');
        const covers = find('[data-covers]');
        if (covers) {
          covers.disabled = !active.some(r=>r.coverOnly);
          covers.onclick = () => {
            selected.clear();
            active.filter(r=>r.coverOnly).forEach(r=>selected.add(r.id));
            render();
          };
        }
        list.querySelectorAll('[data-author-choice]').forEach(control=>{
          const trigger=control.querySelector('[data-edit-lookup]');
          trigger.onclick=()=>openProductLookup(control);
          control.querySelector('input').oninput=e=>{
            const id=Number(e.target.value);
            authorChoices.set(Number(control.dataset.authorChoice),{id,label:control.querySelector('[data-lookup-label]').textContent});
            trigger.textContent=id?'Değiştir':'Yazar seç';
          };
        });
        const count = () => {
          all.checked = active.length>0 && selected.size===active.length;
          all.indeterminate = selected.size>0 && !all.checked;
          all.disabled = !active.length;
          apply.disabled = !selected.size;
          status.textContent = `${rows.length} ürün · ${active.length} uygun · ${rows.length-active.length} atlanan · ${selected.size} seçili`;
        };
        all.onchange = () => { selected.clear(); if (all.checked) active.forEach(r=>selected.add(r.id)); render(); };
        list.querySelectorAll('[data-row]').forEach(box=>box.onchange=()=>{
          selected[box.checked?'add':'delete'](Number(box.dataset.row));
          count();
        });
        count();
      }
    }
    async function load() {
      if (busy) return;
      busy = win.body.inert = true;
      selected.clear();
      authorChoices.clear();
      if (find('[data-covers]')) find('[data-covers]').disabled=true;
      status.textContent = 'Yükleniyor…';
      list.replaceChildren();
      try {
        const result = await catalogRequest(mode,links ? {page,q:query} : {limit:find('select')?.value || 0});
        rows = result.rows;
        if (links) ({page,pages,total}=result);
        else {
          page = 1;
          skipped.checked = !rows.some(row=>row.token);
        }
        render();
      } catch (error) {
        rows = [];
        if (apply) apply.disabled = true;
        prev.disabled = next.disabled = true;
        status.textContent = error.message;
      } finally { busy = win.body.inert = false; }
    }
    find('form').onsubmit = e => { e.preventDefault(); page=1; query=find('input[type=search]')?.value || ''; load(); };
    if (find('select')) find('select').onchange = load;
    if (skipped) skipped.onchange = () => { page=1; render(); };
    prev.onclick = () => { page--; links ? load() : render(); };
    next.onclick = () => { page++; links ? load() : render(); };
    if (apply) apply.onclick = async () => {
      const chosen = rows.filter(r=>selected.has(r.id));
      const covers=chosen.filter(r=>r.coverOnly).length;
      const prompt=prices ? `${chosen.length} ürünün yalnızca liste fiyatı güncellenecek. İndirimler korunacak` :
        `${chosen.length-covers} yeni kitap eklenecek. ${covers} mevcut kartta yalnızca kapak güncellenecek`;
      if (!chosen.length || busy || !confirm(prompt+'. Onaylıyor musunuz?')) return;
      busy = win.body.inert = true;
      let done = 0, message = '';
      try {
        for (let i=0;i<chosen.length;i+=25) {
          if (!win.el.isConnected) break;
          status.textContent = `İşleniyor… ${i} / ${chosen.length}`;
          const batch = chosen.slice(i,i+25);
          const authors=Object.fromEntries(batch.filter(r=>authorChoices.has(r.id)).map(r=>[r.id,authorChoices.get(r.id).id]));
          const result = await catalogRequest(mode,{}, {selected:Object.fromEntries(batch.map(r=>[r.id,r.token])),authors});
          done += result.done.length;
          for (const row of batch) {
            row.reason = result.done.includes(row.id) ? 'Tamamlandı' : 'Değişti veya doğrulanamadı';
            row.token = null;
            selected.delete(row.id);
          }
        }
      } catch (error) { message = ' · '+error.message+' Önizlemeyi yenileyin.'; }
      finally { busy = win.body.inert = false; }
      skipped.checked = done !== chosen.length;
      render();
      status.textContent = `${done} tamamlandı · ${chosen.length-done} doğrulanamadı${message}`;
      if (!prices && done) {
        const changed = new Map(chosen.filter(r=>r.coverOnly && r.reason==='Tamamlandı').map(r=>[Number(r.book.ID),r.cover]));
        for (const view of windows.values()) {
          const id = Number(view.state?.id);
          if (view.kind==='table' && view.state.table==='asp_urun') loadGrid(view);
          if (view.kind==='invoice' && changed.size) loadInvoice(view);
          if (!changed.has(id)) continue;
          if (view.kind==='report' && view.state.report==='product_sales') loadReport(view);
          if (view.kind==='editor' && view.state.table==='asp_urun') {
            const toolbar=view.body.querySelector('[data-sync-book]')?.parentElement;
            toolbar?.querySelector('.book-cover-card')?.remove();
            toolbar?.insertAdjacentHTML('beforeend',bookCover(changed.get(id),'card'));
          }
        }
      }
    };
    load();
  }

  async function stockExportRequest(payload, signal) {
    const response = await fetch('stock_export.php', {
      method: payload ? 'POST' : 'GET', cache:'no-store', signal,
      headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:payload ? JSON.stringify(payload) : undefined
    });
    if (payload?.download && response.ok && response.headers.get('Content-Type')?.includes('spreadsheetml.sheet')) {
      return response.blob();
    }
    const result = await response.json();
    if (!response.ok || payload?.download) throw new Error(result.error || 'Stok listesi alınamadı.');
    return result;
  }

  async function openStockExport() {
    const win = createWindow('stock-export','Stok Kartlarını Excel’e Aktar',1160,710);
    if (win.loaded) return;
    win.loaded = true;
    let options;
    try { options = await stockExportRequest(); }
    catch (error) { win.loaded = false; win.body.textContent = error.message; return; }
    const {fields,publishers} = options;
    const fmt = n => Number(n).toLocaleString('tr-TR');
    const money = new Intl.NumberFormat('tr-TR',{minimumFractionDigits:2,maximumFractionDigits:2});
    win.body.innerHTML = `<section class="stock-export">
      <div class="stock-export-bar">
        <strong>Yayınevleri</strong>
        <details class="stock-publishers">
          <summary class="toolbar-button"></summary>
          <div>
            <input type="search" aria-label="Yayınevi ara" placeholder="Yayınevi ara…" class="form-input">
            <label><input type="checkbox" data-publishers-all checked> Tüm yayınevleri</label>
            <div class="overflow-auto">${publishers.map(p=>`<label><input type="checkbox" data-publisher value="${escapeHtml(p.id)}" checked>
              <span>${escapeHtml(p.name)}</span><small>${fmt(p.total)}</small></label>`).join('')}</div>
          </div>
        </details>
        <button type="button" class="toolbar-button ml-auto bg-teal-700 text-white hover:bg-teal-800" data-download disabled>↓ Excel indir</button>
      </div>
      <aside>
        <div class="p-3 border-b"><strong>Sütunlar</strong> <small data-count></small>
          <div class="flex gap-3 mt-2 text-xs text-blue-700">
            <button data-fields="all">Tümünü seç</button><button data-fields="none">Temizle</button><button data-fields="default">Varsayılan</button>
          </div>
        </div>
        <div class="overflow-auto">${fields.map(f=>`<label><input type="checkbox" data-field value="${escapeHtml(f.key)}" ${f.checked?'checked':''}>${escapeHtml(f.label)}</label>`).join('')}</div>
      </aside>
      <div class="stock-preview">
        <div class="flex flex-wrap items-center gap-2 border-b p-3"><strong>Excel önizlemesi</strong>
          <span class="text-xs text-slate-500">Eklenme tarihine göre en yeni 50 kayıt</span></div>
        <div class="flex flex-wrap items-center border-b bg-slate-50 text-xs">
          <label><input type="checkbox" data-include-zero checked>0 TL fiyatlı ürünleri dahil et</label>
          <label><input type="checkbox" data-clean-titles checked>Ürün adlarından (Shop), (CDY), (Premius) ve (Maksimus) etiketlerini kaldır</label>
        </div>
        <div data-sheet class="min-h-0 flex-1 overflow-auto"></div>
        <div class="border-t p-3 text-slate-600" role="status"></div>
      </div>
    </section>`;
    const el = key=>win.body.querySelector(key);
    const columns = [...win.body.querySelectorAll('[data-field]')];
    const houses = [...win.body.querySelectorAll('[data-publisher]')];
    const includeZero = el('[data-include-zero]'), cleanTitles = el('[data-clean-titles]');
    const picker = el('details'), all = el('[data-publishers-all]'), search = el('input[type=search]');
    const sheet = el('[data-sheet]'), download = el('[data-download]'), status = el('[role=status]');
    let timer, controller, ready;
    const filter = () => {
      const q=search.value.trim().toLocaleLowerCase('tr-TR');
      houses.forEach(box=>box.parentElement.hidden=!box.parentElement.textContent.toLocaleLowerCase('tr-TR').includes(q));
    };
    search.oninput = filter;
    picker.ontoggle = () => {
      if (picker.open) search.focus();
      else { search.value=''; filter(); }
    };
    picker.onkeydown = e=>{ if (e.key==='Escape') { picker.open=false; picker.querySelector('summary').focus(); } };
    win.body.onpointerdown = e=>{ if (!picker.contains(e.target)) picker.open=false; };
    picker.onfocusout = e=>{ if (e.relatedTarget && !picker.contains(e.relatedTarget)) picker.open=false; };
    function refresh() {
      clearTimeout(timer);
      controller?.abort();
      ready=null;
      download.disabled=true;
      const chosen = fields.filter((f,i)=>columns[i].checked);
      const ids = houses.filter(box=>box.checked).map(box=>box.value);
      all.checked = ids.length===houses.length && ids.length>0;
      all.indeterminate = ids.length>0 && !all.checked;
      el('summary').textContent = all.checked ? 'Tüm yayınevleri' : ids.length===1 ? publishers.find(p=>p.id===ids[0]).name :
        ids.length ? `${ids.length} yayınevi seçili` : 'Yayınevi seçin';
      el('[data-count]').textContent = `${chosen.length} / ${columns.length}`;
      sheet.replaceChildren();
      if (!chosen.length || !ids.length) {
        status.textContent = chosen.length ? 'En az bir yayınevi seçin.' : 'En az bir sütun seçin.';
        return;
      }
      const payload = {columns:chosen.map(f=>f.key), publishers:all.checked ? ['all'] : ids,
        includeZero:includeZero.checked, cleanTitles:cleanTitles.checked};
      status.textContent='Önizleme hazırlanıyor…';
      controller=new AbortController();
      const {signal}=controller;
      timer=setTimeout(async()=>{
        try {
          const {rows,total}=await stockExportRequest(payload,signal);
          if (signal.aborted || !win.el.isConnected) return;
          sheet.innerHTML=`<table><thead><tr>${chosen.map(f=>`<th style="width:${f.width}ch">${escapeHtml(f.label)}</th>`).join('')}</tr></thead>
            <tbody>${rows.map(row=>`<tr>${row.map((v,i)=>{
              const f=chosen[i], numeric=f.type==='number'||f.type==='money';
              const value=v==null?'':f.type==='money'?money.format(v):String(v);
              return `<td class="${numeric||f.type==='date'?'text-right':''}" title="${escapeHtml(value)}">${escapeHtml(value)}</td>`;
            }).join('')}</tr>`).join('')}</tbody></table>`;
          if (!total) { status.textContent='Bu seçim için stok kartı bulunamadı.'; return; }
          status.textContent=`Önizlemede ${rows.length} satır · Excel dosyasında ${fmt(total)} stok kartı`;
          ready=payload;
          download.disabled=false;
        } catch(error) { if (!signal.aborted) status.textContent=error.message; }
      },180);
    }
    all.onchange=()=>{ houses.forEach(box=>box.checked=all.checked); refresh(); };
    [...houses,...columns,includeZero,cleanTitles].forEach(box=>box.onchange=refresh);
    win.body.querySelectorAll('[data-fields]').forEach(button=>button.onclick=()=>{
      columns.forEach((box,i)=>box.checked=button.dataset.fields==='all'||(button.dataset.fields==='default' && fields[i].checked));
      refresh();
    });
    download.onclick=async()=>{
      if (!ready) return;
      const payload=ready;
      download.disabled=true;
      download.textContent='Hazırlanıyor…';
      try {
        const blob=await stockExportRequest({...payload,download:true});
        const url=URL.createObjectURL(blob), link=document.createElement('a');
        link.href=url;
        link.download='stok-kartlari-'+new Date().toISOString().slice(0,10)+'.xlsx';
        document.body.append(link); link.click(); link.remove();
        setTimeout(()=>URL.revokeObjectURL(url),60000);
      } catch(error) { toast(error.message,'error'); }
      finally { download.disabled=!ready; download.textContent='↓ Excel indir'; }
    };
    refresh();
  }

  document.querySelectorAll('[data-open-stock-export]').forEach(button=>button.onclick=openStockExport);

  document.querySelectorAll('[data-open-catalog]').forEach(button => button.onclick = () => openCatalog(button));

  document.querySelectorAll('[data-open-backup]').forEach(button => button.onclick = openBackup);
  document.querySelectorAll('[data-open-users]').forEach(button => button.onclick = openUsers);
  document.querySelectorAll('[data-open-parasut]').forEach(button => button.onclick = () => {
    ({settings:openParasutSettings, products:() => openParasutExport(null, true), export:() => openParasutExport(), invoices:openParasutInvoices})[button.dataset.openParasut]?.();
  });
  const parasutNotice = document.getElementById('parasut-notice');
  if (parasutNotice) {
    const notice = JSON.parse(parasutNotice.textContent);
    toast(notice.message, notice.error ? 'error' : 'success');
    if (permissions.has('parasut:settings')) openParasutSettings();
  }

  document.querySelector('[data-open-new-invoice]')?.addEventListener('click', () => openNewInvoice(windows.get('table:faturabaslik')));
  document.querySelectorAll('[data-open-table]').forEach(button => button.onclick = () => openTable(button.dataset.openTable, button.dataset.label));
  document.querySelectorAll('[data-open-settings]').forEach(button => button.onclick = event => { event.stopPropagation(); if (button.dataset.openSettings === 'currency') openCurrencySettings(); document.querySelectorAll('.menu-panel').forEach(panel => panel.classList.remove('!visible','!opacity-100')); });
  document.querySelectorAll('[data-open-business-report]').forEach(button => button.onclick = event => { event.stopPropagation(); openBusinessReport(button.dataset.openBusinessReport, button.dataset.label); document.querySelectorAll('.menu-panel').forEach(panel => panel.classList.remove('!visible','!opacity-100')); });
  document.querySelectorAll('[data-open-production-list]').forEach(button => button.onclick = event => { event.stopPropagation(); openProductionList(button.dataset.openProductionList, button.dataset.label); document.querySelectorAll('.menu-panel').forEach(panel => panel.classList.remove('!visible','!opacity-100')); });
  document.querySelectorAll('[data-open-production-new]').forEach(button => button.onclick = event => { event.stopPropagation(); openProductionProject(null); document.querySelectorAll('.menu-panel').forEach(panel => panel.classList.remove('!visible','!opacity-100')); });
  document.querySelectorAll('[data-open-production-balances]').forEach(button => button.onclick = event => { event.stopPropagation(); openProductionList('balances', 'WebCin Bakiyeleri'); document.querySelectorAll('.menu-panel').forEach(panel => panel.classList.remove('!visible','!opacity-100')); });
  document.querySelectorAll('[data-open-production-report]').forEach(button => button.onclick = event => { event.stopPropagation(); openProductionReport(button.dataset.openProductionReport, button.dataset.label); document.querySelectorAll('.menu-panel').forEach(panel => panel.classList.remove('!visible','!opacity-100')); });
  document.querySelectorAll('nav > .group > button').forEach(trigger => {
    trigger.addEventListener('click', event => {
      event.stopPropagation();
      const panel = trigger.parentElement.querySelector('.menu-panel');
      document.querySelectorAll('.menu-panel').forEach(item => { if (item !== panel) item.classList.remove('!visible', '!opacity-100'); });
      panel?.classList.toggle('!visible'); panel?.classList.toggle('!opacity-100');
    });
  });
  document.addEventListener('click', () => document.querySelectorAll('.menu-panel').forEach(panel => panel.classList.remove('!visible', '!opacity-100')));
  window.addEventListener('resize', () => windows.forEach(win => { if (win.maximized) fitWindowInsideDesktop(win); }));
  document.querySelectorAll('[data-window-command]').forEach(button => button.onclick = () => {
    if (button.dataset.windowCommand === 'close-all') {
      if ([...windows.values()].some(win => win.dirty) && !confirm('Kaydedilmemiş değişiklikler kaybolacak. Tüm pencereler kapatılsın mı?')) return;
      [...windows.values()].forEach(win => { win.dirty = false; closeWindow(win); });
      return;
    }
    const visible = [...windows.values()].filter(win => !win.minimized);
    if (button.dataset.windowCommand === 'minimize-all') return visible.forEach(minimizeWindow);
    if (button.dataset.windowCommand === 'cascade') visible.forEach((win, index) => { if (win.maximized) maximizeWindow(win); Object.assign(win.el.style, {left: `${20 + index * 28}px`, top: `${16 + index * 25}px`, width: `${Math.min(900, desktop.clientWidth - 100)}px`, height: `${Math.min(580, desktop.clientHeight - 90)}px`}); fitWindowInsideDesktop(win); activateWindow(win); });
    if (button.dataset.windowCommand === 'tile' && visible.length) { const cols = Math.ceil(Math.sqrt(visible.length)), rows = Math.ceil(visible.length / cols), width = desktop.clientWidth / cols, height = desktop.clientHeight / rows; visible.forEach((win, index) => { win.maximized = false; Object.assign(win.el.style, {left: `${(index % cols) * width}px`, top: `${Math.floor(index / cols) * height}px`, width: `${width}px`, height: `${height}px`}); }); scheduleSaveOpenWindows(); }
  });
  function watchDesktopVersion() {
    const current = document.getElementById('desktop-version')?.dataset.build;
    const dialog = document.getElementById('desktop-update');
    if (!current || !dialog) return;
    const finish = dialog.querySelector('[data-finish-work]');
    const reload = dialog.querySelector('[data-reload]');
    const message = dialog.querySelector('[data-update-message]');
    const hasWork = () => [...windows.values()].some(win => win.dirty || win.body.querySelector('form[inert]'))
      || !!document.querySelector('dialog[open]:not(#desktop-update)');
    let lastCheck = Date.now(), checking = false, pending = false, finishing = false, timer;

    function promptUpdate() {
      if (document.hidden) return;
      const busy = hasWork();
      if ((finishing && busy) || (dialog.open && busy === (finish.style.display !== 'none'))) return;
      finishing = false;
      finish.style.display = busy ? '' : 'none';
      message.textContent = busy
        ? 'Kaydedilmemiş değişiklikler veya devam eden işlemler var. Yenilemeden önce işinizi tamamlayabilirsiniz.'
        : 'Güncelleme yüklendi. Devam etmek için sayfayı yenileyin.';
      if (!dialog.open) dialog.showModal();
    }
    dialog.oncancel = event => event.preventDefault();
    finish.onclick = () => {
      finishing = true;
      dialog.close();
    };
    reload.onclick = () => {
      if (hasWork() && !confirm('Kaydedilmemiş değişiklikler kaybolabilir ve devam eden işlemler kesilebilir. Sayfa yenilensin mi?')) return;
      saveOpenWindows();
      location.reload();
    };

    async function check() {
      clearTimeout(timer);
      if (document.hidden) return;
      const remaining = Math.max(0, Math.min(60000, 60000 - (Date.now() - lastCheck)));
      timer = setTimeout(check, remaining || 60000);
      if (checking || remaining) return;
      lastCheck = Date.now();
      if (pending) {
        finishing = false;
        promptUpdate();
        return;
      }
      checking = true;
      const controller = new AbortController();
      const timeout = setTimeout(() => controller.abort(), 10000);
      try {
        const response = await fetch('version.php', {cache:'no-store', credentials:'omit', signal:controller.signal});
        if (!response.ok) return;
        const version = (await response.text()).trim();
        if (/^[a-f0-9]{16}$/.test(version) && version !== current) {
          pending = true;
          promptUpdate();
          // Require refresh as soon as editors or transfers finish.
          setInterval(promptUpdate, 1000);
        }
      } catch (_) {
        // A temporary outage is not an update. Retry on the next minute.
      } finally {
        clearTimeout(timeout);
        checking = false;
      }
    }
    check();
    document.addEventListener('visibilitychange', check);
    window.addEventListener('pageshow', check);
  }

  watchDesktopVersion();
  window.addEventListener('beforeunload', saveOpenWindows);
  restoreOpenWindows();
  const updateClock = () => { document.getElementById('desktop-clock').textContent = new Intl.DateTimeFormat('tr-TR', {dateStyle: 'short', timeStyle: 'medium'}).format(new Date()); };
  updateClock(); setInterval(updateClock, 1000);
})();
