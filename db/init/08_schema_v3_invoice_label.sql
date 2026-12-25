SET NAMES utf8mb4;
-- 請求書の表示名（摘要）を明細ごとに登録できるようにする
-- ★何度実行しても安全。phpMyAdmin の「SQL」タブで実行してください。

SET @s = (SELECT IF(COUNT(*)=0,
  'ALTER TABLE schedules ADD COLUMN invoice_label VARCHAR(100) NULL COMMENT ''請求書表示名（空なら作業内容名）'' AFTER amount',
  'DO 0')
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='schedules' AND COLUMN_NAME='invoice_label');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
