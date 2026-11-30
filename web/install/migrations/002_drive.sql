-- OwnFiles 002 — Google Drive eşdeğerliği: kişilerle paylaşım (üyeler), yorumlar, etkinlik, kişisel yıldızlar,
-- kısayollar, klasör rengi/açıklama, created_by. Tekrar çalıştırılabilir (yinelenen sütun/anahtar hataları yok sayılır).

ALTER TABLE nodes MODIFY kind ENUM('folder','file','shortcut') NOT NULL;
ALTER TABLE nodes ADD COLUMN color VARCHAR(7) NULL AFTER trashed_root;
ALTER TABLE nodes ADD COLUMN description VARCHAR(1000) NULL AFTER color;
ALTER TABLE nodes ADD COLUMN shortcut_target_id CHAR(36) CHARACTER SET ascii NULL AFTER description;
ALTER TABLE nodes ADD COLUMN created_by INT UNSIGNED NULL AFTER shortcut_target_id;
ALTER TABLE nodes ADD KEY ix_nodes_shortcut (shortcut_target_id);
ALTER TABLE shares ADD COLUMN created_by INT UNSIGNED NULL AFTER user_id;

CREATE TABLE IF NOT EXISTS node_members (
  node_id CHAR(36) CHARACTER SET ascii NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  role ENUM('viewer','commenter','editor') NOT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (node_id, user_id),
  KEY ix_members_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS node_comments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  node_id CHAR(36) CHARACTER SET ascii NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  KEY ix_comments_node (node_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS node_stars (
  user_id INT UNSIGNED NOT NULL,
  node_id CHAR(36) CHARACTER SET ascii NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (user_id, node_id),
  KEY ix_stars_node (node_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Etkinlik geçmişi: önceki değişiklik akışından (yapan = sahip). Yalnız etkinlik tablosu boşken.
INSERT INTO node_activity (node_id, user_id, action, detail, at)
  SELECT c.node_id, c.user_id, IF(c.op = 'update', 'edit', c.op), NULL, c.at FROM changes c
  WHERE c.op IN ('create','update','rename','move','trash','restore')
    AND EXISTS (SELECT 1 FROM nodes n WHERE n.id = c.node_id)
    AND NOT EXISTS (SELECT 1 FROM node_activity a LIMIT 1)
  ORDER BY c.seq;
