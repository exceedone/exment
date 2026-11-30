<p align="center">
<b>English</b> | <a href="README.ja.md">日本語</a> | <a href="README.vi.md">Tiếng Việt</a>
</p>

<p align="center">
<picture>
<source media="(prefers-color-scheme: dark)" srcset=".github/images/exment_logo_dark.svg">
<img src=".github/images/exment_logo.svg" alt="Exment" width="360">
</picture>
</p>

<h3 align="center">Free, open-source, no-code web database for business apps</h3>

<p align="center">
<a href="https://github.com/exceedone/exment/releases/latest"><img src="https://img.shields.io/github/v/release/exceedone/exment?sort=semver" alt="Latest release"></a>
<a href="LICENSE"><img src="https://img.shields.io/github/license/exceedone/exment" alt="License: GPL-3.0"></a>
<a href="https://packagist.org/packages/exceedone/exment"><img src="https://img.shields.io/packagist/dt/exceedone/exment" alt="Packagist downloads"></a>
<a href="https://packagist.org/packages/exceedone/exment"><img src="https://img.shields.io/packagist/dependency-v/exceedone/exment/php" alt="PHP version"></a>
</p>

<p align="center">
<a href="https://exment.net/en/">Website</a> ·
<a href="https://exment.net/en/demo-env/">Demo</a> ·
<a href="https://exment.net/docs/quickstart.html">Install</a> ·
<a href="https://exment.net/docs/">Documentation</a> ·
<a href="https://exment.net/docs/release_note.html">Release notes</a> ·
<a href="https://exment.net/en/roadmap/">Roadmap</a>
</p>

<p align="center">
<img src="https://exment.net/docs/img/view_kanban/kanban_board.png" alt="Exment kanban view" width="800"><br>
<sub>Kanban view (sample data in Japanese). The interface is available in English, Japanese, German, Spanish, Korean, Vietnamese and Chinese.</sub>
</p>


## What is Exment?
**Exment is a self-hosted, open-source (GPL-3.0) web database for building business applications (tables, forms, views, workflows and dashboards) in the browser, without programming.**

Use it to bring customers, deals, requests, assets and other information scattered across spreadsheets and files into one place. It is a PHP (Laravel) application, so it runs on your own server, in the cloud, or on ordinary PHP + MySQL web hosting. There are no per-user fees and no limits on users.

### Key features
- **No-code tables and forms**: create tables, columns (text, number, date, file, select, relation, calculation...) and forms on the screen
- **Views**: list, summary, calendar, kanban and Gantt chart; dashboards with charts
- **Workflow**: approval flows drawn in a visual designer
- **Permissions**: role groups, organizations, sharing per record
- **Import / export**: Excel and CSV, and templates to copy tables to another Exment
- **Notifications**: mail, in-app, Slack, Microsoft Teams
- **Security**: two-factor authentication, SSO (SAML, LDAP, OAuth)
- **Public forms**: let people outside send data without an account
- **REST API and MCP server**, plugins, backup and restore

