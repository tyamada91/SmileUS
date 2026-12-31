<?php
/**
 * smile-us.com で実行する取り扱い歯科医院の自動登録バッチ。
 *
 * smileus_jet から対象顧客を抽出し、HTTPS で smile-concepts.net の
 * register-dentist.php へ送る。リモートが成功を返したユーザーだけ
 * users.sc_regist を 1 にする。
 *
 * 実行例:
 *   php register-handling-clinics.php
 *   php register-handling-clinics.php --dry-run
 *
 * スキーマは smileus_jet ダンプで確認済み。詳細は clinic-registration.config.example.php を見ること。
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "このスクリプトは CLI からのみ実行できます。\n");
    exit(1);
}

$dryRun = in_array('--dry-run', $argv, true);
$configPath = __DIR__ . '/clinic-registration.config.php';
if (!is_readable($configPath)) {
    fwrite(STDERR, "clinic-registration.config.php がありません。clinic-registration.config.example.php をコピーして値を入れてください。\n");
    exit(1);
}

/** @var array $config */
$config = require $configPath;
smileus_assert_config($config);

$candidates = smileus_fetch_candidates($config);
fwrite(STDOUT, sprintf("対象件数: %d\n", count($candidates)));

if ($dryRun) {
    foreach ($candidates as $row) {
        fwrite(STDOUT, sprintf("[dry-run] user_id=%s\n", $row['user_id']));
    }
    exit(0);
}

$ok = 0;
$failed = 0;
$newlyRegistered = [];
foreach ($candidates as $row) {
    $userId = $row['user_id'];
    $clinicName = trim((string) $row['clinic_name']);
    $address = trim((string) $row['address']);
    $phone = trim((string) $row['phone']);
    $zip = isset($row['zip']) ? trim((string) $row['zip']) : '';

    if ($clinicName === '' || $address === '' || $phone === '') {
        fwrite(STDERR, sprintf("skip user_id=%s: 医院名・住所・電話のいずれかが空です\n", $userId));
        $failed++;
        continue;
    }

    $result = smileus_register_remote($config, [
        'source_user_id' => $userId,
        'clinic_name' => $clinicName,
        'address' => $address,
        'phone' => $phone,
        'zip' => $zip,
    ]);

    if (!$result['ok']) {
        fwrite(STDERR, sprintf(
            "fail user_id=%s: %s\n",
            $userId,
            $result['error']
        ));
        $failed++;
        continue;
    }

    // リモート成功後にだけ sc_regist を更新する。
    if (!smileus_mark_registered($config, $userId)) {
        fwrite(STDERR, sprintf(
            "warn user_id=%s: リモート登録は成功したが sc_regist の更新に失敗しました\n",
            $userId
        ));
        $failed++;
        continue;
    }

    fwrite(STDOUT, sprintf(
        "ok user_id=%s post_id=%s created=%s\n",
        $userId,
        $result['post_id'] ?? '',
        !empty($result['created']) ? '1' : '0'
    ));
    $ok++;

    if (!empty($result['created'])) {
        $newlyRegistered[] = [
            'customer_number' => $userId,
            'clinic_name' => $clinicName,
            'address' => $address,
            'phone' => $phone,
        ];
    }
}

$mailFailed = false;
if ($newlyRegistered === []) {
    fwrite(STDOUT, "新規登録が無いため reservation_mailqueue へは書き込みません。\n");
} elseif (!smileus_queue_registration_mail($config, $newlyRegistered)) {
    $mailFailed = true;
    fwrite(STDERR, "mailqueue 失敗: リモート登録と sc_regist は維持し、通知メール行の挿入だけ失敗しました。\n");
} else {
    fwrite(STDOUT, sprintf("mailqueue 登録: 新規 %d 件を info 宛に積みました。\n", count($newlyRegistered)));
}

fwrite(STDOUT, sprintf("完了: success=%d failed=%d mail_failed=%d\n", $ok, $failed, $mailFailed ? 1 : 0));
exit(($failed > 0 || $mailFailed) ? 2 : 0);

/**
 * 設定の必須項目とプレースホルダ残りを検査する。
 */
