// Ortak yükleme kuyruğu (OwnMemories ve OwnFiles'ta aynı dosya; değiştirirsen ikisini birlikte güncelle).
// DOM bilmez: işleri (job) tutar, sırayla çalıştırır, dosya bazında duraklat/devam/iptal/yeniden dene sağlar ve
// her değişiklikte dinleyicilere haber verir. Asıl yükleme uygulamaya özgü run(job, ctl) ile yapılır.
//
// Durumlar: queued (sırada) · running · paused · detached (sunucuda yarım, dosya yeniden seçilmeli) ·
//           done · duplicate · skipped · failed · canceled
// Duraklatma, süren parça isteğini hemen keser (AbortController); sunucudaki yarım yükleme 48 saat kalır,
// devam edince job.serverId üzerinden alınan bayt sorulur ve kalan kısım gönderilir.

export const ACTIVE = ['queued', 'running', 'paused', 'detached'];
export const FINISHED = ['done', 'duplicate', 'skipped', 'failed', 'canceled'];

let seq = 0;

export class UploadQueue {
  /**
   * @param {object} o
   * @param {number} o.parallel  aynı anda yüklenen dosya sayısı
   * @param {(job, ctl) => Promise<{status: string, ref?: string, clientOnly?: boolean}>} o.run
   *        ctl = { signal, progress(sentBytes), sleep(ms) }; duraklatılınca signal iptal edilir.
   * @param {(job) => Promise<void>} [o.cancelRemote]  sunucudaki yarım yüklemeyi siler (job.serverId varsa)
   * @param {(job) => void} [o.report]  sunucunun görmediği sonucu geçmişe yazdırır
   * @param {(job) => void} [o.onFinished]  her biten iş için
   */
  constructor(o) {
    this.o = o;
    this.jobs = [];
    this.listeners = new Set();
    this.frame = 0;
    addEventListener('beforeunload', (e) => {
      if (this.jobs.some((j) => j.status === 'running' || j.status === 'queued')) { e.preventDefault(); e.returnValue = ''; }
    });
  }

  on(fn) { this.listeners.add(fn); return () => this.listeners.delete(fn); }

  /** Dinleyicilere kare başına en fazla bir kez haber verir (ilerleme olayları sık gelir). */
  emit() {
    if (this.frame) return;
    this.frame = requestAnimationFrame(() => { this.frame = 0; for (const fn of this.listeners) fn(this); });
  }

  /** items: [{file, ctx?, error?}] — error verilirse iş hiç başlamadan "failed" olur (ör. desteklenmeyen tür). */
  add(items) {
    const out = [];
    for (const it of items) {
      const job = this.make({ file: it.file, name: it.name || it.file.name, size: it.file.size, ctx: it.ctx || {}, onFinish: it.onFinish });
      this.jobs.push(job);
      if (it.error) this.finish(job, 'failed', { error: it.error });
      out.push(job);
    }
    this.pump();
    this.emit();
    return out;
  }

  /** Sunucudaki yarım yüklemeleri (sayfa yenilendi / sekme kapandı) "detached" olarak ekler; bilinenleri atlar. */
  addDetached(rows) {
    for (const r of rows) {
      if (this.jobs.some((j) => j.serverId === r.id)) continue;
      const job = this.make({ file: null, name: r.filename, size: r.size, ctx: r.ctx || {} });
      job.serverId = r.id;
      job.sent = r.received;
      job.status = 'detached';
      job.relPath = r.relative_path || '';
      job.createdAt = r.created_at ? Date.parse(r.created_at) : Date.now();
      this.jobs.push(job);
    }
    this.emit();
  }

  make(p) {
    return { id: ++seq, file: p.file, name: p.name, size: p.size, ctx: p.ctx, onFinish: p.onFinish, relPath: p.ctx?.relPath || '',
      status: 'queued', sent: 0, serverId: null, error: '', ref: null, createdAt: Date.now(), startedAt: 0, finishedAt: 0,
      speed: 0, lastT: 0, lastB: 0, ctl: null };
  }

