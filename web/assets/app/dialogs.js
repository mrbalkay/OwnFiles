// OwnFiles — iletişim kutuları ve menüler.
import { el, t, ICONS, iconEl, fmtBytes, fmtDate, toast, errMsg, OF, can, copyText } from './util.js';
import { avatar, colorSwatches } from './panel.js';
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

const ROLES = ['viewer', 'commenter', 'editor'];

/**
 * Paylaşım iletişim kutusu (Drive gibi iki bölüm):
 *  1) Kişi ekle — e-posta + rol, erişimi olanlar listesi (rol değiştir / çıkar; üst klasörden gelenler salt okunur)
 *  2) Genel erişim — bağlantı oluşturma ve etkin bağlantılar.
 */
export function shareDialog(node, onChange) {
  return modal((close) => {
    const manage = can(node, 'editor');
    /* ---- kişiler */
    const email = el('input', { type: 'email', placeholder: t('share_people_placeholder'), 'aria-label': t('share_people_placeholder'), autocomplete: 'off', autofocus: true, class: 'grow' });
    const role = el('select', { 'aria-label': t('role') }, ...ROLES.map((r) => el('option', { value: r, selected: r === 'editor' }, t('role_' + r))));
    const perr = el('div', { class: 'err' });
    const members = el('ul', { class: 'members' });
    let changed = false;
    async function loadMembers() {
      const r = await get(`nodes/${node.id}/members`);
      const rows = [el('li', {}, avatar(r.owner.name), el('div', { class: 'grow m-who' }, el('b', {}, r.owner.name + (r.owner.id === OF.user.id ? ' (' + t('you') + ')' : '')), el('span', {}, r.owner.email)),
        el('span', { class: 'm-role' }, t('role_owner')))];
      for (const m of r.members) {
        const me = m.user_id === OF.user.id;
        let ctl;
        if (m.inherited_from) {
          ctl = el('span', { class: 'm-role' }, t('role_' + m.role), el('small', {}, t('inherited')));
        } else if (manage) {
          const sel = el('select', { 'aria-label': t('role') + ' ' + m.name, onchange: async () => {
            try { await patch(`nodes/${node.id}/members/${m.user_id}`, { role: sel.value }); changed = true; toast(t('member_updated')); } catch (e) { toast(errMsg(e)); loadMembers(); }
          } }, ...ROLES.map((x) => el('option', { value: x, selected: x === m.role }, t('role_' + x))));
          ctl = el('span', { class: 'm-role' }, sel, el('button', { type: 'button', class: 'icon-btn', 'aria-label': t('member_remove'), title: t('member_remove'), html: ICONS.close, onclick: () => removeMember(m, me) }));
        } else {
          ctl = el('span', { class: 'm-role' }, t('role_' + m.role), me ? el('button', { type: 'button', class: 'btn btn-danger', onclick: () => removeMember(m, me) }, t('leave_share')) : null);
        }
        rows.push(el('li', {}, avatar(m.name), el('div', { class: 'grow m-who' }, el('b', {}, m.name + (me ? ' (' + t('you') + ')' : '')), el('span', {}, m.email)), ctl));
      }
      members.replaceChildren(...rows);
    }
    async function removeMember(m, me) {
      try {
        await del(`nodes/${node.id}/members/${m.user_id}`);
        changed = true;
        if (me) { toast(t('left_share')); close(); return; }
        toast(t('member_removed'));
        loadMembers();
      } catch (e) { toast(errMsg(e)); }
    }
    const addForm = el('form', { class: 'people-add', onsubmit: async (e) => {
      e.preventDefault();
      perr.textContent = '';
      const v = email.value.trim();
      if (!v) return;
      try {
        await post(`nodes/${node.id}/members`, { email: v, role: role.value });
        email.value = '';
        changed = true;
        toast(t('member_added'));
        loadMembers();
      } catch (err) { perr.textContent = err.extra?.field === 'email' ? t('error_member_owner') : errMsg(err); }
    } }, email, role, el('button', { type: 'submit', class: 'btn btn-primary' }, t('share_add')));
    loadMembers().catch((e) => { perr.textContent = errMsg(e); });

    /* ---- genel erişim (bağlantı) */
    const exp = el('select', {}, el('option', { value: '' }, t('share_never')),
      ...[1, 7, 30, 90].map((d) => el('option', { value: d, selected: d === 7 }, t('share_days', { n: d }))));
    const pw = el('input', { type: 'password', autocomplete: 'new-password', minlength: 6 });
    const dl = el('input', { type: 'checkbox', checked: true });
    const err = el('div', { class: 'err' });
    const result = el('div');
    const existing = el('ul', { class: 'vlist' });
    const existingHead = el('h4', { hidden: true }, t('share_existing'));
    async function loadExisting() {
      const r = await get('shares' + qs({ node_id: node.id }));
      existing.replaceChildren(...r.shares.map((s) => el('li', {},
        el('span', { class: 'grow' }, fmtDate(s.created_at),
          s.expires_at ? ' · ' + t('share_expires', { date: new Date(s.expires_at).toLocaleDateString(OF.locale) }) : '',
          s.has_password ? ' · ' + t('share_protected') : '', !s.allow_download ? ' · ' + t('share_no_download') : '',
          ' · ' + t('share_views', { n: s.access_count })),
        el('button', { type: 'button', class: 'btn btn-danger', onclick: async () => { await del('shares/' + s.id); toast(t('share_revoked')); loadExisting(); } }, t('share_revoke')))));
      existingHead.hidden = r.shares.length === 0;
    }
    const create = el('button', { type: 'button', class: 'btn btn-primary', onclick: async () => {
      err.textContent = '';
      try {
        const r = await post('shares', { node_id: node.id, expires_in_days: exp.value ? Number(exp.value) : null, password: pw.value || null, allow_download: dl.checked });
        const inp = el('input', { type: 'text', value: r.url, readonly: true });
        const copy = async () => { if (!(await copyText(r.url))) inp.select(); toast(t('share_copied')); };
        result.replaceChildren(el('label', {}, t('share_link')), el('div', { class: 'linkbox' }, inp, el('button', { type: 'button', class: 'btn btn-primary', onclick: copy }, t('share_copy'))),
          el('div', { class: 'actions' }, el('a', { class: 'btn', href: 'https://wa.me/?text=' + encodeURIComponent(node.name + ' ' + r.url), target: '_blank', rel: 'noopener noreferrer' }, t('share_whatsapp'))),
          el('p', { class: 'note' }, t('share_once')));
        inp.select();
        pw.value = '';
        changed = true;
        loadExisting();
      } catch (e) { err.textContent = e.extra?.field === 'password' ? '≥ 6' : errMsg(e); }
    } }, t('share_create'));
    if (manage) loadExisting().catch(() => {});

    const general = manage
      ? el('section', { class: 'share-sec' }, el('h3', { html: ICONS.link }, t('general_access')), el('p', { class: 'note' }, t('general_access_hint')),
        el('div', { class: 'link-opts' },
          el('div', {}, el('label', {}, t('share_expiry')), exp), el('div', {}, el('label', {}, t('share_password')), pw)),
        el('label', { class: 'check' }, dl, t('share_allow_download')), err,
        el('div', { class: 'actions' }, create), result, existingHead, existing)
      : el('section', { class: 'share-sec' }, el('h3', { html: ICONS.link }, t('general_access')), el('p', { class: 'note' }, t('general_access_viewer')));

    return el('div', { class: 'share-dlg' }, el('h2', {}, t('share_title', { name: node.name })),
      el('section', { class: 'share-sec' }, el('h3', { html: ICONS.people }, t('share_people')),
        manage ? addForm : el('p', { class: 'note' }, t('share_people_viewer')), perr,
        el('h4', {}, t('who_has_access')), members),
      general,
      el('div', { class: 'actions' }, el('button', { type: 'button', class: 'btn', onclick: () => close() }, t('done'))));
  }, 'wide').then((v) => { onChange?.(); return v; });
}

