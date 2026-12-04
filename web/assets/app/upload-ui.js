// Ortak yükleme arayüzü (OwnMemories ve OwnFiles'ta aynı dosya; değiştirirsen ikisini birlikte güncelle):
// sağ alttaki yükleme paneli (#uploads) ve tam sayfa "Yüklemeler" görünümü (#/uploads).
// Uygulamaya özgü her şey deps ile gelir: h (DOM), t (çeviri), bytes (boyut biçimi), locale, api, pickFiles, hrefFor, confirm, toast.
import { ACTIVE, FINISHED } from './upload-queue.js';

const SVG = (d, cls = '') => `<svg viewBox="0 0 24 24" aria-hidden="true"${cls ? ` class="${cls}"` : ''}>${d}</svg>`;
const IC = {
  pause: SVG('<path d="M8 5.5v13M16 5.5v13"/>'),
  play: SVG('<path d="M7.5 5.5v13l11-6.5Z"/>'),
  close: SVG('<path d="m6.5 6.5 11 11M17.5 6.5l-11 11"/>'),
  retry: SVG('<path d="M5 12a7 7 0 1 0 2.1-5M5 4.5V9h4.5"/>'),
  open: SVG('<path d="M9.5 6.5 15 12l-5.5 5.5"/>'),
  file: SVG('<path d="M13.5 3.5H7a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V9Z"/><path d="M13.5 3.5V9H19"/>'),
  up: SVG('<path d="M12 16V4m0 0-4.5 4.5M12 4l4.5 4.5M5 15v4h14v-4"/>'),
  phone: SVG('<rect x="7" y="3" width="10" height="18" rx="2.2"/><path d="M11 17.5h2"/>'),
};

const STATE_CLASS = { done: 'ok', duplicate: 'ok', skipped: 'mut', failed: 'err', canceled: 'mut', expired: 'mut', paused: 'paused', detached: 'paused' };

