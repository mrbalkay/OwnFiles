// OwnFiles — dosya görüntüleyici (resim, video, ses, PDF, Office → PDF, metin). Ok tuşlarıyla önceki/sonraki.
// W10: resimde yakınlaştırma, tam ekran, yazdırma; W3: yan panelde yorumlar ve ayrıntılar.
import { el, t, ICONS, kindOf, fmtBytes, can, isTextDoc, store } from './util.js';
import { contentUrl, download, get, ApiError } from './api.js';
import { tabbedPanel } from './panel.js';

let state = null;

/** actions: {share(f), edit(f), onChange()} ; opts.side: 'comments' | 'details' ile yan panel açık başlar. */
export function openViewer(files, index, actions, opts = {}) {
  closeViewer();
  state = { files, index, actions, timer: null, zoom: 1, side: opts.side || null };
  const root = el('div', { class: 'viewer', role: 'dialog', 'aria-modal': 'true' });
  state.root = root;
  document.body.append(root);
  document.addEventListener('keydown', onKey, true);
  render();
}

export function closeViewer() {
  if (!state) return;
  clearTimeout(state.timer);
  if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
  state.root.remove();
  document.removeEventListener('keydown', onKey, true);
  state = null;
}

function onKey(e) {
  if (!state) return;
  if (e.target.closest?.('textarea, input, select')) { if (e.key === 'Escape') e.target.blur(); return; }
  if (document.querySelector('.modal-back')) return;
  if (e.key === 'Escape') { e.stopPropagation(); closeViewer(); }
  else if (e.key === 'ArrowRight') step(1);
  else if (e.key === 'ArrowLeft') step(-1);
  else if (e.key === '+' || e.key === '=') zoom(1.25);
  else if (e.key === '-') zoom(0.8);
  else if (e.key === '0') zoom(0);
}

function step(d) {
  const n = state.index + d;
  if (n < 0 || n >= state.files.length) return;
  state.index = n;
  state.zoom = 1;
  render();
}

const btn = (icon, label, fn, cls = '') => el('button', { type: 'button', class: 'icon-btn ' + cls, 'aria-label': label, title: label, html: ICONS[icon], onclick: fn });

function toggleSide(which) {
  state.side = state.side === which ? null : which;
  renderSide();
}

function renderSide() {
  const f = state.files[state.index];
  const side = state.root.querySelector('.viewer-side');
  state.root.querySelectorAll('[data-side]').forEach((b) => b.classList.toggle('on', b.dataset.side === state.side));
  if (!state.side) { side.hidden = true; side.replaceChildren(); return; }
  side.hidden = false;
  const box = el('div', { class: 'side-in' });
  side.replaceChildren(el('div', { class: 'side-top' }, btn('close', t('close'), () => { state.side = null; renderSide(); })), box);
  tabbedPanel(box, f, ['comments', 'details'], { active: state.side, onChange: () => state.actions.onChange?.(), onShare: (n) => state.actions.share(n) });
}

function zoom(factor) {
  const img = state?.root.querySelector('.viewer-body img.zoomable');
  if (!img) return;
  state.zoom = factor === 0 ? 1 : Math.min(8, Math.max(0.25, state.zoom * factor));
  applyZoom(img);
}

function applyZoom(img) {
  const slot = img.parentElement;
  if (!img.naturalWidth || !slot) return;
  const fit = Math.min(slot.clientWidth / img.naturalWidth, slot.clientHeight / img.naturalHeight, 1);
  img.style.width = Math.round(img.naturalWidth * fit * state.zoom) + 'px';
  img.style.height = 'auto';
  const label = state.root.querySelector('.zoom-level');
  if (label) label.textContent = Math.round(state.zoom * 100) + '%';
}

