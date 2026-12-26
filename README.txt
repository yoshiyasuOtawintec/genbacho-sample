げんば帳 開発環境 (Docker)
=====================================================
■ 起動（docker-compose.yml のあるフォルダで）
    docker compose up -d --build

■ アクセス先
  業務管理    http://localhost:72/genbacho/login.php   （admin / admin  または  mori / mori）
  phpMyAdmin  http://localhost:772/                  （root / rootpass  または  lla-corp_anshin / Yoshizo0417）

■ DB初期化（db/init の SQL は番号順に、初回起動時だけ自動実行されます）
  01_schema → 02_schema_v2 → 03_department → 04_weather → 05_pays → 06_schedule_period
  → 07_schedule_results → 08_invoice_label → 09_company → 10_seed_users(admin / mori)
  → 11_schedule_customer_nullable → 12_line_login
  → 13_invoices(請求書の控え) → 14_invoice_export(ソロテク請求との連携)
  やり直し: docker compose down -v  →  docker compose up -d --build

■ 公開先への配置（DBは今までのものをそのまま使う）
  公開URL： https://create-muramatsu.com/genbacho/login.php
  1. public/genbacho フォルダだけを、サーバーの anshin-nippo と同じ場所にアップロードする
     ※ public/index.html と public/.htaccess はDocker用。サーバーには上げない（ドメインのトップページに影響するため）
  2. サーバーの anshin-nippo/data にある photos と pays を、genbacho/data にコピーする（登録済みの写真・添付）
  3. LINEログインを使うなら、phpMyAdmin で db/init/12_line_login.sql だけを実行する
     ※ 01〜11 は実行しない（09_company.sql は会社情報を消して作り直すため）
  4. 次のURLが403(禁止)になることを確認:  /genbacho/inc/config.php ／ /genbacho/data/
  5. 動作を確認できたら、サーバーの anshin-nippo を外す（同じDBを使っているので、残すと両方から書き込める）
  ※ 請求書などに出る社名はDBの値です。今は旧社名のままなので、変えるときは phpMyAdmin で実行:
       UPDATE company SET name='新しい社名' WHERE id IN (1,2);
     所属名は、画面の「マスタ → 所属マスタ」で変更できます。

  空のDBに新しく作る場合だけ、db/init の 01〜14 を番号順に実行する（初期パスワードはログインIDと同じ。必ず変更）

■ 会社情報（請求書・日報PDFに出ます）
  company テーブル(id=1)の郵便番号・住所・電話・メール・URL・インボイス番号・振込先を入力してください。
  現在は仮の社名「げんば帳サンプル株式会社」だけが入っています。社印を入れる場合は genbacho/img/company.png を置いてください。
  請求書・領収書・日報PDFに会社ロゴを入れる場合は genbacho/img/company_logo.jpg を置いてください（なければ社名だけ印字）。
  ※ genbacho/img/logo.png は「げんば帳」の製品ロゴで、画面にだけ出ます。

■ 請求書の発行と控え（帳票 → 請求漏れチェック ／ 請求書・領収書発行 ／ 発行済み請求書）
  今動いている環境に入れるとき（この順番で行う。SQLより先にファイルを上げると画面がエラーになります）
    1. DBと genbacho/data をバックアップする
    2. phpMyAdmin で db/init/13_invoices.sql、14_invoice_export.sql の順に実行する（既存データは変わりません。01〜12 は実行しない）
    3. ファイルをアップロードする（サーバーの config.php と data フォルダは上書きしない）
       ※ config.php は変更しなくても動く。途中から使い始める会社で、過去の仕事を「未請求」に出したくないときだけ、
          define('BILLING_START', '2027-04-01'); のように使い始める日を1行足す
  ・発行した請求書のPDFは genbacho/data/invoices に保存されます。バックアップは、DBとこのフォルダの両方が必要です。
  ・ソロテク請求と連携するとき
      config.php の BILLING_MODE を 'solotech' にする（行がなければ追加）。
      請求書はげんば帳で発行し、「発行済み請求書」で出したCSVを、ソロテク請求の「過去の書類を取り込む」で読み込む。
      取り込んだ書類はPDFが作られず、メールでも送れない（お客様に渡すのは、げんば帳のPDF）。
      支払期日と入金日はCSVに入らないので、必要ならソロテク請求で入れる。
      1件でも取り込み済みの番号があると全体が取り込まれないので、「出力済」のものは選ばない。
  ・テスト（開発用DBだけで実行）：php tests/invoice_test.php http://localhost:72/genbacho/

■ LINEログイン（off / demo / live の3つを切り替え）
  ・live … 本物のLINEに接続します。手順は LINE設定手順.txt
  ・demo … LINEには接続せず、テスト用アカウントで流れを確認します。Dockerの初期値です。
    誰でもテスト用LINEを選んでログインできるため、お客様の実データが入った環境では使わないでください。
  ・off  … LINEのボタンを出しません。サーバーに置いたときの初期値です（genbacho/inc/config.php）。
  ・前からあるDBで使うときは db/init/12_line_login.sql だけを実行してください（既存データは変わりません）。
  ・試し方（demo）
      仮登録    ログイン画面 → LINEでログイン → テスト 一郎 → はじめて使う → 入力
                → admin でログイン → マスタ → ユーザーマスタ → 承認へ
      紐付け    LINEでログイン → テスト 花子 → ログインIDを持っている → 今のIDとパスワードを入力
      ログイン中の紐付け・解除    画面右上の名前を押す

■ LINE通知（genbacho/inc/cron_notify.php）
  未設定です。使う場合は環境変数 NIPPO_LINE_TOKEN / NIPPO_LINE_GROUP を設定してください。

■ メモ
  ・作業内容マスタの初期値は汎用(訪問/打合せ/作業/その他)にしてあります。業務に合わせて画面から変更してください。
  ・LLA向けの操作マニュアル(manual/)は含めていません。
