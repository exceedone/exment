# Exment on Azure

[English](#english) | [日本語](#日本語)

## English

Two ways to run Exment on an Azure VM, both with the [installer for Linux servers](https://exment.net/downloads/install.sh) (`install.sh`):

- **The template** (`main.bicep`, built into `azuredeploy.json`): one deployment makes the VM and runs the installer.
- **By hand**: a VM and one command.

In both cases the installer ends with the web installer of Exment (`<URL>/admin/install`), which asks for a setup token, the database, and makes the first administrator. Then `sudo bash install.sh --lock` closes the setup.

### The template

[![Deploy to Azure](https://aka.ms/deploytoazurebutton)](https://portal.azure.com/#create/Microsoft.Template/uri/https%3A%2F%2Fraw.githubusercontent.com%2Fexceedone%2Fexment%2Fmaster%2Finstaller%2Fazure%2Fazuredeploy.json)

> The button reads `azuredeploy.json` from the `master` branch: it works once this folder is merged there. Before that, or for your own changes, use the Azure CLI:
>
> ```sh
> az group create --name exment --location japaneast
> az deployment group create --resource-group exment --template-file main.bicep \
>   --parameters sshPublicKey="$(cat ~/.ssh/id_ed25519.pub)" adminCidr=203.0.113.10/32
> ```

What it makes:

| | Default | Optional |
| --- | --- | --- |
| Server | VM `Standard_B2s`, Ubuntu 24.04 (Canonical), Trusted launch, 30 GB StandardSSD (encrypted at rest by Azure), a static public IP with an Azure DNS name | another size or disk |
| Access | SSH with your public key only (password login off) | |
| Firewall (NSG) | 80 and 443 from anywhere; 22 only from `adminCidr` (required, no default) | |
| Database | MariaDB on the VM (`databaseType=mariadb`; or `mysql`) | Azure Database for MySQL Flexible Server (`azure-mysql`): private access only (a delegated subnet and a private DNS zone), 7 days of automated backups; the admin password is generated, kept in a Key Vault and never shown |
| HTTPS | none: http on the IP address (for a test only) | `domainName` and `email`: Let's Encrypt; or `useAzureDnsName=true` and `email`: Let's Encrypt on `<dnsLabelPrefix>.<region>.cloudapp.azure.com` |

On the first boot (cloud-init), the VM downloads `install.sh` (`installerUrl`), checks it against its sha256 (`installerSha256`, or the file at `installerSha256Url`) and stops when it does not match, then runs it with `--non-interactive`. The log: `/var/log/exment-bootstrap.log`.

After the deployment (the setup on the VM takes about 10 more minutes; with `domainName`, it first waits until the domain points to the `publicIpAddress` output):

1. Connect: `sshCommand` output.
2. Follow the setup: `sudo tail -f /var/log/exment-bootstrap.log`, until `Done`.
3. Open the `installUrl` output. The first page asks for the setup token: `sudo cat /root/exment-setup-token.txt`. The database page: `sudo cat /root/exment-db.txt` (root only).
4. When the web installer is done: `sudo bash /root/install.sh --lock`.
   For the full-text search (Meilisearch, with the search of the attachments), add `--meilisearch`: `sudo bash /root/install.sh --lock --meilisearch` (Exment 7.3.3 or later).

The outputs never hold a password, a token or a secret.

With MySQL, the VM reads the admin password from Key Vault once with its managed identity (the role "Key Vault Secrets User" on that one secret), makes a database `exment` and a user `exment` with rights on it only, and writes its password to `/root/exment-db.txt`. Exment connects with TLS (`MYSQL_ATTR_SSL_CA`), which the server requires. A new deployment of the template sets a new admin password (in Key Vault too); the user of Exment does not change.

Attachments stay on the VM. Exment can save them in Azure Blob Storage, but only with the access key of the storage account in `.env` (no managed identity), so the template does not set it up. To use it, follow [Change file save destination](https://exment.net/docs/#/additional_file_saveplace).

### By hand: a VM

1. Create a VM: Ubuntu Server 24.04 LTS (or 22.04), 2 GB of memory or more (`Standard_B2s`), SSH public key, a static public IP. Network security group: 80 and 443 from anywhere, 22 from your address only.
2. With a domain, point its A record to the public IP (or use the DNS name of the public IP).
3. Connect and run (with a domain):

   ```sh
   curl -fsSLO https://exment.net/downloads/install.sh
   curl -fsSLO https://exment.net/downloads/install.sh.sha256
   sha256sum -c install.sh.sha256
   sudo bash install.sh --domain exment.example.com --email admin@example.com
   ```

   Without a domain: `sudo bash install.sh --address <public IP>` (on Azure the installer would otherwise use the private address).
4. Open `<URL>/admin/install`, then `sudo bash install.sh --lock`.

### Monthly cost (rough estimates)

Estimates only, pay-as-you-go, in USD, for a small site; prices differ by region and change. Check the [Azure pricing calculator](https://azure.microsoft.com/pricing/calculator/).

| | About |
| --- | --- |
| VM `Standard_B2s` + 30 GB StandardSSD + static public IP | 35 – 50 |
| + MySQL Flexible Server `Standard_B1ms` (20 GB) | + 15 – 25 |
| Key Vault | under 1 |

### Backups

- Exment itself: **Backup** in the admin pages (to the VM; copy the files elsewhere).
- The VM: Azure Backup (a Recovery Services vault), or snapshots of the disk. With the database on the VM, this is also the backup of the database.
- MySQL Flexible Server: automated backups (7 days, point-in-time restore).

Deleting the resource group deletes everything, the backups of MySQL too. Keep a copy elsewhere.

### Updates

- Ubuntu installs its security updates by itself (unattended-upgrades). Reboot when `/var/run/reboot-required` is there.
- Exment: see [Update](https://exment.net/docs/#/update).
- MySQL Flexible Server: minor versions are upgraded by Azure in its maintenance window.
- The certificate of Let's Encrypt is renewed by the timer of certbot.

### App Service

Not covered by the template: `install.sh` needs a server of its own (root, nginx, php-fpm, cron). Exment can run on App Service by hand only, with limits: the document root must be set to `public/` with a startup command, only `/home` is kept (and it is slower), the cron of `php artisan schedule:run` has to be set up apart, and the web installer must be able to write `.env`. See [the manual](https://exment.net/docs/#/install_azure_web_apps).

## 日本語

Azure の VM で Exment を動かす方法は 2 つです。どちらも [Linux サーバー用のインストーラー](https://exment.net/downloads/install.sh)（`install.sh`）を使います。

- **テンプレート**（`main.bicep`。`azuredeploy.json` はこれをビルドしたもの）: 1 回のデプロイで VM を作り、インストーラーを動かします。
- **手で**: VM と、コマンドを 1 つ。

どちらも最後は Exment の Web インストーラー（`<URL>/admin/install`）です。セットアップ用のトークンとデータベースを聞き、最初の管理者を作ります。そのあと `sudo bash install.sh --lock` でセットアップを閉じます。

### テンプレート

[![Deploy to Azure](https://aka.ms/deploytoazurebutton)](https://portal.azure.com/#create/Microsoft.Template/uri/https%3A%2F%2Fraw.githubusercontent.com%2Fexceedone%2Fexment%2Fmaster%2Finstaller%2Fazure%2Fazuredeploy.json)

> このボタンは `master` ブランチの `azuredeploy.json` を読みます。このフォルダーが master に入ってから動きます。それまでや、自分で変えたときは Azure CLI を使ってください。
>
> ```sh
> az group create --name exment --location japaneast
> az deployment group create --resource-group exment --template-file main.bicep \
>   --parameters sshPublicKey="$(cat ~/.ssh/id_ed25519.pub)" adminCidr=203.0.113.10/32
> ```

作るもの:

| | 標準 | 選べるもの |
| --- | --- | --- |
| サーバー | VM `Standard_B2s`、Ubuntu 24.04（Canonical）、トラステッド起動、30 GB の StandardSSD（Azure が保存時に暗号化）、Azure の DNS 名つきの静的パブリック IP | ほかのサイズやディスク |
| 接続 | 公開鍵の SSH だけ（パスワードのログインは無効） | |
| ファイアウォール（NSG） | 80 と 443 はどこからでも。22 は `adminCidr` からだけ（必須。標準値なし） | |
| データベース | VM の MariaDB（`databaseType=mariadb`。`mysql` も可） | Azure Database for MySQL フレキシブルサーバー（`azure-mysql`）: プライベートアクセスだけ（委任したサブネットとプライベート DNS ゾーン）、7 日の自動バックアップ。管理者のパスワードは自動で作り、Key Vault に置き、どこにも出しません |
| HTTPS | なし: IP アドレスで http（試しだけ） | `domainName` と `email`: Let's Encrypt。または `useAzureDnsName=true` と `email`: `<dnsLabelPrefix>.<リージョン>.cloudapp.azure.com` で Let's Encrypt |

最初の起動（cloud-init）で、VM は `install.sh`（`installerUrl`）をダウンロードし、sha256（`installerSha256`、または `installerSha256Url` のファイル）を確かめ、合わないときは止まります。合えば `--non-interactive` で動かします。ログ: `/var/log/exment-bootstrap.log`。

デプロイのあと（VM のセットアップにさらに 10 分ほどかかります。`domainName` のときは、まずドメインが出力 `publicIpAddress` を指すまで待ちます）:

1. 接続: 出力 `sshCommand`。
2. 進み具合: `sudo tail -f /var/log/exment-bootstrap.log`（`Done` が出るまで）。
3. 出力 `installUrl` を開きます。最初の画面でセットアップ用のトークンを聞かれます: `sudo cat /root/exment-setup-token.txt`。データベースの画面: `sudo cat /root/exment-db.txt`（root だけ）。
4. Web インストーラーが終わったら: `sudo bash /root/install.sh --lock`。
   全文検索（Meilisearch。添付ファイルの検索も）を使うときは `--meilisearch` を足します: `sudo bash /root/install.sh --lock --meilisearch`（Exment 7.3.3 以降）。

出力には、パスワード・トークン・シークレットは出しません。

MySQL のときは、VM がマネージド ID（そのシークレット 1 つだけに「Key Vault シークレット ユーザー」のロール）で Key Vault から管理者のパスワードを 1 回だけ読み、データベース `exment` と、それだけを使えるユーザー `exment` を作り、そのパスワードを `/root/exment-db.txt` に書きます。Exment は TLS でつなぎます（`MYSQL_ATTR_SSL_CA`。サーバーが TLS を求めます）。テンプレートをもう一度デプロイすると、管理者のパスワードは新しくなります（Key Vault も）。Exment のユーザーは変わりません。

添付ファイルは VM に置きます。Exment は Azure Blob Storage にも保存できますが、`.env` にストレージアカウントのアクセスキーを書く方法だけ（マネージド ID は使えません）なので、テンプレートでは設定しません。使うときは [ファイル保存先の変更](https://exment.net/docs/#/ja/additional_file_saveplace) をご覧ください。

### 手で: VM

1. VM を作ります: Ubuntu Server 24.04 LTS（22.04 も可）、メモリー 2 GB 以上（`Standard_B2s`）、SSH 公開鍵、静的パブリック IP。ネットワークセキュリティグループ: 80 と 443 はどこからでも、22 は自分のアドレスだけ。
2. ドメインを使うときは、A レコードをパブリック IP に向けます（パブリック IP の DNS 名も使えます）。
3. 接続して動かします（ドメインあり）:

   ```sh
   curl -fsSLO https://exment.net/downloads/install.sh
   curl -fsSLO https://exment.net/downloads/install.sh.sha256
   sha256sum -c install.sh.sha256
   sudo bash install.sh --domain exment.example.com --email admin@example.com
   ```

   ドメインなし: `sudo bash install.sh --address <パブリック IP>`（Azure では、付けないとプライベートのアドレスを使ってしまいます）。
4. `<URL>/admin/install` を開き、そのあと `sudo bash install.sh --lock`。

### 月の費用（おおよそ）

小さなサイトの目安です（従量課金、米ドル）。リージョンで違い、変わることもあります。[Azure 料金計算ツール](https://azure.microsoft.com/ja-jp/pricing/calculator/) で確かめてください。

| | おおよそ |
| --- | --- |
| VM `Standard_B2s` + 30 GB の StandardSSD + 静的パブリック IP | 35 – 50 |
| + MySQL フレキシブルサーバー `Standard_B1ms`（20 GB） | + 15 – 25 |
| Key Vault | 1 未満 |

### バックアップ

- Exment: 管理画面の **バックアップ**（VM に保存します。ほかの場所にもコピーしてください）。
- VM: Azure Backup（Recovery Services コンテナー）か、ディスクのスナップショット。データベースが VM にあるときは、これがデータベースのバックアップにもなります。
- MySQL フレキシブルサーバー: 自動バックアップ（7 日。ポイントインタイムリストア）。

リソースグループを消すと、MySQL のバックアップも含めてすべて消えます。ほかの場所にもコピーを残してください。

### アップデート

- Ubuntu はセキュリティ更新を自分で入れます（unattended-upgrades）。`/var/run/reboot-required` があるときは再起動してください。
- Exment: [アップデート](https://exment.net/docs/#/ja/update) をご覧ください。
- MySQL フレキシブルサーバー: マイナーバージョンは Azure がメンテナンスの時間に上げます。
- Let's Encrypt の証明書は certbot のタイマーが更新します。

### App Service

テンプレートでは扱いません。`install.sh` には専用のサーバー（root、nginx、php-fpm、cron）が要ります。App Service では手で入れるだけで、制限があります: スタートアップコマンドでドキュメントルートを `public/` にすること、残るのは `/home` だけ（遅め）、`php artisan schedule:run` の cron は別に用意すること、Web インストーラーが `.env` に書けること。[マニュアル](https://exment.net/docs/#/ja/install_azure_web_apps) をご覧ください。
