<?php
declare(strict_types=1);

/** 請求書の発行・控え・取り消し（invoice.php / invoices.php / billing_check.php / 予定のロックで共用） */

function invoice_no(int $id): string
{
    return sprintf('G-%06d', $id);
}

function invoice_tax(int $total): int
{
    return intdiv($total * 10, 110);   // 内消費税(10%)。請求書1枚ごとに割り戻し、端数は切り捨て
}

/** 請求漏れチェックの対象にする最初の日（未設定なら全期間） */
function billing_start(): string
{
    $d = defined('BILLING_START') ? BILLING_START : '';
    return valid_date($d) ? $d : '1000-01-01';
}

function invoice_path(string $file): string
{
    $d = APP_DIR . '/data/invoices';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d . '/' . $file;
}

/** 請求済みの予定を変更しようとしたときに止める。トランザクションの中で呼ぶ（確認から更新までの間の発行を防ぐ） */
function deny_if_invoiced(int $scheduleId): void
{
    $st = db()->prepare('SELECT invoice_id FROM schedules WHERE id = ? FOR UPDATE');
    $st->execute([$scheduleId]);
    $inv = $st->fetchColumn();
    if ($inv) {
        fail_invoiced((int) $inv);
    }
}

function fail_invoiced(int $invoiceId): void
{
    fail('請求書 ' . invoice_no($invoiceId) . ' を発行済みです。変更するには、先に請求書を取り消してください。');
}

/** 摘要：請求書表示名 → 作業内容名 → 「作業費用」 の優先順 */
function invoice_summary(array $row): string
{
    $label = trim((string) ($row['invoice_label'] ?? ''));
    return $label !== '' ? $label : ($row['work_types_str'] ?: '作業費用');
}

const INVOICE_ROW_COLS = "s.id, s.customer_id, s.work_date, s.work_date_end, s.amount, s.invoice_label, s.status, s.payment_status, s.invoice_id,
    (SELECT GROUP_CONCAT(wt.name SEPARATOR '、') FROM schedule_works sw JOIN work_types wt ON sw.work_id = wt.id WHERE sw.schedule_id = s.id) AS work_types_str";

/** 請求できる仕事（完了・1円以上・未請求）。入金済は、選んだ月の分だけ出す */
function invoice_candidates(int $customerId, string $from, string $to): array
{
    $st = db()->prepare('SELECT ' . INVOICE_ROW_COLS . " FROM schedules s
        WHERE s.customer_id = ? AND s.status = '2' AND s.amount > 0 AND s.invoice_id IS NULL
          AND s.work_date_end BETWEEN ? AND ? AND (s.payment_status = 0 OR s.work_date_end >= ?)
        ORDER BY s.work_date_end, s.id");
    $st->execute([$customerId, billing_start(), $to, $from]);
    return $st->fetchAll();
}

/** 請求書を発行して控えを残す。$expected は画面に出ていた合計（表示後に金額が変わっていたら止める） */
function invoice_issue(int $customerId, array $ids, string $issueDate, int $expected, int $me): int
{
    $pdo = db();
    $path = null;
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT ' . INVOICE_ROW_COLS . ' FROM schedules s
            WHERE s.id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY s.work_date_end, s.id FOR UPDATE');
        $st->execute();
        $rows = $st->fetchAll();
        $total = array_sum(array_map(fn($r) => (int) $r['amount'], $rows));
        $ng = array_filter($rows, fn($r) => (int) $r['customer_id'] !== $customerId || $r['status'] !== '2'
            || (int) $r['amount'] < 1 || $r['invoice_id'] !== null);
        if (!$rows || $ng || count($rows) !== count($ids) || $total !== $expected) {
            fail('選んだ仕事の内容が変わったか、すでに請求済みです。画面を更新して、もう一度確認してください。', 409);
        }
        $st = $pdo->prepare('SELECT name, zip_code, address_1, address_2 FROM customers WHERE id = ?');
        $st->execute([$customerId]);
        $c = $st->fetch();

        $file = bin2hex(random_bytes(16)) . '.pdf';
        $pdo->prepare('INSERT INTO invoices (customer_id, customer_name, zip_code, address_1, address_2, issue_date, total, tax, pdf_file, create_by)
                       VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$customerId, $c['name'], $c['zip_code'], $c['address_1'], $c['address_2'], $issueDate, $total, invoice_tax($total), $file, $me]);
        $id = (int) $pdo->lastInsertId();
        $item = $pdo->prepare('INSERT INTO invoice_items (invoice_id, schedule_id, work_date, work_date_end, summary, amount) VALUES (?,?,?,?,?,?)');
        $mark = $pdo->prepare('UPDATE schedules SET invoice_id = ?, updated_by = ? WHERE id = ?');
        foreach ($rows as $r) {
            $item->execute([$id, $r['id'], $r['work_date'], $r['work_date_end'], invoice_summary($r), $r['amount']]);
            $mark->execute([$id, $me, $r['id']]);
        }
        $pdf = invoice_pdf($rows, $c['name'], $issueDate, invoice_no($id));
        $path = invoice_path($file);
        if (@file_put_contents($path, $pdf) !== strlen($pdf)) {
            throw new RuntimeException('請求書の控えを保存できません: ' . $path);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($path !== null) {
            @unlink($path);
        }
        throw $e;
    }
}

