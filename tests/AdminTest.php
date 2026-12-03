<?php

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use W4OS\Grav\Site;

describe('admin', function () {
    test('takes the accent color of the site as the primary color of Tabler, nothing when there is none', function () {
        expect(Site::brandColor('#8428DF'))->toBe(['color' => '#8428df', 'rgb' => '132,40,223', 'lt-rgb' => '243,234,252'])
            ->and(Site::brandColor('#abc'))->toBe(['color' => '#aabbcc', 'rgb' => '170,187,204', 'lt-rgb' => '247,248,250'])
            ->and(Site::brandColor('blue'))->toBeNull()
            ->and(Site::brandColor(null))->toBeNull();
    });

    test('has an icon of Tabler for each page the engine says and for its own settings of the site; its sections shown as Grav shows them', function () {
        expect(array_keys(Site::ADMIN_ICONS))->toBe([...array_values(Site::ADMIN_PLACES), 'settings'])
            ->and(Site::ADMIN_ICONS)->each->toStartWith('ti ti-')
            // Services a heading (services with nothing in common), the site an entry of its own; their labels are the engine's
            ->and(Site::ADMIN_GROUPS)->toBe(['services' => ['heading' => true]]);
    });

    test('is a layout of its own (Tabler), the site\'s identity in its sidebar, the sections the visitor opens', function () {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
        $twig->addFilter(notice_filter());
        $assets = new class {
            public array $css = [];
            public function addCss(string $url): void { $this->css[] = $url; }
            public function addJs(string $url): void {}
            public function css(): string { return implode("\n", array_map(fn ($u) => "<link href=\"$u\">", $this->css)); }
            public function js(string $group = ''): string { return ''; }
        };
        $twig->addFunction(new TwigFunction('w4os_brand', fn () => ['title' => 'Friendly Fowl', 'logo' => '/logo.png', 'color' => '#8428df', 'rgb' => '132,40,223', 'lt-rgb' => '243,234,252', 'home' => '/']));
        $twig->addFunction(new TwigFunction('w4os_admin_menu', fn () => [
            ['label' => 'Dashboard', 'url' => '/account/dashboard', 'icon' => 'ti ti-dashboard', 'active' => false],
            ['label' => 'Regions', 'url' => '/account/regions', 'icon' => 'ti ti-map', 'active' => true],
        ]));
        $twig->addFunction(new TwigFunction('url', fn (?string $stream) => '/'.str_replace('plugin://', 'user/plugins/', (string) $stream)));
        $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => null));
        $twig->addFilter(new TwigFilter('t', fn ($key) => $key));
        $html = $twig->render('w4os-admin.html.twig', ['page' => new class {
            public array $header = [];
            public function __construct() { $this->header = ['w4os' => 'admin-messages']; }
            public function title(): string { return 'Regions'; }
        }, 'assets' => $assets, 'grav' => ['user' => ['w4os' => ['name' => 'Eli Mail']]]]);

        expect($html)->toContain('<aside class="navbar navbar-vertical navbar-expand-lg"', 'Friendly Fowl', 'src="&#x2F;logo.png"')
            // The logo alone in the brand, the title of the site as its text
            ->and($html)->toContain('src="&#x2F;logo.png" alt="Friendly&#x20;Fowl"')
            ->and($html)->not->toContain('w4os-admin-title')
            ->and($html)->toContain('--tblr-primary: #8428df', '--tblr-primary-rgb: 132,40,223')
            ->and($html)->toMatch('~<li class="nav-item active">\s*<a class="nav-link" href="&#x2F;account&#x2F;regions"~')
            ->and($html)->toContain('<i class="ti&#x20;ti-dashboard"', 'navbar-toggler', '<!-- w4os:admin-messages -->')
            ->and($html)->toContain('href="&#x2F;user&#x2F;plugins&#x2F;w4os&#x2F;vendor&#x2F;npm-asset&#x2F;tabler-core&#x2F;dist&#x2F;css&#x2F;tabler.min.css"', 'tabler-icons.min.css', 'tabler.min.js')
            ->and($html)->toContain('Eli Mail')
            // The icon of w4os, whatever the theme
            ->and($html)->toContain('<link rel="icon" type="image/png" sizes="32x32" href="&#x2F;user&#x2F;plugins&#x2F;w4os&#x2F;vendor&#x2F;way4os&#x2F;w4os-engine&#x2F;share&#x2F;images&#x2F;logos&#x2F;cropped-w4os-logo-v1-square-32x32.png"', 'rel="apple-touch-icon"')
            // The visitor's block at the bottom of the sidebar, the page as wide as the content area
            ->and($html)->toContain('<div class="navbar-footer">', '<div class="container-fluid">')
            ->and($html)->not->toContain('partials/base');
    });
});

