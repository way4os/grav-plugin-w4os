<?php

use W4OS\Grav\Items;
use W4OS\Grav\Site;
use W4OS\Views\Contract;
use W4OS\Views\FormView;

describe('the settings pages of the services of the grid', function () {
    test('live under the admin route, in the Services section of the admin menu after the avatars, for whom the contract lets read them', function () {
        $routes = Site::adminRoutes(['admin' => '/w4os'], []);
        $services = ['settings_search' => 'search', 'settings_guide' => 'guide', 'settings_economy' => 'economy', 'settings_offline' => 'offline', 'settings_assets' => 'assets'];
        foreach ($services as $type => $group) {
            expect($routes[$type])->toBe("/w4os/$group")
                ->and(admin_titles()[$type])->toBe(['title' => "w4os.settings_menu_$group", 'pretitle' => 'w4os.group_services'])
                ->and(Site::ADMIN_OPERATIONS[$type])->toBe(['get', "/grids/{grid}/settings/$group"])
                ->and(Site::serviceGroup($type))->toBe($group);
        }
        $pages = array_keys(admin_titles());

        // After the avatars: the helpers and the services of the grid first, then each service
        // The splash page among them, after the guide: a page for people, as the engine places it
        expect(array_slice($pages, array_search('settings_avatars', $pages, true) + 1, 8))->toBe(['settings_helpers', 'settings_search', 'settings_guide', 'settings_webmap', 'settings_splash', 'settings_economy', 'settings_offline', 'settings_assets'])
            ->and(admin_titles()['settings_helpers'])->toBe(['title' => 'w4os.site_helpers', 'pretitle' => 'w4os.group_services'])
            // The web map, a page of the services: its own route, the engine's settings webmap
            ->and($routes['settings_webmap'])->toBe('/w4os/map')
            ->and(Site::serviceGroup('settings_webmap'))->toBe('webmap')
            ->and($routes['settings_helpers'])->toBe('/w4os/helpers')
            ->and($routes['settings_grid'])->toBe('/w4os/grid')
            ->and($routes['settings_connection'])->toBe('/w4os/grid/connection')
            ->and(array_unique(array_column(array_intersect_key(admin_titles(), $services), 'pretitle')))->toBe(['w4os.group_services'])
            ->and(Site::serviceGroup('models'))->toBeNull();
    });

    test('the offline messages: Provide first, then the module; the address, the database and the sender of V1 with the module V1 alone', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('offline');
        $fields = fn (array $item) => Items::fields(FormView::of($form, $item + ['mailSender' => ''], null, true, 250), shown: true);
        $v1 = $fields(['provide' => true, 'offlineModule' => 'OfflineMessageModule']);
        $v2 = $fields(['provide' => true, 'offlineModule' => 'Offline Message Module V2']);
        $off = $fields(['provide' => false, 'offlineModule' => 'OfflineMessageModule']);

        expect(array_keys(array_diff_key($v1, ['id' => 1])))->toBe(['provide', 'offlineModule', 'path', 'offlineDatabase', 'mailSender'])
            ->and($v1['offlineModule'])->toMatchArray(['type' => 'select', 'label' => 'w4os.offline_module_label'])
            ->and($v1['offlineModule'])->not->toHaveKey('disabled')
            ->and($v1['mailSender'])->toMatchArray(['type' => 'email', 'placeholder' => 'no-reply@example.org'])
            ->and($v1['path']['outerclasses'] ?? '')->not->toContain('w4os-unmet')
            ->and($v2['path']['outerclasses'] ?? '')->toContain('w4os-unmet')
            ->and($v2['mailSender']['outerclasses'] ?? '')->toContain('w4os-unmet')
            ->and($v2['offlineModule']['outerclasses'] ?? '')->not->toContain('w4os-unmet')
            ->and($off['offlineModule']['outerclasses'] ?? '')->toContain('w4os-unmet');
    });

    test('shows a default as it is and an example as one (e.g.: YC$), never one as the other', function () {
        $t = fn (string $key) => ['w4os.example_value' => 'ex. : %s'][$key] ?? $key;
        $economy = Items::fields(FormView::of((new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('economy'), ['provide' => true, 'economyModule' => 'DTLNSLMoneyModule'], null, true, 250), shown: true, translate: $t);
        $guide = Items::fields(FormView::of((new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('guide'), ['provide' => true], null, true, 250), shown: true, translate: $t);
        $search = Items::fields(FormView::of((new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('search'), ['provide' => true], null, true, 250), shown: true, translate: $t);

        expect($economy['currencySymbol']['placeholder'])->toBe('ex. : YC$')
            ->and($economy['currencyRate']['placeholder'])->toBe('10')
            ->and($economy['moneyDatabase']['fields']['moneyDatabase.port']['placeholder'])->toBe('3306')
            ->and($guide['guideSource']['placeholder'])->toBe('https://2do.directory/destinations/guide')
            // A list without a default: nothing in its first line
            ->and($search['registers'])->not->toHaveKey('placeholder_value');
    });

    test('a database as its parts, its password never filled in', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('search');
        $item = ['provide' => true, 'searchUrl' => 'https://play.example.org/query.php', 'dataServices' => ['https://a.example.org/register.php'], 'eventsUrl' => '',
            'searchDatabase' => ['host' => 'db.example.org', 'port' => 3306, 'database' => 'search', 'user' => 'os', 'password' => '********']];
        $fields = Items::fields(FormView::of($form, $item, null, true, 250), shown: true);
        $database = $fields['searchDatabase'];

        expect($database)->toMatchArray(['type' => 'fieldset', 'label' => 'w4os.setting_search_database', 'classes' => 'w4os-database'])
            ->and(array_keys($database['fields']))->toBe(['searchDatabase.useDefault', 'searchDatabase.host', 'searchDatabase.port', 'searchDatabase.database', 'searchDatabase.user', 'searchDatabase.password'])
            ->and($database['fields']['searchDatabase.port'])->toMatchArray(['type' => 'number', 'placeholder' => '3306', 'label' => 'w4os.db_port'])
            ->and($database['fields']['searchDatabase.password'])->toMatchArray(['type' => 'password']);
    });

    test('a database its values hide is hidden whole, its label with its parts, and found by the script of the form', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('economy');
        $fields = Items::fields(FormView::of($form, ['provide' => false, 'economyModule' => 'BetaGridLikeMoneyModule'], null, true, 250), shown: true);

        expect($fields['gloebitDatabase'])->toMatchArray(['type' => 'fieldset', 'id' => 'w4os-field-gloebitDatabase', 'classes' => 'w4os-database w4os-unmet'])
            ->and($fields['gloebitDatabase'])->not->toHaveKey('outerclasses')
            ->and((string) file_get_contents(dirname(__DIR__).'/js/conditions.js'))->toContain('w4os-field-${name}')
            // A condition on a part of a field (the way of an address) reads the input of that part
            ->toContain("name.split('.').join('][')");
    });

    $render = function (array $service) {
        $twig = new Twig\Environment(new Twig\Loader\ChainLoader([new Twig\Loader\ArrayLoader(['w4os/admin-form.html.twig' => '<form id="{{ form.name }}"></form>']), new Twig\Loader\FilesystemLoader(dirname(__DIR__).'/templates')]));
        $twig->addFilter(notice_filter());
        $twig->addFunction(new Twig\TwigFunction('w4os_service', fn () => $service + ['view' => null, 'error' => null, 'help' => []]));
        $twig->addFunction(new Twig\TwigFunction('forms', fn (string $name) => ['name' => $name]));
        $twig->addFunction(new Twig\TwigFunction('nonce_field', fn () => '<input type="hidden" name="nonce" value="n">', ['is_safe' => ['html']]));
        $twig->addFilter(new Twig\TwigFilter('t', fn ($key) => "[$key]"));
        $twig->addFilter(new Twig\TwigFilter('w4os_date', fn ($value) => (string) $value));
        $twig->addFunction(new \Twig\TwigFunction('w4os_time', fn ($value, string $style = 'list', bool $zoned = false) => \W4OS\Grav\Site::timeTag($value, 'en', $style, null, $zoned), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_zone', fn () => \W4OS\Grav\Site::zoneTag(), ['is_safe' => ['html']]));

        return $twig->render('w4os/service.html.twig', []);
    };

    test('is the form of the engine as wide as the page, or why it could not be read', function () use ($render) {
        $view = FormView::of((new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('guide'), [], null, true, 250);

        expect($render(['view' => $view]))->toContain('<div class="col-12">', '<form id="w4os-service"></form>')
            ->and($render(['error' => 'The grid cannot be reached']))->toContain('alert-danger', 'The grid cannot be reached')->not->toContain('<form');
    });

    test('says what the page is in one sentence at its top, its points of help beside it; the format of an example with the example', function () use ($render) {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('guide');
        $view = FormView::of($form, [], null, true, 250);
        $html = $render(['view' => $view, 'intro' => $form['intro'], 'help' => $form['description'],
            'meta' => ['examples' => [['label' => 'guide_example', 'description' => ['guide_source_help_file', 'guide_source_help_pipe'], 'text' => 'Section 1']]]]);

        expect($form['intro'])->toBe('guide_help_feature')
            // One sentence, above the form
            ->and($html)->toMatch('~<p class="w4os-intro[^"]*">\[w4os.guide_help_feature\]</p>.*<form id="w4os-service">~s')
            // The points of help beside the form, as a list
            ->and($html)->toMatch('~<div class="col-lg-4">.*<li>\[w4os.guide_help_places\]</li>~s')
            // The format of the source with its example, as a list, not at the top
            ->and($html)->toMatch('~\[w4os.guide_example\]</h3></div>\s*<div class="card-body">\s*<ul[^>]*>\s*<li>\[w4os.guide_source_help_file\]</li>\s*<li>\[w4os.guide_source_help_pipe\]</li>\s*</ul>\s*<pre class="mb-0">Section 1</pre>~')
            // A page without an introduction: none
            ->and($render(['view' => $view]))->not->toContain('w4os-intro');
    });

    test('lists what each choice of a field is, a line a choice, never a paragraph: the module of the offline messages', function () {
        $t = fn (string $key) => "[".substr($key, 5)."]";
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('offline');
        $fields = Items::fields(FormView::of($form, ['provide' => true], null, true, 250), shown: true, translate: $t);

        expect($fields['offlineModule'])->toMatchArray(['label' => 'w4os.offline_module_label'])
            ->and($fields['offlineModule'])->not->toHaveKey('help')
            ->and($fields['offlineModule']['description'])->toBe('<ul class="w4os-option-help"><li><strong>[offline_module_v1]</strong>: [offline_module_help_v1]</li><li><strong>[offline_module_v2]</strong>: [offline_module_help_v2]</li></ul>')
            // What a choice says is text, never markup
            ->and(Items::input(['name' => 'x', 'type' => 'select', 'label' => 'l', 'options' => ['a' => 'A'], 'optionDescriptions' => ['a' => 'd']], fn ($key) => '<b>'.$key))
            ->toMatchArray(['description' => '<ul class="w4os-option-help"><li><strong>&lt;b&gt;w4os.A</strong>: &lt;b&gt;w4os.d</li></ul>']);
    });

    test('every page of the engine makes a form: its help of several points said in full, its notes shown, its path on the address of the site', function () {
        $t = fn (string $key) => "[".substr($key, 5)."]";
        foreach (['models', 'economy', 'search', 'guide', 'offline', 'assets'] as $group) {
            $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf($group);
            $fields = Items::fields(FormView::of($form, ['provide' => true, 'economyModule' => 'Gloebit'], null, true, 250), shown: true, translate: $t, base: 'http://grid.example.org');
            array_walk_recursive($fields, fn ($value) => expect(is_scalar($value) || $value === null)->toBeTrue());
        }
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('economy');
        $fields = Items::fields(FormView::of($form, ['provide' => true, 'economyModule' => 'Gloebit', 'path' => 'helpers'], null, true, 250), shown: true, translate: $t, base: 'http://grid.example.org/');

        expect($fields['path'])->toMatchArray(['type' => 'w4os_path', 'base' => 'http://grid.example.org/', 'help' => 'w4os.tip_economy_url'])
            ->and($fields['path'])->not->toHaveKey('description')
            ->and($fields['gloebitConfiguration'])->toMatchArray(['type' => 'display', 'label' => 'w4os.gloebit_configuration'])
            ->and($fields['gloebitConfiguration']['content'])->toContain('[gloebit_help_crash] [gloebit_help_linux]');
    });

    test('shows Provide as a switch', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('economy');
        $fields = Items::fields(FormView::of($form, ['provide' => true, 'path' => 'helpers'], null, true, 250), shown: true, translate: fn ($key) => $key, base: 'http://grid.example.org/');

        expect($fields['provide'])->toMatchArray(['type' => 'checkbox'])
            ->and($fields['provide']['wrapper_classes'] ?? '')->toContain('form-switch')
            ->and(array_filter(array_keys($fields), fn ($name) => str_contains($name, 'snippets')))->toBe([]);
    });

    test('shows the lines of the files of the grid at the end of the page, one block for each file, preceded by its name alone', function () use ($render) {
        $view = FormView::of((new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('search'), [], null, true, 250);
        $html = $render(['view' => $view, 'meta' => ['snippets' => [
            ['file' => 'OpenSim.ini', 'text' => "[Search]\n    SearchURL = http://grid.example.org/helpers/query.php"],
            ['file' => 'Robust.HG.ini', 'text' => "[LoginService]\n    SearchURL = http://grid.example.org/search/"],
        ]]]);

        expect($html)->toContain('OpenSim.ini</div>', "<pre class=\"mb-0\">[Search]\n    SearchURL = http://grid.example.org/helpers/query.php</pre>", 'Robust.HG.ini</div>')
            ->and(strpos($html, 'OpenSim.ini'))->toBeGreaterThan(strpos($html, '<form id="w4os-service">'))
            ->and(strpos($html, 'Robust.HG.ini'))->toBeGreaterThan(strpos($html, 'OpenSim.ini'))
            ->and($html)->not->toContain('snippet_ini');
    });

    test('a service the site handles needs a page of the site that shows its block', function () {
        expect(Site::holdsBlock('Text [destination-guide] more', 'destination_guide'))->toBeTrue()
            ->and(Site::holdsBlock('[destination-guide title="Guide" /]', 'destination-guide'))->toBeTrue()
            ->and(Site::holdsBlock('[web-search]', 'destination_guide'))->toBeFalse()
            ->and(Site::blockOfPage('guide'))->toBe('destination_guide')
            ->and(Site::blockOfPage('search'))->toBe('search')
            ->and(Site::blockOfPage('account'))->toBeNull();
    });

    test('the search shows its tasks beside its settings, as w4os-wp its parser: when they last ran, what they said, a button to run them now', function () use ($render) {
        $tasks = [
            ['id' => 'friendly_fowl:search-parse', 'name' => 'search-parse', 'scope' => 'friendly_fowl', 'label' => 'Index the regions', 'lastRun' => 1795093084, 'status' => 'ran', 'message' => 'no simulator due'],
            ['id' => 'other:search-parse', 'name' => 'search-parse', 'scope' => 'other', 'label' => 'Index the regions'],
            ['id' => 'friendly_fowl:events-parse', 'name' => 'events-parse', 'scope' => 'friendly_fowl', 'label' => 'Read the events', 'lastRun' => null, 'status' => null, 'message' => ''],
            ['id' => 'friendly_fowl:backup', 'name' => 'backup', 'scope' => 'friendly_fowl', 'label' => 'Back up'],
        ];
        $shown = Site::serviceTasks($tasks, 'friendly_fowl', 'search');
        $view = FormView::of((new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('guide'), [], null, true, 250);
        $html = $render(['view' => $view, 'tasks' => $shown, 'run' => true]);

        expect(array_column($shown, 'id'))->toBe(['friendly_fowl:search-parse', 'friendly_fowl:events-parse'])
            ->and(Site::serviceTasks($tasks, 'friendly_fowl', 'economy'))->toBe([])
            ->and($html)->toContain('Index the regions', 'no simulator due', 'name="task" value="friendly_fowl&#x3A;search-parse"', '[w4os.admin_task_run]')
            ->and($render(['view' => $view, 'tasks' => $shown, 'run' => false]))->not->toContain('name="task"');
    });

    test('a setting this site cannot write is shown unchangeable, never sent, why and its lines said once for the page', function () use ($render) {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('gridinfo');
        // The address of the guide, a field given in ways: fixed under the name of its setting
        $fixed = ['destinationGuide' => ['reason' => 'this server cannot write Robust.HG.ini', 'file' => 'Robust.HG.ini', 'text' => "[LoginService]\n    DestinationGuide = http://grid.example.org/guide"]];
        $view = FormView::of($form, ['destinationGuide' => ['way' => 'helpers', 'url' => 'http://grid.example.org/helpers/guide', 'path' => 'guide', 'base' => 'http://grid.example.org/helpers/'], 'guideSource' => 'destinations.txt'], null, true, 250);
        $fields = Items::fields($view, shown: true, translate: fn ($key) => $key, base: 'http://grid.example.org', fixed: $fixed);
        $html = $render(['view' => $view, 'byHand' => $view->byHand($fixed)]);

        expect($fields['destinationGuide'])->toMatchArray(['disabled' => true])
            ->and($fields)->not->toHaveKey('destinationGuide_fixed')
            // Each of its parts too: the choice of the way, and what each way takes
            ->and(array_unique(array_column($fields['destinationGuide']['fields'], 'disabled')))->toBe([true])
            ->and(Items::unfixed(['destinationGuide' => ['way' => 'url', 'url' => 'https://other.example.org/guide'], 'guideSource' => 'other.txt'], $fixed))->toBe(['guideSource' => 'other.txt'])
            ->and(substr_count($html, 'this server cannot write Robust.HG.ini'))->toBe(1)
            ->and($html)->toContain('Robust.HG.ini</div>', "[LoginService]\n    DestinationGuide = http://grid.example.org/guide</pre>")
            ->and(strpos($html, 'DestinationGuide ='))->toBeGreaterThan(strpos($html, 'class="col-lg-4"'))
            // Without the engine API, where to enable it instead of the reason
            ->and($render(['view' => $view, 'byHand' => ['connection' => '/admin/plugins/w4os'] + $view->byHand($fixed)]))
            ->toContain('[w4os.settings_set_by_hand]')->not->toContain('this server cannot write');
    });

    test('a setting locked once set is disabled, its padlock says why; opened, the views send it with its unlock', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('gridinfo');
        $locked = ['gridName' => ['reason' => ['code' => 'locked-setting', 'params' => [], 'detail' => 'Viewers know the grid by this.']]];
        $view = FormView::of($form, ['gridName' => 'Play Grid', 'gridNick' => 'play'], null, true, 250);
        $fields = Items::fields($view, shown: true, translate: fn ($key) => $key, locked: $locked);

        expect($fields['gridName'])->toMatchArray(['disabled' => true, 'datasets' => ['w4os-locked' => 'Viewers know the grid by this.', 'w4os-unlock' => 'w4os.action_edit']])
            ->and($fields['gridNick'])->not->toHaveKey('disabled')
            // Disabled, never posted (Grav gives null for it): no change, never emptied; posted, it was opened (FormView::changes())
            ->and($view->changes(['gridName' => null, 'gridNick' => 'play'], $locked))->toBe([])
            ->and($view->changes(['gridName' => 'Other Grid', 'gridNick' => 'play'], $locked))->toMatchArray(['gridName' => 'Other Grid', 'unlock' => ['gridName']]);
    });

    test('an address chosen in Grid Info is shown on its service page as its value alone, where it is set said in a sentence', function () {
        $contract = new Contract(W4OS\Engine\Api\Contract::document());
        $splash = FormView::of($contract->settingsOf('splash'), ['welcomePage' => ['way' => 'helpers', 'url' => '', 'path' => '', 'base' => 'https://grid.example.org/helpers/']], null, true, 250);
        $fields = Items::fields($splash, shown: true, translate: fn ($key) => ['w4os.value_set_on' => 'Set on the %s settings page.', 'w4os.group_grid_info' => 'Grid Info'][$key] ?? $key, placed: fn (array $place) => '/w4os/grid');
        // In Grid Info, the economy's own page linked under its label
        $info = Items::fields(FormView::of($contract->settingsOf('gridinfo'), ['economyUrl' => 'https://grid.example.org/helpers'], null, true, 250), shown: true, translate: fn ($key) => $key, placed: fn (array $place) => '/w4os/economy');

        expect($fields['welcomePage'])->toMatchArray(['type' => 'display', 'content' => '<a href="https://grid.example.org/helpers/splash">https://grid.example.org/helpers/splash</a>',
            'description' => 'Set on the <a href="/w4os/grid">Grid Info</a> settings page.'])
            ->and($fields['welcomePage'])->not->toHaveKey('w4os_link')->not->toHaveKey('fields')
            ->and($info['economyUrl'])->toMatchArray(['type' => 'display', 'w4os_link' => ['url' => '/w4os/economy', 'text' => 'w4os.settings_economy']])
            ->and($info['economyUrl'])->not->toHaveKey('description');
    });

    test('the search engine stays on while the web search page is the helpers\', its reason under its label', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('search');
        $helpers = FormView::of($form, ['provide' => true, 'webSearchUrl' => ['way' => 'helpers', 'path' => 'search', 'base' => 'https://grid.example.org/helpers/']], null, true, 250);
        $elsewhere = FormView::of($form, ['provide' => true, 'webSearchUrl' => ['way' => 'url', 'url' => 'https://search.example.org/']], null, true, 250);

        expect(Items::fields($helpers, shown: true)['provide'])->toMatchArray(['disabled' => true, 'description' => 'w4os.search_engine_required'])
            ->and(Items::fields($elsewhere, shown: true)['provide'])->not->toHaveKey('disabled');
    });

    test('says why a setting cannot be changed in the language of the page, from the notice the engine gives', function () {
        $reason = ['code' => 'setting-file-unwritable', 'params' => ['file' => 'Robust.HG.ini']];
        // As the language files have them: a text not translated yet is the English one; this one given a translation of the test
        $french = array_merge(W4OS\Engine\I18n\Catalog::messages('en'), W4OS\Engine\I18n\Catalog::messages('fr_FR'), ['notice_setting_file_unwritable' => 'Ce serveur ne peut pas écrire {file}.']);

        expect(Site::noticeText($reason, fn (string $key) => $french[substr($key, 5)] ?? $key))->toBe('Ce serveur ne peut pas écrire Robust.HG.ini.');
    });

    test('a database the grid has a default for starts with its Use default, its parts hidden while it is checked', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('search');
        $fields = Items::fields(FormView::of($form, ['provide' => true, 'searchDatabase' => null], null, true, 250), shown: true);
        $parts = $fields['searchDatabase']['fields'];

        expect(array_key_first($parts))->toBe('searchDatabase.useDefault')
            ->and($parts['searchDatabase.useDefault'])->toMatchArray(['type' => 'checkbox', 'label' => 'w4os.db_use_default'])
            ->and($parts['searchDatabase.host']['outerclasses'])->toContain('w4os-fallback-of-searchDatabase', 'w4os-unmet')
            ->and(Items::fields(FormView::of($form, ['provide' => true, 'searchDatabase' => ['host' => 'db']], null, true, 250), shown: true)['searchDatabase']['fields']['searchDatabase.host']['outerclasses'])
            ->not->toContain('w4os-unmet');
    });

    test('a database this site cannot write has every part unchangeable', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('economy');
        $fixed = ['gloebitDatabase' => ['reason' => 'r', 'file' => 'OpenSim.ini', 'text' => '[Gloebit]']];
        $fields = Items::fields(FormView::of($form, ['provide' => true, 'economyModule' => 'Gloebit', 'gloebitDatabase' => null], null, true, 250), shown: true, fixed: $fixed);

        expect(array_filter($fields['gloebitDatabase']['fields'], fn (array $part) => empty($part['disabled'])))->toBe([]);
    });

    test('a path shows the address it is under as the start of its field, in the same line', function () {
        $template = (string) file_get_contents(dirname(__DIR__).'/templates/forms/fields/w4os_path/w4os_path.html.twig');

        expect($template)->toContain('input-group', 'input-group-text', 'field.base')
            ->and($template)->toContain('forms/fields/text/text.html.twig');
    });

    test('a path is under the address the engine says (meta.service.prefix), ending with the slash its value never starts with', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('search');
        $fields = Items::fields(FormView::of($form, ['provide' => true, 'path' => 'query.php'], null, true, 250), shown: true, base: 'http://grid.example.org/helpers/');

        expect($fields['path']['base'])->toBe('http://grid.example.org/helpers/')
            ->and(Items::fields(FormView::of($form, ['provide' => true], null, true, 250), shown: true, base: ['site' => 'http://grid.example.org', 'helpers' => 'http://grid.example.org/helpers'])['path']['base'])
            ->toBe('http://grid.example.org/helpers/');
    });

    test('a database has its label where the others have theirs, its tip under it, its parts then what its default is beside it', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('search');
        $fields = Items::fields(FormView::of($form, ['provide' => true], null, true, 250), shown: true);
        $template = (string) file_get_contents(dirname(__DIR__).'/templates/forms/fields/fieldset/w4os-admin-fieldset.html.twig');

        expect($fields['searchDatabase'])->toMatchArray(['type' => 'fieldset', 'label' => 'w4os.setting_search_database'])
            ->and($fields['searchDatabase']['description'])->toContain('w4os.db_default_main')
            ->and($template)->toContain('col-form-label', 'field.label', 'field.help', 'form-hint', 'w4os-fieldset-parts', 'form-description')
            ->and($fields['searchDatabase'])->not->toHaveKey('legend');
    });

    test('the registers of other search engines as a list of addresses, one by line of their own', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('search');
        $fields = Items::fields(FormView::of($form, ['provide' => true, 'registers' => ['https://2do.directory/register.php']], null, true, 250), shown: true);

        expect($fields['registers'])->toMatchArray(['type' => 'array', 'value_only' => true, 'label' => 'w4os.search_registers'])
            ->and(FormView::of($form, ['provide' => true, 'registers' => []], null, true, 250)->changes(['registers' => ['https://2do.directory/register.php', ' ']]))
            ->toMatchArray(['registers' => ['https://2do.directory/register.php']]);
    });

    test('a list left empty has one line of its own, numbered as the lines its script adds', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('search');
        $view = FormView::of($form, ['provide' => true, 'registers' => []], null, true, 250);
        $fields = Items::fields($view, shown: true);

        expect(Items::values($fields, $view->values)['registers'])->toBe([''])
            ->and(Items::values($fields, ['registers' => ['https://a.example.org/register.php']])['registers'])->toBe(['https://a.example.org/register.php'])
            ->and(Items::values($fields, ['provide' => false])['provide'])->toBeFalse();
    });

    test('a form with tabs or a list loads the jQuery of Grav their scripts need, numbers its lines once one is moved; one + at its end, a line alone neither moved nor removed', function () {
        $template = (string) file_get_contents(dirname(__DIR__).'/templates/w4os/admin-form.html.twig');
        $css = (string) file_get_contents(dirname(__DIR__).'/css/admin.css');

        expect($template)->toContain("(form.fields ?? [])|map(field => (field.type ?? ''))", "'array' in types or 'tabs' in types", "assets.addJs('jquery'", 'plugin://w4os/js/lists.js', 'plugin://w4os/js/form-tabs.js')
            ->and((string) file_get_contents(dirname(__DIR__).'/js/lists.js'))->toContain("data('array-sort')", "'onEnd'")
            ->and($css)->toContain('[data-grav-array-type=row]:not(:last-child) [data-grav-array-action=add]', '[data-grav-array-type=row]:only-child');
    });

    test('shows the examples right after the form, in its column, the lines of the files beside it, in the column of the help', function () use ($render) {
        $view = FormView::of((new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('guide'), [], null, true, 250);
        $html = $render(['view' => $view, 'help' => ['guide_help'], 'meta' => ['examples' => [['label' => 'guide_example', 'text' => "Section 1\nName|grid.example.org:8002"]],
            'snippets' => [['file' => 'OpenSim.ini', 'text' => '[LoginService]']]]]);

        expect($html)->toContain('[w4os.guide_example]', "Section 1\nName|grid.example.org:8002", '[LoginService]')
            ->and(strpos($html, '[w4os.guide_example]'))->toBeGreaterThan(strpos($html, '<form id="w4os-service">'))
            // The model of the config beside the form, in the column of the help
            ->and(strpos($html, '[LoginService]'))->toBeGreaterThan(strpos($html, 'col-lg-4'))
            ->and(strpos($html, '[w4os.guide_example]'))->toBeLessThan(strpos($html, 'col-lg-4'));
    });

    test('a field the form hides now asks nothing: its condition unmet, it is not required', function () {
        $form = (new Contract(W4OS\Engine\Api\Contract::document()))->settingsOf('economy');
        $off = Items::fields(FormView::of($form, ['provide' => false, 'economyModule' => 'Podex'], null, true, 250), shown: true);
        $on = Items::fields(FormView::of($form, ['provide' => true, 'economyModule' => 'Podex'], null, true, 250), shown: true);

        expect($off['podexUrl']['validate']['required'] ?? false)->toBeFalse()
            ->and($on['podexUrl']['validate']['required'] ?? false)->toBeTrue();
    });
});

