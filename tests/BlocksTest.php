<?php

use W4OS\Views\BlockUnavailable;
use W4OS\Views\Blocks;

describe('blocks', function () {
    test('asks a search for every parameter of its form the helpers list (q and topic before they list them), its ratings a list', function () {
        $listed = W4OS\Helpers\Block\SearchBlock::class.'::PARAMETERS';
        $parameters = Blocks::searchParameters();
        $page = ['rating' => ['general', 'moderate', '', ['deeper']], 'other' => 'y'] + array_fill_keys($parameters, 'x');
        $asked = json_decode((new Blocks(fn (string $name, array $args) => json_encode($args)))->html('search', $page), true);
        $url = '';
        Blocks::remote('https://grid.example.org/helpers', function (string $at) use (&$url) {
            return $url = $at;
        })->html('search', $page);

        expect($parameters)->toBe(defined($listed) ? array_values((array) constant($listed)) : ['q', 'topic'])
            ->and(array_keys($asked))->toEqualCanonicalizing($parameters)
            ->and($asked)->not->toHaveKey('other')
            // Read from the page by the plugin, the list of the helpers, never one of its own
            ->and((string) file_get_contents(dirname(__DIR__).'/w4os.php'))->toContain("foreach (\\W4OS\\Views\\Blocks::searchParameters() as \$parameter)", "\$args[\$parameter] ??= \$uri->query(\$parameter);");
        if (in_array('rating', $parameters, true)) {
            expect($asked['rating'])->toBe(['general', 'moderate'])
                ->and(urldecode($url))->toContain('rating[0]=general&rating[1]=moderate');
        }
        // Another block takes none of them
        expect(json_decode((new Blocks(fn (string $name, array $args) => json_encode($args)))->html('popular_places', ['rating' => ['general'], 'when' => 'today']), true))->toBe([]);
    });

    test('asks the guide for the category the page shows', function () {
        $blocks = new Blocks(fn (string $name, array $args) => json_encode($args));

        expect(json_decode($blocks->html('destination_guide', ['category' => 'Hang out']), true))->toBe(['category' => 'Hang out'])
            // Its categories open on the page of the guide, wherever the block is (the home)
            ->and(json_decode($blocks->html('destination_guide', ['guide_page' => '/fr/guide']), true))->toBe(['guide_page' => '/fr/guide'])
            ->and((string) file_get_contents(dirname(__DIR__).'/w4os.php'))->toContain("'guide_page' => \\W4OS\\Views\\Blocks::name(\$name) === 'destination_guide' && isset(\$this->site()->routes()['guide']) ? \$this->site()->path('guide', true) : null,");
    });

});

describe('the page of a profile', function () {
    test('is a page that does not exist for an avatar the grid does not have, unavailable for now when the grid cannot be reached', function () {
        expect(W4OS\Grav\Site::profileStatus(new W4OS\Grav\FormError('w4os.error_not_found')))->toBe(404)
            ->and(W4OS\Grav\Site::profileStatus(new W4OS\Grav\FormError('w4os.error_channel_unavailable')))->toBe(503)
            ->and(W4OS\Grav\Site::profileStatus(null))->toBe(404);
    });
});