describe('the dashboard of the admin', function () {
    test('has the cards the engine says, the same for every site: the grid info and status, the regions and the simulators online of all, the counts of the avatars in one card, the recent ones', function () {
        $pages = (new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->adminOf()['pages'];
        $dashboard = Site::dashboardPart($pages);
        $header = Symfony\Component\Yaml\Yaml::parse(explode('---', (string) file_get_contents(dirname(__DIR__).'/pages/dashboard.md'))[1]);

        expect(array_column($dashboard['cards'], 'kind'))->toBe(['block', 'block', 'count', 'count', 'counts', 'rows'])
            ->and(array_column($dashboard['cards'], 'title'))->toBe(['dashboard_grid_info', 'dashboard_grid_status', 'regions_title', 'simulators_title', 'manage_title', 'recent_avatars'])
            ->and($dashboard['notices'])->toBe([['kind' => 'health', 'link' => 'admin_health_link']])
            // The page of the plugin has none of its own
            ->and($header)->not->toHaveKey('w4os_cards')->not->toHaveKey('w4os_blocks')
            // A list of the engine is on a page of the plugin, an item of it on another
            ->and(array_map(Site::listPage(...), ['avatars', 'regions', 'simulators', 'nothing']))->toBe(['manage', 'regions', 'simulators', null])
            ->and(array_map(Site::itemPage(...), ['manage', 'regions', 'simulators', 'flux']))->toBe(['edit', 'region', 'simulator', null])
            // An engine that says no card: none
            ->and(Site::dashboardPart([['name' => 'dashboard', 'label' => 'x', 'parts' => [['kind' => 'dashboard']]]]))->toBe(['kind' => 'dashboard', 'notices' => [], 'cards' => []])
            ->and(Site::dashboardPart([]))->toBe(['kind' => 'dashboard', 'notices' => [], 'cards' => []]);
    });
});

describe('the admin the engine says', function () {
    test('titles each page as the engine names it, the page or section it is under above it (w4os-wp: the page, then its tab)', function () {
        $titles = admin_titles();

        expect(array_keys($titles))->toBe([...array_values(Site::ADMIN_PLACES), 'settings'])
            ->and($titles['dashboard'])->toBe(['title' => 'w4os.dashboard_title'])
            ->and($titles['manage'])->toBe(['title' => 'w4os.manage_title'])
            ->and($titles['settings_map'])->toBe(['title' => 'w4os.settings_menu_map', 'pretitle' => 'w4os.regions_title'])
            ->and($titles['settings_economy'])->toBe(['title' => 'w4os.settings_menu_economy', 'pretitle' => 'w4os.group_services'])
            // The settings of the site that are the plugin's alone: under the site
            ->and($titles['settings'])->toBe(['title' => 'w4os.admin_site_settings', 'pretitle' => 'w4os.admin_site'])
            ->and($titles['settings_site'])->toBe(['title' => 'w4os.admin_site'])
            ->and(Site::adminTitles([]))->toBe(['settings' => ['title' => 'w4os.admin_site_settings']]);
    });

    test('shows the title of a page under the one it is in', function () {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));

        expect($twig->render('w4os/admin-header.html.twig', ['page' => ['title' => 'Economy', 'header' => (object) ['w4os_pretitle' => 'Services']]]))
            ->toContain('<div class="page-pretitle">Services</div>')->toContain('<h2 class="page-title">Economy</h2>')
            ->and($twig->render('w4os/admin-header.html.twig', ['page' => ['title' => 'Dashboard', 'header' => (object) []]]))->not->toContain('page-pretitle');
    });

    test('is the menu of the plugin: its pages in the order of the contract, each on the page that shows it, the children of a page under it', function () {
        $pages = (new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->adminOf()['pages'];
        [$items, $sections] = Site::adminItems($pages);
        $parents = array_column(array_filter($items, fn (array $item) => isset($item['parent'])), 'parent', 'type');

        expect(array_column($items, 'type'))->toBe(['dashboard', 'settings_grid', 'settings_connection', 'settings_login_service', 'simulators', 'regions', 'settings_map', 'manage', 'models', 'flux', 'settings_avatars',
            'settings_helpers', 'settings_search', 'settings_guide', 'settings_webmap', 'settings_splash', 'settings_economy', 'settings_offline', 'settings_assets', 'settings_site', 'settings_links', 'shortcodes', 'health'])
            ->and($parents)->toBe(['settings_connection' => 'settings_grid', 'settings_login_service' => 'settings_grid', 'settings_map' => 'regions', 'models' => 'manage', 'flux' => 'manage', 'settings_avatars' => 'manage',
                'settings_helpers' => 'services', 'settings_search' => 'services', 'settings_guide' => 'services', 'settings_webmap' => 'services', 'settings_splash' => 'services', 'settings_economy' => 'services', 'settings_offline' => 'services', 'settings_assets' => 'services',
                'settings_links' => 'settings_site', 'shortcodes' => 'settings_site'])
            // An entry is named as its page; how the first one under a parent is named is the menu's own (menuTree())
            ->and(array_column($items, null, 'type')['manage'])->toBe(['type' => 'manage', 'label' => 'manage_title', 'icon' => 'users'])
            // The settings of the avatars are Settings, under Avatars; how the teleport links are written, under the site
            ->and(array_column($items, null, 'type')['settings_avatars'])->toBe(['type' => 'settings_avatars', 'label' => 'admin_settings', 'parent' => 'manage', 'icon' => 'user-cog'])
            ->and(array_column($items, null, 'type')['settings_links'])->toBe(['type' => 'settings_links', 'label' => 'group_links', 'parent' => 'settings_site', 'icon' => 'link'])
            ->and(array_column($items, null, 'type')['settings_grid'])->toBe(['type' => 'settings_grid', 'label' => 'settings_menu_grid', 'own' => 'group_grid_info', 'icon' => 'world-cog'])
            // The page of the site among its children: Settings
            ->and(array_column($items, null, 'type')['settings_site'])->toBe(['type' => 'settings_site', 'label' => 'admin_site', 'own' => 'admin_settings', 'icon' => 'world-www'])
            ->and(array_column($items, null, 'type')['settings_helpers'])->toBe(['type' => 'settings_helpers', 'label' => 'site_helpers', 'parent' => 'services', 'icon' => 'apps'])
            // A page that shows nothing itself is a section of the menu, under the label the engine has for it
            ->and($sections)->toBe(['services' => ['label' => 'group_services']])
            ->and(array_keys($sections))->toBe(array_keys(Site::ADMIN_GROUPS));
    });

    test('is the menu of whoever looks: no settings for whom may not see them, a section without a page gone, a page left with its children alone a section', function () {
        $pages = (new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->adminOf()['pages'];
        $seen = W4OS\Views\AdminMenu::of($pages, fn (array $part) => in_array($part['kind'], ['dashboard', 'list', 'health'], true));
        [$items, $sections] = Site::adminItems($seen);
        // The settings alone: the map with no list of the regions over it
        [$settings, $over] = Site::adminItems(W4OS\Views\AdminMenu::of($pages, fn (array $part) => $part['kind'] === 'settings'));

        expect(array_column($items, 'type'))->toBe(['dashboard', 'simulators', 'regions', 'manage', 'flux', 'health'])
            ->and($sections)->toBe([])
            ->and(array_column($settings, 'parent', 'type')['settings_map'])->toBe('regions')
            ->and($over['regions'])->toBe(['label' => 'regions_title'])
            ->and(array_keys($over))->toBe(['regions', 'avatars', 'services', 'site']);
    });

    test('puts the pages of the plugin alone around the ones the engine says for the site, before the health when it says none', function () {
        $items = [['type' => 'manage'], ['type' => 'settings_search', 'parent' => 'services'], ['type' => 'shortcodes', 'parent' => 'site'], ['type' => 'health']];
        $settings = [['type' => 'settings', 'parent' => 'site']];
        $grav = [['type' => 'grav_pages', 'parent' => 'site']];

        expect(array_column(Site::aroundSection($items, 'site', $settings, $grav), 'type'))->toBe(['manage', 'settings_search', 'settings', 'shortcodes', 'grav_pages', 'health'])
            ->and(array_column(Site::aroundSection([$items[0], $items[3]], 'site', $settings, $grav), 'type'))->toBe(['manage', 'settings', 'grav_pages', 'health'])
            ->and(array_column(Site::aroundSection([$items[0]], 'site', $settings, []), 'type'))->toBe(['manage', 'settings'])
            ->and(Site::aroundSection($items, 'site', [], []))->toBe($items);
    });

    test('says the title of a group of the health report in the language of the page, its values put in', function () {
        $texts = ['w4os.health_group_grid_info' => 'Infos de la grille', 'w4os.health_group_settings' => 'Réglages {section}, {file}', 'w4os.health_group_other' => '{name}'];
        $translate = fn (string $key) => $texts[$key] ?? $key;

        expect(Site::healthTitle(['file' => 'get_grid_info', 'title' => '', 'label' => 'health_group_grid_info', 'params' => []], $translate))->toBe('Infos de la grille')
            ->and(Site::healthTitle(['file' => 'Robust.HG.ini', 'title' => '[LoginService]', 'label' => 'health_group_settings', 'params' => ['file' => 'Robust.HG.ini', 'section' => 'LoginService']], $translate))
            ->toBe('Réglages LoginService, Robust.HG.ini')
            // An engine of before, without titles: what the group had
            ->and(Site::healthTitle(['file' => 'pages', 'title' => ''], $translate))->toBe('pages')
            ->and(Site::healthTitle(['file' => 'Robust.ini', 'title' => '[Const]'], $translate))->toBe('Robust.ini [Const]');
    });
});

describe('a page of the admin that shows several parts', function () {
    $contract = fn () => new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document());

    test('shows the headings of a tab as plain titles, never smaller tabs; none for the one named as the tab', function () use ($contract) {
        $read = [
            ['part' => ['kind' => 'site', 'section' => 'connection'], 'form' => W4OS\Views\Contract::partForm($contract()->siteFormOf(), ['kind' => 'site', 'section' => 'connection']), 'values' => []],
            ['part' => ['kind' => 'settings', 'group' => 'grid', 'sections' => ['robust']], 'form' => W4OS\Views\Contract::sections($contract()->settingsOf('grid'), ['robust']), 'values' => []],
        ];
        $merged = Site::mergedForm($read);
        $view = W4OS\Views\FormView::of($merged['form'], $merged['values'], null, true, 250);
        $fields = W4OS\Grav\Items::fields($view, true, fn ($key) => $key, headings: ['admin_connection']);
        $sections = array_values(array_filter($fields, fn ($field) => ($field['type'] ?? '') === 'fieldset' && str_contains((string) ($field['classes'] ?? ''), 'w4os-section')));

        expect($contract()->adminOf()['headings'])->toBe('titles')
            // The connection: its fields first, then Robust under its heading, its anchor the one of its place
            ->and(array_column($sections, 'id'))->toBe(['p0-connection', 'p1-robust'])
            ->and(array_map(fn ($section) => $section['legend'] ?? null, $sections))->toBe([null, 'w4os.group_robust'])
            ->and(json_encode($fields))->not->toContain('"type":"tabs"')
            // An item's form keeps its tabs (the profile)
            ->and(W4OS\Grav\Items::fields($view, true, fn ($key) => $key))->toHaveKey('groups');
    });

    test('shows the parts of its place, as the engine says them: forms of settings and of the site, none for a list', function () use ($contract) {
        $pages = $contract()->adminOf()['pages'];

        // The grid: its grid info; under it, the connection of the site and its Robust
        expect(Site::partsAt($pages, 'settings_grid'))->toBe([['kind' => 'settings', 'group' => 'gridinfo']])
            ->and(Site::partsAt($pages, 'settings_connection'))->toBe([['kind' => 'site', 'section' => 'connection'], ['kind' => 'settings', 'group' => 'grid', 'sections' => ['robust', 'services']]])
            // The addresses the login gives, a page of their own under the grid
            ->and(Site::partsAt($pages, 'settings_login_service'))->toBe([['kind' => 'settings', 'group' => 'grid', 'sections' => ['login']]])
            // The site's settings, the bridge's part none here (the plugin has no settings of its own beside them)
            ->and(Site::partsAt($pages, 'settings_site'))->toBe([['kind' => 'site', 'section' => 'avatars', 'label' => 'admin_settings']])
            ->and(Site::partsAt($pages, 'settings_links'))->toBe([['kind' => 'settings', 'group' => 'grid', 'sections' => ['links']]])
            // The helpers' address alone with their services; the services of the grid with its Robust
            ->and(Site::partsAt($pages, 'settings_helpers'))->toBe([['kind' => 'site', 'section' => 'helpers']])
            ->and(Site::partsAt($pages, 'settings_avatars'))->toBe([['kind' => 'settings', 'group' => 'avatars']])
            ->and(Site::partsAt($pages, 'settings_search'))->toBe([['kind' => 'settings', 'group' => 'search']])
            ->and(Site::partsAt($pages, 'manage'))->toBe([])
            ->and(Site::partsAt($pages, 'nothing'))->toBe([])
            // Every page of forms the engine says has its page in the plugin
            ->and(array_keys(Site::ADMIN_PLACES))->toContain('grid', 'grid/connection', 'grid/login-service', 'services/helpers', 'avatars/settings', 'site')
            ->and(array_map(fn (string $type) => is_file(dirname(__DIR__)."/pages/$type.md"), ['settings_grid', 'settings_site', 'settings_connection', 'settings_login_service', 'settings_gridinfo']))->toBe([true, true, true, true, false]);
    });

    test('is one form: the fields of the site named apart from the ones of the grid, each section kept, a condition following its field', function () use ($contract) {
        $merged = Site::mergedForm([
            ['part' => ['kind' => 'site', 'section' => 'connection'], 'form' => W4OS\Views\Contract::sections($contract()->siteFormOf(), ['connection']), 'values' => ['engine' => 'remote', 'apiUrl' => 'https://yourgrid.org/api']],
            ['part' => ['kind' => 'settings', 'group' => 'grid', 'sections' => ['robust']], 'form' => W4OS\Views\Contract::sections($contract()->settingsOf('grid'), ['robust']), 'values' => ['gridServerUri' => 'http://yourgrid.org:8003', 'gridName' => 'Not shown here']],
        ]);
        $fields = array_column($merged['form']['fields'], null, 'name');

        expect(array_keys($fields))->toBe(['site_engine', 'site_loginUri', 'site_database', 'site_apiUrl', 'site_apiKey', 'site_grid', 'gridServerUri', 'database', 'consoleUser', 'consolePass', 'consolePort'])
            ->and($fields['site_apiUrl']['condition'])->toBe(['site_engine' => ['remote']])
            ->and(array_column($merged['form']['groups'], 'label'))->toBe(['admin_connection', 'group_robust'])
            ->and(array_unique(array_column($merged['form']['groups'], 'name')))->toHaveCount(2)
            ->and([$fields['site_engine']['group'], $fields['database']['group']])->toBe(array_column($merged['form']['groups'], 'name'))
            // The values of each part, under the names of the form; what its sections do not show is not in it
            ->and($merged['values'])->toBe(['site_engine' => 'remote', 'site_apiUrl' => 'https://yourgrid.org/api', 'gridServerUri' => 'http://yourgrid.org:8003'])
            ->and($merged['origins']['site_apiKey'])->toBe(['kind' => 'site', 'name' => 'apiKey'])
            ->and($merged['origins']['database'])->toBe(['kind' => 'settings', 'group' => 'grid', 'name' => 'database']);
    });

    test('names each section of the pages of the grid for what it holds: its connection, its Robust; the grid info alone, no section', function () use ($contract) {
        $labels = [];
        foreach (['settings_grid', 'settings_connection'] as $type) {
            $read = [];
            foreach (Site::partsAt($contract()->adminOf()['pages'], $type) as $part) {
                $read[] = ['part' => $part, 'form' => W4OS\Views\Contract::partForm($part['kind'] === 'site' ? $contract()->siteFormOf() : $contract()->settingsOf($part['group']), $part), 'values' => []];
            }
            $labels[$type] = array_map(fn (string $key) => W4OS\Engine\I18n\Catalog::MESSAGES[$key], array_column(Site::mergedForm($read)['form']['groups'], 'label'));
        }
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');

        expect($labels)->toBe(['settings_grid' => [], 'settings_connection' => ['Connection', 'Robust', 'Grid services']])
            // The page reads the form of each part as the part says it (its sections, its name there)
            ->and(substr_count($plugin, '\\W4OS\\Views\\Contract::partForm($described, $part)'))->toBe(2);
    });

    test('is drawn as any form of the plugin, for each tab the engine says: its fields, the conditions of the connection, what was typed read back', function () use ($contract) {
        $pages = $contract()->adminOf()['pages'];
        $translate = fn (string $key) => $key;
        foreach (['settings_grid', 'settings_connection', 'settings_helpers', 'settings_avatars', 'settings_site', 'settings_links'] as $type) {
            $read = [];
            foreach (Site::partsAt($pages, $type) as $part) {
                $read[] = $part['kind'] === 'site'
                    ? ['part' => $part, 'form' => W4OS\Views\Contract::sections($contract()->siteFormOf(), [$part['section']]), 'values' => Site::siteValues(['engine' => 'remote', 'api_url' => 'https://yourgrid.org/api', 'admin_level' => 100])]
                    : ['part' => $part, 'form' => W4OS\Views\Contract::sections($contract()->settingsOf($part['group']), $part['sections'] ?? []), 'values' => []];
            }
            $merged = Site::mergedForm($read);
            $view = W4OS\Views\FormView::of($merged['form'], $merged['values'], null, true, 250);
            $fields = W4OS\Grav\Items::fields($view, true, $translate);
            $drawn[$type] = [$view, json_encode($fields), W4OS\Grav\Items::conditions($view)];

            expect($view->changeable)->toBeTrue($type)->and($fields)->not->toBe([], $type);
        }
        [$view, $fields, $conditions] = $drawn['settings_connection'];
        $info = Site::splitChanges($drawn['settings_grid'][0]->changes(['gridName' => 'Your Grid']), Site::mergedForm([
            ['part' => ['kind' => 'settings', 'group' => 'gridinfo'], 'form' => $contract()->settingsOf('gridinfo'), 'values' => []],
        ])['origins']);
        $changes = Site::splitChanges($view->changes(['site_engine' => 'bundled', 'site_apiUrl' => 'https://yourgrid.org/api', 'consolePort' => '8004']), $merged = Site::mergedForm([
            ['part' => ['kind' => 'site', 'section' => 'connection'], 'form' => W4OS\Views\Contract::sections($contract()->siteFormOf(), ['connection']), 'values' => []],
            ['part' => ['kind' => 'settings', 'group' => 'grid', 'sections' => ['robust']], 'form' => W4OS\Views\Contract::sections($contract()->settingsOf('grid'), ['robust']), 'values' => []],
        ])['origins']);

        expect($fields)->toContain('site_engine', 'site_apiKey', 'site_database', 'gridServerUri', 'consolePass')
            // The page Grid has the grid info alone: its Robust is with the connection, its links with the site
            ->and($drawn['settings_grid'][1])->toContain('gridName', 'webProfileUrl')->not->toContain('gridServerUri', 'site_engine', 'linkFormatBrowser')
            ->and($drawn['settings_links'][1])->toContain('linkFormatBrowser', 'linkFormatViewer')->not->toContain('gridName')
            // The avatars' own settings alone with the avatars; the site's in the site
            ->and($drawn['settings_avatars'][1])->toContain('"registration"', '"allowMultipleAvatars"', '"reservedNames"', 'w4os-value')->not->toContain('webProfileUrl', 'site_adminLevel')
            ->and($drawn['settings_site'][1])->toContain('site_adminLevel', 'site_sendMail', 'site_loginPage', 'site_termsPage')
            // The grid info: every address it announces, chosen there
            ->and($drawn['settings_grid'][1])->toContain('helpPage.way', 'aboutPage.way', 'welcomePage.way', 'registerPage.way', 'webSearchUrl.way')
            ->and(json_encode($conditions))->toContain('site_engine')
            ->and($info['settings']['gridinfo']['gridName'] ?? null)->toBe('Your Grid')
            ->and($changes['site']['engine'] ?? null)->toBe('bundled')
            ->and($changes['settings']['grid']['consolePort'] ?? null)->not->toBeNull();
    });

    test('gives back what was changed to where it came from: each group of settings of the engine, the settings of the site', function () {
        $origins = ['site_engine' => ['kind' => 'site', 'name' => 'engine'], 'site_apiKey' => ['kind' => 'site', 'name' => 'apiKey'],
            'consolePort' => ['kind' => 'settings', 'group' => 'grid', 'name' => 'consolePort'], 'registration' => ['kind' => 'settings', 'group' => 'avatars', 'name' => 'registration']];

        expect(Site::splitChanges(['site_engine' => 'bundled', 'consolePort' => 8004, 'registration' => 'open', 'unknown' => 1], $origins))
            ->toBe(['settings' => ['grid' => ['consolePort' => 8004], 'avatars' => ['registration' => 'open']], 'site' => ['engine' => 'bundled']])
            ->and(Site::splitChanges([], $origins))->toBe(['settings' => [], 'site' => []]);
    });

    test('reads and stores the settings of the site under the names of the plugin, a secret never read back', function () {
        $config = ['engine' => 'remote', 'api_url' => 'https://yourgrid.org/api', 'grid' => 'demo', 'url' => 'https://yourgrid.org/helpers', 'admin_level' => 150, 'send_mail' => false,
            'bundled' => ['login' => 'yourgrid.org:8002', 'database' => ['host' => 'db', 'port' => 3307, 'name' => 'robust', 'user' => 'reader']]];

        expect(Site::siteValues($config))->toBe(['engine' => 'remote', 'loginUri' => 'yourgrid.org:8002', 'database' => ['host' => 'db', 'port' => 3307, 'database' => 'robust', 'user' => 'reader'],
            'apiUrl' => 'https://yourgrid.org/api', 'grid' => 'demo', 'helpersUrl' => 'https://yourgrid.org/helpers', 'adminLevel' => 150, 'sendMail' => false])
            ->and(Site::siteSettings(['engine' => 'bundled', 'database' => ['host' => 'db', 'port' => 3306, 'database' => 'r', 'user' => 'u', 'password' => 's3'], 'apiKey' => 'osk_x', 'sendMail' => true, 'helpersUrl' => '']))
            ->toBe(['config' => ['engine' => 'bundled', 'bundled.database.host' => 'db', 'bundled.database.port' => 3306, 'bundled.database.name' => 'r', 'bundled.database.user' => 'u', 'send_mail' => true, 'url' => ''],
                'secrets' => ['database_password' => 's3', 'api_key' => 'osk_x']]);
    });
});

