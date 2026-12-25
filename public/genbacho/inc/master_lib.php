<?php
declare(strict_types=1);

/**
 * 単純なマスタ（1テーブルの一覧＋追加・編集・削除）の共通処理。
 * $cfg = [
 *   'table' => 'customers', 'title' => '顧客マスタ', 'script' => 'customers.php',
 *   'fields' => [ 'name' => ['label'=>'顧客名','type'=>'text','max'=>100,'required'=>true], ... ],
 *   'list'   => ['name','tel',...],       // 一覧に出す列
 *   'order'  => 'name, id',
 *   'in_use' => '使用中のため削除できません。',  // 外部キーで削除できないときの文言
 * ]
 * type: text | tel | email | color | int | select（'options' => [...] の中から選ぶ）
 */
function master_clean(array $cfg, array $in): array
{
    $vals = [];
    foreach ($cfg['fields'] as $key => $f) {
        $raw = $in[$key] ?? '';
        $v = is_string($raw) ? trim($raw) : (is_numeric($raw) ? (string) $raw : '');
        $label = $f['label'];
        $type = $f['type'];
        if ($v === '') {
            if (!empty($f['required'])) {
                fail($label . 'を入力してください。');
            }
            $vals[$key] = $type === 'int' ? 0 : ($type === 'color' ? '#27408b' : '');
            continue;
        }
        switch ($type) {
            case 'int':
                if (!preg_match('/^\d{1,8}$/', $v)) {
                    fail($label . 'は0以上の整数で入力してください。');
                }
                $vals[$key] = (int) $v;
                break;
            case 'color':
                if (!preg_match('/^#[0-9a-fA-F]{6}$/', $v)) {
                    fail($label . 'が正しくありません。');
                }
                $vals[$key] = strtolower($v);
                break;
            case 'select':
                if (!in_array($v, $f['options'] ?? [], true)) {
                    fail($label . 'が正しくありません。');
                }
                $vals[$key] = $v;
                break;
            case 'email':
                if (!filter_var($v, FILTER_VALIDATE_EMAIL)) {
                    fail($label . 'が正しくありません。');
                }
                // no break
            default:
                if (mb_strlen($v) > ($f['max'] ?? 255)) {
                    fail($label . 'は' . ($f['max'] ?? 255) . '文字以内で入力してください。');
                }
                $vals[$key] = $v;
        }
    }
    return $vals;
}

function master_handle(array $cfg, array $u): void
{
    $in     = ajax_input();
    $action = $in['action'] ?? '';
    $id     = (int) ($in['id'] ?? 0);
    $pdo    = db();
    $t      = $cfg['table'];   // 固定値（ユーザー入力ではない）
    $me     = (int) $u['id'];

    if ($action === 'create') {
        $v = master_clean($cfg, $in);
        $cols = array_keys($v);
        $pdo->prepare(
            "INSERT INTO `$t` (" . implode(',', array_map(fn($c) => "`$c`", $cols)) . ', create_by, updated_by) VALUES ('
            . implode(',', array_fill(0, count($cols) + 2, '?')) . ')'
        )->execute([...array_values($v), $me, $me]);
        json_out(['ok' => true, 'message' => '登録しました。']);
    }
    if ($action === 'update') {
        $v = master_clean($cfg, $in);
        $set = implode(',', array_map(fn($c) => "`$c` = ?", array_keys($v)));
        $st = $pdo->prepare("UPDATE `$t` SET $set, updated_by = ? WHERE id = ?");
        $st->execute([...array_values($v), $me, $id]);
        json_out(['ok' => true, 'message' => '更新しました。']);
    }
    if ($action === 'delete') {
        try {
            $pdo->prepare("DELETE FROM `$t` WHERE id = ?")->execute([$id]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1451) {   // 外部キー制約
                fail($cfg['in_use'] ?? '使用中のため削除できません。');
            }
            throw $e;
        }
        json_out(['ok' => true, 'message' => '削除しました。']);
    }
    fail('不正なリクエストです。');
}

function master_cell(array $f, $value): string
{
    $v = (string) $value;
    if ($f['type'] === 'color') {
        return '<span class="swatch" style="background:' . h($v) . '"></span>' . h($v);
    }
    if (($f['format'] ?? '') === 'yen') {
        return '¥' . number_format((int) $v);
    }
    return h($v);
}

function master_page(array $cfg, array $u): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        master_handle($cfg, $u);
    }
    $cols = implode(',', array_map(fn($c) => "`$c`", array_keys($cfg['fields'])));
    $rows = db()->query("SELECT id, $cols FROM `{$cfg['table']}` ORDER BY {$cfg['order']}")->fetchAll();

    page_start($cfg['title'], $u);
    ?>
<div class="toolbar">
  <h1 class="page-title"><?= h($cfg['title']) ?></h1>
  <span class="spacer"></span>
  <?php if (!empty($cfg['search'])): ?>
    <input type="search" id="mSearch" class="search" placeholder="名前で検索" aria-label="検索" style="margin:0">
  <?php endif; ?>
  <button type="button" class="btn primary" id="mNew">追加</button>
</div>

<div class="table-wrap">
<table class="grid" id="mGrid">
  <thead><tr>
    <?php foreach ($cfg['list'] as $k): ?><th><?= h($cfg['fields'][$k]['label']) ?></th><?php endforeach; ?>
    <th></th>
  </tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr data-id="<?= (int) $r['id'] ?>" data-row="<?= h(json_encode($r, JSON_UNESCAPED_UNICODE)) ?>">
      <?php foreach ($cfg['list'] as $k): ?><td><?= master_cell($cfg['fields'][$k], $r[$k]) ?></td><?php endforeach; ?>
      <td><button type="button" class="btn small edit">編集</button></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?>
    <tr><td colspan="<?= count($cfg['list']) + 1 ?>" class="empty">まだ登録がありません</td></tr>
  <?php endif; ?>
  </tbody>
</table>
</div>

<dialog id="mDlg" class="big" aria-labelledby="mdTitle">
  <form id="mForm" autocomplete="off">
    <h2 id="mdTitle"></h2>
    <div id="mFields"></div>
    <p class="alert" id="mErr" role="alert" hidden></p>
    <div class="dlg-btns sticky">
      <button type="button" class="btn danger" id="mDelete">削除</button>
      <span class="spacer"></span>
      <button type="button" class="btn" id="mCancel">キャンセル</button>
      <button type="submit" class="btn primary" id="mSave">保存</button>
    </div>
  </form>
</dialog>

<script type="application/json" id="boot"><?= json_embed([
    'title'  => $cfg['title'],
    'url'    => $cfg['script'],
    'fields' => $cfg['fields'],
    'delete_confirm' => $cfg['delete_confirm'] ?? 'このデータを削除します。よろしいですか？',
]) ?></script>
<?php
    page_end('master.js');
}
