-- OwnFiles 003 — QR ile mobil uygulama eşleştirme kodları (docs/INTEGRATION.md). Tekrar çalıştırılabilir.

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