describe('the menu of the admin', function () {
    test('nests a page under the one it belongs to, its list first named List (not the name of the parent), open on the page shown', function () {
        $items = [
            ['type' => 'regions', 'label' => 'Regions', 'url' => '/w4os/regions', 'active' => false],
            ['type' => 'manage', 'label' => 'Avatars', 'url' => '/w4os/manage', 'active' => false],
            ['type' => 'models', 'label' => 'Avatar Models', 'url' => '/w4os/models', 'active' => true, 'parent' => 'manage'],
        ];
        $menu = Site::menuTree($items, 'List');

        expect(array_column($menu, 'type'))->toBe(['regions', 'manage'])
            ->and($menu[1]['active'])->toBeTrue()
            ->and($menu[1]['label'])->toBe('Avatars')
            ->and(array_column($menu[1]['children'], 'label'))->toBe(['List', 'Avatar Models'])
            ->and(array_column($menu[1]['children'], 'active'))->toBe([false, true])
            ->and(Site::menuTree([$items[2]]))->toBe([$items[2]]);
    });

    test('names the page of a parent that is not a list for what it shows, as the engine says it (own)', function () {
        $menu = Site::menuTree([
            ['type' => 'settings_grid', 'label' => 'Grid', 'own' => 'Grid Info', 'url' => '/w4os/grid', 'active' => true],
            ['type' => 'settings_connection', 'label' => 'Connection', 'url' => '/w4os/grid/connection', 'active' => false, 'parent' => 'settings_grid'],
        ], 'List');

        expect($menu[0]['label'])->toBe('Grid')
            ->and(array_column($menu[0]['children'], 'label'))->toBe(['Grid Info', 'Connection']);
    });

    test('makes a section that is no page an entry of its own leading to its first page (Site), or a heading above its pages (Services)', function () {
        $items = [
            ['type' => 'manage', 'label' => 'Avatars', 'url' => '/w4os/manage', 'active' => false],
            ['type' => 'settings_search', 'label' => 'Search', 'url' => '/w4os/search', 'active' => false, 'parent' => 'services'],
            ['type' => 'settings_guide', 'label' => 'Guide', 'url' => '/w4os/guide', 'active' => true, 'parent' => 'services'],
            ['type' => 'settings', 'label' => 'Settings', 'url' => '/w4os/settings', 'active' => false, 'parent' => 'site'],
            ['type' => 'shortcodes', 'label' => 'Shortcodes', 'url' => '/w4os/shortcodes', 'active' => false, 'parent' => 'site'],
            ['type' => 'health', 'label' => 'Health', 'url' => '/w4os/health', 'active' => false],
        ];
        $menu = Site::menuTree($items, 'List', ['services' => ['label' => 'Services', 'heading' => true], 'site' => ['label' => 'Site', 'icon' => 'ti ti-world-www']]);

        expect(array_column($menu, 'type'))->toBe(['manage', 'services', 'settings_search', 'settings_guide', 'site', 'health'])
            ->and($menu[1])->toBe(['type' => 'services', 'label' => 'Services', 'heading' => true])
            ->and($menu[3]['active'])->toBeTrue()
            ->and($menu[4])->toMatchArray(['label' => 'Site', 'url' => '/w4os/settings', 'group' => true, 'active' => false, 'icon' => 'ti ti-world-www', 'gap' => true])
            ->and(array_column($menu[4]['children'], 'type'))->toBe(['settings', 'shortcodes'])
            ->and($menu[5])->not->toHaveKey('gap')
            ->and(array_column(Site::menuTree(array_slice($items, 1, 2)), 'type'))->toBe(['settings_search', 'settings_guide']);
    });

    test('shows the pages nested under their parent', function () {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
        $twig->addFilter(notice_filter());
        $twig->addFunction(new TwigFunction('w4os_brand', fn () => ['title' => 'Friendly Fowl', 'home' => '/']));
        $twig->addFunction(new TwigFunction('w4os_admin_menu', fn () => [
            ['label' => 'Avatars', 'url' => '/w4os/manage', 'icon' => 'ti ti-users', 'active' => true, 'children' => [
                ['label' => 'List', 'url' => '/w4os/manage', 'active' => false],
                ['label' => 'Avatar Models', 'url' => '/w4os/models', 'active' => true],
            ]],
        ]));
        $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => null));
        $twig->addFilter(new TwigFilter('t', fn ($key) => $key));
        $html = $twig->render('w4os-admin.html.twig', ['page' => new class {
            public array $header = ['w4os' => 'admin-messages'];
            public function title(): string { return 'Avatar Models'; }
        }, 'assets' => new class {
            public function css(): string { return ''; }
            public function js(string $group = ''): string { return ''; }
        }, 'grav' => ['user' => []]]);

        // The parent leads to its first page at once (never a click that only opens it), its pages shown under it on the page of one of them
        expect($html)->toMatch('~<li class="nav-item dropdown active">\s*<a class="nav-link dropdown-toggle" href="&#x2F;w4os&#x2F;manage" aria-expanded="true">~')
            ->and($html)->not->toContain('data-bs-toggle="dropdown"')
            ->and($html)->toMatch('~<div class="dropdown-menu show">\s*<a class="dropdown-item" href="&#x2F;w4os&#x2F;manage">List</a>\s*<a class="dropdown-item active" href="&#x2F;w4os&#x2F;models" aria-current="page">Avatar Models</a>~');
    });

    test('has the site as a section: its settings, then the pages of Grav\'s admin, named so', function () {
        $menu = Site::menuTree([
            ['type' => 'settings', 'label' => 'Site settings', 'url' => '/w4os/settings', 'active' => false, 'parent' => 'site'],
            ['type' => 'grav_pages', 'label' => 'Grav Pages', 'url' => '/admin/pages', 'active' => false, 'parent' => 'site'],
        ], 'List', ['site' => ['label' => 'Site']]);
        $html = render_admin(['title' => 'Friendly Fowl', 'home' => '/'], $menu);

        expect(array_column($menu, 'type'))->toBe(['site'])
            ->and($menu[0]['url'])->toBe('/w4os/settings')
            ->and(array_column($menu[0]['children'], 'type'))->toBe(['settings', 'grav_pages'])
            // The section's chevron (Tabler's), never a toggle: its click lands on its first page
            ->and($html)->toMatch('~<a class="nav-link dropdown-toggle" href="&#x2F;w4os&#x2F;settings">~')
            ->and($html)->toContain('<a class="dropdown-item" href="&#x2F;admin&#x2F;pages">Grav Pages</a>')
            ->and($html)->not->toContain('data-bs-toggle="dropdown"', 'w4os-nav-external');
    });

    test('is the same in the top bar of the site: its entries, each with pages under it leading to the first, its pages beside it', function () {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
        $twig->addFilter(notice_filter());
        $twig->addFunction(new TwigFunction('w4os_admin_menu', fn () => [
            ['label' => 'Dashboard', 'url' => '/w4os', 'active' => false],
            ['label' => 'Site', 'url' => '/w4os/settings', 'group' => true, 'active' => false, 'children' => [
                ['label' => 'Site settings', 'url' => '/w4os/settings', 'active' => false],
                ['label' => 'Grav Pages', 'url' => '/admin/pages', 'active' => false],
            ]],
        ]));
        $twig->addFilter(new TwigFilter('t', fn ($key) => $key));
        $html = $twig->render('w4os/admin-menu.html.twig');

        expect($html)->toContain('<li><a href="/w4os">Dashboard</a></li>')
            ->and($html)->toMatch('~<li class="w4os-has-sub"><a href="/w4os/settings" aria-haspopup="true">Site<i class="fa-solid fa-angle-right w4os-sub-mark" aria-hidden="true"></i></a>\s*<ul class="w4os-user-sublist"><li><a href="/w4os/settings">Site settings</a></li><li><a href="/admin/pages">Grav Pages</a></li></ul>~')
            ->and((string) file_get_contents(dirname(__DIR__).'/css/w4os.web.css'))->toContain('.w4os-has-sub:hover > .w4os-user-sublist, .w4os-has-sub:focus-within > .w4os-user-sublist { visibility: visible; opacity: 1; }', '.w4os-user-sublist { display: block; position: absolute; left: 100%; right: auto;', '.w4os-sub-left > .w4os-user-sublist { left: auto; right: 100%; }')
            // To its left only where the window has no room on the right (Quark2's method)
            ->and((string) file_get_contents(dirname(__DIR__).'/js/menus.js'))->toContain('panel.getBoundingClientRect().right > width - EDGE_GAP && panel.parentNode.classList.add("w4os-sub-left")', 'document.fonts?.ready.then(fit)');
    });

    test('has a way back from Grav\'s admin (admin2): an entry of its sidebar and its page, for whom has Grav\'s admin rights', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');
        $page = (string) file_get_contents(dirname(__DIR__).'/admin-next/pages/w4os.js');

        expect($plugin)->toContain("'label' => \$this->site()->translate('w4os.admin_admin2_menu')", "'onApiSidebarItems' => ['onApiSidebarItems', 0]", "'onApiPluginPageInfo' => ['onApiPluginPageInfo', 0]", "'route' => '/plugin/w4os'", "'authorize' => ['api.super', 'admin.super']", "'page_type' => 'component'", "'url' => \$site->path('settings', true)")
            ->and($page)->toContain('customElements.define(', 'window.__GRAV_PAGE_TAG', '/gpm/plugins/w4os/page', 'window.__GRAV_API_TOKEN', 'window.location.assign(url)');
    });
});

