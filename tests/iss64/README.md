# テーブルを普通の列に変える処理の確かめ（手順）

- 対象：`exceedone/exment` の枝 `feature/hybrid-storage-v7.4`（この手順を書いた時の先頭は `bd5cfd8c6`）
- 使うファイル（この md と同じフォルダー。あとで `storage/iss64/` に置きます）
  - `register.php`：試す仕組みを `config/app.php` に入れる
  - `setup.php`：テーブルと 10 万行のデータ、API キーを作る
  - `loop.php`：変換の間、API で 1 秒ごとに書き込み、ログに残す
  - `check.php`：写す前の記録、切り替えの後の比べ、SQL の出力、待ち時間の集計
- **php のファイルはまだ一度も動かしていません**（書いたパソコンに php がないため）。最初に「0. はじめに」の `php -l` をしてください。動かないところは直してかまいません。直したら、どこを直したかを記録に書いてください。

## このテストで見ること

1. 変換の途中で書き込みが続いても、データが消えない・古い値に戻らない・消したデータが戻らない。
2. 切り替えの後、すべての行で「JSON の値」と「普通の列の値」が同じ。
3. 変換の各段階と、変換したテーブルに列を足すときに、管理者とほかの人がどれだけ待つか。

## 0. はじめに

- **共有のサーバーでは動かさない。** 手元の検証用の docker だけで動かします。
- 今ある docker-exment のフォルダーは使いません。別のフォルダーに、別の名前（`iss64`）で作ります。ほかのセッションの環境を消さないためです。
- WSL は何も動いていないと止まり、コンテナも止まります。テストの間は、どれかの端末でループか `sleep infinity` を動かしておいてください。
- 端末は 3 つ使います。
  - 端末 1：操作
  - 端末 2：キューのワーカー
  - 端末 3：書き込みのループ
- 時刻は全部コンテナの時刻（日本時間）で記録します。ボタンを押した時刻は、端末 1 で `date '+%F %T'` を打って残すのがかんたんです。

## 1. 環境を作る

### 1-1. ソースを取る

```bash
mkdir -p ~/work/iss64 && cd ~/work/iss64
git clone -q https://github.com/exceedone/docker-exment.git
cd docker-exment
git clone -q -b feature/laravel-13-upgrade https://github.com/exceedone/exment-boilerplate.git
git clone -q -b feature/hybrid-storage-v7.4 https://github.com/exceedone/exment.git exment-boilerplate/exment
git clone -q -b 3.x https://github.com/exceedone/exment-admin-core.git exment-boilerplate/exment-admin-core
git -C exment-boilerplate/exment-admin-core checkout -B master
git -C exment-boilerplate/exment log -1 --oneline     # 記録する（例：bd5cfd8c6 ...）
```

- 7.4 は Laravel 13 なので、boilerplate は `feature/laravel-13-upgrade`、admin-core は `3.x` です（CI と同じ組み合わせ）。

### 1-2. docker-exment の `.env`

ほかの環境とぶつからないように、名前・ポート・データベース名を変えます。データベース名には `test` が要ります（試す仕組みの条件です）。

```bash
sed -i -E \
  -e 's/^EXMENT_DOCKER_HTTP_PORTS=.*/EXMENT_DOCKER_HTTP_PORTS=8164/' \
  -e 's/^EXMENT_DOCKER_MYSQL_PORT=.*/EXMENT_DOCKER_MYSQL_PORT=33164/' \
  -e 's/^EXMENT_DOCKER_MYSQL_DATABASE=.*/EXMENT_DOCKER_MYSQL_DATABASE=exment_test/' .env
printf '\nCOMPOSE_PROJECT_NAME=iss64\n' >> .env
grep -E 'HTTP_PORTS|MYSQL_PORT|MYSQL_DATABASE|COMPOSE_PROJECT' .env
```

### 1-3. 起動と composer

```bash
alias dc='docker compose -f docker-compose.yml -f docker-compose.mysql.yml'
alias app='dc exec -u www-data php'

make mysql-up
dc exec -T php cp composer.dev.json composer.json
dc exec -T php cp composer.dev.lock composer.lock
# CI と同じ：admin-core の dev-master を 3.99.0 として扱う
dc exec -T php sed -i -E -e 's/"dev-master as [12]\.[0-9.]+"/"dev-master as 3.99.0"/' -e 's/"alias": "[12]\.[0-9.]+"/"alias": "3.99.0"/' -e 's/"alias_normalized": "[12]\.[0-9.]+"/"alias_normalized": "3.99.0.0"/' -e 's#"exceedone/exment-admin-core": "\^[12]\.[0-9.]+"#"exceedone/exment-admin-core": "^3.0"#' composer.json composer.lock
make app-init ENV_FILE=.env.mysql
dc exec -T php test -L vendor/exceedone/exment && echo "exment は手元の枝"
```

