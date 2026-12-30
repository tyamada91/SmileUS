<?php
/**
 * smile-concepts.net 側の設定例。
 *
 * 使い方:
 *   1. このファイルを同じディレクトリの config.php にコピーする
 *   2. CHANGE_ME を実値へ置き換える
 *   3. config.php は Git に含めない（.gitignore 済み）
 *
 * DB 認証情報はここには書かない。register-dentist.php が WordPress の
 * wp-config.php（wp-load.php 経由）から読む。
 */

return [
    // smile-us.com 側と同じ共有秘密。
    'shared_secret' => 'CHANGE_ME_SHARED_SECRET',

    // WordPress の wp-load.php への絶対パス。環境に合わせて変更する。
    // Bitnami の例: /opt/bitnami/wordpress/wp-load.php
    'wp_load_path' => 'CHANGE_ME_WP_LOAD_PATH',

    // 新規 dentist 投稿の post_author。ダンプでは 498/499 件が 3。
    'post_author' => 3,

    // 署名タイムスタンプの許容秒。
    'max_skew_seconds' => 300,

    /**
     * リバースプロキシ配下で HTTPS 判定に X-Forwarded-Proto を使う場合のみ true。
     * 信頼できないプロキシでは false のままにする。
     */
    'trust_forwarded_proto' => false,
];
