<?php
declare(strict_types=1);

// エラーを画面に表示して原因を特定できるように設定
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/inc/common.php';
$u = require_admin();

// 年月の取得（指定がない場合は当月）
$ym = $_GET['ym'] ?? date('Y-m');
if (!valid_ym($ym)) {
    $ym = date('Y-m');
}

$start_date = $ym . '-01';
$end_date = date('Y-m-t', strtotime($start_date));

// 表示用の年月文字列
$ym_jp = date('Y年n月', strtotime($start_date));

$db_error = '';

// ▼ Ajaxによる schedule_results の保存処理
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_result_ajax') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $schedule_id = (int)($_POST['schedule_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $contents = trim($_POST['contents'] ?? '');
        $result_message = trim($_POST['result_message'] ?? '');
        $user_message = trim($_POST['user_message'] ?? '');

        if ($schedule_id > 0) {
            $st = db()->prepare(
                "INSERT INTO schedule_results (schedule_id, title, contents, result_message, user_message) 
                 VALUES (?, ?, ?, ?, ?) 
                 ON DUPLICATE KEY UPDATE 
                 title = VALUES(title), 
                 contents = VALUES(contents), 
                 result_message = VALUES(result_message), 
                 user_message = VALUES(user_message),
                 updated_at = NOW()"
            );
            $st->execute([$schedule_id, $title, $contents, $result_message, $user_message]);
            echo json_encode(['ok' => true]);
            exit;
        }
        echo json_encode(['ok' => false, 'message' => '無効なIDです。']);
        exit;
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
        exit;
    }
}

$rows = [];

try {
    $st = db()->prepare(
        "SELECT s.id, 
                s.work_date, 
                s.work_date_end,
                s.start_time, 
                s.end_time, 
                COALESCE(s.amount, 0) AS amount, 
                s.status,
                c.name as customer_name, 
                c.address_1, 
                c.address_2,
                w.name AS weather_name,
                sr.title AS res_title,
                sr.contents AS res_contents,
                sr.result_message AS res_result_message,
                sr.user_message AS res_user_message,
                (SELECT GROUP_CONCAT(u.name SEPARATOR '、') FROM schedule_users su JOIN users u ON su.user_id = u.id WHERE su.schedule_id = s.id) AS workers,
                (SELECT GROUP_CONCAT(wt.name SEPARATOR '、') FROM schedule_works swt JOIN work_types wt ON swt.work_id = wt.id WHERE swt.schedule_id = s.id) AS work_types_str
         FROM schedules s
         LEFT JOIN customers c ON s.customer_id = c.id
         LEFT JOIN weathers w ON w.id = s.weather_id
         LEFT JOIN schedule_results sr ON sr.schedule_id = s.id
         WHERE s.work_date_end BETWEEN ? AND ?
         ORDER BY s.work_date_end ASC, s.id ASC"
    );
    $st->execute([$start_date, $end_date]);
    $rows = $st->fetchAll();
} catch (Throwable $e) {
    $db_error = $e->getMessage();
}

// 集計計算
// 売上は「完了」した仕事だけ。まだ終わっていない仕事の金額は「未完了」として分けて出す
$total_sales = 0;
$done_count = 0;
$done_minutes = 0;
$open_sales = 0;
$open_count = 0;
$total_count = count($rows);
$total_minutes = 0;

foreach ($rows as $r) {
    $m = work_minutes($r['start_time'] ?? null, $r['end_time'] ?? null) ?? 0;
    $total_minutes += $m;
    if ($r['status'] === '2') {
        $total_sales += (int)$r['amount'];
        $done_count++;
        $done_minutes += $m;
    } else {
        $open_sales += (int)$r['amount'];
        $open_count++;
    }
}

// 平均単価・時間単価も、完了した仕事だけで計算する
$avg_unit_price = $done_count > 0 ? (int)round($total_sales / $done_count) : 0;
$hourly_rate = $done_minutes > 0 ? (int)round($total_sales / ($done_minutes / 60)) : 0;

