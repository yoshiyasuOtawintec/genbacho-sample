<?php
declare(strict_types=1);

// エラーを画面に表示して原因を特定できるように設定
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/inc/common.php';
require_once __DIR__ . '/inc/invoice_lib.php';
$u = require_admin();

// 年月の取得（指定がない場合は当月）
$ym =$_GET['ym'] ?? date('Y-m');
if (!valid_ym($ym)) {$ym = date('Y-m');
}

$start_date =$ym . '-01';
$end_date = date('Y-m-t', strtotime($start_date));

// 表示用の年月文字列
$ym_jp = date('Y年n月', strtotime($start_date)) . '時点';

$rows = [];$db_error = '';

try {
    // データベースから未入金データを取得（work_date_endで検索）
    $st = db()->prepare(
        "SELECT s.id, 
                s.work_date, 
                s.work_date_end, 
                s.amount, s.invoice_id, 
                COALESCE(s.payment_status, '0') AS payment_status, 
                s.payment_method_id,
                c.name as customer_name, 
                c.address_1, 
                c.address_2, 
                p.name as payment_method_name,
                (SELECT GROUP_CONCAT(wt.name SEPARATOR '、') FROM schedule_works swt JOIN work_types wt ON swt.work_id = wt.id WHERE swt.schedule_id = s.id) AS work_types_str
        FROM schedules s
        LEFT JOIN customers c ON s.customer_id = c.id
        LEFT JOIN payment_methods p ON s.payment_method_id = p.id
        WHERE s.customer_id IS NOT NULL
          AND s.work_date_end <= ? 
          AND (s.payment_status = '0' OR s.payment_status IS NULL OR s.payment_status = '')
        -- AND s.amount <> 0
        ORDER BY s.work_date_end ASC, s.id ASC"
    );
    $st->execute([$end_date]);
    $rows =$st->fetchAll();

    // 支払方法マスタの取得（モーダル内のセレクトボックス用）
    $st_pm = db()->query("SELECT id, name FROM payment_methods ORDER BY id ASC");
    $payment_methods =$st_pm->fetchAll();

} catch (Throwable $e) {
    $db_error =$e->getMessage();
}

// 合計と件数の計算
$total_amount = 0;
$total_count = count($rows);
foreach ($rows as$row) {
    $total_amount += (int)($row['amount'] ?? 0);
}

// PDF出力リクエストの処理
if (isset($_GET['action']) &&$_GET['action'] === 'pdf') {
    require_once __DIR__ . '/lib/tcpdf/tcpdf.php';
    
    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true, 'UTF-8', false);$pdf->SetCreator(PDF_CREATOR);
    $pdf->SetAuthor('げんば帳');$pdf->SetTitle('未入金管理表_' . $ym);$pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);$pdf->SetFont('kozgopromedium', '', 10);
    $pdf->AddPage();$html = '<h1 style="text-align:center; font-size:16pt;">未入金管理表 (' . h($ym_jp) . ')</h1>';
    $html .= '<p>未入金件数: ' . $total_count . '件 / 未入金合計: ￥' . number_format($total_amount) . '-</p>';$html .= '<table border="1" cellpadding="5" cellspacing="0" style="width:100%; font-size:9pt; border-collapse:collapse;">';
    $html .= '<tr style="background-color:#f2f2f2; font-weight:bold;">';
    $html .= '<th style="width:20%; border:1px solid #999; width: 120px;">作業日</th>';
    $html .= '<th style="width:40%; border:1px solid #999;">お客様・住所</th>';
    $html .= '<th style="width:20%; text-align:right; border:1px solid #999;">金額</th>';
    $html .= '<th style="width:20%; border:1px solid #999; width: 90px;">支払方法</th>';
    $html .= '</tr>';
    
    foreach ($rows as $r) {$address = trim(($r['address_1'] ?? '') . ' ' . ($r['address_2'] ?? ''));
        // work_dateとwork_date_endが異なる場合は範囲表示
        $work_date_display = ($r['work_date'] !==$r['work_date_end'])
            ? h($r['work_date']) . ' 〜 ' . h($r['work_date_end'])
            : h($r['work_date'] ?? '');$customer_address = '<b>' . h($r['customer_name'] ?? '（顧客なし）') . '</b>' . ($address !== '' ? '<br><span style="color:#666; font-size:8pt;">' . h($address) . '</span>' : '');

        $html .= '<tr>';$html .= '<td style="border:1px solid #999;">' . $work_date_display . '</td>';$html .= '<td style="border:1px solid #999;">' . $customer_address . '</td>';$html .= '<td style="text-align:right; border:1px solid #999;">￥' . number_format((int)($r['amount'] ?? 0)) . '</td>';$html .= '<td style="border:1px solid #999;">' . h($r['payment_method_name'] ?? '-') . '</td>';$html .= '</tr>';
    }
    $html .= '</table>';
    
    $pdf->writeHTML($html, true, false, true, false, '');
    $pdf->Output('unpaid_' .$ym . '.pdf', 'I');
    exit;
}

