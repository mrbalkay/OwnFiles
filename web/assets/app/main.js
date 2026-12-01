// OwnFiles — web uygulaması: yönlendirme, listeleme, seçim, işlemler, sürükle-bırak.
// Drive eşdeğerliği: Ana sayfa (W8), Benimle paylaşılanlar (W1), ayrıntılar/etkinlik paneli (W2), kısayollar (W4),
// klasör rengi/açıklama (W5), gelişmiş arama (W6), depolama (W7), metin belgesi (W9), alan seçimi ve kısayollar (W11),
// yeni sürüm (W12), kopyasını oluştur (W13), bağlantıyı kopyala (W14). Rolün izin vermediği işlemler gösterilmez.
import { OF, t, el, ICONS, fmtBytes, fmtDate, toast, errMsg, iconEl, kindOf, iconColor, store, can, canAll, isTextDoc, ownerLabel, copyText, ftIcon, nodeDate, listDate, fullDate } from './util.js';
import { get, post, patch, del, qs, download, contentUrl } from './api.js';
import { promptName, confirmBox, showMenu, closeMenu, pickFolder, conflictBox, shareDialog, versionsDialog, colorDialog, descriptionDialog, helpDialog, modal } from './dialogs.js';
import { enqueue, collectDropped, setUploadDoneHandler } from './upload.js';
import { openViewer } from './preview.js';
import { tabbedPanel } from './panel.js';
import { renderEditor, leaveEditor, editorHash } from './editor.js';
import { appsMenu, pairDialog } from './integrate.js';

const $ = (id) => document.getElementById(id);
const view = $('view');
const S = {
  route: null, nodes: [], folder: null, folderNode: null, sel: new Set(), last: null,
  mode: store('mode') || 'list', sort: ({ updated: 'date' })[store('sort')] || store('sort') || 'name', dir: store('dir') || 'asc',
  shares: [], storage: null, home: null, details: store('details') === '1', ptab: 'details', clip: null,
};
const isTouch = matchMedia('(pointer: coarse)').matches;
const STORAGE_PAGE = 50;

/* ---------------------------------------------------------------- yönlendirme */

