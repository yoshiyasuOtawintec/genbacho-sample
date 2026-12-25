<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/line_lib.php';

$u = require_admin();
$useLine = line_enabled() && line_ready();

/* ---------- Ajax: 登録・更新・削除（ログイン済みなら誰でも可） ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in     = ajax_input();
    $action = $in['action'] ?? '';
    $pdo    = db();
    $id     = (int) ($in['id'] ?? 0);
    $user_id = trim((string) ($in['user_id'] ?? ''));
    $name   = trim((string) ($in['name'] ?? ''));
    $pass   = (string) ($in['password'] ?? '');
    $auth   = (int) ($in['auth_flg'] ?? 0);
    $dept   = (int) ($in['department_id'] ?? 0);
    $sched  = ((int) ($in['schedule_flg'] ?? 1)) === 1 ? 1 : 0;   // 予定管理フラグ

    $dup = function (PDOException $e): void {
        if (($e->errorInfo[1] ?? 0) === 1062) {
            fail('そのログインIDはすでに使われています。');
        }
        throw $e;
    };

    /* LINE仮登録の承認・却下、LINE連携の解除 */
    if (in_array($action, ['line_approve', 'line_reject', 'line_unlink'], true) && !$useLine) {
        fail('LINEログインは使わない設定になっています。');
    }
    $lineId = (int) ($in['line_id'] ?? 0);
    if ($action === 'line_reject') {
        $st = $pdo->prepare('DELETE FROM line_accounts WHERE id = ? AND user_id IS NULL');
        $st->execute([$lineId]);
        $st->rowCount() > 0 ? json_out(['ok' => true]) : fail('この仮登録は、すでに処理されています。');
    }
    if ($action === 'line_unlink') {
        $row = line_find_by_user($id);
        if (!$row) {
            fail('LINEとの紐付けがありません。');
        }
        if ((int) $row['line_only'] === 1) {
            fail('パスワードが未設定のため、解除するとログインできなくなります。先にパスワードを設定して保存してください。');
        }
        $pdo->prepare('DELETE FROM line_accounts WHERE id = ?')->execute([$row['id']]);
        json_out(['ok' => true]);
    }
    if ($action === 'line_approve' && $id > 0) {   // 既存のユーザーに紐付けて承認
        $chk = $pdo->prepare('SELECT 1 FROM users WHERE id = ?');
        $chk->execute([$id]);
        if (!$chk->fetchColumn()) {
            fail('ユーザーが見つかりません。');
        }
        if (line_find_by_user($id)) {
            fail('このユーザーは、すでに別のLINEと紐付いています。');
        }
        $st = $pdo->prepare('UPDATE line_accounts SET user_id = ?, linked_at = NOW(), approved_by = ? WHERE id = ? AND user_id IS NULL');
        $st->execute([$id, $u['id'], $lineId]);
        $st->rowCount() > 0 ? json_out(['ok' => true]) : fail('この仮登録は、すでに処理されています。');
    }

    if (in_array($action, ['create', 'update', 'line_approve'], true)) {
        if (!isset(AUTH_LABELS[$auth])) {
            fail('権限が正しくありません。');
        }
        // 所属は必須（予定作成のみの人の閲覧範囲は「同じ所属」で決まるため）
        $chk = $pdo->prepare('SELECT 1 FROM departments WHERE id = ?');
        $chk->execute([$dept]);
        if ($dept <= 0 || !$chk->fetchColumn()) {
            fail('所属を選択してください。（所属マスタに登録がない場合は、先に所属マスタを登録してください）');
        }
        if ($action === 'update' && $id === (int) $u['id'] && $auth !== AUTH_ADMIN) {
            fail('ログイン中の自分自身の権限は変更できません（操作できなくなるのを防ぐため）。');
        }
        if ($user_id === '' || mb_strlen($user_id) > 50) {
            fail('ログインIDは1〜50文字で入力してください。');
        }
        if ($name === '' || mb_strlen($name) > 50) {
            fail('表示名は1〜50文字で入力してください。');
        }
        if ($action === 'create' && mb_strlen($pass) < 4) {
            fail('パスワードは4文字以上で入力してください。');
        }
        if ($action !== 'create' && $pass !== '' && mb_strlen($pass) < 4) {
            fail('パスワードは4文字以上で入力してください。');
        }
    }

    try {
        if ($action === 'create') {
            $pdo->prepare('INSERT INTO users (user_id, name, password, auth_flg, department_id, schedule_flg, create_by, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$user_id, $name, password_hash($pass, PASSWORD_DEFAULT), $auth, $dept, $sched, $u['id'], $u['id']]);
            json_out(['ok' => true, 'message' => '登録しました。']);
        }
        if ($action === 'line_approve') {   // 新しいユーザーを作って承認
            $pdo->beginTransaction();
            $lineOnly = $pass === '';        // 空欄なら、LINEでだけログインできるユーザーにする
            $pdo->prepare('INSERT INTO users (user_id, name, password, auth_flg, department_id, schedule_flg, create_by, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$user_id, $name, password_hash($lineOnly ? bin2hex(random_bytes(24)) : $pass, PASSWORD_DEFAULT), $auth, $dept, $sched, $u['id'], $u['id']]);
            $st = $pdo->prepare('UPDATE line_accounts SET user_id = ?, line_only = ?, linked_at = NOW(), approved_by = ? WHERE id = ? AND user_id IS NULL');
            $st->execute([(int) $pdo->lastInsertId(), $lineOnly ? 1 : 0, $u['id'], $lineId]);
            if ($st->rowCount() === 0) {
                $pdo->rollBack();
                fail('この仮登録は、すでに処理されています。');
            }
            $pdo->commit();
            json_out(['ok' => true]);
        }
        if ($action === 'update') {
            if ($pass !== '') {
                $pdo->prepare('UPDATE users SET user_id = ?, name = ?, password = ?, auth_flg = ?, department_id = ?, schedule_flg = ?, updated_by = ? WHERE id = ?')
                    ->execute([$user_id, $name, password_hash($pass, PASSWORD_DEFAULT), $auth, $dept, $sched, $u['id'], $id]);
                if ($useLine) {
                    $pdo->prepare('UPDATE line_accounts SET line_only = 0 WHERE user_id = ?')->execute([$id]);
                }
            } else {
                $pdo->prepare('UPDATE users SET user_id = ?, name = ?, auth_flg = ?, department_id = ?, schedule_flg = ?, updated_by = ? WHERE id = ?')
                    ->execute([$user_id, $name, $auth, $dept, $sched, $u['id'], $id]);
            }
            json_out(['ok' => true, 'message' => '更新しました。']);
        }
        if ($action === 'delete') {
            if ($id === (int) $u['id']) {
                fail('ログイン中のユーザー自身は削除できません。');
            }
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]); // 勤怠データも連動削除
            json_out(['ok' => true, 'message' => '削除しました。']);
        }
    } catch (PDOException $e) {
        $dup($e);
    }
    fail('不正なリクエストです。');
}