describe('a choice with a default', function () {
    test('shows the default chosen, never as an empty choice of its own; a text shows its default as its placeholder', function () {
        $select = Items::input(['name' => 'module', 'label' => 'setting_offline_module', 'type' => 'select', 'options' => ['v2' => 'Robust', 'v1' => 'Helpers'], 'default' => 'v2']);
        $radio = Items::input(['name' => 'mode', 'label' => 'setting_offline_module', 'type' => 'select', 'widget' => 'radio', 'options' => ['a' => 'A', 'b' => 'B'], 'default' => 'b']);
        $text = Items::input(['name' => 'port', 'label' => 'setting_offline_module', 'type' => 'integer', 'default' => 3306]);

        expect($select)->not->toHaveKey('placeholder')
            ->and($select['default'] ?? null)->toBe('v2')
            ->and($radio)->not->toHaveKey('placeholder')
            ->and($radio['default'] ?? null)->toBe('b')
            ->and($text['placeholder'] ?? null)->toBe('3306')
            // A default the choices do not have is no choice
            ->and(Items::input(['name' => 'module', 'label' => 'x', 'type' => 'select', 'options' => ['v2' => 'Robust'], 'default' => 'gone']))->not->toHaveKeys(['placeholder', 'default'])
            // A choice that may be left empty keeps its empty choice, a text of the catalog
            ->and(Items::input(['name' => 'outfit', 'label' => 'x', 'type' => 'select', 'options' => ['a' => 'A'], 'placeholder' => 'none'])['placeholder'] ?? null)->toBe('w4os.none');
    });
});
