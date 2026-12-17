# Development
This page explains how to set up an environment for developing Exment itself (the `exceedone/exment` package).  
How to send a pull request: [CONTRIBUTING.md](../CONTRIBUTING.md). Branches and releases: [releasing.md](releasing.md).

## First
- We suggest using Visual Studio Code for developing.
- This page is beta version. If you cannot set up, please write issue.
- The following applications must be installed in advance.
    - Visual Studio Code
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
composer create-project "laravel/laravel=12.*" (project name)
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
composer config --no-plugins allow-plugins.kylekatarnls/update-helper true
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
        "php": "^8.2",
        "guzzlehttp/guzzle": "^7.10",
        "laravel/framework": "^12.0",
        "laravel/sanctum": "^4.2",
        "laravel/tinker": "^2.10",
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

- Download tsconfig.json from this site and put on root project.  
[tsconfig.json](https://exment.net/downloads/develop/tsconfig.json)

- Open tsconfig.json and edit lines 5 and 10 to your own owner name.  

```
  "compilerOptions": {
    ...
    "outDir": "./packages/hirossyi73/exment/public/vendor/exment/js",
    ...
  },
  "include": [
    "packages/hirossyi73/exment/src/Web/ts/*.ts"
  ]
```

- Install npm packages on root project.  

~~~
npm init
# Please input 'Enter' and finish install.
npm install -g typescript
npm install @types/node @types/jquery @types/jqueryui @types/jquery.pjax @types/bootstrap @types/icheck @types/select2 @types/jquery.validation
~~~

- Download *.d.ts files that not contains npm packages.  
And set *.d.ts files to node_modules/@types/(package name folder - Please create folder).  
[bignumber/index.d.ts](https://exment.net/downloads/develop/bignumber/index.d.ts)   
[exment/index.d.ts](https://exment.net/downloads/develop/exment/index.d.ts)

- Open packages.json's dependencies block and append downloaded files.

~~~
"dependencies": {
    "@types/bignumber": "^1.0.0",
    "@types/exment": "^1.0.0",
}
~~~

- Copy the "tasks.json" file directly under the project folder to the ".vscode" folder in the project root folder.  
    - If the "tasks.json" file does not exist, download it from [here](https://exment.net/downloads/develop/tasks.json).  
    - If the ".vscode" folder does not exist, create it yourself.  

- In index.d.ts, there is a conflict between bootstrap and jquery definition files, so fix them individually.
Open node_modules\@types\bootstrap\index.d.ts and modify it as follows: *Near the 27th line.

``` typescript
declare global {
    interface JQuery {
        alert: Alert.jQueryInterface;
        // Comment
        //button: Button.jQueryInterface;
        carousel: Carousel.jQueryInterface;
        collapse: Collapse.jQueryInterface;
        dropdown: Dropdown.jQueryInterface;
        tab: Tab.jQueryInterface;
        modal: Modal.jQueryInterface;
        offcanvas: Offcanvas.jQueryInterface;
        [Popover.NAME]: Popover.jQueryInterface;
        scrollspy: ScrollSpy.jQueryInterface;
        toast: Toast.jQueryInterface;
        // Comment
        //[Tooltip.NAME]: Tooltip.jQueryInterface;
    }
}
```

- If you update *.ts file in "exment" package and you want to compile, please execute this command "Ctrl + Shift + B" on VSCode.  
Update .js file in packages/hirossyi73/exment/public/vendor/exment/js.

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
| 7.3 | `develop/7.3.0` | `exceedone/exment-admin-core` `^2.1.1` (the released 2.1.x tags, on the branch `master`) |
| 7.2.x | `develop/7.2.<n>` (only while a 7.2.x release is being prepared) | `exceedone/exment-admin-core` 1.x (`^1.0.6`) |

Both need PHP 8.2 or later and Laravel 12. When you clone `exment-admin-core` next to Exment (see above), check out what matches: the newest `v2.x.y` tag (the branch `master`) for 7.3, `1.x` for 7.2.x. (The branch `2.x` of `exment-admin-core` is not what 7.3 is released with; the CI uses the newest `v2.x.y` tag.)
