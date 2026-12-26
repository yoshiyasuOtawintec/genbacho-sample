SET NAMES utf8mb4;
-- 請求書を「ソロテク請求」用のCSVに出した日時（連携版だけで使う。先に 13_invoices.sql を実行しておくこと）
-- 今あるデータは書き換えません。何度実行しても安全です（追加済みならスキップ）
SET @s = (SELECT IF(COUNT(*)=0,
  'ALTER TABLE invoices ADD COLUMN exported_at DATETIME NULL COMMENT ''ソロテク請求用CSVに出した日時（NULL=まだ）''',
  'DO 0')
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='invoices' AND COLUMN_NAME='exported_at');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
