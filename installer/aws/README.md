# Exment on AWS

[English](#english) | [日本語](#日本語)

## English

Two ways to run Exment on AWS, both with the [installer for Linux servers](https://exment.net/downloads/install.sh) (`install.sh`):

- **CloudFormation** (`exment.yaml`): one stack makes the server and runs the installer.
- **By hand**: an EC2 instance or a Lightsail instance, and one command.

In both cases the installer ends with the web installer of Exment (`<URL>/admin/install`), which asks for a setup token, the database, and makes the first administrator. Then `sudo bash install.sh --lock` closes the setup.

### CloudFormation

[![Launch Stack](https://s3.amazonaws.com/cloudformation-examples/cloudformation-launch-stack.png)](https://console.aws.amazon.com/cloudformation/home#/stacks/quickcreate?stackName=exment&templateURL=TEMPLATE_URL)

> The button needs the template on an S3 URL (`TEMPLATE_URL` above); it is not published yet. Until then, open **CloudFormation > Create stack > Upload a template file** and choose `exment.yaml`, or use the AWS CLI:
>
> ```sh
> aws cloudformation deploy --stack-name exment --template-file exment.yaml \
>   --capabilities CAPABILITY_IAM --parameter-overrides AdminCidr=203.0.113.10/32
> ```

What the stack makes:

| | Default | Optional |
| --- | --- | --- |
| Network | the default VPC | a public subnet of your VPC (`VpcId`, `SubnetId`) |
| Server | EC2 `t3.small`, Ubuntu 24.04 (the AMI from the public SSM parameter of Canonical), 20 GiB gp3 encrypted, IMDSv2 required, an Elastic IP | another instance type or size |
| Access | AWS Systems Manager Session Manager (an IAM role with `AmazonSSMManagedInstanceCore`) | SSH with a key pair (`KeyName`) |
| Firewall | 80 and 443 from anywhere; 22 only from `AdminCidr` (required, no default) | |
| Database | MariaDB on the instance (`DatabaseType=mariadb`; or `mysql`) | Amazon RDS for MySQL (`rds-mysql`): private, encrypted, 7 days of automated backups, the admin password made by RDS and kept in AWS Secrets Manager |
| Attachments | on the instance | an S3 bucket (`AttachmentsBucket=true`): public access blocked, encrypted, TLS only, versioning (old versions kept 30 days); the instance uses it through its IAM role, without an access key |
| HTTPS | none: http on the IP address (for a test only) | `DomainName` and `Email`: Let's Encrypt; with `HostedZoneId` the A record is made in Route 53 |

On the first boot, the instance downloads `install.sh` (`InstallerUrl`), checks it against its sha256 (`InstallerSha256`, or the file at `InstallerSha256Url`) and stops when it does not match, then runs it with `--non-interactive`. The log: `/var/log/exment-bootstrap.log`.

After the stack is created (the setup on the instance takes about 10 more minutes; with `DomainName`, it first waits until the domain points to the `PublicIp` output):

1. Connect: `ConnectCommand` output (`aws ssm start-session ...`, or **Connect > Session Manager** in the EC2 console).
2. Follow the setup: `sudo tail -f /var/log/exment-bootstrap.log`, until `Done`.
3. Open the `InstallUrl` output. The first page asks for the setup token: `sudo cat /root/exment-setup-token.txt`. The database page: `sudo cat /root/exment-db.txt` (root only).
4. When the web installer is done: `sudo bash /root/install.sh --lock`.
   For the full-text search (Meilisearch, with the search of the attachments), add `--meilisearch`: `sudo bash /root/install.sh --lock --meilisearch` (Exment 7.3.3 or later).

The outputs never hold a password, a token or a secret: only the commands that show them on the instance, to root.

With RDS, the instance reads the admin credentials of RDS from Secrets Manager once, makes a database `exment` and a user `exment` with rights on it only, and writes its password to `/root/exment-db.txt`. Exment connects to RDS with TLS (`MYSQL_ATTR_SSL_CA`, the CA bundle of RDS). The admin password of RDS is rotated by RDS; Exment does not use it. When the user is made, the instance deletes the inline policy `exment-database-admin-read` from its own role, so it can no longer read the admin credentials (the log says so; if it could not, remove the policy in the IAM console). A stack update that changes this policy puts it back until the next setup.

With the S3 bucket, attachments are saved in S3 (`EXMENT_DRIVER_EXMENT=s3`, `AWS_BUCKET_EXMENT`, no access key). A download sends the browser to a signed URL of S3, so the browser must be able to reach S3. Backups, plugins and templates stay on the instance. The bucket is kept when the stack is deleted.

### By hand: EC2

1. Launch an instance: Ubuntu 24.04 (or 22.04, Rocky Linux 9, AlmaLinux 9), 2 GB of memory or more (`t3.small`), 20 GB of disk, a public IP (an Elastic IP is best). Security group: 80 and 443 from anywhere, 22 from your address only. Require IMDSv2.
2. With a domain, point its A record to the public IP.
3. Connect and run (with a domain):

   ```sh
   curl -fsSLO https://exment.net/downloads/install.sh
   curl -fsSLO https://exment.net/downloads/install.sh.sha256
   sha256sum -c install.sh.sha256
   sudo bash install.sh --domain exment.example.com --email admin@example.com
   ```

   Without a domain: `sudo bash install.sh --address <public IP>` (on EC2 the installer would otherwise use the private address).
4. Open `<URL>/admin/install`, then `sudo bash install.sh --lock`.

### By hand: Lightsail

1. Create an instance: **Linux/Unix > OS Only > Ubuntu 24.04 LTS**, the plan with 2 GB of memory or more.
2. **Networking**: attach a static IP; add a rule for HTTPS (443). Limit SSH (22) to your address if you can (the browser-based SSH of Lightsail needs its own range).
3. Run the same commands as for EC2 (with `--address <static IP>` without a domain).

### Monthly cost (rough estimates)

Estimates only, on-demand, in USD, for a small site; prices differ by region and change. Check the [AWS Pricing Calculator](https://calculator.aws/).

| | About |
| --- | --- |
| EC2 `t3.small` + 20 GB gp3 + public IPv4 | 20 – 30 |
| + RDS `db.t4g.micro` (MySQL 8.4, single-AZ, 20 GB) | + 15 – 25 |
| + S3 | a few cents per GB |
| Lightsail 2 GB plan (with a static IP) | 10 – 15 |

RDS for MySQL 8.0 is past its standard support: it adds RDS Extended Support charges (per vCPU-hour), often more than the instance itself. The template uses 8.4 by default.

### Backups

- Exment itself: **Backup** in the admin pages (to the instance; copy the files elsewhere).
- The instance: EBS snapshots, on a schedule with AWS Backup or Amazon Data Lifecycle Manager. With the database on the instance, this is also the backup of the database.
- RDS: automated backups (7 days, point-in-time restore). A final snapshot is taken when the stack is deleted.
- S3: versioning keeps old versions of attachments for 30 days.

Deleting the stack deletes the instance and its disk (with a database on it). Take a snapshot first.

### Updates

- Ubuntu installs its security updates by itself (unattended-upgrades). Reboot when `/var/run/reboot-required` is there.
- Exment: see [Update](https://exment.net/docs/#/update).
- RDS: minor versions are upgraded in the maintenance window.
- The certificate of Let's Encrypt is renewed by the timer of certbot.

### App Service / Elastic Beanstalk

Not covered by these templates: `install.sh` needs a server of its own (root, nginx, php-fpm, cron). Exment can run on a PaaS by hand only, with limits: the cron of `php artisan schedule:run` has to be set up apart, files written by Exment (attachments, plugins, backups) need shared or S3 storage, and the web installer must be able to write `.env`. See [the manual](https://exment.net/docs/#/install_aws).

## 日本語

AWS で Exment を動かす方法は 2 つです。どちらも [Linux サーバー用のインストーラー](https://exment.net/downloads/install.sh)（`install.sh`）を使います。

- **CloudFormation**（`exment.yaml`）: 1 つのスタックでサーバーを作り、インストーラーを動かします。
- **手で**: EC2 か Lightsail のインスタンスに、コマンドを 1 つ。

どちらも最後は Exment の Web インストーラー（`<URL>/admin/install`）です。セットアップ用のトークンとデータベースを聞き、最初の管理者を作ります。そのあと `sudo bash install.sh --lock` でセットアップを閉じます。

### CloudFormation

[![Launch Stack](https://s3.amazonaws.com/cloudformation-examples/cloudformation-launch-stack.png)](https://console.aws.amazon.com/cloudformation/home#/stacks/quickcreate?stackName=exment&templateURL=TEMPLATE_URL)

> このボタンには、S3 の URL に置いたテンプレートが要ります（上の `TEMPLATE_URL`）。まだ公開していません。それまでは **CloudFormation > スタックの作成 > テンプレートファイルのアップロード** で `exment.yaml` を選ぶか、AWS CLI を使ってください。
>
> ```sh
> aws cloudformation deploy --stack-name exment --template-file exment.yaml \
>   --capabilities CAPABILITY_IAM --parameter-overrides AdminCidr=203.0.113.10/32
> ```

スタックが作るもの:

| | 標準 | 選べるもの |
| --- | --- | --- |
| ネットワーク | デフォルト VPC | 自分の VPC のパブリックサブネット（`VpcId`、`SubnetId`） |
| サーバー | EC2 `t3.small`、Ubuntu 24.04（Canonical の公開 SSM パラメーターの AMI）、20 GiB の gp3（暗号化）、IMDSv2 必須、Elastic IP | ほかのインスタンスタイプや大きさ |
| 接続 | AWS Systems Manager の Session Manager（`AmazonSSMManagedInstanceCore` の IAM ロール） | キーペアで SSH（`KeyName`） |
| ファイアウォール | 80 と 443 はどこからでも。22 は `AdminCidr` からだけ（必須。標準値なし） | |
| データベース | インスタンスの MariaDB（`DatabaseType=mariadb`。`mysql` も可） | Amazon RDS for MySQL（`rds-mysql`）: プライベート、暗号化、7 日の自動バックアップ。管理者のパスワードは RDS が作り、AWS Secrets Manager に置きます |
| 添付ファイル | インスタンスの中 | S3 バケット（`AttachmentsBucket=true`）: 公開アクセスはブロック、暗号化、TLS だけ、バージョニング（古い版は 30 日）。インスタンスは IAM ロールで使い、アクセスキーは使いません |
| HTTPS | なし: IP アドレスで http（試しだけ） | `DomainName` と `Email`: Let's Encrypt。`HostedZoneId` があれば Route 53 に A レコードを作ります |

最初の起動で、インスタンスは `install.sh`（`InstallerUrl`）をダウンロードし、sha256（`InstallerSha256`、または `InstallerSha256Url` のファイル）を確かめ、合わないときは止まります。合えば `--non-interactive` で動かします。ログ: `/var/log/exment-bootstrap.log`。

スタックができたあと（インスタンスのセットアップにさらに 10 分ほどかかります。`DomainName` のときは、まずドメインが出力 `PublicIp` を指すまで待ちます）:

1. 接続: 出力 `ConnectCommand`（`aws ssm start-session ...`。または EC2 コンソールの **接続 > Session Manager**）。
2. 進み具合: `sudo tail -f /var/log/exment-bootstrap.log`（`Done` が出るまで）。
3. 出力 `InstallUrl` を開きます。最初の画面でセットアップ用のトークンを聞かれます: `sudo cat /root/exment-setup-token.txt`。データベースの画面: `sudo cat /root/exment-db.txt`（root だけ）。
4. Web インストーラーが終わったら: `sudo bash /root/install.sh --lock`。
   全文検索（Meilisearch。添付ファイルの検索も）を使うときは `--meilisearch` を足します: `sudo bash /root/install.sh --lock --meilisearch`（Exment 7.3.3 以降）。

出力には、パスワード・トークン・シークレットは出しません。インスタンスの中で root がそれを見るコマンドだけです。

RDS のときは、インスタンスが Secrets Manager から RDS の管理者の情報を 1 回だけ読み、データベース `exment` と、それだけを使えるユーザー `exment` を作り、そのパスワードを `/root/exment-db.txt` に書きます。Exment は TLS で RDS につなぎます（`MYSQL_ATTR_SSL_CA`。RDS の CA バンドル）。RDS の管理者のパスワードは RDS がローテーションしますが、Exment は使いません。ユーザーを作ったら、インスタンスは自分のロールからインラインポリシー `exment-database-admin-read` を消し、管理者の情報を読めなくします（ログに出ます。消せなかったときは IAM コンソールで消してください）。このポリシーを変えるスタックの更新をすると、また付きます。

S3 バケットのときは、添付ファイルを S3 に保存します（`EXMENT_DRIVER_EXMENT=s3`、`AWS_BUCKET_EXMENT`。アクセスキーなし）。ダウンロードはブラウザーを S3 の署名付き URL へ送るので、ブラウザーから S3 に届く必要があります。バックアップ・プラグイン・テンプレートはインスタンスに置いたままです。スタックを消しても、バケットは残ります。

### 手で: EC2

1. インスタンスを起動します: Ubuntu 24.04（22.04、Rocky Linux 9、AlmaLinux 9 も可）、メモリー 2 GB 以上（`t3.small`）、ディスク 20 GB、パブリック IP（Elastic IP がおすすめ）。セキュリティグループ: 80 と 443 はどこからでも、22 は自分のアドレスだけ。IMDSv2 を必須に。
2. ドメインを使うときは、A レコードをパブリック IP に向けます。
3. 接続して動かします（ドメインあり）:

   ```sh
   curl -fsSLO https://exment.net/downloads/install.sh
   curl -fsSLO https://exment.net/downloads/install.sh.sha256
   sha256sum -c install.sh.sha256
   sudo bash install.sh --domain exment.example.com --email admin@example.com
   ```

   ドメインなし: `sudo bash install.sh --address <パブリック IP>`（EC2 では、付けないとプライベートのアドレスを使ってしまいます）。
4. `<URL>/admin/install` を開き、そのあと `sudo bash install.sh --lock`。

### 手で: Lightsail

1. インスタンスを作ります: **Linux/Unix > OS のみ > Ubuntu 24.04 LTS**、メモリー 2 GB 以上のプラン。
2. **ネットワーク**: 静的 IP を付け、HTTPS（443）のルールを足します。できれば SSH（22）は自分のアドレスだけに（Lightsail のブラウザーの SSH には、その範囲が要ります）。
3. EC2 と同じコマンドを動かします（ドメインなしは `--address <静的 IP>`）。

### 月の費用（おおよそ）

小さなサイトの目安です（オンデマンド、米ドル）。リージョンで違い、変わることもあります。[AWS Pricing Calculator](https://calculator.aws/) で確かめてください。

| | おおよそ |
| --- | --- |
| EC2 `t3.small` + 20 GB の gp3 + パブリック IPv4 | 20 – 30 |
| + RDS `db.t4g.micro`（MySQL 8.4、シングル AZ、20 GB） | + 15 – 25 |
| + S3 | 1 GB あたり数セント |
| Lightsail 2 GB のプラン（静的 IP 込み） | 10 – 15 |

RDS for MySQL 8.0 は標準サポートが終わっていて、RDS 延長サポートの料金（vCPU 時間あたり）がかかります。インスタンスより高くなることもあります。テンプレートの標準は 8.4 です。

### バックアップ

- Exment: 管理画面の **バックアップ**（インスタンスに保存します。ほかの場所にもコピーしてください）。
- インスタンス: EBS スナップショット。AWS Backup か Amazon Data Lifecycle Manager で定期的に。データベースがインスタンスにあるときは、これがデータベースのバックアップにもなります。
- RDS: 自動バックアップ（7 日。ポイントインタイムリカバリ）。スタックを消すときに最後のスナップショットを取ります。
- S3: バージョニングで、添付ファイルの古い版を 30 日残します。

スタックを消すと、インスタンスとそのディスク（中のデータベースも）が消えます。先にスナップショットを取ってください。

### アップデート

- Ubuntu はセキュリティ更新を自分で入れます（unattended-upgrades）。`/var/run/reboot-required` があるときは再起動してください。
- Exment: [アップデート](https://exment.net/docs/#/ja/update) をご覧ください。
- RDS: マイナーバージョンはメンテナンスウィンドウで上がります。
- Let's Encrypt の証明書は certbot のタイマーが更新します。

### App Service / Elastic Beanstalk

このテンプレートでは扱いません。`install.sh` には専用のサーバー（root、nginx、php-fpm、cron）が要ります。PaaS では手で入れるだけで、制限があります: `php artisan schedule:run` の cron は別に用意すること、Exment が書くファイル（添付ファイル、プラグイン、バックアップ）は共有ストレージか S3 に置くこと、Web インストーラーが `.env` に書けること。[マニュアル](https://exment.net/docs/#/ja/install_aws) をご覧ください。