- `make app-init` が `.env.mysql` を `.env` に写し、`key:generate` などをします。

### 1-4. アプリの `.env`（exment-boilerplate/.env）

```bash
dc exec -T -u www-data php sed -i -E \
  -e 's/^APP_ENV=.*/APP_ENV=testing/' \
  -e 's#^APP_URL=.*#APP_URL=http://localhost:8164#' \
  -e 's/^DB_DATABASE=.*/DB_DATABASE=exment_test/' \
  -e 's/^QUEUE_CONNECTION=.*/QUEUE_CONNECTION=database/' .env
dc exec -T -u www-data php sh -c 'cat >> .env' <<'EOF'

# hybrid storage conversion test
EXMENT_TEST_ENABLE_CONVERSION=1
EXMENT_TEST_CONVERSION_DATABASE=exment_test
EXMENT_TEST_CONVERSION_HOSTS=mysql
EXMENT_API_MAX_RATE_LIMIT=100000
EOF
dc exec -T php grep -E '^(APP_ENV|APP_URL|DB_|QUEUE_CONNECTION|EXMENT_)' .env
```

- 列の変更の待ち（1 回 1 秒・8 回・あいだ 1 秒）は初めの値のままで試します。`.env` に `EXMENT_STORAGE_DDL_LOCK_WAIT_SECONDS` / `EXMENT_STORAGE_DDL_LOCK_ATTEMPTS` / `EXMENT_STORAGE_DDL_LOCK_PAUSE_MS` が残っていたら消して、`php artisan config:clear` とワーカーの再起動をしてください（前の手順の 5 秒×3 回が残っていると、新しい初めの値が効きません）。

- `EXMENT_API_MAX_RATE_LIMIT`：ループは 1 秒に 12 回ほど API を呼びます。初めの 60 回／分では止まるので上げます。
- 下の 3 行（DDL の待ち 1 秒・8 回・間 1 秒）は初めの値と同じです（m1m3 の枝から。前は 5 秒・3 回）。記録に残すために書いています。
- **`php artisan config:cache` はしないでください。** 試す仕組みは `getenv()` で `.env` を読みます。設定をキャッシュすると `.env` が読まれず、変換がまた断られます。もししてしまったら `app php artisan config:clear`。

### 1-5. 試す仕組みを入れる（どちらか 1 つ）

ふつうのサイトでは、変換のボタンはすべて断られます（`ExmentServiceProvider.php:670` が `UnavailableConversion` を結びつけます）。試す環境では次のどちらかが要ります。

**A. いま使える方法：`IsolatedConversionExecutionProvider`（テスト用の仕組み）**

`exment/tests/Support/IsolatedConversionExecutionProvider.php` です。次の 5 つが全部そろったときだけ、変換を使えるようにします（コードで確かめました）。

1. `EXMENT_TEST_ENABLE_CONVERSION=1`（`getenv()` で読む）
2. `APP_ENV=testing`（`production` ではない）
3. DB のホストが `127.0.0.1`・`localhost`・`::1`、または `EXMENT_TEST_CONVERSION_HOSTS` に書いた名前（docker では `mysql`）
4. DB の名前が `EXMENT_TEST_CONVERSION_DATABASE` と同じで、名前に `test` がある
5. `EXMENT_TEST_CONVERSION_PORT` を書いたときは、ポートがそれと同じ

この仕組みは Exment が自分では登録しません。アプリの `config/app.php` に 1 行足します。

```bash
mkdir -p exment-boilerplate/storage/iss64
cp <exment の枝>/tests/iss64/{register,setup,loop,check}.php exment-boilerplate/storage/iss64/
dc exec -T php chown -R www-data:www-data storage/iss64
for f in register setup loop check; do app php -l storage/iss64/$f.php; done
app php storage/iss64/register.php      # registered: ... と出る
```

**B. 準備中の方法：`EXMENT_STORAGE_CONVERSION_ENABLED`**

- 別の担当が、本体に変換を使えるようにするスイッチを足しています（2026-12-10 の時点で、まだリモートの枝にありません）。
- 入ったら、A の代わりに `.env` に `EXMENT_STORAGE_CONVERSION_ENABLED=true` を書きます。provider の登録・`APP_ENV=testing`・`EXMENT_TEST_*` の 4 行は要らなくなる見込みです。**正しい名前と条件は、そのスイッチの PR の説明で確かめてください。**
- B で `APP_ENV=testing` にしないときは、`setup.php` を `ISS64_ALLOW=1` を付けて動かします（`app env ISS64_ALLOW=1 php storage/iss64/setup.php`）。DB の名前に `test` が要るのは同じです。

### 1-6. キュー

写す処理と確かめる処理は、キューのジョブで少しずつ進みます。`QUEUE_CONNECTION=sync` のままだと、画面が「キューが同期のため…」と断ります。

