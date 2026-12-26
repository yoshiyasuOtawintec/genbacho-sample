<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/invoice_lib.php';

/**
 * 発行済み請求書
 *  GET          ... 一覧
 *  GET ?pdf=ID  ... 発行時に保存した控えのPDF（作り直さない）
 *  POST(JSON)   ... action = paid | void
 *  POST(フォーム) ... csv=1 ソロテク請求用CSV（連携版だけ）
 */
$u   = require_admin();
$pdo = db();

if (isset($_GET['pdf'])) {
    $id = (int) $_GET['pdf'];
    $st = $pdo->prepare('SELECT pdf_file FROM invoices WHERE id = ?');
    $st->execute([$id]);
    $f = (string) $st->fetchColumn();
    if ($f === '' || !is_file(invoice_path($f))) {
        http_response_code(404);
        exit('控えのPDFが見つかりません。');
    }
    header('Content-Type: application/pdf');
    header('Content-Length: ' . filesize(invoice_path($f)));
    header('Content-Disposition: inline; filename="' . invoice_no($id) . '.pdf"');
    header('Cache-Control: private, no-store');
    readfile(invoice_path($f));
    exit;
}

if (isset($_POST['csv'])) {
    check_csrf();
    $ids = int_list($_POST['ids'] ?? []);
    if (!solotech_on() || !$ids) {
        fail('CSVに出す請求書を選んでください。');
    }
    $csv = solotech_csv($ids);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="soloteku_' . date('Ymd_His') . '.csv"');
    echo $csv;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = ajax_input();
    $id = (int) ($in['id'] ?? 0);
    if (($in['action'] ?? '') === 'paid') {
        $pdo->prepare('UPDATE schedules SET payment_status = 1, updated_by = ? WHERE invoice_id = ?')->execute([$u['id'], $id]);
        json_out(['ok' => true, 'message' => '入金済にしました。']);
    }
    if (($in['action'] ?? '') === 'void') {
        invoice_void($id, str_in($in, 'reason', 255, '取り消しの理由', true), (int) $u['id']);
        json_out(['ok' => true, 'message' => '取り消しました。']);
    }
    fail('不正なリクエストです。');
}

$ym = valid_ym($_GET['ym'] ?? null) ? $_GET['ym'] : '';
// shortcut: 月を選ばないときは新しい順に200件まで。足りなくなったらページ送りを付ける
$st = $pdo->prepare(
    "SELECT i.*, COUNT(s.id) AS jobs, COALESCE(SUM(s.payment_status = 1), 0) AS paid
       FROM invoices i LEFT JOIN schedules s ON s.invoice_id = i.id
      WHERE ? = '' OR DATE_FORMAT(i.issue_date, '%Y-%m') = ?
      GROUP BY i.id ORDER BY i.id DESC LIMIT 200"
);
$st->execute([$ym, $ym]);
$rows   = $st->fetchAll();
$issued = (int) ($_GET['issued'] ?? 0);
$link   = solotech_on();
// ソロテク請求は取引先を名前で見分けるため、同じ名前の別のお客様がいると1つにまとまってしまう
$same   = $link ? $pdo->query('SELECT name FROM customers GROUP BY name HAVING COUNT(*) > 1')->fetchAll(PDO::FETCH_COLUMN) : [];
$same   = array_values(array_intersect($same, array_column($rows, 'customer_name')));

page_start('発行済み請求書', $u);
?>
<div class="toolbar">
  <h1 class="page-title">発行済み請求書</h1>
  <span class="spacer"></span>
  <a class="btn primary" href="invoice.php">請求書を発行する</a>
</div>
<?php if ($issued > 0): ?>
  <p class="okmsg" style="margin-bottom:.9rem">請求書 <?= h(invoice_no($issued)) ?> を発行しました。<a href="invoices.php?pdf=<?= $issued ?>" target="_blank">PDFを開く</a></p>
<?php endif; ?>
<form method="get" class="toolbar">
  <input type="month" name="ym" value="<?= h($ym) ?>" aria-label="発行月" style="width:auto;margin:0">
  <button type="submit" class="btn">表示</button>
  <a class="btn" href="invoices.php">条件クリア</a>
