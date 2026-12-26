SET NAMES utf8mb4;
-- ============================================================
-- 発行した請求書の控え（invoices / invoice_items）と、予定への請求番号の紐付け
--   今あるデータは書き換えません。何度実行しても安全です（追加済みならスキップ）
-- ★実行前に phpMyAdmin の「エクスポート」でバックアップを取ってください
-- ============================================================

CREATE TABLE IF NOT EXISTS invoices (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY COMMENT '請求番号の元（12 → G-000012）',
  customer_id   INT UNSIGNED NULL     COMMENT '顧客ID（顧客を削除しても控えは残す）',
  customer_name VARCHAR(100) NOT NULL COMMENT '発行時点の顧客名',
  zip_code      VARCHAR(10)  NOT NULL DEFAULT '' COMMENT '発行時点の郵便番号',
  address_1     VARCHAR(255) NOT NULL DEFAULT '' COMMENT '発行時点の住所1',
  address_2     VARCHAR(255) NOT NULL DEFAULT '' COMMENT '発行時点の住所2',
  issue_date    DATE         NOT NULL COMMENT '発行日',
  total         BIGINT UNSIGNED NOT NULL COMMENT '税込合計',
  tax           BIGINT UNSIGNED NOT NULL COMMENT 'うち消費税',
  pdf_file      VARCHAR(40)  NULL     COMMENT '控えのPDF（data/invoices 内の保存名）',
  voided_at     DATETIME     NULL     COMMENT '取り消し日時（NULL=有効）',
  voided_by     INT UNSIGNED NULL,
  void_reason   VARCHAR(255) NULL     COMMENT '取り消しの理由',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by     INT UNSIGNED NULL,
  KEY idx_invoices_issue_date (issue_date),
  CONSTRAINT fk_invoices_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='発行した請求書';

CREATE TABLE IF NOT EXISTS invoice_items (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  invoice_id    INT UNSIGNED NOT NULL,
  schedule_id   INT UNSIGNED NULL     COMMENT '元の予定（予定を削除しても明細は残す）',
  work_date     DATE         NOT NULL,
  work_date_end DATE         NOT NULL,
  summary       TEXT         NOT NULL COMMENT '摘要',
  amount        INT UNSIGNED NOT NULL COMMENT '金額（税込）',
  CONSTRAINT fk_invoice_items_invoice  FOREIGN KEY (invoice_id)  REFERENCES invoices (id),
  CONSTRAINT fk_invoice_items_schedule FOREIGN KEY (schedule_id) REFERENCES schedules (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='発行した請求書の明細';

SET @s = (SELECT IF(COUNT(*)=0,
  'ALTER TABLE schedules ADD COLUMN invoice_id INT UNSIGNED NULL COMMENT ''発行済みの請求書（NULL=未請求）'', ADD CONSTRAINT fk_schedules_invoice FOREIGN KEY (invoice_id) REFERENCES invoices (id)',
  'DO 0')
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='schedules' AND COLUMN_NAME='invoice_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
