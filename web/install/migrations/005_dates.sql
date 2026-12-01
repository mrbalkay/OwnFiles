-- OwnFiles 005 — dosyanın kendi tarihi (içerik tarihi) ve istemcinin bildirdiği özgün değiştirilme zamanı. Tekrar çalıştırılabilir.

ALTER TABLE nodes ADD COLUMN content_date DATETIME NULL AFTER created_by;

ALTER TABLE nodes ADD COLUMN content_date_source VARCHAR(10) CHARACTER SET ascii NULL AFTER content_date;

ALTER TABLE nodes ADD KEY ix_nodes_date (user_id, content_date);

ALTER TABLE file_versions ADD COLUMN client_modified_at DATETIME NULL AFTER source;

ALTER TABLE uploads ADD COLUMN modified_at DATETIME NULL AFTER source;

CREATE TABLE IF NOT EXISTS content_meta (
  sha256 CHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  taken_at DATETIME NULL,
  source VARCHAR(10) CHARACTER SET ascii NULL,
  extracted_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
