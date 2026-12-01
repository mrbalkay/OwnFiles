// OwnFiles — yükleme kuyruğu: 3 paralel dosya, 50 MB parçalar, kesintide kaldığı yerden devam.
import { el, t, fmtBytes, OF, errMsg } from './util.js';
import { api, post, get, ApiError } from './api.js';

const PARALLEL = 3;
const HASH_MAX = 100 * 1024 * 1024; // bundan büyük dosyalarda özet sunucuda hesaplanır
const queue = [];
let running = 0;
let onDone = () => {};
let doneCount = 0;
let failCount = 0;
let closeTimer = null;
const AUTO_CLOSE_MS = 5000;

export function setUploadDoneHandler(fn) { onDone = fn; }

/** items: [{file, parentId, relPath, onConflict, targetNodeId?, onFinish?}] — targetNodeId: o dosyaya yeni sürüm (W12). */
export function enqueue(items) {
  for (const it of items) {
    const row = el('li', {}, el('div', { class: 'u-name' }, el('span', {}, it.relPath ? it.relPath + '/' + it.file.name : it.file.name), el('span', { class: 'u-state' }, t('hashing'))),
      el('progress', { max: 100, value: 0 }));
    it.row = row;
    queue.push(it);
    panel().querySelector('ul').append(row);
  }
  pump();
}

function closePanel() {
  if (running > 0 || queue.length) return;
  const box = document.getElementById('uploads');
  box.hidden = true;
  box.replaceChildren();
  doneCount = 0;
  failCount = 0;
}

function panel() {
  clearTimeout(closeTimer);
  const box = document.getElementById('uploads');
  if (!box.firstChild) {
    box.append(el('header', {}, el('span', { class: 'u-title' }, t('uploads_title')),
      el('button', { type: 'button', class: 'icon-btn', 'aria-label': t('close'), onclick: closePanel }, '×')), el('ul'));
  }
  box.hidden = false;
  return box;
}

function setState(it, text, cls = '', pct = null) {
  const s = it.row.querySelector('.u-state');
  s.textContent = text;
  s.className = 'u-state ' + cls;
  if (pct !== null) it.row.querySelector('progress').value = pct;
}

function pump() {
  while (running < PARALLEL && queue.length) {
    const it = queue.shift();
    running++;
    upload(it).catch((e) => { failCount++; setState(it, t('upload_failed') + ': ' + errMsg(e), 'bad'); })
      .finally(() => {
        running--;
        if (running === 0 && !queue.length) {
          const title = document.querySelector('#uploads .u-title');
          if (title) title.textContent = t('uploads_done', { n: doneCount });
          onDone();
          // Hatasız bittiyse panel birkaç saniye sonra kendiliğinden kapanır; hata varsa kullanıcı görsün diye açık kalır.
          clearTimeout(closeTimer);
          if (failCount === 0) closeTimer = setTimeout(closePanel, AUTO_CLOSE_MS);
        }
        pump();
      });
  }
}

async function sha256(file) {
  if (file.size > HASH_MAX || !crypto?.subtle) return null;
  const buf = await file.arrayBuffer();
  const h = await crypto.subtle.digest('SHA-256', buf);
  return [...new Uint8Array(h)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

async function upload(it) {
  const f = it.file;
  const hash = await sha256(f).catch(() => null);
  setState(it, t('uploading'), '', 0);
  const start = await post('uploads', { filename: f.name, size: f.size, parent_id: it.parentId || 'root', sha256: hash, relative_path: it.relPath || null, on_conflict: it.onConflict || 'version', target_node_id: it.targetNodeId || null,
    // Dosyanın cihazdaki tarihi (File.lastModified, ms): içinden tarih okunamayan dosyalarda "Tarih" bu olur (ARCHITECTURE §3.1).
    modified_at: f.lastModified > 0 ? new Date(f.lastModified).toISOString() : null });
  if (start.id === null) return finished(it, start.complete);
  const chunk = start.chunk_size || OF.chunk;
  let offset = start.received || 0;
  let retries = 0;
  while (offset < f.size || f.size === 0) {
    const end = Math.min(offset + chunk, f.size);
    const last = end >= f.size;
    try {
      const r = await api('PUT', `uploads/${start.id}?offset=${offset}${last ? '&complete=1' : ''}`, f.slice(offset, end));
      offset = r.received;
      retries = 0;
      setState(it, t('uploading') + ' · ' + fmtBytes(offset) + ' / ' + fmtBytes(f.size), '', f.size ? Math.round(offset * 100 / f.size) : 100);
      if (r.complete) return finished(it, r.complete);
      if (f.size === 0) break;
    } catch (e) {
      if (e instanceof ApiError && e.code === 'offset_mismatch') { offset = e.extra.received; continue; }
      if (e instanceof ApiError && e.status !== 0 && e.status < 500) throw e;
      if (++retries > 5) throw e;
      await new Promise((r) => setTimeout(r, 1500 * retries));
      offset = (await get(`uploads/${start.id}`).catch(() => ({ received: offset }))).received;
    }
  }
  return finished(it, await post(`uploads/${start.id}/complete`));
}

function finished(it, res) {
  doneCount++;
  setState(it, res.status === 'unchanged' ? t('upload_done') + ' (=)' : t('upload_done'), 'ok', 100);
  try { it.onFinish?.(res); } catch { /* yok say */ }
}

/** Bırakılan öğeleri (klasörler dahil) dosya listesine çevirir: [{file, relPath}] */
export async function collectDropped(dt) {
  const out = [];
  const entries = [...dt.items].map((i) => i.webkitGetAsEntry?.()).filter(Boolean);
  if (!entries.length) return [...dt.files].map((file) => ({ file, relPath: '' }));
  async function walk(entry, path) {
    if (entry.isFile) {
      const file = await new Promise((res, rej) => entry.file(res, rej));
      out.push({ file, relPath: path });
    } else if (entry.isDirectory) {
      const reader = entry.createReader();
      const sub = path ? path + '/' + entry.name : entry.name;
      let batch;
      do {
        batch = await new Promise((res, rej) => reader.readEntries(res, rej));
        for (const e of batch) await walk(e, sub);
      } while (batch.length);
    }
  }
  for (const e of entries) await walk(e, '');
  return out;
}