export function createUploadUI(queue, deps) {
  const { h, t, bytes } = deps;
  const L = (k, v) => t('up_' + k, v);
  const ib = (icon, label, fn, cls = '') => h('button', { type: 'button', class: 'upx-ib ' + cls, title: label, 'aria-label': label, html: IC[icon], onclick: (e) => { e.stopPropagation(); fn(); } });
  const pct = (j) => (j.size ? Math.min(100, Math.round((j.sent * 100) / j.size)) : (FINISHED.includes(j.status) ? 100 : 0));
  const speed = (b) => L('speed', { v: bytes(Math.round(b)) });
  function eta(sec) {
    if (sec === null || !isFinite(sec)) return '';
    if (sec < 60) return L('eta_s', { n: Math.max(1, Math.round(sec)) });
    if (sec < 3600) return L('eta_m', { n: Math.round(sec / 60) });
    return L('eta_h', { h: Math.floor(sec / 3600), m: Math.round((sec % 3600) / 60) });
  }
  function stateText(j) {
    if (j.status === 'running') {
      const parts = [j.sent ? `${bytes(j.sent)} / ${bytes(j.size)}` : L('st_running')];
      if (j.speed > 0) parts.push(speed(j.speed));
      return parts.join(' · ');
    }
    if (j.status === 'paused' || j.status === 'detached') return L('st_' + j.status) + (j.sent ? ` · ${bytes(j.sent)} / ${bytes(j.size)}` : '');
    if (j.status === 'failed' && j.error) return `${L('st_failed')}: ${j.error}`;
    return L('st_' + j.status);
  }
  function actions(j, { page = false } = {}) {
    const out = [];
    if (j.status === 'running' || j.status === 'queued') out.push(ib('pause', L('pause'), () => queue.pause(j)));
    if (j.status === 'paused') out.push(ib('play', L('resume'), () => queue.resume(j)));
    if (j.status === 'failed' && j.file) out.push(ib('retry', L('retry'), () => queue.retry(j)));
    if (j.status === 'detached') out.push(ib('file', L('pick_resume'), () => pickFor(j)));
    if (ACTIVE.includes(j.status) || (j.status === 'failed' && j.serverId)) out.push(ib('close', L('cancel'), () => cancel(j), 'danger'));
    if (page && j.ref && (j.status === 'done' || j.status === 'duplicate')) {
      const href = deps.hrefFor({ ref: j.ref });
      if (href) out.push(h('a', { class: 'upx-ib', href, title: L('open'), 'aria-label': L('open'), html: IC.open }));
    }
    return out;
  }
  async function cancel(j) {
    if (j.sent > 0 && !(await deps.confirm(L('cancel_title'), L('cancel_text', { name: j.name }), L('cancel_title')))) return;
    queue.cancel(j);
  }
  function pickFor(j) {
    const input = h('input', { type: 'file', hidden: true });
    input.addEventListener('change', () => {
      const f = input.files?.[0];
      input.remove();
      if (!f) return;
      if (f.size !== j.size) { deps.toast(L('pick_mismatch', { name: j.name, size: bytes(j.size) })); return; }
      if (f.name === j.name) { queue.attach(j, f); return; }
      deps.confirm(L('pick_rename_title'), L('pick_rename', { a: f.name, b: j.name }), L('resume')).then((ok) => { if (ok) queue.attach(j, f); });
    });
    document.body.append(input);
    input.click();
  }
  function pickMany() {
    const input = h('input', { type: 'file', multiple: true, hidden: true });
    input.addEventListener('change', () => {
      const files = [...(input.files || [])];
      input.remove();
      if (!files.length) return;
      const left = queue.attachMany(files);
      if (left.length) deps.toast(L('pick_unmatched', { n: left.length }));
    });
    document.body.append(input);
    input.click();
  }

  /** Bir işin satırı: anahtarlı önbellekle yerinde güncellenir (düğmeler her karede yeniden çizilmesin). */
  function rowCache(page) {
    const cache = new Map();
    return (j) => {
      let r = cache.get(j.id);
      if (!r) {
        const name = h('span', { class: 'upx-name-t', title: j.relPath ? j.relPath + '/' + j.name : j.name }, j.relPath ? j.relPath + '/' + j.name : j.name);
        const size = h('span', { class: 'upx-size' });
        const state = h('span', { class: 'up-state upx-state' });
        const bar = h('i', {});
        const prog = h('div', { class: 'upx-bar', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100' }, bar);
        const acts = h('div', { class: 'upx-acts' });
        const li = h('li', { class: 'upx-row' }, h('div', { class: 'upx-main' }, h('div', { class: 'up-name upx-name' }, name, size), prog, state), acts);
        r = { li, size, state, bar, prog, acts, key: '' };
        cache.set(j.id, r);
      }
      const p = pct(j);
      r.li.className = 'upx-row ' + (STATE_CLASS[j.status] || '') + (j.status === 'running' ? ' run' : '');
      r.li.classList.toggle('ok', j.status === 'done' || j.status === 'duplicate');
      r.li.classList.toggle('err', j.status === 'failed');
      r.size.textContent = bytes(j.size);
      r.state.textContent = stateText(j);
      r.bar.style.width = p + '%';
      r.prog.setAttribute('aria-valuenow', String(p));
      const key = `${j.status}:${!!j.file}:${!!j.ref}:${page}`;
      if (key !== r.key) { r.key = key; r.acts.replaceChildren(...actions(j, { page })); }
      return r.li;
    };
  }

  /* --------------------------------------------------------------- sağ alt panel */

  const panel = document.getElementById('uploads');
  const panelRow = rowCache(false);
  let panelOpen = false;
  let closeTimer = null;
  let seen = new Set(); // panel kapatılınca o ana kadarki bitmiş işler gizlenir
  const head = { title: h('strong', { class: 'upx-title' }), sub: h('div', { class: 'upx-sub' }), toggle: h('div', { class: 'upx-tg' }) };
  const list = h('ul', { class: 'up-list upx-list' });
  const note = h('div', { class: 'upx-note', hidden: true });

  function buildPanel() {
    panel.classList.add('upx-panel');
    panel.replaceChildren(
      h('header', { class: 'up-head upx-head' },
        h('div', { class: 'upx-titles' }, head.title, head.sub),
        head.toggle,
        h('a', { class: 'upx-link', href: '#/uploads', onclick: () => hidePanel() }, L('see_all')),
        h('button', { type: 'button', class: 'upx-ib', title: t('close'), 'aria-label': t('close'), html: IC.close, onclick: () => hidePanel() })),
      note, list);
  }

  function hidePanel() {
    clearTimeout(closeTimer);
    panelOpen = false;
    panel.hidden = true;
    for (const j of queue.jobs) if (FINISHED.includes(j.status)) seen.add(j.id);
  }

  function showPanel() { if (!panel.firstChild) buildPanel(); panelOpen = true; panel.hidden = false; }

  function renderPanel() {
    if (location.hash.startsWith('#/uploads')) { if (panelOpen) { panel.hidden = true; panelOpen = false; } return; }
    const jobs = queue.jobs.filter((j) => j.status !== 'detached' && !seen.has(j.id));
    const s = queue.stats();
    if (!panelOpen) return;
    head.title.textContent = s.active ? L('panel_active', { n: s.active }) : L('panel_done', { n: s.done + s.duplicate + s.skipped });
    head.sub.textContent = s.active ? [s.total ? `${Math.round((s.sent * 100) / s.total)}%` : '', s.speed > 0 ? speed(s.speed) : '', eta(s.eta)].filter(Boolean).join(' · ') : (s.failed ? L('panel_failed', { n: s.failed }) : '');
    const canPause = s.running + s.queued > 0;
    head.toggle.replaceChildren(canPause ? ib('pause', L('pause_all'), () => queue.pauseAll()) : s.paused ? ib('play', L('resume_all'), () => queue.resumeAll()) : '');
    note.hidden = !s.detached;
    if (s.detached) note.replaceChildren(h('span', {}, L('detached_note', { n: s.detached })), h('a', { href: '#/uploads', onclick: () => hidePanel() }, L('show')));
    list.replaceChildren(...jobs.map(panelRow));
    clearTimeout(closeTimer);
    // Hatasız bittiyse panel birkaç saniye sonra kendiliğinden kapanır; hata varsa kullanıcı görsün diye açık kalır.
    if (!s.active && !s.failed && jobs.length) closeTimer = setTimeout(hidePanel, 5000);
  }

  let known = 0;
  queue.on(() => {
    // Yeni iş eklendiyse paneli aç.
    if (queue.jobs.length > known && queue.jobs.slice(known).some((j) => j.status !== 'detached')) showPanel();
    known = queue.jobs.length;
    renderPanel();
    pageUpdate?.();
  });
  addEventListener('hashchange', () => { if (!location.hash.startsWith('#/uploads') && queue.stats().active && !panelOpen) { showPanel(); renderPanel(); } });

  /* --------------------------------------------------------------- tam sayfa */

  let pageUpdate = null;

  function renderPage(box) {
    const pageRow = rowCache(true);
    const sum = { bar: h('i', {}), text: h('div', { class: 'upx-sum-t' }), meta: h('div', { class: 'upx-sum-m' }) };
    const ctrls = h('div', { class: 'upx-ctrls' });
    const activeList = h('ul', { class: 'upx-list' });
    const detachedList = h('ul', { class: 'upx-list' });
    const activeSec = h('section', { class: 'upx-sec' }, h('h2', {}, L('sec_active')), h('div', { class: 'upx-card' }, h('div', { class: 'upx-sum' }, sum.text, sum.meta, h('div', { class: 'upx-bar big' }, sum.bar)), activeList));
    const detachedSec = h('section', { class: 'upx-sec' },
      h('div', { class: 'upx-sec-h' }, h('h2', {}, L('sec_detached')), h('button', { type: 'button', class: 'btn', onclick: pickMany }, L('pick_many'))),
      h('p', { class: 'upx-hint' }, L('detached_hint')),
      h('div', { class: 'upx-card' }, detachedList));
    const empty = h('div', { class: 'upx-empty' }, h('span', { html: IC.up }), h('p', {}, L('empty_active')));
    const hist = historyBlock();

    box.replaceChildren(h('div', { class: 'upx-page' },
      h('div', { class: 'upx-top' },
        h('div', {}, h('h1', {}, L('title')), h('p', { class: 'upx-hint' }, L('subtitle'))),
        h('div', { class: 'upx-top-acts' }, ctrls, h('button', { type: 'button', class: 'btn btn-primary', html: IC.up, onclick: () => deps.pickFiles() }, h('span', {}, L('upload'))))),
      empty, activeSec, detachedSec, hist.el));

    let doneSeen = queue.jobs.filter((j) => FINISHED.includes(j.status)).length;
    let histTimer = null;
    const update = () => {
      if (!box.isConnected) { pageUpdate = null; return; }
      const s = queue.stats();
      const act = queue.jobs.filter((j) => ['running', 'queued', 'paused'].includes(j.status) || (j.status === 'failed' && j.file));
      const det = queue.jobs.filter((j) => j.status === 'detached');
      activeSec.hidden = !act.length;
      detachedSec.hidden = !det.length;
      empty.hidden = act.length > 0 || det.length > 0;
      activeList.replaceChildren(...act.map(pageRow));
      detachedList.replaceChildren(...det.map(pageRow));
      const p = s.total ? Math.round((s.sent * 100) / s.total) : 0;
      sum.bar.style.width = p + '%';
      sum.text.textContent = L('sum', { n: s.running + s.queued + s.paused, sent: bytes(s.sent), total: bytes(s.total), p });
      sum.meta.textContent = [s.speed > 0 ? speed(s.speed) : '', eta(s.eta), s.paused ? L('sum_paused', { n: s.paused }) : '', s.failed ? L('panel_failed', { n: s.failed }) : ''].filter(Boolean).join(' · ');
      const c = [];
      if (s.running + s.queued) c.push(h('button', { type: 'button', class: 'btn', html: IC.pause, onclick: () => queue.pauseAll() }, h('span', {}, L('pause_all'))));
      if (s.paused) c.push(h('button', { type: 'button', class: 'btn', html: IC.play, onclick: () => queue.resumeAll() }, h('span', {}, L('resume_all'))));
      if (queue.jobs.some((j) => j.status === 'failed' && j.file)) c.push(h('button', { type: 'button', class: 'btn', html: IC.retry, onclick: () => queue.retryFailed() }, h('span', {}, L('retry_failed'))));
      const ck = c.map((b) => b.textContent).join('|');
      if (ctrls.dataset.k !== ck) { ctrls.dataset.k = ck; ctrls.replaceChildren(...c); }
      // Biten iş olunca geçmişi tazele (sunucu satırı yazmış olur).
      const fin = queue.jobs.filter((j) => FINISHED.includes(j.status)).length;
      if (fin !== doneSeen) { doneSeen = fin; clearTimeout(histTimer); histTimer = setTimeout(() => hist.reload(), 800); }
    };
    pageUpdate = update;
    update();
    loadDetached().then(update);
  }

  async function loadDetached() {
    try {
      const rows = await deps.api.pending();
      queue.addDetached(rows.filter((r) => r.source === 'web' && !queue.jobs.some((j) => j.serverId === r.id && j.status !== 'detached')));
    } catch { /* yok say */ }
  }

  function historyBlock() {
    const FILTERS = [['', 'f_all'], ['done,duplicate,skipped', 'f_done'], ['failed,expired', 'f_failed'], ['canceled', 'f_canceled']];
    let filter = '';
    let next = null;
    const list = h('ul', { class: 'upx-list upx-hist' });
    const more = h('button', { type: 'button', class: 'btn', hidden: true, onclick: () => load(false) }, L('more'));
    const chips = h('div', { class: 'upx-chips', role: 'tablist' });
    const clear = h('button', { type: 'button', class: 'btn btn-ghost upx-clear', onclick: async () => {
      if (!(await deps.confirm(L('clear_title'), L('clear_text'), L('clear')))) return;
      try { await deps.api.clearHistory(); load(true); } catch (e) { deps.toast(e.message); }
    } }, L('clear'));
    const emptyH = h('p', { class: 'upx-hint upx-hist-empty', hidden: true }, L('empty_history'));
    function drawChips() {
      chips.replaceChildren(...FILTERS.map(([v, k]) => h('button', { type: 'button', role: 'tab', 'aria-selected': String(filter === v), class: 'upx-chip' + (filter === v ? ' on' : ''), onclick: () => { filter = v; drawChips(); load(true); } }, L(k))));
    }
    function row(it) {
      const href = it.status === 'done' || it.status === 'duplicate' ? deps.hrefFor(it) : null;
      const name = href ? h('a', { href, class: 'upx-name-t' }, it.filename) : h('span', { class: 'upx-name-t' }, it.filename);
      const meta = [bytes(it.size), fmtDate(it.finished_at)];
      if (it.relative_path) meta.unshift(it.relative_path);
      return h('li', { class: 'upx-row hist ' + (STATE_CLASS[it.status] || '') },
        h('div', { class: 'upx-main' },
          h('div', { class: 'upx-name' }, name, it.source === 'ios' ? h('span', { class: 'upx-src', title: L('src_ios'), html: IC.phone }) : ''),
          h('div', { class: 'upx-meta' }, meta.filter(Boolean).join(' · '))),
        h('span', { class: 'upx-badge ' + (STATE_CLASS[it.status] || 'ok'), title: it.error || '' }, L('st_' + it.status)));
    }
    let seq = 0;
    async function load(reset) {
      const my = ++seq;
      if (reset) next = null;
      try {
        const r = await deps.api.history({ status: filter, before: reset ? '' : next, limit: 50 });
        if (my !== seq) return;
        next = r.next;
        const rows = r.items.map(row);
        if (reset) list.replaceChildren(...rows); else list.append(...rows);
        more.hidden = !next;
        emptyH.hidden = list.childElementCount > 0;
        clear.hidden = !list.childElementCount && !filter;
      } catch (e) {
        if (my === seq && reset) { list.replaceChildren(); emptyH.hidden = false; emptyH.textContent = e.message || L('empty_history'); }
      }
    }
    drawChips();
    load(true);
    const el = h('section', { class: 'upx-sec' },
      h('div', { class: 'upx-sec-h' }, h('h2', {}, L('sec_history')), clear),
      chips, h('div', { class: 'upx-card' }, list, emptyH), h('div', { class: 'upx-more' }, more));
    return { el, reload: () => load(true) };
  }

  function fmtDate(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    const now = new Date();
    const time = d.toLocaleTimeString(deps.locale, { hour: '2-digit', minute: '2-digit' });
    if (d.toDateString() === now.toDateString()) return L('today', { time });
    return d.toLocaleDateString(deps.locale, d.getFullYear() === now.getFullYear() ? { day: 'numeric', month: 'short' } : { day: 'numeric', month: 'short', year: 'numeric' }) + ' ' + time;
  }

  // Açılışta sunucuda yarım kalan yüklemeleri öğren: panel "N yarım yükleme" notuyla açılır.
  loadDetached().then(() => { if (queue.stats().detached && !location.hash.startsWith('#/uploads')) { showPanel(); renderPanel(); } });

  return { renderPage, showPanel };
}
