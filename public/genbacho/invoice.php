<?php
declare(strict_types=1);

// エラーを画面に表示して原因を特定できるように設定
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/inc/common.php';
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
        $st = db()->prepare('SELECT id FROM schedules WHERE id = ?');
        $st->execute([$sid]);
        if (!$st->fetch()) {
            fail('スケジュールが見つかりません。', 404);
        }
        db()->prepare('UPDATE schedules SET invoice_label = ?, amount = ?, updated_by = ? WHERE id = ?')
            ->execute([$label === '' ? null : $label, (int) $amount, me_id(), $sid]);
        json_out(['ok' => true, 'message' => '保存しました。']);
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

// 発行日（yyyy年mm月dd日形式：対象月の末日をベース）
$invoice_date_str = date('Y年m月d日', strtotime($end_date));

$customers = [];
$rows = [];
$company_hq = [];
$company_branch = [];
$db_error = '';

try {
    // 顧客一覧の取得（セレクトボックス用）
    // $st_c = db()->query("SELECT id, name FROM customers ORDER BY name ASC");
    // $customers = $st_c->fetchAll();
    $st_c = db()->prepare(
        "SELECT DISTINCT c.id, c.name 
         FROM customers c 
         JOIN schedules s ON s.customer_id = c.id 
         WHERE s.work_date_end BETWEEN ? AND ? 
           AND s.amount <> 0 
         ORDER BY c.name ASC"
    );
    $st_c->execute([$start_date, $end_date]);
    $customers = $st_c->fetchAll();

    // 自社情報の取得（ID=1: 本社, ID=2: 事業所）
    $st_comp = db()->query("SELECT * FROM company WHERE id IN (1, 2)");
    $comps = $st_comp->fetchAll();
    foreach ($comps as $comp) {
        if ((int)$comp['id'] === 1) {
            $company_hq = $comp;
        } elseif ((int)$comp['id'] === 2) {
            $company_branch = $comp;
        }
    }

    // 顧客が選択されている場合、該当月のスケジュール（明細）を取得
    if ($customer_id > 0) {
        $st = db()->prepare(
            "SELECT s.id, 
                    s.work_date, 
                    s.work_date_end,
                    COALESCE(s.amount, 0) AS amount, 
                    s.invoice_label,
                    c.name as customer_name, 
                    c.address_1, 
                    c.address_2,
                    (SELECT GROUP_CONCAT(wt.name SEPARATOR '、') FROM schedule_works swt JOIN work_types wt ON swt.work_id = wt.id WHERE swt.schedule_id = s.id) AS work_types_str
            FROM schedules s
            LEFT JOIN customers c ON s.customer_id = c.id
            WHERE s.customer_id = ? 
              AND s.work_date_end BETWEEN ? AND ?
              AND s.amount <> 0
            ORDER BY s.work_date_end ASC, s.id ASC"
        );
        $st->execute([$customer_id, $start_date, $end_date]);
        $rows = $st->fetchAll();
    }
} catch (Throwable $e) {
    $db_error = $e->getMessage();
}

// 摘要：請求書表示名 → 作業内容名 → 「作業費用」 の優先順
foreach ($rows as &$row) {
    $row['summary'] = trim((string) ($row['invoice_label'] ?? '')) !== ''
        ? $row['invoice_label']
        : (!empty($row['work_types_str']) ? $row['work_types_str'] : '作業費用');
}
unset($row);

// 合計金額等の計算（登録金額はすべて税込。請求書1枚ごとに消費税を割り戻し、端数は切り捨て）
$total = 0;
foreach ($rows as $row) {
    $total += (int)($row['amount'] ?? 0);
}
$tax = intdiv($total * 10, 110);   // 内消費税(10%)
$subtotal = $total - $tax;          // 税抜小計

