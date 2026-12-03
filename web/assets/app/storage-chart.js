// OwnFiles — depolama grafiği: kullanılan/kalan alanı ince halkalı bir donut ve kırılım listesiyle gösterir.
// Kapasite: kota varsa kota; kota yoksa ve yöneticiyse sunucu diski (yalnız yöneticiye gelen `disk`); yoksa kapasite yok
// (halka yalnız kullanımın kırılımını gösterir, "kalan" yazılmaz).
import { t, el, fmtBytes } from './util.js';

const SVG = 'http://www.w3.org/2000/svg';
const svg = (tag, attrs = {}) => {
  const n = document.createElementNS(SVG, tag);
  for (const [k, v] of Object.entries(attrs)) n.setAttribute(k, String(v));
  return n;
};

/** Kullanım cevabından grafik modeli. Saf fonksiyon (test edilebilir). */
export function storageModel(u) {
  const used = Math.max(0, u.used_bytes || 0);
  const trash = Math.max(0, u.trash_bytes || 0);
  const ver = Math.max(0, u.versions_bytes || 0);
  const segs = [
    { key: 'files', cls: 's-files', label: t('st_files'), bytes: Math.max(0, used - trash - ver) },
    { key: 'ver', cls: 's-ver', label: t('st_versions'), bytes: ver },
    { key: 'trash', cls: 's-trash', label: t('trash'), bytes: trash },
  ];
  const disk = u.disk && u.disk.total_bytes > 0 ? u.disk : null;
  let cap = 0, free = null, mode = 'none';
  if (u.quota_bytes) {
    mode = 'quota'; cap = u.quota_bytes; free = Math.max(0, cap - used);
  } else if (disk) {
    mode = 'disk'; cap = disk.total_bytes; free = Math.max(0, disk.free_bytes);
    const other = Math.max(0, cap - free - used);
    if (other > 0) segs.push({ key: 'other', cls: 's-other', label: t('st_other'), bytes: other });
  }
  const filled = segs.reduce((a, s) => a + s.bytes, 0);
  const base = cap || filled;
  const pct = cap ? Math.min(100, (cap - free) * 100 / cap) : null;
  return { mode, cap, free, used, segs, base, pct, disk, warn: pct !== null && pct >= 90 };
}

/** İnce halkalı donut. size: piksel; thick: halka kalınlığı. Bölümler arasında 2 px boşluk. */
export function donut(m, { size = 152, thick = 14, center = true } = {}) {
  const r = (size - thick) / 2, c = 2 * Math.PI * r, gap = m.segs.filter((s) => s.bytes > 0).length > 1 ? 2 : 0;
  const root = svg('svg', { viewBox: `0 0 ${size} ${size}`, width: size, height: size, class: 'donut', role: 'img' });
  root.style.width = root.style.height = size + 'px'; // genel `svg {20px}` kuralını ezer
  root.append(svg('circle', { cx: size / 2, cy: size / 2, r, class: 'd-track', 'stroke-width': thick, fill: 'none' }));
  const g = svg('g', { transform: `rotate(-90 ${size / 2} ${size / 2})` });
  let off = 0;
  for (const s of m.segs) {
    if (!s.bytes || !m.base) continue;
    const len = Math.max(0, (s.bytes / m.base) * c - gap);
    // Görünmeyecek kadar küçük bölümler en az 1.5 px çizilir ki hover hedefi kalsın.
    const draw = Math.max(len, 1.5);
    const arc = svg('circle', {
      cx: size / 2, cy: size / 2, r, fill: 'none', 'stroke-width': thick, class: 'd-seg ' + s.cls,
      'stroke-dasharray': `${draw} ${c - draw}`, 'stroke-dashoffset': -off, 'data-key': s.key,
    });
    const tip = svg('title'); tip.textContent = `${s.label}: ${fmtBytes(s.bytes)}`; arc.append(tip);
    g.append(arc);
    off += (s.bytes / m.base) * c;
  }
  root.append(g);
  root.setAttribute('aria-label', m.cap ? t('st_aria', { used: fmtBytes(m.cap - m.free), cap: fmtBytes(m.cap) }) : fmtBytes(m.used));
  if (!center) return root;
  const wrap = el('div', { class: 'donut-wrap' + (m.warn ? ' warn' : '') }, root);
  const big = el('b', {}, m.pct !== null ? '%' + Math.round(m.pct) : fmtBytes(m.used));
  const small = el('span', {}, m.pct !== null ? t('st_full') : t('st_used'));
  wrap.append(el('div', { class: 'donut-c', 'aria-hidden': 'true' }, big, small));
  wrap._center = { big, small, def: [big.textContent, small.textContent] };
  return wrap;
}

