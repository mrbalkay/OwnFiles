// OwnFiles — Ayrıntılar / Etkinlik / Yorumlar paneli (W2, W3). Kullanıcı metinleri her zaman textContent ile yazılır.
import { el, t, ICONS, iconEl, fmtBytes, fmtDate, toast, errMsg, OF, can, kindOf, FOLDER_COLORS, ownerLabel } from './util.js';
import { get, post, patch, del, qs } from './api.js';
import { fileAppLinks } from './integrate.js';

const fullDate = (iso) => (iso ? new Date(iso).toLocaleString(OF.locale, { dateStyle: 'medium', timeStyle: 'short' }) : '—');
const initial = (name) => (String(name || '?').trim()[0] || '?').toLocaleUpperCase(OF.locale);
export const avatar = (name, cls = '') => el('span', { class: 'avatar ' + cls, title: name, 'aria-hidden': 'true' }, initial(name));

/**
 * Sekmeli panel: tabs = ['details','activity','comments'] alt kümesi.
 * opts: {onChange(node), onShare(node), onOpenFolder(id), active}
 */
export function tabbedPanel(box, node, tabs, opts = {}) {
  let active = tabs.includes(opts.active) ? opts.active : tabs[0];
  const head = el('div', { class: 'ptabs', role: 'tablist' });
  const body = el('div', { class: 'pbody' });
  const draw = () => {
    head.replaceChildren(...tabs.map((k) => el('button', { type: 'button', role: 'tab', class: 'ptab' + (k === active ? ' active' : ''), 'aria-selected': k === active ? 'true' : 'false',
      onclick: () => { active = k; opts.onTab?.(k); draw(); } }, t('tab_' + k), k === 'comments' && node?.comment_count ? el('span', { class: 'count-pill' }, String(node.comment_count)) : null)));
    body.replaceChildren(el('div', { class: 'note pad' }, t('loading')));
    const fn = { details: renderDetails, activity: renderActivity, comments: renderComments }[active];
    fn(body, node, { ...opts, onCount: (n) => { if (node) node.comment_count = n; } }).catch((e) => body.replaceChildren(el('div', { class: 'note pad' }, errMsg(e))));
  };
  box.replaceChildren(head, body);
  draw();
  return { show: (k) => { if (tabs.includes(k)) { active = k; draw(); } } };
}

const DS = ['exif', 'video', 'pdf', 'office', 'filename', 'client', 'upload'];
function typeLabel(n) { return t('type_' + kindOf(n)); }

export async function renderDetails(box, node, opts = {}) {
  if (!node) { box.replaceChildren(el('div', { class: 'pempty' }, el('span', { html: ICONS.info }), el('p', {}, t('details_select')))); return; }
  const [info, members, versions] = await Promise.all([
    get('nodes/' + node.id).catch(() => null),
    get(`nodes/${node.id}/members`).catch(() => null),
    node.kind === 'file' ? get(`nodes/${node.id}/versions`).catch(() => null) : null,
  ]);
  const n = info?.node || node;
  const path = info?.path || [];
  const parent = path.length > 1 ? path[path.length - 2] : null;

  const big = el('div', { class: 'pd-hero' }, iconEl(n, true));
  const people = el('div', { class: 'pd-people' });
  if (members) {
    const all = [members.owner, ...members.members];
    people.append(el('div', { class: 'avatars' }, ...all.slice(0, 7).map((m) => avatar(m.name))),
      el('p', { class: 'note' }, members.members.length ? t('shared_with_n', { n: members.members.length }) : t('not_shared')));
  }
  if (can(n, 'editor') && n.kind !== 'shortcut' && opts.onShare) people.append(el('button', { type: 'button', class: 'btn', html: ICONS.people, onclick: () => opts.onShare(n) }, t('manage_access')));

  const rows = [
    [t('d_type'), typeLabel(n)],
    n.kind === 'file' ? [t('size'), fmtBytes(n.size)] : null,
    [t('d_location'), parent ? el('a', { href: '#/files/' + parent.id }, parent.name) : (n.access === 'owner' ? el('a', { href: '#/files' }, t('my_files')) : t('shared_with_me'))],
    [t('d_owner'), ownerLabel(n)],
    ...(n.kind === 'file' ? [
      [t('d_date'), el('span', { class: 'pd-date' }, fullDate(n.date || n.created_at),
        DS.includes(n.date_source) ? el('small', { class: 'pd-src' }, t('ds_' + n.date_source)) : null)],
      [t('d_uploaded'), fullDate(n.created_at)],
      [t('d_modified'), fullDate(n.updated_at)],
    ] : [[t('d_modified'), fullDate(n.updated_at)], [t('d_created'), fullDate(n.created_at)]]),
    versions ? [t('versions'), String(versions.versions.length)] : null,
    n.kind === 'shortcut' ? [t('d_target'), el('span', { class: 'note' }, t('shortcut_hint'))] : null,
  ].filter(Boolean);
  const dl = el('dl', { class: 'pd-list' }, ...rows.flatMap(([k, v]) => [el('dt', {}, k), el('dd', {}, v)]));

  const parts = [big, el('h3', { class: 'pd-name' }, n.name), el('h4', {}, t('who_has_access')), people, el('h4', {}, t('tab_details')), dl];
  // Uygulamalar arası: dosyanın değiştirildiği gün OwnCalendar'da ve OwnMemories'te (docs/INTEGRATION.md).
  const links = fileAppLinks(n);
  if (links) parts.push(links);

  // Açıklama (≤ 1000) — düzenleyen ve üstü yazar.
  parts.push(el('h4', {}, t('description')));
  if (can(n, 'editor') && n.kind !== 'shortcut') {
    const ta = el('textarea', { class: 'pd-desc', maxlength: 1000, rows: 3, placeholder: t('description_add'), 'aria-label': t('description') });
    ta.value = n.description || '';
    const save = async () => {
      if (ta.value === (n.description || '')) return;
      try { const r = await patch('nodes/' + n.id, { description: ta.value }); n.description = r.node.description; toast(t('saved')); opts.onChange?.(r.node); } catch (e) { toast(errMsg(e)); }
    };
    ta.addEventListener('blur', save);
    ta.addEventListener('keydown', (e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); ta.blur(); } });
    parts.push(ta);
  } else {
    parts.push(el('p', { class: 'pd-desc-text' }, n.description || '—'));
  }

  if (n.kind === 'folder' && can(n, 'editor')) {
    parts.push(el('h4', {}, t('folder_color')), colorSwatches(n, async (c) => {
      try { const r = await patch('nodes/' + n.id, { color: c }); opts.onChange?.(r.node); renderDetails(box, r.node, opts); } catch (e) { toast(errMsg(e)); }
    }));
  }
  box.replaceChildren(el('div', { class: 'pd' }, ...parts));
}