/** Sürümler (W12: "Yeni sürüm yükle" düzenleyen ve üstü için). */
export function versionsDialog(node, onChange, uploadNewVersion) {
  return modal((close) => {
    const list = el('ul', { class: 'vlist' });
    async function load() {
      const r = await get(`nodes/${node.id}/versions`);
      list.replaceChildren(...r.versions.map((v) => el('li', {},
        el('span', { class: 'grow' }, new Date(v.created_at).toLocaleString(OF.locale), ' · ', fmtBytes(v.size), ' ', v.is_current ? el('span', { class: 'tag' }, t('current')) : ''),
        el('button', { type: 'button', class: 'btn', onclick: () => download(`/api/v1/nodes/${node.id}/versions/${v.id}/content`) }, t('download')),
        v.is_current || !can(node, 'editor') ? null : el('button', { type: 'button', class: 'btn', onclick: async () => {
          try { await post(`nodes/${node.id}/versions/${v.id}/restore`); toast(t('version_restored')); onChange?.(); load(); } catch (e) { toast(errMsg(e)); }
        } }, t('restore')))));
    }
    load().catch((e) => toast(errMsg(e)));
    const input = el('input', { type: 'file', hidden: true, class: 'nv-input', onchange: (e) => {
      const f = e.target.files[0];
      e.target.value = '';
      if (f) uploadNewVersion(node, f, () => { onChange?.(); load().catch(() => {}); });
    } });
    return el('div', {}, el('h2', {}, t('versions_title', { name: node.name })),
      can(node, 'editor') && uploadNewVersion ? el('div', { class: 'nv' }, el('button', { type: 'button', class: 'btn btn-primary', html: ICONS.upload, onclick: () => input.click() }, t('upload_new_version')), el('p', { class: 'note' }, t('upload_new_version_hint')), input) : null,
      list,
      el('div', { class: 'actions' }, el('button', { type: 'button', class: 'btn', onclick: () => close() }, t('close'))));
  }, 'wide');
}

