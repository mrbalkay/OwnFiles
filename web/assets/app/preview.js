// OwnFiles — dosya görüntüleyici (resim, video, ses, PDF, Office → PDF, metin). Ok tuşlarıyla önceki/sonraki.
import { el, t, ICONS, kindOf, fmtBytes } from './util.js';
import { contentUrl, download, ApiError } from './api.js';

let state = null;

export function openViewer(files, index, actions) {
  closeViewer();
  state = { files, index, actions, timer: null };
  const root = el('div', { class: 'viewer', role: 'dialog', 'aria-modal': 'true' });
  state.root = root;
  document.body.append(root);
  document.addEventListener('keydown', onKey, true);
  render();
}

export function closeViewer() {
  if (!state) return;
  clearTimeout(state.timer);
  state.root.remove();
  document.removeEventListener('keydown', onKey, true);
  state = null;
}

function onKey(e) {
  if (!state) return;
  if (e.key === 'Escape') { e.stopPropagation(); closeViewer(); }
  else if (e.key === 'ArrowRight') step(1);
  else if (e.key === 'ArrowLeft') step(-1);
}

function step(d) {
  const n = state.index + d;
  if (n < 0 || n >= state.files.length) return;
  state.index = n;
  render();
}

const btn = (icon, label, fn, cls = '') => el('button', { type: 'button', class: 'icon-btn ' + cls, 'aria-label': label, title: label, html: ICONS[icon], onclick: fn });

function render() {
  clearTimeout(state.timer);
  const f = state.files[state.index];
  const body = el('div', { class: 'viewer-body' });
  const bar = el('div', { class: 'viewer-bar' },
    btn('close', t('close'), closeViewer),
    el('div', { class: 'title' }, f.name, el('span', { style: 'font-weight:400;opacity:.7' }, '  ' + fmtBytes(f.size))),
    btn('share', t('share'), () => state.actions.share(f)),
    btn('download', t('download'), () => download(contentUrl(f.id))));
  if (state.files.length > 1) {
    if (state.index > 0) body.append(btn('left', '←', () => step(-1), 'viewer-nav prev'));
    if (state.index < state.files.length - 1) body.append(btn('right', '→', () => step(1), 'viewer-nav next'));
  }
  const slot = el('div', { style: 'width:100%;height:100%;display:flex;align-items:center;justify-content:center;min-height:0' });
  body.prepend(slot);
  state.root.replaceChildren(bar, body);
  fill(slot, f);
}

const msg = (text, withDownload = null) => el('div', { class: 'msg' }, el('p', {}, text),
  withDownload ? el('button', { type: 'button', class: 'btn btn-primary', onclick: () => download(contentUrl(withDownload.id)) }, t('download')) : null);

async function fill(slot, f) {
  const k = kindOf(f);
  const heic = /image\/hei[cf]/.test(f.mime);
  if (k === 'image' && f.mime !== 'image/svg+xml' && !(heic && f.has_preview === false)) {
    slot.append(el('img', { src: heic ? `/api/v1/nodes/${f.id}/thumb?v=${f.version}` : contentUrl(f.id, true), alt: f.name }));
  } else if (k === 'video') {
    slot.append(el('video', { src: contentUrl(f.id, true), controls: true, autoplay: true, playsinline: true }));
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