- 変換のジョブ（物理列の準備・バックフィル・検証・後始末・インデックス・物理列の削除）は、**専用のキュー `exment-storage`** に入ります（通知のジョブの後ろで待たないため。前の試験では default のキューで 69 秒待ちました）。ワーカーは `--queue=exment-storage,default` で動かします（1-8）。名前は `.env` の `EXMENT_STORAGE_QUEUE` で変えられます。
- ワーカーが 5 分たってもジョブを取りに来ないと、変換の画面に「ワーカーがジョブを取りに来ません…`php artisan queue:work --queue=exment-storage,default`」と出ます（分は `EXMENT_STORAGE_QUEUE_WAIT_MINUTES`）。

```bash
app php artisan queue:table          # jobs テーブルの migration を作る
# ジョブは 1 回で最大 600 秒動きます。初めの 90 秒だと、終わる前に同じジョブがもう一度出されます。
dc exec -T -u www-data php sed -i "s/'retry_after' => 90,/'retry_after' => 900,/" config/queue.php
dc exec -T php grep -n "retry_after" config/queue.php
```

- `queue:table` のあとの `migrate` は、次の `exment:inittest` の中で動きます。
- `failed_jobs` がもうある、というエラーが出たら、作られた migration から `failed_jobs` の部分を消してください。

### 1-7. データベースを作り直して、試す仕組みを確かめる

```bash
app php artisan exment:inittest --yes                         # DB を消して、テストのデータを入れる（admin / adminadmin）
app php artisan migrate:status | grep -i jobs                 # jobs が Ran
app php vendor/exceedone/exment/tests/Support/storage-guard-check.php
# → "the guards pass" と出ること。出ないときは 1-4・1-5 を見直す
```

**流し直すとき**：前の回のテーブルが変換したまま（普通の列で読む状態）だと、`exment:inittest` は「restore refused: tables in storage conversion (custom_tables.id …)」と出て止まります。変換中のテーブルのデータを消さないための止め方で、まちがいではありません。先にそのテーブルを JSON に戻す（変換の画面で「JSONからの読み取りに戻す」→「変換を中止する」→「ステージングデータを削除する」→「物理列を削除してJSONに戻す」。この 4 つは変換が使えない設定のときも動きます）か、データベースを作り直して（`DROP DATABASE` → `CREATE DATABASE`）から、もう一度 `exment:inittest` を流します。

ブラウザーで `http://localhost:8164/` に admin / adminadmin で入り、`http://localhost:8164/storage_conversion` を開きます。

- 「変換の実行は現在利用できない」の表示が**出ていない**こと
- 「キューが同期」の表示が**出ていない**こと

### 1-8. キューのワーカー（端末 2）

```bash
cd ~/work/iss64/docker-exment
docker compose -f docker-compose.yml -f docker-compose.mysql.yml exec -u www-data php \
  php artisan queue:work database --queue=exment-storage,default --sleep=1 --tries=3 --timeout=900 -v
```

- テストの間、ずっと動かしておきます。止まったら同じコマンドでまた動かし、時刻を記録します。
- **`.env` の `EXMENT_STORAGE_CONVERSION_ENABLED` を変えたときは、ワーカーを止めて動かし直します**（Ctrl+C → 同じコマンド。supervisor などで動かしているときは `php artisan queue:restart`）。ワーカーは起動したときの `.env` のまま動くので、変える前から動いているワーカーでは「物理列を準備する」などのジョブが失敗します。そのときは変換の画面の「進み具合」に「失敗しました（…ワーカーを再起動…）」と出るので、ワーカーを動かし直してから「もう一度」を押します。機能の管理のオン・オフはデータベースから読むので、動かし直しは要りません。
- ワーカーが動いているかは、コンテナに `ps` がないので `/proc` で数えます：
  `dc exec -T php sh -c 'grep -l "[q]ueue:work" /proc/[0-9]*/cmdline 2>/dev/null | wc -l'`（1 以上なら動いている）

## 2. データを作る

```bash
app php storage/iss64/setup.php        # 初めは 10 万行。2〜5 分ほど（見立て）
cat exment-boilerplate/storage/iss64/setup.json
```

作るもの：

| テーブル | 行 | 中身 |
|---|---|---|
| `iss64_ref` | 200 | `name`（関連の先） |
| `iss64_main` | 100,000 | 下の 12 列。1 % をごみ箱に。50 行に本当のファイル |
| `iss64_child` | 25,000 | `iss64_main` の 1:n の子。親は先頭の 20,000 行（4 行に 1 つは子が 2 つ）。1 % をごみ箱に |

`iss64_main` の列：

