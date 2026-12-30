# 取り扱い歯科医院の自動登録

smile-us.com の購入履歴から対象医院を拾い、smile-concepts.net の WordPress に `dentist` として登録する。

このリポジトリ作業時点では smileus_jet のダンプも本番認証情報も無い。ショップ側スキーマは未確認であり、`config.example.php` の `UNKNOWN_` を実スキーマ確認後に置き換えること。

## 配置

| ファイル | 配置先 |
| --- | --- |
| `clinic-registration/smile-us.com/register-handling-clinics.php` | smile-us.com。Web 公開ディレクトリの外が望ましい。CLI / cron で実行する |
| `clinic-registration/smile-us.com/config.php` | 上と同じディレクトリ。`config.example.php` をコピーして作る。Git に含めない |
| `clinic-registration/smile-concepts.net/register-dentist.php` | smile-concepts.net の HTTPS で到達できる場所。例: WordPress ルートの `register-dentist.php` |
| `clinic-registration/smile-concepts.net/config.php` | 上と同じディレクトリ。Git に含めない |

smile-us.com 側をドキュメントルートへ置く場合は、同梱の `.htaccess` で PHP と設定を拒否する。

## 必要な設定

### smile-us.com (`config.php`)

- `smileus_jet` の接続情報
- 注文履歴のテーブル名・列名（ダンプが無いためプレースホルダ）
- `https://smile-concepts.net/...` のエンドポイント URL
- 共有秘密 `shared_secret`

医院名・住所・電話番号の列、注文表、注文明細表、結合キー、注文日時列は未確認。`item.key_item` と `users.sc_regist` だけがユーザー指定の確定情報。

過去3か月の判定は、仮定した注文日時列に対して次を使う。

```sql
注文日時列 >= DATE_SUB(NOW(), INTERVAL 3 MONTH)
```

### smile-concepts.net (`config.php`)

- smile-us.com と同じ `shared_secret`
- `wp_load_path`（例: `/opt/bitnami/wordpress/wp-load.php`）

DB のユーザー・パスワードは設定ファイルに書かない。エンドポイントが `wp-load.php` 経由で `wp-config.php` を読む。

両サイトの `shared_secret` は同じ長いランダム文字列にする。環境変数ではなく各サーバーの `config.php` に置く。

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

`--dry-run` は候補一覧だけを出し、リモート登録も `sc_regist` 更新もしない。

本実行では、smile-concepts.net が `ok: true` を返したユーザーだけ `users.sc_regist = 1` にする。同じ医院名・電話、または同じ医院名・住所の `dentist` が既にあれば新規投稿せず成功扱いにする。

## WordPress 側の書き込み内容

ダンプ確認結果に合わせる。

- `wp_posts`: `post_type=dentist`, `post_status=publish`, タイトル=医院名, 本文・抜粋は空, コメント/ピンバック closed
- ACF メタ: `zip`, `address`, `phone`, `email`, `url`, `googlemap` と、それぞれの `_` field key
- 住所先頭の都道府県を `prefecture` タクソノミーへ付与
- スラッグは WordPress の `sanitize_title` に任せる（最近の投稿は医院名の URL エンコード）

郵便番号列がショップ側に無い場合、住所から `NNN-NNNN` を拾えなければ `zip` は空になる。緯度経度のジオコーディングは行わないため、`googlemap` は住所のみ。
