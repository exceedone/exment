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
curl -fsSL https://exment.net/install.sh | sudo bash -s -- --domain example.com --email admin@example.com
```

Without a domain (http on the IP address, for a test or a closed network):

```sh
curl -fsSL https://exment.net/install.sh | sudo bash
```

The safer way: download it, read it, look at the plan, then run it:

```sh
curl -fsSLo exment-install.sh https://exment.net/install.sh
less exment-install.sh
sudo bash exment-install.sh --dry-run
sudo bash exment-install.sh --domain example.com --email admin@example.com
```

At the end it prints the URL. Open `<URL>/admin/install` (or `<URL>/install` when the prefix of the admin pages is empty) and follow the web installer. Do it soon: until it is done, anyone who opens the URL can set up the site.

### What it does

1. Checks the server and stops, before changing anything, when Exment, its nginx file, its php-fpm pool, its cron entry or its password file is already there, or when another program uses port 80.
2. Reads `https://exment.net/downloads/{ja,en}/exment.json` (version, php_min, size, sha256, url) and checks it.
3. Installs PHP 8.2 or later with the extensions Exment needs, nginx and php-fpm, from the packages of the distribution:
   - Ubuntu 24.04: PHP 8.3 of Ubuntu. Ubuntu 22.04: PHP 8.3 from the PPA `ondrej/php` (its signing key is downloaded from keyserver.ubuntu.com and checked against its fingerprint), because the PHP of Ubuntu 22.04 is 8.1.
   - RHEL 9 family: the module stream `php:8.3` (or `php:8.2`).
4. Writes a php-fpm pool of its own (`exment`), with its own socket.
5. Database (`--db`):
   - `mariadb` (default; MariaDB 10.11) or `mysql` (default on Ubuntu 22.04, whose MariaDB is 10.6): installed on this server, listening on 127.0.0.1 only. A database `exment` (utf8mb4) and a user `exment` with rights on it only are made; the password is generated and written to `/root/exment-db.txt` (mode 600, root only). It is never printed.
   - `external`: a database on another server, made beforehand. Nothing is installed or changed there.
6. Downloads the zip of the release, checks its size and sha256, checks that every entry is inside `exment/` (no `..`, no links), and unpacks it into the folder (`/var/www/exment`).
7. Writes `.env`: a new `APP_KEY`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, and the database without its password (the web installer shows the host, the name and the user; enter the password there, from `/root/exment-db.txt`). The files belong to the user of php-fpm (`www-data`, or `apache` on the RHEL family); `.env` is 640. With SELinux on, the files are labeled for the web server.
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
| `--address ADDRESS` | without a domain, the address in the URL (detected when not given; give the public IP when the server is behind NAT) |
| `--lang ja\|en` | the language of the messages and of the release (from `LANG` when not given) |
| `--db mariadb\|mysql\|external` | the database (see above) |
| `--db-host`, `--db-port`, `--db-name`, `--db-user` | the database (`--db-host` with `--db external` only) |
| `--dir PATH` | the folder of Exment (`/var/www/exment`) |
| `--dry-run` | print the plan only; change nothing |
| `--non-interactive` | ask nothing; a missing option is an error |
| `--yes` | do not ask "continue?" |

Without `--non-interactive`, it asks on the terminal for what is missing (the domain, the database on another server) and before it changes anything.

### Tests

`installer/linux/tests/` (run by `.github/workflows/installer.yml`):

- `dry-run.sh`: the plan and the checks of the options, in containers of Ubuntu 22.04 / 24.04, Rocky Linux 9 and AlmaLinux 9; the dry runs must change nothing.
- `full-run.sh`: a real run in a throwaway container (Ubuntu without systemd; AlmaLinux 9 with systemd), then checks: the web installer opens, `.env` is 640, the password is in the root-only file only, the database user connects, a second run is refused. Never run it on a real server.

HTTPS needs a real domain, so it is tested by hand: on a new server with a domain that points to it, run with `--domain` and `--email`, then check that `https://<domain>/` opens with a valid certificate, that `http://` redirects to it, and that `certbot renew --dry-run` passes.

## 日本語

`install.sh` は、新しい Linux サーバーに 1 つのコマンドで Exment を入れます。パッケージを入れ、Exment のリリースを置き、そのあとを Exment の Web インストーラーにわたします。データベースの入力と最初の管理者の作成は、Web インストーラーで行います。

### 対応しているサーバー

- Ubuntu 22.04 LTS、Ubuntu 24.04 LTS
- Rocky Linux 9、AlmaLinux 9、RHEL 9（RHEL で HTTPS にするときは、先に EPEL を設定してください）

新しいサーバーを使ってください。メモリーは 2 GB 以上、ディスクの空きは 3 GB 以上が要ります。

### 動かし方

このサーバーを指しているドメインがあるとき（Let's Encrypt で HTTPS にします）:

```sh
curl -fsSL https://exment.net/install.sh | sudo bash -s -- --domain example.com --email admin@example.com
```

