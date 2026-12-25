SET NAMES utf8mb4;
-- すでに存在する場合は削除する場合
DROP TABLE IF EXISTS company;
-- すでに存在する場合は削除する場合
-- DROP TABLE IF EXISTS company;

CREATE TABLE company (
    id INT PRIMARY KEY COMMENT '1: 本社, 2: 事業所',
    name VARCHAR(100) NOT NULL COMMENT '会社名',
    zip_code VARCHAR(10) DEFAULT '' COMMENT '郵便番号',
    address_1 VARCHAR(255) DEFAULT '' COMMENT '住所1',
    address_2 VARCHAR(255) DEFAULT '' COMMENT '住所2',
    tel VARCHAR(20) DEFAULT '' COMMENT '電話番号',
    mail VARCHAR(255) DEFAULT '' COMMENT 'メールアドレス',
    url VARCHAR(255) DEFAULT '' COMMENT 'URL',
    invoice_no VARCHAR(20) DEFAULT '' COMMENT 'インボイス登録番号',
    -- 振込先情報（最大3つ）
    bank_name_1 VARCHAR(50) DEFAULT '' COMMENT '銀行名1',
    bank_branch_1 VARCHAR(50) DEFAULT '' COMMENT '支店名1',
    bank_type_1 VARCHAR(10) DEFAULT '' COMMENT '口座種別1（普通等）',
    bank_account_1 VARCHAR(20) DEFAULT '' COMMENT '口座番号1',
    bank_holder_1 VARCHAR(50) DEFAULT '' COMMENT '口座名義1',
    
    bank_name_2 VARCHAR(50) DEFAULT '' COMMENT '銀行名2',
    bank_branch_2 VARCHAR(50) DEFAULT '' COMMENT '支店名2',
    bank_type_2 VARCHAR(10) DEFAULT '' COMMENT '口座種別2',
    bank_account_2 VARCHAR(20) DEFAULT '' COMMENT '口座番号2',
    bank_holder_2 VARCHAR(50) DEFAULT '' COMMENT '口座名義2',
    
    bank_name_3 VARCHAR(50) DEFAULT '' COMMENT '銀行名3',
    bank_branch_3 VARCHAR(50) DEFAULT '' COMMENT '支店名3',
    bank_type_3 VARCHAR(10) DEFAULT '' COMMENT '口座種別3',
    bank_account_3 VARCHAR(20) DEFAULT '' COMMENT '口座番号3',
    bank_holder_3 VARCHAR(50) DEFAULT '' COMMENT '口座名義3',
    
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新日時'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='自社情報';
INSERT INTO company (id, name) VALUES
  (1, 'げんば帳サンプル株式会社'),
  (2, 'げんば帳サンプル株式会社');
-- 郵便番号・住所・電話・メール・URL・インボイス登録番号・振込先は、phpMyAdminで company テーブルに入力してください。