function printFile(f) {
  const k = kindOf(f);
  if (k === 'image' || k === 'text') { printLocal(f, k); return; }
  const src = (k === 'doc' || k === 'sheet' || k === 'slide') ? `/api/v1/nodes/${f.id}/pdf` : contentUrl(f.id, true);
  const fr = el('iframe', { class: 'print-frame', title: 'print', src, style: 'position:fixed;width:0;height:0;border:0;right:0;bottom:0' });
  fr.addEventListener('load', () => { try { fr.contentWindow.focus(); fr.contentWindow.print(); } catch { window.open(src, '_blank', 'noopener'); } window.focus(); setTimeout(() => fr.remove(), 60000); });
  document.body.append(fr);
}

/**
 * Resim ve metin: korumalı (sandbox) içerik yanıtı üst sayfadan yazdırılamaz; bu yüzden aynı kökenli boş bir
 * çerçeveye <img> ya da (textContent ile) <pre> konup o yazdırılır. Kullanıcı metni HTML olarak işlenmez.
 */
async function printLocal(f, k) {
  const fr = el('iframe', { class: 'print-frame', title: 'print', srcdoc: '<!doctype html><meta charset="utf-8"><title></title>', style: 'position:fixed;width:0;height:0;border:0;right:0;bottom:0' });
  const ready = new Promise((res) => fr.addEventListener('load', res, { once: true }));
  document.body.append(fr);
  await ready;
  const doc = fr.contentDocument;
  const style = doc.createElement('style');
  style.textContent = 'body{margin:0}img{max-width:100%;max-height:100vh;display:block;margin:auto}pre{white-space:pre-wrap;word-break:break-word;font:11pt/1.4 ui-monospace,monospace;margin:0}';
  doc.head.append(style);
  doc.title = f.name;
  // print() yazdırma penceresi kapanana dek bekler; ardından odak (Esc, ok tuşları için) üst sayfaya döner.
  const go = () => { try { fr.contentWindow.focus(); fr.contentWindow.print(); } catch {} window.focus(); setTimeout(() => fr.remove(), 60000); };
  if (k === 'image') {
    const shown = state?.root.querySelector('.viewer-body img.zoomable');
    const img = doc.createElement('img');
    img.alt = f.name;
    img.addEventListener('load', go);
    img.addEventListener('error', () => fr.remove());
    img.src = shown ? shown.src : contentUrl(f.id, true);
    doc.body.append(img);
  } else {
    const pre = doc.createElement('pre');
    const shown = state?.root.querySelector('.viewer-slot pre');
    if (shown) pre.textContent = shown.textContent;
    else {
      try {
        const r = await fetch(contentUrl(f.id, true), { headers: { Range: 'bytes=0-1048575' }, credentials: 'same-origin' });
        pre.textContent = await r.text();
      } catch { fr.remove(); return; }
    }
    doc.body.append(pre);
    go();
  }
}

function fullscreen() {
  if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
  else state.root.requestFullscreen?.().catch(() => {});
}

