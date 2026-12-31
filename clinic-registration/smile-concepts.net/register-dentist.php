<?php
/**
 * smile-concepts.net 上の取り扱い歯科医院登録エンドポイント。
 *
 * smile-us.com からの HTTPS POST だけを受け付ける。
 * WordPress の wp-load.php を読み込み、wp-config.php の DB 認証情報で
 * dentist 投稿を作成する。
 *
 * ダンプで確認した保存形式:
 *   - 専用テーブルは無い
 *   - wp_posts.post_type = dentist
 *   - ACF メタ: zip, address, phone, email, url, googlemap
 *     および対応する _zip などの field key
 *   - タクソノミー prefecture（住所先頭の都道府県から付与）
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$configPath = __DIR__ . '/config.php';
if (!is_readable($configPath)) {
    smileconcepts_json(500, ['ok' => false, 'error' => 'server config missing']);
}
/** @var array $config */
$config = require $configPath;

if (!smileconcepts_request_is_https($config)) {
    smileconcepts_json(403, ['ok' => false, 'error' => 'https required']);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    smileconcepts_json(405, ['ok' => false, 'error' => 'post required']);
}

$secret = (string) ($config['shared_secret'] ?? '');
if ($secret === '' || str_starts_with($secret, 'CHANGE_ME')) {
    smileconcepts_json(500, ['ok' => false, 'error' => 'server secret not configured']);
}

$rawBody = file_get_contents('php://input');
if ($rawBody === false) {
    smileconcepts_json(400, ['ok' => false, 'error' => 'empty body']);
}

$timestamp = (string) ($_SERVER['HTTP_X_SMILEUS_TIMESTAMP'] ?? '');
$signature = (string) ($_SERVER['HTTP_X_SMILEUS_SIGNATURE'] ?? '');
if (!smileconcepts_verify_signature($secret, $timestamp, $rawBody, $signature, (int) ($config['max_skew_seconds'] ?? 300))) {
    smileconcepts_json(401, ['ok' => false, 'error' => 'invalid signature']);
}

$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    smileconcepts_json(400, ['ok' => false, 'error' => 'invalid json']);
}

$clinicName = trim((string) ($payload['clinic_name'] ?? ''));
$address = trim((string) ($payload['address'] ?? ''));
$phone = trim((string) ($payload['phone'] ?? ''));
$zip = trim((string) ($payload['zip'] ?? ''));

if ($clinicName === '' || $address === '' || $phone === '') {
    smileconcepts_json(400, ['ok' => false, 'error' => 'clinic_name, address, phone are required']);
}

$wpLoad = (string) ($config['wp_load_path'] ?? '');
if ($wpLoad === '' || str_starts_with($wpLoad, 'CHANGE_ME') || !is_readable($wpLoad)) {
    smileconcepts_json(500, ['ok' => false, 'error' => 'wp-load.php not readable']);
}

$wpConfig = dirname($wpLoad) . '/wp-config.php';
if (!is_readable($wpConfig)) {
    smileconcepts_json(500, ['ok' => false, 'error' => 'wp-config.php not readable']);
}

// wp-load.php が wp-config.php を読み、DB 認証情報を使って WordPress を起動する。
require_once $wpLoad;

if (!post_type_exists('dentist')) {
    smileconcepts_json(500, ['ok' => false, 'error' => 'dentist post type missing']);
}

$existingId = smileconcepts_find_existing_dentist($clinicName, $address, $phone);
if ($existingId !== null) {
    smileconcepts_json(200, [
        'ok' => true,
        'created' => false,
        'duplicate' => true,
        'post_id' => $existingId,
    ]);
}

$postId = wp_insert_post([
    'post_type' => 'dentist',
    'post_status' => 'draft',
    'post_title' => $clinicName,
    'post_content' => '',
    'post_excerpt' => '',
    'comment_status' => 'closed',
    'ping_status' => 'closed',
    'post_author' => (int) ($config['post_author'] ?? 3),
], true);

if (is_wp_error($postId) || !$postId) {
    smileconcepts_json(500, ['ok' => false, 'error' => 'failed to insert dentist post']);
}

if ($zip === '') {
    $zip = smileconcepts_extract_zip($address);
}

smileconcepts_write_acf_fields((int) $postId, [
    'zip' => $zip,
    'address' => $address,
    'phone' => $phone,
    'email' => '',
    'url' => '',
    'googlemap' => [
        'address' => $address,
    ],
]);

smileconcepts_assign_prefecture((int) $postId, $address);

smileconcepts_json(200, [
    'ok' => true,
    'created' => true,
    'duplicate' => false,
    'post_id' => (int) $postId,
]);

function smileconcepts_json(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function smileconcepts_request_is_https(array $config): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
        return true;
    }
    if (!empty($config['trust_forwarded_proto'])) {
        $forwarded = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($forwarded === 'https') {
            return true;
        }
    }
    return false;
}