const SIMPLE = ['home', 'starred', 'recent', 'shared', 'links', 'trash', 'storage'];
function parseRoute() {
  const raw = location.hash.replace(/^#\/?/, '');
  const [pathPart, query = ''] = raw.split('?');
  const [name, ...rest] = pathPart.split('/').map((x) => { try { return decodeURIComponent(x); } catch { return x; } });
  if (SIMPLE.includes(name)) return { name };
  // Uygulamalar arası: #/day/YYYY-MM-DD = o yerel günde oluşturulan ya da değiştirilen dosyalar (docs/INTEGRATION.md).
  if (name === 'day' && /^\d{4}-\d{2}-\d{2}$/.test(rest[0] || '')) return { name: 'search', f: { day: rest[0] } };
  if (name === 'search') {
    const p = new URLSearchParams(query);
    const f = {};
    for (const k of ['q', 'type', 'modified', 'after', 'before', 'day', 'owner', 'starred', 'in', 'in_name']) if (p.get(k)) f[k] = p.get(k);
    if (rest.length && !f.q) f.q = rest.join('/'); // eski biçim: #/search/<q>
    return { name, f };
  }
  if (name === 'edit' && rest[0]) return { name, id: rest[0] };
  return { name: 'files', id: rest[0] || null };
}

function searchHash(f) {
  const p = new URLSearchParams();
  for (const [k, v] of Object.entries(f)) if (v) p.set(k, v);
  return '#/search?' + p.toString();
}

const NAV = [['files', 'home', 'my_files'], ['home', 'homeIco', 'nav_home'], ['shared', 'people', 'shared_with_me'], ['recent', 'recent', 'recent'],
  ['starred', 'star', 'starred'], ['links', 'link', 'links'], ['trash', 'trash', 'trash'], ['storage', 'storage', 'storage']];
function renderNav() {
  const cur = S.route.name === 'files' && S.folderNode && S.folderNode.access !== 'owner' ? 'shared' : S.route.name;
  $('nav').replaceChildren(...NAV.map(([r, icon, key]) => {
    const a = el('a', { class: 'nav-item' + (cur === r ? ' active' : ''), href: '#/' + r, html: ICONS[icon], 'aria-current': cur === r ? 'page' : null }, t(key));
    if (r === 'files') dropTarget(a, null);
    a.addEventListener('click', () => document.getElementById('app').classList.remove('menu-open'));
    return a;
  }));
}

let restoringHash = false;
async function go() {
  if (restoringHash) { restoringHash = false; return; }
  const back = editorHash();
  if (back && location.hash !== back && !(await leaveEditor())) {
    // Kaydedilemeyen değişiklik var ve kullanıcı kalmayı seçti: adresi düzenleyiciye geri al.
    restoringHash = true;
    location.hash = back;
    return;
  }
  S.route = parseRoute();
  S.sel.clear();
  closeMenu();
  hideSuggest();
  $('scrim').hidden = true;
  document.getElementById('app').classList.remove('menu-open');
  $('searchInput').value = S.route.name === 'search' ? (S.route.f.q || '') : '';
  if (S.route.name !== 'files') S.folderNode = null;
  renderNav();
  await load(true);
}

/** Yüklenirken satır iskeletleri (yalnız sayfa değişiminde ve istek 150 ms'yi aşarsa). */
function skeleton() {
  const rows = Array.from({ length: 8 }, (_, i) => el('div', { class: 'sk-row' }, el('i', { class: 'sk sk-ico' }), el('i', { class: 'sk sk-line', style: `width:${38 + ((i * 17) % 34)}%` }), el('i', { class: 'sk sk-meta' })));
  return el('div', { class: 'skeleton', 'aria-busy': 'true', 'aria-label': t('loading') },
    el('i', { class: 'sk sk-title' }), el('div', { class: 'sk-cards' }, ...Array.from({ length: 4 }, () => el('i', { class: 'sk sk-card' }))), el('div', { class: 'sk-list' }, ...rows));
}

async function load(fresh = false) {
  const r = S.route;
  const skTimer = fresh === true && r.name !== 'edit' ? setTimeout(() => view.replaceChildren(skeleton()), 150) : null;
  try { await loadInner(r); } finally { clearTimeout(skTimer); }
}

async function loadInner(r) {
  if (r.name === 'edit') {
    $('selbar').hidden = true;
    refreshDetails();
    try {
      await renderEditor(view, r.id, (node) => { location.hash = node.parent_id && node.access === 'owner' ? '#/files/' + node.parent_id : (node.access === 'owner' ? '#/files' : '#/shared'); });
    } catch (e) { toast(errMsg(e)); location.hash = '#/files'; }
    return;
  }
  try {
    if (r.name === 'files') {
      const [res, fn] = await Promise.all([
        get('nodes' + qs({ parent: r.id || 'root', sort: S.sort, dir: S.dir })).catch((e) => e),
        r.id ? get('nodes/' + r.id).then((x) => x.node) : null,
      ]);
      // Uygulamalar arası #/files/<dosya> bağlantısı: dosyanın klasörünü aç, dosyayı seç ve önizle.
      if (fn && fn.kind === 'file') {
        S.openAfter = fn;
        location.replace(fn.parent_id ? '#/files/' + fn.parent_id : (fn.access === 'owner' ? '#/files' : '#/shared'));
        return;
      }
      if (res instanceof Error) throw res;
      S.nodes = res.nodes;
      S.folder = res.folder;
      S.folderNode = fn;
    } else if (r.name === 'search') {
      const f = { ...r.f };
      delete f.in_name;
      S.nodes = Object.keys(f).length ? (await get('search' + qs({ ...f, limit: 200 }))).nodes : [];
    } else if (r.name === 'links') {
      S.shares = (await get('shares')).shares;
      S.nodes = [];
    } else if (r.name === 'shared') {
      S.nodes = (await get('shared-with-me')).nodes;
    } else if (r.name === 'home') {
      S.home = await get('home');
      S.nodes = [...S.home.folders, ...S.home.recent];
    } else if (r.name === 'storage') {
      S.storage = await get('storage' + qs({ limit: STORAGE_PAGE, offset: 0 }));
      S.storage.done = S.storage.files.length < STORAGE_PAGE;
      S.nodes = S.storage.files;
    } else {
      S.nodes = (await get(r.name)).nodes;
    }
  } catch (e) {
    if (e.status === 404 && r.name === 'files') {
      // Paylaşılan tek dosyanın klasörüne erişim yoksa dosya "Benimle paylaşılanlar" üzerinde açılır.
      if (S.openAfter) { location.replace('#/shared'); return; }
      toast(t('error_not_found')); location.hash = '#/files'; return;
    }
    toast(errMsg(e));
    S.nodes = [];
  }
  renderNav();
  render();
  usage();
  if (S.openAfter) {
    const want = S.openAfter;
    S.openAfter = null;
    const n = S.nodes.find((x) => x.id === want.id);
    if (n) { S.sel = new Set([n.id]); S.last = n.id; updateSel(); }
    openNode(n || want, n ? S.nodes.filter((x) => x.kind === 'file') : [want]);
  }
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

const TITLES = { home: 'nav_home', starred: 'starred', recent: 'recent', shared: 'shared_with_me', links: 'links', trash: 'trash', storage: 'storage' };
const inSharedTree = () => S.route.name === 'files' && S.folderNode && S.folderNode.access !== 'owner';
const showOwner = () => ['shared', 'search', 'starred', 'home'].includes(S.route.name) || inSharedTree();

function render() {
  const r = S.route;
  const head = el('div', { class: 'view-head' });
  if (r.name === 'files') {
    const crumbs = el('nav', { class: 'crumbs', 'aria-label': 'breadcrumb' });
    if (inSharedTree()) crumbs.append(el('a', { href: '#/shared' }, t('shared_with_me')));
    else { const rootA = el('a', { href: '#/files' }, t('my_files')); dropTarget(rootA, null); crumbs.append(rootA); }
    for (const p of S.folder?.path || []) {
      const a = el('a', { href: '#/files/' + p.id }, p.name);
      if (!inSharedTree() || can(S.folderNode, 'editor')) dropTarget(a, p.id);
      crumbs.append(el('span', { class: 'sep' }, '›'), a);
    }
    if (S.folderNode?.shared) crumbs.append(el('span', { class: 'shared-badge', title: t('shared_badge'), html: ICONS.people }));
    head.append(crumbs);
  } else if (r.name === 'search') {
    head.append(el('div', { class: 'crumbs' }, el('span', {}, r.f.q ? t('search_results', { q: r.f.q }) : t('search'))));
  } else {
    head.append(el('div', { class: 'crumbs' }, el('span', {}, t(TITLES[r.name]))));
  }
  const actions = el('div', { class: 'head-actions' });
  if (r.name === 'trash' && S.nodes.length) actions.append(el('button', { type: 'button', class: 'btn btn-danger', onclick: emptyTrash }, t('empty_trash_btn')));
  if (r.name === 'files' && folderEditable()) {
    actions.append(
      el('button', { type: 'button', class: 'btn', html: ICONS.newFolder, onclick: newFolder }, t('new_folder')),
      el('button', { type: 'button', class: 'btn btn-primary', html: ICONS.upload, onclick: (e) => uploadMenu(e.currentTarget) }, t('upload')));
  }
  if (r.name === 'files' && S.folderNode && !folderEditable()) actions.append(el('span', { class: 'tag role-tag' }, t('role_' + S.folderNode.access)));
  head.append(actions);
  const parts = [head];
  if (r.name === 'search') parts.push(renderChips());
  if (r.name === 'files' && S.folderNode?.description) parts.push(el('p', { class: 'hint folder-desc' }, S.folderNode.description));
  if (r.name === 'trash') parts.push(el('p', { class: 'hint' }, t('trash_hint')));
  if (r.name === 'storage') parts.push(renderStorageHead());
  if (r.name === 'links') parts.push(renderShares());
  else if (r.name === 'home') parts.push(...renderHome());
  else if (!S.nodes.length) parts.push(renderEmpty());
  else if (r.name === 'files' || r.name === 'shared') parts.push(...renderSections());
  else parts.push(S.mode === 'grid' && r.name !== 'storage' ? renderGrid(S.nodes) : renderList(S.nodes));
  if (r.name === 'storage' && S.storage && !S.storage.done && S.nodes.length && S.nodes.length % STORAGE_PAGE === 0) {
    parts.push(el('div', { class: 'more-row' }, el('button', { type: 'button', class: 'btn', onclick: storageMore }, t('show_more'))));
  }
  view.replaceChildren(...parts);
  $('viewToggle').innerHTML = S.mode === 'grid' ? ICONS.listIco : ICONS.grid;
  renderSelbar();
  refreshDetails();
}

function renderEmpty() {
  const r = S.route.name;
  const key = { files: 'empty_folder', starred: 'empty_starred', recent: 'empty_recent', trash: 'empty_trash', search: 'empty_search', shared: 'empty_shared_with_me', storage: 'empty_storage' }[r];
  const editable = r === 'files' && folderEditable();
  return el('div', { class: 'empty' }, el('span', { html: ICONS[r === 'trash' ? 'trash' : r === 'shared' ? 'people' : 'home'] }), el('h2', {}, t(key)),
    editable ? el('p', {}, t('empty_folder_hint')) : r === 'shared' ? el('p', {}, t('empty_shared_hint')) : null,
    editable ? el('div', { class: 'empty-actions' },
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

function setSort(key, dir) {
  S.sort = key; S.dir = dir || (key === 'name' ? 'asc' : 'desc');
  store('sort', S.sort); store('dir', S.dir); load();
}

function sortHead(key, label, cls) {
  const on = S.sort === key;
  if (S.route.name !== 'files') return el('span', { class: cls }, label);
  return el('span', { class: cls }, el('button', { type: 'button', class: 'sort-h' + (on ? ' on' : ''), 'aria-sort': on ? (S.dir === 'asc' ? 'ascending' : 'descending') : null,
    onclick: () => (on ? setSort(key, S.dir === 'asc' ? 'desc' : 'asc') : setSort(key)) }, label, on ? el('span', { class: 'sort-ar', 'aria-hidden': 'true' }, S.dir === 'asc' ? '↑' : '↓') : null));
}

/** Klasör görünümünde sıralama düğmesi (klasör kartları ve dosya listesi birlikte sıralanır). */
function sortControl() {
  if (S.route.name !== 'files') return null;
  const label = t('sort_' + (['name', 'date', 'size'].includes(S.sort) ? S.sort : 'name'));
  return el('button', { type: 'button', class: 'btn btn-quiet sort-btn', 'aria-label': t('sort_by') + ': ' + label, onclick: (e) => {
    const r = e.currentTarget.getBoundingClientRect();
    const mark = (on) => (on ? 'check' : 'blank');
    showMenu(Math.max(8, r.right - 220), r.bottom + 4, [
      ...['name', 'date', 'size'].map((k) => ({ icon: mark(S.sort === k), label: t('sort_' + k), fn: () => setSort(k, S.sort === k ? S.dir : null) })),
      'sep',
      { icon: mark(S.dir === 'asc'), label: t('sort_asc'), fn: () => setSort(S.sort, 'asc') },
      { icon: mark(S.dir === 'desc'), label: t('sort_desc'), fn: () => setSort(S.sort, 'desc') },
    ]);
  } }, label, el('span', { class: 'sort-ar', 'aria-hidden': 'true' }, S.dir === 'asc' ? '↑' : '↓'));
}

const DS = ['exif', 'video', 'pdf', 'office', 'filename', 'client', 'upload'];
/** Tarih hücresinin ipucu: tam tarih ve tarihin nereden geldiği. */
function dateTitle(n) {
  const iso = nodeDate(n);
  return fullDate(iso) + (n.kind === 'file' && DS.includes(n.date_source) ? ' — ' + t('ds_' + n.date_source) : '');
}

function nameCell(n, trash) {
  return el('div', { class: 'nm' }, iconEl(n), el('span', { title: n.name, class: 'nm-text' }, n.name),
    n.shared ? el('span', { class: 'shared-badge', title: t('shared_badge'), 'aria-label': t('shared_badge'), html: ICONS.people }) : null,
    n.is_starred ? el('span', { class: 'star', html: ICONS.starFill }) : null,
    el('div', { class: 'sub' }, showOwner() ? ownerLabel(n) + ' · ' : '', listDate(trash ? n.trashed_at : nodeDate(n)), n.kind === 'file' ? ' · ' + fmtBytes(n.size) : ''));
}

function renderList(nodes) {
  const trash = S.route.name === 'trash';
  const owner = showOwner();
  const all = el('input', { type: 'checkbox', class: 'chk', 'aria-label': t('select_all'), checked: S.sel.size > 0 && S.sel.size === S.nodes.length, onchange: (e) => { S.sel = new Set(e.target.checked ? S.nodes.map((n) => n.id) : []); updateSel(); } });
  const list = el('div', { class: 'list' + (owner ? ' with-owner' : ''), role: 'grid' },
    el('div', { class: 'row head' }, all, sortHead('name', t('name'), 'nm'), owner ? el('span', { class: 'c-owner' }, t('d_owner')) : null,
      sortHead('date', trash ? t('trashed_on') : t('date_col'), 'c-mod'), sortHead('size', t('size'), 'c-size'), el('span')));
  for (const n of nodes) {
    const row = el('div', { class: 'row item' + (S.sel.has(n.id) ? ' selected' : ''), role: 'row', dataset: { id: n.id }, tabindex: 0 },
      el('input', { type: 'checkbox', class: 'chk', checked: S.sel.has(n.id), 'aria-label': n.name, onclick: (e) => { e.stopPropagation(); toggleSel(n.id, e); } }),
      nameCell(n, trash),
      owner ? el('span', { class: 'meta c-owner' }, ownerLabel(n)) : null,
      el('span', { class: 'meta c-mod', title: trash ? fullDate(n.trashed_at) : dateTitle(n) }, listDate(trash ? n.trashed_at : nodeDate(n))),
      el('span', { class: 'meta c-size' }, n.kind === 'file' ? fmtBytes(n.size) : '—'),
      el('button', { type: 'button', class: 'icon-btn more', 'aria-label': t('more_actions'), html: ICONS.more, onclick: (e) => { e.stopPropagation(); itemMenu(n, e.currentTarget.getBoundingClientRect()); } }));
    wireItem(row, n);
    list.append(row);
  }
  return list;
}

function tileFor(n) {
  const k = kindOf(n);
  const thumb = el('div', { class: 'thumb ft-' + k });
  if (n.has_preview) {
    thumb.append(el('img', { src: `/api/v1/nodes/${n.id}/thumb?v=${n.version}`, alt: '', loading: 'lazy' }));
    if (k === 'video') thumb.append(el('span', { class: 'play-badge', 'aria-hidden': 'true', html: '<svg viewBox="0 0 24 24"><path d="M9 7v10l8-5z" fill="currentColor" stroke="none"/></svg>' }));
  } else { thumb.innerHTML = ftIcon(k); thumb.style.color = iconColor(n); }
  if (k === 'shortcut') thumb.append(el('span', { class: 'sc-badge big', html: ICONS.shortcutBadge }));
  const tile = el('div', { class: 'tile item' + (S.sel.has(n.id) ? ' selected' : ''), dataset: { id: n.id }, tabindex: 0 },
    el('input', { type: 'checkbox', class: 'chk', checked: S.sel.has(n.id), 'aria-label': n.name, onclick: (e) => { e.stopPropagation(); toggleSel(n.id, e); } }),
    thumb, el('div', { class: 'cap' }, iconEl(n, false), el('div', { class: 'cap-t' }, el('span', { class: 'cap-name', title: n.name }, n.name),
      el('span', { class: 'cap-sub', title: dateTitle(n) }, listDate(S.route.name === 'trash' ? n.trashed_at : nodeDate(n)), n.kind === 'file' ? ' · ' + fmtBytes(n.size) : '')),
      n.shared ? el('span', { class: 'shared-badge', title: t('shared_badge'), html: ICONS.people }) : null,
      el('button', { type: 'button', class: 'icon-btn more', 'aria-label': t('more_actions'), html: ICONS.more, onclick: (e) => { e.stopPropagation(); itemMenu(n, e.currentTarget.getBoundingClientRect()); } })));
  wireItem(tile, n);
  return tile;
}

function renderGrid(nodes) {
  const g = el('div', { class: 'grid' + (S.sel.size ? ' selecting' : '') });
  for (const n of nodes) g.append(tileFor(n));
  return g;
}

/** Klasör kartı: her klasör görünümünde "Klasörler" bölümünde. */
function folderCard(n) {
  const card = el('div', { class: 'fcard item' + (S.sel.has(n.id) ? ' selected' : ''), dataset: { id: n.id }, tabindex: 0 },
    el('input', { type: 'checkbox', class: 'chk', checked: S.sel.has(n.id), 'aria-label': n.name, onclick: (e) => { e.stopPropagation(); toggleSel(n.id, e); } }),
    iconEl(n, false),
    el('div', { class: 'fcard-t' }, el('span', { class: 'fcard-name', title: n.name }, n.name),
      showOwner() ? el('span', { class: 'fcard-sub' }, ownerLabel(n)) : null),
    n.shared ? el('span', { class: 'shared-badge', title: t('shared_badge'), 'aria-label': t('shared_badge'), html: ICONS.people }) : null,
    n.is_starred ? el('span', { class: 'star', html: ICONS.starFill }) : null,
    el('button', { type: 'button', class: 'icon-btn more', 'aria-label': t('more_actions'), html: ICONS.more, onclick: (e) => { e.stopPropagation(); itemMenu(n, e.currentTarget.getBoundingClientRect()); } }));
  wireItem(card, n);
  return card;
}

const secHead = (title, n, extra = null) => el('div', { class: 'sec-head' }, el('h2', { class: 'sec-title' }, title, el('span', { class: 'sec-count' }, String(n))), extra);

/** Klasör görünümü: önce "Klasörler" (kartlar), sonra "Dosyalar" (liste ya da ızgara). */
function renderSections() {
  const folders = S.nodes.filter((n) => n.kind === 'folder');
  const files = S.nodes.filter((n) => n.kind !== 'folder');
  S.nodes = [...folders, ...files]; // klavye ve Shift ile seçim ekrandaki sırayı izler
  const out = [];
  const sort = sortControl();
  if (folders.length) out.push(el('section', { class: 'sec sec-folders', 'aria-label': t('sec_folders') }, secHead(t('sec_folders'), folders.length, sort), el('div', { class: 'fgrid' }, ...folders.map(folderCard))));
  if (files.length) out.push(el('section', { class: 'sec sec-files', 'aria-label': t('sec_files') }, secHead(t('sec_files'), files.length, folders.length ? null : sort), S.mode === 'grid' ? renderGrid(files) : renderList(files)));
  return out;
}

function renderHome() {
  const h = S.home || { folders: [], recent: [] };
  if (!h.folders.length && !h.recent.length) {
    return [el('div', { class: 'empty' }, el('span', { html: ICONS.homeIco }), el('h2', {}, t('empty_home')), el('p', {}, t('empty_home_hint')),
      el('div', { class: 'empty-actions' }, el('a', { class: 'btn btn-primary', href: '#/files' }, t('my_files'))))];
  }
  const out = [];
  if (h.folders.length) {
    const fg = el('div', { class: 'fchips' });
    for (const f of h.folders) {
      const chip = el('div', { class: 'fchip item', dataset: { id: f.id }, tabindex: 0 }, iconEl(f, false),
        el('div', { class: 'fchip-t' }, el('b', { title: f.name }, f.name), el('span', {}, f.access === 'owner' ? t('my_files') : ownerLabel(f))),
        el('button', { type: 'button', class: 'icon-btn more', 'aria-label': t('more_actions'), html: ICONS.more, onclick: (e) => { e.stopPropagation(); itemMenu(f, e.currentTarget.getBoundingClientRect()); } }));
      wireItem(chip, f);
      fg.append(chip);
    }
    out.push(el('h2', { class: 'sec-title' }, t('home_folders')), fg);
  }
  if (h.recent.length) {
    out.push(el('h2', { class: 'sec-title' }, t('home_files')), S.mode === 'grid' ? renderGrid(h.recent) : renderList(h.recent));
  }
  return out;
}

function renderStorageHead() {
  const s = S.storage || { used_bytes: 0, quota_bytes: null, trash_bytes: 0, versions_bytes: 0 };
  const pct = s.quota_bytes ? Math.min(100, s.used_bytes * 100 / s.quota_bytes) : 0;
  const filesBytes = Math.max(0, s.used_bytes - s.trash_bytes - s.versions_bytes);
  const seg = (bytes, cls) => { const i = el('i', { class: cls }); i.style.width = (s.quota_bytes ? bytes * 100 / s.quota_bytes : (s.used_bytes ? bytes * 100 / s.used_bytes : 0)) + '%'; return i; };
  return el('section', { class: 'storage-card' },
    el('div', { class: 'st-big' }, el('b', {}, fmtBytes(s.used_bytes)), s.quota_bytes ? el('span', {}, ' / ' + fmtBytes(s.quota_bytes) + ' · ' + t('used_pct', { n: Math.round(pct) })) : el('span', {}, ' ' + t('st_used'))),
    el('div', { class: 'st-bar' + (pct > 90 ? ' warn' : '') }, seg(filesBytes, 's-files'), seg(s.versions_bytes, 's-ver'), seg(s.trash_bytes, 's-trash')),
    el('ul', { class: 'st-legend' },
      el('li', {}, el('i', { class: 's-files' }), t('st_files'), el('b', {}, fmtBytes(filesBytes))),
      el('li', {}, el('i', { class: 's-ver' }), t('st_versions'), el('b', {}, fmtBytes(s.versions_bytes))),
      el('li', {}, el('i', { class: 's-trash' }), t('trash'), el('b', {}, fmtBytes(s.trash_bytes)),
        s.trash_bytes > 0 ? el('button', { type: 'button', class: 'btn btn-danger', onclick: emptyTrash }, t('empty_trash_btn')) : null)),
    el('h2', { class: 'sec-title' }, t('st_largest')));
}

async function storageMore() {
  try {
    const r = await get('storage' + qs({ limit: STORAGE_PAGE, offset: S.nodes.length }));
    S.nodes = [...S.nodes, ...r.files];
    S.storage.files = S.nodes;
    if (r.files.length < STORAGE_PAGE) S.storage.done = true;
    render();
  } catch (e) { toast(errMsg(e)); }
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
      el('button', { type: 'button', class: 'icon-btn', title: t('share_revoke'), 'aria-label': t('share_revoke'), html: ICONS.close, onclick: async () => { await del('shares/' + s.id); toast(t('share_revoked')); load(); } })));
  }
  return list;
}

/* ---------------------------------------------------------------- arama filtreleri (W6) */

const TYPES = ['folder', 'document', 'spreadsheet', 'presentation', 'pdf', 'image', 'video', 'audio', 'archive', 'shortcut'];
const MODIFIED = ['today', '7d', '30d', 'this_year', 'last_year'];

function setFilter(patchF) {
  const f = { ...S.route.f, ...patchF };
  for (const k of Object.keys(f)) if (!f[k]) delete f[k];
  location.hash = searchHash(f);
}

function renderChips() {
  const f = S.route.f;
  const chip = (label, active, onclick, clear) => el('span', { class: 'chip' + (active ? ' on' : '') },
    el('button', { type: 'button', class: 'chip-main', onclick }, active ? el('span', { html: ICONS.check }) : null, label, clear ? null : el('span', { class: 'caret' }, '▾')),
    active && clear ? el('button', { type: 'button', class: 'chip-x', 'aria-label': t('filter_clear'), title: t('filter_clear'), html: ICONS.close, onclick: clear }) : null);
  const menuAt = (e, items) => { const r = e.currentTarget.getBoundingClientRect(); showMenu(r.left, r.bottom + 4, items); };
  const typeChip = chip(f.type ? t('ft_' + f.type) : t('filter_type'), !!f.type, (e) => menuAt(e, [
    { icon: 'close', label: t('filter_any'), fn: () => setFilter({ type: null }) }, 'sep',
    ...TYPES.map((x) => ({ icon: x === 'folder' ? 'folder' : x === 'shortcut' ? 'shortcut' : x === 'pdf' ? 'pdf' : x === 'image' ? 'image' : x === 'video' ? 'video' : x === 'audio' ? 'audio' : x === 'archive' ? 'archive' : x === 'spreadsheet' ? 'sheet' : x === 'presentation' ? 'slide' : 'doc', label: t('ft_' + x), fn: () => setFilter({ type: x }) }))]));
  const modLabel = f.modified ? t('fm_' + f.modified) : (f.after || f.before) ? [f.after, f.before].filter(Boolean).join(' – ') : t('filter_modified');
  const modChip = chip(modLabel, !!(f.modified || f.after || f.before), (e) => menuAt(e, [
    { icon: 'close', label: t('filter_any'), fn: () => setFilter({ modified: null, after: null, before: null }) }, 'sep',
    ...MODIFIED.map((x) => ({ icon: 'recent', label: t('fm_' + x), fn: () => setFilter({ modified: x, after: null, before: null }) })),
    { icon: 'recent', label: t('fm_range'), fn: dateRange }]));
  const ownChip = chip(f.owner ? t('fo_' + f.owner) : t('filter_owner'), !!f.owner, (e) => menuAt(e, [
    { icon: 'close', label: t('fo_any'), fn: () => setFilter({ owner: null }) },
    { icon: 'home', label: t('fo_me'), fn: () => setFilter({ owner: 'me' }) },
    { icon: 'people', label: t('fo_others'), fn: () => setFilter({ owner: 'others' }) }]));
  const starChip = chip(t('starred'), f.starred === '1', () => setFilter({ starred: f.starred === '1' ? null : '1' }), () => setFilter({ starred: null }));
  const parts = [typeChip, modChip, ownChip, starChip];
  if (f.day) parts.push(chip(t('filter_day', { day: new Date(f.day + 'T12:00:00').toLocaleDateString(OF.locale, { dateStyle: 'long' }) }), true, () => {}, () => setFilter({ day: null })));
  if (f.in) parts.push(chip(t('filter_in', { name: f.in_name || '…' }), true, () => {}, () => setFilter({ in: null, in_name: null })));
  if (Object.keys(f).some((k) => k !== 'q')) parts.push(el('button', { type: 'button', class: 'linklike chips-clear', onclick: () => setFilter({ type: null, modified: null, after: null, before: null, day: null, owner: null, starred: null, in: null, in_name: null }) }, t('filters_clear')));
  return el('div', { class: 'chips', role: 'toolbar', 'aria-label': t('filters') }, ...parts);
}

function dateRange() {
  modal((close) => {
    const a = el('input', { type: 'date', value: S.route.f.after || '' });
    const b = el('input', { type: 'date', value: S.route.f.before || '' });
    return el('form', { onsubmit: (e) => { e.preventDefault(); close({ after: a.value, before: b.value }); } }, el('h2', {}, t('fm_range')),
      el('label', {}, t('fm_after')), a, el('label', {}, t('fm_before')), b,
      el('div', { class: 'actions' }, el('button', { type: 'button', class: 'btn', onclick: () => close(null) }, t('cancel')), el('button', { type: 'submit', class: 'btn btn-primary' }, t('apply'))));
  }).then((v) => { if (v) setFilter({ modified: null, after: v.after || null, before: v.before || null }); });
}

/* ---- arama kutusu önerileri */

const sug = $('suggest');
let sugTimer = null, sugSeq = 0;
function hideSuggest() { sug.hidden = true; sug.replaceChildren(); $('searchInput').setAttribute('aria-expanded', 'false'); }

async function showSuggest() {
  const q = $('searchInput').value.trim();
  const seq = ++sugSeq;
  const typeRow = el('div', { class: 'sug-types' }, ...['folder', 'document', 'spreadsheet', 'pdf', 'image', 'video'].map((x) =>
    el('button', { type: 'button', class: 'chip-main sug-type', onmousedown: (e) => e.preventDefault(), onclick: () => { hideSuggest(); location.hash = searchHash({ q, type: x }); } }, t('ft_' + x))));
  const items = [typeRow];
  const folderId = S.route.name === 'files' ? S.route.id : null;
  if (q) {
    let nodes = [];
    try { nodes = (await get('search' + qs({ q, limit: 6 }))).nodes; } catch { nodes = []; }
    if (seq !== sugSeq) return;
    for (const n of nodes) {
      items.push(el('button', { type: 'button', class: 'sug-item', onmousedown: (e) => e.preventDefault(), onclick: () => { hideSuggest(); openNode(n); } },
        iconEl(n, false), el('span', { class: 'grow' }, n.name), el('small', {}, ownerLabel(n) + ' · ' + listDate(nodeDate(n)))));
    }
    if (folderId) items.push(el('button', { type: 'button', class: 'sug-item sug-all', onmousedown: (e) => e.preventDefault(), onclick: () => { hideSuggest(); location.hash = searchHash({ q, in: folderId, in_name: S.folderNode?.name || '' }); } },
      el('span', { html: ICONS.move }), el('span', { class: 'grow' }, t('search_in_folder', { q, name: S.folderNode?.name || '' }))));
    items.push(el('button', { type: 'button', class: 'sug-item sug-all', onmousedown: (e) => e.preventDefault(), onclick: () => { hideSuggest(); location.hash = searchHash({ q }); } },
      el('span', { html: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4"/></svg>' }), el('span', { class: 'grow' }, t('search_all', { q }))));
  } else {
    items.push(el('p', { class: 'note sug-hint' }, t('search_hint')));
  }
  if (document.activeElement !== $('searchInput') && !sug.contains(document.activeElement)) return;
  sug.replaceChildren(...items);
  sug.hidden = false;
  $('searchInput').setAttribute('aria-expanded', 'true');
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
  view.querySelectorAll('.grid').forEach((g) => g.classList.toggle('selecting', S.sel.size > 0));
  renderSelbar();
  clearTimeout(updateSel.timer);
  updateSel.timer = setTimeout(refreshDetails, 120);
}

function selected() { return S.nodes.filter((n) => S.sel.has(n.id)); }

function renderSelbar() {
  const bar = $('selbar');
  const items = selected();
  if (!items.length || S.route.name === 'edit') { bar.hidden = true; return; }
  const trash = S.route.name === 'trash';
  const ed = canAll(items, 'editor');
  const one = items.length === 1 ? items[0] : null;
  const noSc = !items.some((n) => n.kind === 'shortcut');
  const b = (icon, label, fn, cls = '') => el('button', { type: 'button', class: 'icon-btn ' + cls, title: label, 'aria-label': label, html: ICONS[icon], onclick: fn });
  bar.replaceChildren(b('close', t('clear_selection'), () => { S.sel.clear(); updateSel(); }), el('span', { class: 'count' }, t('selected', { n: items.length })),
    ...(trash ? [b('restore', t('restore'), () => bulk('restore', items).then(() => load())), b('trash', t('delete_forever'), () => purge(items))]
      : [noSc ? b('download', t('download'), () => downloadItems(items)) : null,
        one && ed && noSc ? b('share', t('share'), () => shareDialog(one, load), 'sb-share') : null,
        one && ed && noSc ? b('link', t('copy_link'), () => copyLink(one), 'sb-link') : null,
        ed ? b('move', t('move'), () => moveItems(items, 'move')) : null,
        b('copy', t('copy'), () => moveItems(items, 'copy')),
        ed ? b('trash', t('to_trash'), () => trashItems(items)) : null,
        b('info', t('details_show'), toggleDetails, 'sb-info' + (S.details ? ' on' : '')),
        one ? b('more', t('more_actions'), (e) => itemMenu(one, e.currentTarget.getBoundingClientRect())) : null].filter(Boolean)));
  bar.hidden = false;
}

/* ---- ayrıntılar paneli (W2) */

let panelKey = null;
function refreshDetails(force = false) {
  const box = $('details');
  const on = S.details && S.route.name !== 'edit';
  box.hidden = !on;
  $('infoBtn').classList.toggle('on', on);
  $('infoBtn').setAttribute('aria-pressed', on ? 'true' : 'false');
  document.getElementById('app').classList.toggle('details-open', on);
  if (!on) { panelKey = null; return; }
  const items = selected();
  const target = items.length === 1 ? items[0] : (items.length === 0 && S.route.name === 'files' ? S.folderNode : null);
  const key = `${S.route.name}:${items.length}:${target?.id || '-'}:${target?.version ?? ''}:${target?.updated_at ?? ''}`;
  if (!force && key === panelKey) return;
  panelKey = key;
  const inner = el('div', { class: 'details-in' });
  const title = target ? target.name : items.length > 1 ? t('selected', { n: items.length }) : (S.route.name === 'files' ? t('my_files') : t(TITLES[S.route.name] || 'search'));
  box.replaceChildren(el('div', { class: 'details-head' }, target ? iconEl(target, false) : el('span', { class: 'ficon', html: ICONS.info }), el('h2', { title }, title),
    el('button', { type: 'button', class: 'icon-btn', 'aria-label': t('close'), title: t('close'), html: ICONS.close, onclick: toggleDetails })), inner);
  if (items.length > 1) { inner.append(el('div', { class: 'pempty' }, el('p', {}, t('details_many', { n: items.length })))); return; }
  tabbedPanel(inner, target, ['details', 'activity'], { active: S.ptab, onTab: (k) => { S.ptab = k; }, onChange: () => load(), onShare: (n) => shareDialog(n, load) });
}

function toggleDetails() {
  S.details = !S.details;
  store('details', S.details ? '1' : '0');
  refreshDetails(true);
  renderSelbar();
}

/* ---------------------------------------------------------------- öğe olayları */

let suppressClick = false;
function wireItem(node, n) {
  let pressTimer = null;
  node.addEventListener('click', (e) => {
    if (isTouch && !S.sel.size) return openItem(n);
    if (e.ctrlKey || e.metaKey || e.shiftKey || (isTouch && S.sel.size)) return toggleSel(n.id, e);
    S.sel = new Set([n.id]); S.last = n.id; updateSel();
  });
  node.addEventListener('dblclick', () => openItem(n));
  node.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target === node) openItem(n); });
  node.addEventListener('contextmenu', (e) => {
    e.preventDefault();
    if (!S.sel.has(n.id)) { S.sel = new Set([n.id]); updateSel(); }
    itemMenu(n, { left: e.clientX, bottom: e.clientY });
  });
  node.addEventListener('touchstart', () => { pressTimer = setTimeout(() => { pressTimer = null; toggleSel(n.id); }, 500); }, { passive: true });
  node.addEventListener('touchend', (e) => { if (pressTimer === null) e.preventDefault(); clearTimeout(pressTimer); });
  node.addEventListener('touchmove', () => clearTimeout(pressTimer), { passive: true });
  if (S.route.name !== 'trash') {
    node.draggable = !isTouch && can(n, 'editor');
    node.addEventListener('dragstart', (e) => {
      if (!S.sel.has(n.id)) { S.sel = new Set([n.id]); }
      e.dataTransfer.setData('application/x-ownfiles', JSON.stringify([...S.sel]));
      e.dataTransfer.effectAllowed = 'move';
    });
    if (n.kind === 'folder' && can(n, 'editor')) dropTarget(node, n.id);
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

const viewerActions = { share: (f) => shareDialog(f, load), edit: (f) => { location.hash = '#/edit/' + f.id; }, onChange: () => load() };

function openItem(n) {
  if (S.route.name === 'trash') return;
  openNode(n, S.nodes);
}

/** Düğümü açar: klasör → gezin, kısayol → hedef (W4), dosya → görüntüleyici. */
function openNode(n, siblings = [n], opts = {}) {
  if (n.kind === 'shortcut') return openShortcut(n);
  if (n.kind === 'folder') { location.hash = '#/files/' + n.id; return; }
  const files = siblings.filter((x) => x.kind === 'file');
  const i = files.findIndex((x) => x.id === n.id);
  openViewer(i >= 0 ? files : [n], Math.max(0, i), viewerActions, opts);
}

async function openShortcut(n) {
  if (!n.shortcut_target_id) { toast(t('shortcut_missing')); return; }
  try {
    const r = await get('nodes/' + n.shortcut_target_id);
    if (r.node.trashed_at) { toast(t('shortcut_missing')); return; }
    openNode(r.node);
  } catch (e) { toast(e.status === 404 ? t('shortcut_missing') : errMsg(e)); }
}

/** Ardışık/uçtaki ayraçları temizler. */
function cleanMenu(items) {
  const out = [];
  for (const it of items.filter(Boolean)) {
    if (it === 'sep' && (!out.length || out[out.length - 1] === 'sep')) continue;
    out.push(it);
  }
  while (out[out.length - 1] === 'sep') out.pop();
  return out;
}

function itemMenu(n, rect) {
  const items = selected().length > 1 && S.sel.has(n.id) ? selected() : [n];
  const many = items.length > 1;
  const x = rect.left, y = rect.bottom;
  if (S.route.name === 'trash') {
    return showMenu(x, y, [{ icon: 'restore', label: t('restore'), fn: () => bulk('restore', items).then(() => load()) }, { icon: 'trash', label: t('delete_forever'), danger: true, fn: () => purge(items) }]);
  }
  const ed = canAll(items, 'editor');
  const sc = n.kind === 'shortcut';
  const noSc = !items.some((i) => i.kind === 'shortcut');
  const mine = S.route.name === 'shared' && !many && n.access !== 'owner';
  showMenu(x, y, cleanMenu([
    !many ? { icon: n.kind === 'folder' ? 'home' : sc ? 'shortcut' : 'file', label: t('open'), fn: () => openItem(n) } : null,
    !many && isTextDoc(n) ? { icon: 'edit', label: can(n, 'editor') ? t('edit_text') : t('open_text'), fn: () => { location.hash = '#/edit/' + n.id; } } : null,
    noSc ? { icon: 'download', label: many || n.kind === 'folder' ? t('download_zip') : t('download'), fn: () => downloadItems(items) } : null,
    'sep',
    !many && ed && !sc ? { icon: 'share', label: t('share'), fn: () => shareDialog(n, load) } : null,
    !many && ed && !sc ? { icon: 'link', label: t('copy_link'), fn: () => copyLink(n) } : null,
    'sep',
    !many && ed ? { icon: 'rename', label: t('rename'), fn: () => renameItem(n) } : null,
    !many && ed && n.kind === 'folder' ? { icon: 'palette', label: t('folder_color'), fn: () => pickColor(n) } : null,
    !many && ed && !sc ? { icon: 'edit', label: t('description_edit'), fn: () => editDescription(n) } : null,
    ed ? { icon: 'move', label: t('move'), fn: () => moveItems(items, 'move') } : null,
    !many && !sc ? { icon: 'shortcut', label: t('add_shortcut'), fn: () => addShortcut(n) } : null,
    { icon: 'copy', label: t('copy'), fn: () => moveItems(items, 'copy') },
    !many && n.kind === 'file' ? { icon: 'duplicate', label: t('make_copy'), fn: () => copyHere(n) } : null,
    !many ? { icon: n.is_starred ? 'star' : 'starFill', label: n.is_starred ? t('unstar') : t('star'), fn: () => star(n) } : null,
    'sep',
    !many && n.kind === 'file' ? { icon: 'versions', label: t('versions'), fn: () => versionsDialog(n, load, uploadNewVersion) } : null,
    !many && n.kind === 'file' ? { icon: 'comment', label: t('tab_comments'), fn: () => openNode(n, S.nodes, { side: 'comments' }) } : null,
    !many ? { icon: 'info', label: t('details_show'), fn: () => { S.sel = new Set([n.id]); updateSel(); if (!S.details) toggleDetails(); else refreshDetails(true); } } : null,
    mine ? { icon: 'leave', label: t('remove_shared'), fn: () => leaveShare(n) } : null,
    'sep',
    ed ? { icon: 'trash', label: t('to_trash'), danger: true, fn: () => trashItems(items) } : null,
  ]));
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
    if (ids.length) toast(t('trashed_n', { n: ids.length }), { label: t('undo'), fn: () => undoTrash(ids) });
  } catch (e) { toast(errMsg(e)); }
}

/** Çöpe atmayı geri alır; geri yüklenemeyenleri (ör. erişim kalmadı) kullanıcıya bildirir. */
async function undoTrash(ids) {
  try {
    const r = await bulk('restore', ids.map((id) => ({ id })));
    if (r.done.length && !r.failed.length) toast(t('restored_n', { n: r.done.length }));
  } catch (e) { toast(errMsg(e)); }
  load();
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

async function star(n, value = !n.is_starred) {
  try { await patch('nodes/' + n.id, { is_starred: value }); load(); } catch (e) { toast(errMsg(e)); }
}

async function pickColor(n) {
  const c = await colorDialog(n);
  if (c === null) return;
  try { await patch('nodes/' + n.id, { color: c === 'none' ? null : c }); load(); } catch (e) { toast(errMsg(e)); }
}

async function editDescription(n) {
  const r = await descriptionDialog(n);
  if (!r) return;
  try { await patch('nodes/' + n.id, { description: r.value }); toast(t('saved')); load(); } catch (e) { toast(errMsg(e)); }
}

async function copyLink(n) {
  try {
    const r = await post('shares', { node_id: n.id, expires_in_days: null, password: null, allow_download: true });
    const ok = await copyText(r.url);
    toast(ok ? t('link_copied') : r.url);
  } catch (e) { toast(errMsg(e)); }
}

async function addShortcut(n) {
  const dest = await pickFolder(t('add_shortcut_title', { name: n.name }), t('add_shortcut_here'), null, []);
  if (dest === null) return;
  try {
    await post('shortcuts', { target_id: n.id, parent_id: dest === 'root' ? null : dest });
    toast(t('shortcut_added'), { label: t('show'), fn: () => { location.hash = dest === 'root' ? '#/files' : '#/files/' + dest; } });
    load();
  } catch (e) { toast(errMsg(e)); }
}

async function copyHere(n) {
  try { const r = await post(`nodes/${n.id}/copy-here`); toast(t('copy_made', { name: r.node.name })); load(); } catch (e) { toast(errMsg(e)); }
}

async function leaveShare(n) {
  if (!(await confirmBox(t('confirm_leave', { name: n.name }), t('remove_shared')))) return;
  try { await del(`nodes/${n.id}/members/${OF.user.id}`); toast(t('left_share')); load(); } catch (e) { toast(errMsg(e)); }
}

function uploadNewVersion(node, file, done) {
  enqueue([{ file, parentId: null, relPath: '', onConflict: 'version', targetNodeId: node.id, onFinish: done }]);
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
  return copyInto(items, parent);
}

async function copyInto(items, parent) {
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

function currentFolder() { return S.route.name === 'files' ? S.route.id : null; }
/** Şu anki klasöre yazılabilir mi (kök ya da düzenleyen/sahip). */
function folderEditable() { return S.route.name === 'files' && (!S.route.id || !S.folderNode || can(S.folderNode, 'editor')); }
/** Yeni öğelerin gideceği klasör: yazılabilirse bulunduğum klasör, değilse kendi kököm. */
function targetFolder() { return folderEditable() ? currentFolder() : null; }

async function afterCreate(parent) {
  if (S.route.name === 'files' && currentFolder() === parent) await load();
  else location.hash = parent ? '#/files/' + parent : '#/files';
}

async function newFolder() {
  const parent = targetFolder();
  const name = await promptName(t('new_folder'), '', t('create'));
  if (name === null) return;
  try { await post('folders', { parent_id: parent, name }); await afterCreate(parent); } catch (e) { toast(errMsg(e)); }
}

async function newTextDoc() {
  const parent = targetFolder();
  const name = await promptName(t('new_text'), t('untitled_doc') + '.txt', t('create'));
  if (name === null) return;
  try {
    const r = await post('files/text', { parent_id: parent, name, content: '' });
    location.hash = '#/edit/' + r.node.id;
  } catch (e) { toast(errMsg(e)); }
}

/* ---------------------------------------------------------------- yükleme */

async function startUploads(list) {
  if (!list.length) return;
  const parentId = targetFolder();
  const here = S.route.name === 'files' && currentFolder() === parentId;
  if (!here) location.hash = parentId ? '#/files/' + parentId : '#/files';
  const names = new Set(here ? S.nodes.map((n) => n.name.normalize('NFC').toLocaleLowerCase('tr')) : []);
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

setUploadDoneHandler(() => { if (S.route.name !== 'edit') load(); });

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

/* ---------------------------------------------------------------- alan seçimi (lasso, W11) */

let lasso = null;
view.addEventListener('mousedown', (e) => {
  if (isTouch || e.button !== 0 || S.route.name === 'edit' || S.route.name === 'links') return;
  if (e.target.closest('[data-id], button, input, a, select, textarea, label, .row.head, .chips, .storage-card')) return;
  lasso = { x: e.clientX, y: e.clientY, box: null, base: e.ctrlKey || e.metaKey || e.shiftKey ? new Set(S.sel) : new Set() };
  e.preventDefault();
});
addEventListener('mousemove', (e) => {
  if (!lasso) return;
  const dx = e.clientX - lasso.x, dy = e.clientY - lasso.y;
  if (!lasso.box) {
    if (Math.abs(dx) < 5 && Math.abs(dy) < 5) return;
    lasso.box = el('div', { class: 'lasso' });
    document.body.append(lasso.box);
  }
  const l = Math.min(e.clientX, lasso.x), tp = Math.min(e.clientY, lasso.y), w = Math.abs(dx), h = Math.abs(dy);
  Object.assign(lasso.box.style, { left: l + 'px', top: tp + 'px', width: w + 'px', height: h + 'px' });
  const sel = new Set(lasso.base);
  for (const it of view.querySelectorAll('[data-id]')) {
    const r = it.getBoundingClientRect();
    if (r.right >= l && r.left <= l + w && r.bottom >= tp && r.top <= tp + h) sel.add(it.dataset.id);
  }
  S.sel = sel;
  updateSel();
});
addEventListener('mouseup', () => {
  if (!lasso) return;
  if (lasso.box) { lasso.box.remove(); suppressClick = true; setTimeout(() => { suppressClick = false; }, 0); }
  lasso = null;
});

/* ---------------------------------------------------------------- üst çubuk */

function newMenuItems() {
  return [
    { icon: 'newFolder', label: t('new_folder'), fn: newFolder },
    { icon: 'newText', label: t('new_text'), fn: newTextDoc },
    'sep',
    { icon: 'upload', label: t('upload_files'), fn: () => $('fileInput').click() },
    { icon: 'upload', label: t('upload_folder'), fn: () => $('folderInput').click() },
  ];
}
$('newBtn').addEventListener('click', (e) => {
  const r = e.currentTarget.getBoundingClientRect();
  showMenu(r.left, r.bottom + 4, newMenuItems());
});
document.body.append(el('button', { type: 'button', class: 'fab', 'aria-label': t('new'), html: ICONS.plus, onclick: (e) => {
  const r = e.currentTarget.getBoundingClientRect();
  showMenu(r.left - 200, r.top - 230, newMenuItems());
} }));

$('viewToggle').addEventListener('click', () => { S.mode = S.mode === 'grid' ? 'list' : 'grid'; store('mode', S.mode); render(); });
$('infoBtn').innerHTML = ICONS.info;
$('infoBtn').addEventListener('click', toggleDetails);
$('appsBtn').innerHTML = ICONS.apps;
$('appsBtn').addEventListener('click', (e) => appsMenu(e.currentTarget));
$('pairBtn').addEventListener('click', () => pairDialog());
$('helpBtn').innerHTML = ICONS.keyboard;
$('helpBtn').addEventListener('click', () => helpDialog());
$('menuBtn').addEventListener('click', () => { document.getElementById('app').classList.add('menu-open'); $('scrim').hidden = false; });
$('scrim').addEventListener('click', () => { document.getElementById('app').classList.remove('menu-open'); $('scrim').hidden = true; });

const sInput = $('searchInput');
sInput.addEventListener('input', () => { clearTimeout(sugTimer); sugTimer = setTimeout(showSuggest, 200); });
sInput.addEventListener('focus', () => showSuggest());
sInput.addEventListener('blur', () => setTimeout(() => { if (!sug.contains(document.activeElement) && document.activeElement !== sInput) hideSuggest(); }, 150));
sInput.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') { hideSuggest(); sInput.blur(); }
  else if (e.key === 'ArrowDown') { const f = sug.querySelector('.sug-item'); if (f) { e.preventDefault(); f.focus(); } }
});
sug.addEventListener('keydown', (e) => {
  const bs = [...sug.querySelectorAll('.sug-item')], i = bs.indexOf(document.activeElement);
  if (e.key === 'ArrowDown' && i >= 0) { e.preventDefault(); bs[Math.min(i + 1, bs.length - 1)].focus(); }
  if (e.key === 'ArrowUp' && i >= 0) { e.preventDefault(); if (i === 0) sInput.focus(); else bs[i - 1].focus(); }
  if (e.key === 'Escape') { hideSuggest(); sInput.focus(); }
});
sug.addEventListener('focusout', () => setTimeout(() => { if (!sug.contains(document.activeElement) && document.activeElement !== sInput) hideSuggest(); }, 150));
$('searchForm').addEventListener('submit', (e) => {
  e.preventDefault();
  const q = sInput.value.trim();
  hideSuggest();
  const f = S.route.name === 'search' ? { ...S.route.f, q } : { q };
  if (!q) delete f.q;
  location.hash = Object.keys(f).length ? searchHash(f) : '#/files';
});
$('filterBtn').innerHTML = ICONS.filter;
$('filterBtn').addEventListener('click', () => {
  const q = sInput.value.trim();
  location.hash = searchHash(S.route.name === 'search' ? { ...S.route.f } : (q ? { q } : { owner: 'me' }));
});

/* ---------------------------------------------------------------- klavye kısayolları (W11) */

document.addEventListener('keydown', (e) => {
  if (e.defaultPrevented || e.target.closest('input, textarea, select, [contenteditable], .modal, .viewer, .menu') || document.querySelector('.modal-back, .viewer')) return;
  if (S.route.name === 'edit') return;
  const k = e.key, lk = k.length === 1 ? k.toLowerCase() : k, mod = e.ctrlKey || e.metaKey;
  const items = selected();
  const one = items.length === 1 ? items[0] : null;
  const trash = S.route.name === 'trash';
  const act = (fn) => { e.preventDefault(); fn(); };
  if (k === '?') return act(() => helpDialog());
  if (k === '/' && !mod) return act(() => sInput.focus());
  if (mod && lk === 'a' && S.nodes.length) return act(() => { S.sel = new Set(S.nodes.map((n) => n.id)); updateSel(); });
  if (mod && lk === 'c' && items.length && !trash) {
    if (window.getSelection()?.toString()) return;
    return act(() => { S.clip = items.map((n) => ({ ...n })); toast(t('clip_copied', { n: items.length })); });
  }
  if (mod && lk === 'v' && S.clip?.length && S.route.name === 'files') return act(() => copyInto(S.clip, targetFolder()));
  if (mod || e.altKey) return;
  if (k === 'Escape') { if (S.sel.size) act(() => { S.sel.clear(); updateSel(); }); return; }
  if (k === 'Delete' && items.length) return act(() => (trash ? purge(items) : canAll(items, 'editor') ? trashItems(items) : toast(t('error_forbidden'))));
  if (k === 'ArrowDown' || k === 'ArrowUp' || (S.mode === 'grid' && (k === 'ArrowRight' || k === 'ArrowLeft'))) {
    if (!S.nodes.length) return;
    return act(() => {
      const ids = S.nodes.map((n) => n.id);
      const i = S.last && S.sel.has(S.last) ? ids.indexOf(S.last) : -1;
      const d = k === 'ArrowDown' || k === 'ArrowRight' ? 1 : -1;
      const j = i < 0 ? (d > 0 ? 0 : ids.length - 1) : Math.max(0, Math.min(ids.length - 1, i + d));
      if (e.shiftKey && i >= 0) S.sel.add(ids[j]); else S.sel = new Set([ids[j]]);
      S.last = ids[j];
      updateSel();
      view.querySelector(`[data-id="${CSS.escape(ids[j])}"]`)?.focus();
    });
  }
  if (k === 'Enter' && one) return act(() => openItem(one));
  if (trash) return;
  if (e.shiftKey && lk === 'f') return act(newFolder);
  if (e.shiftKey && lk === 't') return act(newTextDoc);
  if (e.shiftKey && lk === 'z' && one && one.kind !== 'shortcut') return act(() => addShortcut(one));
  if (e.shiftKey) return;
  if (lk === 'u') return act(() => $('fileInput').click());
  if (lk === 'i') return act(() => $('folderInput').click());
  if (lk === 'd') return act(toggleDetails);
  if (lk === 's' && items.length) return act(async () => { const v = !items[0].is_starred; for (const n of items) await patch('nodes/' + n.id, { is_starred: v }).catch(() => {}); load(); });
  if ((lk === 'n' || k === 'F2') && one && can(one, 'editor')) return act(() => renameItem(one));
  if (lk === 'z' && items.length && canAll(items, 'editor')) return act(() => moveItems(items, 'move'));
});
view.addEventListener('click', (e) => {
  if (suppressClick) return;
  if ((e.target === view || e.target.classList.contains('grid') || e.target.classList.contains('fchips') || e.target.classList.contains('fgrid') || e.target.classList.contains('sec')) && S.sel.size) { S.sel.clear(); updateSel(); }
});

addEventListener('hashchange', go);
if (!location.hash) location.replace('#/files');
go();