/* ---------- 画面 ---------- */
$users = db()->query(
    'SELECT u.id, u.user_id, u.name, u.auth_flg, u.department_id, u.schedule_flg, u.created_at, d.name AS department_name
       FROM users u LEFT JOIN departments d ON d.id = u.department_id ORDER BY u.id'
)->fetchAll();
$departments = master_departments();
$pending = $lineOf = [];
if ($useLine) {
    foreach (db()->query('SELECT * FROM line_accounts ORDER BY created_at, id')->fetchAll() as $l) {
        if ($l['user_id'] === null) {
            $pending[] = $l;
        } else {
            $lineOf[(int) $l['user_id']] = $l;
        }
    }
}

page_start('ユーザーマスタ', $u);
?>
<div class="toolbar">
  <h1 class="page-title">ユーザーマスタ</h1>
  <span class="spacer"></span>
  <button type="button" class="btn primary" id="btnNew">ユーザーを追加</button>
</div>

<?php if ($pending): ?>
<section class="pending" id="linePending">
  <h2>LINE仮登録の承認待ち（<?= count($pending) ?>件）</h2>
  <div class="table-wrap">
  <table class="grid">
    <thead><tr><th>お名前</th><th>LINEの名前</th><th>電話番号</th><th>連絡</th><th>申請日</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($pending as $l): ?>
      <tr data-line-id="<?= (int) $l['id'] ?>" data-name="<?= h($l['req_name']) ?>" data-line-name="<?= h($l['line_name']) ?>">
        <td><?= h($l['req_name']) ?></td><td><?= h($l['line_name']) ?></td><td><?= h($l['req_tel']) ?></td>
        <td class="remark"><?= h($l['req_memo']) ?></td><td class="num"><?= h(substr($l['created_at'], 0, 10)) ?></td>
        <td><button type="button" class="btn primary small approve">承認へ</button> <button type="button" class="btn danger small reject">却下</button></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>
<?php endif; ?>

