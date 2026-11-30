// OwnFiles — API istemcisi (oturum çerezi + CSRF).
import { OF } from './util.js';

export class ApiError extends Error {
  constructor(status, code, message, extra = {}) { super(message); this.status = status; this.code = code; this.extra = extra; }
}

export async function api(method, path, body, opts = {}) {
  const headers = { 'X-CSRF-Token': OF.csrf, Accept: 'application/json', ...(opts.headers || {}) };
  let payload;
  if (body instanceof Blob || body instanceof ArrayBuffer) payload = body;
  else if (body !== undefined) { headers['Content-Type'] = 'application/json'; payload = JSON.stringify(body); }
  let res;
  try {
    res = await fetch('/api/v1/' + path.replace(/^\//, ''), { method, headers, body: payload, credentials: 'same-origin', signal: opts.signal });
  } catch (e) {
    if (e.name === 'AbortError') throw e;
    throw new ApiError(0, 'network', e.message);
  }
  if (res.status === 401 && !opts.noRedirect) {
    location.href = '/login.php?next=' + encodeURIComponent('/app/' + location.hash);
    throw new ApiError(401, 'unauthorized', '');
  }
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(res.status, data.error?.code || 'error', data.error?.message || res.statusText, data.error || {});
  return opts.withStatus ? { status: res.status, data } : data;
}

export const get = (p, o) => api('GET', p, undefined, o);
export const post = (p, b, o) => api('POST', p, b ?? {}, o);
export const patch = (p, b) => api('PATCH', p, b);
export const put = (p, b, o) => api('PUT', p, b, o);
export const del = (p) => api('DELETE', p, {});

export function qs(params) {
  const p = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) if (v !== undefined && v !== null && v !== '') p.set(k, v);
  const s = p.toString();
  return s ? '?' + s : '';
}

export const contentUrl = (id, inline = false) => `/api/v1/nodes/${id}/content${inline ? '?inline=1' : ''}`;

/** Tarayıcıya indirme başlatır (gizli bağlantı). */
export function download(url) {
  const a = document.createElement('a');
  a.href = url;
  a.rel = 'noopener';
  document.body.append(a);
  a.click();
  a.remove();
}
