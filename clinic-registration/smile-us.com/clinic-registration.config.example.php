<?php
/**
 * smile-us.com 側の設定例。
 *
 * 使い方:
 *   1. このファイルを同じディレクトリの clinic-registration.config.php にコピーする
 *   2. CHANGE_ME の接続情報と共有秘密を実値へ置き換える
 *   3. clinic-registration.config.php は Git に含めない（.gitignore 済み）
 *
 * smile-us.com には既存の config.php があるため、この登録処理は別名を使う。
 *
 * 下の schema は smileus_jet ダンプで確認した実名。
 * ユーザー発言の item.key_item は、実テーブルでは itemitem.key_item。
 * item という表はダンプに無い。
 */

return [
    // smileus_jet への接続。ホスト・ユーザー・パスワードは環境に合わせて記入する。
    'db' => [
        'host' => 'CHANGE_ME_SMILEUS_JET_HOST',
        'port' => 3306,
        'name' => 'smileus_jet',
        'user' => 'CHANGE_ME_SMILEUS_JET_USER',
        'pass' => 'CHANGE_ME_SMILEUS_JET_PASSWORD',
        // ダンプ上の対象表は utf8mb3。接続は utf8mb4 でよい。
        'charset' => 'utf8mb4',
    ],

    /**
     * smileus_jet で確認したスキーマ。
     *
     * 結合:
     *   users.key_user = orders.code_user
     *   orders.key_order = order_detail.code_order
     *   order_detail.code_item = itemitem.key_item
     *     （code_item は varchar。対象商品では '2952' のように key_item が入る）
     *
     * 医院情報は users にある。
     *   医院名: company
     *   住所: pref + address1 + address2 + address3
     *   電話: tel
     *   郵便番号: zip
     *
     * 過去3か月: orders.date_order（DATE）
     */
    'schema' => [
        'users_table' => 'users',
        'users_id_column' => 'key_user',
        'users_sc_regist_column' => 'sc_regist',
        'users_clinic_name_column' => 'company',
        'users_pref_column' => 'pref',
        'users_address1_column' => 'address1',
        'users_address2_column' => 'address2',
        'users_address3_column' => 'address3',
        'users_phone_column' => 'tel',
        'users_zip_column' => 'zip',

        'item_table' => 'itemitem',
        'item_key_item_column' => 'key_item',

        'orders_table' => 'orders',
        'orders_id_column' => 'key_order',
        'orders_user_id_column' => 'code_user',
        'orders_date_column' => 'date_order',
        'orders_status_column' => 'status_order',
        'orders_test_column' => 'test',
        'orders_hidden_column' => 'hidden',

        'order_items_table' => 'order_detail',
        'order_items_order_id_column' => 'code_order',
        'order_items_item_id_column' => 'code_item',
    ],

    // 対象商品。ユーザー指定。ダンプ上も itemitem.key_item 2952/2953/2954。
    'key_items' => [2952, 2953, 2954],

    // 過去何か月分か。ユーザー指定は 3。判定列は orders.date_order。
    'lookback_months' => 3,

    /**
     * テスト注文・非表示注文の除外。
     * ダンプ上 orders.test / orders.hidden は 0 または 1 のみ。
     * 列名と 0/1 の値から、1 をテスト / 非表示とみなす。
     */
    'exclude_test_value' => 1,
    'exclude_hidden_value' => 1,

    /**
     * キャンセルとみなす orders.status_order の値。
     * ユーザー確認: status_order = 10 がキャンセル。
     */
    'cancelled_status_values' => [10],

    // smile-concepts.net の登録エンドポイント。https 以外は拒否する。
    'endpoint_url' => 'https://smile-concepts.net/register-dentist.php',

    // 両サイトで同じ値にする共有秘密。CHANGE_ME のままでは起動しない。
    'shared_secret' => 'CHANGE_ME_SHARED_SECRET',

    // リモート呼び出しのタイムアウト秒。
    'http_timeout_seconds' => 30,

    /**
     * 新規登録医院の通知。reservation_mailqueue へ INSERT する。
     * PHP の mail() や外部 SMTP は使わない。
     * ダンプ上、全列が NOT NULL で DEFAULT は無い。未送信は sent_timestamp = 0。
     * address_from / name_from は運用値を入れる。
     */
    'mail' => [
        'to' => 'info@smile-us.com',
        'from' => 'CHANGE_ME_MAIL_FROM',
        'from_name' => 'SmileUS',
        'reply' => '',
        'reply_name' => '',
        'subject' => '取り扱い歯科医院の新規登録',
    ],
];