function render() {
  clearTimeout(state.timer);
  const f = state.files[state.index];
  const k = kindOf(f);
  const body = el('div', { class: 'viewer-body' });
  const printable = ['pdf', 'image', 'text', 'doc', 'sheet', 'slide'].includes(k);
  const bar = el('div', { class: 'viewer-bar' },
    btn('close', t('close'), closeViewer),
    el('div', { class: 'title' }, el('span', { class: 'v-name' }, f.name), el('span', { class: 'v-size' }, fmtBytes(f.size))),
    k === 'video' ? el('span', { class: 'vq-slot' }) : null,
    k === 'image' ? el('span', { class: 'zoom-ctl' }, btn('zoomOut', t('zoom_out'), () => zoom(0.8)), el('button', { type: 'button', class: 'zoom-level', title: t('zoom_reset'), onclick: () => zoom(0) }, '100%'), btn('zoomIn', t('zoom_in'), () => zoom(1.25))) : null,
    isTextDoc(f) && can(f, 'editor') && state.actions.edit ? btn('edit', t('edit_text'), () => { const a = state.actions; closeViewer(); a.edit(f); }, 'v-edit') : null,
    btn('fullscreen', t('fullscreen'), fullscreen, 'v-full'),
    printable ? btn('print', t('print'), () => printFile(f), 'v-print') : null,
    can(f, 'editor') ? btn('share', t('share'), () => state.actions.share(f), 'v-share') : null,
    btn('comment', t('tab_comments'), () => toggleSide('comments'), 'v-comments'),
    btn('info', t('tab_details'), () => toggleSide('details'), 'v-info'),
    btn('download', t('download'), () => download(contentUrl(f.id))));
  bar.querySelector('.v-comments').dataset.side = 'comments';
  bar.querySelector('.v-info').dataset.side = 'details';
  if (state.files.length > 1) {
    if (state.index > 0) body.append(btn('left', '←', () => step(-1), 'viewer-nav prev'));
    if (state.index < state.files.length - 1) body.append(btn('right', '→', () => step(1), 'viewer-nav next'));
  }
  const slot = el('div', { class: 'viewer-slot' });
  body.prepend(slot);
  const main = el('div', { class: 'viewer-main' }, body, el('aside', { class: 'viewer-side', hidden: true }));
  state.root.replaceChildren(bar, main);
  fill(slot, f);
  renderSide();
}

const msg = (text, withDownload = null) => el('div', { class: 'msg' }, el('p', {}, text),
  withDownload ? el('button', { type: 'button', class: 'btn btn-primary', onclick: () => download(contentUrl(withDownload.id)) }, t('download')) : null);

async function fill(slot, f) {
  const k = kindOf(f);
  const heic = /image\/hei[cf]/.test(f.mime || '');
  if (k === 'image' && f.mime !== 'image/svg+xml' && !(heic && f.has_preview === false)) {
    const img = el('img', { class: 'zoomable', src: heic ? `/api/v1/nodes/${f.id}/thumb?v=${f.version}` : contentUrl(f.id, true), alt: f.name });
    img.addEventListener('load', () => applyZoom(img));
    img.addEventListener('dblclick', () => zoom(state.zoom > 1 ? 0 : 2));
    slot.addEventListener('wheel', (e) => { if (e.ctrlKey || e.metaKey) { e.preventDefault(); zoom(e.deltaY < 0 ? 1.1 : 0.9); } }, { passive: false });
    slot.classList.add('zoom-slot');
    slot.append(img);
  } else if (k === 'video') {
    videoFill(slot, f);
  } else if (k === 'audio') {
    slot.append(el('audio', { src: contentUrl(f.id, true), controls: true, autoplay: true }));
  } else if (k === 'pdf') {
    slot.append(el('iframe', { src: contentUrl(f.id, true), title: f.name }));
  } else if (k === 'doc' || k === 'sheet' || k === 'slide') {
    officePdf(slot, f);
  } else if (k === 'text') {
    try {
      const r = await fetch(contentUrl(f.id, true), { headers: { Range: 'bytes=0-1048575' }, credentials: 'same-origin' });
      const text = await r.text();
      slot.append(el('pre', {}, text));
      if (f.size > 1048576) slot.prepend(el('p', { class: 'msg' }, t('text_truncated')));
    } catch { slot.append(msg(t('no_preview'), f)); }
  } else {
    slot.append(msg(t('no_preview'), f));
  }
}

/**
 * Video (ARCHITECTURE §4.3): nodes/{id}/video?quality=auto|original. "Önizleme" (auto) hızlı açılan 720p akış kopyasını,
 * yoksa web/+faststart kopyasını ya da oynatılabilir orijinali verir; "Orijinal" asıl dosyayı (+faststart kopyası).
 * 202 = hazırlanıyor (5 sn'de bir yeniden sorulur), 409 = oynatılamaz. Seçim tarayıcıda hatırlanır; kalite değişince
 * oynatma kaldığı saniyeden sürer. Kapak resmi küçük resimdir.
 */
