-- 初期ユーザー（初期パスワードはログインIDと同じ。ログイン後に変更してください）
-- auth_flg: 1=管理者(全権限) 2=予定確認のみ 3=予定作成のみ
SET NAMES utf8mb4;
UPDATE users SET name='管理者', password='$2y$10$eXTQxkcCbfUlF9Bheo6JkuHCtxarJ6GuYVYt/gxeP3GCjTEYkOzXG', auth_flg=1,
  department_id=(SELECT id FROM departments WHERE name='げんば帳サンプル株式会社' LIMIT 1) WHERE user_id='admin';
INSERT INTO users (user_id, name, password, auth_flg, department_id, schedule_flg)
SELECT 'mori', '森川 周二', '$2y$10$f0VtbP78J9cW6utUDUKZcOc52wlTh91z0hO3ZoQqlI9Whv7T2Ga.K', 1, (SELECT id FROM departments WHERE name='げんば帳サンプル株式会社' LIMIT 1), 1
WHERE NOT EXISTS (SELECT 1 FROM users WHERE user_id='mori');
