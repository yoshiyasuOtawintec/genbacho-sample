SET NAMES utf8mb4;
-- ============================================================
-- スケジュールの複数日程（期間指定）対応
--   schedules.work_date     = 開始日（従来どおり）
--   schedules.work_date_end = 終了日（新設・NOT NULL）。単日は work_date と同日
-- 何度実行しても安全です（追加済みならスキップ）
-- ★実行前に phpMyAdmin の「エクスポート」でバックアップを取ってください
-- ============================================================

-- ■ STEP 1：カラム追加（いったん NULL 許可で追加 → 既存行を埋めてから NOT NULL にする）
SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schedules' AND COLUMN_NAME = 'work_date_end');
SET @sql := IF(@has_col = 0,
  'ALTER TABLE schedules ADD COLUMN work_date_end DATE NULL COMMENT ''作業終了日（単日は開始日と同日）'' AFTER work_date',
  'SELECT ''work_date_end は追加済みです'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ■ STEP 2：既存データは「単日」として終了日 = 開始日で埋める
UPDATE schedules SET work_date_end = work_date WHERE work_date_end IS NULL;

-- ■ STEP 3：NOT NULL に変更
ALTER TABLE schedules MODIFY work_date_end DATE NOT NULL COMMENT '作業終了日（単日は開始日と同日）';

-- ■ STEP 4：期間検索用のインデックス（カレンダー表示の高速化）
SET @has_idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schedules' AND INDEX_NAME = 'ix_schedules_period');
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE schedules ADD INDEX ix_schedules_period (work_date, work_date_end)',
  'SELECT ''ix_schedules_period は追加済みです'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ■ STEP 5：確認（★「終了日が開始日より前」の件数が 0 になること）
SELECT COUNT(*) AS total,
       SUM(work_date_end = work_date) AS single_day,
       SUM(work_date_end > work_date) AS multi_day,
       SUM(work_date_end < work_date) AS invalid_should_be_0
  FROM schedules;