### Try it
- **Demo**: [demo site](https://exment.net/en/demo-env/) (the login is on the page; the demo data and menus are in Japanese)
- **Install** (see the [installation guide](https://exment.net/docs/quickstart.html)):
  - Web installer: download the zip from the [download page](https://exment.net/en/download/), upload it to a PHP server and follow the screen ([easy installation](https://exment.net/docs/quickstart_easy.html))
  - Docker: [docker-exment](https://github.com/exceedone/docker-exment) ([guide](https://exment.net/docs/install_docker.html))
  - Composer: `composer require exceedone/exment` in a Laravel 13 project (see [QuickStart](#quickstart) below)
- **Requirements**: PHP 8.3 or later (8.4 recommended); MySQL 8.0+, MariaDB 10.11+ or SQL Server

### How it compares
Airtable is a hosted service priced per user; Exment is installed on your own server and has no per-user fees. NocoDB (Node.js) and Baserow (Python) are also self-hosted; Exment is a PHP/Laravel application, so it can also run on standard PHP web hosting. See also [Compare](https://exment.net/en/compare/).

### Links
| | |
|---|---|
| Learn | [Website](https://exment.net/en/) · [Features](https://exment.net/en/functions/) · [Use cases](https://exment.net/en/modelcases/) · [Flyer (PDF)](https://exment.net/assets/exment-flyer-en.pdf) |
| Docs | [Documentation](https://exment.net/docs/) · [Installation](https://exment.net/docs/quickstart.html) · [Release notes](https://exment.net/docs/release_note.html) · [Supported versions](https://exment.net/docs/support_policy.html) |
| Pricing | [Pricing, support and license](https://exment.net/en/plan/) |
| AI | [AI-OCR](https://exment.net/en/ai-ocr/) · [Exment AI Chatbot](https://exment.net/en/exment-ai-chatbot/) |
| News | [What's new](https://exment.net/en/whats-new/) · [Roadmap](https://exment.net/en/roadmap/) |
| Contact | [Contact us](https://exment.net/en/inquiry/) · [GitHub issues](https://github.com/exceedone/exment/issues) |

More than 40,000 downloads on [Packagist](https://packagist.org/packages/exceedone/exment) and 200+ releases since 2018.  
Developed by [Kajitori Co., Ltd.](https://exment.net/company/) (Exceed One group).


## Highlights (7.2 and 7.3)
- **No-code web database**: make tables, columns, forms and views (list, summary, calendar, kanban, Gantt chart) on the screen
- **Workflow**: approval flows drawn in a visual designer
- **Feature management**: new features start turned off; administrators choose what to use, so an update does not change your site
- **API keys and MCP server**: use Exment from other systems and from AI tools
- **File sharing**: folders and files with permissions, shared links and versions
- **Free official plugins, bundled**: Project Management, Groupware and Support Desk, installed only when an administrator turns them on

Details of each version: [What's new](https://exment.net/en/whats-new/) · [Release notes](https://exment.net/docs/release_note.html)


## Functions
- Dashboard
- Data registration from the screen
- Custom table/Custom column creation
- Business templates (Task Management, Customer Management, ...)
- Import/export templates (Custom tables/Columns can be used with other Exments)
- Import/export data
- Value calculation function in form (total amount, calculation of tax amount)
- Authorization management
- Organization management
- Menu configuration management
- Search (free word search, search words related to information)
- Mail Template
- Views (list, summary, calendar, kanban, Gantt chart) and cell styles
- Data grid tools (column visibility, freeze, grouping, inline edit, bulk actions)
- Workflow (approval flow with a visual designer)
- Public form (data entry without login)
- Notifications (mail, in-app, Slack, Microsoft Teams, LINE)
- Login security (2-factor authentication, SSO with SAML / LDAP / OAuth)
- Document output (PDF / Excel), backup and restore
- Plugins
- API

And more and more and more functions....

## Operating environment
### Server
- PHP 8.3.0 or upper (PHP 8.4 recommended)
- MySQL 8.0 or later, MariaDB 10.11 or later, or SQL Server 13.0 (2016) or later
- Laravel 13.X

### Support Browser
- Google Chrome
- Microsoft Edge

## Screenshots
Screenshots of the current version are in the [documentation](https://exment.net/docs/) (for example [views](https://exment.net/docs/view.html), [kanban](https://exment.net/docs/view_kanban.html), [dashboard](https://exment.net/docs/dashboard.html) and [workflow](https://exment.net/docs/workflow_setting.html)) and in [What's new](https://exment.net/en/whats-new/).


## QuickStart
> You need set up LAMP and install composer.

- Create Laravel project using composer. ("exment" is project name.)

~~~
composer create-project "laravel/laravel=13.*" exment
cd exment
~~~

- Require exceedone/exment using composer.

~~~
composer require exceedone/exment
php artisan vendor:publish --provider="Exceedone\Exment\ExmentServiceProvider"
~~~

- Edit .env file.

~~~
### Database setting
# Change database setting
# If your database is MySQL, as below
DB_CONNECTION=mysql
# If your database is MariaDB, as below.
DB_CONNECTION=mariadb

DB_HOST=127.0.0.1 #MySQL host name
DB_PORT=3306 #MySQL port no.
DB_DATABASE=homestead #MySQL database name for Exment.
DB_USERNAME=homestead #MySQL user name for Exment.
DB_PASSWORD=secret #MySQL password name for Exment.

### timezone and locale
APP_TIMEZONE=America/Santiago
APP_LOCALE=en
~~~

- (Recommend) Add error page. Laravel 13 has no `app/Exceptions/Handler.php`; exception handling is configured in `bootstrap/app.php`. Modify the `withExceptions` block.

~~~ php
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;

    ->withExceptions(function (Exceptions $exceptions) {
        // Add
        $exceptions->render(function (\Throwable $e, Request $request) {
            // Returning null falls back to Laravel's default rendering.
            return \Exment::error($request, $e, function ($request, $e) {
                return null;
            });
        });
    })
~~~


- Access exment page.  
URL is http://127.0.0.1:8000/admin

~~~
php artisan serve
~~~

# Security
If you find a security vulnerability, please do not open a public issue. Report it privately as described in [SECURITY.md](SECURITY.md).

# For developers
Pull requests are welcome. Implementing a feature is even better than requesting it.

- [CONTRIBUTING.md](CONTRIBUTING.md): how to send a pull request (which branch, tests, coding style)
- [docs/development.md](docs/development.md): set up a development environment
- [docs/releasing.md](docs/releasing.md): branches, versions and how a release is made
- [document/en/Test.md](document/en/Test.md): run the tests
- [Manual](https://exment.net/docs/) · [Release notes](https://exment.net/docs/release_note.html) · [Supported versions](https://exment.net/docs/support_policy.html)

To install Exment, use a released version (for example `composer require exceedone/exment`), not a `-dev` branch.

# Community
Exment does not have a community forum yet; please use GitHub issues. Write issues in English or Japanese.  
Everyone taking part follows the [Code of Conduct](CODE_OF_CONDUCT.md).


# Other repositories

- **[exment-admin-core](https://github.com/exceedone/exment-admin-core)**  
Based Exment's framework (namespace `ExmentAdminCore\Admin`). Forked from [open-admin](https://github.com/open-admin-org/open-admin) / [open-admin-core](https://github.com/dedermus/open-admin-core), which in turn derive from [z-song/laravel-admin](https://github.com/z-song/laravel-admin).

- **[Manual](https://github.com/exceedone/exment-manual)**  
For exment manual page.

- **[Update Batch](https://github.com/exment-git/batch-update)**  
Update batch.

- **[Auto Composer](https://github.com/exment-git/auto-composer)**  
Call auto composer.

- **[Docker](https://github.com/exceedone/docker-exment)**  
Exment dockers.

- **[Plugin Sample](https://github.com/exment-git/plugin-sample)**  
Exment plugin's samples.

- **[Spout](https://github.com/exment-git/spout)**  
Excel import and export library.  
Forked from [box/spout](https://github.com/box/spout). We forked because box/spout is archived.

