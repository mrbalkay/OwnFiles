-- OwnFiles veritabanı şeması (SCHEMA_VERSION = 5; migrasyonlar dahil güncel hali)
-- InnoDB, utf8mb4_unicode_ci, tüm zamanlar UTC. MySQL 5.7+ / MariaDB 10.4+ uyumlu.

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  name VARCHAR(120) NOT NULL DEFAULT '',
  is_admin TINYINT(1) NOT NULL DEFAULT 0,
  locale VARCHAR(5) NOT NULL DEFAULT 'tr',
  timezone VARCHAR(64) NOT NULL DEFAULT 'Europe/Istanbul',
  quota_bytes BIGINT UNSIGNED NULL,
  used_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  status VARCHAR(16) NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL,
  last_seen_at DATETIME NULL,
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_tokens (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  name VARCHAR(120) NOT NULL DEFAULT '',
  platform VARCHAR(16) NOT NULL DEFAULT 'ios',
  created_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  expires_at DATETIME NULL,
  UNIQUE KEY uq_api_tokens_hash (token_hash),
  KEY ix_api_tokens_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- İçerik deposu: blobs/aa/bb/<sha256>. ref_count = bu içeriği kullanan sürüm sayısı.
CREATE TABLE IF NOT EXISTS blobs (
  sha256 CHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  size BIGINT UNSIGNED NOT NULL,
  ref_count INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  released_at DATETIME NULL,
  verified_at DATETIME NULL,
  KEY ix_blobs_refs (ref_count, released_at),
  KEY ix_blobs_verified (verified_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Klasör ağacı. live_key: çöpte olmayan düğümlerin "üst/ad anahtarı"; aynı klasörde aynı ad olamaz.
CREATE TABLE IF NOT EXISTS nodes (
  id CHAR(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  parent_id CHAR(36) CHARACTER SET ascii NULL,
  kind ENUM('folder','file','shortcut') NOT NULL,
  name VARCHAR(255) NOT NULL,
  name_key VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  current_version_id BIGINT UNSIGNED NULL,
  size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  mime VARCHAR(120) NOT NULL DEFAULT '',
  is_starred TINYINT(1) NOT NULL DEFAULT 0,
  trashed_at DATETIME NULL,
  trashed_root TINYINT(1) NOT NULL DEFAULT 0,
  color VARCHAR(7) NULL,
  description VARCHAR(1000) NULL,
  shortcut_target_id CHAR(36) CHARACTER SET ascii NULL,
  created_by INT UNSIGNED NULL,
  content_date DATETIME NULL,
  content_date_source VARCHAR(10) CHARACTER SET ascii NULL,
  live_key VARCHAR(300) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin
    AS (IF(trashed_at IS NULL, CONCAT(COALESCE(parent_id, 'root'), '/', name_key), NULL)) STORED,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  UNIQUE KEY uq_nodes_live (user_id, live_key),
  KEY ix_nodes_parent (user_id, parent_id),
  KEY ix_nodes_trash (user_id, trashed_root, trashed_at),
  KEY ix_nodes_starred (user_id, is_starred),
  KEY ix_nodes_updated (user_id, updated_at),
  KEY ix_nodes_date (user_id, content_date),
  KEY ix_nodes_shortcut (shortcut_target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS file_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  node_id CHAR(36) CHARACTER SET ascii NOT NULL,
  blob_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
  size BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  created_by INT UNSIGNED NOT NULL,
  source VARCHAR(16) NOT NULL DEFAULT 'web',
  client_modified_at DATETIME NULL,
  KEY ix_versions_node (node_id, created_at),
  KEY ix_versions_blob (blob_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Değişiklik akışı (eşitleme istemcileri: GET changes?cursor=).
CREATE TABLE IF NOT EXISTS changes (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  node_id CHAR(36) CHARACTER SET ascii NOT NULL,
  op VARCHAR(16) NOT NULL,
  at DATETIME NOT NULL,
  KEY ix_changes_user (user_id, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bağlantıyla paylaşım. user_id = düğümün sahibi; created_by = bağlantıyı oluşturan (sahip ya da düzenleyen).
CREATE TABLE IF NOT EXISTS shares (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  created_by INT UNSIGNED NULL,
  node_id CHAR(36) CHARACTER SET ascii NOT NULL,
  token_hash CHAR(64) CHARACTER SET ascii NOT NULL,
  password_hash VARCHAR(255) NULL,
  expires_at DATETIME NULL,
  allow_download TINYINT(1) NOT NULL DEFAULT 1,
  revoked_at DATETIME NULL,
  last_access_at DATETIME NULL,
  access_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_shares_token (token_hash),
  KEY ix_shares_user (user_id, node_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kişilerle paylaşım: düğüme (ve alt ağacına) üyelik. Erişim = sahiplik ya da düğüm/üst klasör üyeliği (en yüksek rol).
CREATE TABLE IF NOT EXISTS node_members (
  node_id CHAR(36) CHARACTER SET ascii NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  role ENUM('viewer','commenter','editor') NOT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (node_id, user_id),
  KEY ix_members_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Yorumlar.
CREATE TABLE IF NOT EXISTS node_comments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  node_id CHAR(36) CHARACTER SET ascii NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  KEY ix_comments_node (node_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Etkinlik: kim, ne zaman, ne yaptı (open = açtı; Ana sayfa önerileri için, etkinlik panelinde gösterilmez).
CREATE TABLE IF NOT EXISTS node_activity (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  node_id CHAR(36) CHARACTER SET ascii NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  action VARCHAR(24) NOT NULL,
  detail VARCHAR(500) NULL,
  at DATETIME NOT NULL,
  KEY ix_activity_node (node_id, at),
  KEY ix_activity_user (user_id, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sahip olmayanların kişisel yıldızları (sahip için nodes.is_starred).
CREATE TABLE IF NOT EXISTS node_stars (
  user_id INT UNSIGNED NOT NULL,
  node_id CHAR(36) CHARACTER SET ascii NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (user_id, node_id),
  KEY ix_stars_node (node_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS jobs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  type VARCHAR(40) NOT NULL,
  payload TEXT NOT NULL,
  status ENUM('queued','running','done','failed','skipped') NOT NULL DEFAULT 'queued',
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  priority TINYINT UNSIGNED NOT NULL DEFAULT 5,
  run_after DATETIME NOT NULL,
  locked_by VARCHAR(64) NULL,
  locked_at DATETIME NULL,
  last_error TEXT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY ix_jobs_claim (status, priority, run_after),
  KEY ix_jobs_locked (locked_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS uploads (
  id CHAR(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  parent_id CHAR(36) CHARACTER SET ascii NULL,
  filename VARCHAR(255) NOT NULL,
  relative_path VARCHAR(1024) NULL,
  size BIGINT UNSIGNED NOT NULL,
  sha256 CHAR(64) CHARACTER SET ascii NULL,
  received BIGINT UNSIGNED NOT NULL DEFAULT 0,
  on_conflict VARCHAR(16) NOT NULL DEFAULT 'version',
  target_node_id CHAR(36) CHARACTER SET ascii NULL,
  if_version INT UNSIGNED NULL,
  source VARCHAR(16) NOT NULL DEFAULT 'web',
  modified_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  KEY ix_uploads_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Yükleme geçmişi (migration 006)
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

CREATE TABLE IF NOT EXISTS site_settings (
  `key` VARCHAR(64) NOT NULL PRIMARY KEY,
  value MEDIUMTEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  `key` CHAR(64) NOT NULL PRIMARY KEY,
  hits INT UNSIGNED NOT NULL DEFAULT 0,
  window_start INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  action VARCHAR(64) NOT NULL,
  details TEXT NULL,
  created_at DATETIME NOT NULL,
  KEY ix_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- QR ile mobil uygulama eşleştirme: kod düz saklanmaz (sha256), 5 dk geçerli, tek kullanımlık.
CREATE TABLE IF NOT EXISTS pair_codes (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  code_hash CHAR(64) CHARACTER SET ascii NOT NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  device_name VARCHAR(120) NULL,
  UNIQUE KEY uq_pair_codes_hash (code_hash),
  KEY ix_pair_codes_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Video yoklaması (içeriğe bağlı; ffprobe sonucu). Oynatılamayanlar için derived/video/aa/<sha256>.mp4 web kopyası üretilir.
CREATE TABLE IF NOT EXISTS video_probes (
  sha256 CHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  container VARCHAR(16) CHARACTER SET ascii NOT NULL,
  vcodec VARCHAR(32) CHARACTER SET ascii NOT NULL,
  acodec VARCHAR(32) CHARACTER SET ascii NULL,
  pix_fmt VARCHAR(32) CHARACTER SET ascii NULL,
  width INT UNSIGNED NULL,
  height INT UNSIGNED NULL,
  duration DOUBLE NULL,
  playable TINYINT(1) NOT NULL,
  probed_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- İçerik üst verisi (şema 5; içeriğe bağlı, blob GC siler): dosyanın kendi tarihi (EXIF, video creation_time, PDF, Office).
-- taken_at NULL = dosyada tarih yok; source exif|video|pdf|office.
CREATE TABLE IF NOT EXISTS content_meta (
  sha256 CHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  taken_at DATETIME NULL,
  source VARCHAR(10) CHARACTER SET ascii NULL,
  extracted_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
