<?php

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/** The indicators and the menu of a row, as w4os/list.html.twig draws them from its view (w4os-views' ListView). */
function row_html(array $list, array $item, array $links = [], string $icons = 'ti'): array
{
    $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
    $twig->addFunction(new TwigFunction('w4os_icon', fn (string $icon) => "$icons-$icon"));
    // As the plugin has it (its HTML kept): Twig compiles a template once per process, whatever environment renders it next
    $twig->addFunction(picture_tag_function());
    $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => ''));
    $twig->registerUndefinedFilterCallback(fn (string $name) => new TwigFilter($name, fn ($value) => (string) $value));
    $twig->addFilter(new TwigFilter('t', fn ($key) => "[$key]"));
    $row = W4OS\Views\ListView::of($list, [$item], [], [], $links)->rows[0];
    $template = $twig->createTemplate("{% import 'w4os/list-cells.html.twig' as cells %}{% for name, indicators in row.indicators %}{{ cells.indicators(indicators, row) }}{% endfor %}|{{ cells.menu(row) }}");

    return array_combine(['indicators', 'menu'], explode('|', $template->render(['row' => $row]), 2));
}

describe('templates', function () {
    test('every template of the plugin compiles', function () {
        $loader = new FilesystemLoader(dirname(__DIR__).'/templates');
        $twig = new Environment($loader);
        // The functions and filters of Grav and of the plugin: their names only matter here
        $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => null));
        $twig->registerUndefinedFilterCallback(fn (string $name) => new TwigFilter($name, fn ($v) => $v));
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/templates', FilesystemIterator::SKIP_DOTS));
        $compiled = 0;
        foreach ($files as $file) {
            if (str_ends_with($file->getFilename(), '.twig')) {
                $twig->compileSource($twig->getLoader()->getSourceContext(substr($file->getPathname(), strlen(dirname(__DIR__).'/templates/'))));
                $compiled++;
            }
        }

        expect($compiled)->toBeGreaterThan(5);
    });

    test('the menu of a row links to the address the row gives (its profile page), and to its edit page by its UUID', function () {
        $links = [['key' => 'action_view', 'attribute' => 'profilePage'], ['key' => 'action_edit', 'url' => '/edit?avatar={uuid}']];
        $list = ['columns' => [['name' => 'name']], 'actions' => []];
        $ada = row_html($list, ['uuid' => 'u1', 'name' => 'Ada  Love', 'profilePage' => 'https://grid.example.org/profile/Ada.Love'], $links)['menu'];

        expect($ada)->toContain('href="https&#x3A;&#x2F;&#x2F;grid.example.org&#x2F;profile&#x2F;Ada.Love"', 'href="&#x2F;edit&#x3F;avatar&#x3D;u1"')
            ->and(row_html($list, ['uuid' => 'u2', 'name' => 'Model Avatar'], $links)['menu'])->not->toContain('w4os.action_view')->toContain('w4os.action_edit');
    });

    test('an action the engine asks to confirm (ask) is confirmed before it is sent, in the language of the page', function () {
        $list = ['columns' => [['name' => 'name']], 'actions' => [
            ['name' => 'stop', 'label' => 'action_stop', 'ask' => 'ask_stop_instance', 'method' => 'POST', 'path' => '/x'],
            ['name' => 'start', 'label' => 'action_start', 'method' => 'POST', 'path' => '/y'],
        ]];
        $html = row_html($list, ['id' => 'h:9040', 'name' => 'Test Solo'])['menu'];

        expect($html)->toContain('<button name="action" value="stop" data-w4os-ask="&#x5B;w4os.ask_stop_instance&#x5D;" onclick="return confirm(this.dataset.w4osAsk)" class="dropdown-item text-danger">')
            ->and($html)->toContain('<button name="action" value="start" class="dropdown-item">');
    });

    test('a column with a picture (a region\'s map) shows it as a square thumbnail by its value, the default one when there is none', function () {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
        $twig->addFunction(new TwigFunction('w4os_picture_tag', fn (?string $uuid, ?string $default = null, string $class = '', int $size = 32) => W4OS\Grav\Site::pictureTag(W4OS\Grav\Site::hasPicture($uuid) ? "/pictures/$uuid.jpg" : null, $default === 'person' ? '/pictures/none-person.jpg' : null, $class, $size ?: null), ['is_safe' => ['html']]));
        $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => null));
        $twig->registerUndefinedFilterCallback(fn (string $name) => new TwigFilter($name, fn ($value) => (string) $value));
        $twig->addFilter(new TwigFilter('t', fn ($key) => $key));
        $cell = $twig->createTemplate("{% import 'w4os/list-cells.html.twig' as cells %}{{ cells.cell(column, item) }}");
        $map = ['name' => 'name', 'type' => 'text', 'picture' => 'mapImage', 'default' => 'place'];
        $person = ['name' => 'name', 'type' => 'text', 'picture' => 'profileImage', 'default' => 'person'];

        expect($cell->render(['column' => $map, 'item' => ['name' => 'Test East', 'mapImage' => 'm1']]))
            ->toContain('<span class="w4os-picture w4os-pic w4os-thumb" style="width: 32px; height: 32px"><img src="/pictures/m1.jpg"', 'Test East')
            // No picture: a place none, a person the silhouette, faint; never initials
            ->and($cell->render(['column' => $map, 'item' => ['name' => 'Test North']]))->not->toContain('w4os-pic', 'data-initials')
            ->and($cell->render(['column' => $person, 'item' => ['name' => 'Ada Love', 'profileImage' => '00000000-0000-0000-0000-000000000000']]))
            ->toContain('class="w4os-picture w4os-pic w4os-thumb w4os-thumb-person w4os-picture-none"', 'src="/pictures/none-person.jpg"', 'style="opacity: 0.5"')->not->toContain('data-initials');
    });

    test('a database reads user@host:port/database, never its password; its default said in words when the grid takes it', function () {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
        $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => null));
        $twig->registerUndefinedFilterCallback(fn (string $name) => new TwigFilter($name, fn ($value) => (string) $value));
        $twig->addFilter(new TwigFilter('t', fn ($key) => "[$key]"));
        $cell = $twig->createTemplate("{% import 'w4os/list-cells.html.twig' as cells %}{{ cells.cell(column, item) }}");
        $database = ['name' => 'database', 'type' => 'connection-string', 'fallback' => 'db_use_default', 'description' => ['db_default_opensim']];

        expect(trim($cell->render(['column' => $database, 'item' => ['database' => ['host' => 'db.example.org', 'port' => 3306, 'database' => 'opensim', 'user' => 'os', 'password' => '********']]])))
            ->toBe('os@db.example.org:3306/opensim')
            ->and(trim($cell->render(['column' => $database, 'item' => ['database' => null]])))->toBe('[w4os.db_default_opensim]')
            ->and(trim($cell->render(['column' => ['fallback' => 'db_use_default'] + array_diff_key($database, ['description' => 1]), 'item' => []])))->toBe('[w4os.db_use_default]');
    });

    test('an area reads in km² as the engine says it (two decimals under 10, none above), a usage as a bar in the colour of its thresholds, of its total when it has one', function () {
        expect(W4OS\Grav\Site::areaText(65536))->toBe(['unit_km2', '0.07'])
            ->and(W4OS\Grav\Site::areaText(4194304))->toBe(['unit_km2', '4.19'])
            ->and(W4OS\Grav\Site::areaText(26214400))->toBe(['unit_km2', '26'])
            // In the language of the page, by the formatter of PHP (Intl)
            ->and(W4OS\Grav\Site::areaText(524288, 'fr'))->toBe(['unit_km2', '0,52'])
            ->and(str_replace(["\u{202F}", "\u{A0}"], ' ', W4OS\Grav\Site::number(15565, 'fr')))->toBe('15 565')
            ->and(W4OS\Grav\Site::number(15565, 'de'))->toBe('15.565')
            ->and(W4OS\Grav\Site::number(12.5, 'pt-BR'))->toBe('12,5')
            // A counted text (2 150 prims) says its number as the others
            ->and(str_replace(["\u{202F}", "\u{A0}"], ' ', W4OS\Grav\Site::counted('%d prims', 2150, 'fr')))->toBe('2 150 prims')
            ->and(W4OS\Grav\Site::counted('%d prims', 2150, 'en'))->toBe('2,150 prims')
            ->and(W4OS\Grav\Site::counted('%d av.', 0, 'fr'))->toBe('0 av.');
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
        $twig->addFunction(new TwigFunction('w4os_area', fn ($m2) => implode(':', W4OS\Grav\Site::areaText((float) $m2))));
        $twig->addFunction(new TwigFunction('w4os_number', fn ($value, int $decimals = 2) => W4OS\Grav\Site::number((float) $value, 'en', $decimals)));
        $twig->addFunction(new TwigFunction('w4os_count', fn (string $key, int $n) => "count:$key:$n"));
        $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => null));
        $twig->registerUndefinedFilterCallback(fn (string $name) => new TwigFilter($name, fn ($value) => (string) $value));
        $twig->addFilter(new TwigFilter('t', fn ($key, ...$args) => $args ? "[$key:".implode('|', $args).']' : "[$key]"));
        $cell = $twig->createTemplate("{% import 'w4os/list-cells.html.twig' as cells %}{{ cells.cell(column, item) }}");
        $columns = array_column((new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->listOf('simulators')['columns'], null, 'name');

        expect($cell->render(['column' => $columns['area'], 'item' => ['area' => 65536]]))->toContain('unit_km2:0.07')
            ->and($cell->render(['column' => $columns['cpu'], 'item' => ['cpu' => 75]]))->toContain('progress-bar bg-warning', 'width: 75%', '75 %')
            ->and($cell->render(['column' => $columns['cpu'], 'item' => ['cpu' => 12.5]]))->toContain('bg-success', 'width: 12.5%')
            ->and($cell->render(['column' => $columns['memory'], 'item' => ['memory' => 95, 'memoryUsed' => 15565, 'memoryTotal' => 16384]]))
            ->toContain('bg-danger', '[w4os.usage_of:[w4os.unit_mb:15,565]|[w4os.unit_mb:16,384]]')
            ->and($cell->render(['column' => $columns['cpu'], 'item' => []]))->not->toContain('progress');
        // The size of a region: its width and its height in meters (the engine's unit_dimensions), in the language of the page
        $size = array_column(array_column((new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->listOf('regions')['columns'], null, 'name')['place']['parts'], null, 'name')['size'];
        expect($cell->render(['column' => $size, 'item' => ['size' => 512, 'width' => 512, 'height' => 1024]]))->toContain('[w4os.unit_dimensions:512|1,024]')->not->toContain('text-nowrap')
            ->and($cell->render(['column' => $size, 'item' => ['size' => 256]]))->toContain('[w4os.unit_dimensions:256|256]');

        // Several values in one column (a group): each alone, one under the other, a count said as its text (3 prims), an empty one left out
        $regions = array_column((new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->listOf('regions')['columns'], null, 'name');
        $counts = ['name' => 'usage', 'type' => 'group', 'bare' => true, 'parts' => [
            ['name' => 'avatars', 'label' => 'column_presence', 'type' => 'number', 'count' => 'count_avatars_short', 'bare' => true],
            ['name' => 'prims', 'label' => 'column_prims', 'type' => 'number', 'count' => 'count_prims', 'bare' => true],
        ]];
        $usage = $cell->render(['column' => $counts, 'item' => ['avatars' => 0, 'prims' => 2150]]);
        expect($usage)->toContain('<div class="w4os-group"><div>count:w4os.count_avatars_short:0</div><div>count:w4os.count_prims:2150</div></div>')
            ->and($cell->render(['column' => $counts, 'item' => ['avatars' => 1]]))->not->toContain('count_prims')
            ->and($cell->render(['column' => $regions['place'], 'item' => ['location' => '8015, 8012', 'size' => 256]]))
            ->toContain('<div class="w4os-group"><div>8015, 8012</div><div>[w4os.unit_dimensions:256|256]</div></div>')
            ->and($cell->render(['column' => $counts, 'item' => []]))->not->toContain('w4os-group')
            // A count in a column of its own (the prims of a region)
            ->and($cell->render(['column' => $regions['prims'], 'item' => ['prims' => 2150]]))->toContain('count:w4os.count_prims:2150');
    });

    test('an indicators column shows an icon by state (its tone, its title), its action as the button of the icon, nothing for a value it does not list', function () {
        $list = (new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->listOf('simulators');
        $row = ['id' => 'h:9040', 'slug' => 'demo.solo', 'name' => 'Test Solo', 'enabled' => true, 'running' => true, 'state' => 'running', 'connections' => ['console' => 'ok', 'screen' => 'failed', 'config' => 'configured', 'regions' => 'none', 'mysql' => 'none', 'sqlite' => 'none']];
        ['indicators' => $cell, 'menu' => $menu] = row_html($list, $row, [], 'fa');

        expect($cell)->toContain('class="w4os-indicator w4os-tone-ok"', 'fa-power', 'fa-play', 'fa-console', 'w4os-tone-failed', 'fa-screen', 'w4os-tone-off', 'fa-file')
            ->and($cell)->toContain('title="&#x5B;w4os.state_enabled&#x5D;"', '<span class="sr-only visually-hidden">[w4os.state_enabled] (')
            ->and($cell)->not->toContain('column_enabled')
            // The action the row meets is the button of its icon, with its confirmation
            ->and($cell)->toContain('value="disable"', 'value="stop" data-w4os-ask="&#x5B;w4os.ask_stop_instance&#x5D;"')
            ->and($cell)->not->toContain('fa-files', 'fa-database', 'fa-pause', 'value="start"', 'value="enable"')
            // The row's menu keeps the other actions only
            ->and($menu)->toContain('value="restart"')
            ->and($menu)->not->toContain('value="stop"', 'value="disable"');
    });
    test('an indicator shows the icon of its state when the state has one, its own else', function () {
        $list = ['columns' => [['name' => 'name'], ['name' => 'status', 'type' => 'indicators', 'indicators' => [['name' => 'running', 'label' => 'running', 'icon' => 'run', 'states' => [
            ['value' => true, 'label' => 'state_running', 'tone' => 'ok', 'icon' => 'pause'],
            ['value' => false, 'label' => 'state_stopped', 'tone' => 'off'],
        ]]]]]];

        expect(row_html($list, ['running' => true])['indicators'])->toContain('ti-pause', 'w4os-tone-ok')->not->toContain('ti-run')
            ->and(row_html($list, ['running' => false])['indicators'])->toContain('ti-run', 'w4os-tone-off');
    });

    test('a ban, a presence show by their icons, never by their color alone: a user banned or online, the world cancelled or crossed', function () {
        $api = new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document());
        $avatars = ['actions' => []] + $api->listOf('avatars');
        $regions = ['actions' => []] + $api->listOf('regions');
        $hard = row_html($avatars, ['uuid' => 'a1', 'accountState' => 'banned', 'ban' => 'hard'])['indicators'];
        $estates = row_html($avatars, ['uuid' => 'a2', 'accountState' => 'active', 'ban' => 'estates'])['indicators'];
        $online = row_html($avatars, ['uuid' => 'a3', 'accountState' => 'online', 'ban' => null])['indicators'];

        expect($hard)->toMatch('~w4os-tone-failed[^>]*><i class="ti-account-banned"~')->toMatch('~w4os-tone-failed[^>]*><i class="ti-ban"~')
            ->and($estates)->toMatch('~w4os-tone-ok[^>]*><i class="ti-account"~')->toMatch('~w4os-tone-warning[^>]*><i class="ti-ban"~')->not->toContain('ti-account-banned')
            ->and($online)->toMatch('~w4os-tone-ok[^>]*><i class="ti-account-online"~')->not->toContain('ti-ban')
            ->and(row_html($regions, ['uuid' => 'r1', 'enabled' => true, 'online' => false])['indicators'])->toMatch('~w4os-tone-off[^>]*><i class="ti-offline"~')
            ->and(row_html($regions, ['uuid' => 'r1', 'enabled' => true, 'online' => true])['indicators'])->toMatch('~w4os-tone-ok[^>]*><i class="ti-online"~');
    });
});