// 一括PDF出力リクエストの処理（一覧全体の一括PDF）
if (isset($_GET['action']) && $_GET['action'] === 'pdf') {
    require_once __DIR__ . '/lib/tcpdf/tcpdf.php';
    
    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true, 'UTF-8', false);
    $pdf->SetCreator('Genbacho');
    $pdf->SetAuthor('げんば帳');
    $pdf->SetTitle('作業日報管理_' . $ym);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(10, 15, 10);
    $pdf->SetAutoPageBreak(true, 15);
    $pdf->SetTextColor(0, 0, 0);

    $pdf->AddPage('P', 'A4');
    $pdf->SetFont('kozgopromedium', '', 9);

    // 1. タイトル
    $pdf->SetFont('kozgopromedium', 'B', 14);
    $pdf->SetXY(10, 15);
    $pdf->Cell(190, 8, '作業日報管理 (' . $ym_jp . ')', 0, 1, 'C');
    
    // 2. サマリー表
    // 横罫線は各行で描画し、縦罫線は最後に1回ずつ描画して重複を防ぐ
    $startY = 28;
    $rowH = 7;
    $tableX = 15;
    $tableBottomY = $startY + ($rowH * 3);
    $pdf->SetFillColor(241, 243, 245);

    // 当月売上（完了） ＆ 未完了
    $pdf->SetFont('kozgopromedium', 'B', 9);
    $pdf->SetXY(10, $startY);
    $pdf->Cell(35, $rowH, ' 当月売上（完了）', 'TB', 0, 'L', true);
    $pdf->SetFont('kozgopromedium', '', 9);
    $pdf->SetXY(40, $startY);
    $pdf->Cell(65, $rowH, '￥' . number_format($total_sales) . '（' . $done_count . '件） ', 'TB', 0, 'R');

    $pdf->SetFont('kozgopromedium', 'B', 9);
    $pdf->SetXY(105, $startY);
    $pdf->Cell(35, $rowH, ' 未完了', 'TB', 0, 'L', true);
    $pdf->SetFont('kozgopromedium', '', 9);
    $pdf->SetXY(135, $startY);
    $pdf->Cell(65, $rowH, '￥' . number_format($open_sales) . '（' . $open_count . '件） ', 'TB', 1, 'R');

    // 作業件数 ＆ 作業時間
    $startY += $rowH;
    $pdf->SetFont('kozgopromedium', 'B', 9);
    $pdf->SetXY(10, $startY);
    $pdf->Cell(35, $rowH, ' 作業件数', 'TB', 0, 'L', true);
    $pdf->SetFont('kozgopromedium', '', 9);
    $pdf->SetXY(40, $startY);
    $pdf->Cell(65, $rowH, number_format($total_count) . ' 件 ', 'TB', 0, 'R');
    
    $pdf->SetFont('kozgopromedium', 'B', 9);
    $pdf->SetXY(105, $startY);
    $pdf->Cell(35, $rowH, ' 作業時間', 'TB', 0, 'L', true);
    $pdf->SetFont('kozgopromedium', '', 9);
    $pdf->SetXY(135, $startY);
    $pdf->Cell(65, $rowH, fmt_minutes($total_minutes) . ' ', 'TB', 1, 'R');

    // 平均単価 ＆ 時間単価
    $startY += $rowH;
    $pdf->SetFont('kozgopromedium', 'B', 9);
    $pdf->SetXY(10, $startY);
    $pdf->Cell(35, $rowH, ' 平均単価（完了分）', 'TB', 0, 'L', true);
    $pdf->SetFont('kozgopromedium', '', 9);
    $pdf->SetXY(40, $startY);
    $pdf->Cell(65, $rowH, '￥' . number_format($avg_unit_price) . ' ', 'TB', 0, 'R');
    
    $pdf->SetFont('kozgopromedium', 'B', 9);
    $pdf->SetXY(105, $startY);
    $pdf->Cell(35, $rowH, ' 時間単価（完了分）', 'TB', 0, 'L', true);
    $pdf->SetFont('kozgopromedium', '', 9);
    $pdf->SetXY(135, $startY);
    $pdf->Cell(65, $rowH, '￥' . number_format($hourly_rate) . ' ', 'TB', 1, 'R');

    // 縦罫線
    $pdf->Line(10,  $startY - ($rowH * 2), 10,  $tableBottomY);
    $pdf->Line(45,  28,                    45,  28 + $rowH);
    $pdf->Line(105, 28,                    105, $tableBottomY);
    $pdf->Line(45,  28 + $rowH,            45,  $tableBottomY);
    $pdf->Line(140, 28,                    140, $tableBottomY);
    $pdf->Line(200, 28,                    200, $tableBottomY);

    // 3. 明細テーブルのヘッダー
    $startY += 12;
    $pdf->SetFont('kozgopromedium', 'B', 8);
    $pdf->SetFillColor(241, 243, 245);

    $colWidths = [22, 24, 56, 32, 16, 20, 10, 10]; // 合計 190mm
    $headers = ['作業日', '作業者', 'お客様・住所', '作業内容', '天気', '金額', '開始', '終了'];

    // ヘッダーは各セルの左右を描き、上下線はセルごとに接する形で描画
    $pdf->SetXY(10, $startY);
    foreach ($headers as $i => $h_text) {
        $align = ($i === 5) ? 'R' : 'C';
        $border = ($i === count($headers) - 1) ? 'LTRB' : 'LTB';
        $pdf->Cell($colWidths[$i], 7, $h_text, $border, 0, $align, true);
    }
    $pdf->Ln();

    // 4. 各明細行の出力
    // 各行の高さを全列で統一し、縦罫線と下罫線を分けて描画することで
    // 隣接行の上下罫線が二重になって太く見えるのを防ぐ。
    $pdf->SetFont('kozgopromedium', '', 8);
    foreach ($rows as $r) {
        $work_date_str = ($r['work_date'] !== $r['work_date_end'])
            ? $r['work_date'] . "\n〜" . $r['work_date_end']
            : ($r['work_date'] ?? '');
        $workers_str = str_replace('、', "\n", $r['workers'] ?? '-');
        $address = trim(($r['address_1'] ?? '') . ' ' . ($r['address_2'] ?? ''));
        $cust_str = ($r['customer_name'] ?? '（顧客なし）') . ($address !== '' ? "\n" . $address : '');
        $work_type_str = $r['work_types_str'] ?? '-';
        $weather_str = $r['weather_name'] ?? '';
        $amount_str = '￥' . number_format((int)($r['amount'] ?? 0)) . ($r['status'] !== '2' ? "\n未完了" : '');
        $start_str = hm($r['start_time'] ?? null);
        $end_str = hm($r['end_time'] ?? null);

        // 各列の必要高さを算出し、行内で最大の高さに統一
        $h1 = $pdf->getStringHeight($colWidths[0], $work_date_str);
        $h2 = $pdf->getStringHeight($colWidths[1], $workers_str);
        $h3 = $pdf->getStringHeight($colWidths[2], $cust_str);
        $h4 = $pdf->getStringHeight($colWidths[3], $work_type_str);
        $h5 = $pdf->getStringHeight($colWidths[4], $weather_str);
        $h6 = $pdf->getStringHeight($colWidths[5], $amount_str);
        $h7 = $pdf->getStringHeight($colWidths[6], $start_str);
        $h8 = $pdf->getStringHeight($colWidths[7], $end_str);
        $rowH_item = max($h1, $h2, $h3, $h4, $h5, $h6, $h7, $h8, 8);

        // 改ページ判定
        if ($pdf->GetY() + $rowH_item > 275) {
            $pdf->AddPage('P', 'A4');
            $pdf->SetFont('kozgopromedium', 'B', 8);
            $pdf->SetXY(10, 15);
            foreach ($headers as $i => $h_text) {
                $align = ($i === 5) ? 'R' : 'C';
                $border = ($i === count($headers) - 1) ? 'LTRB' : 'LTB';
                $pdf->Cell($colWidths[$i], 7, $h_text, $border, 0, $align, true);
            }
            $pdf->Ln();
            $pdf->SetFont('kozgopromedium', '', 8);
        }

        $currentX = 10;
        $currentY = $pdf->GetY();

        // MultiCellでは縦罫線のみ描画。最終列だけ右端も描画する。
        $pdf->SetXY($currentX, $currentY);
        $pdf->MultiCell($colWidths[0], $rowH_item, $work_date_str, 'L', 'C', false, 0);
        $currentX += $colWidths[0];

        $pdf->SetXY($currentX, $currentY);
        $pdf->MultiCell($colWidths[1], $rowH_item, $workers_str, 'L', 'C', false, 0);
        $currentX += $colWidths[1];

        $pdf->SetXY($currentX, $currentY);
        $pdf->MultiCell($colWidths[2], $rowH_item, $cust_str, 'L', 'L', false, 0);
        $currentX += $colWidths[2];

        $pdf->SetXY($currentX, $currentY);
        $pdf->MultiCell($colWidths[3], $rowH_item, $work_type_str, 'L', 'L', false, 0);
        $currentX += $colWidths[3];

        $pdf->SetXY($currentX, $currentY);
        $pdf->MultiCell($colWidths[4], $rowH_item, $weather_str, 'L', 'C', false, 0);
        $currentX += $colWidths[4];

        $pdf->SetXY($currentX, $currentY);
        $pdf->MultiCell($colWidths[5], $rowH_item, $amount_str, 'L', 'R', false, 0);
        $currentX += $colWidths[5];

        $pdf->SetXY($currentX, $currentY);
        $pdf->MultiCell($colWidths[6], $rowH_item, $start_str, 'L', 'C', false, 0);
        $currentX += $colWidths[6];

        $pdf->SetXY($currentX, $currentY);
        $pdf->MultiCell($colWidths[7], $rowH_item, $end_str, 'LR', 'C', false, 0);

        // 行の下罫線は、行全体に対して1回だけ描画
        $pdf->Line(10, $currentY + $rowH_item, 200, $currentY + $rowH_item);
        $pdf->SetXY(10, $currentY + $rowH_item);
    }
    
    $pdf->Output('nippo_report_' . $ym . '.pdf', 'I');
    exit;
}

