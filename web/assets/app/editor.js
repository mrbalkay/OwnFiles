// OwnFiles — metin belgesi düzenleyicisi (W9). Yazmayı bırakınca otomatik kaydeder; sürüm çakışmasında durur.
import { el, t, ICONS, toast, errMsg, can } from './util.js';
import { get, put } from './api.js';
import { confirmBox } from './dialogs.js';

const AUTOSAVE_MS = 1200;
let cur = null; // {node, ta, timer, dirty, saving, pending, status}

/**
 * Sürmekte olan kaydı bekler, ardından kalan değişikliği kaydeder. Her şey kaydedildiyse düzenleyiciyi
 * kapatır ve true döner; kaydedilemediyse (hata/çakışma) düzenleyiciyi açık bırakır ve false döner.
 */
export async function flushEditor() {
  const c = cur;
  if (!c) return true;
  clearTimeout(c.timer);
  if (c.saving) await c.pending;
  clearTimeout(c.timer);
  if (c.dirty && !c.conflict) await save(c);
  clearTimeout(c.timer);
  if (c.dirty) return false;
  if (cur === c) cur = null;
  return true;
}

/** Düzenleyiciden ayrılmadan önce: kaydeder; kaydedilemezse kullanıcıya sorar. true = ayrılabilir. */
export async function leaveEditor() {
  if (await flushEditor()) return true;
  if (!(await confirmBox(t('ed_leave_unsaved'), t('ed_leave')))) {
    if (cur && !cur.conflict) cur.timer = setTimeout(save, AUTOSAVE_MS);
    return false;
  }
  cur = null;
  return true;
}

/** Ayrılma iptal edildiğinde geri dönülecek adres (açık düzenleyici yoksa null). */
export function editorHash() { return cur ? '#/edit/' + cur.node.id : null; }

export function editorDirty() { return !!(cur && (cur.dirty || cur.saving)); }

function setStatus(key, cls = '') {
  if (!cur) return;
  cur.status.textContent = t(key);
  cur.status.className = 'ed-status ' + cls;
}

function save(c = cur) {
  if (!c || !c.dirty || c.conflict) return Promise.resolve();
  if (c.saving) return c.pending;
  c.pending = doSave(c);
  return c.pending;
}

async function doSave(c) {
  clearTimeout(c.timer);
  c.saving = true;
  c.dirty = false;
  setStatus('ed_saving');
  try {
    const r = await put(`nodes/${c.node.id}/text`, { content: c.ta.value, if_version: c.node.version });
    c.node = r.node;
    if (cur === c) setStatus(c.dirty ? 'ed_unsaved' : 'ed_saved', 'ok');
  } catch (e) {
    c.dirty = true;
    if (e.code === 'version_conflict') {
      c.conflict = true;
      if (cur === c) { setStatus('ed_conflict', 'bad'); c.reload.hidden = false; }
    } else if (cur === c) { setStatus('ed_failed', 'bad'); toast(errMsg(e)); }
  } finally {
    c.saving = false;
    if (c.dirty && !c.conflict && cur === c) c.timer = setTimeout(() => save(c), AUTOSAVE_MS);
  }
}

/** view içine düzenleyiciyi çizer. back(): geri dönülecek yer. */
export async function renderEditor(view, id, back) {
  await flushEditor();
  view.replaceChildren(el('div', { class: 'note pad' }, t('loading')));
  const r = await get(`nodes/${id}/text`);
  const node = r.node;
  const readOnly = !can(node, 'editor');
  const ta = el('textarea', { class: 'ed-text', spellcheck: 'true', 'aria-label': node.name, readonly: readOnly });
  ta.value = r.content;
  const status = el('span', { class: 'ed-status', role: 'status', 'aria-live': 'polite' }, readOnly ? t('ed_readonly') : t('ed_saved'));
  const reload = el('button', { type: 'button', class: 'btn', hidden: true, onclick: () => { cur = null; renderEditor(view, id, back); } }, t('ed_reload'));
  cur = { node, ta, status, reload, timer: null, dirty: false, saving: false, conflict: false };
  const mine = cur;
  ta.addEventListener('input', () => {
    if (readOnly || mine.conflict) return;
    mine.dirty = true;
    setStatus('ed_unsaved');
    clearTimeout(mine.timer);
    mine.timer = setTimeout(() => save(mine), AUTOSAVE_MS);
  });
  ta.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); save(mine); }
  });
  view.replaceChildren(el('div', { class: 'editor' },
    el('div', { class: 'ed-head' },
      el('button', { type: 'button', class: 'icon-btn', 'aria-label': t('back'), title: t('back'), html: ICONS.back, onclick: async () => { if (await leaveEditor()) back(node); } }),
      el('span', { class: 'ficon', html: ICONS.text }),
      el('h1', { class: 'ed-name', title: node.name }, node.name), status, reload),
    ta));
  if (!readOnly) ta.focus();
}

addEventListener('beforeunload', (e) => { if (editorDirty()) { save(); e.preventDefault(); e.returnValue = ''; } });
