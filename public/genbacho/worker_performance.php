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

$worker_stats = [];
$total_all_count = 0;
$total_all_minutes = 0;
$db_error = '';

try {
    // 指定日月のスケジュールと紐づく作業者情報を取得
    $st = db()->prepare(
        "SELECT s.id, s.start_time, s.end_time, u.id AS user_id, u.name AS user_name
         FROM schedules s
         JOIN schedule_users su ON s.id = su.schedule_id
         JOIN users u ON su.user_id = u.id
         WHERE s.work_date BETWEEN ? AND ?"
    );
    $st->execute([$start_date, $end_date]);
    $records = $st->fetchAll();

    // 作業者ごとに集計
    $stats = [];
    foreach ($records as $r) {
        $uid = (int)$r['user_id'];
        $uname = $r['user_name'];
        
        if (!isset($stats[$uid])) {
            $stats[$uid] = [
                'name' => $uname,
                'count' => 0,
                'minutes' => 0,
            ];
        }
        
        $stats[$uid]['count']++;
        $total_all_count++;
        
        $m = work_minutes($r['start_time'] ?? null, $r['end_time'] ?? null);
        if ($m !== null) {
            $stats[$uid]['minutes'] += $m;
            $total_all_minutes += $m;
        }
    }

    // 構成比率（時間ベース、または件数ベース。ここでは一般的な作業時間の比率を算出）を付与
    foreach ($stats as $uid => $data) {
        $ratio = $total_all_minutes > 0 ? ($data['minutes'] / $total_all_minutes) * 100 : 0;
        $worker_stats[] = [
            'name' => $data['name'],
            'count' => $data['count'],
            'minutes' => $data['minutes'],
            'ratio' => round($ratio, 1),
        ];
    }

    // 作業者名順でソート
    usort($worker_stats, fn($a, $b) => strcmp($a['name'], $b['name']));

} catch (Throwable $e) {
    $db_error = $e->getMessage();
}

// 通常画面表示
page_start('作業者別実績', $u);
?>
<div class="wrap" style="max-width: 1200px; margin: 0 auto; padding: 0px;">
  <h1 class="page-title" style="margin-bottom: 20px;">作業者別実績</h1>

  <?php if ($db_error !== ''): ?>
    <div style="margin-bottom: 20px; padding: 15px; background: #ffe6e6; border: 1px solid #ff4d4d; color: #cc0000; border-radius: 4px;">
      <strong>【データベースエラーが発生しました】</strong><br>
      <?= h($db_error) ?>
    </div>
  <?php endif; ?>

  <!-- 条件指定フォーム -->
  <form method="get" class="filter-form" style="margin-bottom: 20px; display: flex; align-items: center; gap: 10px;">
    <div style="display: flex; align-items: center; gap: 5px;">
      <!-- <label for="ym" style="margin: 0; line-height: normal; width: 80px;">年月：</label> -->
      <input type="month" id="ym" name="ym" value="<?= h($ym) ?>" style="height: 36px; padding: 0 8px; font-size: 1rem; box-sizing: border-box; line-height: normal;">
    </div>
    <button type="submit" class="btn" style="height: 36px; padding: 0 15px; box-sizing: border-box; cursor: pointer; line-height: normal;">表示</button>
  </form>

  <!-- サマリー表示 -->
  <!-- <div class="summary-box" style="background: #f8f9fa; padding: 15px; border: 1px solid #dee2e6; border-radius: 4px; margin-bottom: 20px;"> -->
  <div class="summary-box" style="background: #f8f9fa; padding: 15px; border: 1px solid #dee2e6; border-radius: 4px; margin-bottom: 20px;">
    <div style="font-weight: bold; color: #555;">
      総担当件数：<strong><?= $total_all_count ?></strong> 件
    </div>
    <div style="font-weight: bold; color: #555;">
      総作業時間：<strong><?= fmt_minutes($total_all_minutes) ?></strong>
    </div>
  </div>

  <!-- 一覧テーブル -->
  <div class="table-responsive">
    <table class="table" style="width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #bbb;">
      <thead>
        <tr style="background: #f1f3f5; text-align: left;">
          <th style="padding: 10px; border: 1px solid #bbb;">作業者名</th>
          <th style="padding: 10px; border: 1px solid #bbb; text-align: right;">担当件数</th>
          <th style="padding: 10px; border: 1px solid #bbb; text-align: right;">作業時間</th>
          <th style="padding: 10px; border: 1px solid #bbb; text-align: right;">構成比率</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($worker_stats)): ?>
          <tr><td colspan="4" style="padding: 20px; text-align: center; border: 1px solid #bbb; color: #666;">該当する実績データはありません。</td></tr>
        <?php else: ?>
          <?php foreach ($worker_stats as $ws): ?>
            <tr>
              <td style="padding: 10px; border: 1px solid #bbb;"><?= h($ws['name']) ?></td>
              <td style="padding: 10px; border: 1px solid #bbb; text-align: right;"><?= number_format($ws['count']) ?> 件</td>
              <td style="padding: 10px; border: 1px solid #bbb; text-align: right;"><?= fmt_minutes($ws['minutes']) ?></td>
              <td style="padding: 10px; border: 1px solid #bbb; text-align: right;"><?= number_format($ws['ratio'], 1) ?> %</td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php
page_end();