function smileus_assert_config(array $config): void
{
    $required = [
        ['db', 'host'],
        ['db', 'name'],
        ['db', 'user'],
        ['db', 'pass'],
        ['endpoint_url'],
        ['shared_secret'],
        ['mail', 'to'],
        ['mail', 'from'],
        ['mail', 'from_name'],
        ['mail', 'subject'],
    ];
    foreach ($required as $path) {
        $value = $config;
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                fwrite(STDERR, '設定不足: ' . implode('.', $path) . "\n");
                exit(1);
            }
            $value = $value[$key];
        }
        if (!is_string($value) && !is_numeric($value)) {
            fwrite(STDERR, '設定が不正: ' . implode('.', $path) . "\n");
            exit(1);
        }
        smileus_reject_placeholder((string) $value, implode('.', $path));
    }

    $endpoint = (string) $config['endpoint_url'];
    if (!preg_match('#^https://#i', $endpoint)) {
        fwrite(STDERR, "endpoint_url は https:// で始まる必要があります。\n");
        exit(1);
    }

    if (empty($config['schema']) || !is_array($config['schema'])) {
        fwrite(STDERR, "schema 設定がありません。\n");
        exit(1);
    }

    $optionalEmpty = ['users_zip_column', 'users_address2_column', 'users_address3_column'];
    foreach ($config['schema'] as $key => $value) {
        if (in_array($key, $optionalEmpty, true) && $value === '') {
            continue;
        }
        if (!is_string($value) || $value === '') {
            fwrite(STDERR, "schema.$key が空です。\n");
            exit(1);
        }
        smileus_reject_placeholder($value, 'schema.' . $key);
        smileus_assert_ident($value, 'schema.' . $key);
    }

    if (empty($config['key_items']) || !is_array($config['key_items'])) {
        fwrite(STDERR, "key_items がありません。\n");
        exit(1);
    }
    $months = (int) ($config['lookback_months'] ?? 0);
    if ($months < 1) {
        fwrite(STDERR, "lookback_months は 1 以上にしてください。\n");
        exit(1);
    }

    foreach (['exclude_test_value', 'exclude_hidden_value'] as $flagKey) {
        if (!array_key_exists($flagKey, $config) || !is_numeric($config[$flagKey])) {
            fwrite(STDERR, "$flagKey が不正です。\n");
            exit(1);
        }
    }

    if (!isset($config['cancelled_status_values']) || !is_array($config['cancelled_status_values'])) {
        fwrite(STDERR, "cancelled_status_values は配列にしてください。\n");
        exit(1);
    }
    foreach ($config['cancelled_status_values'] as $statusValue) {
        if (!is_numeric($statusValue)) {
            fwrite(STDERR, "cancelled_status_values は数値だけにしてください。\n");
            exit(1);
        }
    }
}

function smileus_reject_placeholder(string $value, string $label): void
{
    if ($value === '' || str_starts_with($value, 'CHANGE_ME') || str_starts_with($value, 'UNKNOWN_')) {
        fwrite(STDERR, "$label が未設定のプレースホルダです。clinic-registration.config.php を実値へ更新してください。\n");
        exit(1);
    }
}

function smileus_assert_ident(string $value, string $label): void
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $value)) {
        fwrite(STDERR, "$label は英数字とアンダースコアだけにしてください。\n");
        exit(1);
    }
}

function smileus_quote_ident(string $ident): string
{
    smileus_assert_ident($ident, $ident);
    return '`' . $ident . '`';
}

function smileus_db(array $config): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = $config['db'];
    $mysqli = new mysqli(
        (string) $db['host'],
        (string) $db['user'],
        (string) $db['pass'],
        (string) $db['name'],
        (int) ($db['port'] ?? 3306)
    );
    $mysqli->set_charset((string) ($db['charset'] ?? 'utf8mb4'));
    return $mysqli;
}

/**
 * 対象顧客を取得する。
 *
 * 過去3か月の判定は orders.date_order に対して
 * `>= DATE_SUB(CURDATE(), INTERVAL N MONTH)` を使う。
 *
 * @return list<array{user_id:mixed,clinic_name:mixed,address:mixed,phone:mixed,zip?:mixed}>
 */
