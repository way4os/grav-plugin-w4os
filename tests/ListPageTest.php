<?php

use W4OS\Engine\Api\Contract;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use W4OS\Views\Lists;
use W4OS\Views\Contract as OpenApi;

/** The list of a page of the admin, rendered by its template with the plugin's functions as plain stubs. */
function render_list(?array $list, array $items, array $meta, array $links = [], array $query = [], array $fixed = [], ?string $error = null): string
{
    $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
    $twig->addFilter(notice_filter());
    $twig->addFunction(picture_tag_function());
    $twig->addFunction(cell_function());
    array_map($twig->addFunction(...), parts_functions());
    $twig->addFunction(new TwigFunction('w4os_list_view', fn (array $list, array $items, array $meta = [], array $query = [], array $links = [], array $fixed = []) => W4OS\Views\ListView::of($list, $items, $meta, $query, $links, fixed: $fixed)));
    $twig->addFunction(new TwigFunction('w4os_count', fn (string $key, int $n) => "$n ".($key === 'w4os.filters_active' ? 'filters' : 'items')));
    $twig->addFunction(new TwigFunction('w4os_picture', fn (?string $uuid, ?string $default = null) => "/pictures/$uuid.jpg"));
    $twig->addFunction(new TwigFunction('w4os_icon', fn (string $icon) => "ti ti-$icon"));
    $twig->addFunction(new TwigFunction('w4os_number', fn ($value, int $decimals = 2) => W4OS\Grav\Site::number((float) $value, 'en', $decimals)));
    $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => ''));
    $twig->addFilter(new TwigFilter('t', fn ($key, ...$args) => $args ? "[$key:".implode('|', $args).']' : "[$key]"));
    $twig->addFilter(new TwigFilter('w4os_date', fn ($value, string $style = 'date') => W4OS\Views\Dates::format($value, 'fr', $style)));
    $twig->addFunction(new \Twig\TwigFunction('w4os_time', fn ($value, string $style = 'list', bool $zoned = false) => \W4OS\Grav\Site::timeTag($value, 'fr', $style, null, $zoned), ['is_safe' => ['html']]));
    $twig->addFunction(new \Twig\TwigFunction('w4os_zone', fn () => \W4OS\Grav\Site::zoneTag(), ['is_safe' => ['html']]));
    $assets = new class {
        public function addCss(string $url): void {}
        public function addJs(string $url, array $options = []): void {}
    };

    return $twig->render('w4os/list.html.twig', ['list' => $list, 'items' => $items, 'meta' => $meta, 'query' => $query, 'fixed' => $fixed, 'error' => $error, 'links' => $links, 'assets' => $assets]);
}

describe('the texts of a list', function () {
    test('are the ones the engine gives the list: its search, what it says without a row, its title; no page writes its own', function () {
        $avatars = (new OpenApi(Contract::document()))->listOf('avatars');
        $empty = render_list($avatars, [], ['total' => 0]);
        $pages = array_map(fn (string $name) => (string) file_get_contents(dirname(__DIR__)."/templates/w4os/$name.html.twig"), ['manage', 'regions', 'simulators', 'flux']);

        expect($empty)->toContain('w4os.avatars_search', '[w4os.list_empty]')
            ->and(implode('', $pages))->not->toContain('texts:', 'search_avatars', 'no_avatars', 'search_regions', 'no_regions', 'search_simulators', 'no_simulators', 'flux_search');
    });
});