describe('the pages of an account', function () {
    /** A page of an account drawn with the form the engine gives (x-account), the address of the page given. */
    $render = function (string $template, string $name, array $query = []): string {
        // The form of the Form plugin of Grav: its place only
        $twig = new Environment(new Twig\Loader\ChainLoader([new Twig\Loader\ArrayLoader(['forms/form.html.twig' => '<form></form>', 'w4os/add-grid.html.twig' => '']), new FilesystemLoader(dirname(__DIR__).'/templates')]));
        $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => ''));
        $twig->registerUndefinedFilterCallback(fn (string $name) => new TwigFilter($name, fn ($value) => (string) $value));
        $twig->addFilter(new TwigFilter('t', fn ($key) => "[$key]"));
        $contract = new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document());
        $twig->addFunction(new TwigFunction('w4os_account', fn (string $form, array $given = []) => ($described = W4OS\Views\AccountForm::of($contract, $form)) === null ? [] : $described + ['missing' => W4OS\Views\AccountForm::missing($described, $given)]));
        $twig->addFunction(new TwigFunction('w4os_account_links', fn () => []));
        $uri = new class($query) { public function __construct(private array $query) {} public function query(string $name) { return $this->query[$name] ?? null; } };

        return $twig->render("w4os/$template.html.twig", ['uri' => $uri]);
    };

    test('say what their form says: its description, the title of the form to ask for a new link, what a page opened without its token says', function () use ($render) {
        $templates = implode('', array_map(fn (string $name) => (string) file_get_contents(dirname(__DIR__)."/templates/w4os/$name.html.twig"), ['register', 'forgot', 'reset', 'confirm']));

        expect($render('register', 'register'))->toContain('[w4os.register_text]')
            ->and($render('forgot', 'forgot'))->toContain('[w4os.forgot_text]')
            ->and($render('reset', 'reset', ['token' => 'abc']))->toContain('[w4os.reset_text]')->not->toContain('reset_no_token')
            ->and($render('reset', 'reset'))->toContain('[w4os.reset_no_token]')->not->toContain('[w4os.reset_text]')
            ->and($render('confirm', 'confirm'))->toContain('[w4os.confirm_text]', '[w4os.resend_title]')
            // None of these texts is written in a template any more
            ->and($templates)->not->toContain("'w4os.register_text'", "'w4os.forgot_text'", "'w4os.reset_text'", "'w4os.reset_no_token'", "'w4os.confirm_text'", "'w4os.resend_title'", "uri.query('token')");
    });
});

describe('the sign-in of the Login plugin', function () {
    test('is titled and says its failure as the engine says them (x-account signIn)', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');
        $signIn = W4OS\Engine\Api\Contract::document()['x-account']['signIn'];

        expect($plugin)->toContain("\$this->accountForm('signIn')['title'] ?? 'login_title'", "\$this->accountForm('signIn')['failed'] ?? 'sign_in_failed'")
            ->and([$signIn['title'], $signIn['failed']])->toBe(['login_title', 'sign_in_failed']);
    });
});