| 列 | 種類 | 備考 |
|---|---|---|
| `t_text` | テキスト | 検索インデックスあり |
| `t_area` | 複数行テキスト | 改行あり |
| `n_int` | 整数 | |
| `n_dec` | 小数 | |
| `d_date` | 日付 | 検索インデックスあり |
| `d_dt` | 日時 | |
| `s_sel` | 選択肢 | |
| `s_multi` | 選択肢（複数） | JSON のまま残る列 |
| `yn` | YES/NO | |
| `u_user` | ユーザー | |
| `r_ref` | 選択肢（テーブル）→ `iss64_ref` | 検索インデックスあり |
| `f_file` | ファイル | |

- 行の 1 % ほどに、普通の列で表せない値をわざと入れています。たとえば、数字の型の「1.50」、空の文字、時刻の付いた日付、2 月 30 日、20 けたの数、絵文字、後ろの空白です。古いデータや取り込みにある形です。
- これらは変換で `value_original` に残り、画面の「変換結果の確認事項（L5）」に数が出ます。setup の最後に出る数を記録してください。L5 の数は、これより少し多くなることがあります。
- API キーは `storage/iss64/api_key.txt` にできます（admin のキー、`value_read`・`value_write`）。setup がキーを作れなかったときは、画面で「機能の管理」の「API キー」をオンにし、右上のメニューの「API キー」から作って、このファイルに書きます。

## 3. 写す前の記録

ループを動かす**直前**に、全部の行を記録します。

```bash
app php storage/iss64/check.php snapshot
# iss64_main: 100000 rows (trash 1000), state json/json → .../snap-iss64_main.jsonl
# iss64_child: 25000 rows (trash ...)
```

## 4. 書き込みのループ（端末 3）

```bash
cd ~/work/iss64/docker-exment
docker compose -f docker-compose.yml -f docker-compose.mysql.yml exec -u www-data php \
  php storage/iss64/loop.php --base=http://web/api --log=storage/iss64/loop-a.jsonl
```

- `ADMIN_ROUTE_PREFIX` が空なので、API は `http://web/api` です（コンテナの中から見た名前）。`admin` にしたときは `http://web/admin/api`。
- 1 回（約 1 秒）にすること：

| 種類 | 数 | 中身 |
|---|---|---|
| 更新（写しの先） | 2 | 写す処理・確かめる処理がこれから読む 1,000 行の中から選ぶ |
| 更新（どこでも） | 2 | 全部の行から選ぶ。全部の列か、1〜4 列（ときどき空にする） |
| 更新（同じ行） | 1 | 決まった 10 行をくり返し更新する |
| 追加 | 1 | `iss64_main` に 1 行 |
| 子 | 2 | `iss64_child` に 1 行追加、1 行更新 |
| 削除 | 1 | 子のない行をごみ箱へ |
| 完全に削除 | 20 回に 1 | 自分がごみ箱に入れた行を `?force=1` で消す |
| ファイル | 15 回に 1 | `f_file` に小さいファイルを送る |
| 読む | 2 | 1 行、20 行の一覧（待ち時間を見るため） |

- 10 秒ごとに、数・2xx でない数・p95・最大の待ち時間・写しの位置（checkpoint）を出します。
- ログ（1 行が 1 回の API）：時刻（始め・終わり）・ミリ秒・種類・テーブル・id・HTTP の番号・送った値・エラーの文。
- 止め方：`touch exment-boilerplate/storage/iss64/STOP`（どの端末からでも）。Ctrl+C でもログは残ります。
- もっと強くするとき：ループを 2 つ動かします。`--worker=0/2 --log=storage/iss64/loop-a.jsonl` と `--worker=1/2 --log=storage/iss64/loop-b.jsonl`。id で分けるので、同じ行を 2 つのループが取り合うことはありません。

## 5. 変換する（端末 1 とブラウザー）

`http://localhost:8164/storage_conversion` → `iss64_main` を開きます。**ループは止めません。**

各ボタンで記録すること：押した時刻、画面が戻るまでの秒（ブラウザーの開発者ツールの Network の Time）、メッセージ、終わった時刻。