/** 取り消し：控えは残し、中の仕事を請求の記録がない状態に戻す */
function invoice_void(int $id, string $reason, int $me): void
{
    $pdo = db();
    $pdo->beginTransaction();
    $st = $pdo->prepare('UPDATE invoices SET voided_at = ?, voided_by = ?, void_reason = ? WHERE id = ? AND voided_at IS NULL');
    $st->execute([date('Y-m-d H:i:s'), $me, $reason, $id]);
    if ($st->rowCount() !== 1) {
        fail('請求書が見つからないか、すでに取り消されています。');
    }
    $pdo->prepare('UPDATE schedules SET invoice_id = NULL, updated_by = ? WHERE invoice_id = ?')->execute([$me, $id]);
    $pdo->commit();
}

function solotech_on(): bool
{
    return defined('BILLING_MODE') && BILLING_MODE === 'solotech';
}

/**
 * ソロテク請求の「過去の書類の取り込み」用CSV（請求書1枚＝1行。列はソロテク請求のひな形と同じ）
 * 明細の列は出さない：単価が税抜のため、税込の金額から戻すと合計が1円ずれることがある
 */
function solotech_csv(array $ids): string
{
    $pdo = db();
    $st = $pdo->query('SELECT i.id, i.customer_name, i.issue_date, i.total, COUNT(it.id) AS jobs, MIN(it.summary) AS summary
        FROM invoices i JOIN invoice_items it ON it.invoice_id = i.id
        WHERE i.voided_at IS NULL AND i.id IN (' . implode(',', array_map('intval', $ids)) . ') GROUP BY i.id ORDER BY i.id');
    $rows = $st->fetchAll();
    if (count($rows) !== count($ids)) {
        fail('取り消された請求書が含まれています。画面を更新して、選び直してください。', 409);
    }
    // Excelで開いたときに計算式として動かないようにする
    $text = fn(string $s): string => preg_match('/^[=+\-@]/', $s) ? "'" . $s : $s;
    $fp = fopen('php://temp', 'w+');
    fwrite($fp, "\u{FEFF}");
    $put = fn(array $r) => fputcsv($fp, $r, ',', '"', '', "\r\n");
    $put(['種類', '書類番号', '発行日', '取引先', '件名', '金額（税込）', '原価', '支払期日', '入金日']);
    foreach ($rows as $r) {
        $title = (int) $r['jobs'] === 1 ? $r['summary'] : (int) substr($r['issue_date'], 5, 2) . "月分 作業代金（{$r['jobs']}件）";
        $put(['請求書', invoice_no((int) $r['id']), str_replace('-', '/', $r['issue_date']), $text($r['customer_name']), $text($title), $r['total'], '', '', '']);
    }
    $csv = stream_get_contents($fp, -1, 0);
    $pdo->prepare('UPDATE invoices SET exported_at = ? WHERE id IN (' . implode(',', array_column($rows, 'id')) . ')')->execute([date('Y-m-d H:i:s')]);
    return $csv;
}

/** 請求書PDF（FPDI ＋ 座標指定による描画）。$no が空なら下書き */
function invoice_pdf(array $rows, string $customerName, string $issueDate, string $no): string
{
    $company_hq = db()->query('SELECT * FROM company WHERE id = 1')->fetch() ?: [];
    $total = array_sum(array_map(fn($r) => (int) $r['amount'], $rows));
    $tax = invoice_tax($total);

    // FPDI / TCPDF の読み込み
    require_once APP_DIR . '/lib/tcpdf/tcpdf.php';
    require_once APP_DIR . '/lib/fpdi/src/autoload.php';

    $templatePath = APP_DIR . '/pdf/seikyu_base.pdf';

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
    $pdf->Cell(70, 5, '発行日：' . date('Y年m月d日', strtotime($issueDate)), 0, 0, 'R');
    $pdf->SetXY(130, 10);
    $pdf->Cell(70, 5, $no !== '' ? '請求番号：' . $no : '【下書き】', 0, 0, 'R');

    // 2. 宛先（お客様名 ＋ 御中）
    $pdf->SetFont('kozgopromedium', 'B', 12);
    $pdf->SetXY(15, 28);
    $pdf->Cell(90, 6, $customerName . ' 御中', 'B', 0, 'L');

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
    $sealPath = APP_DIR . '/img/company_logo.jpg';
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
    $sealPng = APP_DIR . '/img/company.png';
    $sealJpg = APP_DIR . '/img/company.jpg';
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
    $bottomY = 245;    // ここを超える行は次のページへ（248からは振込先の枠）
    
    // 明細ヘッダーの描画（背景と罫線）。$startY は明細1行目のY座標
    $drawHead = function (float $startY) use ($pdf, $tableWidth): void {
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
    };
    $drawHead($startY);
    $currentY = $startY;

    foreach ($rows as $r) {
        if ($currentY + $rowHeight > $bottomY) {
            $pdf->AddPage('P', 'A4');
            $currentY = 26;
            $drawHead($currentY);
        }
        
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

        $summary = invoice_summary($r);
        $pdf->SetXY(40, $currentY);
        $pdf->Cell(115, $rowHeight, $summary, 1, 0, 'L');

        $pdf->SetXY(155, $currentY);
        $pdf->Cell(40, $rowHeight, '￥' . number_format((int)($r['amount'] ?? 0)), 1, 0, 'R');
        $currentY += $rowHeight;
    }

    // 6. 合計（税込）と、うち消費税（内税表示・罫線付き）
    $summaryY = $currentY;
    if ($summaryY + 13 > $bottomY) {   // 合計(7)＋消費税(6)が入らなければ次のページへ
        $pdf->AddPage('P', 'A4');
        $summaryY = 20;
    }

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

    return $pdf->Output('', 'S');
}
