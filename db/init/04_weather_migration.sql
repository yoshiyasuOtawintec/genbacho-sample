-- ============================================================
-- スケジュールに「天気予報」を追加
--   1) 天気マスタ weathers を新規作成（初期データ付き）
--   2) schedules に weather_id 列を追加（未設定はNULL）
-- 何度実行しても安全です（追加済みならスキップ）
-- ★実行前に phpMyAdmin の「エクスポート」でバックアップを取ってください
-- ============================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS weathers (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(50)  NOT NULL COMMENT '天気名',
  sort_order INT NOT NULL DEFAULT 0 COMMENT '表示順',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by  INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='天気マスタ';

-- 初期データ（テーブルが空のときだけ登録）
INSERT INTO weathers (name, sort_order)
SELECT * FROM (
  SELECT '晴れ' AS n, 10 AS o UNION ALL
  SELECT '晴れ時々曇り', 20 UNION ALL
  SELECT '曇り',         30 UNION ALL
  SELECT '曇り時々雨',   40 UNION ALL
  SELECT '雨',           50 UNION ALL
  SELECT '雨のち晴れ',   60 UNION ALL
  SELECT '雷雨',         70 UNION ALL
  SELECT '雪',           80
) v WHERE NOT EXISTS (SELECT 1 FROM weathers);

-- schedules.weather_id（天気マスタを削除しても予定は残り「未設定」になる）
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE schedules ADD COLUMN weather_id INT UNSIGNED NULL COMMENT ''天気予報(weathers.id)'' AFTER work_place', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='schedules' AND COLUMN_NAME='weather_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE schedules ADD CONSTRAINT fk_schedules_weather FOREIGN KEY (weather_id) REFERENCES weathers (id) ON DELETE SET NULL', 'DO 0') FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='schedules' AND CONSTRAINT_NAME='fk_schedules_weather');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
