SET NAMES utf8mb4;
-- スケジュールの顧客を任意にする（NULL=顧客なし。金額・請求の対象外）
-- 既存DBには phpMyAdmin の「SQL」タブでこのファイルを実行してください。何度実行しても安全です。
ALTER TABLE schedules MODIFY customer_id INT UNSIGNED NULL COMMENT '顧客ID（NULL=顧客なしの予定）';
