// OwnFiles — ortak yardımcılar: çeviri, DOM, biçimlendirme, bildirim, simgeler.
export const OF = window.OF;

export function t(key, vars = {}) {
  let s = OF.t[key] ?? key;
  for (const [k, v] of Object.entries(vars)) s = s.replaceAll('{' + k + '}', String(v));
  return s;
}

/** el('div', {class: 'x', onclick: fn}, 'metin', childEl) — metinler her zaman textContent olarak eklenir. */
export function el(tag, attrs = {}, ...children) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v === undefined || v === null || v === false) continue;
    if (k.startsWith('on') && typeof v === 'function') n.addEventListener(k.slice(2), v);
    else if (k === 'class') n.className = v;
    else if (k === 'dataset') Object.assign(n.dataset, v);
    else if (k === 'html') n.innerHTML = v; // yalnız sabit SVG simgeleri için
    else n.setAttribute(k, v === true ? '' : v);
  }
  for (const c of children.flat()) if (c !== null && c !== undefined && c !== false) n.append(c instanceof Node ? c : document.createTextNode(String(c)));
  return n;
}

export function fmtBytes(b) {
  if (b === null || b === undefined) return '';
  const u = ['B', 'KB', 'MB', 'GB', 'TB'];
  let i = 0, n = b;
  while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
  return (i === 0 ? n : Number(n.toFixed(n < 10 ? 1 : 0))).toLocaleString(OF.locale) + ' ' + u[i];
}

export function fmtDate(iso) {
  if (!iso) return '';
  const d = new Date(iso), now = new Date();
  const diff = (now - d) / 1000;
  if (diff < 60) return t('just_now');
  const sameYear = d.getFullYear() === now.getFullYear();
  if (d.toDateString() === now.toDateString()) return d.toLocaleTimeString(OF.locale, { hour: '2-digit', minute: '2-digit' });
  return d.toLocaleDateString(OF.locale, sameYear ? { day: 'numeric', month: 'short' } : { day: 'numeric', month: 'short', year: 'numeric' });
}

let toastTimer = null;
/** Alt bildirim; action: {label, fn} ("Geri al"). */
export function toast(msg, action = null, ms = 10000) {
  const box = document.getElementById('toast');
  box.replaceChildren(el('span', {}, msg));
  if (action) box.append(el('button', { type: 'button', onclick: () => { box.hidden = true; action.fn(); } }, action.label));
  box.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { box.hidden = true; }, action ? ms : 4000);
}

export function errMsg(e) {
  const map = { forbidden: 'error_forbidden', not_found: 'error_not_found', user_not_found: 'error_user_not_found', not_text: 'error_not_text', name_exists: 'error_name_exists', invalid_name: 'error_invalid_name', quota_exceeded: 'error_quota', version_conflict: 'error_conflict', invalid_parent: 'error_invalid_parent', network: 'error_network', zip_too_large: 'error_zip_too_large' };
  const k = map[e?.code] || map[e?.message] || (e?.code === 'validation_failed' && e?.extra?.field === 'name' ? 'error_invalid_name' : null);
  return k ? t(k) : (e?.message || t('error'));
}