function smileconcepts_verify_signature(
    string $secret,
    string $timestamp,
    string $body,
    string $signature,
    int $maxSkew
): bool {
    if ($timestamp === '' || $signature === '' || !ctype_digit($timestamp)) {
        return false;
    }
    if (abs(time() - (int) $timestamp) > $maxSkew) {
        return false;
    }
    $expected = hash_hmac('sha256', $timestamp . "\n" . $body, $secret);
    return hash_equals($expected, $signature);
}

function smileconcepts_normalize_text(string $value): string
{
    $value = trim($value);
    $value = preg_replace('/\s+/u', '', $value) ?? $value;
    return mb_strtolower($value, 'UTF-8');
}

function smileconcepts_normalize_phone(string $value): string
{
    $digits = preg_replace('/\D+/', '', $value);
    return $digits ?? '';
}

/**
 * 同じ医院の再実行で投稿を増やさない。
 * 医院名+電話、または医院名+住所が一致すれば既存とみなす。
 * ダンプ上、医院名だけ・電話だけが重複する既存医院があるため、単独一致では判定しない。
 */
function smileconcepts_find_existing_dentist(string $clinicName, string $address, string $phone): ?int
{
    $wantName = smileconcepts_normalize_text($clinicName);
    $wantAddress = smileconcepts_normalize_text($address);
    $wantPhone = smileconcepts_normalize_phone($phone);

    // 未ログインのエンドポイントでも draft を既存扱いにする。
    // 公開済み投稿は照合するだけで更新しない。
    global $wpdb;
    $postIds = $wpdb->get_col(
        "SELECT ID FROM {$wpdb->posts}
         WHERE post_type = 'dentist'
           AND post_status NOT IN ('trash', 'auto-draft')"
    );

    foreach ($postIds as $postId) {
        $postId = (int) $postId;
        $existingName = smileconcepts_normalize_text((string) get_the_title($postId));
        $existingAddress = smileconcepts_normalize_text((string) get_post_meta($postId, 'address', true));
        $existingPhone = smileconcepts_normalize_phone((string) get_post_meta($postId, 'phone', true));

        $nameMatch = ($wantName !== '' && $wantName === $existingName);
        $addressMatch = ($wantAddress !== '' && $wantAddress === $existingAddress);
        $phoneMatch = ($wantPhone !== '' && $wantPhone === $existingPhone);

        if (($nameMatch && $phoneMatch) || ($nameMatch && $addressMatch)) {
            return $postId;
        }
    }

    return null;
}

/**
 * ダンプ上の ACF フィールド名と field key でメタを書く。
 * ACF が有効なら update_field を優先する。
 *
 * @param array<string,mixed> $fields
 */
function smileconcepts_write_acf_fields(int $postId, array $fields): void
{
    $keys = [
        'zip' => 'field_656e593942c4d',
        'address' => 'field_656e592942c4c',
        'phone' => 'field_656e594842c4e',
        'email' => 'field_656e595342c4f',
        'url' => 'field_656ef8c7bd97f',
        'googlemap' => 'field_656e596942c50',
    ];

    foreach ($fields as $name => $value) {
        if (!isset($keys[$name])) {
            continue;
        }
        if (function_exists('update_field')) {
            update_field($keys[$name], $value, $postId);
            continue;
        }
        update_post_meta($postId, $name, $value);
        update_post_meta($postId, '_' . $name, $keys[$name]);
    }
}

function smileconcepts_extract_zip(string $address): string
{
    if (preg_match('/(\d{3})-?(\d{4})/', $address, $m)) {
        return $m[1] . '-' . $m[2];
    }
    return '';
}

/**
 * 住所先頭の都道府県を prefecture タクソノミーへ付ける。
 * ダンプでは 47 都道府県が登録済み。470/499 件に付与されていた。
 */
function smileconcepts_assign_prefecture(int $postId, string $address): void
{
    $prefectures = [
        '北海道', '青森県', '岩手県', '宮城県', '秋田県', '山形県', '福島県',
        '茨城県', '栃木県', '群馬県', '埼玉県', '千葉県', '東京都', '神奈川県',
        '新潟県', '富山県', '石川県', '福井県', '山梨県', '長野県', '岐阜県',
        '静岡県', '愛知県', '三重県', '滋賀県', '京都府', '大阪府', '兵庫県',
        '奈良県', '和歌山県', '鳥取県', '島根県', '岡山県', '広島県', '山口県',
        '徳島県', '香川県', '愛媛県', '高知県', '福岡県', '佐賀県', '長崎県',
        '熊本県', '大分県', '宮崎県', '鹿児島県', '沖縄県',
    ];

    foreach ($prefectures as $prefecture) {
        if (str_starts_with($address, $prefecture)) {
            wp_set_object_terms($postId, $prefecture, 'prefecture', false);
            return;
        }
    }

    // 住所先頭に無い場合でも、本文中の都道府県名が1つだけならそれを使う。
    $found = [];
    foreach ($prefectures as $prefecture) {
        if (str_contains($address, $prefecture)) {
            $found[] = $prefecture;
        }
    }
    if (count($found) === 1) {
        wp_set_object_terms($postId, $found[0], 'prefecture', false);
    }
}
