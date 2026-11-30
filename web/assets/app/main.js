// OwnFiles — web uygulaması: yönlendirme, listeleme, seçim, işlemler, sürükle-bırak.
import { OF, t, el, ICONS, fmtBytes, fmtDate, toast, errMsg, iconEl, kindOf, store } from './util.js';
import { get, post, patch, del, qs, download, contentUrl } from './api.js';
import { promptName, confirmBox, showMenu, closeMenu, pickFolder, conflictBox, shareDialog, versionsDialog } from './dialogs.js';
import { enqueue, collectDropped, setUploadDoneHandler } from './upload.js';
import { openViewer } from './preview.js';

const $ = (id) => document.getElementById(id);
const view = $('view');
const S = { route: null, nodes: [], folder: null, sel: new Set(), last: null, mode: store('mode') || 'list', sort: store('sort') || 'name', dir: store('dir') || 'asc', shares: [] };
const isTouch = matchMedia('(pointer: coarse)').matches;

/* ---------------------------------------------------------------- yönlendirme */

function parseRoute() {
  const h = decodeURIComponent(location.hash.replace(/^#\/?/, ''));
  const [name, ...rest] = h.split('/');
  if (name === 'starred' || name === 'recent' || name === 'shared' || name === 'trash') return { name };
  if (name === 'search') return { name, q: rest.join('/') };
  return { name: 'files', id: rest[0] || null };
}

const NAV = [['files', 'home', 'my_files'], ['starred', 'star', 'starred'], ['recent', 'recent', 'recent'], ['shared', 'link', 'shared'], ['trash', 'trash', 'trash']];
function renderNav() {
  $('nav').replaceChildren(...NAV.map(([r, icon, key]) => {
    const a = el('a', { class: 'nav-item' + (S.route.name === r ? ' active' : ''), href: '#/' + r, html: ICONS[icon] }, t(key));
    if (r === 'files') dropTarget(a, null);
    a.addEventListener('click', () => document.getElementById('app').classList.remove('menu-open'));
    return a;
  }));
}

async function go() {
  S.route = parseRoute();
  S.sel.clear();
  closeMenu();
  renderNav();
  $('scrim').hidden = true;
  document.getElementById('app').classList.remove('menu-open');
  if (S.route.name !== 'search') $('searchInput').value = '';
  await load();
}

async function load() {
  const r = S.route;
  try {
    if (r.name === 'files') {
      const res = await get('nodes' + qs({ parent: r.id || 'root', sort: S.sort, dir: S.dir }));
      S.nodes = res.nodes;
      S.folder = res.folder;
    } else if (r.name === 'search') {
      S.nodes = r.q ? (await get('search' + qs({ q: r.q }))).nodes : [];
    } else if (r.name === 'shared') {
      S.shares = (await get('shares')).shares;
      S.nodes = [];
    } else {
      S.nodes = (await get(r.name)).nodes;
    }
  } catch (e) {
    if (e.status === 404 && r.name === 'files') { location.hash = '#/files'; return; }
    toast(errMsg(e));
    S.nodes = [];
  }
  render();
  usage();
}

async function usage() {
  try {
    const u = await get('usage');
    $('usage').textContent = u.quota_bytes ? t('usage_quota', { used: fmtBytes(u.used_bytes), quota: fmtBytes(u.quota_bytes) }) : t('usage', { used: fmtBytes(u.used_bytes) });
    const pct = u.quota_bytes ? Math.min(100, u.used_bytes * 100 / u.quota_bytes) : 0;
    $('usageBar').hidden = !u.quota_bytes;
    $('usageBar').classList.toggle('warn', pct > 90);
    $('usageBar').firstChild.style.width = pct + '%';
  } catch { /* yok say */ }
}

/* ---------------------------------------------------------------- çizim */

function render() {
  const r = S.route;
  const head = el('div', { class: 'view-head' });
  if (r.name === 'files') {
    const crumbs = el('nav', { class: 'crumbs', 'aria-label': 'breadcrumb' });
    const rootA = el('a', { href: '#/files' }, t('my_files'));
    dropTarget(rootA, null);
    crumbs.append(rootA);
    for (const p of S.folder?.path || []) {
      const a = el('a', { href: '#/files/' + p.id }, p.name);
      dropTarget(a, p.id);
      crumbs.append(el('span', { class: 'sep' }, '›'), a);
    }
    head.append(crumbs);
  } else {
    head.append(el('div', { class: 'crumbs' }, el('span', {}, r.name === 'search' ? t('search_results', { q: r.q }) : t({ starred: 'starred', recent: 'recent', shared: 'shared', trash: 'trash' }[r.name]))));
  }
  const actions = el('div', { class: 'head-actions' });
  if (r.name === 'trash' && S.nodes.length) actions.append(el('button', { type: 'button', class: 'btn btn-danger', onclick: emptyTrash }, t('empty_trash_btn')));
  if (r.name === 'files') {
    actions.append(
      el('button', { type: 'button', class: 'btn', html: ICONS.newFolder, onclick: newFolder }, t('new_folder')),
      el('button', { type: 'button', class: 'btn btn-primary', html: ICONS.upload, onclick: (e) => uploadMenu(e.currentTarget) }, t('upload')));
  }
  head.append(actions);
  const parts = [head];
  if (r.name === 'trash') parts.push(el('p', { class: 'hint' }, t('trash_hint')));
  if (r.name === 'shared') parts.push(renderShares());
  else if (!S.nodes.length) parts.push(renderEmpty());
  else parts.push(S.mode === 'grid' ? renderGrid() : renderList());
  view.replaceChildren(...parts);
  $('viewToggle').innerHTML = S.mode === 'grid' ? ICONS.listIco : ICONS.grid;
  renderSelbar();
}

function renderEmpty() {
  const r = S.route.name;
  const key = { files: 'empty_folder', starred: 'empty_starred', recent: 'empty_recent', trash: 'empty_trash', search: 'empty_search' }[r];
  return el('div', { class: 'empty' }, el('span', { html: ICONS[r === 'trash' ? 'trash' : 'home'] }), el('h2', {}, t(key)),
    r === 'files' ? el('p', {}, t('empty_folder_hint')) : null,
    r === 'files' ? el('div', { class: 'empty-actions' },
      el('button', { type: 'button', class: 'btn btn-primary', html: ICONS.upload, onclick: () => $('fileInput').click() }, t('upload_files')),
      el('button', { type: 'button', class: 'btn', html: ICONS.upload, onclick: () => $('folderInput').click() }, t('upload_folder'))) : null);
}

function uploadMenu(anchor) {
  const r = anchor.getBoundingClientRect();
  showMenu(r.left, r.bottom + 4, [
    { icon: 'upload', label: t('upload_files'), fn: () => $('fileInput').click() },
    { icon: 'upload', label: t('upload_folder'), fn: () => $('folderInput').click() },
  ]);
}

function sortHead(key, label, cls) {
  const arrow = S.sort === key ? (S.dir === 'asc' ? ' ↑' : ' ↓') : '';
  if (S.route.name !== 'files') return el('span', { class: cls }, label);
  return el('span', { class: cls }, el('button', { type: 'button', onclick: () => {
    if (S.sort === key) S.dir = S.dir === 'asc' ? 'desc' : 'asc'; else { S.sort = key; S.dir = key === 'name' ? 'asc' : 'desc'; }
    store('sort', S.sort); store('dir', S.dir); load();
  } }, label + arrow));
}

function renderList() {
  const trash = S.route.name === 'trash';
  const all = el('input', { type: 'checkbox', class: 'chk', 'aria-label': 'all', checked: S.sel.size > 0 && S.sel.size === S.nodes.length, onchange: (e) => { S.sel = new Set(e.target.checked ? S.nodes.map((n) => n.id) : []); updateSel(); } });
  const list = el('div', { class: 'list', role: 'grid' },
    el('div', { class: 'row head' }, all, sortHead('name', t('name'), 'nm'), sortHead('size', t('size'), 'c-size'), sortHead('updated', trash ? t('trashed_on') : t('modified'), 'c-mod'), el('span')));
  for (const n of S.nodes) {
    const row = el('div', { class: 'row' + (S.sel.has(n.id) ? ' selected' : ''), role: 'row', dataset: { id: n.id }, tabindex: 0 },
      el('input', { type: 'checkbox', class: 'chk', checked: S.sel.has(n.id), 'aria-label': n.name, onclick: (e) => { e.stopPropagation(); toggleSel(n.id, e); } }),
      el('div', { class: 'nm' }, iconEl(n), el('span', { title: n.name }, n.name), n.is_starred ? el('span', { class: 'star', html: ICONS.starFill }) : null,
        el('div', { class: 'sub' }, n.kind === 'file' ? fmtBytes(n.size) + ' · ' : '', fmtDate(trash ? n.trashed_at : n.updated_at))),
      el('span', { class: 'meta c-size' }, n.kind === 'file' ? fmtBytes(n.size) : '—'),
      el('span', { class: 'meta c-mod' }, fmtDate(trash ? n.trashed_at : n.updated_at)),
      el('button', { type: 'button', class: 'icon-btn more', 'aria-label': '⋯', html: ICONS.more, onclick: (e) => { e.stopPropagation(); itemMenu(n, e.currentTarget.getBoundingClientRect()); } }));
    wireItem(row, n);
    list.append(row);
  }
  return list;
}

function renderGrid() {
  const g = el('div', { class: 'grid' + (S.sel.size ? ' selecting' : '') });
  for (const n of S.nodes) {
    const k = kindOf(n);
    const thumb = el('div', { class: 'thumb' });
    if (n.has_preview) thumb.append(el('img', { src: `/api/v1/nodes/${n.id}/thumb?v=${n.version}`, alt: '', loading: 'lazy' }));
    else { thumb.innerHTML = ICONS[k] || ICONS.file; thumb.style.color = `var(--i-${k === 'file' ? 'text' : k})`; }
    const tile = el('div', { class: 'tile' + (S.sel.has(n.id) ? ' selected' : ''), dataset: { id: n.id }, tabindex: 0 },
      el('input', { type: 'checkbox', class: 'chk', checked: S.sel.has(n.id), 'aria-label': n.name, onclick: (e) => { e.stopPropagation(); toggleSel(n.id, e); } }),
      thumb, el('div', { class: 'cap' }, iconEl(n, false), el('span', { title: n.name }, n.name),
        el('button', { type: 'button', class: 'icon-btn more', 'aria-label': '⋯', html: ICONS.more, onclick: (e) => { e.stopPropagation(); itemMenu(n, e.currentTarget.getBoundingClientRect()); } })));
    wireItem(tile, n);
    g.append(tile);
  }
  return g;
}

function renderShares() {
  if (!S.shares.length) return el('div', { class: 'empty' }, el('span', { html: ICONS.link }), el('h2', {}, t('empty_shared')));
  const list = el('div', { class: 'list' });
  for (const s of S.shares) {
    list.append(el('div', { class: 'row' }, el('span', { html: ICONS.link }),
      el('div', { class: 'nm' }, iconEl({ kind: s.node_kind, name: s.node_name || '', mime: '' }, false), el('span', {}, s.node_name || '?'),
        el('div', { class: 'sub' }, fmtDate(s.created_at))),
      el('span', { class: 'meta c-size' }, t('share_views', { n: s.access_count })),
      el('span', { class: 'meta c-mod' }, s.expires_at ? t('share_expires', { date: new Date(s.expires_at).toLocaleDateString(OF.locale) }) : t('share_never')),
      el('button', { type: 'button', class: 'icon-btn', title: t('share_revoke'), html: ICONS.close, onclick: async () => { await del('shares/' + s.id); toast(t('share_revoked')); load(); } })));
  }
  return list;
}

/* ---------------------------------------------------------------- seçim */

function toggleSel(id, e) {
  if (e?.shiftKey && S.last) {
    const ids = S.nodes.map((n) => n.id), a = ids.indexOf(S.last), b = ids.indexOf(id);
    for (const x of ids.slice(Math.min(a, b), Math.max(a, b) + 1)) S.sel.add(x);
  } else if (S.sel.has(id)) S.sel.delete(id); else S.sel.add(id);
  S.last = id;
  updateSel();
}

/** Seçimi yeniden çizmeden günceller (çift tıklama aynı öğede kalsın). */
function updateSel() {
  for (const node of view.querySelectorAll('[data-id]')) {
    const on = S.sel.has(node.dataset.id);
    node.classList.toggle('selected', on);
    const c = node.querySelector('.chk');
    if (c) c.checked = on;
  }
  const all = view.querySelector('.row.head .chk');
  if (all) all.checked = S.sel.size > 0 && S.sel.size === S.nodes.length;
  view.querySelector('.grid')?.classList.toggle('selecting', S.sel.size > 0);
  renderSelbar();
}

function selected() { return S.nodes.filter((n) => S.sel.has(n.id)); }

function renderSelbar() {
  const bar = $('selbar');
  const items = selected();
  if (!items.length) { bar.hidden = true; return; }
  const trash = S.route.name === 'trash';
  const b = (icon, label, fn) => el('button', { type: 'button', class: 'icon-btn', title: label, 'aria-label': label, html: ICONS[icon], onclick: fn });
  bar.replaceChildren(b('close', t('clear_selection'), () => { S.sel.clear(); updateSel(); }), el('span', { class: 'count' }, t('selected', { n: items.length })),
    ...(trash ? [b('restore', t('restore'), () => bulk('restore', items)), b('trash', t('delete_forever'), () => purge(items))]
      : [b('download', t('download'), () => downloadItems(items)), items.length === 1 ? b('share', t('share'), () => shareDialog(items[0])) : null,
        b('move', t('move'), () => moveItems(items, 'move')), b('copy', t('copy'), () => moveItems(items, 'copy')), b('trash', t('to_trash'), () => trashItems(items))].filter(Boolean)));
  bar.hidden = false;
}

/* ---------------------------------------------------------------- öğe olayları */

function wireItem(node, n) {
  let pressTimer = null;
  node.addEventListener('click', (e) => {
    if (isTouch && !S.sel.size) return openItem(n);
    if (e.ctrlKey || e.metaKey || e.shiftKey || (isTouch && S.sel.size)) return toggleSel(n.id, e);
    S.sel = new Set([n.id]); S.last = n.id; updateSel();
  });
  node.addEventListener('dblclick', () => openItem(n));
  node.addEventListener('keydown', (e) => { if (e.key === 'Enter') openItem(n); });
  node.addEventListener('contextmenu', (e) => {
    e.preventDefault();
    if (!S.sel.has(n.id)) { S.sel = new Set([n.id]); updateSel(); }
    itemMenu(n, { left: e.clientX, bottom: e.clientY });
  });
  node.addEventListener('touchstart', () => { pressTimer = setTimeout(() => { pressTimer = null; toggleSel(n.id); }, 500); }, { passive: true });
  node.addEventListener('touchend', (e) => { if (pressTimer === null) e.preventDefault(); clearTimeout(pressTimer); });
  node.addEventListener('touchmove', () => clearTimeout(pressTimer), { passive: true });
  if (S.route.name !== 'trash') {
    node.draggable = !isTouch;
    node.addEventListener('dragstart', (e) => {
      if (!S.sel.has(n.id)) { S.sel = new Set([n.id]); }
      e.dataTransfer.setData('application/x-ownfiles', JSON.stringify([...S.sel]));
      e.dataTransfer.effectAllowed = 'move';
    });
    if (n.kind === 'folder') dropTarget(node, n.id);
  }
}

/** Bir öğeyi (klasör satırı, ekmek kırıntısı) iç taşıma hedefi yapar. folderId null = kök. */
function dropTarget(node, folderId) {
  node.addEventListener('dragover', (e) => { if (e.dataTransfer.types.includes('application/x-ownfiles')) { e.preventDefault(); node.classList.add('drop-target'); } });
  node.addEventListener('dragleave', () => node.classList.remove('drop-target'));
  node.addEventListener('drop', async (e) => {
    node.classList.remove('drop-target');
    const raw = e.dataTransfer.getData('application/x-ownfiles');
    if (!raw) return;
    e.preventDefault();
    e.stopPropagation();
    const ids = JSON.parse(raw).filter((id) => id !== folderId);
    if (ids.length) await doMove(ids, folderId);
  });
}

function openItem(n) {
  if (S.route.name === 'trash') return;
  if (n.kind === 'folder') { location.hash = '#/files/' + n.id; return; }
  const files = S.nodes.filter((x) => x.kind === 'file');
  openViewer(files, files.indexOf(n), { share: (f) => shareDialog(f) });
}

function itemMenu(n, rect) {
  const items = selected().length > 1 ? selected() : [n];
  const many = items.length > 1;
  const x = rect.left, y = rect.bottom;
  if (S.route.name === 'trash') {
    return showMenu(x, y, [{ icon: 'restore', label: t('restore'), fn: () => bulk('restore', items) }, { icon: 'trash', label: t('delete_forever'), danger: true, fn: () => purge(items) }]);
  }
  showMenu(x, y, [
    !many ? { icon: n.kind === 'folder' ? 'home' : 'file', label: t('open'), fn: () => openItem(n) } : null,
    { icon: 'download', label: many || n.kind === 'folder' ? t('download_zip') : t('download'), fn: () => downloadItems(items) },
    !many ? { icon: 'share', label: t('share'), fn: () => shareDialog(n) } : null,
    'sep',
    !many ? { icon: 'rename', label: t('rename'), fn: () => renameItem(n) } : null,
    { icon: 'move', label: t('move'), fn: () => moveItems(items, 'move') },
    { icon: 'copy', label: t('copy'), fn: () => moveItems(items, 'copy') },
    !many ? { icon: n.is_starred ? 'star' : 'starFill', label: n.is_starred ? t('unstar') : t('star'), fn: () => star(n) } : null,
    !many && n.kind === 'file' ? { icon: 'versions', label: t('versions'), fn: () => versionsDialog(n, load) } : null,
    'sep',
    { icon: 'trash', label: t('to_trash'), danger: true, fn: () => trashItems(items) },
  ].filter(Boolean));
}

/* ---------------------------------------------------------------- işlemler */

async function bulk(op, items, parentId) {
  const body = { ids: items.map((n) => n.id) };
  if (parentId !== undefined) body.parent_id = parentId;
  const r = await post('nodes/' + op, body);
  if (r.failed.length) toast(t('failed_n', { n: r.failed.length }) + ': ' + errMsg({ code: r.failed[0].code }));
  return r;
}

async function trashItems(items) {
  try {
    const r = await bulk('trash', items);
    const ids = r.done.map((d) => d.id);
    S.sel.clear();
    await load();
    if (ids.length) toast(t('trashed_n', { n: ids.length }), { label: t('undo'), fn: async () => { await post('nodes/restore', { ids }); load(); } });
  } catch (e) { toast(errMsg(e)); }
}

async function purge(items) {
  if (!(await confirmBox(t('confirm_purge', { n: items.length }), t('delete_forever')))) return;
  const r = await bulk('purge', items).catch((e) => { toast(errMsg(e)); return null; });
  if (r) { toast(t('deleted_n', { n: r.done.length })); S.sel.clear(); load(); }
}

async function emptyTrash() {
  if (!(await confirmBox(t('confirm_empty_trash'), t('empty_trash_btn')))) return;
  const r = await post('trash/empty').catch((e) => { toast(errMsg(e)); return null; });
  if (r) { toast(t('deleted_n', { n: r.purged })); load(); }
}

async function renameItem(n) {
  const name = await promptName(t('rename'), n.name);
  if (name === null || name === n.name) return;
  try {
    await patch('nodes/' + n.id, { name, if_version: n.version });
    await load();
    toast(t('renamed'), { label: t('undo'), fn: async () => { await patch('nodes/' + n.id, { name: n.name }); load(); } });
  } catch (e) { toast(errMsg(e)); if (e.code === 'version_conflict') load(); }
}

async function star(n) {
  try { await patch('nodes/' + n.id, { is_starred: !n.is_starred }); load(); } catch (e) { toast(errMsg(e)); }
}

async function doMove(ids, folderId) {
  const back = new Map(S.nodes.filter((n) => ids.includes(n.id)).map((n) => [n.id, n.parent_id]));
  try {
    const r = await post('nodes/move', { ids, parent_id: folderId ?? 'root' });
    if (r.failed.length) toast(t('failed_n', { n: r.failed.length }) + ': ' + errMsg({ code: r.failed[0].code }));
    S.sel.clear();
    await load();
    if (r.done.length) {
      toast(t('moved_n', { n: r.done.length }), { label: t('undo'), fn: async () => {
        for (const d of r.done) await post('nodes/move', { ids: [d.id], parent_id: back.get(d.id) ?? 'root' }).catch(() => {});
        load();
      } });
    }
  } catch (e) { toast(errMsg(e)); }
}

async function moveItems(items, op) {
  const dest = await pickFolder(t(op), op === 'move' ? t('move_here') : t('copy_here'), S.route.name === 'files' ? S.route.id : null, op === 'move' ? items.filter((n) => n.kind === 'folder').map((n) => n.id) : []);
  if (dest === null) return;
  const parent = dest === 'root' ? null : dest;
  if (op === 'move') return doMove(items.map((n) => n.id), parent);
  try {
    const r = await bulk('copy', items, parent ?? 'root');
    toast(t('copied_n', { n: r.done.length }));
    load();
  } catch (e) { toast(errMsg(e)); }
}

async function downloadItems(items) {
  if (items.length === 1 && items[0].kind === 'file') return download(contentUrl(items[0].id));
  toast(t('preparing_zip'));
  try {
    const z = await post('zip', { ids: items.map((n) => n.id) });
    download(`/api/v1/${z.download}?name=${encodeURIComponent(z.name)}`);
  } catch (e) { toast(errMsg(e)); }
}

async function newFolder() {
  const name = await promptName(t('new_folder'), '', t('create'));
  if (name === null) return;
  try { await post('folders', { parent_id: currentFolder(), name }); load(); } catch (e) { toast(errMsg(e)); }
}

function currentFolder() { return S.route.name === 'files' ? S.route.id : null; }

/* ---------------------------------------------------------------- yükleme */

async function startUploads(list) {
  if (!list.length) return;
  const parentId = currentFolder();
  if (S.route.name !== 'files') location.hash = '#/files';
  const names = new Set(S.route.name === 'files' ? S.nodes.map((n) => n.name.normalize('NFC').toLocaleLowerCase('tr')) : []);
  let rule = null;
  const items = [];
  const loose = list.filter((x) => !x.relPath);
  for (const x of list) {
    let onConflict = 'version';
    if (!x.relPath && names.has(x.file.name.normalize('NFC').toLocaleLowerCase('tr'))) {
      const c = rule || await conflictBox(x.file.name, loose.length > 1);
      if (!c) continue;
      if (c.all) rule = c;
      if (c.choice === 'skip') continue;
      onConflict = c.choice;
    }
    items.push({ file: x.file, relPath: x.relPath, parentId, onConflict });
  }
  enqueue(items);
}

setUploadDoneHandler(() => load());

$('fileInput').addEventListener('change', (e) => { startUploads([...e.target.files].map((file) => ({ file, relPath: '' }))); e.target.value = ''; });
$('folderInput').addEventListener('change', (e) => {
  startUploads([...e.target.files].map((file) => ({ file, relPath: file.webkitRelativePath.split('/').slice(0, -1).join('/') })));
  e.target.value = '';
});

let dragDepth = 0;
const hasFiles = (e) => e.dataTransfer?.types?.includes('Files');
addEventListener('dragenter', (e) => { if (hasFiles(e)) { dragDepth++; $('dropHint').hidden = false; } });
addEventListener('dragleave', (e) => { if (hasFiles(e) && --dragDepth <= 0) { dragDepth = 0; $('dropHint').hidden = true; } });
addEventListener('dragover', (e) => { if (hasFiles(e)) e.preventDefault(); });
addEventListener('drop', async (e) => {
  if (!hasFiles(e)) return;
  e.preventDefault();
  dragDepth = 0;
  $('dropHint').hidden = true;
  startUploads(await collectDropped(e.dataTransfer));
});

/* ---------------------------------------------------------------- üst çubuk */

$('newBtn').addEventListener('click', (e) => {
  const r = e.currentTarget.getBoundingClientRect();
  showMenu(r.left, r.bottom + 4, [
    { icon: 'newFolder', label: t('new_folder'), fn: newFolder },
    'sep',
    { icon: 'upload', label: t('upload_files'), fn: () => $('fileInput').click() },
    { icon: 'upload', label: t('upload_folder'), fn: () => $('folderInput').click() },
  ]);
});
document.body.append(el('button', { type: 'button', class: 'fab', 'aria-label': t('new'), html: ICONS.plus, onclick: (e) => $('newBtn').click(e) }));

$('viewToggle').addEventListener('click', () => { S.mode = S.mode === 'grid' ? 'list' : 'grid'; store('mode', S.mode); render(); });
$('menuBtn').addEventListener('click', () => { document.getElementById('app').classList.add('menu-open'); $('scrim').hidden = false; });
$('scrim').addEventListener('click', () => { document.getElementById('app').classList.remove('menu-open'); $('scrim').hidden = true; });

let searchTimer = null;
$('searchInput').addEventListener('input', (e) => {
  clearTimeout(searchTimer);
  const q = e.target.value.trim();
  searchTimer = setTimeout(() => { location.hash = q ? '#/search/' + encodeURIComponent(q) : '#/files'; }, 300);
});
$('searchForm').addEventListener('submit', (e) => e.preventDefault());

document.addEventListener('keydown', (e) => {
  if (e.target.closest('input, textarea, select, .modal, .viewer')) return;
  const items = selected();
  if (e.key === 'Delete' && items.length) { e.preventDefault(); S.route.name === 'trash' ? purge(items) : trashItems(items); }
  else if (e.key === 'F2' && items.length === 1) { e.preventDefault(); renameItem(items[0]); }
  else if ((e.ctrlKey || e.metaKey) && e.key === 'a' && S.nodes.length) { e.preventDefault(); S.sel = new Set(S.nodes.map((n) => n.id)); updateSel(); }
  else if (e.key === 'Escape' && S.sel.size) { S.sel.clear(); updateSel(); }
  else if (e.key === '/' ) { e.preventDefault(); $('searchInput').focus(); }
});
view.addEventListener('click', (e) => { if (e.target === view && S.sel.size) { S.sel.clear(); updateSel(); } });

addEventListener('hashchange', go);
if (!location.hash) location.replace('#/files');
go();