const P = (d) => `<svg viewBox="0 0 24 24" aria-hidden="true">${d}</svg>`;
export const ICONS = {
  folder: P('<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" fill="currentColor" stroke="none"/>'),
  file: P('<path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5"/>'),
  image: P('<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m21 17-5-5-9 8"/>'),
  video: P('<rect x="3" y="5" width="14" height="14" rx="2"/><path d="m17 10 4-2v8l-4-2"/>'),
  audio: P('<path d="M9 18V6l10-2v12"/><circle cx="6.5" cy="18" r="2.5"/><circle cx="16.5" cy="16" r="2.5"/>'),
  pdf: P('<path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5M9 15h6M9 18h4"/>'),
  doc: P('<path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5M10 12h6M10 15h6M10 18h4"/>'),
  sheet: P('<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M4 10h16M4 15h16M10 4v16"/>'),
  slide: P('<rect x="3" y="5" width="18" height="12" rx="2"/><path d="M12 17v3M8 21h8"/>'),
  archive: P('<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M12 4v2M12 8v2M12 12v2"/>'),
  text: P('<path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5M10 13h6M10 17h6"/>'),
  more: P('<circle cx="12" cy="5" r="1.4" fill="currentColor"/><circle cx="12" cy="12" r="1.4" fill="currentColor"/><circle cx="12" cy="19" r="1.4" fill="currentColor"/>'),
  star: P('<path d="m12 3 2.7 5.6 6.1.8-4.4 4.3 1 6.1L12 17l-5.4 2.8 1-6.1L3.2 9.4l6.1-.8z"/>'),
  starFill: P('<path d="m12 3 2.7 5.6 6.1.8-4.4 4.3 1 6.1L12 17l-5.4 2.8 1-6.1L3.2 9.4l6.1-.8z" fill="currentColor"/>'),
  recent: P('<circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3 2"/>'),
  link: P('<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>'),
  trash: P('<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>'),
  home: P('<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>'),
  download: P('<path d="M12 4v11m0 0-4.5-4.5M12 15l4.5-4.5M5 19h14"/>'),
  upload: P('<path d="M12 16V4m0 0-4.5 4.5M12 4l4.5 4.5M5 15v4h14v-4"/>'),
  share: P('<circle cx="18" cy="5" r="2.5"/><circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="19" r="2.5"/><path d="m8.2 10.8 7.6-4.5M8.2 13.2l7.6 4.5"/>'),
  rename: P('<path d="M4 20h4L19 9l-4-4L4 16z"/>'),
  move: P('<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M10 13h6m-2-2 2 2-2 2"/>'),
  copy: P('<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3"/>'),
  versions: P('<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/>'),
  restore: P('<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>'),
  close: P('<path d="M6 6l12 12M18 6 6 18"/>'),
  left: P('<path d="m15 6-6 6 6 6"/>'),
  right: P('<path d="m9 6 6 6-6 6"/>'),
  grid: P('<rect x="4" y="4" width="7" height="7" rx="1.5"/><rect x="13" y="4" width="7" height="7" rx="1.5"/><rect x="4" y="13" width="7" height="7" rx="1.5"/><rect x="13" y="13" width="7" height="7" rx="1.5"/>'),
  listIco: P('<path d="M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01"/>'),
  plus: P('<path d="M12 5v14M5 12h14"/>'),
  people: P('<circle cx="9" cy="8" r="3.2"/><path d="M3 19c0-3.3 2.7-5.5 6-5.5s6 2.2 6 5.5"/><circle cx="17" cy="9" r="2.4"/><path d="M16.5 13.6c2.6.2 4.5 2 4.5 4.9"/>'),
  info: P('<circle cx="12" cy="12" r="8.5"/><path d="M12 11v5M12 8h.01"/>'),
  shortcut: P('<path d="M7 3h7l5 5v13H7z"/><path d="M10 16v-2.5a2.5 2.5 0 0 1 2.5-2.5H15m-2-2 2 2-2 2"/>'),
  shortcutBadge: P('<circle cx="12" cy="12" r="10" fill="#fff" stroke="none"/><path d="M8 16v-3a3 3 0 0 1 3-3h5m-2.5-2.5L16 10l-2.5 2.5" stroke="#3a4256" stroke-width="2.2"/>'),
  comment: P('<path d="M4 5h16v11H9l-5 4z"/>'),
  storage: P('<ellipse cx="12" cy="6" rx="8" ry="3"/><path d="M4 6v12c0 1.7 3.6 3 8 3s8-1.3 8-3V6M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>'),
  homeIco: P('<path d="M4 11 12 4l8 7v9h-5v-6H9v6H4z"/>'),
  newText: P('<path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5M10 13h6M10 17h4"/>'),
  zoomIn: P('<circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4M8 11h6M11 8v6"/>'),
  zoomOut: P('<circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4M8 11h6"/>'),
  fullscreen: P('<path d="M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5"/>'),
  print: P('<path d="M7 9V4h10v5M7 17H4v-7h16v7h-3"/><rect x="7" y="14" width="10" height="6"/>'),
  palette: P('<path d="M12 3a9 9 0 1 0 0 18c1.2 0 1.8-.8 1.8-1.7 0-1.3-1.1-1.6-1.1-2.8 0-.9.7-1.5 1.6-1.5H17a4 4 0 0 0 4-4c0-4.4-4-8-9-8z"/><circle cx="7.5" cy="11" r="1.2" fill="currentColor"/><circle cx="10.5" cy="7.5" r="1.2" fill="currentColor"/><circle cx="15" cy="8" r="1.2" fill="currentColor"/>'),
  keyboard: P('<rect x="3" y="6" width="18" height="12" rx="2"/><path d="M7 10h.01M11 10h.01M15 10h.01M7 14h10"/>'),
  edit: P('<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13.5 6.5 4 4"/>'),
  duplicate: P('<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3M14 11v6M11 14h6"/>'),
  filter: P('<path d="M4 6h16M7 12h10M10 18h4"/>'),
  check: P('<path d="m5 12 5 5 9-10"/>'),
  blank: P(''),
  back: P('<path d="M19 12H5m6-6-6 6 6 6"/>'),
  leave: P('<path d="M15 4h4v16h-4M10 8l-4 4 4 4M6 12h10"/>'),
  apps: P('<g fill="currentColor" stroke="none"><circle cx="5" cy="5" r="2"/><circle cx="12" cy="5" r="2"/><circle cx="19" cy="5" r="2"/><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/><circle cx="5" cy="19" r="2"/><circle cx="12" cy="19" r="2"/><circle cx="19" cy="19" r="2"/></g>'),
  calendar: P('<rect x="3.5" y="5" width="17" height="15" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/>'),
  phone: P('<rect x="7" y="3" width="10" height="18" rx="2"/><path d="M11 18h2"/>'),
  newFolder: P('<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M12 10v6M9 13h6"/>'),
};