  pump() {
    let running = this.jobs.filter((j) => j.status === 'running').length;
    for (const job of this.jobs) {
      if (running >= this.o.parallel) break;
      if (job.status !== 'queued') continue;
      running++;
      this.start(job);
    }
  }

  async start(job) {
    const ctl = new AbortController();
    job.ctl = ctl;
    job.status = 'running';
    job.error = '';
    job.startedAt ||= Date.now();
    job.lastT = performance.now();
    job.lastB = job.sent;
    this.emit();
    const api = {
      signal: ctl.signal,
      progress: (sent) => { this.progress(job, sent); },
      sleep: (ms) => new Promise((res, rej) => {
        const tm = setTimeout(res, ms);
        ctl.signal.addEventListener('abort', () => { clearTimeout(tm); rej(new DOMException('aborted', 'AbortError')); }, { once: true });
      }),
    };
    try {
      const r = await this.o.run(job, api);
      if (ctl.signal.aborted) throw new DOMException('aborted', 'AbortError');
      this.finish(job, r.status, r);
    } catch (e) {
      if (e?.name === 'AbortError' || ctl.signal.aborted) {
        // Duraklat ya da iptal: durumu çağıran belirledi.
        if (job.status === 'running') job.status = 'paused';
      } else {
        this.finish(job, 'failed', { error: e?.message || String(e) });
      }
    } finally {
      if (job.ctl === ctl) job.ctl = null;
      job.speed = 0;
      this.emit();
      this.pump();
    }
  }

  progress(job, sent) {
    const now = performance.now();
    const dt = (now - job.lastT) / 1000;
    if (dt >= 0.5) {
      const inst = Math.max(0, sent - job.lastB) / dt;
      job.speed = job.speed ? job.speed * 0.6 + inst * 0.4 : inst;
      job.lastT = now;
      job.lastB = sent;
    }
    job.sent = Math.min(sent, job.size);
    this.emit();
  }

  finish(job, status, r = {}) {
    job.status = FINISHED.includes(status) ? status : 'done';
    job.finishedAt = Date.now();
    job.error = r.error || '';
    job.ref = r.ref || null;
    if (job.status === 'done' || job.status === 'duplicate' || job.status === 'skipped') job.sent = job.size;
    // Sunucu bu sonucu görmediyse (başlamadan yinelenen, başlatılamayan yükleme) geçmişe istemci yazar.
    if (r.clientOnly || (job.status === 'failed' && !job.serverId)) this.o.report?.(job);
    try { job.onFinish?.(job, r); } catch { /* yok say */ }
    try { this.o.onFinished?.(job, r); } catch { /* yok say */ }
    job.file = job.status === 'failed' ? job.file : null; // bitenin dosyasını bırak (bellek); başarısız yeniden denenebilir
    this.emit();
  }

  pause(job) {
    if (job.status === 'queued') job.status = 'paused';
    else if (job.status === 'running') { job.status = 'paused'; job.ctl?.abort(); }
    this.emit();
  }

  resume(job) {
    if (job.status !== 'paused' && job.status !== 'failed') return;
    if (!job.file) { job.status = 'detached'; this.emit(); return; }
    job.status = 'queued';
    this.pump();
    this.emit();
  }

  retry(job) { this.resume(job); }

  async cancel(job) {
    const failed = job.status === 'failed';
    if (FINISHED.includes(job.status) && !(failed && job.serverId)) return;
    const wasRunning = job.status === 'running';
    job.status = 'canceled';
    job.finishedAt = Date.now();
    if (wasRunning) job.ctl?.abort();
    this.emit();
    if (job.serverId) {
      try { await this.o.cancelRemote?.(job); } catch { /* süresi dolmuş olabilir */ }
    } else if (!failed) this.o.report?.(job);
    job.file = null;
    this.emit();
  }