describe('the brand of the admin', function () {
    test('is the site\'s own logo (the admin setting, else the brand of the site), never the one of the theme of the site', function () {
        $brand = ['logo' => ['user/data/theme/images/logo/fowl.png' => ['name' => 'fowl.png', 'path' => 'user/data/theme/images/logo/fowl.png']]];
        $exists = fn (string $path) => $path === 'user/data/theme/images/logo/fowl.png';

        expect(Site::adminLogo('', $brand, $exists))->toBe('user/data/theme/images/logo/fowl.png')
            ->and(Site::adminLogo('/my-logo.png', $brand, $exists))->toBe('/my-logo.png')
            ->and(Site::adminLogo('', [], $exists))->toBeNull()
            ->and(Site::adminLogo('', $brand, fn () => false))->toBeNull()
            ->and(Site::adminLogo('', ['logo' => ['../x.png' => ['path' => '../../x.png']]], fn () => true))->toBeNull()
            // The icon of the site in the folded sidebar: the favicon of its brand
            ->and(Site::adminLogo('', ['favicon' => ['f' => ['path' => 'user/data/theme/images/favicon/fowl.png']]], fn () => true, 'favicon'))->toBe('user/data/theme/images/favicon/fowl.png')
            ->and(Site::adminLogo('', $brand, $exists, 'favicon'))->toBeNull();
    });
});

