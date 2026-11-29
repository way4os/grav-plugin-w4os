<?php

use W4OS\Engine\Api\Contract as EngineContract;
use W4OS\Grav\Items;
use W4OS\Grav\Site;
use W4OS\Views\Contract;
use W4OS\Views\FormView;

/** The field of a page of the grid for people on the form of the grid, for a value the engine gives. */
function webAddressField(array $value, array $pages = []): array
{
    $form = (new Contract(EngineContract::document()))->settingsOf('grid');
    // The texts of the catalog, in English
    $translate = fn (string $key) => W4OS\Engine\I18n\Catalog::MESSAGES[substr($key, 5)] ?? $key;
    $fields = Items::fields(FormView::of($form, ['webProfileUrl' => $value], null, true, 250), shown: true, translate: $translate, pages: $pages);

    return $fields['groups']['fields']['avatars']['fields']['webProfileUrl'];
}

describe('the address of a page of the grid for people', function () {
    $pages = ['https://example.org' => 'Home (/)', 'https://example.org/people' => 'People (/people)'];
    $value = ['way' => 'helpers', 'url' => 'https://example.org/helpers/profile', 'path' => 'profile', 'base' => 'https://example.org/helpers/'];

    test('is drawn in its three ways: the choice of one, the pages of the site, the path under the helpers, a custom URL', function () use ($pages, $value) {
        $field = webAddressField($value, $pages);
        $parts = $field['fields'];

        expect($field)->toMatchArray(['type' => 'fieldset', 'label' => 'w4os.setting_profile_page', 'classes' => 'w4os-web-address'])
            ->and(array_keys($parts))->toBe(['webProfileUrl.way', 'webProfileUrl.page', 'webProfileUrl.path', 'webProfileUrl.url'])
            ->and($parts['webProfileUrl.way'])->toMatchArray(['type' => 'radio', 'options' => ['page' => 'w4os.web_address_page', 'helpers' => 'w4os.web_address_helpers', 'url' => 'w4os.web_address_url']])
            // Each way its input, shown when its way is chosen
            ->and($parts['webProfileUrl.page'])->toMatchArray(['type' => 'select', 'options' => ['' => ''] + $pages, 'outerclasses' => 'w4os-way w4os-way-page'])
            ->and($parts['webProfileUrl.path'])->toMatchArray(['type' => 'w4os_path', 'base' => 'https://example.org/helpers/', 'placeholder' => 'profile', 'outerclasses' => 'w4os-way w4os-way-helpers'])
            ->and($parts['webProfileUrl.url'])->toMatchArray(['type' => 'url', 'outerclasses' => 'w4os-way w4os-way-url'])
            // Its help names the tag an address may have
            ->and($field['description'])->toContain('[AGENT_NAME]');
    });

    test('has the page the grid has chosen among the pages of the site, one that is none of them kept as it is', function () use ($pages) {
        $base = ['path' => 'profile', 'base' => 'https://example.org/helpers/'];
        $known = webAddressField(['way' => 'page', 'url' => 'https://example.org/people'] + $base, $pages)['fields']['webProfileUrl.page'];
        $other = webAddressField(['way' => 'page', 'url' => 'https://example.org/avatars'] + $base, $pages)['fields']['webProfileUrl.page'];
        $helpers = webAddressField(['way' => 'helpers', 'url' => 'https://example.org/helpers/profile'] + $base, $pages)['fields']['webProfileUrl.page'];

        expect($known['default'])->toBe('https://example.org/people')
            ->and($other['options'])->toBe(['' => ''] + $pages + ['https://example.org/avatars' => 'https://example.org/avatars'])
            ->and($other['default'])->toBe('https://example.org/avatars')
            // Another way: no page chosen
            ->and($helpers)->not->toHaveKey('default');
    });

    test('has no way through the helpers for a grid without helpers', function () use ($pages) {
        $field = webAddressField(['way' => '', 'url' => '', 'path' => 'profile', 'base' => ''], $pages);

        expect(array_keys($field['fields']))->toBe(['webProfileUrl.way', 'webProfileUrl.page', 'webProfileUrl.url'])
            ->and(array_keys($field['fields']['webProfileUrl.way']['options']))->toBe(['page', 'url']);
    });

    test('shows the input of the way chosen only, without a script', function () {
        $css = (string) file_get_contents(dirname(__DIR__).'/css/admin.css');

        expect($css)->toContain('.form-field.row.w4os-way { display: none; }');
        foreach (['page', 'helpers', 'url'] as $way) {
            expect($css)->toContain('.w4os-web-address:has(input[value="'.$way.'"]:checked) .w4os-fieldset-parts > .form-field.row.w4os-way-'.$way);
        }
    });

    test('is chosen among the pages of the site: each its address at the base of the site, its title and its route', function () {
        $page = fn (string $route, string $title) => new class($route, $title) {
            public function __construct(private string $route, private string $title) {}

            public function route(): string
            {
                return $this->route;
            }

            public function title(): string
            {
                return $this->title;
            }
        };

        expect(Site::pageChoices([$page('/people', 'People'), $page('/', 'Home'), $page('/blog/first', 'First post')], 'https://example.org/'))
            ->toBe(['https://example.org' => 'Home (/)', 'https://example.org/blog/first' => 'First post (/blog/first)', 'https://example.org/people' => 'People (/people)'])
            // The pages the plugin serves for the grid are pages of the site too; a page of the site at the same address has its own title
            ->and(Site::pageChoices([$page('/', 'Home'), $page('/search', 'Find a place')], 'https://example.org', ['/profile' => 'Avatar profile', '/search' => 'Web Search']))
            ->toBe(['https://example.org' => 'Home (/)', 'https://example.org/profile' => 'Avatar profile (/profile)', 'https://example.org/search' => 'Find a place (/search)']);
    });
});
