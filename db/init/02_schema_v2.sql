-- 業務管理システム拡張（スケジュール／タスク／マスタ）
-- ★既存DBにも、新規DBにも実行できます（何度実行しても安全）。
--   phpMyAdmin の「SQL」タブに貼り付けて実行してください。
SET NAMES utf8mb4;

/* ============================================================
   0. 既存 users テーブルの補正（列が無い場合だけ追加）
   ============================================================ */
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE users ADD COLUMN user_id VARCHAR(50) NOT NULL DEFAULT '''' COMMENT ''ログインID'' AFTER id', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='user_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
UPDATE users SET user_id = name WHERE user_id = '';

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE users ADD COLUMN create_by INT UNSIGNED NULL', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='create_by');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE users ADD COLUMN updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='updated_at');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE users ADD COLUMN updated_by INT UNSIGNED NULL', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='updated_by');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

/* ============================================================
   1. マスタ
   ============================================================ */
CREATE TABLE IF NOT EXISTS customers (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL COMMENT '顧客名',
  zip_code   VARCHAR(10)  NOT NULL DEFAULT '' COMMENT '郵便番号',
  address_1  VARCHAR(255) NOT NULL DEFAULT '' COMMENT '住所1',
  address_2  VARCHAR(255) NOT NULL DEFAULT '' COMMENT '住所2',
  tel        VARCHAR(20)  NOT NULL DEFAULT '' COMMENT '電話番号',
  mail       VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'メールアドレス',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by  INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL,
  KEY idx_customers_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='顧客マスタ';

CREATE TABLE IF NOT EXISTS work_types (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL COMMENT '作業内容名',
  color_code VARCHAR(7)   NOT NULL DEFAULT '#27408b' COMMENT 'カレンダー表示色(HEX)',
  unit_price INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '単価',
  sort_order INT NOT NULL DEFAULT 0 COMMENT '表示順',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by  INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='作業内容マスタ';

CREATE TABLE IF NOT EXISTS payment_methods (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(50)  NOT NULL COMMENT '入金方法名',
  sort_order INT NOT NULL DEFAULT 0 COMMENT '表示順',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by  INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='入金方法マスタ';

/* ============================================================
   2. スケジュール
   ============================================================ */
CREATE TABLE IF NOT EXISTS schedules (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id       INT UNSIGNED NOT NULL COMMENT '顧客ID',
  recieve_date      DATE NULL COMMENT '受付日',
  work_date         DATE NOT NULL COMMENT '作業日',
  start_time        TIME NULL COMMENT '作業開始時間',
  end_time          TIME NULL COMMENT '作業終了時間',
  work_place        VARCHAR(255) NOT NULL DEFAULT '' COMMENT '作業場所',
  status            VARCHAR(20)  NOT NULL DEFAULT '予定' COMMENT '進捗状況(予定/作業中/完了)',
  pic_1             VARCHAR(100) NULL,
  pic_2             VARCHAR(100) NULL,
  pic_3             VARCHAR(100) NULL,
  pic_4             VARCHAR(100) NULL,
  pic_5             VARCHAR(100) NULL,
  memo              TEXT NULL COMMENT '備考',
  amount            INT UNSIGNED NULL COMMENT '金額',
  payment_method_id INT UNSIGNED NULL COMMENT '支払方法(payment_methods.id)',
  payment_status    TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '入金状況 0=未入金 1=入金済',
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by         INT UNSIGNED NULL,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by        INT UNSIGNED NULL,
  KEY idx_schedules_work_date (work_date),
  CONSTRAINT fk_schedules_customer FOREIGN KEY (customer_id) REFERENCES customers (id),
  CONSTRAINT fk_schedules_payment  FOREIGN KEY (payment_method_id) REFERENCES payment_methods (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='スケジュールデータ';

CREATE TABLE IF NOT EXISTS schedule_users (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_id INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by   INT UNSIGNED NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by  INT UNSIGNED NULL,
  UNIQUE KEY uq_schedule_users (schedule_id, user_id),
  CONSTRAINT fk_su_schedule FOREIGN KEY (schedule_id) REFERENCES schedules (id) ON DELETE CASCADE,
  CONSTRAINT fk_su_user     FOREIGN KEY (user_id)     REFERENCES users (id)     ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='スケジュール担当データ';

CREATE TABLE IF NOT EXISTS schedule_works (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_id INT UNSIGNED NOT NULL,
  work_id     INT UNSIGNED NOT NULL COMMENT 'work_types.id',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by   INT UNSIGNED NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by  INT UNSIGNED NULL,
  UNIQUE KEY uq_schedule_works (schedule_id, work_id),
  CONSTRAINT fk_sw_schedule FOREIGN KEY (schedule_id) REFERENCES schedules (id) ON DELETE CASCADE,
  CONSTRAINT fk_sw_work     FOREIGN KEY (work_id)     REFERENCES work_types (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='スケジュール作業データ';

/* ============================================================
   3. タスク
   ============================================================ */
CREATE TABLE IF NOT EXISTS tasks (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name                VARCHAR(100) NOT NULL COMMENT 'タスク名',
  customer_id         INT UNSIGNED NULL COMMENT '顧客ID(リピート選択時)',
  customer_name       VARCHAR(100) NOT NULL DEFAULT '',
  customer_zip_code   VARCHAR(10)  NOT NULL DEFAULT '',
  customer_address_1  VARCHAR(255) NOT NULL DEFAULT '',
  customer_address_2  VARCHAR(255) NOT NULL DEFAULT '',
  customer_tel        VARCHAR(20)  NOT NULL DEFAULT '',
  customer_mail       VARCHAR(255) NOT NULL DEFAULT '',
  task_limit_date     DATE NULL COMMENT '対応期限',
  priority            TINYINT UNSIGNED NOT NULL DEFAULT 2 COMMENT '優先度 1=高 2=中 3=低',
  status              VARCHAR(20) NOT NULL DEFAULT '未着手' COMMENT '未着手/対応中/返答待ち/完了',
  memo                TEXT NULL,
  external_staff_name VARCHAR(100) NOT NULL DEFAULT '' COMMENT '社外担当者名',
  schedule_id         INT UNSIGNED NULL COMMENT '展開したスケジュールID',
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by           INT UNSIGNED NULL,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by          INT UNSIGNED NULL,
  KEY idx_tasks_status_limit (status, task_limit_date),
  CONSTRAINT fk_tasks_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='タスクデータ';

CREATE TABLE IF NOT EXISTS task_users (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  task_id    INT UNSIGNED NOT NULL,
  user_id    INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  create_by  INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL,
  UNIQUE KEY uq_task_users (task_id, user_id),
  CONSTRAINT fk_tu_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE,
  CONSTRAINT fk_tu_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='タスク担当データ';

/* ============================================================
   4. 初期マスタ（テーブルが空のときだけ登録）
   ============================================================ */
INSERT INTO work_types (name, color_code, unit_price, sort_order)
SELECT * FROM (
  SELECT '訪問' AS n, '#1e88e5' AS c, 0 AS p, 10 AS o UNION ALL
  SELECT '打合せ',   '#43a047', 0, 20 UNION ALL
  SELECT '作業',     '#fb8c00', 0, 30 UNION ALL
  SELECT 'その他',   '#757575', 0, 90
) v WHERE NOT EXISTS (SELECT 1 FROM work_types);

INSERT INTO payment_methods (name, sort_order)
SELECT * FROM (
  SELECT '現金' AS n, 10 AS o UNION ALL
  SELECT '銀行振込', 20 UNION ALL
  SELECT 'PayPay',   30 UNION ALL
  SELECT '後日請求', 40 UNION ALL
  SELECT 'その他',   50
) v WHERE NOT EXISTS (SELECT 1 FROM payment_methods);
