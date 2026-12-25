-- phpMyAdmin の「SQL」タブに貼り付けて実行してください
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id    VARCHAR(50)  NOT NULL COMMENT 'ログインID',
  name       VARCHAR(50)  NOT NULL COMMENT '表示名',
  password   VARCHAR(255) NOT NULL COMMENT 'password_hash()の結果',
  auth_flg   TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0=一般 1=管理者',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by  INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL,
  UNIQUE KEY uq_users_user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS nippos (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  `date`          DATE NOT NULL,
  work_time_start TIME NOT NULL,
  work_time_end   TIME NULL,
  remark          VARCHAR(255) NOT NULL DEFAULT '',
  UNIQUE KEY uq_nippos_user_date (user_id, `date`),
  CONSTRAINT fk_nippos_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 初期管理者  admin / admin  （ログイン後、ユーザーマスタで必ず変更してください）
INSERT IGNORE INTO users (user_id, name, password, auth_flg)
VALUES ('admin', 'admin', '$2y$10$Vmzt/ukwqM/4YIZeMiOH0O9ALsKbOL8ajy0HgnnmDW5j/eqEcSM2a', 1);