// 作業報告書単体PDF出力（サンプルPDFデザイン・画像保存先・配色に完全準拠）
if (isset($_GET['action']) && $_GET['action'] === 'pdf_report') {
  try {
    $schedule_id = (int)($_GET['schedule_id'] ?? 0);
    
    $st = db()->prepare(
        "SELECT s.*, c.name as customer_name, c.address_1, c.address_2,
                sr.title AS res_title, sr.contents AS res_contents, sr.result_message AS res_result_message, sr.user_message AS res_user_message,
                (SELECT GROUP_CONCAT(wt.name SEPARATOR '、') FROM schedule_works swt JOIN work_types wt ON swt.work_id = wt.id WHERE swt.schedule_id = s.id) AS work_types_str
         FROM schedules s
         LEFT JOIN customers c ON s.customer_id = c.id
         LEFT JOIN schedule_results sr ON sr.schedule_id = s.id
         WHERE s.id = ?"
    );
    $st->execute([$schedule_id]);
    $rep = $st->fetch();

    if (!$rep) {
        echo '出力対象のデータが存在しません。';
        exit;
    }

    require_once __DIR__ . '/lib/tcpdf/tcpdf.php';
    require_once __DIR__ . '/lib/fpdi/src/autoload.php';

    $pdf = new \setasign\Fpdi\Tcpdf\Fpdi();
    $pdf->SetCreator('Genbacho');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(0, 0, 0);
    $pdf->SetAutoPageBreak(false);
    $pdf->SetTextColor(0, 0, 0);

    // --- 1ページ目：基本情報・作業概要・作業内容・報告内容・お客様へ ---
    $pdf->AddPage('P', 'A4');
    $pdf->SetFont('kozgopromedium', '', 10);

    // 1. 右上：ロゴ (img/company_logo.jpg) と 会社名 (company id=1のname)
    // 1. 自社情報の取得（ID=1: 本社, ID=2: 事業所）
    $st_comp = db()->query("SELECT * FROM company WHERE id IN (1, 2)");
    $comps = $st_comp->fetchAll();
    $company_hq = [];
    $company_branch = [];
    foreach ($comps as $comp) {
        if ((int)$comp['id'] === 1) {
            $company_hq = $comp;
        } elseif ((int)$comp['id'] === 2) {
            $company_branch = $comp;
        }
    }

    // 2. PDF上の描画処理（座標指定）
    $pdf->SetFont('kozgopromedium', '', 8);
    $y = 10;
    $w = 60;

    // 会社ロゴ
    $sealPath = __DIR__ . '/img/company_logo.jpg';
    if (file_exists($sealPath)) {
        $pdf->Image($sealPath, 125, $y, 25, 8, 'JPG', '', '', false, 300, '', false, false, 0, 'LB');
    }

    // 会社名
    $pdf->SetFont('kozgopromedium', '', 16);
    $pdf->SetXY(152, $y);
    $pdf->Cell($w, 5, $company_hq['name'] ?? '', 0, 0, 'L');
    $y += 8;

    // 本社
    $pdf->SetFont('kozgopromedium', '', 10);
    $hq_addr = trim(($company_hq['address_1'] ?? '') . ' ' . ($company_hq['address_2'] ?? ''));
    $pdf->SetXY(122, $y);
    $pdf->Cell(12, 4, '本社', 0, 0, 'R');
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 4, '〒' . ($company_hq['zip_code'] ?? ''), 0, 0, 'L');
    $y += 4;
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 4, $hq_addr, 0, 0, 'L');
    $y += 6;

    // 事業所
    $branch_addr = trim(($company_branch['address_1'] ?? '') . ' ' . ($company_branch['address_2'] ?? ''));
    $pdf->SetXY(122, $y);
    $pdf->Cell(12, 4, '事業所', 0, 0, 'R');
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 4, '〒' . ($company_branch['zip_code'] ?? ''), 0, 0, 'L');
    $y += 4;
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 4, $branch_addr, 0, 0, 'L');
    $y += 5;

    // URL
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 4, ($company_hq['url'] ?? ''), 0, 0, 'L');
    $y += 5;

    // メアド
    $pdf->SetXY(135, $y);
    $pdf->Cell($w, 4, ($company_hq['mail'] ?? ''), 0, 0, 'L');

    // 2. タイトル「作業報告書」
    $pdf->SetFont('kozgopromedium', 'B', 25);
    $pdf->SetXY(15, 20);
    $pdf->Cell(100, 8, '作業報告書', 0, 1, 'L');

    // 3. 基本情報ブロック
    $startY = 50;
    $rowH = 8;
    $pdf->SetFillColor(241, 243, 245);
    
    // お客様名
    $pdf->SetFont('kozgopromedium', 'B', 10);
    $pdf->SetXY(15, $startY);
    $pdf->Cell(30, $rowH, 'お客様名', 1, 0, 'C', true);
    $pdf->SetFont('kozgopromedium', '', 10);
    $pdf->SetXY(45, $startY);
    $pdf->Cell(150, $rowH, ' ' . (!empty($rep['customer_name']) ? $rep['customer_name'] . ' 様' : '（顧客なし）'), 1, 0, 'L');

    // 作業日
    $work_date_str = ($rep['work_date'] !== $rep['work_date_end'])
        ? $rep['work_date'] . ' 〜 ' . $rep['work_date_end']
        : ($rep['work_date'] ?? '');
    $startY += $rowH;
    $pdf->SetFont('kozgopromedium', 'B', 10);
    $pdf->SetXY(15, $startY);
    $pdf->Cell(30, $rowH, '作業日', 1, 0, 'C', true);
    $pdf->SetFont('kozgopromedium', '', 10);
    $pdf->SetXY(45, $startY);
    $pdf->Cell(150, $rowH, ' ' . $work_date_str, 1, 0, 'L');

    // 作業内容
    $startY += $rowH;
    $pdf->SetFont('kozgopromedium', 'B', 10);
    $pdf->SetXY(15, $startY);
    $pdf->Cell(30, $rowH, '作業内容', 1, 0, 'C', true);
    $pdf->SetFont('kozgopromedium', '', 10);
    $pdf->SetXY(45, $startY);
    $pdf->Cell(150, $rowH, ' ' . ($rep['work_types_str'] ?? '-'), 1, 0, 'L');

    // 作成会社
    $startY += $rowH;
    $pdf->SetFont('kozgopromedium', 'B', 10);
    $pdf->SetXY(15, $startY);
    $pdf->Cell(30, $rowH, '作成会社', 1, 0, 'C', true);
    $pdf->SetFont('kozgopromedium', '', 10);
    $pdf->SetXY(45, $startY);
    $pdf->Cell(150, $rowH, ' ' . ($company_hq['name'] ?? ''), 1, 0, 'L');

    // 4. 詳細テキスト欄（タイトル背景：赤、文字：白）
    $currentY = $startY + 15;
    $sections = [
        '■ 作業概要' => $rep['res_title'] ?? '',
        '■ 作業内容' => $rep['res_contents'] ?? '',
        '■ 報告内容' => $rep['res_result_message'] ?? '',
        '■ お客様へ' => $rep['res_user_message'] ?? ''
    ];

    foreach ($sections as $heading => $text) {
        if (!empty($text)) {
            // タイトル行：背景赤、文字白
            $pdf->SetFillColor(217, 83, 79); // 赤色背景
            $pdf->SetTextColor(255, 255, 255); // 白色文字
            $pdf->SetFont('kozgopromedium', 'B', 10);
            $pdf->SetXY(15, $currentY);
            $pdf->Cell(180, 6, ' ' . $heading, 1, 1, 'L', true);
            
            // テキスト部分：文字黒に戻す
            $pdf->SetTextColor(0, 0, 0);
            $currentY += 8;

            $pdf->SetFont('kozgopromedium', '', 10);
            $pdf->SetXY(15, $currentY);
            $pdf->MultiCell(180, 5, $text, 0, 'L');
            $currentY += $pdf->getStringHeight(180, $text) + 8;
        }
    }

    // --- 2ページ目以降：写真記録 ---
    $pics = [$rep['pic_1'] ?? '', $rep['pic_2'] ?? '', $rep['pic_3'] ?? '', $rep['pic_4'] ?? '', $rep['pic_5'] ?? ''];
    $has_pics = array_filter($pics);

    if (!empty($has_pics)) {
        $pdf->AddPage('P', 'A4');
        
        // 【 写真記録 】のタイトル行：背景赤、文字白
        $pdf->SetFillColor(217, 83, 79); // 赤色背景
        $pdf->SetTextColor(255, 255, 255); // 白色文字
        $pdf->SetFont('kozgopromedium', 'B', 11);
        $pdf->SetXY(15, 15);
        $pdf->Cell(180, 8, ' ■ 写真記録', 1, 1, 'L', true);
        
        // 文字色を黒に戻す
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('kozgopromedium', '', 10);

        $imgY = 30;
        foreach ($pics as $index => $pic_val) {
            if (empty($pic_val)) continue;
            $n = $index + 1;
            
            $photo_path = __DIR__ . '/data/photos/' . $pic_val;

            if (file_exists($photo_path)) {
                if ($imgY > 220) {
                    $pdf->AddPage('P', 'A4');
                    $imgY = 20;
                }

                $pdf->SetFont('kozgopromedium', 'B', 10);
                $pdf->SetXY(15, $imgY);
                $pdf->Cell(180, 6, '写真 ' . $n, 0, 1, 'L');
                
                $pdf->Image($photo_path, 15, $imgY + 6, 80, 0, 'JPG');
                $imgY += 75;
            }
        }
    }

    $pdf->Output('work_report_' . $schedule_id . '.pdf', 'I');
    exit;

  } catch (Throwable $e) {
      error_log('PDF Generation Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine());
      header('Content-Type: text/plain; charset=utf-8');
      echo "PDF生成中にエラーが発生しました:\n" . $e->getMessage();
      exit;
  }
}

