# 取り扱い歯科医院の自動登録

smile-us.com の購入履歴から対象医院を拾い、smile-concepts.net の WordPress に `dentist` として登録する。

ショップ側のテーブル名・列名は `smileus_jet` ダンプで確認済み。接続パスワードと共有秘密だけを設定ファイルに入れる。smile-us.com には既存の `config.php` があるため、登録バッチは `clinic-registration.config.php` を使う。

## 配置

| ファイル | 配置先 |
| --- | --- |
| `clinic-registration/smile-us.com/register-handling-clinics.php` | smile-us.com。Web 公開ディレクトリの外が望ましい。CLI / cron で実行する |
| `clinic-registration/smile-us.com/clinic-registration.config.php` | 上と同じディレクトリ。`clinic-registration.config.example.php` をコピーして作る。Git に含めない |
| `clinic-registration/smile-concepts.net/register-dentist.php` | smile-concepts.net の HTTPS で到達できる場所。例: WordPress ルートの `register-dentist.php` |
| `clinic-registration/smile-concepts.net/config.php` | 上と同じディレクトリ。Git に含めない |

smile-us.com 側をドキュメントルートへ置く場合は、同梱の `.htaccess` で PHP と設定を拒否する。

## 必要な設定

### smile-us.com (`clinic-registration.config.php`)

- `smileus_jet` の接続情報
- `https://smile-concepts.net/...` のエンドポイント URL
- 共有秘密 `shared_secret`

`clinic-registration.config.example.php` の schema は確認済みの実名なので、通常はそのまま使う。

確認した名前:

| 用途 | 実名 |
| --- | --- |
| 顧客 | `users.key_user` |
| 未登録判定 | `users.sc_regist`（1 以外） |
| 医院名 | `users.company` |
| 住所 | `users.pref` + `users.address1` + `users.address2` + `users.address3` |
| 電話 | `users.tel` |
| 郵便番号 | `users.zip` |
| 注文 | `orders.key_order`, `orders.code_user`, `orders.date_order`, `orders.status_order`, `orders.test`, `orders.hidden` |
| 注文明細 | `order_detail.code_order`, `order_detail.code_item` |
| 商品 | `itemitem.key_item`（`item` 表は無い） |

結合:

```text
users.key_user = orders.code_user
orders.key_order = order_detail.code_order
order_detail.code_item = itemitem.key_item
```

`order_detail.code_item` は varchar で、対象商品では `2952` のように `key_item` が入る。`itemitem.code_item`（`SC16` など）では結合しない。

過去3か月の判定:

```sql
orders.date_order >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)
```

抽出条件は次のとおり。キャンセル・テスト・非表示の注文を除いたうえで、条件を満たす注文が1件以上あるユーザーだけ登録する。

- `itemitem.key_item` が 2952, 2953, 2954 のいずれか
- `orders.date_order` が過去3か月以内
- `users.sc_regist` が 1 以外
- `orders.test <> 1`（ダンプ上の値は 0 または 1。列名から 1 をテスト注文とみなす）
- `orders.hidden <> 1`（ダンプ上の値は 0 または 1。列名から 1 を非表示注文とみなす）
- `orders.status_order <> 10`（ユーザー確認: 10 がキャンセル。`cancelled_status_values` は `[10]`）

### smile-concepts.net (`config.php`)

- smile-us.com と同じ `shared_secret`
- `wp_load_path`（例: `/opt/bitnami/wordpress/wp-load.php`）

smile-us.com の `clinic-registration.config.php` では、通知用に `mail.from` と `mail.from_name` も入れる。`mail.to` は `info@smile-us.com`。

DB のユーザー・パスワードは設定ファイルに書かない。エンドポイントが `wp-load.php` 経由で `wp-config.php` を読む。

両サイトの `shared_secret` は同じ長いランダム文字列にする。

## 実行

手動:

```bash
php /path/to/register-handling-clinics.php --dry-run
php /path/to/register-handling-clinics.php
```

cron 例（毎日 3:15）:

```cron
15 3 * * * /usr/bin/php /path/to/register-handling-clinics.php >> /var/log/smileus-clinic-registration.log 2>&1
```

`--dry-run` は候補の `user_id` だけを出し、リモート登録も `sc_regist` 更新も `reservation_mailqueue` への書き込みもしない。

本実行では、smile-concepts.net が `ok: true` を返したユーザーだけ `users.sc_regist = 1` にする。下書きの新規作成も成功に含む。同じ医院名・電話、または同じ医院名・住所の `dentist` が既にあれば、公開済みでも下書きでも新規投稿せず成功扱いにする。

その実行で新規登録した医院があるときだけ、終了後に `reservation_mailqueue` へ1行 INSERT する。宛先は `info@smile-us.com`。本文には `users.key_user` を顧客番号として、医院名・住所・電話を書く。新規が0件ならメール行は作らない。PHP の `mail()` や外部 SMTP は使わない。

リモート登録と `sc_regist` 更新が成功したあとで `reservation_mailqueue` の INSERT が失敗しても、`sc_regist` は戻さない。スクリプトは標準エラーに失敗を出し、終了コード 2 にする。

## WordPress 側の書き込み内容

ダンプ確認結果に合わせる。

- 新規 `wp_posts`: `post_type=dentist`, `post_status=draft`, タイトル=医院名, 本文・抜粋は空, コメント/ピンバック closed
- 既存の公開済み dentist は更新しない
- ACF メタ: `zip`, `address`, `phone`, `email`, `url`, `googlemap` と、それぞれの `_` field key
- 住所先頭の都道府県を `prefecture` タクソノミーへ付与。ショップ住所は `pref` を先頭に連結するので、既存 dentist と同じく住所先頭から判定できる
- スラッグは WordPress の `sanitize_title` に任せる（最近の投稿は医院名の URL エンコード）

緯度経度のジオコーディングは行わないため、`googlemap` は住所のみ。`users.pref` が `海外` の場合、47 都道府県の term は付かない。
