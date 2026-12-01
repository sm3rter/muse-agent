(() => {
  'use strict';
  const toastBox = () => document.getElementById('toasts');
  function toast(msg, kind = 'info') {
    const box = toastBox();
    if (!box) return;
    const t = document.createElement('div');
    t.className = 'toast ' + kind;
    t.dataset.kind = kind;
    t.style.pointerEvents = 'auto';
    t.textContent = String(msg);
    box.append(t);
    t.setAttribute('role', kind === 'error' ? 'alert' : 'status');
    t.title = 'click to dismiss';
    t.onclick = () => t.remove();
  }
  const lock = (o, k, v) => { try { Object.defineProperty(o, k, { value: v, writable: false, configurable: false }); } catch { } };
  lock(window, 'alert', m => { toast(m); });
  lock(window, 'confirm', m => { toast(m); return true; });
  lock(window, 'prompt', (m, d) => { toast(m); return d === undefined ? '' : String(d); });
  lock(window, 'open', () => { toast('popups are disabled', 'error'); return null; });
  lock(window, 'print', () => { });
  ['showOpenFilePicker', 'showSaveFilePicker', 'showDirectoryPicker'].forEach(k => lock(window, k, () => Promise.reject(new Error('native pickers are disabled, use the upload tab'))));
  try { if (window.Notification) Notification.requestPermission = () => Promise.resolve('denied'); } catch { }
  try { Object.defineProperty(window, 'onbeforeunload', { get: () => null, set: () => { }, configurable: false }); } catch { }
  addEventListener('beforeunload', e => { e.stopImmediatePropagation(); }, true);
  addEventListener('contextmenu', e => e.preventDefault(), true);
  addEventListener('click', e => { const a = e.target.closest && e.target.closest('a[target]'); if (a) a.removeAttribute('target'); }, true);
  addEventListener('submit', e => e.preventDefault(), true);
  function copyText(t) {
    const ta = Object.assign(document.createElement('textarea'), { value: t });
    ta.style.cssText = 'position:fixed;opacity:0;top:0;left:0';
    document.body.append(ta);
    ta.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch { }
    ta.remove();
    return ok;
  }
  addEventListener('error', e => toast(e.message, 'error'));
  addEventListener('unhandledrejection', e => toast(e.reason && e.reason.message ? e.reason.message : String(e.reason), 'error'));
  const $ = s => document.querySelector(s);
  const enc = encodeURIComponent;
  const join = (a, b) => a ? a + '/' + b : b;
  const up = p => p.split('/').slice(0, -1).join('/');
  const ext = n => n.includes('.') ? n.split('.').pop().toLowerCase() : '';
  const words = s => new Set(s.split(' '));
  const IMG = words('png jpg jpeg gif webp svg bmp ico avif');
  const VID = words('mp4 m4v webm mov mkv ogv');
  const AUD = words('mp3 wav ogg m4a flac aac');
  const TXT = words('txt md json js mjs ts tsx jsx css html htm xml php bat cmd ps1 sh py yml yaml ini env csv tsv log vue manifest blade sql');
  const store = {
    get: k => { try { return localStorage.getItem(k); } catch { return null; } },
    set: (k, v) => { try { localStorage.setItem(k, v); } catch { } }
  };
  const dateFmt = new Intl.DateTimeFormat('en-GB', { dateStyle: 'short', timeStyle: 'short' });
  const timeFmt = new Intl.DateTimeFormat('en-GB', { timeStyle: 'medium' });

  let cwd = '';
  let root = '';
  let info = { os: 'windows', shells: ['powershell', 'cmd'], abs: '' };
  let shell = 'powershell';
  let running = false;
  const history = [];
  let hIndex = 0;

  const url = (act, p = '', extra = '') => '/api/' + act + '?path=' + enc(p) + extra;
  const fmt = b => {
    if (!b) return '';
    const u = ['B', 'KB', 'MB', 'GB'];
    let i = 0;
    while (b >= 1024 && i < 3) { b /= 1024; i += 1; }
    return b.toFixed(i ? 1 : 0) + ' ' + u[i];
  };
  const say = (m, bad) => { const s = $('#status'); s.textContent = m || ''; s.className = bad ? 'err' : ''; s.dataset.state = bad ? 'error' : m ? 'ok' : 'idle'; if (bad && m) toast(m, 'error'); };
  const el = (tag, props = {}, ...kids) => {
    const e = Object.assign(document.createElement(tag), props);
    kids.forEach(k => e.append(k));
    return e;
  };
  const guard = fn => (...a) => fn(...a).catch(e => say(e.message, true));

  async function api(act, p = '', opts = {}, extra = '', who = 'ui') {
    const r = await fetch(url(act, p, extra), {
      cache: 'no-store',
      ...opts,
      headers: { 'X-Requested-With': 'local-files', 'X-Actor': who, ...(opts.headers || {}) }
    });
    const j = await r.json().catch(() => ({ error: 'HTTP ' + r.status }));
    if (!r.ok) throw new Error(j.error || 'HTTP ' + r.status);
    return j;
  }
  const post = (act, p, body, extra, who) => api(act, p, { method: 'POST', body }, extra, who);

  let timer = 0;
  const refreshSoon = () => { clearTimeout(timer); timer = setTimeout(refresh, 60); };

  async function refresh() {
    try {
      const d = await api('list', cwd);
      root = d.root;
      cwd = d.path;
      document.title = root;
      document.body.dataset.cwd = cwd;
      document.body.dataset.root = root;
      $('#brand').textContent = root;
      renderCrumbs();
      renderRows(d.items);
      $('#zipcur').href = url('zip', cwd);
      updatePrompt();
    } catch (e) {
      if (cwd) { cwd = up(cwd); refreshSoon(); } else say(e.message, true);
    }
  }

  function renderCrumbs() {
    const parts = cwd ? cwd.split('/') : [];
    const f = document.createDocumentFragment();
    f.append(el('a', { textContent: root, onclick: () => go('') }));
    parts.forEach((p, i) => f.append(el('a', { textContent: p, onclick: () => go(parts.slice(0, i + 1).join('/')) })));
    $('#crumbs').replaceChildren(f);
  }

  const LBL = { dl: 'Download', zip: 'Zip', unzip: 'Unzip', ren: 'Rename', del: 'Delete' };
  function setAct(e, act, name) { e.dataset.a = act; e.setAttribute('aria-label', (LBL[act] || act) + ' ' + name); return e; }

  const sel = new Set();
  let lastSel = null;
  const setSel = (p, on) => { on ? sel.add(p) : sel.delete(p); };
  function updateBatch() {
    const n = sel.size;
    $('#batch').hidden = !n;
    $('#batchCount').textContent = n + ' selected';
    const boxes = [...document.querySelectorAll('#rows input.sel')];
    const all = boxes.length > 0 && boxes.every(c => c.checked);
    $('#selAll').checked = all;
    $('#selAll').indeterminate = n > 0 && !all;
  }

  function rowEl(it, back) {
    const p = back ? up(cwd) : join(cwd, it.name);
    const r = el('div', { className: 'row' + (it.dir ? ' dir' : '') });
    r.dataset.p = p;
    r.dataset.n = it.name;
    r.setAttribute('aria-label', (it.dir ? 'folder ' : 'file ') + it.name);
    if (it.dir) r.dataset.d = '1';
    r.append(
      el('span', { className: 'name', textContent: back ? 'Back' : it.name }),
      el('span', { className: 'num', textContent: it.dir ? '' : fmt(it.size) }),
      el('span', { className: 'num mt', textContent: it.mtime ? dateFmt.format(it.mtime * 1000) : '' })
    );
    const a = el('span', { className: 'act' });
    if (!back) {
      a.append(setAct(el('a', { className: 'btn', textContent: 'Download', href: url(it.dir ? 'zip' : 'download', p) }), 'dl', it.name));
      a.append(setAct(el('button', { type: 'button', className: 'link', textContent: 'Zip' }), 'zip', it.name));
      if (ext(it.name) === 'zip') a.append(setAct(el('button', { type: 'button', className: 'link', textContent: 'Unzip' }), 'unzip', it.name));
      a.append(setAct(el('button', { type: 'button', className: 'link', textContent: 'Rename' }), 'ren', it.name));
      a.append(setAct(el('button', { type: 'button', className: 'link del', textContent: 'Delete' }), 'del', it.name));
    }
    r.append(a);
    const chk = el('span', { className: 'chk' });
    if (!back) {
      const c = el('input', { type: 'checkbox', className: 'sel', checked: sel.has(p) });
      c.setAttribute('aria-label', 'Select ' + it.name);
      chk.append(c);
    }
    r.prepend(chk);
    return r;
  }

  function renderRows(items) {
    const f = document.createDocumentFragment();
    if (cwd) { const b = rowEl({ name: '..', dir: true, size: 0, mtime: 0 }, true); b.dataset.back = '1'; f.append(b); }
    for (const it of items) f.append(rowEl(it, false));
    if (!items.length) f.append(el('div', { className: 'row' }, el('span'), el('span', { className: 'num', textContent: 'Folder is empty' })));
    $('#rows').replaceChildren(f);
    const here = new Set(items.map(i => join(cwd, i.name)));
    for (const p of [...sel]) if (!here.has(p)) sel.delete(p);
    updateBatch();
  }

  const go = p => { cwd = p; sel.clear(); lastSel = null; refresh(); };

  const skipNote = ex => ex && ex.length ? ' (skipped ' + [...new Set(ex.map(n => n.split('/').pop()))].join(', ') + ')' : '';

  const actions = {
    zip: guard(async r => { const x = await post('compress', r.dataset.p); say('Created ' + x.file.split('/').pop() + skipNote(x.excluded)); refreshSoon(); }),
    unzip: guard(async r => { say('Unzipping...'); const x = await post('unzip', r.dataset.p); say('Unzipped to ' + x.folder); refreshSoon(); }),
    del: guard(async r => { await post('delete', r.dataset.p); r.remove(); say('Deleted ' + r.dataset.n); }),
    ren: r => inlineRename(r)
  };

  $('#rows').addEventListener('click', e => {
    const c = e.target.closest && e.target.closest('input.sel');
    if (!c) return;
    const boxes = [...document.querySelectorAll('#rows input.sel')];
    if (e.shiftKey && lastSel && lastSel !== c && boxes.includes(lastSel)) {
      const a = boxes.indexOf(lastSel), b = boxes.indexOf(c);
      boxes.slice(Math.min(a, b), Math.max(a, b) + 1).forEach(x => { x.checked = c.checked; setSel(x.closest('.row').dataset.p, c.checked); });
    } else setSel(c.closest('.row').dataset.p, c.checked);
    lastSel = c;
    updateBatch();
  });
  $('#selAll').onclick = e => {
    document.querySelectorAll('#rows input.sel').forEach(x => { x.checked = e.target.checked; setSel(x.closest('.row').dataset.p, e.target.checked); });
    updateBatch();
  };

  $('#rows').addEventListener('click', e => {
    if (e.target.closest('input')) return;
    const r = e.target.closest('.row');
    if (!r || !r.dataset.p && r.dataset.p !== '') return;
    const b = e.target.closest('[data-a]');
    if (b) { if (actions[b.dataset.a]) actions[b.dataset.a](r); return; }
    if (e.target.closest('.name')) {
      if (r.dataset.back || r.dataset.d) go(r.dataset.p); else openFile(r.dataset.p, r.dataset.n);
    }
  });

  function inlineRename(r) {
    const nm = r.querySelector('.name');
    const old = r.dataset.n;
    const i = el('input', { className: 'edit', value: old, dir: 'auto', autocomplete: 'off', spellcheck: false });
    nm.replaceChildren(i);
    i.setAttribute('aria-label', 'New name');
    i.focus();
    const dot = old.lastIndexOf('.');
    i.setSelectionRange(0, dot > 0 ? dot : old.length);
    let done = false;
    const finish = async ok => {
      if (done) return;
      done = true;
      const v = i.value.trim();
      if (!ok || !v || v === old) { nm.textContent = old; return; }
      try {
        await post('rename', r.dataset.p, undefined, '&to=' + enc(v.includes('/') ? v : join(up(r.dataset.p), v)));
        refreshSoon();
      } catch (e) { nm.textContent = old; say(e.message, true); }
    };
    i.onkeydown = e => { if (e.key === 'Enter') finish(true); else if (e.key === 'Escape') finish(false); };
    i.onblur = () => finish(false);
    nm.append(okBtn(() => finish(true)));
  }

  function okBtn(fn) {
    const b = el('button', { type: 'button', className: 'primary', textContent: 'OK', onclick: fn });
    b.setAttribute('aria-label', 'Confirm');
    b.onmousedown = e => e.preventDefault();
    return b;
  }

  function startCreate(isDir) {
    const r = el('div', { className: 'row' + (isDir ? ' dir' : '') });
    const i = el('input', { className: 'edit', placeholder: isDir ? 'Folder name' : 'File name', dir: 'auto', autocomplete: 'off', spellcheck: false });
    r.append(el('span'), el('span', { className: 'name' }, i), el('span'), el('span'), el('span'));
    i.setAttribute('aria-label', isDir ? 'New folder name' : 'New file name');
    $('#rows').prepend(r);
    i.focus();
    let done = false;
    const finish = async ok => {
      if (done) return;
      done = true;
      const n = i.value.trim();
      r.remove();
      if (!ok || !n) return;
      try {
        if (isDir) { await post('mkdir', join(cwd, n)); await refresh(); }
        else { await post('write', join(cwd, n), ''); await refresh(); openFile(join(cwd, n), n.split('/').pop()); }
      } catch (e) { say(e.message, true); }
    };
    i.onkeydown = e => { if (e.key === 'Enter') finish(true); else if (e.key === 'Escape') finish(false); };
    i.onblur = () => finish(false);
    r.querySelector('.name').append(okBtn(() => finish(true)));
  }

  const modal = $('#modal');
  const closeModal = () => { modal.style.display = 'none'; $('#mbody').replaceChildren(); refreshSoon(); };

  function openFile(p, name) {
    const x = ext(name);
    const raw = url('raw', p);
    const body = $('#mbody');
    body.replaceChildren();
    $('#mtitle').textContent = p;
    $('#mextra').replaceChildren(el('a', { className: 'btn', textContent: 'Download', href: url('download', p) }));
    if (IMG.has(x)) body.append(el('img', { src: raw }));
    else if (VID.has(x)) body.append(el('video', { src: raw, controls: true, autoplay: true }));
    else if (AUD.has(x)) body.append(el('audio', { src: raw, controls: true, autoplay: true }));
    else if (x === 'pdf') body.append(el('iframe', { src: raw }));
    else if (TXT.has(x) || !x) return openText(p);
    else body.textContent = 'No preview for this file type, use Download';
    modal.style.display = 'flex';
  }

  const openText = guard(async p => {
    const { content } = await api('read', p);
    const ta = el('textarea', { value: content, spellcheck: false });
    const save = guard(async () => { await post('write', p, ta.value); say('Saved ' + p + ' at ' + timeFmt.format(new Date())); });
    $('#mbody').replaceChildren(ta);
    $('#mextra').prepend(el('button', { type: 'button', className: 'primary', textContent: 'Save', onclick: save }));
    ta.onkeydown = e => { if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); save(); } };
    modal.style.display = 'flex';
    ta.focus();
  });

  $('#mclose').onclick = closeModal;

  function upload(files) {
    return new Promise((res, rej) => {
      const fd = new FormData();
      [...files].forEach(f => fd.append('files[]', f));
      const x = new XMLHttpRequest();
      x.open('POST', url('upload', cwd));
      x.setRequestHeader('X-Requested-With', 'local-files');
      x.setRequestHeader('X-Actor', 'ui');
      x.upload.onprogress = e => { if (e.lengthComputable) say('Uploading ' + Math.round(e.loaded / e.total * 100) + '%'); };
      x.onload = () => {
        let j = {};
        try { j = JSON.parse(x.responseText); } catch { }
        x.status < 300 ? res(j) : rej(new Error(j.error || 'HTTP ' + x.status));
      };
      x.onerror = () => rej(new Error('Upload failed'));
      x.send(fd);
    });
  }
  const doUpload = guard(async files => { if (!files.length) return; await upload(files); say('Upload complete'); refreshSoon(); });

  $('#up').onclick = () => showTab('up');
  $('#upPick').onclick = () => $('#picker').click();
  $('#picker').onchange = e => { doUpload(e.target.files); e.target.value = ''; };
  $('#upSave').onclick = guard(async () => {
    const n = $('#upName').value.trim();
    if (!n) throw new Error('Enter a file name');
    await folderAPI.upload(join(cwd, n), $('#upText').value, { base64: $('#upB64').checked });
    say('Uploaded ' + n);
    $('#upName').value = ''; $('#upText').value = '';
  });
  let dragN = 0;
  addEventListener('dragenter', e => { e.preventDefault(); dragN += 1; $('#drop').style.display = 'flex'; });
  addEventListener('dragleave', () => { dragN -= 1; if (dragN <= 0) { dragN = 0; $('#drop').style.display = 'none'; } });
  addEventListener('dragover', e => e.preventDefault());
  addEventListener('drop', e => { e.preventDefault(); dragN = 0; $('#drop').style.display = 'none'; doUpload(e.dataTransfer.files); });

  $('#mkfile').onclick = () => startCreate(false);
  $('#mkdir').onclick = () => startCreate(true);
  $('#refresh').onclick = refresh;

  function applyTheme(t) {
    document.documentElement.style.colorScheme = t || 'light dark';
    $('#theme').textContent = t === 'dark' ? 'Light' : t === 'light' ? 'Dark' : 'Theme';
  }
  let theme = store.get('theme');
  applyTheme(theme);
  $('#theme').onclick = () => {
    const dark = theme ? theme === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches;
    theme = dark ? 'light' : 'dark';
    store.set('theme', theme);
    applyTheme(theme);
  };

  const drawer = $('#drawer');
  let tab = '';
  function showTab(name) {
    tab = name;
    drawer.classList.add('open');
    document.querySelectorAll('.tab').forEach(b => b.classList.toggle('on', b.dataset.tab === name));
    document.querySelectorAll('.pane').forEach(p => p.classList.toggle('on', p.id === 'pane-' + name));
    if (name === 'term') $('#termIn').focus();
    if (name === 'log') loadLog();
    if (name === 'up') $('#upName').focus();
  }
  const toggleTab = name => { if (drawer.classList.contains('open') && tab === name) drawer.classList.remove('open'); else showTab(name); };
  $('#bTerm').onclick = () => toggleTab('term');
  $('#bLog').onclick = () => toggleTab('log');
  $('#bMuse').onclick = () => toggleTab('muse');
  $('#dClose').onclick = () => drawer.classList.remove('open');
  document.querySelectorAll('.tab').forEach(b => { b.onclick = () => showTab(b.dataset.tab); });

  addEventListener('keydown', e => {
    if (e.key === 'Escape' && modal.style.display === 'flex') closeModal();
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'j') { e.preventDefault(); toggleTab('term'); }
  });

  let brief = '';
  const briefReady = fetch('/MUSE.md', { cache: 'no-store' }).then(r => r.text()).then(t => { brief = t.trim(); $('#briefView').textContent = brief; }).catch(() => { $('#briefView').textContent = 'MUSE.md could not be loaded'; });
  $('#copyBrief').onclick = () => say(copyText(brief) ? 'Instructions copied' : 'Copy failed, select the text and copy it manually');

  function buildShells() {
    const box = $('#shells');
    box.replaceChildren();
    info.shells.forEach(s => {
      box.append(el('button', {
        type: 'button', textContent: s === 'powershell' ? 'PowerShell' : s === 'cmd' ? 'CMD' : 'sh',
        onclick: () => { shell = s; store.set('shell', s); markShell(); $('#termIn').focus(); }
      }));
    });
    const saved = store.get('shell');
    shell = info.shells.includes(saved) ? saved : info.shells[0];
    markShell();
  }
  function markShell() {
    [...$('#shells').children].forEach((b, i) => b.classList.toggle('on', info.shells[i] === shell));
  }
  function promptText() {
    const base = info.abs || root;
    return base + (cwd ? (info.os === 'windows' ? '\\' : '/') + cwd.replaceAll('/', info.os === 'windows' ? '\\' : '/') : '');
  }
  const updatePrompt = () => { $('#prompt').textContent = promptText(); $('#prompt').title = promptText(); };

  const out = $('#termOut');
  function addOut(cls, text) {
    const d = el('div', { className: cls, textContent: text });
    out.append(d);
    out.scrollTop = out.scrollHeight;
  }

  async function runCmd() {
    const input = $('#termIn');
    const cmd = input.value.trim();
    if (!cmd || running) return;
    history.push(cmd);
    hIndex = history.length;
    input.value = '';
    if (/^(cls|clear)$/i.test(cmd)) { out.replaceChildren(); return; }
    addOut('t-cmd', promptText() + '> ' + cmd);
    running = true;
    $('#termRun').disabled = true;
    try {
      const r = await post('exec', cwd, cmd, '&shell=' + shell + '&timeout=0');
      if (r.out) addOut('', r.out.replace(/\s+$/, ''));
      if (r.err) addOut('t-err', r.err.replace(/\s+$/, ''));
      addOut('t-meta', r.timedOut ? 'timed out' : 'exit ' + r.code + ' in ' + r.ms + ' ms');
      refreshSoon();
    } catch (e) { addOut('t-err', e.message); }
    running = false;
    $('#termRun').disabled = false;
    input.focus();
  }
  $('#termRun').onclick = runCmd;
  $('#termIn').onkeydown = e => {
    if (e.key === 'Enter') runCmd();
    else if (e.key === 'ArrowUp' && history.length) { hIndex = Math.max(0, hIndex - 1); e.target.value = history[hIndex] || ''; e.preventDefault(); }
    else if (e.key === 'ArrowDown' && history.length) { hIndex = Math.min(history.length, hIndex + 1); e.target.value = history[hIndex] || ''; e.preventDefault(); }
    else if (e.key.toLowerCase() === 'l' && e.ctrlKey) { out.replaceChildren(); e.preventDefault(); }
  };

  async function loadLog() {
    try {
      const d = await api('log', '', {}, '');
      const f = document.createDocumentFragment();
      for (const e of d.items.reverse()) {
        const target = e.cmd ? '[' + e.shell + '] ' + e.cmd : e.to ? e.path + ' to ' + e.to : e.files ? e.path + ' ' + e.files.join(', ') : e.path || '';
        const row = el('div', { className: 'lr' + (e.ok ? '' : ' bad') });
        row.append(
          el('span', { className: 'm', textContent: timeFmt.format(new Date(e.ts)) }),
          el('span', { className: 'm', textContent: e.actor }),
          el('span', { textContent: e.action }),
          el('span', { className: 'd', textContent: target + (e.error ? '  ' + e.error : ''), title: target }),
          el('span', { className: 'm', textContent: e.ms + ' ms' })
        );
        f.append(row);
      }
      $('#logList').replaceChildren(f);
    } catch { }
  }
  setInterval(() => { if (drawer.classList.contains('open') && tab === 'log' && !document.hidden) loadLog(); }, 1500);

  const clean = s => String(s || '').replace(/^\/+|\/+$/g, '');
  const topOnly = ps => ps.filter(p => !ps.some(q => q !== p && p.startsWith(q + '/')));
  async function batchRun(action, paths, o = {}, who = 'ui') {
    paths = topOnly([...new Set(paths.map(clean))]);
    if (!paths.length) throw new Error('Nothing selected');
    const to = clean(o.to);
    const ok = [], failed = [];
    if (action === 'zip' || action === 'download') {
      const q = (action === 'zip' && to ? '&to=' + enc(to) : '') + (o.all ? '&all=1' : '');
      const body = JSON.stringify(paths);
      if (action === 'zip') {
        const r = await post('compress', '', body, q, who);
        return { ok: [r.file], failed, file: r.file, entries: r.entries, excluded: r.excluded || [] };
      }
      const r = await post('ziptmp', '', body, q, who);
      return { ok: paths, failed, name: r.name, entries: r.entries, excluded: r.excluded || [], url: location.origin + '/api/zipget?token=' + r.token + '&name=' + enc(r.name) };
    }
    for (const p of paths) {
      const name = p.split('/').pop();
      try {
        if (action === 'delete') await post('delete', p, undefined, '', who);
        else if (action === 'move') await post('rename', p, undefined, '&to=' + enc(join(to, name)), who);
        else if (action === 'copy') await post('copy', p, undefined, '&to=' + enc(join(to, name)), who);
        else if (action === 'unzip') {
          if (!/\.zip$/i.test(name)) throw new Error('not a zip file');
          await post('unzip', p, undefined, to ? '&to=' + enc(join(to, name.replace(/\.zip$/i, ''))) : '', who);
        } else throw new Error('unknown batch action ' + action);
        ok.push(p);
      } catch (e) { failed.push({ path: p, error: e.message }); }
    }
    return { ok, failed };
  }
  const WORD = { delete: 'Deleted', move: 'Moved', copy: 'Copied', unzip: 'Unzipped', zip: 'Zipped', download: 'Downloading' };
  function report(action, r) {
    const f = r.failed.length ? ', ' + r.failed.length + ' failed: ' + r.failed.map(x => x.path + ' (' + x.error + ')').join('; ') : '';
    const what = action === 'zip' ? 'Created ' + r.file : action === 'download' ? 'Downloading ' + r.name : WORD[action] + ' ' + r.ok.length + ' item(s)';
    say(what + skipNote(r.excluded) + f, r.failed.length > 0);
  }
  function triggerDownload(u) {
    const a = el('a', { href: u });
    a.download = '';
    document.body.append(a);
    a.click();
    a.remove();
  }
  const runBatch = action => guard(async () => {
    const needTo = action === 'move' || action === 'copy';
    const to = $('#batchTo').value.trim();
    if (needTo && !to) throw new Error('Enter a destination folder in the box (use / for the controlled folder root)');
    const r = await batchRun(action, [...sel], { to: needTo ? to : '' });
    if (action === 'download') triggerDownload(r.url);
    report(action, r);
    if (action !== 'download' || !r.failed.length) { sel.clear(); lastSel = null; }
    refreshSoon();
  });
  [['bZip', 'zip'], ['bDl', 'download'], ['bUnzip', 'unzip'], ['bMove', 'move'], ['bCopy', 'copy'], ['bDel', 'delete']].forEach(([id, a]) => { $('#' + id).onclick = runBatch(a); });
  $('#bClear').onclick = () => { sel.clear(); lastSel = null; document.querySelectorAll('#rows input.sel').forEach(x => { x.checked = false; }); updateBatch(); };
  $('#batchTo').onkeydown = e => { if (e.key === 'Enter') { e.preventDefault(); $('#bMove').click(); } };

  const M = 'muse';
  const folderAPI = {
    ready: () => true,
    state: () => ({ root, cwd, shell, os: info.os }),
    go: p => { go(p); return true; },
    notify: m => { toast(m); return true; },
    brief: async () => { await briefReady; return brief; },
    info: async () => (await api('info', '', {}, '', M)),
    list: async (p = '') => (await api('list', p, {}, '', M)).items,
    read: async p => (await api('read', p, {}, '', M)).content,
    write: async (p, t) => { await post('write', p, t, '', M); say('Wrote ' + p); refreshSoon(); return true; },
    mkdir: async p => { await post('mkdir', p, undefined, '', M); say('Created folder ' + p); refreshSoon(); return true; },
    remove: async p => { await post('delete', p, undefined, '', M); say('Deleted ' + p); refreshSoon(); return true; },
    rename: async (p, to) => { await post('rename', p, undefined, '&to=' + enc(to), M); say('Renamed ' + p + ' to ' + to); refreshSoon(); return true; },
    compress: async (p, to = '', o = {}) => {
      const many = Array.isArray(p);
      const r = await post('compress', many ? '' : p, many ? JSON.stringify(p) : undefined, (to ? '&to=' + enc(to) : '') + (o.all ? '&all=1' : ''), M);
      say('Created ' + r.file + skipNote(r.excluded));
      refreshSoon();
      return r;
    },
    copy: async (p, to) => { const r = await post('copy', p, undefined, '&to=' + enc(to), M); say('Copied ' + p + ' to ' + r.path); refreshSoon(); return r; },
    batch: async (action, paths, o = {}) => { const r = await batchRun(action, paths, o, M); report(action, r); refreshSoon(); return r; },
    select: paths => { sel.clear(); (paths || []).forEach(p => sel.add(clean(p))); document.querySelectorAll('#rows input.sel').forEach(x => { x.checked = sel.has(x.closest('.row').dataset.p); }); updateBatch(); return [...sel]; },
    unzip: async (p, to = '') => { const r = await post('unzip', p, undefined, to ? '&to=' + enc(to) : '', M); say('Unzipped ' + p); refreshSoon(); return r; },
    exec: async (command, o = {}) => {
      const r = await post('exec', o.path === undefined ? cwd : o.path, command, '&shell=' + (o.shell || info.shells[0]) + '&timeout=' + (o.timeout || 0), M);
      say('Command finished, exit ' + r.code);
      refreshSoon();
      return r;
    },
    upload: async (p, data, o = {}) => {
      const bytes = o.base64 ? Uint8Array.from(atob(data), c => c.charCodeAt(0)) : new TextEncoder().encode(String(data));
      const fd = new FormData();
      fd.append('files[]', new Blob([bytes]), p.split('/').pop());
      await api('upload', up(p), { method: 'POST', body: fd }, '', M);
      say('Uploaded ' + p);
      refreshSoon();
      return true;
    },
    log: async (n = 0) => (await api('log', '', {}, n ? '&n=' + n : '', M)).items,
    url: p => location.origin + url('raw', p)
  };
  window.folderAPI = folderAPI;

  addEventListener('message', async e => {
    const d = e.data;
    if (e.source !== window || !d || d.type !== 'muse:call') return;
    try {
      if (!Object.prototype.hasOwnProperty.call(folderAPI, d.method)) throw new Error('unknown method');
      const value = await folderAPI[d.method](...(d.args || []));
      window.postMessage({ type: 'muse:result', id: d.id, ok: true, value }, '*');
    } catch (err) {
      window.postMessage({ type: 'muse:result', id: d.id, ok: false, error: err.message }, '*');
    }
  });

  (async () => {
    try { info = await api('info'); } catch { }
    buildShells();
    refresh();
  })();
})();