describe('the styles of the admin', function () {
    test('are Tabler\'s and its own: the plugin\'s and the Form plugin\'s (its drop zones), none of the other plugins of the site', function () {
        $css = implode("\n", [
            '<link href="/user/plugins/form/assets/form-styles.css?6afe" type="text/css" rel="stylesheet">',
            '<link href="/user/plugins/login/css/login.css?6afe" type="text/css" rel="stylesheet">',
            '<link href="/user/plugins/oli-langswitcher/css/oli-langswitcher.css?6afe" type="text/css" rel="stylesheet">',
            '<link href="/user/plugins/w4os/vendor/way4os/w4os-helpers/assets/profile.css" type="text/css" rel="stylesheet">',
            '<link href="/user/themes/quark2/css/theme.css" type="text/css" rel="stylesheet">',
        ]);

        expect(Site::adminCss($css))->toContain('form-styles.css', 'w4os-helpers/assets/profile.css')
            ->not->toContain('login.css')->not->toContain('oli-langswitcher')->not->toContain('quark2');
    });
});

describe('sign-in', function () {
    test('lands on the avatar\'s own profile, unless a page asked for the sign-in', function () {
        $profile = 'https://site.example.org/fr/profile/Ada.Love';

        // From the sign-in page: the profile, whatever page the Login plugin kept on the way (its after_login route, the last page seen)
        expect(Site::landing(null, true, '/account', $profile))->toBe($profile)
            ->and(Site::landing(null, true, null, $profile))->toBe($profile)
            // A page of the plugin that sent the visitor to sign in: back there
            ->and(Site::landing('/account/regions', true, '/account', $profile))->toBe('/account/regions')
            // A protected page of the site that showed the sign-in form itself: stays there
            ->and(Site::landing(null, false, '/members', $profile))->toBe('/members')
            ->and(Site::landing(null, false, null, $profile))->toBe($profile);
    });
});