describe('the list of a page of the admin', function () {
    $simulators = (new OpenApi(Contract::document()))->listOf('simulators');
    $solo = ['id' => 'h:9040', 'name' => 'Test Solo', 'slug' => 'demo.solo', 'grid' => 'demo', 'uri' => 'h:9040', 'httpPort' => 9040, 'enabled' => true, 'running' => true, 'connections' => ['console' => 'configured']];

    test('is a card of Tabler: its search in a toolbar, its rows in a table that keeps in its width', function () use ($simulators, $solo) {
        $html = render_list($simulators, [$solo], ['total' => 1]);

        expect($html)->toContain('class="w4os-filters d-flex flex-wrap align-items-center gap-2 mb-3"', 'class="card w4os-list-card"', 'class="table table-vcenter card-table', 'class="input-icon w4os-search"', 'ti ti-search', '1 items')
            ->and($html)->not->toContain('<button type="submit">');
    });

    test('shows its first column with the others under it on a narrow screen, in grey; the others in their column on a wide one', function () use ($simulators, $solo) {
        $html = render_list($simulators, [$solo], ['total' => 1], [['key' => 'action_view_item', 'url' => '/sim?id={uuid}']]);

        // The name is the link of the row
        expect($html)->toContain('href="&#x2F;sim&#x3F;id&#x3D;h&#x25;3A9040"')
            // A value that does not say what it is after the label of its column
            // Each in it until its column shows: 2 from md, 3 from xl, 4 from xxl (Tabler's breakpoints)
            ->and($html)->toContain('<div class="w4os-subtitle text-secondary w4os-folded w4os-fold-xl"><span class="w4os-fold-xl">[w4os.label_value:[w4os.column_grid]|demo]</span></div>')
            // Its address under its name, at every width (the first of its subtitle attributes that has one)
            ->and($html)->toContain('<div class="w4os-subtitle text-secondary">h:9040</div>')
            ->and($html)->toContain('<th class="w4os-cell-text w4os-tier-xl">', '<th class="w4os-cell-number w4os-tier-md">')
            // The status (indicators) shows at every width
            ->and($html)->toContain('<td class="w4os-cell-indicators">');
    });

    test('folds the values of a group one by one under the name, until its column shows', function () {
        $counts = ['columns' => [['name' => 'name', 'type' => 'text', 'priority' => 1], ['name' => 'usage', 'label' => 'column_usage', 'type' => 'group', 'priority' => 2, 'parts' => [
            ['name' => 'avatars', 'label' => 'column_presence', 'type' => 'number', 'count' => 'count_avatars_short', 'bare' => true],
            ['name' => 'prims', 'label' => 'column_prims', 'type' => 'number', 'count' => 'count_prims', 'bare' => true],
        ]]]];
        $html = render_list($counts, [['uuid' => 's1', 'name' => 'Plaza', 'avatars' => 1, 'prims' => 2150]], ['total' => 1]);
        $regions = (new OpenApi(Contract::document()))->listOf('regions');
        $place = render_list($regions, [['uuid' => 'r1', 'name' => 'Plaza', 'location' => '8015, 8012', 'size' => 256]], ['total' => 1]);

        // Each part counted in the plural of the language (w4os-views: ListHtml::cell()), alone in its column
        expect(str_replace(["\u{202F}", "\u{A0}"], ' ', $html))->toContain('<span class="w4os-fold-md">1 av.</span><span class="w4os-fold-md">2 150 prims</span>', '<span class="w4os-group"><span>1</span><span>2 150</span></span>')
            ->and($place)->toContain('<span class="w4os-fold-xl">8015, 8012</span><span class="w4os-fold-xl">[w4os.unit_dimensions:256|256]</span>')
            ->and($html)->not->toContain('[w4os.column_usage]|');
    });

    test('shows a count alone in its column (its header says what it counts), as its text under the name', function () {
        $list = ['columns' => [['name' => 'name', 'type' => 'text', 'priority' => 1],
            ['name' => 'prims', 'label' => 'column_prims_short', 'type' => 'number', 'count' => 'count_prims', 'bare' => true, 'priority' => 4]]];
        $html = render_list($list, [['uuid' => 'r1', 'name' => 'Plaza', 'prims' => 2150]], ['total' => 1]);

        expect(str_replace(["\u{202F}", "\u{A0}"], ' ', $html))->toMatch('~<td class="w4os-cell-number w4os-tier-xxl">\s*2 150\s*</td>~')
            ->toContain('<span class="w4os-fold-xxl">2 150 prims</span>');
    });

    test('folds a bare part of a group, and a bare column, without its label', function () {
        $list = ['columns' => [['name' => 'name', 'type' => 'text', 'priority' => 1],
            ['name' => 'place', 'label' => 'profile_location', 'type' => 'group', 'priority' => 3, 'parts' => [['name' => 'location', 'label' => 'profile_location', 'type' => 'text', 'bare' => true]]],
            ['name' => 'flagNames', 'label' => 'column_flags', 'type' => 'list', 'priority' => 4, 'bare' => true]]];
        $html = render_list($list, [['uuid' => 'r1', 'name' => 'Plaza', 'location' => '8015, 8012', 'flagNames' => ['Persistent']]], ['total' => 1]);

        expect($html)->toContain('<span class="w4os-fold-xl">8015, 8012</span><span class="w4os-fold-xxl">Persistent</span>')
            ->and($html)->not->toContain('[w4os.column_flags]|');
    });

    test('shows a time relatively while it is recent, else as a short date with its time, its full date as its tip; an email or a role bare', function () {
        $avatars = (new OpenApi(Contract::document()))->listOf('avatars');
        $recent = time() - 3 * 86400;
        $old = 1794787200;
        $older = time() - 60 * 86400;
        $bart = ['uuid' => 'a1', 'name' => 'Bart Simpson', 'email' => 'bart@example.org', 'shownRole' => 'resident', 'created' => $older, 'lastSeen' => $recent, 'status' => 'active'];
        $html = render_list($avatars, [$bart], ['total' => 1]);
        $short = W4OS\Views\Dates::format($older, 'fr', 'list');

        $later = $old + 15 * 3600;
        expect(W4OS\Views\Dates::format($old, 'fr', 'list', $later))->toBe('il y a 15 heures')
            ->and(W4OS\Views\Dates::format($old, 'en', 'list', $later))->toBe('15 hours ago')
            ->and(W4OS\Views\Dates::format($old, 'pt-BR', 'list', $later))->toBe('há 15 horas')
            ->and(W4OS\Views\Dates::format($old, 'de', 'list', $old + 3 * 86400))->toBe('vor 3 Tagen')
            ->and(W4OS\Views\Dates::format($old, 'en', 'list', $old + 8 * 86400))->toMatch('~^11/16/26, \\d{1,2}:\\d{2}\\s?[AP]M$~u')
            ->and(W4OS\Views\Dates::format($old, 'fr', 'long'))->toMatch('~^16 nov\\. 2026, \\d{2}:\\d{2}$~')
            ->and(W4OS\Views\Dates::format($old, 'en'))->toBe('Nov 16, 2026')
            ->and(W4OS\Views\Dates::format(null, 'fr'))->toBe('')
            ->and($html)->toContain('<span class="w4os-fold-md">[w4os.role_resident]</span><span class="w4os-fold-md">[w4os.label_value:[w4os.last_seen]|'.W4OS\Grav\Site::timeTag($recent, 'fr').']</span><span class="w4os-fold-xl">bart@example.org</span><span class="w4os-fold-xl">[w4os.label_value:[w4os.born]|'.W4OS\Grav\Site::timeTag($older, 'fr').']</span></div>')
            ->and(W4OS\Grav\Site::timeTag($recent, 'fr'))->toContain(' data-w4os-relative ', '>il y a 3 jours</time>')
            // In the browser's own time (js/dates.js); the server's zone said meanwhile
            ->and($html)->toMatch('~<time datetime="'.gmdate('Y-m-d\\TH:i:s\\Z', $older).'" data-w4os-time="list" title="[^"]*'.date('Y', $older).'[^"]*">'.preg_quote($short, '~').'</time>~')
            // Their zone said once, with the count of the list
            ->and($html)->toContain('[w4os.admin_times_zone:<span data-w4os-zone>'.date('T').'</span>]')
            ->and($html)->not->toContain('>'.date('Y-m-d', $older));
    });

    test('shows each value of a filter with the number of rows it gives, when the engine counts them', function () {
        $avatars = (new OpenApi(Contract::document()))->listOf('avatars');
        $html = render_list($avatars, [], ['total' => 5, 'counts' => ['status' => ['active' => 4, 'banned' => 1]]]);

        expect($html)->toContain('<option value="active" data-label="&#x5B;w4os.status_active&#x5D;">[w4os.status_active] (4)</option>')
            ->and($html)->toContain('<option value="disabled" data-label="&#x5B;w4os.status_disabled&#x5D;">[w4os.status_disabled] (0)</option>')
            ->and($html)->toContain('<option value="resident">[w4os.role_resident]</option>');
    });

    test('shows its views above it, as w4os-wp does: All, then the values of the filters the engine shows as views, with their counts, not in the toolbar', function () use ($simulators, $solo) {
        $avatars = (new OpenApi(Contract::document()))->listOf('avatars');
        $html = render_list($avatars, [], ['total' => 7, 'counts' => ['type' => ['user' => 5, 'model' => 2, 'service' => 0], 'active' => ['yes' => 4, 'no' => 1], 'online' => ['online' => 1, 'offline' => 4]]], query: ['type' => 'model', 'search' => 'de']);

        expect($html)->toMatch('~<ul class="list-inline w4os-views mb-2">\s*<li class="list-inline-item"><a href="\?search=de">\[w4os.all\] <span class="text-secondary">\(7\)</span></a></li>~')
            ->and($html)->toContain('<a href="?search=de&amp;type=user">[w4os.avatar_type_user] <span class="text-secondary">(5)</span></a>')
            ->and($html)->toContain('<a href="?search=de&amp;type=model" class="fw-bold text-reset" aria-current="page">[w4os.avatar_type_model] <span class="text-secondary">(2)</span></a>')
            ->and($html)->toContain('<a href="?search=de&amp;active=yes">[w4os.view_active] <span class="text-secondary">(4)</span></a>')
            ->and($html)->not->toContain('type=service')
            ->and($html)->not->toContain('name="online"', 'name="type"')
            ->and(render_list($simulators, [$solo], ['total' => 1]))->not->toContain('w4os-views');
    });

    test('leaves out the column of a filter the page fixes (the grid of the site)', function () use ($simulators, $solo) {
        expect(render_list($simulators, [$solo], ['total' => 1]))->toContain('[w4os.column_grid]')
            ->and(render_list($simulators, [$solo], ['total' => 1], [], [], ['grid' => 'demo']))->not->toContain('[w4os.column_grid]');
    });

    test('its filters drawn from their views: the value the page asks selected, a filter the page fixes not in the toolbar', function () use ($simulators, $solo) {
        $html = render_list($simulators, [$solo], ['total' => 1], [], ['enabled' => 'yes', 'server' => 'h1']);

        expect($html)->toMatch('#<select[^>]*name="enabled"[^>]*>.*?<option value="yes"[^>]*selected#s')
            ->and($html)->toMatch('#<input type="text"[^>]*name="server"[^>]*value="h1"#')
            ->and(render_list($simulators, [$solo], ['total' => 1]))->toContain('name="grid"')
            ->and(render_list($simulators, [$solo], ['total' => 1], [], [], ['grid' => 'demo']))->not->toContain('name="grid"');
    });

    test('a list the engine does not describe (it does not answer): its error alone, no filters', function () {
        $html = render_list(null, [], [], [], [], [], 'The engine does not answer');

        expect($html)->toContain('class="alert alert-danger"', 'The engine does not answer')->and($html)->not->toContain('<select');
    });

    test('counts the filters chosen, with a link that removes them and keeps the search and the sort', function () use ($simulators, $solo) {
        $html = render_list($simulators, [], ['total' => 0], [], ['search' => 'solo', 'enabled' => 'yes', 'sort' => 'name', 'page' => 2]);

        expect($html)->toContain('0 items', ' · 1 filters', 'href="?search=solo&amp;sort=name"', 'role="group" aria-label="&#x5B;w4os.filters&#x5D;"');
    });

    test('has its view and edit links as icons (eye, pencil), a "…" menu of its other actions, the ones the engine asks to confirm last and marked', function () use ($simulators, $solo) {
        $html = render_list($simulators, [$solo], ['total' => 1], [['key' => 'action_view_item', 'url' => '/sim?id={uuid}']]);
        $menu = substr($html, strpos($html, 'class="dropdown w4os-menu"'));

        expect($html)->toMatch('~<a class="btn btn-ghost-secondary btn-icon btn-sm" href="&#x2F;sim&#x3F;id&#x3D;[^"]*" title="&#x5B;w4os.action_view_item&#x5D;"[^>]*><i class="ti ti-eye"~')
            ->and($menu)->toContain('ti ti-dots-vertical', 'data-bs-toggle="dropdown"')->not->toContain('class="dropdown-item" href=')
            // Nothing above the asked ones here (the view is an icon): no divider before them
            // A restart of a simulator, once for each way: when the avatars have left, at once
            ->and($menu)->toMatch('~value="restart&#x3A;wait"[^>]*class="dropdown-item text-danger"~s')->toContain('value="restart&#x3A;now"')->not->toContain('dropdown-divider');
    });

    test('says so in one sentence when it has no row', function () use ($simulators) {
        expect(render_list($simulators, [], ['total' => 0]))->toContain('<div class="empty">', '<p class="empty-title">[w4os.list_empty]</p>')
            ->not->toContain('<table');
    });

    test('pages its rows with the pagination of Tabler', function () use ($simulators, $solo) {
        $html = render_list($simulators, [$solo], ['total' => 120, 'page' => 2, 'perPage' => 50]);

        expect($html)->toContain('<ul class="pagination', 'class="page-item active"', 'class="page-link" href="?page=3"');
    });

    test('shows its columns by the width of its card, not of the window the sidebar shares, an address breaking rather than pushing the actions out', function () {
        foreach (['css/admin.css', 'css/w4os.css'] as $css) {
            expect((string) file_get_contents(dirname(__DIR__)."/$css"))->toContain('.w4os-list-card { container-type: inline-size; }', '@container (min-width: 58rem) { .w4os-list .w4os-tier-xl { display: table-cell; }', '.w4os-list td.w4os-cell-email { overflow-wrap: anywhere;');
        }
        expect((string) file_get_contents(dirname(__DIR__).'/templates/w4os/list.html.twig'))->not->toContain('d-none d-', '-table-cell');
    });

    test('opens the actions of a row with an icon known as a menu (vertical dots, never an ellipsis), its icons as big as the ones of the status', function () {
        foreach (['list-cells', 'item-parts'] as $template) {
            expect((string) file_get_contents(dirname(__DIR__)."/templates/w4os/$template.html.twig"))->toContain('ti ti-dots-vertical')->not->toMatch('/ti ti-dots"/');
        }
        expect((string) file_get_contents(dirname(__DIR__).'/css/admin.css'))->toContain('.w4os-admin .w4os-actions .btn-icon i { font-size: 1.15rem; }', '.w4os-admin .w4os-indicator i { font-size: 1.15rem; }');
    });
});

describe('the pages of the lists', function () {
    test('show the filters the engine gives each list, none chosen nor fixed by the page', function () {
        foreach (['manage', 'regions', 'simulators', 'flux'] as $name) {
            preg_match('/^---\R(.*?)\R---/s', (string) file_get_contents(dirname(__DIR__)."/pages/$name.md"), $matter);
            $list = (array) (Symfony\Component\Yaml\Yaml::parse($matter[1] ?? '')['w4os_list'] ?? []);

            expect($list)->not->toHaveKey('filters', $name)->not->toHaveKey('fixed', $name);
        }
    });
});

describe('the time of an event in a list', function () {
    test('told again by the browser in the same short style: the day, the short month, 24 hours, its year only when not this one', function () {
        $js = (string) file_get_contents(dirname(__DIR__).'/js/dates.js');

        expect($js)->toContain("short: { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }")
            ->and($js)->toContain("style === 'short' && date.getFullYear() !== new Date().getFullYear()");
    });
});
