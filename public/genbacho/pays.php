<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';

/**
 * 仕入請求管理（仕入先からの請求書の登録・一覧・支払管理）
 *  GET              ... 一覧画面
 *  GET ?file=ID     ... 添付ファイルの表示（ログイン済みのみ。実体は data/pays 配下でURL直アクセス不可）
 *  POST(multipart)  ... action = save | delete
 */
$u   = require_admin();
$pdo = db();

const PAY_MAX_FILE = 10 * 1024 * 1024; // 10MB
const PAY_EXTS     = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

function pay_dir(): string
{
    $d = APP_DIR . '/data/pays';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

function pay_unlink(?string $file): void
{
    if ($file && preg_match('/^[a-f0-9]{32}\.(pdf|jpg|png|webp)$/', $file)) {
        @unlink(pay_dir() . '/' . $file);
    }
}

/* ---------- 添付ファイルの表示 ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['file'])) {
    $st = $pdo->prepare('SELECT attachment, attachment_name FROM pays WHERE id = ?');
    $st->execute([(int) $_GET['file']]);
    $r = $st->fetch();
    $f = (string) ($r['attachment'] ?? '');
    $path = pay_dir() . '/' . $f;
    if (!preg_match('/^[a-f0-9]{32}\.(pdf|jpg|png|webp)$/', $f) || !is_file($path)) {
        http_response_code(404);
        exit;
    }
    $name = (string) ($r['attachment_name'] ?: $f);
    header('Content-Type: ' . PAY_EXTS[pathinfo($f, PATHINFO_EXTENSION)]);
    header('Content-Length: ' . filesize($path));
    header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($name));
    header('Cache-Control: private, max-age=3600');
    readfile($path);
    exit;
}

/* ---------- 登録・更新・削除 ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $in     = $_POST;
    $action = (string) ($in['action'] ?? '');
    $id     = (int) ($in['id'] ?? 0);
    $me     = (int) $u['id'];

    $old = null;
    if ($id > 0) {
        $st = $pdo->prepare('SELECT attachment FROM pays WHERE id = ?');
        $st->execute([$id]);
        $old = $st->fetch();
        if (!$old) {
            fail('データが見つかりません。');
        }
    }

    if ($action === 'delete') {
        if (!$old) {
            fail('削除するデータが指定されていません。');
        }
        $pdo->prepare('DELETE FROM pays WHERE id = ?')->execute([$id]);
        pay_unlink($old['attachment']);
        json_out(['ok' => true, 'message' => '削除しました。']);
    }

    if ($action !== 'save') {
        fail('不正なリクエストです。');
    }

    $invoiceDate = date_or_null($in['invoice_date'] ?? '', '請求日付');
    if ($invoiceDate === null) {
        fail('請求日付を入力してください。');
    }
    $payDate = date_or_null($in['pay_date'] ?? '', '支払日付');
    $amount  = money_or_null($in['amount'] ?? '', '支払金額');
    if ($amount === null) {
        fail('支払金額を入力してください。');
    }

    // 顧客：既存を選択 or 新規登録（新規は保存と同時に顧客マスタへ登録）
    $c = customer_fields($in, 'c_', true);
    $cidRaw = (string) ($in['customer_id'] ?? '');
    if ($cidRaw === 'new') {
        $cid = customer_insert($c);
    } else {
        $cid = (int) $cidRaw;
        $chk = $pdo->prepare('SELECT 1 FROM customers WHERE id = ?');
        $chk->execute([$cid]);
        if ($cid <= 0 || !$chk->fetchColumn()) {
            fail('顧客を選択してください。');
        }
    }

    // 添付ファイル
    $attachment     = $old['attachment'] ?? null;
    $attachmentName = null;
    $newFile        = null;
    $f = $_FILES['file'] ?? null;
    if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($f['error'] !== UPLOAD_ERR_OK) {
            fail('ファイルをアップロードできませんでした。サイズが大きすぎる可能性があります。');
        }
        if ($f['size'] > PAY_MAX_FILE) {
            fail('添付ファイルは10MB以内にしてください。');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        $ext  = array_search($mime, PAY_EXTS, true);
        if ($ext === false) {
            fail('添付できるのは PDF / JPEG / PNG / WebP のファイルです。');
        }
        $newFile = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], pay_dir() . '/' . $newFile)) {
            fail('ファイルを保存できませんでした。');
        }
        $attachment     = $newFile;
        $attachmentName = mb_substr(basename((string) $f['name']), 0, 255);
    } elseif (!empty($in['remove_file'])) {
        $attachment = null;
    }

    $vals = [
        $invoiceDate, $cid, $c['name'], $c['zip_code'], $c['address_1'], $c['address_2'], $c['tel'], $c['mail'],
        $c['bank_name'], $c['bank_branch'], $c['bank_account_type'], $c['bank_account_no'],
        $amount, $payDate,
    ];
    if ($id > 0) {
        // 添付名：新規ファイルなら更新、変更なしなら据え置き、削除なら NULL
        $nameSql = $newFile !== null ? ', attachment_name = ?' : ($attachment === null ? ', attachment_name = NULL' : '');
        $params  = [...$vals, $attachment];
        if ($newFile !== null) {
            $params[] = $attachmentName;
        }
        $params[] = $me;
        $params[] = $id;
        $pdo->prepare(
            'UPDATE pays SET invoice_date=?, customer_id=?, customer_name=?, zip_code=?, address_1=?, address_2=?, tel=?, mail=?,
                    bank_name=?, bank_branch=?, bank_account_type=?, bank_account_no=?, amount=?, pay_date=?,
                    attachment=?' . $nameSql . ', updated_by=? WHERE id=?'
        )->execute($params);
        if (($old['attachment'] ?? null) !== $attachment) {
            pay_unlink($old['attachment']);
        }
        json_out(['ok' => true, 'message' => '更新しました。']);
    }

    $pdo->prepare(
        'INSERT INTO pays (invoice_date, customer_id, customer_name, zip_code, address_1, address_2, tel, mail,
                bank_name, bank_branch, bank_account_type, bank_account_no, amount, pay_date,
                attachment, attachment_name, create_by, updated_by)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([...$vals, $attachment, $attachmentName, $me, $me]);
    json_out(['ok' => true, 'message' => '登録しました。']);
}

/* ---------- 一覧 ---------- */
$ym = $_GET['ym'] ?? '';
if ($ym !== '' && !valid_ym($ym)) {
    $ym = '';
}
$status = $_GET['status'] ?? '';          // '' = すべて / unpaid = 未払い / paid = 支払済
if (!in_array($status, ['', 'unpaid', 'paid'], true)) {
    $status = '';
}

$where = [];
$args  = [];
if ($ym !== '') {
    $where[] = 'invoice_date BETWEEN ? AND ?';
    $args[]  = $ym . '-01';
    $args[]  = date('Y-m-t', strtotime($ym . '-01'));
}
if ($status === 'unpaid') {
    $where[] = 'pay_date IS NULL';
} elseif ($status === 'paid') {
    $where[] = 'pay_date IS NOT NULL';
}
$st = $pdo->prepare(
    'SELECT * FROM pays' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY invoice_date DESC, id DESC'
);
$st->execute($args);
$rows = $st->fetchAll();

$total = $unpaidTotal = $unpaidCount = 0;
foreach ($rows as $r) {
    $total += (int) $r['amount'];
    if ($r['pay_date'] === null) {
        $unpaidTotal += (int) $r['amount'];
        $unpaidCount++;
    }
}

page_start('仕入請求管理', $u);
?>
<div class="toolbar">
  <h1 class="page-title">仕入請求管理</h1>
  <span class="spacer"></span>
  <button type="button" class="btn primary" id="pNew">追加</button>
</div>

<form method="get" class="toolbar" id="pFilter">
  <input type="month" name="ym" value="<?= h($ym) ?>" aria-label="請求月" style="width:auto;margin:0">
  <select name="status" aria-label="支払状況" style="width:auto;margin:0">
    <option value="">すべて</option>
    <option value="unpaid"<?= $status === 'unpaid' ? ' selected' : '' ?>>未払い</option>
    <option value="paid"<?= $status === 'paid' ? ' selected' : '' ?>>支払済</option>
  </select>
  <button type="submit" class="btn">表示</button>
  <a class="btn" href="pays.php">条件クリア</a>
</form>

<p class="hint" style="margin:0 0 .7rem">
  <?= count($rows) ?>件 ／ 請求合計 ¥<?= number_format($total) ?> ／ 未払い <?= $unpaidCount ?>件 ¥<?= number_format($unpaidTotal) ?>
</p>

<div class="table-wrap">
<table class="grid" id="pGrid">
  <thead><tr>
    <th>請求日付</th><th>顧客名</th><th style="text-align:right">支払金額</th><th>支払日付</th><th>添付</th><th></th>
  </tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr data-row="<?= h(json_encode($r, JSON_UNESCAPED_UNICODE)) ?>">
      <td><?= h($r['invoice_date']) ?></td>
      <td><?= h($r['customer_name']) ?></td>
      <td class="num" style="text-align:right">¥<?= number_format((int) $r['amount']) ?></td>
      <td><?= $r['pay_date'] === null ? '<span class="badge red">未払い</span>' : h($r['pay_date']) ?></td>
      <td><?php if ($r['attachment']): ?><a href="pays.php?file=<?= (int) $r['id'] ?>" target="_blank" rel="noopener"><?= h($r['attachment_name'] ?: '表示') ?></a><?php endif; ?></td>
      <td><button type="button" class="btn small edit">編集</button></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?>
    <tr><td colspan="6" class="empty">該当する請求がありません</td></tr>
  <?php endif; ?>
  </tbody>
</table>
</div>

<dialog id="pDlg" class="big" aria-labelledby="pdTitle">
  <form id="pForm" autocomplete="off">
    <h2 id="pdTitle"></h2>
    <input type="text" tabindex="-1" aria-hidden="true" style="opacity:0; position:absolute; pointer-events:none;">

    <!-- <div class="row2">
      <label>請求日付 <span class="badge red">必須</span> <input type="date" id="pInvoiceDate" required></label>
      <label>支払日付 <input type="date" id="pPayDate"></label>
    </div> -->
    <label>請求日付 <span class="badge red">必須</span> <input type="date" id="pInvoiceDate" style="max-width: 200px;" required></label>
    <label>支払日付 <input type="date" id="pPayDate" style="max-width: 200px;"></label>
    <p class="hint">支払日付が空欄の間は「未払い」として扱います。</p>

    <label>顧客（仕入先） <span class="badge red">必須</span>
      <select id="pCust" required></select>
    </label>

    <div id="pNewCust" hidden>
      <label>顧客名 <input type="text" id="c_name" maxlength="100"></label>
      <div class="row2">
        <label>郵便番号 <input type="text" id="c_zip_code" maxlength="10" inputmode="numeric"></label>
        <label>電話番号 <input type="tel" id="c_tel" maxlength="20" inputmode="tel"></label>
      </div>
      <label>住所1 <input type="text" id="c_address_1" maxlength="255"></label>
      <label>住所2（建物名など） <input type="text" id="c_address_2" maxlength="255"></label>
      <label>メールアドレス <input type="email" id="c_mail" maxlength="255"></label>
      <p class="hint">新規の仕入先は、保存と同時に顧客マスタへ登録されます。</p>
    </div>

    <div id="pBank" hidden>
      <p class="sec">振込先</p>
      <div id="pBankView">
        <p id="pBankText" style="margin:.4rem 0"></p>
        <button type="button" class="btn small" id="pBankChange">振込先を変更する</button>
        <p class="hint">顧客マスタに登録された振込先です。今回だけ別の口座の場合に変更してください。</p>
      </div>
      <div id="pBankEdit" hidden>
        <div class="row2">
          <label>銀行名 <input type="text" id="c_bank_name" maxlength="100"></label>
          <label>銀行支店 <input type="text" id="c_bank_branch" maxlength="100"></label>
        </div>
        <div class="row2">
          <label>口座種類
            <select id="c_bank_account_type">
              <option value="">選択してください</option>
              <option>普通</option><option>当座</option><option>貯蓄</option><option>その他</option>
            </select>
          </label>
          <label>口座番号 <input type="text" id="c_bank_account_no" maxlength="20" inputmode="numeric"></label>
        </div>
        <button type="button" class="btn small" id="pBankReset" style="margin-top:.6rem">マスタの振込先に戻す</button>
        <p class="hint" id="pBankHint">この請求だけの振込先として保存されます（顧客マスタは変更されません）。</p>
      </div>
    </div>

    <p class="sec">金額・添付</p>
    <label>支払金額（円） <span class="badge red">必須</span>
      <input type="number" id="pAmount" min="0" max="99999999" inputmode="numeric" required>
    </label>
    <label>添付ファイル（請求書など・PDF/JPEG/PNG/WebP・10MBまで）
      <input type="file" id="pFile" accept="application/pdf,image/jpeg,image/png,image/webp">
    </label>
    <div id="pCurFile" hidden>
      <p class="hint">現在の添付：<a id="pCurLink" href="#" target="_blank" rel="noopener"></a></p>
      <label style="display:flex;gap:.5rem;align-items:center"><input type="checkbox" id="pRemoveFile" style="width:auto;margin:0"> 添付ファイルを削除する</label>
    </div>

    <p class="alert" id="pErr" role="alert" hidden></p>
    <div class="dlg-btns sticky">
      <button type="button" class="btn danger" id="pDelete">削除</button>
      <span class="spacer"></span>
      <button type="button" class="btn" id="pCancel">キャンセル</button>
      <button type="submit" class="btn primary" id="pSave">保存</button>
    </div>
  </form>
</dialog>

<script type="application/json" id="boot"><?= json_embed(['customers' => master_customers(true)]) ?></script>
<?php page_end('pays.js'); ?>
