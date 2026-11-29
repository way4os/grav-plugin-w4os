<?php

use W4OS\Engine\Api\Contract;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use W4OS\Views\Contract as OpenApi;
use W4OS\Grav\Site;

describe('the dashboard', function () {
    $api = new OpenApi(Contract::document());
    $render = function (array $cards) {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
        $twig->addFilter(notice_filter());
        $twig->addFunction(picture_tag_function());
        $twig->addFunction(link_function());
        $twig->addFunction(new TwigFunction('w4os_dashboard', fn () => $cards));
        $twig->addFunction(new TwigFunction('w4os_picture', fn (?string $uuid, ?string $default = null) => "/pictures/$uuid.jpg"));
        $twig->addFunction(new TwigFunction('w4os_block', fn (string $name, array $args = []) => "block:$name", ['is_safe' => ['html']]));
        $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => ''));
        $twig->addFilter(new TwigFilter('t', fn ($key, ...$args) => $args ? "[$key:".implode('|', $args).']' : "[$key]"));
        $twig->addFilter(new TwigFilter('w4os_date', fn ($value, string $style = 'date') => W4OS\Views\Dates::format($value, 'fr', $style)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_time', fn ($value, string $style = 'list', bool $zoned = false) => \W4OS\Grav\Site::timeTag($value, 'fr', $style, null, $zoned), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_zone', fn () => \W4OS\Grav\Site::zoneTag(), ['is_safe' => ['html']]));

        return $twig->render('w4os/dashboard.html.twig', ['page' => ['header' => []]]);
    };

    test('shows its cards in their order, in columns that leave a small card small, each the same: its title in its header, its link to its list in its footer', function () use ($api, $render) {
        $html = $render([
            ['kind' => 'block', 'block' => 'grid-info', 'title' => 'w4os.dashboard_grid_info', 'args' => []],
            ['kind' => 'count', 'page' => 'regions', 'title' => 'w4os.regions_title', 'list' => $api->listOf('regions'), 'part' => 5, 'total' => 7, 'url' => '/regions', 'partUrl' => '/regions?status=online', 'error' => null],
        ]);

        expect($html)->toContain('class="w4os-dashboard"', '<div class="w4os-dashboard-card">')
            ->and(substr_count($html, '<div class="card-header"><h3 class="card-title">'))->toBe(2)
            ->and($html)->toContain('<h3 class="card-title">[w4os.dashboard_grid_info]</h3>', 'block:grid-info')
            ->and(strpos($html, 'block:grid-info'))->toBeLessThan(strpos($html, '[w4os.regions_title]'))
            ->and($html)->not->toContain('col-lg-6', 'row-deck');
    });

    test('says how many of a list are online of all it knows as n/n, its link to the list apart in its footer', function () use ($api, $render) {
        $html = $render([['kind' => 'count', 'page' => 'regions', 'title' => 'w4os.regions_title', 'list' => $api->listOf('regions'), 'part' => 5, 'total' => 7, 'url' => '/regions', 'partUrl' => '/regions?status=online', 'error' => null]]);

        expect($html)->toContain('[w4os.regions_title]', '>5/7<', '<div class="card-footer text-end"><a class="w4os-more" href="/regions">[w4os.see_all]</a></div>')
            ->and($html)->not->toContain('regions_online');
    });

    test('puts the counts of a list in one card, its total first, each by the plain name of what it counts, leading to the list so filtered', function () use ($api, $render) {
        $counts = [['filter' => ['online' => 'online'], 'total' => 0, 'url' => '/avatars?online=online'], ['filter' => ['status' => 'pending'], 'total' => 1, 'url' => '/avatars?status=pending'],
            ['filter' => ['type' => 'model'], 'total' => 0, 'url' => '/avatars?type=model'], ['filter' => ['type' => 'service'], 'total' => 2, 'url' => '/avatars?type=service']];
        $html = $render([['kind' => 'counts', 'page' => 'manage', 'title' => 'w4os.manage_title', 'list' => $api->listOf('avatars'), 'total' => 16, 'counts' => $counts, 'url' => '/avatars', 'error' => null]]);

        expect(substr_count($html, 'class="card w4os-stat"'))->toBe(1)
            ->and($html)->toContain('[w4os.manage_title]', '[w4os.total]', '>16<', 'href="&#x2F;avatars&#x3F;status&#x3D;pending"', '[w4os.status_pending]', '[w4os.avatar_type_service]', '>2<', '[w4os.see_all]')
            ->and(strpos($html, '[w4os.total]'))->toBeLessThan(strpos($html, '[w4os.online]'))
            ->and($html)->not->toContain('[w4os.label_value');
    });

    test('lists the newest avatars as w4os-wp names them, each leading to its page, with the date in the format of the language, and a link to them all', function () use ($api, $render) {
        $created = time() - 60 * 86400;
        $bart = ['uuid' => 'a1', 'name' => 'Bart Simpson', 'created' => $created, 'profileImage' => null];
        $html = $render([['kind' => 'rows', 'page' => 'manage', 'title' => 'w4os.recent_avatars', 'list' => $api->listOf('avatars'), 'url' => '/avatars', 'items' => [$bart], 'item' => ['url' => '/avatars/edit', 'param' => 'avatar'], 'error' => null]]);

        expect($html)->toContain('[w4os.recent_avatars]', 'href="/avatars/edit?avatar=a1"', 'Bart Simpson', W4OS\Views\Dates::format($created, 'fr', 'list'), '<div class="card-footer text-end"><a class="w4os-more" href="/avatars">[w4os.see_all]</a></div>')
            ->not->toContain('>'.date('Y-m-d', $created));
    });

    test('says so in one sentence when a list has no row', function () use ($api, $render) {
        $html = $render([['kind' => 'rows', 'page' => 'manage', 'title' => 'w4os.recent_avatars', 'list' => $api->listOf('avatars'), 'url' => '/avatars', 'items' => [], 'item' => null, 'error' => null]]);

        expect($html)->toContain('<p class="empty-title">[w4os.no_avatars]</p>');
    });

    test('says the problems the health of the grid found as a notice: how many of each type, a line a type, then a link named as the diagnostics page; never each problem', function () {
        $health = ['level' => 'error', 'groups' => [
            ['file' => 'Robust.HG.ini', 'rows' => [['label' => 'LoginURI', 'level' => 'ok'], ['label' => 'SRV_ProfileServerURI', 'level' => 'error', 'status' => '404 Not Found']]],
            ['file' => 'PHP', 'rows' => [['label' => 'imagick JPEG 2000', 'level' => 'error'], ['label' => 'intl', 'level' => 'slow']]],
        ]];
        $problems = Site::healthProblems($health);
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
        $twig->addFilter(notice_filter());
        $twig->addFunction(picture_tag_function());
        $twig->addFunction(link_function());
        $twig->addFunction(new TwigFunction('w4os_dashboard', fn () => []));
        $twig->addFunction(new TwigFunction('w4os_health_problems', fn () => $problems + ['url' => '/w4os/health']));
        $twig->addFunction(new TwigFunction('w4os_health_counts', fn (int $errors, int $warnings) => Site::healthCounts($errors, $warnings, fn (string $key, int $count) => "[$key:$count]")));
        $twig->addFunction(new TwigFunction('w4os_health_types', fn (int $errors, int $warnings) => W4OS\Views\HealthReport::byType($errors, $warnings, fn (string $key, array $vars = []) => "[w4os.$key:".($vars[0] ?? '').']')));
        $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => ''));
        $twig->addFilter(new TwigFilter('t', fn ($key, ...$args) => $args ? "[$key:".implode('|', $args).']' : "[$key]"));
        $twig->addFilter(new TwigFilter('w4os_date', fn ($value) => (string) $value));
        $twig->addFunction(new \Twig\TwigFunction('w4os_time', fn ($value, string $style = 'list', bool $zoned = false) => \W4OS\Grav\Site::timeTag($value, 'en', $style, null, $zoned), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_zone', fn () => \W4OS\Grav\Site::zoneTag(), ['is_safe' => ['html']]));
        $html = $twig->render('w4os/dashboard.html.twig', ['page' => ['header' => []]]);

        // The errors first, then the warnings
        expect($problems)->toMatchArray(['count' => 2, 'warnings' => 1, 'labels' => ['SRV_ProfileServerURI', 'imagick JPEG 2000', 'intl'], 'statuses' => ['404 Not Found', '', '']])
            ->and(Site::healthProblems(['level' => 'ok', 'groups' => []]))->toMatchArray(['count' => 0, 'warnings' => 0])
            // Warnings only: their labels, orange
            ->and(Site::healthProblems(['groups' => [['rows' => [['label' => 'intl', 'level' => 'slow'], ['label' => 'gd', 'level' => 'warning']]]]]))->toMatchArray(['count' => 0, 'warnings' => 2, 'labels' => ['intl', 'gd']])
            ->and($html)->toContain('alert-danger', 'href="&#x2F;w4os&#x2F;health"')
            // The number by type, a line a type; no problem is named: they are on the diagnostics page
            ->and($html)->toMatch('~<ul[^>]*>\s*<li>\[w4os.admin_health_errors_other:2\]</li>\s*<li>\[w4os.admin_health_warnings_one:1\]</li>\s*</ul>~')
            ->and($html)->not->toContain('SRV_ProfileServerURI')->not->toContain('404 Not Found')
            ->and($html)->toContain('>[w4os.admin_health_link]</a>')
            // As many as the engine says for the notice, the rest said by a last line
            ->and(Site::healthProblems($health, 1))->toMatchArray(['count' => 2, 'labels' => ['SRV_ProfileServerURI']])
            // None: said so
            ->and(Site::healthCounts(0, 0, fn (string $key, int $count) => $key))->toBe('w4os.admin_health_none');
    });
});