// 通常画面表示
page_start('未入金管理', $u);
?>
<div class="wrap" style="max-width: 1200px; margin: 0 auto; padding: 0px;">
  <h1 class="page-title" style="margin-bottom: 20px;">未入金管理</h1>

  <?php if ($db_error !== ''): ?>
    <div style="margin-bottom: 20px; padding: 15px; background: #ffe6e6; border: 1px solid #ff4d4d; color: #cc0000; border-radius: 4px;">
      <strong>【データベースエラーが発生しました】</strong><br>
      <?= h($db_error) ?><br>
      <small>※ データベースのテーブル構造やカラム名（例: amountやpayment_statusなど）に差異がある可能性があります。このエラー文言をお知らせください。</small>
    </div>
  <?php endif; ?>

  <!-- 条件指定フォーム -->
  <form method="get" class="filter-form" style="margin-bottom: 20px; display: flex; align-items: center; gap: 10px;">
    <div style="display: flex; align-items: center; gap: 5px;">
      <input type="month" id="ym" name="ym" value="<?= h($ym) ?>" style="height: 36px; padding: 0 8px; font-size: 1rem; box-sizing: border-box; line-height: normal; min-width: 150px;">
    </div>
    <button type="submit" class="btn" style="height: 36px; padding: 0 15px; box-sizing: border-box; cursor: pointer; line-height: normal;">表示</button>
    <a href="unpaid.php?ym=<?= h($ym) ?>&action=pdf" class="btn btn-secondary" target="_blank" style="display: inline-flex; align-items: center; height: 36px; padding: 0 15px; box-sizing: border-box; background: var(--navy); color: #fff; text-decoration: none; border-radius: 4px; line-height: normal;">PDF出力</a>
  </form>

  <!-- サマリー表示 -->
  <div class="summary-box" style="background: #f8f9fa; padding: 15px; border: 1px solid #dee2e6; border-radius: 4px; margin-bottom: 20px;">
    <div style="font-weight: bold; color: #555;">
      未入金件数：<strong><?= $total_count ?></strong> 件
    </div>
    <div style="font-weight: bold; color: #555;">
      未入金合計：<strong>￥<?= number_format($total_amount) ?></strong>
    </div>
  </div>

  <style>
    /* PC：従来どおりの表 ／ スマホ(700px以下)：カード表示 */
    .up-cards { display: none; }
    @media (max-width: 700px) {
      .up-table { display: none; }
      .up-cards { display: block; }
      .up-card { background: #fff; border: 1px solid #bbb; border-radius: 8px; padding: 12px 14px; margin-bottom: 12px; cursor: pointer; }
      .up-card .up-top { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
      .up-card .up-date { font-weight: 700; }
      .up-card .up-badge { margin-left: auto; font-size: .85rem; padding: 3px 12px; border-radius: 999px; background: #fdecea; color: #c62828; font-weight: 700; }
      .up-card .up-cust { font-size: 1.05rem; font-weight: 700; }
      .up-card .up-addr { color: #666; font-size: .88rem; margin-top: 2px; }
      .up-card dl { display: grid; grid-template-columns: 5.5em 1fr; gap: 4px 8px; margin: 10px 0 0; font-size: .92rem; }
      .up-card dt { color: #666; }
      .up-card dd { margin: 0; }
      .up-card .up-amount { font-size: 1.1rem; font-weight: 700; text-align: right; }
      .filter-form { flex-wrap: wrap; }
    }
  </style>

  <!-- 一覧テーブル（PC） -->
  <div class="table-responsive up-table">
    <table class="table" style="width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #bbb;">
      <thead>
        <tr style="background: #f1f3f5; text-align: left;">
          <th style="padding: 10px; border: 1px solid #bbb; width: 250px;">作業日</th>
          <th style="padding: 10px; border: 1px solid #bbb;">お客様・住所</th>
          <th style="padding: 10px; border: 1px solid #bbb; width: 120px; text-align: right;">金額</th>
          <th style="padding: 10px; border: 1px solid #bbb; width: 110px;">請求番号</th>
          <th style="padding: 10px; border: 1px solid #bbb; width: 120px;">支払方法</th>
          <th style="padding: 10px; border: 1px solid #bbb; width: 120px;">入金状況</th>
        </tr>
      </thead>

      <tbody id="unpaidList">
        <?php if (empty($rows)): ?>
          <tr><td colspan="6" style="padding: 20px; text-align: center; border: 1px solid #bbb; color: #666;">未入金データはありません。</td></tr>
        <?php else: ?>
          <?php foreach ($rows as$r): ?>
            <?php 
              $work_date_display = ($r['work_date'] !==$r['work_date_end'])
                  ? h($r['work_date']) . '<br>〜 ' . h($r['work_date_end'])
                  : h($r['work_date'] ?? '');
                  
              $address = trim(($r['address_1'] ?? '') . ' ' . ($r['address_2'] ?? ''));$customer_address = '<strong>' . h($r['customer_name'] ?? '（顧客なし）') . '</strong>' . ($address !== '' ? '<br><span style="color: #666; font-size: 0.9em;">' . h($address) . '</span>' : '');

              // モーダル用にJSONデータを仕込む
              $json_data = htmlspecialchars(json_encode([
                  'id' => (int)$r['id'],
                  'work_date' => $work_date_display,
                  'customer_name' => $r['customer_name'] ?? '（顧客なし）',
                  'address' => $address,
                  'work_types' => $r['work_types_str'] ?? '（顧客なし）',
                  'amount' => $r['amount'] !== null ? (int)$r['amount'] : null,
                  'invoice_no' => $r['invoice_id'] ? invoice_no((int)$r['invoice_id']) : '',
                  'payment_method_id' => (int)($r['payment_method_id'] ?? 0), 'payment_status' =>$r['payment_status'] ?? '0'
              ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
            ?>
            <tr class="unpaid-row" data-json="<?= $json_data ?>" style="cursor: pointer;">
              <td style="padding: 10px; border: 1px solid #bbb;"><?= $work_date_display ?></td>
              <td style="padding: 10px; border: 1px solid #bbb;"><?= $customer_address ?></td>
              <td style="padding: 10px; border: 1px solid #bbb; text-align: right;"><?= $r['amount'] !== null ? '￥' . number_format((int)$r['amount']) : '<span class="badge red">未入力</span>' ?></td>
              <td style="padding: 10px; border: 1px solid #bbb; white-space: nowrap;"><?= $r['invoice_id'] ? h(invoice_no((int)$r['invoice_id'])) : '-' ?></td>
              <td style="padding: 10px; border: 1px solid #bbb;"><?= h($r['payment_method_name'] ?? '-') ?></td>
              <td style="padding: 10px; border: 1px solid #bbb;">
                <button type="button" style="pointer-events: none; padding: 4px 10px; font-size: 0.85rem; background: #f8f9fa; border: 1px solid #ccc; border-radius: 4px; color: #333;">
                  <?= h(($r['payment_status'] === '1') ? '入金済' : '未入金') ?>
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
      
    </table>
  </div>

  <!-- 一覧カード（スマホ）：タップで同じ入金編集モーダルが開く -->
  <div class="up-cards">
    <?php if (empty($rows)): ?>
      <p style="padding: 20px; text-align: center; color: #666; background: #fff; border: 1px solid #bbb; border-radius: 8px;">未入金データはありません。</p>
    <?php else: ?>
      <?php foreach ($rows as $r): ?>
        <?php
          $c_date = ($r['work_date'] !== $r['work_date_end']) ? h($r['work_date']) . '<br>〜 ' . h($r['work_date_end']) : h($r['work_date'] ?? '');
          $c_addr = trim(($r['address_1'] ?? '') . ' ' . ($r['address_2'] ?? ''));
          $c_json = htmlspecialchars(json_encode([
              'id' => (int)$r['id'],
              'work_date' => $c_date,
              'customer_name' => $r['customer_name'] ?? '（顧客なし）',
              'address' => $c_addr,
              'work_types' => $r['work_types_str'] ?? '（顧客なし）',
              'amount' => $r['amount'] !== null ? (int)$r['amount'] : null,
                  'invoice_no' => $r['invoice_id'] ? invoice_no((int)$r['invoice_id']) : '',
              'payment_method_id' => (int)($r['payment_method_id'] ?? 0),
              'payment_status' => $r['payment_status'] ?? '0',
          ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
        ?>
        <article class="up-card unpaid-row" data-json="<?= $c_json ?>">
          <div class="up-top">
            <span class="up-date"><?= str_replace('<br>', ' ', $c_date) ?></span>
            <span class="up-badge"><?= h(($r['payment_status'] === '1') ? '入金済' : '未入金') ?></span>
          </div>
          <div class="up-cust"><?= h($r['customer_name'] ?? '（顧客なし）') ?></div>
          <?php if ($c_addr !== ''): ?><div class="up-addr"><?= h($c_addr) ?></div><?php endif; ?>
          <dl>
            <dt>作業内容</dt><dd><?= h($r['work_types_str'] ?? '-') ?></dd>
            <dt>支払方法</dt><dd><?= h($r['payment_method_name'] ?? '-') ?></dd>
            <dt>金額</dt><dd class="up-amount"><?= $r['amount'] !== null ? '￥' . number_format((int)$r['amount']) : '<span class="badge red">未入力</span>' ?></dd>
            <dt>請求番号</dt><dd><?= $r['invoice_id'] ? h(invoice_no((int)$r['invoice_id'])) : '-' ?></dd>
          </dl>
        </article>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</div>

<!-- 詳細・編集モーダル -->
<dialog id="unpaidDlg" class="big" style="max-width: 500px; padding: 20px; border-radius: 6px; border: 1px solid #ccc;">
  <form id="unpaidForm" autocomplete="off">
    <h2>入金・請求内容の確認</h2>
    
    <div style="margin-bottom: 15px;">
      <strong>作業日：</strong><span id="mWorkDate"></span>
    </div>
    <div style="margin-bottom: 15px;">
      <strong>お客様名・住所：</strong><br><span id="mCustomerAddress"></span>
    </div>
    <div style="margin-bottom: 15px;">
      <strong>作業内容：</strong><br><span id="mWorkTypes" style="color: #555;"></span>
    </div>

    <label style="display: block; margin-bottom: 15px;">
      <strong>金額（円）：</strong>
      <input type="number" id="mAmount" name="amount" min="0" style="width: 100%; padding: 6px; box-sizing: border-box; margin-top: 5px;">
      <small id="mAmountNote" style="color: #666;"></small>
    </label>

    <label style="display: block; margin-bottom: 15px;">
      <strong>支払方法：</strong>
      <select id="mPaymentMethod" name="payment_method_id" style="width: 100%; padding: 6px; box-sizing: border-box; margin-top: 5px;">
        <option value="0">-- 選択してください --</option>
        <?php foreach ($payment_methods as$pm): ?>
          <option value="<?= (int)$pm['id'] ?>"><?= h($pm['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>

    <label style="display: block; margin-bottom: 20px;">
      <strong>入金状況：</strong>
      <select id="mPaymentStatus" name="payment_status" style="width: 100%; padding: 6px; box-sizing: border-box; margin-top: 5px;">
        <option value="0">未入金</option>
        <option value="1">入金済</option>
      </select>
    </label>

    <p id="modalErr" style="color: red; margin-bottom: 10px;" hidden></p>

    <div style="display: flex; justify-content: flex-end; gap: 10px;">
      <button type="button" id="mCancel" class="btn" style="padding: 6px 15px; cursor: pointer;">キャンセル</button>
      <button type="submit" id="mSave" class="btn primary" style="padding: 6px 15px; cursor: pointer; background: var(--accent); color: #fff; border: none; border-radius: 4px;">保存する</button>
    </div>
  </form>
</dialog>

<script>
'use strict';
(() => {
  const dlg = document.getElementById('unpaidDlg');
  let currentId = null;

  // 行クリックでモーダルを開く
  document.querySelectorAll('.unpaid-row').forEach(tr => {
    tr.addEventListener('click', () => {
      const data = JSON.parse(tr.dataset.json);
      currentId = data.id;

      document.getElementById('mWorkDate').innerHTML = data.work_date;
      document.getElementById('mCustomerAddress').innerHTML = `<strong>${esc(data.customer_name)}</strong><br><span style="color:#666;">${esc(data.address)}</span>`;
      document.getElementById('mWorkTypes').textContent = data.work_types;
      document.getElementById('mAmount').value = data.amount ?? '';
      document.getElementById('mAmount').readOnly = data.invoice_no !== '';
      document.getElementById('mAmountNote').textContent = data.invoice_no !== ''
        ? `請求書 ${data.invoice_no} を発行済みのため、金額は変更できません。` : '0円にすると、請求しない仕事として扱います。';
      document.getElementById('mPaymentMethod').value = data.payment_method_id;
      document.getElementById('mPaymentStatus').value = data.payment_status;
      document.getElementById('modalErr').hidden = true;

      dlg.showModal();
    });
  });

  document.getElementById('mCancel').addEventListener('click', () => dlg.close());
  dlg.addEventListener('cancel', (e) => { e.preventDefault(); dlg.close(); });

  // 保存処理
  document.getElementById('unpaidForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const errEl = document.getElementById('modalErr');
    errEl.hidden = true;

    const payload = {
      action: 'update',
      id: currentId,
      amount: document.getElementById('mAmount').value,
      payment_method_id: document.getElementById('mPaymentMethod').value,
      payment_status: document.getElementById('mPaymentStatus').value
    };

    try {
      const res = await api('unpaid_api.php', payload);
      if (res.ok) {
        location.reload();
      } else {
        throw new Error(res.message || '更新に失敗しました。');
      }
    } catch (err) {
      errEl.textContent = err.message;
      errEl.hidden = false;
    }
  });
})();
</script>

<?php
page_end();