| 順 | ボタン | すること・見ること |
|---|---|---|
| 1 | 物理列を準備する | ジョブ。列を足している間は状態が「物理列を準備中」、すべての列ができると「物理列準備済み」になる（前は始めた時に「準備済み」と出ていた）。「準備中」の間に二重書き込みのボタンが出ないこと。列を足す DDL の間のループの待ち時間を見る |
| 2 | 二重書き込みを開始する | すぐ終わる |
| 3 | （ワーカーを入れ直す） | **変換のジョブが動いていないときに**ワーカーを入れ直す（画面の状態の下に「…のジョブが動いています」が出ていないこと）。端末 2 の Ctrl+C → 同じコマンド。チェック「キューワーカーを現在のコードで再起動した」のため。ジョブの途中で止めると、そのジョブは `retry_after`（900 秒）まで出し直されません。そのときは 5 分ほどで画面に「ワーカーが途中で止まった見こみです」（キューが database のとき。ほかのドライバーでは「ジョブが進んでいません」）と「ジョブをもう一度出す」が出るので、押して続けます。止まったジョブの行は消され、あとで古いジョブが動いても何もせずに終わります（2 回動いても同じ列を 2 回足したり、同じ行を 2 回書いたりしません） |
| 4 | バックフィルを開始する | チェック 5 つを付け、「実施した内容」に「hybrid storage conversion test、外からの書き込みなし」と書く。終わるまで待つ（進捗が完了、再試行待ち 0） |
| 5 | 検証を開始・再開する | 終わるまで待つ。結果が「合格」、再試行待ち 0 |
| 6 | 確認待ちにする | L5 の表を写真に撮る。数を setup の数と比べる |
| 7 | 物理列からの読み取りに切り替える | 「確認しました」とチェック 5 つを付けて押す。押した時刻と戻るまでの秒を記録 |
| 8 | （そのまま 2 分） | ループを止めない |
| 9 | ループを止める | `touch .../STOP`。端末 3 の最後の行（数・2xx でない数）を記録 |
| 10 | 検証を開始・再開する | 切り替えの後でも動きます。結果が「合格」、再試行待ち 0 |

- 準備から切り替えまでの間は、このテーブルの列の追加・変更が断られます（`StorageGuard`）。断られるのが正しい動きです。試すなら、断られたメッセージを記録してください。
- 途中で「失敗」や「エラー」が出たら、その画面の写真と端末 2 の出力を残し、`storage/logs/` の最新のログを保存します。止まったところから「再開」できるかも試してください。
- 余裕があれば、そのあと `iss64_child` も同じ順で変換します（ループは子にも書きます）。

## 6. 切り替えの後の確かめ

### 6-1. まとめて確かめる（どのデータベースでも）

```bash
app php storage/iss64/check.php check --log=storage/iss64/loop-a.jsonl | tee exment-boilerplate/storage/iss64/check-1.txt
# ループを 2 つ動かしたときは --log=... を 2 つ並べる
```

このスクリプトは、変換のコードを使わずに、テーブルを直接読んで比べます。

- **A. 製品の記録**：最後の「写す」「確かめる」の状態・結果・再試行待ちの数・件数。
- **B. 古い形と新しい形**：全部の行（ごみ箱も）について、列ごとに「JSON の値」と「`value_original` にあればその値、なければ普通の列の値を文字にしたもの」を比べます。行ごとのハッシュと、テーブル全体のハッシュ（XOR）も出します。複数の値の列は、どちらも JSON です。
- **C. 数**：行の数 ＝ 写す前の数 ＋ 追加 − 完全に削除。
- **D. 最後に書いた値が残っているか**：写す前の記録にループのログを時刻の順に当てていき、行ごとに比べます。
  - ループが触っていない行：JSON が写す前とまったく同じ
  - 更新した行：ループが最後に送った値と同じ（数字の「5」と 5、空と null は同じに扱う）
  - ごみ箱に入れた行：ごみ箱にある。完全に消した行：無い（戻っていない）
  - 追加した子：親の id が送ったとおり
  - 答えがなかった要求（タイムアウト・5xx）の行は、値を比べず WARN に数えます
- 最後の行が `RESULT: NG 0, WARN n` です。

### 6-2. SQL で確かめる（MySQL 8。MariaDB でも動く形）

列の名前（`pcol_<suuid>`）はテーブルごとに違うので、SQL はスクリプトに作らせます。

```bash
app php storage/iss64/check.php sql --table=iss64_main > exment-boilerplate/storage/iss64/compare.sql
dc exec -T mysql sh -c 'mysql --default-character-set=utf8mb4 -uroot -p"$MYSQL_ROOT_PASSWORD" exment_test' < exment-boilerplate/storage/iss64/compare.sql
```

出る SQL の形（列 1 つぶん。実際は型のある全部の列が並びます）：

