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
  return (i === 0 ? n : n.toFixed(n < 10 ? 1 : 0)).toLocaleString(OF.locale) + ' ' + u[i];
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
  const map = { name_exists: 'error_name_exists', invalid_name: 'error_invalid_name', quota_exceeded: 'error_quota', version_conflict: 'error_conflict', invalid_parent: 'error_invalid_parent', network: 'error_network', zip_too_large: 'error_zip_too_large' };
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
  newFolder: P('<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M12 10v6M9 13h6"/>'),
};

/** Dosya türü → simge adı ve rengi. */
export function kindOf(node) {
  if (node.kind === 'folder') return 'folder';
  const m = node.mime || '', ext = (node.name.split('.').pop() || '').toLowerCase();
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

export function iconEl(node, withThumb = true) {
  const k = kindOf(node);
  const box = el('span', { class: 'ficon' });
  if (withThumb && node.has_preview) {
    box.append(el('img', { src: `/api/v1/nodes/${node.id}/thumb?v=${node.version}`, alt: '', loading: 'lazy' }));
  } else {
    box.innerHTML = ICONS[k === 'file' ? 'file' : k] || ICONS.file;
    box.style.color = `var(--i-${k === 'file' ? 'text' : k})`;
  }
  return box;
}

export function store(key, val) {
  try { if (val === undefined) return localStorage.getItem('of.' + key); localStorage.setItem('of.' + key, val); } catch { return null; }
  return val;
}