<div class="table-wrap">
<table class="grid" id="usersGrid" data-me="<?= (int) $u['id'] ?>">
  <thead><tr><th>ID</th><th>ログインID</th><th>表示名</th><th>権限</th><th>所属</th><th>予定管理</th><?php if ($useLine): ?><th>LINE</th><?php endif; ?><th>登録日</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($users as $x): ?>
    <tr data-id="<?= (int) $x['id'] ?>" data-user-id="<?= h($x['user_id']) ?>" data-name="<?= h($x['name']) ?>" data-auth="<?= (int) $x['auth_flg'] ?>" data-dept="<?= (int) $x['department_id'] ?>" data-sched="<?= (int) $x['schedule_flg'] ?>" data-line="<?= h($lineOf[(int) $x['id']]['line_name'] ?? '') ?>">
      <td class="num"><?= (int) $x['id'] ?></td>
      <td><?= h($x['user_id']) ?></td>
      <td><?= h($x['name']) ?></td>
      <td><?= h(AUTH_LABELS[auth_role($x)]) ?></td>
      <td><?= $x['department_name'] !== null ? h($x['department_name']) : '<span class="badge red">未設定</span>' ?></td>
      <td><?= (int) $x['schedule_flg'] === 1 ? '対象' : '<span class="badge">対象外</span>' ?></td>
      <?php if ($useLine): ?><td><?= isset($lineOf[(int) $x['id']]) ? '<span class="badge green">連携済み</span>' : '<span class="badge">未連携</span>' ?></td><?php endif; ?>
      <td class="num"><?= h(substr($x['created_at'], 0, 10)) ?></td>
      <td><button type="button" class="btn small edit">編集</button></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<dialog id="userDlg" aria-labelledby="udTitle">
  <form method="dialog" id="userForm">
    <h2 id="udTitle">ユーザー</h2>
    <?php if ($useLine): ?>
    <div id="uApprove" hidden>
      <div class="line-who"><div><small>仮登録したLINE</small><span id="uLineName"></span></div></div>
      <label>登録のしかた
        <select id="uTarget">
          <option value="0">新しいユーザーとして登録</option>
          <?php foreach ($users as $x): if (isset($lineOf[(int) $x['id']])) continue; ?>
            <option value="<?= (int) $x['id'] ?>">「<?= h($x['name']) ?>」さんに紐付ける</option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>
    <?php endif; ?>
    <div id="uFields">
    <label>ログインID <input type="text" id="uLoginId" maxlength="50" required autocomplete="off"></label>
    <label>表示名 <input type="text" id="uName" maxlength="50" required autocomplete="off"></label>
    <label>パスワード <input type="password" id="uPass" autocomplete="new-password"></label>
    <p class="hint" id="uPassHint"></p>
    <label>所属 <span class="badge red">必須</span>
      <select id="uDept" required>
        <option value="">選択してください</option>
        <?php foreach ($departments as $d): ?>
          <option value="<?= (int) $d['id'] ?>"><?= h($d['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php if (!$departments): ?><p class="hint">所属マスタが空です。先に「マスタ → 所属マスタ」で所属を登録してください。</p><?php endif; ?>
    <label>予定管理
      <select id="uSched">
        <option value="1">対象（スケジュールの作業者に選べる）</option>
        <option value="0">対象外（作業者の選択肢に出さない）</option>
      </select>
    </label>
    <label>権限
      <select id="uAuth">
        <?php foreach (AUTH_LABELS as $v => $label): ?>
          <option value="<?= $v ?>"><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
    <p class="hint">管理者：すべての画面・操作／予定確認のみ：全員の予定を閲覧だけ／予定作成のみ：自分と同じ所属の人が担当の予定を参照でき、編集は自分が担当の予定だけ</p>
    </label>
    </div>
    <?php if ($useLine): ?>
    <p id="uLine" style="margin:1rem 0 0;font-size:.92rem" hidden>LINE：<strong id="uLineOf"></strong> と連携中　<button type="button" class="btn small" id="uUnlink">連携を解除</button></p>
    <?php endif; ?>
    <p class="alert" id="udErr" role="alert" hidden></p>
    <div class="dlg-btns">
      <button type="button" class="btn danger" id="uDelete">削除</button>
      <span class="spacer"></span>
      <button type="button" class="btn" id="uCancel">キャンセル</button>
      <button type="submit" class="btn primary" id="uSave">保存</button>
    </div>
  </form>
</dialog>
<?php page_end('users.js'); ?>