```sql
SELECT COUNT(*) AS total_rows, SUM(deleted_at IS NOT NULL) AS trashed_rows, SUM(h_json <> h_new) AS diff_rows,
       BIT_XOR(CAST(CONV(LEFT(h_json, 15), 16, 10) AS UNSIGNED)) AS all_json,
       BIT_XOR(CAST(CONV(LEFT(h_new, 15), 16, 10) AS UNSIGNED)) AS all_new
FROM (
SELECT id, deleted_at,
 MD5(CONCAT_WS('|',
  /* n_int */ CASE WHEN JSON_EXTRACT(`value`, '$."n_int"') IS NULL OR JSON_TYPE(JSON_EXTRACT(`value`, '$."n_int"')) = 'NULL' THEN CAST('~' AS BINARY)
               WHEN JSON_TYPE(...) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') THEN CAST(CONCAT('n:', CAST(CAST(JSON_UNQUOTE(...) AS DECIMAL(65,20)) AS CHAR)) AS BINARY)
               WHEN JSON_TYPE(...) = 'STRING' THEN CAST(CONCAT('s:', JSON_UNQUOTE(...)) AS BINARY)
               ELSE CAST(CONCAT(LOWER(JSON_TYPE(...)), ':', CAST(... AS CHAR)) AS BINARY) END
 )) AS h_json,
 MD5(CONCAT_WS('|',
  /* n_int */ CASE WHEN `value_original` IS NOT NULL AND JSON_CONTAINS_PATH(`value_original`, 'one', '$."n_int"') THEN (上と同じ形で value_original を見る)
               WHEN `pcol_xxxx` IS NULL THEN CAST('~' AS BINARY)
               ELSE CAST(CONCAT('s:', CAST(`pcol_xxxx` AS CHAR)) AS BINARY) END
 )) AS h_new
FROM `exm__xxxx`) x;
```

- 普通の列を文字にする決まり：文字の列はそのまま、整数は 10 進、小数は後ろの 0 と点を取る（`12.50000000` → `12.5`）、日付は `%Y-%m-%d`、日時は `%Y-%m-%d %H:%i:%s`、時刻は `%H:%i:%s`。
- 合格：`diff_rows = 0`、`all_json = all_new`、`total_rows`・`trashed_rows` が 6-1 の数と同じ。
- 2 つめの SQL は、ちがう行の id を 20 まで出します。

**MariaDB のとき**

- 1-2 で `EXMENT_DOCKER_MYSQL_DATABASE=exment_test`、1-3 で `docker-compose.mariadb.yml`・`make mariadb-up`・`make app-init ENV_FILE=.env.mariadb`。1-4 の `EXMENT_TEST_CONVERSION_HOSTS=mariadb`。SQL は `mariadb --default-character-set=utf8mb4` のコマンドで流します（日本語の値のハッシュが合うように、文字コードを utf8mb4 にします）。
- `value` は JSON 型ではなく文字（LONGTEXT）です。写す処理の「読んだ値と同じなら書く」は文字の比べです。`value` の照合順序が `utf8mb4_bin` か、先に見てください（`SHOW FULL COLUMNS FROM exm__xxxx LIKE 'value'`）。
- 出る SQL はそのまま動く形です（`JSON_TYPE`・`JSON_CONTAINS_PATH`・`BIT_XOR`・`CONV` は MariaDB にもあります）。数は DECIMAL に直して比べるので、`1.50` と `1.5` の書き方の差は同じに見ます。配列とオブジェクトは文字のまま比べるので、空白の差が出ることがあります。そのときは 6-1 の結果を正とします。

**SQL Server のとき**

- `make sqlsrv-init`、`EXMENT_TEST_CONVERSION_HOSTS=sqlsrv`。製品のコードに「実機で未確認」とあります（`DriverSupport.php`）。
- 6-1 のスクリプトはそのまま使えます（Laravel のクエリで読みます。小数の `.5` も直します）。
- `sql` の出力は MySQL 用です。SQL Server で書くなら、`OPENJSON(value)` の `type`（0 null・1 文字・2 数・3 真偽・4 配列・5 オブジェクト）で型を取り、`HASHBYTES('MD5', CONCAT_WS('|', ...))` で行のハッシュ、`CHECKSUM_AGG(BINARY_CHECKSUM(h))` で全体を見ます。文字の比べには `COLLATE Latin1_General_100_BIN2` を付けます（初めの照合順序は大文字と小文字を区別しません）。
- 写す処理は 1 回 2,000 行までです（ロックの数のため）。

### 6-3. 画面で数行を見る

ループのログの最後のほうから、更新した id を 5 つ、追加した id を 5 つ選び、`http://localhost:8164/data/iss64_main/<id>` で値を見ます。ログの `sent` と同じであること。

```bash
tail -n 200 exment-boilerplate/storage/iss64/loop-a.jsonl | grep '"op":"update","table":"iss64_main"' | tail -5
```

## 7. 待ち時間

### 7-1. 変換の間のほかの人の待ち時間

ループのログから、段階ごとの待ち時間を出します。時刻は 5 の記録を使います。

```bash
app php storage/iss64/check.php latency --log=storage/iss64/loop-a.jsonl                                         # 全部
app php storage/iss64/check.php latency --log=storage/iss64/loop-a.jsonl --from="2026-12-11 10:05:00" --to="2026-12-11 10:12:00"   # 写している間
```

- 種類ごとの数・p50・p95・最大・2xx でない数と、3 秒以上かかった要求の一覧が出ます。
- 見る区間：準備（列を足す DDL）、二重書き込みの開始、写している間、確かめている間、切り替えの前後 30 秒。

