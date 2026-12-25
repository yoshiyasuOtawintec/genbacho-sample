<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/master_lib.php';

$u = require_admin();
master_page([
    'table'  => 'weathers',
    'title'  => '天気マスタ',
    'script' => 'weathers.php',
    'fields' => [
        'name'       => ['label' => '天気名', 'type' => 'text', 'max' => 50, 'required' => true],
        'sort_order' => ['label' => '表示順', 'type' => 'int', 'default' => '0', 'hint' => '小さい順に表示されます'],
    ],
    'list'   => ['name', 'sort_order'],
    'order'  => 'sort_order, id',
    'delete_confirm' => 'この天気を削除します。よろしいですか？（使用済みのスケジュールは「未設定」になります）',
], $u);