// ▼ 領収書PDF出力（A5横・コクヨ風：タイトル／宛名／中央に金額／左下に内訳／右下に自社情報）
if (isset($_GET['action']) && $_GET['action'] === 'receipt') {
  try {
    if ($customer_id <= 0 || empty($rows)) {
        echo '出力対象のデータが選択されていないか、明細が存在しません。';
        exit;
    }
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
    $customer_name = $rows[0]['customer_name'] ?? '';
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
    $tadashi = count($rows) === 1
        ? $rows[0]['summary']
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

// ▼ 請求書PDF出力リクエストの処理（FPDI ＋ 座標指定による描画）
if (isset($_GET['action']) && $_GET['action'] === 'pdf') {
  try {
    if ($customer_id <= 0 || empty($rows)) {
        echo '出力対象のデータが選択されていないか、明細が存在しません。';
        exit;
    }

    // FPDI / TCPDF の読み込み
    require_once __DIR__ . '/lib/tcpdf/tcpdf.php';
    require_once __DIR__ . '/lib/fpdi/src/autoload.php';

    $templatePath = __DIR__ . '/pdf/seikyu_base.pdf';

    $pdf = new \setasign\Fpdi\Tcpdf\Fpdi();
    $pdf->SetCreator('Genbacho');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(0, 0, 0);
    $pdf->SetAutoPageBreak(false);
    $pdf->SetTextColor(0, 0, 0);

    // テンプレートPDFの読み込み
    $pdf->setSourceFile($templatePath);
    $tplIdx = $pdf->importPage(1);

    $pdf->AddPage('P', 'A4');
    $pdf->useTemplate($tplIdx, 0, 0, 210);

    // フォント設定（小塚ゴシック）
    $pdf->SetFont('kozgopromedium', '', 12);

    // 1. 右上：発行日
    $pdf->SetXY(130, 15);
    $pdf->Cell(70, 5, '発行日：' . $invoice_date_str, 0, 0, 'R');

    // 2. 宛先（お客様名 ＋ 御中）
    $customer_name = $rows[0]['customer_name'] ?? '';
    $pdf->SetFont('kozgopromedium', 'B', 12);
    $pdf->SetXY(15, 28);
    $pdf->Cell(90, 6, $customer_name . ' 御中', 'B', 0, 'L');

    // 2-2. 挨拶文の追加
    $pdf->SetFont('kozgopromedium', '', 9);
    $pdf->SetXY(15, 36);
    $pdf->Cell(100, 5, '平素は格別のお引き立てを賜り、厚く御礼申し上げます。', 0, 1, 'L');
    $pdf->SetXY(15, 42);
    $pdf->Cell(100, 5, '下記の通りご請求申し上げます。', 0, 1, 'L');

    // 3. 発行元情報（自社）
    $pdf->SetFont('kozgopromedium', '', 8);
    $y = 23;
    $w = 60;

    // 会社LOGO
    $sealPath = __DIR__ . '/img/company_logo.jpg';
    if (file_exists($sealPath)) {
        $pdf->Image($sealPath, 135, 21, 35, 7, 'JPG', '', '', false, 300, '', false, false, 0, 'LB');
    }
    $y += 8;

    // 会社名
    $pdf->SetFont('kozgopromedium', 'B', 16);
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 5, $company_hq['name'] ?? '', 0, 0, 'L');
    $y += 8;

    // 登録番号
    $pdf->SetFont('kozgopromedium', '', 10);
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 4, '登録番号: ' . ($company_hq['invoice_no'] ?? ''), 0, 0, 'L');
    $y += 6;

    // 本社
    $hq_addr = trim(($company_hq['address_1'] ?? '') . ' ' . ($company_hq['address_2'] ?? ''));
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 4, '〒' . ($company_hq['zip_code'] ?? ''), 0, 0, 'L');
    $y += 4;
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 4, $hq_addr, 0, 0, 'L');
    $y += 6;

    // // 事業所
    // $branch_addr = trim(($company_branch['address_1'] ?? '') . ' ' . ($company_branch['address_2'] ?? ''));
    // $pdf->SetXY(122, $y);
    // $pdf->Cell(12, 4, '事業所', 0, 0, 'R');
    // $pdf->SetXY(135, $y);
    // $pdf->Cell($w, 4, '〒' . ($company_branch['zip_code'] ?? ''), 0, 0, 'L');
    // $y += 4;
    // $pdf->SetXY(135, $y);
    // $pdf->Cell($w, 4, $branch_addr, 0, 0, 'L');
    // $y += 5;

    // URL
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 4, ($company_hq['url'] ?? ''), 0, 0, 'L');
    $y += 5;

    // メアド
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 4, ($company_hq['mail'] ?? ''), 0, 0, 'L');

    // 社印（JPG画像をX・Y軸の座標で正確に配置）
    // TCPDFはアルファ付きPNGの処理にGD/Imagickが必要。無い環境ではJPGで代用する
    $sealPng = __DIR__ . '/img/company.png';
    $sealJpg = __DIR__ . '/img/company.jpg';
    if (file_exists($sealPng) && (extension_loaded('gd') || extension_loaded('imagick'))) {
        $pdf->Image($sealPng, 180, 23, 18, 0, 'PNG');
    } elseif (file_exists($sealJpg)) {
        $pdf->Image($sealJpg, 180, 23, 18, 0, 'JPG');
    }

    // 4. 請求金額合計ボックス（左寄せで描画）
    $pdf->SetFillColor(248, 249, 250);
    $pdf->SetFont('kozgopromedium', 'B', 12);
    $pdf->SetXY(15, 54);
    $pdf->Cell(100, 10, '  ご請求金額： ￥' . number_format($total) . ' -', 1, 0, 'L', true);

    // 5. 明細行の印字と罫線描画
    $pdf->SetFont('kozgopromedium', '', 9);
    $startY = 80;      // 明細の開始Y座標
    $rowHeight = 8;  // 1行あたりの高さ
    $tableWidth = 180; // テーブル全体の幅 (X:15 〜 X:195)
    
    // 明細ヘッダーの描画（背景と罫線）
    $pdf->SetFillColor(241, 243, 245);
    $pdf->Rect(15, $startY - 6, $tableWidth, 6, 'DF'); // ヘッダー背景・枠
    $pdf->SetFont('kozgopromedium', 'B', 9);
    $pdf->SetXY(15, $startY - 6);
    $pdf->Cell(25, 6, '作業日', 1, 0, 'C');
    $pdf->SetXY(40, $startY - 6);
    $pdf->Cell(115, 6, '項目', 1, 0, 'L');
    $pdf->SetXY(155, $startY - 6);
    $pdf->Cell(40, 6, '金額（税込）', 1, 0, 'R');

    $pdf->SetFont('kozgopromedium', '', 9);
    $currentY = $startY;

    foreach ($rows as $index => $r) {
        $currentY = $startY + ($index * $rowHeight);
        
        $work_date_display = ($r['work_date'] !== $r['work_date_end'])
            ? $r['work_date'] . "\n〜 " . $r['work_date_end']
            : ($r['work_date'] ?? '');
        
        // 各セルの罫線付き描画
        $pdf->SetXY(15, $currentY);

        if ($r['work_date'] !== $r['work_date_end']) {
            // 2行の場合：少し上側に開始日、下に終了日を配置
            $pdf->SetXY(15, $currentY + 0.4);
            $pdf->Cell(25, 3.5, $r['work_date'], 0, 0, 'L');
            
            $pdf->SetXY(15, $currentY + 3.9);
            $pdf->Cell(25, 3.5, '〜 ' . $r['work_date_end'], 0, 0, 'R');
            
            // 最後にセルの外枠だけを自分で描画する
            $pdf->Rect(15, $currentY, 25, $rowHeight);
        } else {
            // 1行の場合：中央付近に配置
            $pdf->SetXY(15, $currentY + 1.8);
            $pdf->Cell(25, 3.5, $r['work_date'], 0, 0, 'C');
            
            $pdf->Rect(15, $currentY, 25, $rowHeight);
        }
        // // $pdf->Cell(25, $rowHeight, $r['work_date'] ?? '', 1, 0, 'C');
        // $pdf->MultiCell(25, $rowHeight, $work_date_display, 1, 'C', false, 0);

        $summary = $r['summary'];
        $pdf->SetXY(40, $currentY);
        $pdf->Cell(115, $rowHeight, $summary, 1, 0, 'L');

        $pdf->SetXY(155, $currentY);
        $pdf->Cell(40, $rowHeight, '￥' . number_format((int)($r['amount'] ?? 0)), 1, 0, 'R');
    }

    // 6. 合計（税込）と、うち消費税（内税表示・罫線付き）
    $summaryY = $currentY + $rowHeight;

    $pdf->SetFont('kozgopromedium', 'B', 9);
    $pdf->SetXY(105, $summaryY);
    $pdf->Cell(50, 7, '合計（10%対象・税込）', 1, 0, 'R');
    $pdf->SetXY(155, $summaryY);
    $pdf->Cell(40, 7, '￥' . number_format($total), 1, 0, 'R');

    $summaryY += 7;
    $pdf->SetFont('kozgopromedium', '', 9);
    $pdf->SetXY(105, $summaryY);
    $pdf->Cell(50, 6, 'うち消費税（10%）', 1, 0, 'R');
    $pdf->SetXY(155, $summaryY);
    $pdf->Cell(40, 6, '￥' . number_format($tax), 1, 0, 'R');

    // 7. 振込先情報（1〜3まで対応し、登録されているものを枠で囲む）
    $bankLines = [];
    for ($i = 1; $i <= 3; $i++) {
        if (!empty($company_hq['bank_name_' . $i])) {
            $bankLines[] = trim(
                $company_hq['bank_name_' . $i] . ' ' .
                ($company_hq['bank_branch_' . $i] ?? '') . ' ' .
                ($company_hq['bank_type_' . $i] ?? '普通') . ' ' .
                ($company_hq['bank_account_' . $i] ?? '') . ' ' .
                ($company_hq['bank_holder_' . $i] ?? '')
            );
        }
    }

    if (!empty($bankLines)) {
        $pdf->SetFont('kozgopromedium', '', 12);
        $bankStr = "【お振込先】\n" . implode("\n", $bankLines);
        $pdf->SetXY(15, 248);
        $pdf->MultiCell(180, 35, $bankStr, 1, 'L', false, 0);
    }

    // PDF出力
    $pdf->Output('invoice_' . $ym . '_' . $customer_id . '.pdf', 'I');
    exit;
  } catch (Throwable $e) {
      error_log('PDF Generation Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine());
      
      header('Content-Type: text/plain; charset=utf-8');
      echo "PDF生成中にエラーが発生しました:\n";
      echo $e->getMessage() . "\n";
      echo "ファイル: " . $e->getFile() . " (" . $e->getLine() . "行目)\n";
      exit;
  }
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

    <?php if ($customer_id > 0 && !empty($rows)): ?>
      <a href="invoice.php?ym=<?= h($ym) ?>&customer_id=<?= $customer_id ?>&action=pdf" class="btn btn-secondary" target="_blank" style="display: inline-flex; align-items: center; height: 36px; padding: 0 15px; box-sizing: border-box; background: var(--navy); color: #fff; text-decoration: none; border-radius: 4px; line-height: normal;">請求書発行</a>
      <a href="invoice.php?ym=<?= h($ym) ?>&customer_id=<?= $customer_id ?>&action=receipt" class="btn btn-secondary" target="_blank" style="display: inline-flex; align-items: center; height: 36px; padding: 0 15px; box-sizing: border-box; background: var(--ok); color: #fff; text-decoration: none; border-radius: 4px; line-height: normal;">領収書発行</a>
    <?php endif; ?>
  </form>

  <?php if ($customer_id > 0): ?>
    <div class="summary-box">
      <div style="font-weight: bold; color: #555;">
        発行日: <?= h($invoice_date_str) ?>
      </div>
    </div>

    <!-- プレビュー一覧テーブル -->
    <div class="table-responsive">
      <table class="table" style="width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #bbb;">
        <thead>
          <tr style="background: #f1f3f5; text-align: left;">
            <th style="padding: 10px; border: 1px solid #bbb; width: 15%;">作業日</th>
            <th style="padding: 10px; border: 1px solid #bbb; width: 50%;">摘要</th>
            <th style="padding: 10px; border: 1px solid #bbb; width: 20%; text-align: right;">金額（税込）</th>
            <th style="padding: 10px; border: 1px solid #bbb; width: 15%; text-align: center;">操作</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($rows)): ?>
            <tr><td colspan="4" style="padding: 20px; text-align: center; border: 1px solid #bbb; color: #666;">指定された月の請求データはありません。</td></tr>
          <?php else: ?>
            <?php foreach ($rows as $r): ?>
              <?php 
                $work_date_display = ($r['work_date'] !== $r['work_date_end'])
                    ? h($r['work_date']) . '<br>〜 ' . h($r['work_date_end'])
                    : h($r['work_date'] ?? '');
              ?>
              <tr>
                <td style="padding: 10px; border: 1px solid #bbb;"><?= $work_date_display ?></td>
                <td style="padding: 10px; border: 1px solid #bbb;"><?= h($r['summary']) ?></td>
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
              <td colspan="2" style="padding: 10px; border: 1px solid #bbb; text-align: right;">ご請求合計（10%対象・税込／<?= count($rows) ?>件）</td>
              <td style="padding: 10px; border: 1px solid #bbb; text-align: right;">￥<?= number_format($total) ?></td>
              <td style="border: 1px solid #bbb;"></td>
            </tr>
            <tr style="background: #f9f9f9;">
              <td colspan="2" style="padding: 10px; border: 1px solid #bbb; text-align: right;">うち消費税（10%）</td>
              <td style="padding: 10px; border: 1px solid #bbb; text-align: right;">￥<?= number_format($tax) ?></td>
              <td style="border: 1px solid #bbb;"></td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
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
page_end();