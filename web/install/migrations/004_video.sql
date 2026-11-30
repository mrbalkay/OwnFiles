-- OwnFiles 004 — video yoklama sonuçları (ffprobe; tarayıcıda oynatılabilir mi). Tekrar çalıştırılabilir.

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
