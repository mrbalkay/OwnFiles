// OwnFiles — yükleme kuyruğu: 3 paralel dosya, 50 MB parçalar, kesintide kaldığı yerden devam, dosya bazında duraklat/devam.
// Kuyruk: upload-queue.js; sağ alt panel ve #/uploads sayfası: upload-ui.js (OwnMemories ile ortak).
import { el, t, fmtBytes, OF, errMsg, toast } from './util.js';
import { api, post, get, del, ApiError } from './api.js';
import { confirmBox } from './dialogs.js';
import { UploadQueue, xhrPut } from './upload-queue.js';
import { createUploadUI } from './upload-ui.js';

const HASH_MAX = 100 * 1024 * 1024; // bundan büyük dosyalarda özet sunucuda hesaplanır
let onDone = () => {};
let doneTimer = null;

export function setUploadDoneHandler(fn) { onDone = fn; }

const queue = new UploadQueue({
  parallel: 3,
  // Sunucu hata kodlarını (quota_exceeded vb.) kullanıcı diline çevir.
  run: (job, ctl) => upload(job, ctl).catch((e) => { throw e instanceof ApiError ? new Error(errMsg(e)) : e; }),
  cancelRemote: (job) => del(`uploads/${job.serverId}`),
  report: (job) => {
    post('uploads/history', { filename: job.name, size: job.size, status: job.status, error: job.error || null, upload_id: job.serverId,
      relative_path: job.relPath || null, parent_id: job.ctx.parentId && job.ctx.parentId !== 'root' ? job.ctx.parentId : null }).catch(() => { /* yok say */ });
  },
  onFinished: () => {
    // Kuyruk boşalınca listeyi bir kez tazele.
    clearTimeout(doneTimer);
    doneTimer = setTimeout(() => { const s = queue.stats(); if (!s.running && !s.queued) onDone(); }, 300);
  },
});

const ui = createUploadUI(queue, {
  h: el, t, bytes: fmtBytes, locale: OF.locale,
  toast: (m) => toast(m), confirm: (title, text, ok) => confirmBox(text, ok),
  pickFiles: () => document.getElementById('fileInput').click(),
  hrefFor: (it) => ((it.node_id || it.ref) ? '#/files/' + (it.node_id || it.ref) : null),
  api: {
    pending: async () => (await get('uploads')).uploads.map((r) => ({ ...r, ctx: { parentId: r.parent_id || 'root', relPath: r.relative_path || '', targetNodeId: r.target_node_id } })),
    history: (q) => get('uploads/history?' + new URLSearchParams(Object.entries(q).filter(([, v]) => v !== '' && v !== null && v !== undefined))),
    clearHistory: () => api('DELETE', 'uploads/history', {}),
  },
});

export const renderUploadsPage = (box) => ui.renderPage(box);

/** items: [{file, parentId, relPath, onConflict, targetNodeId?, onFinish?}] — targetNodeId: o dosyaya yeni sürüm (W12). */
export function enqueue(items) {
  queue.add(items.map((it) => ({
    file: it.file,
    ctx: { parentId: it.parentId || 'root', relPath: it.relPath || '', onConflict: it.onConflict || 'version', targetNodeId: it.targetNodeId || null },
    onFinish: it.onFinish ? (job, r) => { if (r?.complete) it.onFinish(r.complete); } : null,
  })));
}

async function sha256(file) {
  if (file.size > HASH_MAX || !crypto?.subtle) return null;
  const buf = await file.arrayBuffer();
  const h = await crypto.subtle.digest('SHA-256', buf);
  return [...new Uint8Array(h)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

const makeError = (status, code, message, extra) => new ApiError(status, code, message, extra);

async function upload(job, ctl) {
  const f = job.file;
  const c = job.ctx;
  const { signal } = ctl;
  let offset = 0;
  let chunk = c.chunk || OF.chunk;
  if (job.serverId) {
    // Duraklatılmış ya da yeniden seçilmiş yarım yükleme: sunucunun aldığı yerden sür.
    try {
      offset = (await get(`uploads/${job.serverId}`, { signal })).received;
    } catch (e) {
      if (!(e instanceof ApiError) || e.status !== 404) throw e;
      job.serverId = null; // süresi dolmuş: baştan başla
    }
  }
  if (!job.serverId) {
    if (c.sha === undefined) c.sha = await sha256(f).catch(() => null);
    const start = await post('uploads', { filename: f.name, size: f.size, parent_id: c.parentId || 'root', sha256: c.sha, relative_path: c.relPath || null, on_conflict: c.onConflict || 'version', target_node_id: c.targetNodeId || null,
      // Dosyanın cihazdaki tarihi (File.lastModified, ms): içinden tarih okunamayan dosyalarda "Tarih" bu olur (ARCHITECTURE §3.1).
      modified_at: f.lastModified > 0 ? new Date(f.lastModified).toISOString() : null }, { signal });
    if (start.id === null) return finished(start.complete);
    job.serverId = start.id;
    chunk = c.chunk = start.chunk_size || OF.chunk;
    offset = start.received || 0;
  }
  ctl.progress(offset);
  let retries = 0;
  while (offset < f.size || f.size === 0) {
    const end = Math.min(offset + chunk, f.size);
    const last = end >= f.size;
    try {
      const base = offset;
      const r = await xhrPut(`/api/v1/uploads/${job.serverId}?offset=${offset}${last ? '&complete=1' : ''}`, f.slice(offset, end), {
        csrf: OF.csrf, signal, makeError, onProgress: (n) => ctl.progress(base + n),
      });
      offset = r.received;
      retries = 0;
      ctl.progress(offset);
      if (r.complete) return finished(r.complete);
      if (f.size === 0) break;
    } catch (e) {
      if (e?.name === 'AbortError') throw e;
      if (e instanceof ApiError && e.code === 'offset_mismatch') { offset = e.extra.received; continue; }
      if (e instanceof ApiError && e.status !== 0 && e.status < 500) throw new Error(errMsg(e));
      if (++retries > 5) throw new Error(errMsg(e));
      await ctl.sleep(1500 * retries);
      offset = (await get(`uploads/${job.serverId}`, { signal }).catch((e2) => { if (e2?.name === 'AbortError') throw e2; return { received: offset }; })).received;
    }
  }
  return finished(await post(`uploads/${job.serverId}/complete`, {}, { signal }));
}

function finished(res) {
  return { status: res.status === 'unchanged' ? 'duplicate' : 'done', ref: res.node?.id || null, complete: res };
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
