# The installer for Linux servers

[English](#english) | [日本語](#日本語)

## English

`install.sh` sets up Exment on a new Linux server with one command. It installs the packages, puts the release of Exment in place and hands over to the web installer of Exment, which then asks for the database and makes the first administrator.

### Supported servers

- Ubuntu 22.04 LTS, Ubuntu 24.04 LTS
- Rocky Linux 9, AlmaLinux 9, RHEL 9 (on RHEL, set up EPEL first if you want HTTPS)

Use a new server, with 2 GB of memory or more and 3 GB of free disk space.

### Run it

With a domain that already points to this server (HTTPS with Let's Encrypt):

```sh
curl -fsSL https://exment.net/downloads/install.sh | sudo bash -s -- --domain example.com --email admin@example.com
```

Without a domain (http on the IP address, for a test or a closed network):

```sh
curl -fsSL https://exment.net/downloads/install.sh | sudo bash
```

The safer way: download it, read it, look at the plan, then run it:

```sh
curl -fsSLO https://exment.net/downloads/install.sh
curl -fsSLO https://exment.net/downloads/install.sh.sha256
sha256sum -c install.sh.sha256
less install.sh
sudo bash install.sh --dry-run
sudo bash install.sh --domain example.com --email admin@example.com
```

`install.sh.sha256` has the line `<sha256>  install.sh`; `sha256sum -c` prints `install.sh: OK` when the download is the published script.

At the end it prints the URL. Open `<URL>/admin/install` (or `<URL>/install` when the prefix of the admin pages is empty) and follow the web installer. Its first page asks for the setup token (Exment 7.3 and later): `sudo cat /root/exment-setup-token.txt`. Its database page shows the host, the name and the user; the password is in `/root/exment-db.txt`. Do it soon.

When the web installer is done, close the setup:

```sh
sudo bash install.sh --lock
```

It makes `.env` 640, takes back the write access of php-fpm to the code, and deletes the token file.

For the full-text search, add `--meilisearch` (needs Exment 7.3.3 or later): before closing the setup, it runs the script of Exment `resources/meilisearch/install-meilisearch.sh`. That installs Meilisearch v1.60.1 with Exment 8.1, v1.10.3 with older versions (the download checked against its sha256) as the service `meilisearch` on 127.0.0.1:7700 with a new master key, sets Exment up for it (`php artisan exment:meili-setup`), and adds the queue worker `exment-meili-worker`.

```sh
sudo bash install.sh --lock --meilisearch
```

### What it does

1. Checks the server and stops, before changing anything, when Exment, its nginx file, its php-fpm pool, its cron entry or its password file is already there, or when another program uses port 80.
2. Reads `https://exment.net/downloads/{ja,en}/exment.json` (version, php_min, size, sha256, url) and checks it.
3. Installs PHP 8.3 or later with the extensions Exment needs, nginx and php-fpm, and `poppler-utils` (`pdftotext`, so the search of the attachments reads PDF files), from the packages of the distribution:
   - Ubuntu 24.04: PHP 8.3 of Ubuntu. Ubuntu 22.04: PHP 8.3 from the PPA `ondrej/php` (its signing key is downloaded from keyserver.ubuntu.com and checked against its fingerprint), because the PHP of Ubuntu 22.04 is 8.1.
   - RHEL 9 family: the module stream `php:8.4` or `php:8.3` (RHEL 9.4 or later).
4. Writes a php-fpm pool of its own (`exment`), with its own socket.
5. Database (`--db`):
   - `mariadb` (default; MariaDB 10.11) or `mysql` (default on Ubuntu 22.04, whose MariaDB is 10.6; Exment 7.4 needs MariaDB 10.11 / MySQL 8.0 or later, and the installer stops before changing anything when the database would be older, as `--db mariadb` on Ubuntu 22.04 or a database server already there that is older): installed on this server, listening on 127.0.0.1 only. A database `exment` (utf8mb4) and a user `exment` with rights on it only are made; the password is generated and written to `/root/exment-db.txt` (mode 600, root only). It is never printed.
   - `external`: a database on another server, made beforehand. Nothing is installed or changed there; only its client (`mysqldump` and `mysql`, which the backups of Exment need) is installed here: `--db-client mysql` (default) or `--db-client mariadb`, the kind of the server.
6. Downloads the zip of the release, checks its size and sha256, checks that every entry is inside `exment/` (no `..`, no links), and unpacks it into the folder (`/var/www/exment`).
7. Writes `.env`: a new `APP_KEY`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, and the database without its password (the web installer shows the host, the name and the user; enter the password there, from `/root/exment-db.txt`). A one-time setup token is generated: the token goes to `/root/exment-setup-token.txt` (600, root only), its sha256 to `.env` (`EXMENT_SETUP_TOKEN_SHA256`). From Exment 7.3, the web installer asks for it before the database step, so that who only knows the URL cannot set up the site; older releases ignore it.

   Owner and permissions:
   - the code belongs to root, with the group of php-fpm (`www-data`, or `apache` on the RHEL family): 755 / 644, not writable by php-fpm. Updates of Exment are done as root (composer).
   - `storage/` and `bootstrap/cache/` belong to the user of php-fpm (775 / 664).
   - while the web installer runs: `.env` is 660 (root, group of php-fpm), and the folders the web installer publishes its files to (`public/`, `resources/lang/`, `resources/views/vendor/`, `app/Exment/`, `app/Admin/`) are writable by the group. `--lock` closes them and makes `.env` 640. To change `.env` from Exment later (as when restoring a backup from the web), make it 660 for that time.
   - With SELinux on, the files are labeled for the web server (`storage/`, `bootstrap/cache/` and `.env` writable; the folders of the setup until `--lock`).
8. Writes a server block of its own for nginx (`/etc/nginx/sites-available/exment.conf` and its link, or `/etc/nginx/conf.d/exment.conf`). Other sites are not touched. Only `index.php` runs; hidden files are closed. On Ubuntu, when nginx was installed just now, its welcome page is turned off (the link `sites-enabled/default`).
9. Opens http (and https) in firewalld or ufw when one of them is on.
10. Writes `/etc/cron.d/exment` for `php artisan schedule:run` every minute.
11. Checks that Exment answers.
12. With `--domain`: gets a certificate with `certbot --nginx` (from the packages of the distribution; EPEL on the RHEL family), redirects http to https, and sets `APP_URL=https://...` and `ADMIN_HTTPS=true`.

It does not make the administrator: the web installer of Exment does.

When a step fails, it stops and prints the step, what was done before it, what was changed on the server and what to remove before running it again. Nothing is undone on its own.

### Options

| Option | |
| --- | --- |
| `--domain NAME` | the domain of this server: HTTPS with Let's Encrypt (needs `--email`) |
| `--email ADDRESS` | the e-mail address for Let's Encrypt |
| `--address ADDRESS` | without a domain, the address in the URL. When not given: the public IP from the metadata of EC2 (IMDSv2) or Azure, else the address of the server (with a warning when it is a private one) |
| `--lang ja\|en` | the language of the messages and of the release (from `LANG` when not given) |
| `--db mariadb\|mysql\|external` | the database (see above) |
| `--db-host`, `--db-port`, `--db-name`, `--db-user` | the database (`--db-host` with `--db external` only) |
| `--db-client mysql\|mariadb` | with `--db external`: the client installed for the backups (`mysql` by default) |
| `--dir PATH` | the folder of Exment (`/var/www/exment`) |
| `--dry-run` | print the plan only; change nothing |
| `--non-interactive` | ask nothing; a missing option is an error |
| `--yes` | do not ask "continue?" |
| `--lock` | after the web installer: `.env` 640, the code not writable by php-fpm, the token file deleted (with `--dir` when not `/var/www/exment`) |
| `--meilisearch` | with `--lock`: Meilisearch for the full-text search on this server, and the queue worker (see above) |

Without `--non-interactive`, it asks on the terminal for what is missing (the domain, the database on another server) and before it changes anything.

At the first boot of a cloud server, the updates of the system (cloud-init, unattended-upgrades) can hold apt for a while: on Ubuntu the installer waits for them (15 minutes at most; `EXMENT_INSTALL_APT_WAIT=<seconds>` to change it), then stops with a message before it changes anything.

On Ubuntu 22.04, PHP comes from the PPA ondrej/php: its key is fetched from keyserver.ubuntu.com (its fingerprint and its user ID are checked). On a network that does not reach it, fetch the key on another computer, copy it to the server and run the installer with `EXMENT_INSTALL_PPA_KEY_FILE=<file>`. A key from keys.openpgp.org does not work: it has no user ID, which apt needs.

### Tests

`installer/linux/tests/` (run by `.github/workflows/installer.yml`):

- `dry-run.sh`: the plan and the checks of the options, in containers of Ubuntu 22.04 / 24.04, Rocky Linux 9 and AlmaLinux 9; the dry runs must change nothing.
- `full-run.sh`: a real run in a throwaway container (Ubuntu without systemd; AlmaLinux 9 with systemd), then checks: the owner and the permissions (php-fpm cannot write the code), the password and the token in their root-only files only (not in the output, not in `.env`), the database user and its rights, a second run is refused; then it goes through the web installer as a browser does (the token when the release asks for it, the database, the install, until `/admin/initialize`), runs `--lock` and checks again. Never run it on a real server.

Tested by hand on a real server (CI cannot):

- HTTPS: on a new server with a domain that points to it, run with `--domain` and `--email`; `https://<domain>/` opens with a valid certificate, `http://` redirects to it, `certbot renew --dry-run` passes, `systemctl list-timers` shows the renewal.
- SELinux: on Rocky Linux / AlmaLinux with `getenforce` = Enforcing, the web installer finishes (no AVC denials in `ausearch -m avc -ts recent`), and after `--lock` the site still works.
- firewalld (RHEL family) and ufw (Ubuntu, when on): http / https are open after the run.
- A reboot: nginx, php-fpm, the database and cron start again.

## 日本語

`install.sh` は、新しい Linux サーバーに 1 つのコマンドで Exment を入れます。パッケージを入れ、Exment のリリースを置き、そのあとを Exment の Web インストーラーにわたします。データベースの入力と最初の管理者の作成は、Web インストーラーで行います。

### 対応しているサーバー

- Ubuntu 22.04 LTS、Ubuntu 24.04 LTS
- Rocky Linux 9、AlmaLinux 9、RHEL 9（RHEL で HTTPS にするときは、先に EPEL を設定してください）

新しいサーバーを使ってください。メモリーは 2 GB 以上、ディスクの空きは 3 GB 以上が要ります。

### 動かし方

このサーバーを指しているドメインがあるとき（Let's Encrypt で HTTPS にします）:

```sh
curl -fsSL https://exment.net/downloads/install.sh | sudo bash -s -- --domain example.com --email admin@example.com
```

ドメインがないとき（IP アドレスで http。試しや閉じたネットワーク向け）:

```sh
curl -fsSL https://exment.net/downloads/install.sh | sudo bash
```

より安全なやり方: ダウンロードして、中を読み、すること（プラン）を見てから動かします。

```sh
curl -fsSLO https://exment.net/downloads/install.sh
curl -fsSLO https://exment.net/downloads/install.sh.sha256
sha256sum -c install.sh.sha256
less install.sh
sudo bash install.sh --dry-run
sudo bash install.sh --domain example.com --email admin@example.com
```

`install.sh.sha256` には `<sha256>  install.sh` の 1 行があります。ダウンロードしたものが公開されたスクリプトのとおりなら、`sha256sum -c` は `install.sh: OK` と出します。

最後に URL が出ます。`<URL>/admin/install`（管理画面の URL の接頭辞が空のときは `<URL>/install`）を開き、Web インストーラーの案内にそって進めてください。最初の画面でセットアップ用のトークンを聞かれます（Exment 7.3 から）: `sudo cat /root/exment-setup-token.txt`。データベースの画面にはホスト・名前・ユーザーが出ます。パスワードは `/root/exment-db.txt` にあります。すぐに終えてください。

Web インストーラーが終わったら、セットアップを閉じます。

```sh
sudo bash install.sh --lock
```

`.env` を 640 にし、php-fpm からコードに書けないように戻し、トークンのファイルを消します。

全文検索を使うときは `--meilisearch` を足します（Exment 7.3.3 以降）。セットアップを閉じる前に、Exment のスクリプト `resources/meilisearch/install-meilisearch.sh` を動かします。Meilisearch（Exment 8.1 は v1.60.1、それより前は v1.10.3。取ってきたものを sha256 で確かめます）をサービス `meilisearch`（127.0.0.1:7700、新しいマスターキー）として入れ、Exment をそれに合わせ（`php artisan exment:meili-setup`）、キューのワーカー `exment-meili-worker` を足します。

```sh
sudo bash install.sh --lock --meilisearch
```

### すること

1. サーバーを確かめます。Exment、その nginx のファイル、php-fpm のプール、cron、パスワードのファイルがもうあるときや、ほかのプログラムがポート 80 を使っているときは、何も変えずに止まります。
2. `https://exment.net/downloads/{ja,en}/exment.json`（版、php_min、大きさ、sha256、URL）を読み、確かめます。
3. Exment に要る拡張つきの PHP 8.3 以上、nginx、php-fpm と、`poppler-utils`（`pdftotext`。添付ファイルの検索で PDF を読むため）を、ディストリビューションのパッケージから入れます。
   - Ubuntu 24.04: Ubuntu の PHP 8.3。Ubuntu 22.04: Ubuntu の PHP は 8.1 なので、PPA `ondrej/php` の PHP 8.3（署名の鍵は keyserver.ubuntu.com から取り、指紋を確かめます）。
   - RHEL 9 系: モジュール `php:8.4` か `php:8.3`（RHEL 9.4 以降）。
4. Exment 専用の php-fpm のプール（`exment`、専用のソケット）を書きます。
5. データベース（`--db`）:
   - `mariadb`（標準。MariaDB 10.11）か `mysql`（Ubuntu 22.04 の標準。Ubuntu 22.04 の MariaDB は 10.6 のため。Exment 7.4 には MariaDB 10.11 / MySQL 8.0 以上が要ります。Ubuntu 22.04 の `--db mariadb` や、もとからある古いデータベースのサーバーのように、それより古くなるときは、何も変えずに止まります）: このサーバーに入れ、127.0.0.1 だけで待ち受けます。データベース `exment`（utf8mb4）と、それだけを使えるユーザー `exment` を作ります。パスワードは自動で作り、`/root/exment-db.txt`（600。root だけが読めます）に書きます。画面には出しません。
   - `external`: ほかのサーバーのデータベース（先に作っておくこと）。そちらには何も入れず、何も変えません。ここには、Exment のバックアップに要るクライアント（`mysqldump` と `mysql`）だけを入れます: `--db-client mysql`（標準）か `--db-client mariadb`。サーバーの種類に合わせてください。
6. リリースの zip をダウンロードし、大きさと sha256 を確かめ、中身がすべて `exment/` の中にあること（`..` やリンクがないこと）を確かめてから、フォルダー（`/var/www/exment`）に展開します。
7. `.env` を書きます: 新しい `APP_KEY`、`APP_ENV=production`、`APP_DEBUG=false`、`APP_URL`、パスワードなしのデータベースの設定（Web インストーラーにホスト・名前・ユーザーが出ます。パスワードは `/root/exment-db.txt` を見て、そこで入れてください）。1 回かぎりのセットアップ用のトークンも作ります。トークンは `/root/exment-setup-token.txt`（600。root だけ）に、その sha256 は `.env`（`EXMENT_SETUP_TOKEN_SHA256`）に書きます。Exment 7.3 からは、Web インストーラーがデータベースの前にトークンを聞くので、URL を知っているだけの人は設定できません（古い版は使いません）。

   持ち主と権限:
   - コードの持ち主は root、グループは php-fpm のもの（`www-data`。RHEL 系は `apache`）: 755 / 644 で、php-fpm からは書けません。Exment のアップデートは root で（composer）行います。
   - `storage/` と `bootstrap/cache/` の持ち主は php-fpm のユーザーです（775 / 664）。
   - Web インストーラーのあいだだけ: `.env` は 660（root、php-fpm のグループ）、Web インストーラーがファイルを置くフォルダー（`public/`、`resources/lang/`、`resources/views/vendor/`、`app/Exment/`、`app/Admin/`）はグループが書けます。`--lock` で閉じ、`.env` を 640 にします。あとで Exment から `.env` を変えるとき（Web からのバックアップの復元など）は、そのあいだだけ 660 にしてください。
   - SELinux が有効なときは、Web サーバー用のラベルを付けます（`storage/`、`bootstrap/cache/`、`.env` は書き込み可。セットアップのフォルダーは `--lock` まで）。
8. nginx に Exment 専用の server ブロックを書きます（`/etc/nginx/sites-available/exment.conf` とそのリンク、または `/etc/nginx/conf.d/exment.conf`）。ほかのサイトは触りません。動かす PHP は `index.php` だけで、隠しファイルは開けません。Ubuntu で nginx をいま入れたときは、ようこその画面（`sites-enabled/default` のリンク）を止めます。
9. firewalld か ufw が動いているときは、http（と https）を通します。
10. `/etc/cron.d/exment` に、毎分の `php artisan schedule:run` を書きます。
11. Exment が応えるかを確かめます。
12. `--domain` のとき: `certbot --nginx`（ディストリビューションのパッケージ。RHEL 系は EPEL）で証明書を取り、http を https へ転送し、`APP_URL=https://...` と `ADMIN_HTTPS=true` を書きます。

管理者は作りません。Exment の Web インストーラーで作ります。

手順が失敗したときは、そこで止まり、止まった手順、それまでに終わったこと、サーバーで変えたこと、もう一度動かす前に消すものを表示します。自動では元に戻しません。

### オプション

| オプション | |
| --- | --- |
| `--domain NAME` | このサーバーのドメイン。Let's Encrypt で HTTPS にします（`--email` も要ります） |
| `--email ADDRESS` | Let's Encrypt に知らせるメールアドレス |
| `--address ADDRESS` | ドメインがないときに URL に使うアドレス。ないときは、EC2（IMDSv2）か Azure のメタデータの公開 IP、なければこのサーバーのアドレス（プライベートなアドレスのときは注意を出します） |
| `--lang ja\|en` | メッセージとリリースの言語（ふだんは `LANG` から） |
| `--db mariadb\|mysql\|external` | データベース（上をご覧ください） |
| `--db-host`、`--db-port`、`--db-name`、`--db-user` | データベース（`--db-host` は `--db external` のときだけ） |
| `--db-client mysql\|mariadb` | `--db external` のとき、バックアップ用に入れるクライアント（標準は `mysql`） |
| `--dir PATH` | Exment を置くフォルダー（`/var/www/exment`） |
| `--dry-run` | すること（プラン）を出すだけで、何も変えません |
| `--non-interactive` | 何も聞きません。足りないオプションはエラーにします |
| `--yes` | 「続けますか」を聞きません |
| `--lock` | Web インストーラーのあとに: `.env` を 640 に、コードを php-fpm から書けないようにし、トークンのファイルを消します（`/var/www/exment` でないときは `--dir` も） |
| `--meilisearch` | `--lock` といっしょに: 全文検索の Meilisearch とキューのワーカーをこのサーバーに入れます（上を参照） |

`--non-interactive` がないときは、足りないこと（ドメイン、ほかのサーバーのデータベース）と、変える前の「続けますか」を端末で聞きます。

クラウドのサーバーの最初の起動では、システムの更新（cloud-init、unattended-upgrades）がしばらく apt を使います。Ubuntu では、インストーラーはその終わりを待ち（最大 15 分。`EXMENT_INSTALL_APT_WAIT=<秒>` で変えられます）、それでも終わらないときは、何も変えずにメッセージを出して止まります。

Ubuntu 22.04 では、PHP を PPA ondrej/php から入れます。その鍵は keyserver.ubuntu.com から取ります（指紋とユーザー ID を確かめます）。そこにつながらないネットワークでは、ほかのパソコンで鍵を取ってサーバーに写し、`EXMENT_INSTALL_PPA_KEY_FILE=<ファイル>` を付けてインストーラーを動かしてください。keys.openpgp.org の鍵は使えません（apt に要るユーザー ID がありません）。

### テスト

`installer/linux/tests/`（`.github/workflows/installer.yml` が動かします）:

- `dry-run.sh`: プランとオプションのチェック。Ubuntu 22.04 / 24.04、Rocky Linux 9、AlmaLinux 9 のコンテナで動かし、ドライランが何も変えないことも確かめます。
- `full-run.sh`: 使い捨てのコンテナで本当に動かし（Ubuntu は systemd なし、AlmaLinux 9 は systemd あり）、持ち主と権限（php-fpm がコードに書けないこと）、パスワードとトークンが root だけのファイルにしかないこと（出力にも `.env` にもないこと）、データベースのユーザーと権限、2 回目は断ることを確かめます。そのあと、ブラウザーと同じように Web インストーラーを進め（リリースが聞くときはトークン、データベース、インストール、`/admin/initialize` まで）、`--lock` を動かして、もう一度確かめます。本物のサーバーでは動かさないでください。

本物のサーバーで手で試すこと（CI ではできません）:

- HTTPS: ドメインが指している新しいサーバーで `--domain` と `--email` を付けて動かし、`https://<ドメイン>/` が正しい証明書で開くこと、`http://` がそこへ転送されること、`certbot renew --dry-run` が通ること、`systemctl list-timers` に更新が出ること。
- SELinux: `getenforce` が Enforcing の Rocky Linux / AlmaLinux で、Web インストーラーが終わること（`ausearch -m avc -ts recent` に拒否が出ないこと）、`--lock` のあとも動くこと。
- firewalld（RHEL 系）と ufw（Ubuntu で有効なとき）: 動かしたあと http / https が通ること。
- 再起動: nginx、php-fpm、データベース、cron がまた起動すること。
