<?php
declare(strict_types=1);
require __DIR__ . '/inc/common.php';
require __DIR__ . '/inc/master_lib.php';

$u = require_admin();
master_page([
    'table'  => 'customers',
    'title'  => '顧客マスタ',
    'script' => 'customers.php',
    'search' => true,
    'fields' => [
        'name'      => ['label' => '顧客名',       'type' => 'text',  'max' => 100, 'required' => true],
        'tel'       => ['label' => '電話番号',     'type' => 'tel',   'max' => 20],
        'zip_code'  => ['label' => '郵便番号',     'type' => 'text',  'max' => 10],
        'address_1' => ['label' => '住所1',        'type' => 'text',  'max' => 255],
        'address_2' => ['label' => '住所2',        'type' => 'text',  'max' => 255, 'hint' => '建物名・部屋番号など'],
        'mail'      => ['label' => 'メールアドレス', 'type' => 'email', 'max' => 255],
        'bank_name'         => ['label' => '銀行名',   'type' => 'text', 'max' => 100],
        'bank_branch'       => ['label' => '銀行支店', 'type' => 'text', 'max' => 100],
        'bank_account_type' => ['label' => '口座種類', 'type' => 'select', 'options' => ['普通', '当座', '貯蓄', 'その他']],
        'bank_account_no'   => ['label' => '口座番号', 'type' => 'text', 'max' => 20, 'inputmode' => 'numeric'],
    ],
    'list'   => ['name', 'tel', 'address_1'],
    'order'  => 'name, id',
    'in_use' => 'この顧客はスケジュールで使用されているため削除できません。',
    'delete_confirm' => 'この顧客を削除します。よろしいですか？',
], $u);
