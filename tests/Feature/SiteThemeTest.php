<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Site\Theme;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\Request;

/**
 * ISS03011 stage 1 (3): themes. The bundled "standard" changes nothing; a theme's views are put in
 * front of Exment's on the screens of the site only; a theme with a view it may not put in place
 * is left out.
 */
class SiteThemeTest extends FeatureTestBase
{
    /** @var array<string, mixed> */
    protected $featuresBefore = [];

    /** @var string|null a folder of test themes, removed afterwards */
    protected $dir = null;

    protected function setUp(): void
    {
        parent::setUp();
        // the settings as they are in the database, not as a test before left them in the cache
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->featuresBefore = Features::settings();
        // a test before that stopped half way may have left the feature on: off at the start
        unset($this->featuresBefore[Features::SITE_THEME]);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        Theme::reset();
        System::features($this->featuresBefore);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
        if (!is_null($this->dir)) {
            \File::deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

    public function testTheTypeOfThePlugin(): void
    {
        $this->assertSame('15', PluginType::THEME);
        $this->assertSame('theme', PluginType::getEnum('15')->lowerKey());
    }

    public function testStandardChangesNothing(): void
    {
        $this->useFeature(false);
        $before = $this->viewFilesOf('data/user');
        $footerBefore = $this->frameOf('data/user')['footer'];

        $this->useFeature(true);
        config(['exment.site_theme' => Theme::STANDARD]);
        $after = $this->viewFilesOf('data/user');

        $this->assertSame([], Theme::applied(), 'standard puts no view in place');
        // the same files of the frame are used (the header is not compared as HTML: each render
        // adds the buttons of the navbar again in one process)
        $this->assertSame($before, $after);
        $this->assertSame($footerBefore, $this->frameOf('data/user')['footer']);
    }

    public function testAThemeIsUsedOnTheSiteOnly(): void
    {
        $this->makeTheme('testchild', Theme::STANDARD, ['admin/partials/footer.blade.php' => '<footer>THEME FOOTER</footer>']);
        $this->useFeature(true);
        config(['exment.site_theme' => 'testchild']);

        $this->assertStringContainsString('THEME FOOTER', $this->frameOf('data/user')['footer']);
        $this->assertCount(1, Theme::applied());

        // the settings: Exment's own
        $this->assertStringNotContainsString('THEME FOOTER', $this->frameOf('system')['footer']);
        $this->assertSame([], Theme::applied());

        // the feature off: Exment's own
        $this->useFeature(false);
        $this->assertStringNotContainsString('THEME FOOTER', $this->frameOf('data/user')['footer']);
    }

    public function testAChildThemeComesBeforeItsParent(): void
    {
        $this->makeTheme('testparent', Theme::STANDARD, [
            'admin/partials/footer.blade.php' => '<footer>PARENT FOOTER</footer>',
            'admin/partials/header.blade.php' => '<header>PARENT HEADER</header>',
        ]);
        $this->makeTheme('testchild', 'testparent', ['admin/partials/footer.blade.php' => '<footer>CHILD FOOTER</footer>']);
        $this->useFeature(true);
        config(['exment.site_theme' => 'testchild']);

        $frame = $this->frameOf('data/user');
        $this->assertStringContainsString('CHILD FOOTER', $frame['footer']);
        $this->assertStringContainsString('PARENT HEADER', $frame['header'], 'what the child does not have comes from the parent');
        $this->assertCount(3, Theme::chain('testchild'), 'child, parent, standard');
    }

    public function testAThemeWithAViewItMayNotPutInPlaceIsLeftOut(): void
    {
        $this->makeTheme('testbad', Theme::STANDARD, [
            'admin/partials/footer.blade.php' => '<footer>BAD FOOTER</footer>',
            'admin/form/text.blade.php' => 'a field of a form',
        ]);
        $this->assertSame(['admin/form/text.blade.php'], Theme::disallowedViews(strval(Theme::folder('testbad'))));
        $this->useFeature(true);
        config(['exment.site_theme' => 'testbad']);

        $this->assertStringNotContainsString('BAD FOOTER', $this->frameOf('data/user')['footer']);
        $this->assertSame([], Theme::applied());
    }

    public function testAViewMadeFromAnOlderViewOfExmentIsTold(): void
    {
        $footer = 'admin/partials/footer.blade.php';
        $original = Theme::originalView($footer);
        $this->assertNotNull($original, 'the footer of Exment is found');
        $hashes = Theme::originalHashes();
        $this->assertSame(Theme::viewHash(strval($original)), $hashes[$footer]);

        // made from the footer of this Exment: nothing to tell
        $this->makeTheme('testcurrent', Theme::STANDARD, [$footer => '<footer>MINE</footer>']);
        $this->setBasedOn('testcurrent', [$footer => $hashes[$footer]]);
        $this->assertSame([], Theme::outdatedViews(strval(Theme::folder('testcurrent'))));

        // made from an older footer: told (and on the appearance page); still usable
        $this->makeTheme('testolder', Theme::STANDARD, [$footer => '<footer>MINE</footer>']);
        $this->setBasedOn('testolder', [$footer => hash('sha256', 'an older footer'), 'admin/partials/header.blade.php' => hash('sha256', 'not in the theme')]);
        $this->assertSame([$footer], Theme::outdatedViews(strval(Theme::folder('testolder'))), 'only the views the theme has');
        $themes = Theme::available();
        $this->assertSame([$footer], $themes['testolder']['outdated']);
        $this->assertSame([], $themes['testolder']['problems'], 'a warning, not a problem');
        $this->assertSame([], $themes['testcurrent']['outdated']);

        // a list: one of them is enough
        $this->setBasedOn('testolder', [$footer => [hash('sha256', 'an older footer'), $hashes[$footer]]]);
        $this->assertSame([], Theme::outdatedViews(strval(Theme::folder('testolder'))));
        $this->setBasedOn('testolder', [$footer => hash('sha256', 'an older footer')]);

        // no based_on: nothing to compare with
        $this->makeTheme('testnobase', Theme::STANDARD, [$footer => '<footer>MINE</footer>']);
        $this->assertSame([], Theme::outdatedViews(strval(Theme::folder('testnobase'))));

        // the same with the line ends of Windows
        $this->assertSame(hash('sha256', "a
b
"), Theme::viewHash($this->writeTemp("a
b
")));

        // a child theme downloaded has the hashes of this Exment
        $child = json_decode(Theme::childFiles(Theme::STANDARD)['theme.json'], true);
        $this->assertSame($hashes, $child['based_on']);

        $this->useFeature(true);
        $html = strval($this->get(admin_url('appearance'), ['X-Requested-With' => 'XMLHttpRequest'])->getContent());
        $this->assertStringContainsString('exm-theme-outdated', $html);
    }

    /**
     * @param array<string, string|array<int, string>> $basedOn
     */
    protected function setBasedOn(string $name, array $basedOn): void
    {
        $file = strval(Theme::folder($name)) . '/theme.json';
        $json = json_decode(strval(file_get_contents($file)), true);
        $json['based_on'] = $basedOn;
        file_put_contents($file, json_encode($json));
    }

    protected function writeTemp(string $content): string
    {
        $file = $this->dir . '/hash-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($file, $content);
        return $file;
    }

    public function testParentsThatLoopStop(): void
    {
        $this->makeTheme('testloop', 'testloop', []);
        $this->assertCount(1, Theme::chain('testloop'));
        $this->assertNull(Theme::folder('../etc'));
        $this->assertNull(Theme::folder('not-a-theme'));
    }

    public function testTheColorsOfATheme(): void
    {
        // standard: no variables, nothing is added
        $this->useFeature(true);
        config(['exment.site_theme' => Theme::STANDARD]);
        $this->onPath('data/user');
        $this->assertSame('', Theme::variablesCss());

        $this->makeTheme('testcolors', Theme::STANDARD, [], [
            '--exm-ui-accent' => '#0f766e',
            '--exm-ui-radius-md' => '4px',
            '--exm-ui-font' => '"Noto Sans JP", sans-serif',
            // not a variable of the design, or a value that leaves the declaration: left out
            '--other' => 'red',
            'color' => 'red',
            '--exm-ui-bg' => 'red; } body { display: none',
            '--exm-ui-text' => 'url(https://example.com/x)',
            '--exm-ui-line' => '</style><script>',
        ]);
        config(['exment.site_theme' => 'testcolors']);
        $this->onPath('data/user');
        $this->assertSame(['--exm-ui-accent' => '#0f766e', '--exm-ui-radius-md' => '4px', '--exm-ui-font' => '"Noto Sans JP", sans-serif'], Theme::variables());
        $css = Theme::variablesCss();
        // the dark mode keeps its own: chosen, or following a dark OS (the theme only while it is light)
        $this->assertStringStartsWith(':root, :root body:not(.exm-dark):not(.exm-dark-auto) {', $css);
        $this->assertStringContainsString("@media (prefers-color-scheme: light) {\n:root body.exm-dark-auto {", $css);
        $this->assertStringContainsString('--exm-ui-accent: #0f766e;', $css);
        $this->assertStringNotContainsString('display', $css);
        $this->assertStringNotContainsString('script', $css);

        // a child over its parent
        $this->makeTheme('testcolorschild', 'testcolors', [], ['--exm-ui-accent' => '#7c3aed']);
        config(['exment.site_theme' => 'testcolorschild']);
        $this->assertSame('#7c3aed', Theme::variables()['--exm-ui-accent']);
        $this->assertSame('4px', Theme::variables()['--exm-ui-radius-md']);

        // the settings, or the feature off: nothing
        $this->onPath('system');
        $this->assertSame('', Theme::variablesCss());
        $this->onPath('data/user');
        $this->useFeature(false);
        $this->assertSame('', Theme::variablesCss());
    }

    protected function onPath(string $path): void
    {
        $this->app->instance('request', Request::create(admin_url($path)));
        System::clearRequestSession();
    }

    /**
     * The header and the footer of the frame on a request of the path (the theme applied as the
     * middleware does). Tokens that change on each request are removed.
     *
     * @return array{header: string, footer: string}
     */
    protected function frameOf(string $path): array
    {
        $this->app->instance('request', Request::create(admin_url($path)));
        System::clearRequestSession();
        Theme::apply();
        $clean = function (string $html) {
            return preg_replace(['/name="_token" value="[^"]*"/', '/content="[A-Za-z0-9]{40}"/', '/\?v=\d+/'], ['', '', ''], $html) ?? $html;
        };
        return [
            'header' => $clean(view('admin::partials.header')->render()),
            'footer' => $clean(view('admin::partials.footer')->render()),
        ];
    }

    /**
     * The file of each view a theme may put in place, on a request of the path.
     *
     * @return array<string, string>
     */
    protected function viewFilesOf(string $path): array
    {
        $this->app->instance('request', Request::create(admin_url($path)));
        System::clearRequestSession();
        Theme::apply();
        $files = [];
        foreach (Theme::ALLOWED_VIEWS as $relative) {
            $name = preg_replace('/\.blade\.php\z/', '', $relative);
            $parts = explode('/', strval($name), 2);
            $view = $parts[0] . '::' . str_replace('/', '.', $parts[1]);
            $files[$view] = view()->exists($view) ? view()->getFinder()->find($view) : '';
        }
        return $files;
    }

    public function testTheFilesOfTheThemeAreServedToAnyone(): void
    {
        $this->makeTheme('testassets', Theme::STANDARD, []);
        $folder = config('exment.site_theme_paths')['testassets'];
        mkdir($folder . '/assets/img', 0700, true);
        file_put_contents($folder . '/assets/site.css', 'body { --t: 1; }');
        file_put_contents($folder . '/assets/img/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        file_put_contents($folder . '/assets/run.js', 'alert(1)');
        file_put_contents($folder . '/theme.json', json_encode(['name' => 'testassets', 'areas' => ['site'], 'parent' => Theme::STANDARD, 'css' => ['site.css']]));
        $this->useFeature(true);
        config(['exment.site_theme' => 'testassets']);

        // without a sign-in (the login page uses them)
        \Auth::guard('admin')->logout();
        $this->get(admin_url('theme-assets/testassets/site.css'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $svg = $this->get(admin_url('theme-assets/testassets/img/logo.svg'))->assertOk();
        $this->assertStringContainsString('sandbox', strval($svg->headers->get('Content-Security-Policy')));
        // not a type of a theme, not a path, not a theme that is not active
        $this->get(admin_url('theme-assets/testassets/run.js'))->assertNotFound();
        $this->get(admin_url('theme-assets/testassets/..%2Ftheme.json'))->assertNotFound();
        $this->get(admin_url('theme-assets/standard/site.css'))->assertNotFound();
        $this->assertNull(Theme::assetFile('testassets', '../theme.json'));

        // the stylesheet is put on the login page, after the variables
        $this->assertCount(1, $this->cssOnLogin());
    }

    /**
     * The stylesheets of the theme on the login page.
     *
     * @return array<int, string>
     */
    protected function cssOnLogin(): array
    {
        $html = strval($this->get(admin_url('auth/login'))->getContent());
        preg_match_all('#href="([^"]*theme-assets/[^"]*)"#', $html, $m);
        return $m[1];
    }

    /**
     * @param array<string, string> $views path under views/ => content
     * @param array<string, string> $variables the CSS variables of theme.json
     */
    protected function makeTheme(string $name, ?string $parent, array $views, array $variables = []): void
    {
        if (is_null($this->dir)) {
            $this->dir = sys_get_temp_dir() . '/exment-themes-' . bin2hex(random_bytes(4));
            mkdir($this->dir, 0700);
        }
        $folder = $this->dir . '/' . $name;
        mkdir($folder, 0700, true);
        file_put_contents($folder . '/theme.json', json_encode(['name' => $name, 'areas' => ['site'], 'parent' => $parent, 'variables' => $variables]));
        foreach ($views as $path => $content) {
            @mkdir(dirname($folder . '/views/' . $path), 0700, true);
            file_put_contents($folder . '/views/' . $path, $content);
        }
        $paths = config('exment.site_theme_paths', []);
        $paths[$name] = $folder;
        config(['exment.site_theme_paths' => $paths]);
    }

    protected function useFeature(bool $enabled): void
    {
        $settings = Features::settings();
        $settings[Features::SITE_THEME] = ['enabled' => $enabled, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
    }

    public function testTheNameAndTheDescriptionInTheLanguageOfTheScreen(): void
    {
        $definition = ['label' => 'Corporate', 'label_ja' => '企業', 'label_zh_CN' => '企业', 'description' => 'A company site.'];
        $locale = app()->getLocale();
        try {
            app()->setLocale('ja');
            $this->assertSame('企業', Theme::localized($definition, 'label', 'x'));
            // no description in Japanese: the one without a language
            $this->assertSame('A company site.', Theme::localized($definition, 'description', ''));
            app()->setLocale('zh_CN');
            $this->assertSame('企业', Theme::localized($definition, 'label', 'x'));
            app()->setLocale('vi');
            $this->assertSame('Corporate', Theme::localized($definition, 'label', 'x'));
            $this->assertSame('x', Theme::localized([], 'label', 'x'));

            // the bundled theme "standard" in Vietnamese
            $standard = Theme::available()['standard'];
            $this->assertSame('Chuẩn', $standard['label']);
            $this->assertStringNotContainsString('It overrides no view', $standard['description']);
        } finally {
            app()->setLocale($locale);
        }
    }
}
