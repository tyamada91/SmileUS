<?php
/**
 * smile-us.com 側の設定例。
 *
 * 使い方:
 *   1. このファイルを同じディレクトリの config.php にコピーする
 *   2. CHANGE_ME / UNKNOWN_ を実値へ置き換える
 *   3. config.php は Git に含めない（.gitignore 済み）
 *
 * smileus_jet のダンプは未提供。users.sc_regist と item.key_item 以外の
 * テーブル名・列名・結合はすべて未確認の仮定であり、確定スキーマではない。
 * UNKNOWN_ で始まる値は起動時に拒否する。
 */

return [
    // smileus_jet への接続。ホスト・ユーザー・パスワードは環境に合わせて記入する。
    'db' => [
        'host' => 'CHANGE_ME_SMILEUS_JET_HOST',
        'port' => 3306,
        'name' => 'smileus_jet',
        'user' => 'CHANGE_ME_SMILEUS_JET_USER',
        'pass' => 'CHANGE_ME_SMILEUS_JET_PASSWORD',
        'charset' => 'utf8mb4',
    ],

    /**
     * 注文履歴スキーマ（すべて仮定。ダンプで確認するまで本番値として扱わない）。
     *
     * ユーザーが述べた事実:
     *   - データベース名 smileus_jet
     *   - item.key_item が 2952 / 2953 / 2954
     *   - users.sc_regist が 1 以外
     *   - 医院名・住所・電話番号が必要
     *   - 過去3か月の購入
     *
     * 仮定:
     *   - 医院名・住所・電話番号は users 表にある
     *   - 注文ヘッダ表と注文明細表が別にあり、users → orders → order_items → item で結合できる
     *   - 「過去3か月」は注文ヘッダの日時列で判定する
     */
    'schema' => [
        'users_table' => 'users',
        'users_id_column' => 'UNKNOWN_USERS_ID_COLUMN',
        'users_sc_regist_column' => 'sc_regist',
        'users_clinic_name_column' => 'UNKNOWN_USERS_CLINIC_NAME_COLUMN',
        'users_address_column' => 'UNKNOWN_USERS_ADDRESS_COLUMN',
        'users_phone_column' => 'UNKNOWN_USERS_PHONE_COLUMN',
        // 郵便番号列が無ければ空文字のままにする（任意）。
        'users_zip_column' => '',

        'item_table' => 'item',
        'item_id_column' => 'UNKNOWN_ITEM_ID_COLUMN',
        'item_key_item_column' => 'key_item',

        'orders_table' => 'UNKNOWN_ORDERS_TABLE',
        'orders_id_column' => 'UNKNOWN_ORDERS_ID_COLUMN',
        'orders_user_id_column' => 'UNKNOWN_ORDERS_USER_ID_COLUMN',
        // 過去3か月の判定に使う日時列。DATE / DATETIME / TIMESTAMP を想定。
        'orders_date_column' => 'UNKNOWN_ORDERS_DATE_COLUMN',

        'order_items_table' => 'UNKNOWN_ORDER_ITEMS_TABLE',
        'order_items_order_id_column' => 'UNKNOWN_ORDER_ITEMS_ORDER_ID_COLUMN',
        'order_items_item_id_column' => 'UNKNOWN_ORDER_ITEMS_ITEM_ID_COLUMN',
    ],

    // 対象商品。ユーザー指定。
    'key_items' => [2952, 2953, 2954],

    // 過去何か月分か。ユーザー指定は 3。
    'lookback_months' => 3,

    // smile-concepts.net の登録エンドポイント。https 以外は拒否する。
    'endpoint_url' => 'https://smile-concepts.net/register-dentist.php',

    // 両サイトで同じ値にする共有秘密。CHANGE_ME のままでは起動しない。
    'shared_secret' => 'CHANGE_ME_SHARED_SECRET',

    // リモート呼び出しのタイムアウト秒。
    'http_timeout_seconds' => 30,
];
