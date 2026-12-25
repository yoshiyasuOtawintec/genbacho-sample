-- LINEログイン（仮登録・紐付け）用テーブル
-- ★既存DBにも、新規DBにも実行できます（何度実行しても安全。既存のデータは変わりません）
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS line_accounts (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  line_user_id VARCHAR(64)  NOT NULL COMMENT 'LINEのユーザーID',
  line_name    VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'LINEの表示名',
  user_id      INT UNSIGNED NULL COMMENT '紐付いた users.id（NULL=仮登録・承認待ち）',
  line_only    TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '1=パスワード未設定（LINEでだけログインできる）',
  req_name     VARCHAR(50)  NOT NULL DEFAULT '' COMMENT '仮登録：お名前',
  req_tel      VARCHAR(20)  NOT NULL DEFAULT '' COMMENT '仮登録：電話番号',
  req_memo     VARCHAR(255) NOT NULL DEFAULT '' COMMENT '仮登録：管理者への連絡',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  linked_at    DATETIME NULL COMMENT '紐付けた日時',
  approved_by  INT UNSIGNED NULL COMMENT '承認した管理者',
  UNIQUE KEY uq_line_user (line_user_id),
  UNIQUE KEY uq_line_app_user (user_id),
  CONSTRAINT fk_line_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='LINE連携';