</form>
<p class="alert" id="invErr" role="alert" hidden></p>
<?php if ($link): ?>
  <form method="post" id="csvForm" class="toolbar">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <button type="submit" class="btn primary" name="csv" value="1">選んだ請求書をソロテク請求用CSVに出す</button>
    <span class="hint" style="margin:0">ソロテク請求の「書類」→「過去の書類を取り込む」→「CSV でまとめて取り込む」で読み込みます。</span>
  </form>
  <?php if ($same): ?>
    <p class="alert" style="margin:0 0 .9rem">同じ名前のお客様が複数います（<?= h(implode('、', $same)) ?>）。ソロテク請求では1つの取引先にまとまります。顧客マスタで名前を区別してから、請求書を発行してください。</p>
  <?php endif; ?>
<?php endif; ?>
<div class="table-wrap">
<table class="grid">
  <thead><tr><?= $link ? '<th>CSV</th>' : '' ?><th>番号</th><th>発行日</th><th>お客様</th><th style="text-align:right">金額（税込）</th><th>状態</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <?php $void = $r['voided_at'] !== null; $jobs = (int) $r['jobs']; $paid = (int) $r['paid']; ?>
    <tr data-id="<?= (int) $r['id'] ?>" data-no="<?= h(invoice_no((int) $r['id'])) ?>" data-paid="<?= $paid ?>" data-exported="<?= $link && $r['exported_at'] !== null ? 1 : 0 ?>">
      <?php if ($link): ?>
        <td><?php if (!$void): ?><input type="checkbox" name="ids[]" value="<?= (int) $r['id'] ?>" form="csvForm" aria-label="CSVに出す" style="width:1.3rem;height:1.3rem;margin:0"<?= $r['exported_at'] === null ? ' checked' : '' ?>><?php endif; ?>
          <?php if ($r['exported_at'] !== null): ?><span class="badge blue">出力済</span><?php endif; ?></td>
      <?php endif; ?>
      <td><?= h(invoice_no((int) $r['id'])) ?></td>
      <td><?= h($r['issue_date']) ?></td>
      <td><?= h($r['customer_name']) ?></td>
      <td class="num" style="text-align:right">¥<?= number_format((int) $r['total']) ?></td>
      <td>
        <?php if ($void): ?><span class="badge">取り消し</span> <small><?= h($r['void_reason']) ?></small>
        <?php elseif ($paid === $jobs): ?><span class="badge green">入金済</span>
        <?php elseif ($paid > 0): ?><span class="badge amber">一部入金済（<?= $paid ?>/<?= $jobs ?>件）</span>
        <?php else: ?><span class="badge red">未入金</span><?php endif; ?>
      </td>
      <td>
        <a class="btn small" href="invoices.php?pdf=<?= (int) $r['id'] ?>" target="_blank">PDF</a>
        <?php if (!$void): ?>
          <?php if ($paid < $jobs): ?><button type="button" class="btn small js-paid">入金済にする</button><?php endif; ?>
          <button type="button" class="btn small danger js-void">取り消す</button>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="<?= $link ? 7 : 6 ?>" class="empty">発行した請求書はありません</td></tr><?php endif; ?>
  </tbody>
</table>
</div>

<dialog id="voidDlg" aria-labelledby="voidTitle">
  <form id="voidForm" autocomplete="off">
    <h2 id="voidTitle"></h2>
    <p class="hint">控えは残ります。中の仕事は、もう一度請求できる状態に戻ります。</p>
    <p class="alert" id="voidPaid" hidden>入金済の仕事が含まれています。入金状況は変わりません。</p>
    <p class="alert" id="voidExported" hidden>ソロテク請求用CSVに出した請求書です。取り込み済みなら、ソロテク請求でも取り消してください。</p>
    <label>取り消しの理由 <input type="text" id="voidReason" maxlength="255" required></label>
    <p class="alert" id="voidErr" role="alert" hidden></p>
    <div class="dlg-btns">
      <span class="spacer"></span>
      <button type="button" class="btn" id="voidCancel">やめる</button>
      <button type="submit" class="btn danger">取り消す</button>
    </div>
  </form>
</dialog>
<?php page_end('invoices.js');
