<?php

use W4OS\Grav\Site;

describe('after the save of an item', function () {
    test('goes where the engine says: back where one came from (the list with its filters), its profile, or its page', function () {
        $pages = (new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->listOf('avatars')['pages'];

        expect($pages['edit']['after'])->toBe('back')
            ->and(Site::afterSave('back', '/w4os/avatars?filter[status]=active&page=2', '/w4os/avatars', '/w4os/avatars/edit?avatar=u1', '/profile'))->toBe('/w4os/avatars?filter[status]=active&page=2')
            // Come from nowhere known: the list
            ->and(Site::afterSave('back', '', '/w4os/avatars', '/w4os/avatars/edit?avatar=u1', '/profile'))->toBe('/w4os/avatars')
            ->and(Site::afterSave('profile', '/w4os/avatars', '/w4os/avatars', '/w4os/avatars/edit?avatar=u1', '/profile'))->toBe('/profile')
            ->and(Site::afterSave('stay', '/w4os/avatars', '/w4os/avatars', '/w4os/avatars/edit?avatar=u1', '/profile'))->toBe('/w4os/avatars/edit?avatar=u1');
    });

    test('knows where one came from: a page of this site, its language and the address of the site left out; never another site, nor the page itself', function () {
        expect(Site::cameFrom('https://example.org/w4os/avatars?filter[status]=active', 'https://example.org', '', '/w4os/avatars/edit'))->toBe('/w4os/avatars?filter[status]=active')
            ->and(Site::cameFrom('https://example.org/fr/w4os/regions?sort=-name', 'https://example.org', 'fr', '/w4os/region'))->toBe('/w4os/regions?sort=-name')
            ->and(Site::cameFrom('https://example.org/site/fr/w4os', 'https://example.org/site', 'fr', '/w4os/region'))->toBe('/w4os')
            ->and(Site::cameFrom('https://example.org/fr', 'https://example.org', 'fr', '/w4os/region'))->toBe('/')
            ->and(Site::cameFrom('https://other.example.org/w4os/avatars', 'https://example.org', '', '/w4os/avatars/edit'))->toBe('')
            ->and(Site::cameFrom('https://example.org.other.example/w4os/avatars', 'https://example.org', '', '/w4os/avatars/edit'))->toBe('')
            ->and(Site::cameFrom('https://example.org/w4os/avatars/edit?avatar=u1', 'https://example.org', '', '/w4os/avatars/edit'))->toBe('')
            ->and(Site::cameFrom(null, 'https://example.org', '', '/w4os/avatars/edit'))->toBe('')
            // Posted back with the form: a path of the site only
            ->and(Site::localPath('/w4os/avatars?page=2'))->toBe('/w4os/avatars?page=2')
            ->and(Site::localPath('//other.example.org/x'))->toBe('')
            ->and(Site::localPath('https://other.example.org/x'))->toBe('')
            ->and(Site::localPath('/\\other.example.org'))->toBe('');
    });

    test('the form of an item and the one of an avatar keep it, the engine never gets it', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');

        expect($plugin)->toContain("in_array(\$form->getName(), ['w4os-edit', 'w4os-item'], true) && \$this->keepBack(\$form);")
            ->and($plugin)->toContain("array_diff_key(\$data, ['back' => 1])")
            ->and($plugin)->toContain("Site::afterSave(")
            ->and($plugin)->not->toContain("\$this->done('w4os.manage_saved', \$routes['manage']");
    });
});