// 通常画面表示
page_start('作業日報管理', $u);
?>
<div class="wrap" style="max-width: 2200px; margin: 0 auto; padding: 0px;">
  <h1 class="page-title" style="margin-bottom: 20px;">作業日報管理</h1>

  <?php if ($db_error !== ''): ?>
    <div style="margin-bottom: 20px; padding: 15px; background: #ffe6e6; border: 1px solid #ff4d4d; color: #cc0000; border-radius: 4px;">
      <strong>【データベースエラーが発生しました】</strong><br>
      <?= h($db_error) ?>
    </div>
  <?php endif; ?>

  <!-- 条件指定フォーム -->
  <form method="get" class="filter-form" style="margin-bottom: 20px; display: flex; align-items: center; gap: 10px;">
    <div style="display: flex; align-items: center; gap: 5px;">
      <input type="month" id="ym" name="ym" value="<?= h($ym) ?>" style="height: 36px; padding: 0 8px; font-size: 1rem; box-sizing: border-box; line-height: normal;">
    </div>
    <button type="submit" class="btn" style="height: 36px; padding: 0 15px; box-sizing: border-box; cursor: pointer; line-height: normal;">表示</button>
    <a href="nippo_report.php?ym=<?= h($ym) ?>&action=pdf" class="btn btn-secondary" target="_blank" style="display: inline-flex; align-items: center; height: 36px; padding: 0 15px; box-sizing: border-box; background: var(--navy); color: #fff; text-decoration: none; border-radius: 4px; line-height: normal;">PDF出力</a>
  </form>

  <style>
    /* PC：従来どおりの表 ／ スマホ(700px以下)：カード表示 */
    .nr-cards { display: none; }
    @media (max-width: 700px) {
      .nr-table { display: none; }
      .nr-cards { display: block; }
      .nr-card { background: #fff; border: 1px solid #bbb; border-radius: 8px; padding: 12px 14px; margin-bottom: 12px; }
      .nr-card .nr-top { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 6px; }
      .nr-card .nr-date { font-weight: 700; }
      .nr-card .nr-weather { margin-left: auto; font-size: .85rem; padding: 2px 10px; border-radius: 999px; background: var(--tint); color: var(--navy); }
      .nr-card .nr-cust { font-size: 1.05rem; font-weight: 700; }
      .nr-card .nr-addr { color: #666; font-size: .88rem; margin-top: 2px; }
      .nr-card dl { display: grid; grid-template-columns: 5.5em 1fr; gap: 4px 8px; margin: 10px 0; font-size: .92rem; }
      .nr-card dt { color: #666; }
      .nr-card dd { margin: 0; }
      .nr-card .nr-amount { font-size: 1.1rem; font-weight: 700; text-align: right; }
      .nr-card .report-open-btn { display: block; width: 100%; padding: 10px 0 !important; font-size: 1rem !important; border-radius: 6px !important; }
      .nr-sum { background: #f9f9f9; border: 1px solid #bbb; border-radius: 8px; padding: 10px 14px; }
      .nr-sum dl { display: grid; grid-template-columns: 1fr auto; gap: 6px 10px; margin: 0; font-weight: 700; }
      .nr-sum dd { margin: 0; text-align: right; }
      .filter-form { flex-wrap: wrap; }
    }
  </style>

  <!-- 一覧テーブル（PC） -->
  <div class="table-responsive nr-table">
    <table class="table" style="width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #bbb;">
      <thead>
        <tr style="background: #f1f3f5; text-align: left;">
          <th style="padding: 10px; border: 1px solid #bbb; width: 100px; text-align: center;">操作</th>
          <th style="padding: 10px; border: 1px solid #bbb; width: 140px;">作業日</th>
          <th style="padding: 10px; border: 1px solid #bbb;">作業者</th>
          <th style="padding: 10px; border: 1px solid #bbb;">お客様・住所</th>
          <th style="padding: 10px; border: 1px solid #bbb;">作業内容</th>
          <th style="padding: 10px; border: 1px solid #bbb;">天気</th>
          <th style="padding: 10px; border: 1px solid #bbb;">金額</th>
          <th style="padding: 10px; border: 1px solid #bbb;">開始時間</th>
          <th style="padding: 10px; border: 1px solid #bbb;">終了時間</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr><td colspan="9" style="padding: 20px; text-align: center; border: 1px solid #bbb; color: #666;">該当する作業データはありません。</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $r): ?>
            <?php 
              $workers_display = str_replace('、', '<br>', h($r['workers'] ?? '-'));
              $work_date_display = ($r['work_date'] !== $r['work_date_end'])
                  ? h($r['work_date']) . '<br>〜 ' . h($r['work_date_end'])
                  : h($r['work_date'] ?? '');
              $address = trim(($r['address_1'] ?? '') . ' ' . ($r['address_2'] ?? ''));
              $customer_address = '<strong>' . h($r['customer_name'] ?? '（顧客なし）') . '</strong>' . ($address !== '' ? '<br><span style="color: #666; font-size: 0.9em;">' . h($address) . '</span>' : '');
            ?>
            <tr>
              <td style="padding: 10px; border: 1px solid #bbb; text-align: center;">
                <button type="button" class="btn btn-sm report-open-btn" 
                        data-id="<?= (int)$r['id'] ?>"
                        data-title="<?= h($r['res_title'] ?? '') ?>"
                        data-contents="<?= h($r['res_contents'] ?? '') ?>"
                        data-result="<?= h($r['res_result_message'] ?? '') ?>"
                        data-user="<?= h($r['res_user_message'] ?? '') ?>"
                        style="padding: 4px 10px; font-size: 0.85rem; cursor: pointer; background: var(--accent); color: #fff; border: none; border-radius: 3px;">選択</button>
              </td>
              <td style="padding: 10px; border: 1px solid #bbb;"><?= $work_date_display ?></td>
              <td style="padding: 10px; border: 1px solid #bbb;"><?= $workers_display ?></td>
              <td style="padding: 10px; border: 1px solid #bbb;"><?= $customer_address ?></td>
              <td style="padding: 10px; border: 1px solid #bbb;"><?= h($r['work_types_str'] ?? '-') ?></td>
              <td style="padding: 10px; border: 1px solid #bbb;"><?= h($r['weather_name'] ?? '') ?: '-' ?></td>
              <td style="padding: 10px; border: 1px solid #bbb; text-align: right;">￥<?= number_format((int)($r['amount'] ?? 0)) ?><?php if ($r['status'] !== '2'): ?><br><span class="badge amber">未完了</span><?php endif; ?></td>
              <td style="padding: 10px; border: 1px solid #bbb;"><?= h(hm($r['start_time'] ?? null)) ?></td>
              <td style="padding: 10px; border: 1px solid #bbb;"><?= h(hm($r['end_time'] ?? null)) ?></td>
            </tr>
          <?php endforeach; ?>
          <!-- 合計行 -->
          <tr style="background: #f9f9f9; font-weight: bold;">
            <td colspan="6" style="padding: 10px; border: 1px solid #bbb; text-align: right;">当月売上（完了）</td>
            <td style="padding: 10px; border: 1px solid #bbb; text-align: right;">￥<?= number_format($total_sales) ?></td>
            <td colspan="2" style="padding: 10px; border: 1px solid #bbb;"><?= $done_count ?>件</td>
          </tr>
          <tr style="background: #f9f9f9; font-weight: bold;">
            <td colspan="6" style="padding: 10px; border: 1px solid #bbb; text-align: right;">未完了</td>
            <td style="padding: 10px; border: 1px solid #bbb; text-align: right;">￥<?= number_format($open_sales) ?></td>
            <td colspan="2" style="padding: 10px; border: 1px solid #bbb;"><?= $open_count ?>件</td>
          </tr>
          <tr style="background: #f9f9f9; font-weight: bold;">
            <td colspan="6" style="padding: 10px; border: 1px solid #bbb; text-align: right;">作業件数</td>
            <td style="padding: 10px; border: 1px solid #bbb; text-align: right;"><?= number_format($total_count) ?> 件</td>
            <td colspan="2" style="padding: 10px; border: 1px solid #bbb;"></td>
          </tr>
          <tr style="background: #f9f9f9; font-weight: bold;">
            <td colspan="6" style="padding: 10px; border: 1px solid #bbb; text-align: right;">作業時間</td>
            <td style="padding: 10px; border: 1px solid #bbb; text-align: right;"><?= fmt_minutes($total_minutes) ?></td>
            <td colspan="2" style="padding: 10px; border: 1px solid #bbb;"></td>
          </tr>
          <tr style="background: #f9f9f9; font-weight: bold;">
            <td colspan="6" style="padding: 10px; border: 1px solid #bbb; text-align: right;">平均客単価（完了分）</td>
            <td style="padding: 10px; border: 1px solid #bbb; text-align: right;">￥<?= number_format($avg_unit_price) ?></td>
            <td colspan="2" style="padding: 10px; border: 1px solid #bbb;"></td>
          </tr>
          <tr style="background: #f9f9f9; font-weight: bold;">
            <td colspan="6" style="padding: 10px; border: 1px solid #bbb; text-align: right;">時間単価（完了分）</td>
            <td style="padding: 10px; border: 1px solid #bbb; text-align: right;">￥<?= number_format($hourly_rate) ?></td>
            <td colspan="2" style="padding: 10px; border: 1px solid #bbb;"></td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <!-- 一覧カード（スマホ） -->
  <div class="nr-cards">
    <?php if (empty($rows)): ?>
      <p style="padding: 20px; text-align: center; color: #666; background: #fff; border: 1px solid #bbb; border-radius: 8px;">該当する作業データはありません。</p>
    <?php else: ?>
      <?php foreach ($rows as $r): ?>
        <?php
          $c_date = ($r['work_date'] !== $r['work_date_end']) ? $r['work_date'] . ' 〜 ' . $r['work_date_end'] : (string)$r['work_date'];
          $c_addr = trim(($r['address_1'] ?? '') . ' ' . ($r['address_2'] ?? ''));
          $c_time = trim(hm($r['start_time'] ?? null) . ' 〜 ' . hm($r['end_time'] ?? null), ' 〜');
        ?>
        <article class="nr-card">
          <div class="nr-top">
            <span class="nr-date"><?= h($c_date) ?></span>
            <?php if (!empty($r['weather_name'])): ?><span class="nr-weather"><?= h($r['weather_name']) ?></span><?php endif; ?>
          </div>
          <div class="nr-cust"><?= h($r['customer_name'] ?? '（顧客なし）') ?></div>
          <?php if ($c_addr !== ''): ?><div class="nr-addr"><?= h($c_addr) ?></div><?php endif; ?>
          <dl>
            <dt>作業内容</dt><dd><?= h($r['work_types_str'] ?? '-') ?></dd>
            <dt>作業者</dt><dd><?= h($r['workers'] ?? '-') ?></dd>
            <dt>時間</dt><dd><?= $c_time !== '' ? h($c_time) : '-' ?></dd>
            <dt>金額</dt><dd class="nr-amount">￥<?= number_format((int)($r['amount'] ?? 0)) ?><?php if ($r['status'] !== '2'): ?> <span class="badge amber">未完了</span><?php endif; ?></dd>
          </dl>
          <button type="button" class="btn btn-sm report-open-btn"
                  data-id="<?= (int)$r['id'] ?>"
                  data-title="<?= h($r['res_title'] ?? '') ?>"
                  data-contents="<?= h($r['res_contents'] ?? '') ?>"
                  data-result="<?= h($r['res_result_message'] ?? '') ?>"
                  data-user="<?= h($r['res_user_message'] ?? '') ?>"
                  style="cursor: pointer; background: var(--accent); color: #fff; border: none;">作業報告書を編集・出力</button>
        </article>
      <?php endforeach; ?>
      <div class="nr-sum">
        <dl>
          <dt>当月売上（完了 <?= $done_count ?>件）</dt><dd>￥<?= number_format($total_sales) ?></dd>
          <dt>未完了（<?= $open_count ?>件）</dt><dd>￥<?= number_format($open_sales) ?></dd>
          <dt>作業件数</dt><dd><?= number_format($total_count) ?> 件</dd>
          <dt>作業時間</dt><dd><?= h(fmt_minutes($total_minutes)) ?></dd>
          <dt>平均客単価（完了分）</dt><dd>￥<?= number_format($avg_unit_price) ?></dd>
          <dt>時間単価（完了分）</dt><dd>￥<?= number_format($hourly_rate) ?></dd>
        </dl>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- 作業報告書モーダルウィンドウ -->
<div id="reportModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; align-items:center; justify-content:center;">
  <div style="background:#fff; width:90%; max-width:650px; padding:25px; border-radius:8px; box-shadow:0 4px 15px rgba(0,0,0,0.3); max-height:90vh; overflow-y:auto; box-sizing:border-box;">
    <h2 style="margin-top:0; font-size:1.3rem; border-bottom:1px solid #ddd; padding-bottom:10px; margin-bottom:20px;">作業報告書の編集・出力</h2>
    <form id="reportForm">
      <input type="hidden" id="modalScheduleId" name="schedule_id" value="">

      <div style="margin-bottom:15px;">
        <label style="display:block; font-weight:bold; margin-bottom:5px;">作業概要</label>
        <input type="text" id="modalTitle" name="title" style="width:100%; padding:8px; box-sizing:border-box;" maxlength="255">
      </div>

      <div style="margin-bottom:15px;">
        <label style="display:block; font-weight:bold; margin-bottom:5px;">作業内容</label>
        <textarea id="modalContents" name="contents" rows="3" style="width:100%; padding:8px; box-sizing:border-box;"></textarea>
      </div>

      <div style="margin-bottom:15px;">
        <label style="display:block; font-weight:bold; margin-bottom:5px;">報告内容</label>
        <textarea id="modalResult" name="result_message" rows="3" style="width:100%; padding:8px; box-sizing:border-box;"></textarea>
      </div>

      <div style="margin-bottom:15px;">
        <label style="display:block; font-weight:bold; margin-bottom:5px;">お客様へ</label>
        <textarea id="modalUser" name="user_message" rows="3" style="width:100%; padding:8px; box-sizing:border-box;"></textarea>
      </div>

      <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:20px;">
        <button type="button" id="modalCloseBtn" class="btn" style="background:#fff; color:var(--ink); border:1px solid var(--line); padding:8px 15px; border-radius:4px; cursor:pointer;">キャンセル</button>
        <button type="button" id="modalSaveBtn" class="btn" style="background: var(--accent); color:#fff; border:none; padding:8px 15px; border-radius:4px; cursor:pointer;">登録する</button>
        <button type="button" id="modalPdfBtn" class="btn" style="background:var(--ok); color:#fff; border:none; padding:8px 15px; border-radius:4px; cursor:pointer;">登録 ＆ PDF出力</button>
      </div>
    </form>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const modal = document.getElementById('reportModal');
    const closeBtn = document.getElementById('modalCloseBtn');
    const saveBtn = document.getElementById('modalSaveBtn');
    const pdfBtn = document.getElementById('modalPdfBtn');
    const form = document.getElementById('reportForm');

    document.querySelectorAll('.report-open-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            document.getElementById('modalScheduleId').value = this.dataset.id;
            document.getElementById('modalTitle').value = this.dataset.title;
            document.getElementById('modalContents').value = this.dataset.contents;
            document.getElementById('modalResult').value = this.dataset.result;
            document.getElementById('modalUser').value = this.dataset.user;
            modal.style.display = 'flex';
        });
    });

    closeBtn.addEventListener('click', function() {
        modal.style.display = 'none';
    });

    modal.addEventListener('click', function(e) {
        if (e.target === modal) {
            modal.style.display = 'none';
        }
    });

    // データの非同期保存用共通関数
    async function saveReportData() {
        const formData = new FormData(form);
        formData.append('action', 'save_result_ajax');
        const res = await fetch('nippo_report.php', {
            method: 'POST',
            body: formData
        });
        const json = await res.json();
        if (!json.ok) {
            throw new Error(json.message || '保存に失敗しました。');
        }
    }

    // 「登録する」ボタン：保存して画面リロード
    saveBtn.addEventListener('click', async function() {
        try {
            await saveReportData();
            location.reload();
        } catch (err) {
            alert(err.message);
        }
    });

    // 「登録 ＆ PDF出力」ボタン：保存して【別タブ】でPDFを開く
    pdfBtn.addEventListener('click', async function() {
        try {
            await saveReportData();
            const scheduleId = document.getElementById('modalScheduleId').value;
            // 確実に別タブ（新規タブ）でPDF出力を開く
            window.open('nippo_report.php?action=pdf_report&schedule_id=' + scheduleId, '_blank');
            modal.style.display = 'none';
            location.reload();
        } catch (err) {
            alert(err.message);
        }
    });
});
</script>
<?php
page_end();