ドメインがないとき（IP アドレスで http。試しや閉じたネットワーク向け）:

```sh
curl -fsSL https://exment.net/install.sh | sudo bash
```

より安全なやり方: ダウンロードして、中を読み、すること（プラン）を見てから動かします。

```sh
curl -fsSLo exment-install.sh https://exment.net/install.sh
less exment-install.sh
sudo bash exment-install.sh --dry-run
sudo bash exment-install.sh --domain example.com --email admin@example.com
```

最後に URL が出ます。`<URL>/admin/install`（管理画面の URL の接頭辞が空のときは `<URL>/install`）を開き、Web インストーラーの案内にそって進めてください。すぐに終えてください。終わるまでは、URL を開いただれでも設定できてしまいます。

### すること

1. サーバーを確かめます。Exment、その nginx のファイル、php-fpm のプール、cron、パスワードのファイルがもうあるときや、ほかのプログラムがポート 80 を使っているときは、何も変えずに止まります。
2. `https://exment.net/downloads/{ja,en}/exment.json`（版、php_min、大きさ、sha256、URL）を読み、確かめます。
3. Exment に要る拡張つきの PHP 8.2 以上、nginx、php-fpm を、ディストリビューションのパッケージから入れます。
   - Ubuntu 24.04: Ubuntu の PHP 8.3。Ubuntu 22.04: Ubuntu の PHP は 8.1 なので、PPA `ondrej/php` の PHP 8.3（署名の鍵は keyserver.ubuntu.com から取り、指紋を確かめます）。
   - RHEL 9 系: モジュール `php:8.3`（か `php:8.2`）。
4. Exment 専用の php-fpm のプール（`exment`、専用のソケット）を書きます。
5. データベース（`--db`）:
   - `mariadb`（標準。MariaDB 10.11）か `mysql`（Ubuntu 22.04 の標準。Ubuntu 22.04 の MariaDB は 10.6 のため）: このサーバーに入れ、127.0.0.1 だけで待ち受けます。データベース `exment`（utf8mb4）と、それだけを使えるユーザー `exment` を作ります。パスワードは自動で作り、`/root/exment-db.txt`（600。root だけが読めます）に書きます。画面には出しません。
   - `external`: ほかのサーバーのデータベース（先に作っておくこと）。そちらには何も入れず、何も変えません。
6. リリースの zip をダウンロードし、大きさと sha256 を確かめ、中身がすべて `exment/` の中にあること（`..` やリンクがないこと）を確かめてから、フォルダー（`/var/www/exment`）に展開します。
7. `.env` を書きます: 新しい `APP_KEY`、`APP_ENV=production`、`APP_DEBUG=false`、`APP_URL`、パスワードなしのデータベースの設定（Web インストーラーにホスト・名前・ユーザーが出ます。パスワードは `/root/exment-db.txt` を見て、そこで入れてください）。ファイルの持ち主は php-fpm のユーザー（`www-data`。RHEL 系は `apache`）、`.env` は 640 です。SELinux が有効なときは、Web サーバー用のラベルを付けます。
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
| `--address ADDRESS` | ドメインがないときに URL に使うアドレス（ふだんは自動。NAT の中のサーバーでは公開 IP を指定してください） |
| `--lang ja\|en` | メッセージとリリースの言語（ふだんは `LANG` から） |
| `--db mariadb\|mysql\|external` | データベース（上をご覧ください） |
| `--db-host`、`--db-port`、`--db-name`、`--db-user` | データベース（`--db-host` は `--db external` のときだけ） |
| `--dir PATH` | Exment を置くフォルダー（`/var/www/exment`） |
| `--dry-run` | すること（プラン）を出すだけで、何も変えません |
| `--non-interactive` | 何も聞きません。足りないオプションはエラーにします |
| `--yes` | 「続けますか」を聞きません |

`--non-interactive` がないときは、足りないこと（ドメイン、ほかのサーバーのデータベース）と、変える前の「続けますか」を端末で聞きます。

### テスト

`installer/linux/tests/`（`.github/workflows/installer.yml` が動かします）:

- `dry-run.sh`: プランとオプションのチェック。Ubuntu 22.04 / 24.04、Rocky Linux 9、AlmaLinux 9 のコンテナで動かし、ドライランが何も変えないことも確かめます。
- `full-run.sh`: 使い捨てのコンテナで本当に動かし（Ubuntu は systemd なし、AlmaLinux 9 は systemd あり）、Web インストーラーが開くこと、`.env` が 640 なこと、パスワードが root だけのファイルにしかないこと、データベースのユーザーがつながること、2 回目は断ることを確かめます。本物のサーバーでは動かさないでください。

HTTPS には本物のドメインが要るので、手で試します。そのドメインが指している新しいサーバーで `--domain` と `--email` を付けて動かし、`https://<ドメイン>/` が正しい証明書で開くこと、`http://` がそこへ転送されること、`certbot renew --dry-run` が通ることを確かめます。
