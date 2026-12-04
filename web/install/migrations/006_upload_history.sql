-- OwnFiles 006 — yükleme geçmişi (web "Yüklemeler" sayfası). Biten her yükleme (web ve iOS) bir satır bırakır:
--   done / duplicate (aynı içerik, değişmedi) / failed / canceled / expired (48 saatte bitmeyen yarım yükleme).
--   İstemcinin yalnız kendisinin gördüğü sonuçlar POST /api/v1/uploads/history ile eklenir. 90 günden eskiler bakımda silinir.
CREATE TABLE IF NOT EXISTS upload_history (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  upload_id CHAR(36) CHARACTER SET ascii NULL,
  filename VARCHAR(255) NOT NULL,
  relative_path VARCHAR(1024) NULL,
  parent_id CHAR(36) CHARACTER SET ascii NULL,
  size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  status VARCHAR(16) CHARACTER SET ascii NOT NULL,
  source VARCHAR(16) NOT NULL DEFAULT 'web',
  node_id CHAR(36) CHARACTER SET ascii NULL,
  error VARCHAR(500) NULL,
  started_at DATETIME NULL,
  finished_at DATETIME NOT NULL,
  KEY ix_upload_history_user (user_id, id),
  KEY ix_upload_history_finished (finished_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
