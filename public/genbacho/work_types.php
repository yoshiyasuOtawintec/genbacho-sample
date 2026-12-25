<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/master_lib.php';

$u = require_admin();
master_page([
    'table'  => 'work_types',
    'title'  => '作業内容マスタ',
    'script' => 'work_types.php',
    'fields' => [
        'name'       => ['label' => '作業内容名', 'type' => 'text',  'max' => 100, 'required' => true],
        'color_code' => ['label' => 'カレンダーの色', 'type' => 'color', 'default' => '#27408b'],
        'unit_price' => ['label' => '単価（円）', 'type' => 'int', 'format' => 'yen', 'default' => '0'],
        'sort_order' => ['label' => '表示順',     'type' => 'int', 'default' => '0', 'hint' => '小さい順に表示されます'],
    ],
    'list'   => ['name', 'color_code', 'unit_price', 'sort_order'],
    'order'  => 'sort_order, id',
    'in_use' => 'この作業内容はスケジュールで使用されているため削除できません。',
    'delete_confirm' => 'この作業内容を削除します。よろしいですか？',
], $u);
