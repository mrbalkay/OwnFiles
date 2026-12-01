// OwnFiles — kardeş uygulamalar (OwnMemories, OwnCalendar) ile bağlantı ve QR ile mobil uygulama eşleştirme.
// Sözleşme: docs/INTEGRATION.md. Adresler yöneticinin "Uygulamalar" ayarından gelir (OF.apps).
import { OF, t, el, ICONS, errMsg } from './util.js';
import { post } from './api.js';
import { modal } from './dialogs.js';
import { qrSvg } from './qr.js';

const APP_ICON = { ownfiles: 'home', ownmemories: 'image', owncalendar: 'calendar' };

/** Uygulamanın web adresi (sonda / yok). */
export function appUrl(id) { return (OF.apps || []).find((a) => a.id === id)?.url || ''; }

/** ISO an → kullanıcının saat dilimindeki gün (YYYY-MM-DD). */
export function localDay(iso) {
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  try {
    return new Intl.DateTimeFormat('en-CA', { timeZone: OF.user.timezone || undefined, year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
  } catch {
    return new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
  }
}

/** Kardeş uygulamada bir günün bağlantısı: OwnMemories / OwnCalendar → /app/#/day/YYYY-MM-DD. */
export function dayLink(app, day) {
  const base = appUrl(app);
  return base && /^\d{4}-\d{2}-\d{2}$/.test(day) ? `${base}/app/#/day/${day}` : '';
}

/** Dosya ayrıntılarındaki bağlantılar: "Takvimde aç" ve "O günün fotoğrafları" (dosyanın kendi tarihi; yoksa değiştirildiği gün). */
export function fileAppLinks(node) {
  if (!node || node.kind !== 'file') return null;
  const day = localDay(node.date || node.updated_at);
  const items = [['owncalendar', 'calendar', 'app_open_calendar'], ['ownmemories', 'image', 'app_day_photos']]
    .map(([app, icon, key]) => {
      const href = dayLink(app, day);
      return href ? el('a', { class: 'btn app-link', href, target: '_blank', rel: 'noopener', html: ICONS[icon] }, t(key)) : null;
    }).filter(Boolean);
  return items.length ? el('div', { class: 'app-links' }, ...items) : null;
}

/** Üst çubuktaki "Uygulamalar" menüsü: üç uygulama, geçerli olan işaretli; diğerleri yeni sekmede. */
export function appsMenu(anchor) {
  const open = document.querySelector('.apps-menu');
  if (open) { open.remove(); return; }
  const m = el('div', { class: 'menu apps-menu', role: 'menu', 'aria-label': t('apps') },
    el('div', { class: 'apps-title' }, t('apps')),
    ...(OF.apps || []).map((a) => el('a', {
      role: 'menuitem', class: 'apps-item' + (a.current ? ' current' : ''), href: a.current ? '/app/' : a.url + '/app/',
      target: a.current ? null : '_blank', rel: a.current ? null : 'noopener', 'aria-current': a.current ? 'page' : null,
    }, el('span', { class: 'apps-ico apps-' + a.id, html: ICONS[APP_ICON[a.id]] || '' }), el('span', {}, a.name),
    a.current ? el('span', { class: 'apps-cur' }, t('apps_current')) : null)));
  document.body.append(m);
  const r = anchor.getBoundingClientRect();
  const w = m.getBoundingClientRect().width;
  m.style.left = Math.max(8, Math.min(r.right - w, innerWidth - w - 8)) + 'px';
  m.style.top = (r.bottom + 6) + 'px';
  m.querySelector('a')?.focus();
  const close = (e) => {
    if (e.type === 'keydown' && e.key !== 'Escape') return;
    if (e.type === 'mousedown' && (m.contains(e.target) || anchor.contains(e.target))) return;
    m.remove(); document.removeEventListener('mousedown', close); document.removeEventListener('keydown', close);
    if (e.type === 'keydown') anchor.focus();
  };
  setTimeout(() => { document.addEventListener('mousedown', close); document.addEventListener('keydown', close); }, 0);
  m.addEventListener('click', (e) => { if (e.target.closest('a')) { m.remove(); document.removeEventListener('mousedown', close); document.removeEventListener('keydown', close); } });
}

/** "Mobil uygulamayı bağla": 5 dakikalık tek kullanımlık kodun QR'ı, geri sayım ve "Yeni kod". Kod metni büyük gösterilmez. */
export function pairDialog() {
  let timer = null;
  return modal((close) => {
    const qr = el('div', { class: 'pair-qr', 'aria-live': 'polite' }, el('p', { class: 'note' }, t('loading')));
    const left = el('p', { class: 'pair-left note' });
    const again = el('button', { type: 'button', class: 'btn' }, t('pair_new'));
    const stop = () => { if (timer) clearInterval(timer); timer = null; };
    const load = async () => {
      stop();
      again.disabled = true;
      qr.classList.remove('expired');
      try {
        const r = await post('auth/pair-codes', {});
        qr.replaceChildren(el('div', { html: qrSvg(r.payload, { label: t('pair_qr_label') }) }));
        const end = new Date(r.expires_at).getTime();
        const tick = () => {
          const s = Math.max(0, Math.round((end - Date.now()) / 1000));
          if (!qr.isConnected) { stop(); return; }
          if (s === 0) { stop(); qr.classList.add('expired'); left.textContent = t('pair_expired'); return; }
          left.textContent = t('pair_left', { time: `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}` });
        };
        tick();
        timer = setInterval(tick, 1000);
      } catch (e) {
        qr.replaceChildren(el('p', { class: 'note' }, errMsg(e)));
        left.textContent = '';
      } finally {
        again.disabled = false;
      }
    };
    again.addEventListener('click', load);
    load();
    return el('div', { class: 'pair' },
      el('h2', {}, t('pair_title')),
      el('p', {}, t('pair_help')),
      qr, left,
      el('ol', { class: 'pair-steps note' }, el('li', {}, t('pair_step1')), el('li', {}, t('pair_step2'))),
      el('div', { class: 'actions' }, again, el('button', { type: 'button', class: 'btn btn-primary', onclick: () => { stop(); close(null); } }, t('close'))));
  }, 'pair-modal').finally(() => { if (timer) clearInterval(timer); });
}
