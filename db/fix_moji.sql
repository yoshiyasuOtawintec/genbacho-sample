SET NAMES utf8mb4;
UPDATE company SET name='げんば帳サンプル株式会社' WHERE id IN (1,2);
UPDATE departments SET name='げんば帳サンプル株式会社' WHERE id=1;
UPDATE users SET name='管理者' WHERE user_id='admin';
UPDATE users SET name='森川 周二' WHERE user_id='mori';
