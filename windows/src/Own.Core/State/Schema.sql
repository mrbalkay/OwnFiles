-- Own yerel durum veritabanı (tasarım §5.1). Şema sürümü meta.schema içinde.
CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT);
CREATE TABLE IF NOT EXISTS items (
  node_id        TEXT PRIMARY KEY,
  parent_id      TEXT,
  kind           TEXT NOT NULL,
  name           TEXT NOT NULL,
  rel_path       TEXT NOT NULL,
  path_key       TEXT NOT NULL UNIQUE,
  remote_version INTEGER,
  remote_sha256  TEXT,
  remote_size    INTEGER,
  remote_mtime   TEXT,
  local_file_id  TEXT,
  local_size     INTEGER,
  local_mtime    INTEGER,
  access         TEXT NOT NULL,
  owner_id       INTEGER,
  state          TEXT NOT NULL,
  error          TEXT,
  retry_at       TEXT,
  attempts       INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS items_parent ON items (parent_id);
CREATE INDEX IF NOT EXISTS items_file_id ON items (local_file_id);
CREATE INDEX IF NOT EXISTS items_state ON items (state);
CREATE TABLE IF NOT EXISTS ops (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  kind       TEXT NOT NULL,
  node_id    TEXT,
  rel_path   TEXT NOT NULL,
  payload    TEXT NOT NULL DEFAULT '{}',
  created_at TEXT NOT NULL,
  state      TEXT NOT NULL,
  error      TEXT
);
CREATE INDEX IF NOT EXISTS ops_state ON ops (state);
CREATE TABLE IF NOT EXISTS activity (
  id       INTEGER PRIMARY KEY AUTOINCREMENT,
  at       TEXT NOT NULL,
  kind     TEXT NOT NULL,
  rel_path TEXT NOT NULL,
  detail   TEXT
);
