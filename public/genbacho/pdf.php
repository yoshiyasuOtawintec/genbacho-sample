<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';

$u  = require_login();
$ym = $_GET['ym'] ?? '';
if (!valid_ym($ym)) {
    http_response_code(400);
    exit('対象月が正しくありません。');
}
$target = target_user($u, $_GET['uid'] ?? null);
$rows   = month_rows((int) $target['id'], $ym);

if (!is_file(TCPDF_PATH)) {
    http_response_code(500);
    exit('TCPDFが見つかりません。lib/tcpdf/ に配置してください。');
}
require_once TCPDF_PATH;

$year  = (int) substr($ym, 0, 4);
$month = (int) substr($ym, 5, 2);

$pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator('日報管理');
$pdf->SetTitle("出勤簿 {$year}年{$month}月 {$target['name']}");
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->SetMargins(15, 14, 15);
$pdf->SetAutoPageBreak(true, 12);
$pdf->AddPage();

$font = 'kozgopromedium'; // 日本語CIDフォント（TCPDF同梱・埋め込み不要）

$pdf->SetFont($font, '', 18);
$pdf->Cell(0, 10, '出　勤　簿', 0, 1, 'C');

$pdf->SetFont($font, '', 11);
$pdf->Cell(90, 8, "{$year}年 {$month}月分", 0, 0, 'L');
$pdf->Cell(90, 8, '氏名：' . $target['name'], 0, 1, 'R');
$pdf->Ln(1);

$w = ['day' => 12, 'wd' => 10, 'in' => 22, 'out' => 22, 'sum' => 26, 'rm' => 88];
$rh = 6.6;

$pdf->SetFillColor(225, 232, 229);
$pdf->SetFont($font, '', 10);
$pdf->Cell($w['day'], 7.5, '日', 1, 0, 'C', true);
$pdf->Cell($w['wd'], 7.5, '曜', 1, 0, 'C', true);
$pdf->Cell($w['in'], 7.5, '出勤', 1, 0, 'C', true);
$pdf->Cell($w['out'], 7.5, '退勤', 1, 0, 'C', true);
$pdf->Cell($w['sum'], 7.5, '勤務時間', 1, 0, 'C', true);
$pdf->Cell($w['rm'], 7.5, '備考', 1, 1, 'C', true);

$days = 0;
$total = 0;
foreach ($rows as $r) {
    $rec = $r['record'];
    $fill = $r['wday'] === 0 || $r['wday'] === 6;
    if ($r['wday'] === 0) {
        $pdf->SetFillColor(252, 234, 234);   // 日曜
    } elseif ($r['wday'] === 6) {
        $pdf->SetFillColor(231, 240, 252);   // 土曜
    }

    $min = $rec ? work_minutes($rec['work_time_start'], $rec['work_time_end']) : null;
    if ($rec) {
        $days++;
        $total += $min ?? 0;
    }
    $pdf->SetFont($font, '', 9.5);
    $pdf->Cell($w['day'], $rh, (string) $r['day'], 1, 0, 'C', $fill);
    $pdf->Cell($w['wd'], $rh, WEEKDAYS[$r['wday']], 1, 0, 'C', $fill);
    $pdf->Cell($w['in'], $rh, $rec ? hm($rec['work_time_start']) : '', 1, 0, 'C', $fill);
    $pdf->Cell($w['out'], $rh, $rec ? hm($rec['work_time_end']) : '', 1, 0, 'C', $fill);
    $pdf->Cell($w['sum'], $rh, fmt_minutes($min), 1, 0, 'C', $fill);
    $pdf->Cell($w['rm'], $rh, $rec['remark'] ?? '', 1, 1, 'L', $fill, '', 1); // はみ出す場合は縮小
}

$pdf->Ln(2);
$pdf->SetFont($font, '', 10.5);
$pdf->Cell(0, 7, '出勤日数：' . $days . ' 日　　合計勤務時間：' . fmt_minutes($total) . ' 時間', 0, 1, 'R');

if (ob_get_length()) {
    ob_end_clean();
}
$pdf->Output("attendance_{$ym}.pdf", 'I');
