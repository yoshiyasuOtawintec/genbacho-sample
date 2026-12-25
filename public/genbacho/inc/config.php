<?php
// ■ 本番：ここのDB_PASSを書き換えてからアップロードしてください。
// ■ Docker開発時：環境変数(docker-compose.yml)が優先されるので、このままでOKです。

define('DB_HOST', getenv('NIPPO_DB_HOST') ?: 'mysql80.lla-corp.sakura.ne.jp');
define('DB_NAME', getenv('NIPPO_DB_NAME') ?: 'lla-corp_anshin');
define('DB_USER', getenv('NIPPO_DB_USER') ?: 'lla-corp_anshin');
define('DB_PASS', getenv('NIPPO_DB_PASS') ?: 'Yoshizo0417');

// PDFライブラリ（genbacho/lib/tcpdf）
define('TCPDF_PATH', dirname(__DIR__) . '/lib/tcpdf/tcpdf.php');

// ■ LINEログイン
//   'off'  … LINEのボタン・画面を出さない（初期値）
//   'demo' … テスト用。LINEには接続せず、テスト用アカウントを選んで画面の流れを確認する
//            ※ 誰でもテスト用アカウントを選べるので、お客様の実データが入った環境では使わないこと
//   'live' … 本物のLINEに接続する（下のチャネルIDとチャネルシークレットが必要。設定手順は LINE設定手順.txt）
define('LINE_LOGIN_MODE', getenv('NIPPO_LINE_LOGIN') ?: 'off');
define('LINE_CHANNEL_ID', getenv('NIPPO_LINE_CHANNEL_ID') ?: '');
define('LINE_CHANNEL_SECRET', getenv('NIPPO_LINE_CHANNEL_SECRET') ?: '');   // 他人に見せない
// LINE Developers に登録したコールバックURL。空なら、開いているURLから自動で作る
//   例：https://create-muramatsu.com/genbacho/line_callback.php
define('LINE_CALLBACK_URL', getenv('NIPPO_LINE_CALLBACK_URL') ?: '');