describe('the forms of the admin', function () {
    test('are Tabler\'s horizontal forms, one rule for them all: the label and its help on the left, the field on the right', function () {
        $form = (string) file_get_contents(dirname(__DIR__).'/templates/w4os/admin-form.html.twig');

        expect($form)->toContain("form_field_outer_classes = 'mb-3 row'", "form_field_outer_label_classes = 'col-12 col-md-3 col-form-label'", "form_field_outer_data_classes = 'col-12 col-md-9'");
        // Every form of the admin goes through it
        foreach (['item', 'settings'] as $page) {
            expect((string) file_get_contents(dirname(__DIR__)."/templates/w4os/$page.html.twig"))->toContain("'w4os/admin-form.html.twig'");
        }
    });

    test('say the help of a field under its label, as written (Grav\'s tooltip escapes it twice)', function () {
        $field = '{% block field %}<label>{% block label %}{{ form_field_help }}{% endblock %}</label>{% endblock %}';
        $twig = new Environment(new Twig\Loader\ChainLoader([
            new Twig\Loader\ArrayLoader(['forms/layouts/field/default-field.html.twig' => $field]),
            new FilesystemLoader(dirname(__DIR__).'/templates'),
        ]));
        $twig->addFilter(new TwigFilter('t', fn ($text) => $text));
        $html = $twig->render('forms/layouts/field/w4os-admin-field.html.twig', ['field' => ['help' => "Réglez l'URL"], 'form_field_label' => 'URI', 'form_field_help' => 'Réglez l&#039;URL', 'form_field_required' => true]);

        expect($html)->toBe('<label>URI <span class="required">*</span><small class="form-hint">Réglez l&#039;URL</small></label>')
            ->and((string) file_get_contents(dirname(__DIR__).'/templates/w4os/admin-form.html.twig'))->toContain("layout: 'w4os-admin'");
    });

    test('give a number the class of their inputs, as the others (the number of the Form plugin takes its own alone)', function () {
        $twig = new Environment(new Twig\Loader\ChainLoader([
            new Twig\Loader\ArrayLoader(['forms/fields/number/number.html.twig' => '<input type="number" class="{{ field.classes }}">']),
            new FilesystemLoader(dirname(__DIR__).'/templates'),
        ]));
        $render = fn (array $field) => $twig->render('forms/fields/number/w4os-admin-number.html.twig', ['field' => $field, 'form_field_input_classes' => 'form-control']);

        expect($render(['name' => 'port']))->toBe('<input type="number" class="form-control">')
            ->and($render(['name' => 'port', 'classes' => 'own']))->toBe('<input type="number" class="own">')
            ->and((string) file_get_contents(dirname(__DIR__).'/templates/w4os/admin-form.html.twig'))->toContain("field_layout: 'w4os-admin'");
    });
});