/** Dosya türü → simge adı ve rengi. */
export function kindOf(node) {
  if (node.kind === 'folder') return 'folder';
  if (node.kind === 'shortcut') return 'shortcut';
  const m = node.mime || '', ext = ((node.name || '').split('.').pop() || '').toLowerCase();
  if (m.startsWith('image/')) return 'image';
  if (m.startsWith('video/')) return 'video';
  if (m.startsWith('audio/')) return 'audio';
  if (m === 'application/pdf') return 'pdf';
  if (/^(docx?|odt|rtf)$/.test(ext)) return 'doc';
  if (/^(xlsx?|ods|csv)$/.test(ext)) return 'sheet';
  if (/^(pptx?|odp)$/.test(ext)) return 'slide';
  if (/^(zip|7z|rar|gz|tar|bz2|xz)$/.test(ext)) return 'archive';
  if (m.startsWith('text/') || /^(json|md|txt|log|xml|yml|yaml|ini|sh|py|php|js|css|sql)$/.test(ext)) return 'text';
  return 'file';
}

/** Simge rengi: klasör rengi (sabit listeden) ya da türün rengi. */
export function iconColor(node) {
  const k = kindOf(node);
  if (k === 'folder' && node.color && FOLDER_COLORS.includes(node.color)) return node.color;
  return `var(--i-${k})`;
}

/**
 * Dosya türü simgeleri (liste, kart, ayrıntılar): türün renginde dolu sayfa + beyaz işaret. Menülerdeki çizgi simgeler
 * (ICONS) ayrıdır. Renk, kutunun color özelliğinden (currentColor) gelir; klasör rengi de böyle uygulanır.
 */
const PAGE = '<path d="M6.2 2.5h8.1l5.2 5.2v12.6a1.7 1.7 0 0 1-1.7 1.7H6.2a1.7 1.7 0 0 1-1.7-1.7V4.2a1.7 1.7 0 0 1 1.7-1.7z" fill="currentColor" stroke="none"/>'
  + '<path d="M14.3 2.5v3.9a1.3 1.3 0 0 0 1.3 1.3h3.9" fill="#fff" fill-opacity=".42" stroke="none"/>';
const W = (d) => `<g fill="none" stroke="#fff" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">${d}</g>`;
const FT = {
  folder: '<path d="M2.5 6.6A1.8 1.8 0 0 1 4.3 4.8h4.6c.5 0 .9.2 1.2.5l1.5 1.6h8.1a1.8 1.8 0 0 1 1.8 1.8v9.5a1.8 1.8 0 0 1-1.8 1.8H4.3a1.8 1.8 0 0 1-1.8-1.8z" fill="currentColor" stroke="none"/>'
    + '<path d="M2.5 9.4h19v8.4a1.8 1.8 0 0 1-1.8 1.8H4.3a1.8 1.8 0 0 1-1.8-1.8z" fill="#fff" fill-opacity=".16" stroke="none"/>',
  doc: PAGE + W('<path d="M8 12.2h8M8 15h8M8 17.8h5"/>'),
  text: PAGE + W('<path d="M8 12.2h8M8 15h6M8 17.8h7"/>'),
  sheet: PAGE + W('<rect x="7.6" y="11" width="8.8" height="7.6" rx=".6"/><path d="M7.6 14.8h8.8M12 11v7.6"/>'),
  slide: PAGE + W('<rect x="7.4" y="11.2" width="9.2" height="6.2" rx=".8"/><path d="M10.5 19.2h3"/>'),
  pdf: PAGE + '<text x="12" y="17.9" fill="#fff" stroke="none" font-size="5.4" font-weight="700" text-anchor="middle" font-family="system-ui,-apple-system,Segoe UI,sans-serif">PDF</text>',
  image: PAGE + '<path d="m7.4 18.4 2.9-3.6 2 2.3 1.6-1.7 2.7 3z" fill="#fff" stroke="none"/><circle cx="14.6" cy="11.9" r="1.3" fill="#fff" stroke="none"/>',
  video: PAGE + '<path d="M10 11.6v6.2l5.2-3.1z" fill="#fff" stroke="none"/>',
  audio: PAGE + W('<path d="M11 17.4v-5.6l4.2-1v5.4"/><circle cx="9.9" cy="17.4" r="1.1"/><circle cx="14.1" cy="16.2" r="1.1"/>'),
  archive: PAGE + W('<path d="M11 3.5v1.2M13 5.6v1.2M11 7.7v1.2M13 9.8v1.2"/><rect x="10.3" y="12.6" width="3.4" height="4" rx=".7"/>'),
  file: PAGE,
  shortcut: PAGE + W('<path d="M9.4 18v-1.9a2.6 2.6 0 0 1 2.6-2.6h3m-1.6-1.7 1.7 1.7-1.7 1.7"/>'),
};
export const ftIcon = (k) => `<svg viewBox="0 0 24 24" aria-hidden="true">${FT[k] || FT.file}</svg>`;

