-- ============================================================
-- 仕入先からの請求書管理（pays）追加
--   1) 顧客マスタ(customers)に銀行口座の4列を追加
--   2) 仕入請求テーブル pays を新規作成
-- 何度実行しても安全です（追加済みならスキップ）
-- ★実行前に phpMyAdmin の「エクスポート」でバックアップを取ってください
-- ============================================================
SET NAMES utf8mb4;

-- ■ 1. 顧客マスタに銀行情報の列を追加
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE customers ADD COLUMN bank_name VARCHAR(100) NOT NULL DEFAULT '''' COMMENT ''銀行名'' AFTER mail', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='bank_name');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE customers ADD COLUMN bank_branch VARCHAR(100) NOT NULL DEFAULT '''' COMMENT ''銀行支店'' AFTER bank_name', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='bank_branch');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE customers ADD COLUMN bank_account_type VARCHAR(10) NOT NULL DEFAULT '''' COMMENT ''口座種類（普通/当座/貯蓄 など）'' AFTER bank_branch', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='bank_account_type');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE customers ADD COLUMN bank_account_no VARCHAR(20) NOT NULL DEFAULT '''' COMMENT ''口座番号'' AFTER bank_account_type', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='bank_account_no');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ■ 2. 仕入請求テーブル
--   顧客情報は「請求を受けた時点の内容」を残すためコピーして保持します。
--   顧客マスタから顧客を削除しても請求データは残ります（customer_id は NULL になります）。
CREATE TABLE IF NOT EXISTS pays (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  invoice_date      DATE         NOT NULL COMMENT '請求日付',
  customer_id       INT UNSIGNED NULL     COMMENT '顧客ID(customers.id)',
  customer_name     VARCHAR(100) NOT NULL COMMENT '顧客名',
  zip_code          VARCHAR(10)  NOT NULL DEFAULT '' COMMENT '郵便番号',
  address_1         VARCHAR(255) NOT NULL DEFAULT '' COMMENT '住所1',
  address_2         VARCHAR(255) NOT NULL DEFAULT '' COMMENT '住所2',
  tel               VARCHAR(20)  NOT NULL DEFAULT '' COMMENT '電話番号',
  mail              VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'メールアドレス',
  bank_name         VARCHAR(100) NOT NULL DEFAULT '' COMMENT '銀行名',
  bank_branch       VARCHAR(100) NOT NULL DEFAULT '' COMMENT '銀行支店',
  bank_account_type VARCHAR(10)  NOT NULL DEFAULT '' COMMENT '口座種類',
  bank_account_no   VARCHAR(20)  NOT NULL DEFAULT '' COMMENT '口座番号',
  amount            INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '支払金額',
  pay_date          DATE         NULL     COMMENT '支払日付（未払いはNULL）',
  attachment        VARCHAR(40)  NULL     COMMENT '添付ファイル（data/pays 内の保存名）',
  attachment_name   VARCHAR(255) NULL     COMMENT '添付ファイルの元のファイル名',
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by         INT UNSIGNED NULL,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by        INT UNSIGNED NULL,
  KEY idx_pays_invoice_date (invoice_date),
  KEY idx_pays_customer (customer_id),
  CONSTRAINT fk_pays_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='仕入請求データ';