/** The layout of the admin rendered with a brand and a menu, as the plugin gives them. */
function render_admin(array $brand, array $menu): string
{
    $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
    $twig->addFilter(notice_filter());
    $assets = new class {
        public function addCss(string $url): void {}
        public function addJs(string $url): void {}
        public function css(): string { return ''; }
        public function js(string $group = ''): string { return ''; }
    };
    $twig->addFunction(new TwigFunction('w4os_brand', fn () => $brand));
    $twig->addFunction(new TwigFunction('w4os_admin_menu', fn () => $menu));
    $twig->addFunction(new TwigFunction('url', fn (?string $stream) => '/'.str_replace('plugin://', 'user/plugins/', (string) $stream)));
    $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => null));
    $twig->addFilter(new TwigFilter('t', fn ($key) => "[$key]"));

    return $twig->render('w4os-admin.html.twig', ['page' => new class {
        public array $header = ['w4os' => 'admin-messages'];
        public function title(): string { return 'Regions'; }
    }, 'assets' => $assets, 'grav' => ['user' => ['w4os' => ['name' => 'Eli Mail']]]]);
}

describe('the sidebar of the admin', function () {
    test('folds with Tabler: its pin button by the brand, its state restored before the page renders, the icon of the site in the rail', function () {
        $html = render_admin(['title' => 'Friendly Fowl', 'logo' => '/logo.png', 'icon' => '/favicon.png', 'home' => '/'], [
            ['label' => 'Regions', 'url' => '/w4os/regions', 'icon' => 'ti ti-map', 'active' => true],
            ['label' => 'Avatars', 'url' => '/w4os/avatars', 'icon' => 'ti ti-users', 'active' => false, 'children' => [['label' => 'List', 'url' => '/w4os/avatars']]],
        ]);
        $head = substr($html, 0, (int) strpos($html, '</head>'));

        // Tabler's theme script (the color mode, the saved sidebar), then the fold below xl, in the head, not deferred, after the styles
        expect($head)->toMatch('~tabler\.min\.css.*<script src="[^"]*tabler-theme\.min\.js"></script>\s*<script src="[^"]*js&#x2F;sidebar\.js"></script>~s')
            ->and($head)->not->toContain('prefers-color-scheme')
            // The icon of the site in the folded rail, its logo or its name unfolded, the pin button beside them
            ->and($html)->toContain('<img class="navbar-brand-image w4os-admin-icon" src="&#x2F;favicon.png" alt=""', '<span class="w4os-admin-brand-full">', 'data-bs-toggle="sidebar-folded" aria-pressed="false" aria-label="&#x5B;w4os.admin_sidebar_pin&#x5D;"')
            // No tooltip on the icons: a hover unfolds their titles
            ->and($html)->not->toContain('data-bs-toggle="tooltip"');
    });

    test('folds to its icons below xl while the manager has saved no choice, a saved choice always winning (node --test tests/js)', function () {
        exec('node --test '.escapeshellarg(dirname(__DIR__).'/tests/js/sidebar.test.js').' 2>&1', $output, $status);

        expect($status)->toBe(0, implode("\n", $output));
    })->skip(fn () => trim((string) shell_exec('command -v node')) === '', 'node is not installed');

    test('tells its times with the zone of the server, after a time on its own, once for a list, then the browser tells them in its own time (node --test tests/js)', function () {
        $zone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $at = 1795639020;
        $tag = W4OS\Grav\Site::timeTag($at, 'fr', 'list', $at + 8 * 86400);
        $own = W4OS\Grav\Site::timeTag($at, 'fr', 'list', $at + 120, true);
        $note = W4OS\Grav\Site::zoneTag($at);
        date_default_timezone_set($zone);
        exec('node --test '.escapeshellarg(dirname(__DIR__).'/tests/js/dates.test.js').' 2>&1', $output, $status);

        expect($tag)->toBe('<time datetime="2026-11-25T20:37:00Z" data-w4os-time="list" title="25 novembre 2026 à 20:37 UTC">25/11/2026 20:37</time>')
            // A banner: a date and an hour, never relative, its zone after them
            ->and($own)->toBe('<time datetime="2026-11-25T20:37:00Z" data-w4os-time="list" data-w4os-zoned title="25 novembre 2026 à 20:37 UTC">25/11/2026 20:37 UTC</time>')
            ->and($note)->toBe('<span data-w4os-zone>UTC</span>')
            ->and(W4OS\Grav\Site::timeTag($at, 'fr', 'list', $at + 120))->toContain(' data-w4os-relative ', '>il y a 2 minutes</time>')
            ->and(W4OS\Grav\Site::timeTag(null, 'fr'))->toBe('')
            ->and((string) file_get_contents(dirname(__DIR__).'/templates/w4os-admin.html.twig'))->toContain("url('plugin://w4os/js/dates.js')")
            ->and($status)->toBe(0, implode("\n", $output));
    })->skip(fn () => trim((string) shell_exec('command -v node')) === '', 'node is not installed');
});