/** Klasör rengi seçimi: 12 renk + "renk yok". */
export function colorSwatches(n, onPick) {
  const wrap = el('div', { class: 'swatches', role: 'radiogroup', 'aria-label': t('folder_color') });
  wrap.append(el('button', { type: 'button', class: 'swatch none' + (!n.color ? ' on' : ''), title: t('color_none'), 'aria-label': t('color_none'), onclick: () => onPick(null) }));
  for (const c of FOLDER_COLORS) {
    const b = el('button', { type: 'button', class: 'swatch' + (n.color === c ? ' on' : ''), title: c, 'aria-label': c, onclick: () => onPick(c) });
    b.style.background = c;
    wrap.append(b);
  }
  return wrap;
}

export async function renderActivity(box, node) {
  if (!node) { box.replaceChildren(el('div', { class: 'pempty' }, el('span', { html: ICONS.recent }), el('p', {}, t('activity_select')))); return; }
  const r = await get(`nodes/${node.id}/activity` + qs({ limit: 100 }));
  if (!r.activity.length) { box.replaceChildren(el('div', { class: 'pempty' }, el('span', { html: ICONS.recent }), el('p', {}, t('activity_empty')))); return; }
  box.replaceChildren(el('ul', { class: 'act' }, ...r.activity.map((a) => el('li', {},
    avatar(a.user?.name),
    el('div', { class: 'act-body' },
      el('div', {}, el('b', {}, a.user?.id === OF.user.id ? t('owner_me') : (a.user?.name || '?')), ' ', t('act_' + a.action)),
      a.node && a.node.id !== node.id ? el('div', { class: 'act-node' }, a.node.name) : null,
      a.detail ? el('div', { class: 'act-detail' }, a.detail) : null,
      el('time', { datetime: a.at, title: fullDate(a.at) }, fmtDate(a.at)))))));
}

export async function renderComments(box, node, opts = {}) {
  if (!node) { box.replaceChildren(el('div', { class: 'pempty' }, el('p', {}, t('details_select')))); return; }
  const list = el('ul', { class: 'comments' });
  const load = async () => {
    const r = await get(`nodes/${node.id}/comments`);
    opts.onCount?.(r.comments.length);
    if (!r.comments.length) { list.replaceChildren(el('li', { class: 'note' }, t('comments_empty'))); return; }
    list.replaceChildren(...r.comments.map((c) => el('li', { class: 'comment' },
      el('div', { class: 'c-head' }, avatar(c.user.name), el('b', {}, c.user.name), el('time', { datetime: c.created_at, title: fullDate(c.created_at) }, fmtDate(c.created_at)),
        c.user.id === OF.user.id || node.access === 'owner'
          ? el('button', { type: 'button', class: 'icon-btn c-del', 'aria-label': t('comment_delete'), title: t('comment_delete'), html: ICONS.trash, onclick: async () => {
            try { await del('comments/' + c.id); load(); } catch (e) { toast(errMsg(e)); }
          } }) : null),
      el('div', { class: 'c-body' }, c.body))));
    list.lastChild?.scrollIntoView?.({ block: 'nearest' });
  };
  const parts = [list];
  if (can(node, 'commenter')) {
    const ta = el('textarea', { rows: 3, maxlength: 4000, placeholder: t('comment_placeholder'), 'aria-label': t('comment_placeholder') });
    const send = el('button', { type: 'submit', class: 'btn btn-primary' }, t('comment_send'));
    const form = el('form', { class: 'c-form', onsubmit: async (e) => {
      e.preventDefault();
      const body = ta.value.trim();
      if (!body) return;
      send.disabled = true;
      try { await post(`nodes/${node.id}/comments`, { body }); ta.value = ''; await load(); } catch (err) { toast(errMsg(err)); } finally { send.disabled = false; }
    } }, ta, el('div', { class: 'actions' }, send));
    ta.addEventListener('keydown', (e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); form.requestSubmit(); } });
    parts.push(form);
  } else {
    parts.push(el('p', { class: 'note pad' }, t('comments_readonly')));
  }
  box.replaceChildren(el('div', { class: 'pc' }, ...parts));
  await load();
}
