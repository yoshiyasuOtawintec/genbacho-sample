<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/master_lib.php';

$u = require_admin();
master_page([
    'table'  => 'departments',
    'title'  => '所属マスタ',
    'script' => 'departments.php',
    'fields' => [
        'name'       => ['label' => '所属名', 'type' => 'text', 'max' => 50, 'required' => true],
        'sort_order' => ['label' => '表示順', 'type' => 'int', 'default' => '0', 'hint' => '小さい順に表示されます'],
    ],
    'list'   => ['name', 'sort_order'],
    'order'  => 'sort_order, id',
    'in_use' => 'この所属に属しているユーザーがいるため削除できません。先にユーザーの所属を変更してください。',
    'delete_confirm' => 'この所属を削除します。よろしいですか？',
], $u);
