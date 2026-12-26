<?php
declare(strict_types=1);

// エラーを画面に表示して原因を特定できるように設定
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/inc/common.php';
require_once __DIR__ . '/inc/invoice_lib.php';
$u = require_admin();

// ▼ 明細の編集保存（請求書表示名・金額）。モーダルからのAjax(POST/JSON)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = ajax_input();
    if (($in['action'] ?? '') === 'save_line') {
        $sid    = (int) ($in['id'] ?? 0);
        $label  = trim((string) ($in['invoice_label'] ?? ''));
        $amount = $in['amount'] ?? '';
        if (mb_strlen($label) > 100) {
            fail('請求書表示名は100文字以内で入力してください。');
        }
        if (!is_numeric($amount) || (int) $amount != $amount || (int) $amount < 1 || (int) $amount > 2000000000) {
            fail('金額は1以上の整数で入力してください。（0にすると請求対象から外れます）');
        }
        db()->beginTransaction();
        $st = db()->prepare('SELECT id FROM schedules WHERE id = ?');
        $st->execute([$sid]);
        if (!$st->fetch()) {
            fail('スケジュールが見つかりません。', 404);
        }
        deny_if_invoiced($sid);
        db()->prepare('UPDATE schedules SET invoice_label = ?, amount = ?, updated_by = ? WHERE id = ?')
            ->execute([$label === '' ? null : $label, (int) $amount, me_id(), $sid]);
        db()->commit();
        json_out(['ok' => true, 'message' => '保存しました。']);
    }
    if (($in['action'] ?? '') === 'issue') {
        $ids = int_list($in['ids'] ?? []);
        $date = (string) ($in['issue_date'] ?? '');
        if (!$ids) {
            fail('請求する仕事を1つ以上選んでください。');
        }
        if (!valid_date($date)) {
            fail('発行日が正しくありません。');
        }
        $id = invoice_issue((int) ($in['customer_id'] ?? 0), $ids, $date, (int) ($in['total'] ?? 0), (int) me_id());
        json_out(['ok' => true, 'message' => '発行しました。', 'id' => $id]);
    }
    fail('不正なリクエストです。');
}

// 年月の取得（指定がない場合は当月）
$ym = $_GET['ym'] ?? date('Y-m');
if (!valid_ym($ym)) {
    $ym = date('Y-m');
}

// 顧客IDの取得
$customer_id = isset($_GET['customer_id']) ? (int)$_GET['customer_id'] : 0;

$start_date = $ym . '-01';
$end_date = date('Y-m-t', strtotime($start_date));

$customers = [];
$rows = [];
$company_hq = [];
$receipt_rows = [];
$db_error = '';