/** Depolama kartı: donut + başlık rakamları + kırılım listesi (+ yöneticiye disk satırı). extra: listeye eklenecek düğüm. */
export function storageCard(u, extra = null) {
  const m = storageModel(u);
  const ring = donut(m);
  const focus = (key) => {
    ring.querySelectorAll('.d-seg').forEach((a) => a.classList.toggle('dim', key !== null && a.dataset.key !== key));
    list.querySelectorAll('li[data-key]').forEach((li) => li.classList.toggle('on', li.dataset.key === key));
    const c = ring._center, s = m.segs.find((x) => x.key === key);
    if (s) { c.big.textContent = fmtBytes(s.bytes); c.small.textContent = s.label; } else { [c.big.textContent, c.small.textContent] = c.def; }
  };
  ring.querySelectorAll('.d-seg').forEach((a) => {
    a.addEventListener('pointerenter', () => focus(a.dataset.key));
    a.addEventListener('pointerleave', () => focus(null));
  });
  const row = (s) => el('li', { dataset: { key: s.key }, tabindex: 0, onpointerenter: () => focus(s.key), onpointerleave: () => focus(null), onfocus: () => focus(s.key), onblur: () => focus(null) },
    el('i', { class: s.cls }), el('span', {}, s.label), el('b', {}, fmtBytes(s.bytes)));
  const list = el('ul', { class: 'st-legend' }, m.segs.map(row));
  if (m.free !== null) list.append(el('li', { class: 'free' }, el('i', { class: 's-free' }), el('span', {}, t('st_free')), el('b', {}, fmtBytes(m.free))));
  if (extra) list.append(extra);
  const head = el('div', { class: 'st-big' }, el('b', {}, fmtBytes(m.used)),
    el('span', {}, m.mode === 'quota' ? ' / ' + fmtBytes(m.cap) : ' ' + t('st_used')));
  const sub = m.mode === 'disk' ? el('div', { class: 'st-sub' }, t('st_disk_basis', { total: fmtBytes(m.cap) }))
    : m.mode === 'none' ? el('div', { class: 'st-sub' }, t('st_no_quota')) : null;
  const diskLine = m.mode === 'quota' && m.disk ? diskBar(m.disk) : null;
  return el('section', { class: 'storage-card' + (m.warn ? ' warn' : '') }, ring,
    el('div', { class: 'st-info' }, head, sub, list, diskLine));
}

/** Kotası olan yöneticiye ayrıca sunucu diskinin doluluk çizgisi. */
function diskBar(d) {
  const pct = Math.min(100, (d.total_bytes - d.free_bytes) * 100 / d.total_bytes);
  const bar = el('div', { class: 'st-disk-bar' + (pct >= 90 ? ' warn' : '') }, el('i'));
  bar.firstChild.style.width = pct + '%';
  return el('div', { class: 'st-disk' }, el('span', {}, t('st_server_disk', { free: fmtBytes(d.free_bytes), total: fmtBytes(d.total_bytes) })), bar);
}

/** Kenar çubuğu için mini halka (kapasite yoksa null). */
export function miniRing(u) {
  const m = storageModel(u);
  if (!m.cap) return null;
  const n = donut(m, { size: 28, thick: 4, center: false });
  n.classList.add('mini');
  if (m.warn) n.classList.add('warn');
  return n;
}
