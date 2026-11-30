// OwnFiles — iletişim kutuları ve menüler.
import { el, t, ICONS, iconEl, fmtBytes, fmtDate, toast, errMsg, OF } from './util.js';
import { get, post, patch, del, qs, download, contentUrl } from './api.js';

/** Modal açar; build(close) içerik düğümünü döner. Promise close(değer) ile çözülür (Esc/arka plan → null). */
export function modal(build, cls = '') {
  return new Promise((resolve) => {
    const back = el('div', { class: 'modal-back' });
    const box = el('div', { class: 'modal ' + cls, role: 'dialog', 'aria-modal': 'true' });
    const prev = document.activeElement;
    const close = (v = null) => { back.remove(); document.removeEventListener('keydown', onKey, true); prev?.focus?.(); resolve(v); };
    const onKey = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(null); } };
    back.addEventListener('mousedown', (e) => { if (e.target === back) close(null); });
    document.addEventListener('keydown', onKey, true);
    box.append(build(close));
    back.append(box);
    document.body.append(back);
    (box.querySelector('[autofocus]') || box.querySelector('input,button'))?.focus();
  });
}

export function promptName(title, value = '', okLabel = t('save')) {
  return modal((close) => {
    const input = el('input', { type: 'text', value, autofocus: true, maxlength: 255, spellcheck: 'false' });
    const f = el('form', { onsubmit: (e) => { e.preventDefault(); const v = input.value; if (v.trim() !== '') close(v); } },
      el('h2', {}, title), input,
      el('div', { class: 'actions' }, el('button', { type: 'button', class: 'btn', onclick: () => close(null) }, t('cancel')), el('button', { type: 'submit', class: 'btn btn-primary' }, okLabel)));
    // Dosya adında uzantıdan önceki kısmı seç
    setTimeout(() => { const dot = value.lastIndexOf('.'); input.setSelectionRange(0, dot > 0 ? dot : value.length); }, 0);
    return f;
  });
}

export function confirmBox(message, okLabel, danger = true) {
  return modal((close) => el('div', {},
    el('h2', {}, message),
    el('div', { class: 'actions' }, el('button', { type: 'button', class: 'btn', onclick: () => close(false) }, t('cancel')),
      el('button', { type: 'button', class: 'btn ' + (danger ? 'btn-primary btn-danger' : 'btn-primary'), autofocus: true, onclick: () => close(true) }, okLabel))));
}

let openMenu = null;
export function closeMenu() { openMenu?.remove(); openMenu = null; }
/** Bağlam menüsü: items = [{icon, label, fn, danger}] | 'sep'. */
export function showMenu(x, y, items) {
  closeMenu();
  const m = el('div', { class: 'menu', role: 'menu' });
  for (const it of items) {
    if (it === 'sep') { m.append(el('hr')); continue; }
    m.append(el('button', { type: 'button', role: 'menuitem', class: it.danger ? 'danger' : '', html: (ICONS[it.icon] || '') }, it.label));
    m.lastChild.addEventListener('click', () => { closeMenu(); it.fn(); });
  }
  document.body.append(m);
  const r = m.getBoundingClientRect();
  m.style.left = Math.max(8, Math.min(x, innerWidth - r.width - 8)) + 'px';
  m.style.top = Math.max(8, Math.min(y, innerHeight - r.height - 8)) + 'px';
  openMenu = m;
  m.querySelector('button')?.focus();
  setTimeout(() => document.addEventListener('mousedown', (e) => { if (!m.contains(e.target)) closeMenu(); }, { once: true }), 0);
  m.addEventListener('keydown', (e) => {
    const bs = [...m.querySelectorAll('button')], i = bs.indexOf(document.activeElement);
    if (e.key === 'ArrowDown') { e.preventDefault(); bs[(i + 1) % bs.length].focus(); }
    if (e.key === 'ArrowUp') { e.preventDefault(); bs[(i - 1 + bs.length) % bs.length].focus(); }
    if (e.key === 'Escape') closeMenu();
  });
}

/** Klasör seçici (taşı/kopyala). excludeIds klasörleri ve altları seçilemez. Seçilen klasör id'si (kök: 'root') ya da null. */
export function pickFolder(title, okLabel, startId = null, excludeIds = []) {
  return modal((close) => {
    let cur = startId;
    const pathBox = el('div', { class: 'picker-path' });
    const list = el('div', { class: 'picker' });
    const ok = el('button', { type: 'button', class: 'btn btn-primary', onclick: () => close(cur ?? 'root') }, okLabel);
    async function load(id) {
      cur = id;
      const r = await get('nodes' + qs({ parent: id ?? 'root' }));
      pathBox.replaceChildren(el('button', { type: 'button', onclick: () => load(null) }, t('root')),
        ...(r.folder?.path || []).flatMap((p) => [' › ', el('button', { type: 'button', onclick: () => load(p.id) }, p.name)]));
      const folders = r.nodes.filter((n) => n.kind === 'folder' && !excludeIds.includes(n.id));
      list.replaceChildren(...folders.map((f) => el('button', { type: 'button', onclick: () => load(f.id) }, iconEl(f, false), f.name)));
      if (!folders.length) list.append(el('div', { class: 'note', style: 'padding:12px' }, t('empty_folder')));
      ok.disabled = excludeIds.includes(id);
    }
    load(startId).catch((e) => toast(errMsg(e)));
    return el('div', {}, el('h2', {}, title), pathBox, list,
      el('div', { class: 'actions' }, el('button', { type: 'button', class: 'btn', onclick: () => close(null) }, t('cancel')), ok));
  }, 'wide');
}