try {
    // 顧客一覧（請求できる仕事か、選んだ月に入金済の仕事がある顧客）
    $st_c = db()->prepare(
        "SELECT DISTINCT c.id, c.name
         FROM customers c
         JOIN schedules s ON s.customer_id = c.id
         WHERE s.amount > 0 AND s.work_date_end <= ?
           AND ((s.payment_status = 0 AND s.status = '2' AND s.invoice_id IS NULL AND s.work_date_end >= ?)
             OR (s.payment_status = 1 AND s.work_date_end >= ?))
         ORDER BY c.name ASC"
    );
    $st_c->execute([$end_date, billing_start(), $start_date]);
    $customers = $st_c->fetchAll();

    $company_hq = db()->query('SELECT * FROM company WHERE id = 1')->fetch() ?: [];

    if ($customer_id > 0) {
        $rows = invoice_candidates($customer_id, $start_date, $end_date);

        // 領収書：選んだ月の、入金済の仕事だけ
        $st = db()->prepare('SELECT ' . INVOICE_ROW_COLS . ", c.name AS customer_name
            FROM schedules s JOIN customers c ON c.id = s.customer_id
            WHERE s.customer_id = ? AND s.work_date_end BETWEEN ? AND ? AND s.amount > 0 AND s.payment_status = 1
            ORDER BY s.work_date_end, s.id");
        $st->execute([$customer_id, $start_date, $end_date]);
        $receipt_rows = $st->fetchAll();
    }
} catch (Throwable $e) {
    $db_error = $e->getMessage();
}

// ▼ 領収書PDF出力（A5横・コクヨ風：タイトル／宛名／中央に金額／左下に内訳／右下に自社情報）
if (isset($_GET['action']) && $_GET['action'] === 'receipt') {
  try {
    if ($customer_id <= 0 || empty($receipt_rows)) {
        echo 'この月に、入金済の仕事がありません。';
        exit;
    }
    $total = array_sum(array_map(fn($r) => (int) $r['amount'], $receipt_rows));
    $tax = invoice_tax($total);
    require_once __DIR__ . '/lib/tcpdf/tcpdf.php';

    $pdf = new TCPDF('L', 'mm', 'A5', true, 'UTF-8', false);
    $pdf->SetCreator('Genbacho');
    $pdf->SetTitle('領収書');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(0, 0, 0);
    $pdf->SetAutoPageBreak(false);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->AddPage();
    $font = 'kozgopromedium';

    // 外枠
    $pdf->SetLineWidth(0.4);
    $pdf->Rect(8, 8, 194, 132);
    $pdf->SetLineWidth(0.2);

    // タイトル
    $pdf->SetFont($font, 'B', 26);
    $pdf->SetXY(60, 14);
    $pdf->Cell(90, 14, '領　収　書', 0, 0, 'C');
    $pdf->Line(75, 29, 135, 29);
    $pdf->Line(75, 30, 135, 30);

    // 領収日（右上）
    $pdf->SetFont($font, '', 10);
    $pdf->SetXY(130, 16);
    $pdf->Cell(65, 6, date('Y年n月j日'), 0, 0, 'R');

    // 宛名
    $customer_name = $receipt_rows[0]['customer_name'] ?? '';
    $pdf->SetFont($font, 'B', 16);
    $pdf->SetXY(15, 36);
    $pdf->Cell(120, 10, $customer_name . '　様', 'B', 0, 'L');

    // 金額（中央）
    $pdf->SetFillColor(241, 243, 245);
    $pdf->SetFont($font, 'B', 12);
    $pdf->SetXY(15, 54);
    $pdf->Cell(25, 16, '金　額', 1, 0, 'C', true);
    $pdf->SetFont($font, 'B', 24);
    $pdf->SetXY(40, 54);
    $pdf->Cell(155, 16, '￥' . number_format($total) . ' -', 1, 0, 'C');

    // 但し書き
    $tadashi = count($receipt_rows) === 1
        ? invoice_summary($receipt_rows[0])
        : (int) substr($ym, 5, 2) . '月分 作業代金';
    $pdf->SetFont($font, '', 11);
    $pdf->SetXY(15, 76);
    $pdf->Cell(180, 7, '但し　' . $tadashi . ' として', 'B', 1, 'L', false, '', 1);
    $pdf->SetXY(15, 85);
    $pdf->Cell(180, 6, '上記正に領収いたしました。', 0, 0, 'L');

    // 内訳（左下）：請求書と同じく、合計（税込）とうち消費税
    $by = 104;
    $pdf->SetFont($font, 'B', 10);
    $pdf->SetXY(15, $by);
    $pdf->Cell(42, 8, '合計（10%対象・税込）', 1, 0, 'C', true);
    $pdf->Cell(32, 8, '￥' . number_format($total) . ' ', 1, 0, 'R');
    $pdf->SetFont($font, '', 10);
    $pdf->SetXY(15, $by + 8);
    $pdf->Cell(42, 8, 'うち消費税（10%）', 1, 0, 'C', true);
    $pdf->Cell(32, 8, '￥' . number_format($tax) . ' ', 1, 0, 'R');

    // 自社情報（右下）：ロゴ・会社名・登録番号・住所・角印
    $logo = __DIR__ . '/img/company_logo.jpg';
    if (file_exists($logo)) {
        $pdf->Image($logo, 118, 95, 35, 8, 'JPG', '', '', false, 300, '', false, false, 0, 'LB');
    }
    $pdf->SetFont($font, 'B', 13);
    $pdf->SetXY(118, 104);
    $pdf->Cell(62, 7, $company_hq['name'] ?? '', 0, 0, 'L', false, '', 1);

    $pdf->SetFont($font, '', 8.5);
    $cy = 112;
    if (!empty($company_hq['invoice_no'])) {
        $pdf->SetXY(118, $cy);
        $pdf->Cell(62, 4, '登録番号: ' . $company_hq['invoice_no'], 0, 0, 'L');
        $cy += 5;
    }
    $hq_addr = trim(($company_hq['address_1'] ?? '') . ' ' . ($company_hq['address_2'] ?? ''));
    if ($hq_addr !== '' || !empty($company_hq['zip_code'])) {
        $pdf->SetXY(118, $cy);
        $pdf->Cell(80, 4, '〒' . ($company_hq['zip_code'] ?? ''), 0, 0, 'L');
        $cy += 4;
        $pdf->SetXY(118, $cy);
        $pdf->Cell(80, 4, $hq_addr, 0, 0, 'L', false, '', 1);
        $cy += 5;
    }
    if (!empty($company_hq['tel'])) {
        $pdf->SetXY(118, $cy);
        $pdf->Cell(80, 4, 'TEL: ' . $company_hq['tel'], 0, 0, 'L');
    }

    // 角印（アルファ付きPNGはGD/Imagickが無い環境ではJPGで代用）
    $sealPng = __DIR__ . '/img/company.png';
    $sealJpg = __DIR__ . '/img/company.jpg';
    if (file_exists($sealPng) && (extension_loaded('gd') || extension_loaded('imagick'))) {
        $pdf->Image($sealPng, 170, 105, 18, 0, 'PNG');
    } elseif (file_exists($sealJpg)) {
        $pdf->Image($sealJpg, 170, 105, 16, 0, 'JPG');
    }

    if (ob_get_length()) {
        ob_end_clean();
    }
    $pdf->Output('receipt_' . $ym . '_' . $customer_id . '.pdf', 'I');
    exit;
  } catch (Throwable $e) {
      error_log('Receipt Generation Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine());
      header('Content-Type: text/plain; charset=utf-8');
      echo "PDF生成中にエラーが発生しました:\n" . $e->getMessage() . "\n";
      exit;
  }
}

// ▼ 請求書の下書きPDF（控えは残さない）
if (isset($_GET['action']) && $_GET['action'] === 'draft') {
    $ids  = int_list(explode(',', (string) ($_GET['ids'] ?? '')));
    $pick = array_values(array_filter($rows, fn($r) => in_array((int) $r['id'], $ids, true)));
    $date = (string) ($_GET['issue_date'] ?? '');
    if (!$pick || !valid_date($date)) {
        exit('請求する仕事と発行日を選んでください。');
    }
    $st = db()->prepare('SELECT name FROM customers WHERE id = ?');
    $st->execute([$customer_id]);
    $pdf = invoice_pdf($pick, (string) $st->fetchColumn(), $date, '');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="draft.pdf"');
    echo $pdf;
    exit;
}

// 通常画面表示（検索・プレビュー画面）
page_start('請求書・領収書発行', $u);
?>
<div class="wrap" style="max-width: 1200px; margin: 0 auto; padding: 0px;">
  <h1 class="page-title" style="margin-bottom: 20px;">請求書・領収書発行</h1>

  <?php if ($db_error !== ''): ?>
    <div style="margin-bottom: 20px; padding: 15px; background: #ffe6e6; border: 1px solid #ff4d4d; color: #cc0000; border-radius: 4px;">
      <strong>【データベースエラーが発生しました】</strong><br>
      <?= h($db_error) ?>
    </div>
  <?php endif; ?>

  <!-- 条件指定フォーム -->
  <form method="get" class="filter-form" style="margin-bottom: 20px; display: flex; align-items: center; gap: 15px; flex-wrap: wrap;">
    <div style="display: flex; align-items: center; gap: 5px;">
      <label for="ym" style="margin: 0; line-height: normal; width: 80px;">年月：</label>
      <input type="month" id="ym" name="ym" value="<?= h($ym) ?>" style="height: 36px; padding: 0 8px; font-size: 1rem; box-sizing: border-box; line-height: normal;">
    </div>
    
    <div style="display: flex; align-items: center; gap: 5px;">
      <label for="customer_id" style="margin: 0; line-height: normal; width: 80px;">お客様：</label>
      <select id="customer_id" name="customer_id" style="height: 36px; padding: 0 8px; font-size: 1rem; box-sizing: border-box; line-height: normal;">
        <option value="">-- 選択してください --</option>
        <?php foreach ($customers as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= $customer_id === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <button type="submit" class="btn" style="height: 36px; padding: 0 15px; box-sizing: border-box; cursor: pointer; line-height: normal;">表示</button>

    <?php if ($receipt_rows): ?>
      <a href="invoice.php?ym=<?= h($ym) ?>&customer_id=<?= $customer_id ?>&action=receipt" class="btn" target="_blank">領収書PDF（入金済 <?= count($receipt_rows) ?>件）</a>
    <?php endif; ?>
  </form>

  <?php if ($customer_id > 0): ?>
    <div class="toolbar">
      <label style="margin:0">発行日 <input type="date" id="issueDate" value="<?= h($end_date) ?>" style="width:auto;margin:0"></label>
      <span class="hint" style="margin:0"><?= h($end_date) ?> までに完了した、まだ請求していない仕事です。</span>
    </div>

    <!-- プレビュー一覧テーブル -->
    <div class="table-responsive">
      <table class="table" style="width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #bbb;">
        <thead>
          <tr style="background: #f1f3f5; text-align: left;">
            <th style="padding: 10px; border: 1px solid #bbb; width: 3em;">請求</th>
            <th style="padding: 10px; border: 1px solid #bbb; width: 15%;">作業日</th>
            <th style="padding: 10px; border: 1px solid #bbb; width: 50%;">摘要</th>
            <th style="padding: 10px; border: 1px solid #bbb; width: 20%; text-align: right;">金額（税込）</th>
            <th style="padding: 10px; border: 1px solid #bbb; width: 15%; text-align: center;">操作</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$rows): ?>
            <tr><td colspan="5" style="padding: 20px; text-align: center; border: 1px solid #bbb; color: #666;">請求できる仕事はありません。</td></tr>
          <?php else: ?>
            <?php foreach ($rows as $r): ?>
              <?php 
                $work_date_display = ($r['work_date'] !== $r['work_date_end'])
                    ? h($r['work_date']) . '<br>〜 ' . h($r['work_date_end'])
                    : h($r['work_date'] ?? '');
              ?>
              <tr>
                <td style="padding: 10px; border: 1px solid #bbb; text-align: center;">
                  <input type="checkbox" class="js-pick" value="<?= (int) $r['id'] ?>" data-amount="<?= (int) $r['amount'] ?>" aria-label="請求する"
                         style="width: 1.3rem; height: 1.3rem; margin: 0;"<?= (int) $r['payment_status'] === 0 ? ' checked' : '' ?>>
                </td>
                <td style="padding: 10px; border: 1px solid #bbb;"><?= $work_date_display ?>
                  <?php if ($r['work_date_end'] < $start_date): ?><span class="badge amber">先月以前</span><?php endif; ?></td>
                <td style="padding: 10px; border: 1px solid #bbb;"><?= h(invoice_summary($r)) ?>
                  <?php if ((int) $r['payment_status'] === 1): ?><span class="badge green">入金済</span><?php endif; ?></td>
                <td style="padding: 10px; border: 1px solid #bbb; text-align: right;">￥<?= number_format((int)($r['amount'] ?? 0)) ?></td>
                <td style="padding: 10px; border: 1px solid #bbb; text-align: center;">
                  <button type="button" class="btn js-edit-line" style="cursor: pointer; padding: 4px 12px;"
                          data-id="<?= (int)$r['id'] ?>"
                          data-label="<?= h((string)($r['invoice_label'] ?? '')) ?>"
                          data-placeholder="<?= h((string)($r['work_types_str'] ?? '作業費用')) ?>"
                          data-amount="<?= (int)$r['amount'] ?>">編集</button>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr style="background: #f9f9f9; font-weight: bold;">
              <td colspan="3" style="padding: 10px; border: 1px solid #bbb; text-align: right;">ご請求合計（10%対象・税込／<span id="pickCount"></span>件）</td>
              <td style="padding: 10px; border: 1px solid #bbb; text-align: right;">￥<span id="pickTotal"></span></td>
              <td style="border: 1px solid #bbb;"></td>
            </tr>
            <tr style="background: #f9f9f9;">
              <td colspan="3" style="padding: 10px; border: 1px solid #bbb; text-align: right;">うち消費税（10%）</td>
              <td style="padding: 10px; border: 1px solid #bbb; text-align: right;">￥<span id="pickTax"></span></td>
              <td style="border: 1px solid #bbb;"></td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ($rows): ?>
      <p class="alert" id="issueErr" role="alert" hidden></p>
      <div class="dlg-btns">
        <span class="spacer"></span>
        <button type="button" class="btn" id="btnDraft">下書きを見る</button>
        <button type="button" class="btn primary" id="btnIssue" data-customer="<?= $customer_id ?>" data-ym="<?= h($ym) ?>">請求書を発行</button>
      </div>
    <?php endif; ?>
  <?php else: ?>
    <p style="color: #666; padding: 20px; text-align: center; background: #fff; border: 1px solid #ddd; border-radius: 4px;">お客様を選択して「表示」ボタンを押してください。</p>
  <?php endif; ?>
</div>
<!-- 明細の編集モーダル -->
<dialog id="lineDlg" style="border: 1px solid #999; border-radius: 8px; padding: 20px; width: min(480px, 92vw);">
  <form id="lineForm" autocomplete="off">
    <h2 style="margin: 0 0 12px; font-size: 1.1rem;">請求明細の編集</h2>
    <input type="hidden" id="lineId">
    <label style="display: block; margin-bottom: 12px;">請求書表示名（摘要）
      <input type="text" id="lineLabel" maxlength="100" style="width: 100%; height: 36px; box-sizing: border-box; padding: 0 8px;">
      <small style="color: #666;">空欄にすると作業内容名（<span id="linePh"></span>）が表示されます。</small>
    </label>
    <label style="display: block; margin-bottom: 12px;">金額（税込・円）
      <input type="number" id="lineAmount" min="1" step="1" required style="width: 100%; height: 36px; box-sizing: border-box; padding: 0 8px; text-align: right;">
      <small style="color: #666;">スケジュールの金額が直接書き換わります（未入金管理等にも反映）。</small>
    </label>
    <p id="lineErr" style="color: #c00; margin: 0 0 8px; display: none;"></p>
    <div style="display: flex; justify-content: flex-end; gap: 8px;">
      <button type="button" class="btn" id="lineCancel" style="cursor: pointer;">キャンセル</button>
      <button type="submit" class="btn primary" style="cursor: pointer;">保存</button>
    </div>
  </form>
</dialog>
<script>
document.getElementById('ym').addEventListener('change', function() {
    this.form.submit();
});

(function () {
  const dlg = document.getElementById('lineDlg');
  if (!dlg) return;
  const $ = id => document.getElementById(id);
  const err = $('lineErr');
  document.querySelectorAll('.js-edit-line').forEach(btn => btn.addEventListener('click', () => {
    $('lineId').value = btn.dataset.id;
    $('lineLabel').value = btn.dataset.label;
    $('linePh').textContent = btn.dataset.placeholder;
    $('lineAmount').value = btn.dataset.amount;
    err.style.display = 'none';
    dlg.showModal();
  }));
  $('lineCancel').addEventListener('click', () => dlg.close());
  $('lineForm').addEventListener('submit', async e => {
    e.preventDefault();
    err.style.display = 'none';
    try {
      const res = await fetch('invoice.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name="csrf"]').content },
        body: JSON.stringify({
          action: 'save_line',
          id: Number($('lineId').value),
          invoice_label: $('lineLabel').value,
          amount: $('lineAmount').value
        })
      });
      const json = await res.json();
      if (!json.ok) throw new Error(json.message || '保存に失敗しました。');
      location.reload();
    } catch (ex) {
      err.textContent = ex.message;
      err.style.display = 'block';
    }
  });
})();
</script>
<?php
page_end('invoice.js');