  /** Yarım kalan (detached) işe yeniden seçilen dosyayı bağlar. Boyut tutmazsa false. */
  attach(job, file) {
    if (job.status !== 'detached' || file.size !== job.size) return false;
    job.file = file;
    job.status = 'queued';
    this.pump();
    this.emit();
    return true;
  }

  /** Seçilen dosyaları ad + boyuta göre yarım işlere eşler; eşleşmeyenleri döner. */
  attachMany(files) {
    const left = [];
    for (const f of files) {
      const job = this.jobs.find((j) => j.status === 'detached' && j.name === f.name && j.size === f.size);
      if (job) this.attach(job, f); else left.push(f);
    }
    return left;
  }

  pauseAll() { for (const j of this.jobs) if (j.status === 'running' || j.status === 'queued') this.pause(j); }
  resumeAll() { for (const j of this.jobs) if (j.status === 'paused') { if (j.file) j.status = 'queued'; else j.status = 'detached'; } this.pump(); this.emit(); }
  retryFailed() { for (const j of this.jobs) if (j.status === 'failed' && j.file) j.status = 'queued'; this.pump(); this.emit(); }
  clearFinished() { this.jobs = this.jobs.filter((j) => !FINISHED.includes(j.status)); this.emit(); }

  /** Özet: sayılar, toplam/gönderilen bayt, hız (B/sn), kalan süre (sn). */
  stats() {
    const s = { running: 0, queued: 0, paused: 0, detached: 0, done: 0, duplicate: 0, skipped: 0, failed: 0, canceled: 0, total: 0, sent: 0, speed: 0, eta: null };
    for (const j of this.jobs) {
      s[j.status]++;
      if (j.status === 'running' || j.status === 'queued' || j.status === 'paused') { s.total += j.size; s.sent += j.sent; }
      if (j.status === 'running') s.speed += j.speed;
    }
    const pending = s.running + s.queued;
    if (pending && s.speed > 0) {
      let left = 0;
      for (const j of this.jobs) if (j.status === 'running' || j.status === 'queued') left += j.size - j.sent;
      s.eta = left / s.speed;
    }
    s.active = s.running + s.queued + s.paused;
    return s;
  }
}

/**
 * Bir parçayı XMLHttpRequest ile PUT eder (fetch yükleme ilerlemesi vermez; 50 MB parça içinde ilerleme görünsün).
 * Hata: makeError(status, code, message, extra); iptal: AbortError.
 */
export function xhrPut(url, blob, { csrf, signal, onProgress, makeError }) {
  return new Promise((resolve, reject) => {
    const x = new XMLHttpRequest();
    x.open('PUT', url);
    x.setRequestHeader('X-CSRF-Token', csrf);
    x.setRequestHeader('Accept', 'application/json');
    x.withCredentials = true;
    x.responseType = 'text';
    const abort = () => x.abort();
    signal?.addEventListener('abort', abort, { once: true });
    x.upload.onprogress = (e) => { if (e.lengthComputable) onProgress?.(e.loaded); };
    x.onload = () => {
      signal?.removeEventListener('abort', abort);
      let data = {};
      try { data = JSON.parse(x.responseText || '{}'); } catch { /* boş */ }
      if (x.status === 401) { location.href = '/login.php?next=' + encodeURIComponent(location.pathname + location.hash); }
      if (x.status >= 200 && x.status < 300) resolve(data);
      else reject(makeError(x.status, data.error?.code || 'error', data.error?.message || x.statusText, data.error || {}));
    };
    x.onerror = () => { signal?.removeEventListener('abort', abort); reject(makeError(0, 'network', 'network')); };
    x.onabort = () => reject(new DOMException('aborted', 'AbortError'));
    if (signal?.aborted) { reject(new DOMException('aborted', 'AbortError')); return; }
    x.send(blob);
  });
}