/** Yükleme çakışması: 'version' | 'keep_both' | 'skip' ve "diğerlerine uygula". */
export function conflictBox(name, many) {
  return modal((close) => {
    const all = el('input', { type: 'checkbox' });
    const pick = (v) => close({ choice: v, all: all.checked });
    return el('div', {}, el('h2', {}, t('conflict_title', { name })),
      many ? el('label', { class: 'check' }, all, t('apply_all')) : null,
      el('div', { class: 'actions' },
        el('button', { type: 'button', class: 'btn', onclick: () => pick('skip') }, t('conflict_skip')),
        el('button', { type: 'button', class: 'btn', onclick: () => pick('keep_both') }, t('conflict_keep')),
        el('button', { type: 'button', class: 'btn btn-primary', autofocus: true, onclick: () => pick('version') }, t('conflict_version'))));
  });
}

/** Paylaşım iletişim kutusu: yeni bağlantı oluşturma ve etkin bağlantıları yönetme. */
export function shareDialog(node) {
  return modal((close) => {
    const exp = el('select', {}, el('option', { value: '' }, t('share_never')),
      ...[1, 7, 30, 90].map((d) => el('option', { value: d, selected: d === 7 }, t('share_days', { n: d }))));
    const pw = el('input', { type: 'password', autocomplete: 'new-password', minlength: 6 });
    const dl = el('input', { type: 'checkbox', checked: true });
    const err = el('div', { class: 'err' });
    const result = el('div');
    const existing = el('ul', { class: 'vlist' });
    async function loadExisting() {
      const r = await get('shares' + qs({ node_id: node.id }));
      existing.replaceChildren(...r.shares.map((s) => el('li', {},
        el('span', { class: 'grow' }, fmtDate(s.created_at),
          s.expires_at ? ' · ' + t('share_expires', { date: new Date(s.expires_at).toLocaleDateString(OF.locale) }) : '',
          s.has_password ? ' · ' + t('share_protected') : '', !s.allow_download ? ' · ' + t('share_no_download') : '',
          ' · ' + t('share_views', { n: s.access_count })),
        el('button', { type: 'button', class: 'btn btn-danger', onclick: async () => { await del('shares/' + s.id); toast(t('share_revoked')); loadExisting(); } }, t('share_revoke')))));
      existing.previousSibling.hidden = r.shares.length === 0;
    }
    const create = el('button', { type: 'button', class: 'btn btn-primary', onclick: async () => {
      err.textContent = '';
      try {
        const r = await post('shares', { node_id: node.id, expires_in_days: exp.value ? Number(exp.value) : null, password: pw.value || null, allow_download: dl.checked });
        const inp = el('input', { type: 'text', value: r.url, readonly: true });
        const copy = async () => { try { await navigator.clipboard.writeText(r.url); } catch { inp.select(); document.execCommand('copy'); } toast(t('share_copied')); };
        result.replaceChildren(el('label', {}, t('share_link')), el('div', { class: 'linkbox' }, inp, el('button', { type: 'button', class: 'btn btn-primary', onclick: copy }, t('share_copy'))),
          el('div', { class: 'actions' }, el('a', { class: 'btn', href: 'https://wa.me/?text=' + encodeURIComponent(node.name + ' ' + r.url), target: '_blank', rel: 'noopener noreferrer' }, t('share_whatsapp'))),
          el('p', { class: 'note' }, t('share_once')));
        inp.select();
        pw.value = '';
        loadExisting();
      } catch (e) { err.textContent = e.extra?.field === 'password' ? '≥ 6' : errMsg(e); }
    } }, t('share_create'));
    loadExisting().catch(() => {});
    return el('div', {}, el('h2', {}, t('share_title', { name: node.name })),
      el('label', {}, t('share_expiry')), exp, el('label', {}, t('share_password')), pw,
      el('label', { class: 'check' }, dl, t('share_allow_download')), err,
      el('div', { class: 'actions' }, el('button', { type: 'button', class: 'btn', onclick: () => close() }, t('close')), create),
      result, el('h2', { style: 'margin-top:18px', hidden: true }, t('share_existing')), existing);
  }, 'wide');
}

export function versionsDialog(node, onChange) {
  return modal((close) => {
    const list = el('ul', { class: 'vlist' });
    async function load() {
      const r = await get(`nodes/${node.id}/versions`);
      list.replaceChildren(...r.versions.map((v) => el('li', {},
        el('span', { class: 'grow' }, new Date(v.created_at).toLocaleString(OF.locale), ' · ', fmtBytes(v.size), ' ', v.is_current ? el('span', { class: 'tag' }, t('current')) : ''),
        el('button', { type: 'button', class: 'btn', onclick: () => download(`/api/v1/nodes/${node.id}/versions/${v.id}/content`) }, t('download')),
        v.is_current ? null : el('button', { type: 'button', class: 'btn', onclick: async () => {
          try { await post(`nodes/${node.id}/versions/${v.id}/restore`); toast(t('version_restored')); onChange?.(); load(); } catch (e) { toast(errMsg(e)); }
        } }, t('restore')))));
    }
    load().catch((e) => toast(errMsg(e)));
    return el('div', {}, el('h2', {}, t('versions_title', { name: node.name })), list,
      el('div', { class: 'actions' }, el('button', { type: 'button', class: 'btn', onclick: () => close() }, t('close'))));
  }, 'wide');
}

export { contentUrl };