export function iconEl(node, withThumb = true) {
  const k = kindOf(node);
  const box = el('span', { class: 'ficon ft-' + k + (k === 'shortcut' ? ' is-shortcut' : '') });
  if (withThumb && node.has_preview) {
    box.classList.add('has-thumb');
    box.append(el('img', { src: `/api/v1/nodes/${node.id}/thumb?v=${node.version}`, alt: '', loading: 'lazy' }));
  } else {
    box.innerHTML = ftIcon(k);
    box.style.color = iconColor(node);
  }
  if (k === 'shortcut') box.append(el('span', { class: 'sc-badge', html: ICONS.shortcutBadge }));
  return box;
}

/** Listelerde gösterilen tarih: dosyada dosyanın kendi tarihi (date), klasörde son değişiklik. */
export function nodeDate(n) { return n.kind === 'file' ? (n.date || n.updated_at) : n.updated_at; }

/** Tam tarih ve saat (yerel). */
export function fullDate(iso) { return iso ? new Date(iso).toLocaleString(OF.locale, { dateStyle: 'medium', timeStyle: 'short' }) : '—'; }

/** Liste sütunu için kısa, sabit biçimli tarih: bu yıl "8 Mar", önceki yıllar "8 Mar 2022"; bugün saat. */
export function listDate(iso) {
  if (!iso) return '—';
  const d = new Date(iso), now = new Date();
  if (d.toDateString() === now.toDateString()) return d.toLocaleTimeString(OF.locale, { hour: '2-digit', minute: '2-digit' });
  return d.toLocaleDateString(OF.locale, d.getFullYear() === now.getFullYear() ? { day: 'numeric', month: 'short' } : { day: 'numeric', month: 'short', year: 'numeric' });
}

/** Sunucunun kabul ettiği 12 klasör rengi (docs/ARCHITECTURE.md). */
export const FOLDER_COLORS = ['#ac725e', '#f83a22', '#ff7537', '#fad165', '#16a765', '#7bd148', '#42d692', '#9fe1e7', '#4986e7', '#9a9cff', '#cd74e6', '#c2c2c2'];

const RANK = { viewer: 1, commenter: 2, editor: 3, owner: 4 };
/** Düğümde en az şu rol var mı? (access yoksa sahip sayılır) */
export function can(node, role) { return (RANK[node?.access || 'owner'] || 0) >= RANK[role]; }
/** Birden çok düğümde en düşük rolle karşılaştırır. */
export function canAll(nodes, role) { return nodes.length > 0 && nodes.every((n) => can(n, role)); }

/** Metin belgesi olarak tarayıcıda düzenlenebilir mi (sunucu: .txt/.md ≤ 5 MB). */
export function isTextDoc(node) { return node.kind === 'file' && /\.(txt|md)$/i.test(node.name) && node.size <= 5 * 1024 * 1024; }

export function ownerLabel(node) { return !node.owner || node.access === 'owner' || node.owner.id === OF.user.id ? t('owner_me') : node.owner.name; }

export async function copyText(text) {
  try { await navigator.clipboard.writeText(text); return true; } catch { /* yedek yol */ }
  const ta = el('textarea', { style: 'position:fixed;opacity:0;left:-9999px' });
  ta.value = text;
  document.body.append(ta);
  ta.select();
  let ok = false;
  try { ok = document.execCommand('copy'); } catch { ok = false; }
  ta.remove();
  return ok;
}

export function store(key, val) {
  try { if (val === undefined) return localStorage.getItem('of.' + key); localStorage.setItem('of.' + key, val); } catch { return null; }
  return val;
}