/** Klasör rengi iletişim kutusu (W5). Seçilen renk ya da null ('none'); vazgeçince undefined. */
export function colorDialog(node) {
  return modal((close) => el('div', {}, el('h2', {}, t('folder_color')), colorSwatches(node, (c) => close(c ?? 'none')),
    el('div', { class: 'actions' }, el('button', { type: 'button', class: 'btn', onclick: () => close(null) }, t('cancel')))));
}

/** Açıklama düzenleme (W5). */
export function descriptionDialog(node) {
  return modal((close) => {
    const ta = el('textarea', { rows: 5, maxlength: 1000, autofocus: true, 'aria-label': t('description') });
    ta.value = node.description || '';
    return el('form', { onsubmit: (e) => { e.preventDefault(); close({ value: ta.value }); } }, el('h2', {}, t('description')), ta,
      el('p', { class: 'note' }, t('description_limit')),
      el('div', { class: 'actions' }, el('button', { type: 'button', class: 'btn', onclick: () => close(null) }, t('cancel')), el('button', { type: 'submit', class: 'btn btn-primary' }, t('save'))));
  });
}

/** Klavye kısayolları (W11, "?"). */
export const SHORTCUTS = [
  ['/', 'kb_search'], ['Shift + F', 'kb_new_folder'], ['U', 'kb_upload'], ['I', 'kb_upload_folder'], ['Shift + T', 'kb_new_text'],
  ['S', 'kb_star'], ['N', 'kb_rename'], ['Z', 'kb_move'], ['Shift + Z', 'kb_shortcut'], ['Delete', 'kb_trash'],
  ['Ctrl + C', 'kb_copy'], ['Ctrl + V', 'kb_paste'], ['Ctrl + A', 'kb_select_all'], ['↑ ↓', 'kb_navigate'], ['Enter', 'kb_open'],
  ['D', 'kb_details'], ['Esc', 'kb_clear'], ['?', 'kb_help'],
];
export function helpDialog() {
  return modal((close) => el('div', { class: 'kb-help' }, el('h2', {}, t('kb_title')),
    el('table', { class: 'kb' }, el('tbody', {}, ...SHORTCUTS.map(([k, label]) => el('tr', {}, el('td', {}, ...k.split(' ').map((p) => (p === '+' ? ' + ' : el('kbd', {}, p)))), el('td', {}, t(label)))))),
    el('div', { class: 'actions' }, el('button', { type: 'button', class: 'btn btn-primary', autofocus: true, onclick: () => close() }, t('close')))), 'wide');
}

export { contentUrl };
