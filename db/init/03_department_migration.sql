-- ============================================================
-- 所属マスタ(departments)の追加 ／ ユーザーに「所属」と「予定管理フラグ」を追加
--   users.department_id ... 所属（departments.id）。所属マスタを登録後、ユーザーマスタで設定
--   users.schedule_flg  ... 予定管理フラグ 1=対象（作業者に選べる） 0=対象外（作業者の選択肢に出さない）
-- 何度実行しても安全です。
-- ★実行前に phpMyAdmin の「エクスポート」でバックアップを取ってください
-- ============================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS departments (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(50)  NOT NULL COMMENT '所属名',
  sort_order INT NOT NULL DEFAULT 0 COMMENT '表示順',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by  INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='所属マスタ';

-- users.department_id
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE users ADD COLUMN department_id INT UNSIGNED NULL COMMENT ''所属(departments.id)'' AFTER auth_flg', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='department_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 所属が使われている間は、所属マスタから削除できない（外部キー）
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE users ADD CONSTRAINT fk_users_department FOREIGN KEY (department_id) REFERENCES departments (id)', 'DO 0') FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND CONSTRAINT_NAME='fk_users_department');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- users.schedule_flg（既存ユーザーはすべて「対象」）
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE users ADD COLUMN schedule_flg TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''予定管理 1=対象 0=対象外'' AFTER department_id', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='schedule_flg');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ============================================================
-- 初期データ（seeder）：所属マスタ
--   名前が同じものがすでにあれば追加しません（何度実行しても重複しません）
-- ============================================================
INSERT INTO departments (name, sort_order)
SELECT v.name, v.sort_order FROM (
  SELECT 'げんば帳サンプル株式会社' AS name, 10 AS sort_order
) v
WHERE NOT EXISTS (SELECT 1 FROM departments d WHERE d.name = v.name);