### 7-2. 変換したテーブルに列を足すときの待ち時間（項目 6）

切り替えが終わった `iss64_main` で行います。ループをもう一度動かします（削除なし、ログを分ける）。

```bash
# 端末 3
rm -f exment-boilerplate/storage/iss64/STOP
docker compose -f docker-compose.yml -f docker-compose.mysql.yml exec -u www-data php \
  php storage/iss64/loop.php --base=http://web/api --log=storage/iss64/loop-ddl.jsonl --no-delete
```

**(a) 何も邪魔のないとき**

1. 画面：テーブル `iss64_main` の列の設定 → 新規（`http://localhost:8164/column/iss64_main/create`）。列名 `add1`、テキスト、検索インデックスなし。開発者ツールを開いたまま保存します。
2. 記録：保存の要求の Time、時刻。
3. 同じ時間をコマンドでも測れます（画面と同じ処理を通ります。`tinker` が入っていないときは、画面だけでかまいません）。
   - コンテナの www-data は `/var/www/.config/psysh` に書けず、`tinker` が止まることがあります。そのときは前に `XDG_CONFIG_HOME=/tmp` を付けます（例：`dc exec -T -u www-data -e XDG_CONFIG_HOME=/tmp php php artisan tinker --execute='...'`）。

```bash
app php artisan tinker --execute='$t=microtime(true); try { \Exceedone\Exment\Model\CustomColumn::create(["custom_table_id"=>\Exceedone\Exment\Model\CustomTable::getEloquent("iss64_main")->id,"column_name"=>"add2","column_view_name"=>"add2","column_type"=>"text","options"=>[]]); echo "added"; } catch (\Throwable $e) { echo get_class($e)." ".$e->getMessage(); } echo " ".round(microtime(true)-$t,2)." s\n";'
```

**(b) 長いトランザクションがあるとき**

別の端末で MySQL に入り、テーブルを読んだまま、トランザクションを 30 秒開けておきます（長い集計や、終わっていない処理のまねです）。

```bash
dc exec mysql sh -c 'mysql --default-character-set=utf8mb4 -uroot -p"$MYSQL_ROOT_PASSWORD" exment_test'
```
```sql
SELECT CONCAT('exm__', suuid) FROM custom_tables WHERE table_name = 'iss64_main';
START TRANSACTION;
SELECT COUNT(*) FROM exm__xxxx WHERE id < 100;   -- ここで時刻を記録。30 秒待つ
-- この間に、画面で列 add3（テキスト、インデックスなし）を保存する
COMMIT;                                          -- 30 秒たったら。時刻を記録
```

- 記録：管理者の保存が戻るまでの秒、出たメッセージ、ループの 3 秒以上の要求（7-1 の `latency` に `--log=storage/iss64/loop-ddl.jsonl` と時刻の区間）。
- COMMIT のあと、もう一度 `add3` を保存して、通るまでの秒も記録します。

**(c) 検索インデックスありの列**

(a) と (b) を、列名 `add4`・`add5`、「検索インデックス」をオンにして同じように行います。

- 見立て：型のある列を足す DDL は待ちを短くしています（`DdlLockTimeout`：1 秒 × 8 回、間 1 秒）。普通の列を読むテーブルでは、検索インデックスの仮想列と INDEX も、列の設定を保存する前に同じ待ち（`PhysicalSchemaManager::addIndexColumnDdl` / `dropIndexColumnDdl`、#2819）で足し・消しします。JSON のテーブルの検索インデックスは、今までどおり `CustomColumn::alterColumn` がサーバーの待ちのまま足します（変換と関係のない、前からの動き）。(b) で 1 回 2 秒をこえて待つなら、それは見つけたことなので、そのまま記録してください。

## 8. 見つけられるかの確かめ（最後に、1 回だけ）

確かめの道具が、本当にずれを見つけられるかを見ます。**6 の結果を残してから**行います。

```sql
-- MySQL。決まりを通らない書き込みのまね（安否確認の再送と同じ形）
SELECT id, JSON_EXTRACT(value, '$.t_text') FROM exm__xxxx WHERE deleted_at IS NULL AND id > 30000 LIMIT 1;   -- id と元の値を記録
UPDATE exm__xxxx SET value = JSON_SET(value, '$.t_text', 'raw-write') WHERE id = <id>;
```

1. `check.php check ...` → B で、その id の `t_text` が NG に出る。D でも「触っていない行が変わった」に出る。
2. 画面の「検証を開始・再開する」→ 結果が「失敗」、再試行待ちが 1。
3. 画面でその行を開いて保存 → 「外で変えられた行」として断られる（`CustomValue.php` の確かめ）。
4. 戻す：`UPDATE exm__xxxx SET value = JSON_SET(value, '$.t_text', '<元の値>') WHERE id = <id>;` → もう一度「検証」→ 合格。