function smileus_fetch_candidates(array $config): array
{
    $s = $config['schema'];
    $users = smileus_quote_ident($s['users_table']);
    $usersId = smileus_quote_ident($s['users_id_column']);
    $scRegist = smileus_quote_ident($s['users_sc_regist_column']);
    $clinic = smileus_quote_ident($s['users_clinic_name_column']);
    $pref = smileus_quote_ident($s['users_pref_column']);
    $address1 = smileus_quote_ident($s['users_address1_column']);
    $phone = smileus_quote_ident($s['users_phone_column']);
    $item = smileus_quote_ident($s['item_table']);
    $keyItem = smileus_quote_ident($s['item_key_item_column']);
    $orders = smileus_quote_ident($s['orders_table']);
    $ordersId = smileus_quote_ident($s['orders_id_column']);
    $ordersUser = smileus_quote_ident($s['orders_user_id_column']);
    $ordersDate = smileus_quote_ident($s['orders_date_column']);
    $ordersStatus = smileus_quote_ident($s['orders_status_column']);
    $ordersTest = smileus_quote_ident($s['orders_test_column']);
    $ordersHidden = smileus_quote_ident($s['orders_hidden_column']);
    $orderItems = smileus_quote_ident($s['order_items_table']);
    $oiOrder = smileus_quote_ident($s['order_items_order_id_column']);
    $oiItem = smileus_quote_ident($s['order_items_item_id_column']);

    $addressParts = ["IFNULL(u.$pref, '')", "IFNULL(u.$address1, '')"];
    foreach (['users_address2_column', 'users_address3_column'] as $optionalAddress) {
        if (!empty($s[$optionalAddress])) {
            $col = smileus_quote_ident($s[$optionalAddress]);
            $addressParts[] = "IFNULL(u.$col, '')";
        }
    }
    $addressExpr = 'TRIM(CONCAT(' . implode(', ', $addressParts) . '))';

    $zipSelect = '';
    if (!empty($s['users_zip_column'])) {
        $zipSelect = ', u.' . smileus_quote_ident($s['users_zip_column']) . ' AS zip';
    }

    $placeholders = implode(',', array_fill(0, count($config['key_items']), '?'));
    $months = (int) $config['lookback_months'];
    $excludeTest = (int) $config['exclude_test_value'];
    $excludeHidden = (int) $config['exclude_hidden_value'];

    $cancelSql = '';
    $cancelValues = array_map('intval', $config['cancelled_status_values']);
    if ($cancelValues !== []) {
        $cancelPlaceholders = implode(',', array_fill(0, count($cancelValues), '?'));
        $cancelSql = " AND o.$ordersStatus NOT IN ($cancelPlaceholders)";
    }

    // order_detail.code_item は varchar。対象商品では itemitem.key_item が文字で入る。
    // テスト注文、非表示注文、キャンセル注文（status_order = 10）は除外する。
    $sql = "SELECT DISTINCT
                u.$usersId AS user_id,
                u.$clinic AS clinic_name,
                $addressExpr AS address,
                u.$phone AS phone
                $zipSelect
            FROM $users u
            INNER JOIN $orders o ON o.$ordersUser = u.$usersId
            INNER JOIN $orderItems oi ON oi.$oiOrder = o.$ordersId
            INNER JOIN $item i ON i.$keyItem = CAST(oi.$oiItem AS UNSIGNED)
            WHERE i.$keyItem IN ($placeholders)
              AND o.$ordersDate >= DATE_SUB(CURDATE(), INTERVAL $months MONTH)
              AND o.$ordersTest <> $excludeTest
              AND o.$ordersHidden <> $excludeHidden
              $cancelSql
              AND (u.$scRegist IS NULL OR u.$scRegist <> 1)";

    $mysqli = smileus_db($config);
    $stmt = $mysqli->prepare($sql);
    $types = str_repeat('i', count($config['key_items']) + count($cancelValues));
    $values = array_merge(array_map('intval', $config['key_items']), $cancelValues);
    $stmt->bind_param($types, ...$values);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();
    $mysqli->close();
    return $rows;
}

/**
 * HTTPS + TLS 検証付きで smile-concepts.net へ登録依頼する。
 *
 * @return array{ok:bool,error?:string,post_id?:mixed,created?:bool}
 */