async function videoFill(slot, f, quality = null, resumeAt = 0) {
  if (state?.files[state.index] !== f) return;
  if (!state.vinfo || state.vinfo.id !== f.id) {
    const info = await get(`nodes/${f.id}/video/info`).catch(() => null);
    if (state?.files[state.index] !== f) return;
    state.vinfo = { id: f.id, ...(info || {}) };
  }
  const info = state.vinfo;
  const hasProxy = info.auto === 'proxy';
  const q = quality || (hasProxy && store('vq') === 'original' ? 'original' : 'auto');
  state.vq = q;
  renderVq(slot, f);
  const url = `/api/v1/nodes/${f.id}/video?quality=${q}&v=${f.version ?? ''}`;
  const r = await fetch(url, { method: 'HEAD', credentials: 'same-origin' }).catch(() => null);
  if (state?.files[state.index] !== f || state.vq !== q) return;
  if (r && r.status === 202) {
    slot.replaceChildren(msg(t(q === 'original' ? 'video_preparing_original' : 'video_preparing')));
    state.timer = setTimeout(() => videoFill(slot, f, q, resumeAt), 5000);
    return;
  }
  if (!r || r.status !== 200) { slot.replaceChildren(msg(t('video_unplayable'), f)); return; }
  const v = el('video', { src: url, controls: true, autoplay: true, playsinline: true, preload: 'metadata',
    poster: f.has_preview ? `/api/v1/nodes/${f.id}/thumb?v=${f.version}` : null, dataset: { variant: r.headers.get('X-Video-Variant') || '' } });
  if (resumeAt > 0) v.addEventListener('loadedmetadata', () => { try { v.currentTime = resumeAt; } catch { /* yok say */ } }, { once: true });
  v.addEventListener('error', () => slot.replaceChildren(msg(t('video_unplayable'), f)));
  slot.replaceChildren(v);
}

/** Üst çubukta "Önizleme / Orijinal" seçici — yalnız hızlı kopya varken; hazırlanıyorsa kısa bir not. */
function renderVq(slot, f) {
  const box = state.root.querySelector('.vq-slot');
  if (!box) return;
  const info = state.vinfo || {};
  if (info.auto !== 'proxy') {
    box.replaceChildren(info.proxy === 'pending' ? el('span', { class: 'vq-note', title: t('video_proxy_pending') }, t('preview_pending')) : '');
    return;
  }
  const opt = (q, hint) => el('button', { type: 'button', class: 'vq-opt' + (state.vq === q ? ' on' : ''), 'aria-pressed': state.vq === q ? 'true' : 'false', title: t(hint),
    onclick: () => {
      if (state.vq === q) return;
      store('vq', q);
      const cur = slot.querySelector('video');
      const at = cur ? cur.currentTime : 0;
      cur?.pause();
      clearTimeout(state.timer);
      videoFill(slot, f, q, at);
    } }, t('vq_' + q));
  box.replaceChildren(el('span', { class: 'vq', role: 'group', 'aria-label': t('vq_label') }, opt('auto', 'vq_auto_hint'), opt('original', 'vq_original_hint')));
}

async function officePdf(slot, f, tries = 0) {
  const cur = state?.files[state.index];
  if (cur !== f) return;
  const r = await fetch(`/api/v1/nodes/${f.id}/pdf`, { method: 'HEAD', credentials: 'same-origin' }).catch(() => null);
  if (r && r.status === 200) {
    slot.replaceChildren(el('iframe', { src: `/api/v1/nodes/${f.id}/pdf`, title: f.name }));
  } else if (r && r.status === 202 && tries < 60) {
    slot.replaceChildren(msg(t('preview_pending')));
    state.timer = setTimeout(() => officePdf(slot, f, tries + 1), 2000);
  } else {
    slot.replaceChildren(msg(t('no_preview'), f));
  }
}

export { ApiError };