## 9. 合格と NG

| どこ | 合格 | NG |
|---|---|---|
| 5 の画面 | 写す：完了・再試行待ち 0。確かめる：合格・再試行待ち 0（切り替えの前も後も）。切り替えが通る | 失敗・止まったまま・「再開」で続かない |
| 6-1 B | `NG` の行なし（全部の行で JSON ＝ 普通の列 ＋ value_original） | ちがう行が 1 つでもある |
| 6-1 C | 行の数 ＝ 写す前 ＋ 追加 − 完全に削除 | 合わない（答えのなかった追加の数の中なら WARN） |
| 6-1 D | 消えた行・戻った行・知らない行・触っていない行の変化・最後の値のちがい、が全部 0 | 1 つでもある |
| 6-2 | `diff_rows = 0`、`all_json = all_new`、数が 6-1 と同じ | どれかがちがう |
| 6-3 | 画面の値がログの最後の値と同じ | ちがう |
| ループ | 2xx でないのは 404（もうごみ箱の行）と 400（変わった値の行の入力チェック）だけ | 5xx、答えなし（http 0）、1213（デッドロック）、1205（ロック待ちの時間切れ） |
| L5 | 数が setup の数とだいたい同じ（ごみ箱の行も数える） | 大きくちがう、ありえない列や理由が出る |
| 8 | ずれを 6-1・製品の確かめの両方が見つけ、戻すと合格 | 見つけない |

- **1213・1205・5xx は「データは正しいが、利用者にエラーが出た」NG として、数と時刻とエラーの文を記録します**。前の調べで「写す処理はデッドロックのときにやり直さない」（穴 2）とわかっています。出たら、その印です。
- 6-1 の WARN「送っていない列が変わった」は、Exment の保存の決まりで値の形が変わった場合です。数行を画面で見て、値の意味が同じなら OK とします。

### 待ち時間の目安（見立て。測った数をそのまま記録してください）

| 場面 | 目安 | 長すぎる（記録して報告） |
|---|---|---|
| 準備（列を 12 足す：型のある 11 列と value_original） | ほかの人の要求は 1 秒以下。最大でも約 1 秒（DDL の 1 回の待ち） | 2 秒をこえる |
| 写している間・確かめている間 | p95 が 1 秒以下（写す処理は 1,000 行ずつロックを持つ） | 3 秒をこえる要求が続く |
| 切り替え | ボタンは数秒で戻る。ほかの人は 1〜2 秒 | 5 秒をこえる |
| 7-2 (a) 列を足す | 管理者は 3 秒以下。ほかの人はほぼ変わらない | 5 秒をこえる |
| 7-2 (b) 長いトランザクション | 管理者は約 15 秒（1 秒 ×8 回 ＋ 間 1 秒 ×7）で「あとでもう一度」のエラー。ほかの人は 1 回 約 1 秒まで。COMMIT のあとは通る | 管理者が COMMIT まで（30 秒）待つ、ほかの人が 2 秒をこえて待つ、エラーが出ない／ほかの人にエラーが出る |
| 7-2 (c) インデックスあり | (a) は数秒（10 万行のインデックス作り） | (b) で 30 秒待つなら、見つけたこととして報告 |

## 10. 記録のひな形

```
hybrid storage conversion test
- 機械：、日時：
- exment：bd5cfd8c6 （git log -1 --oneline）、boilerplate：、admin-core：
- DB：MySQL 8.4 / MariaDB 10.11 / SQL Server、試す仕組み：A（provider）/ B（スイッチ）
- setup：行 100000、子 25000、かかった時間、odd values の数（貼る）
- ループ：数、2xx でない数（http の番号ごと）、エラーの文（あれば）
- 変換：ボタンごとに 押した時刻 / 戻るまでの秒 / 終わった時刻 / メッセージ
- L5：表の写真
- 6-1：RESULT の行と NG・WARN の行（check-1.txt を貼る）
- 6-2：total_rows / trashed_rows / diff_rows / all_json / all_new
- 7-1：段階ごとの latency の表
- 7-2：(a)(b)(c) の 管理者の秒 / メッセージ / ほかの人の最大の秒
- 8：見つけたか、戻して合格したか
- 直したスクリプト：（あれば）
```

## 11. 片付け

```bash
touch exment-boilerplate/storage/iss64/STOP     # ループ
# 端末 2 のワーカーを Ctrl+C
app php storage/iss64/register.php --remove
make down                                        # この iss64 の環境だけ止まる（COMPOSE_PROJECT_NAME=iss64）
```

- ログと結果（`storage/iss64/*.jsonl`・`check-*.txt`・`setup.json`）は、消す前に別の場所に写してください。`api_key.txt` は写さないでください。
- 結果は、記録のひな形の形でまとめます。