function smileus_register_remote(array $config, array $payload): array
{
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        return ['ok' => false, 'error' => 'JSON エンコードに失敗しました'];
    }

    $timestamp = (string) time();
    $signature = hash_hmac('sha256', $timestamp . "\n" . $body, (string) $config['shared_secret']);

    $ch = curl_init((string) $config['endpoint_url']);
    if ($ch === false) {
        return ['ok' => false, 'error' => 'curl を初期化できません'];
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json; charset=utf-8',
            'X-SmileUS-Timestamp: ' . $timestamp,
            'X-SmileUS-Signature: ' . $signature,
        ],
        CURLOPT_TIMEOUT => (int) ($config['http_timeout_seconds'] ?? 30),
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
    ]);

    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0 || $raw === false) {
        return ['ok' => false, 'error' => 'HTTPS 呼び出し失敗: ' . $error];
    }

    $decoded = json_decode((string) $raw, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'error' => "応答が JSON ではありません (HTTP $status)"];
    }
    if ($status < 200 || $status >= 300 || empty($decoded['ok'])) {
        $message = isset($decoded['error']) ? (string) $decoded['error'] : "HTTP $status";
        return ['ok' => false, 'error' => $message];
    }

    return [
        'ok' => true,
        'post_id' => $decoded['post_id'] ?? null,
        'created' => !empty($decoded['created']),
    ];
}

/**
 * リモート成功後に users.sc_regist を 1 にする。
 */
function smileus_mark_registered(array $config, $userId): bool
{
    $s = $config['schema'];
    $sql = 'UPDATE ' . smileus_quote_ident($s['users_table'])
        . ' SET ' . smileus_quote_ident($s['users_sc_regist_column']) . ' = 1'
        . ' WHERE ' . smileus_quote_ident($s['users_id_column']) . ' = ?'
        . ' AND (' . smileus_quote_ident($s['users_sc_regist_column']) . ' IS NULL OR '
        . smileus_quote_ident($s['users_sc_regist_column']) . ' <> 1)';

    try {
        $mysqli = smileus_db($config);
        $stmt = $mysqli->prepare($sql);
        $id = (string) $userId;
        $stmt->bind_param('s', $id);
        $stmt->execute();
        $stmt->close();
        $mysqli->close();
        return true;
    } catch (Throwable $e) {
        fwrite(STDERR, 'sc_regist 更新エラー: ' . $e->getMessage() . "\n");
        return false;
    }
}

/**
 * その実行で新規登録した医院だけを reservation_mailqueue へ積む。
 * 失敗しても sc_regist は戻さない。
 *
 * @param list<array{customer_number:mixed,clinic_name:string,address:string,phone:string}> $clinics
 */
function smileus_queue_registration_mail(array $config, array $clinics): bool
{
    $mail = $config['mail'];
    $lines = ["新規に登録した取り扱い歯科医院です。", ''];
    foreach ($clinics as $clinic) {
        $lines[] = '顧客番号: ' . $clinic['customer_number'];
        $lines[] = '医院名: ' . $clinic['clinic_name'];
        $lines[] = '住所: ' . $clinic['address'];
        $lines[] = '電話: ' . $clinic['phone'];
        $lines[] = '';
    }
    $body = implode("\n", $lines);

    $sql = 'INSERT INTO `reservation_mailqueue` (
                `subject`, `body`, `address_to`, `address_cc`, `address_bcc`,
                `address_from`, `name_from`, `queued_timestamp`, `sent_timestamp`,
                `address_reply`, `name_reply`,
                `attachfile1`, `attachname1`, `attachfile2`, `attachname2`, `attachfile3`, `attachname3`
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

    try {
        $mysqli = smileus_db($config);
        $stmt = $mysqli->prepare($sql);
        $subject = (string) $mail['subject'];
        $to = (string) $mail['to'];
        $cc = '';
        $bcc = '';
        $from = (string) $mail['from'];
        $fromName = (string) $mail['from_name'];
        $queued = time();
        $sent = 0;
        $reply = (string) ($mail['reply'] ?? '');
        $replyName = (string) ($mail['reply_name'] ?? '');
        $empty = '';
        $stmt->bind_param(
            'sssssssiiisssssss',
            $subject,
            $body,
            $to,
            $cc,
            $bcc,
            $from,
            $fromName,
            $queued,
            $sent,
            $reply,
            $replyName,
            $empty,
            $empty,
            $empty,
            $empty,
            $empty,
            $empty
        );
        $stmt->execute();
        $stmt->close();
        $mysqli->close();
        return true;
    } catch (Throwable $e) {
        fwrite(STDERR, 'reservation_mailqueue 挿入エラー: ' . $e->getMessage() . "\n");
        return false;
    }
}
