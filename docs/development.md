# Development
This page explains how to set up an environment for developing Exment itself (the `exceedone/exment` package).  
How to send a pull request: [CONTRIBUTING.md](../CONTRIBUTING.md). Branches and releases: [releasing.md](releasing.md).

## First
- We suggest using Visual Studio Code for developing.
- This page is beta version. If you cannot set up, please write issue.
- The following applications must be installed in advance.
    - Visual Studio Code
    - PHP 8.3 or upper (PHP 8.4 recommended)
    - git
    - composer
    - node.js(npm)
- Please prepare the WEB server, database, etc. required to operate Exment locally according to your environment.[Reference site](https://exment.net/docs/#/server)  

## Fork repository
- Access [https://github.com/exceedone/exment] and click "fork" right-top button on page.

- Fork Exment to your repository. And copy URL of your Exment repository.  
(ex. https://github.com/hirossyi73/exment)

## Create Laravel Project
- Please execute this command on any path.

~~~
composer create-project "laravel/laravel=13.*" (project name)
cd (project name)
~~~

- Create "packages" directory.

~~~
mkdir packages
cd packages
~~~

- Create a directory with your GitHub username.  
(ex. hirossyi73)

~~~
mkdir hirossyi73
cd hirossyi73
~~~

- Execute the following command.
~~~
composer require psr/simple-cache=^2.0.0
~~~


- Clone your repository.
(ex. https://github.com/hirossyi73/exment.git)

~~~
git clone https://github.com/hirossyi73/exment.git
~~~
- (Optional)Clone your exment-admin-core repository.
(ex. https://github.com/hirossyi73/exment-admin-core.git)

~~~
git clone https://github.com/hirossyi73/exment-admin-core.git
~~~
- rewrite composer.json on project root directory.  
***When you edit composer.json, please remove comments. We cannot add comments on json file.**

~~~
    "require": {
        "php": "^8.3",
        "guzzlehttp/guzzle": "^7.10",
        "laravel/framework": "^13.0",
        "laravel/sanctum": "^4.3.1",
        "laravel/tinker": "^3.0",
        "psr/simple-cache": "2.0.0",
        // Add this line
        "exceedone/exment": "*@dev"
        // Optional
        ,"exceedone/exment-admin-core": "*@dev"
    },

    "autoload": {
        "psr-4": {
            "App\\": "app/",
            "Database\\Factories\\": "database/factories/",
            "Database\\Seeders\\": "database/seeders/",
            // Add this line.Please rewrite the "hirossyi73" part
            "Exceedone\\Exment\\": "packages/hirossyi73/exment/src/"
        }
    },

    // Add this block.Please rewrite the "hirossyi73" part
    "repositories": [
        {
            "type": "path",
            "url": "packages/hirossyi73/exment",
            "options": {
                "symlink": true
            }
        }
        // Optional
        ,
        {
            "type": "path",
            "url": "packages/hirossyi73/exment-admin-core",
            "options": {
                "symlink": true
            }
        }
    ]
~~~

- Execute this command on project root directory.

~~~
composer update
php artisan vendor:publish --provider="Exceedone\Exment\ExmentServiceProvider"
php artisan passport:keys
~~~

- Access exment website. And set up Exment.  
(ex. http://localhost/admin)


## Set up Typescript

The browser scripts of Exment (public/vendor/exment/js) are built from src/Web/ts. TypeScript and the type
packages (jQuery and the jQuery plugins the pages load) are in src/Web/ts/package.json, so nothing has to be
installed globally or downloaded.

~~~
cd packages/(owner name)/exment/src/Web/ts
npm ci
npm run build    # type check, then write public/vendor/exment/js
npm run check    # type check only
~~~

- A type error stops the build and no js is written (noEmitOnError). Commit the .ts and the built .js together:
CI (.github/workflows/ts-js.yml) checks the types and that the committed js is what the build writes.

- Plugin authors: src/Web/ts/types/exment.d.ts describes the browser API of Exment (Exment.CommonEvent,
Exment.ModalEvent, admin_url() and the other helpers). Copy it into a plugin, or add it to the plugin's
tsconfig.json / jsconfig.json, to type-check the calls.

- If you want to publish js file for web, please execute this command on project root directory.

~~~
php artisan exment:publish
~~~

## Set up Sass

- Install VsCode plugin "EasySass".
[EasySass](https://marketplace.visualstudio.com/items?itemName=spook.easysass)

- Open the VS Code settings page. Select Extensions → Easy Sass from the submenu.  
In the "Target Dir" field, enter "packages/hirossyi73/exment/public/vendor/exment/css".  
    - Please convert the "hirossyi73" part to your own owner name.  

- When you edit .scss file and save, update .css file to packages/hirossyi73/exment/public/vendor/exment/css.

- If you want to publish css file, please execute this command on project root directory.

~~~
php artisan exment:publish
~~~

## others

- By setting the symbolic link, the files of the Exment package exist in both the 'packages' folder and the 'vendor' folder.  
When modifying the program, please edit the 'packages' folder.

## Before you commit: php-cs-fixer
Before pushing to GitHub, execute php-cs-fixer and format the source code.  

### First time only
~~~
composer global require friendsofphp/php-cs-fixer

# Add the following path to your environment variables. ("%USERPROFILE%" is a variable that points to your user directory. ex:「C:\Users\XXXX」)
%USERPROFILE%\AppData\Roaming\Composer\vendor\bin 
~~~

### Format the source

```
#Remove unused use
php-cs-fixer fix ./packages/hirossyi73/exment --rules=no_unused_imports
#Fix all source
php-cs-fixer fix ./packages/hirossyi73/exment
```

The CI checks the same rules (`.php-cs-fixer.dist.php`) on every pull request.

## Tests
How to run the tests and the test data: [document/en/Test.md](../document/en/Test.md).  
The CI (GitHub Actions in `.github/workflows/`) runs the unit, feature and browser tests, PHPStan, php-cs-fixer, the language file check and the TypeScript check on every pull request.

## Which versions to develop against
| Line | Branch | Needs |
|---|---|---|
| 8.1 | `develop/8.1.0` | `exceedone/exment-admin-core` `^3.0` (the 3.x line) |
| 8.0 | `develop/8.0.0` | `exceedone/exment-admin-core` `^3.0` (the 3.x line) |
| 7.3 | `develop/7.3.0` | `exceedone/exment-admin-core` `^2.1.1` (the 2.x line) |
| 7.2.x | `develop/7.2.<n>` (only while a 7.2.x release is being prepared) | `exceedone/exment-admin-core` 1.x (`^1.0.6`) |

All need PHP 8.3 or later (8.4 recommended) and Laravel 13. When you clone `exment-admin-core` next to Exment (see above), check out the branch that matches: `3.x` for 8.0 and 8.1, `2.x` for 7.3, `1.x` for 7.2.x.

## Guzzle 7 and 8
Exment 8.0 and later (and the official plugins) must work with both `guzzlehttp/guzzle` 7.x and 8.x. Sites keep Guzzle 7 in these cases:
- sites made from an older boilerplate, because of `spatie/dropbox-api` and `microsoft/azure-storage-common`;
- sites with the SAML login: `onelogin/php-saml` 4.6 needs `phpseclib/phpseclib` 3, so `laravel/socialite` stays on 5.30.0 and Guzzle on 7.x.

So:
- do not write a constraint that takes only Guzzle 8: write `"guzzlehttp/guzzle": "^7.10|^8.0"`, or leave Guzzle out;
- use only what both versions have: request options, `Client`, `HandlerStack`, `Psr7`, `Promise\Create`, and the exception classes that are caught (`GuzzleException`, `RequestException`, `ConnectException`);
- in tests, do not build Guzzle exceptions whose constructor changed in 8 (`TransferException`, `RequestException`): use `ConnectException($message, $request, $previous)`, which is the same in both.
