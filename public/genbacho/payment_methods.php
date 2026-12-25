<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/master_lib.php';

$u = require_admin();
master_page([
    'table'  => 'payment_methods',
    'title'  => '入金方法マスタ',
    'script' => 'payment_methods.php',
    'fields' => [
        'name'       => ['label' => '入金方法名', 'type' => 'text', 'max' => 50, 'required' => true],
        'sort_order' => ['label' => '表示順',     'type' => 'int', 'default' => '0', 'hint' => '小さい順に表示されます'],
    ],
    'list'   => ['name', 'sort_order'],
    'order'  => 'sort_order, id',
    'delete_confirm' => 'この入金方法を削除します。よろしいですか？（使用済みのスケジュールは「未設定」になります）',
], $u);
