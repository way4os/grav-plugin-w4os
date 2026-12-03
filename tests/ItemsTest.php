<?php

use W4OS\Engine\Api\Contract;
use W4OS\Grav\Items;
use W4OS\Grav\Site;
use W4OS\Views\Contract as OpenApi;

describe('the page of an item of the engine', function () {
    $api = new OpenApi(Contract::document());

    test('is read from the x-form of its operation', function () use ($api) {
        $region = $api->itemOf('regions');

        expect(array_column($region['groups'], 'name'))->toBe(['region'])
            ->and(array_column($region['fields'], 'name'))->toContain('name', 'uri', 'enabled')
            ->and(array_column($region['actions'], 'name'))->toBe(['enable', 'disable'])
            ->and(array_column(array_column($region['fields'], null, 'name')['roles']['values'], 'label', 'value'))->toMatchArray(['FallbackRegion' => 'region_flag_fallback_region'])
            ->and($api->itemOf('avatars')['groups'][0])->toBe(['name' => 'inworld', 'label' => 'profile_tab_inworld'])
            ->and($api->itemOf('nothing'))->toBeNull();
    });

    test('its form for Grav: the inputs of the fields the viewer changes (w4os-views FormView), the id hidden', function () use ($api) {
        $form = $api->itemOf('regions');
        $local = ['uuid' => 'r1', 'name' => 'Welcome', 'hyperlink' => false, 'local' => true, 'enabled' => true];
        $fields = Items::fields(W4OS\Views\FormView::of($form, $local, null, true, 200));

        expect($fields['id'])->toBe(['type' => 'hidden'])
            ->and(json_encode($fields))->toContain('"enabled":{"type":"checkbox"', '"owner":{"type":"w4os_avatar"')->not->toContain('"name":');
    });
});

test('a form of the site takes the choices of its fields from the engine', function () {
    $form = (new OpenApi(Contract::document()))->itemOf('avatars');
    $fields = ['tabs' => ['type' => 'tabs', 'fields' => ['account' => ['type' => 'tab', 'fields' => [
        'role' => ['type' => 'select', 'options' => ['old' => 'w4os.old']],
        'email' => ['type' => 'email'],
    ]]]]];
    $role = Items::withOptions($fields, $form)['tabs']['fields']['account']['fields']['role'];

    expect(array_keys($role['options']))->toContain('resident', 'god')->not->toContain('old')
        ->and($role['options']['resident'])->toBe('w4os.role_resident')
        ->and(Items::withOptions($fields, $form)['tabs']['fields']['account']['fields']['email'])->toBe(['type' => 'email']);
});

test('a picture says what stands for it when there is none: a person for the avatars, a place for the regions', function () {
    $api = new OpenApi(Contract::document());
    $name = array_column($api->listOf('avatars')['columns'], null, 'name')['name'];
    $picture = array_column($api->itemOf('avatars')['fields'], null, 'name')['profileImage'];
    $map = array_column($api->listOf('regions')['columns'], null, 'name')['name'];

    expect($name['default'] ?? null)->toBe('person')
        ->and($picture['default'] ?? null)->toBe('person')
        ->and($map['default'] ?? null)->toBe('place');
});

describe('the fields of a profile the grid does not allow', function () {
    test('are the ones whose setting of the grid is off (meta.settings of the item), as the contract says (AllowUserProfileWebURLs)', function () {
        $described = ['fields' => [['name' => 'about'], ['name' => 'profileUrl', 'setting' => 'allowProfileUrls'], ['name' => 'firstLife']]];

        expect(W4OS\Grav\Items::unallowed($described, ['allowProfileUrls' => false]))->toBe(['profileUrl'])
            ->and(W4OS\Grav\Items::unallowed($described, ['allowProfileUrls' => true]))->toBe([])
            ->and(W4OS\Grav\Items::unallowed($described, []))->toBe([]);
    });

    test('leave the form without them, and without a tab left empty', function () {
        $fields = ['tabs' => ['type' => 'tabs', 'fields' => [
            'world' => ['type' => 'tab', 'fields' => ['about' => ['type' => 'textarea']]],
            'web' => ['type' => 'tab', 'fields' => ['profileUrl' => ['type' => 'url']]],
        ]]];

        expect(W4OS\Grav\Items::without($fields, ['profileUrl'])['tabs']['fields'])->toHaveKey('world')->not->toHaveKey('web');
    });
});


describe('a section of the settings of the grid', function () {
    // The Login Service section of the page of the grid, as the contract gives it
    $form = OpenApi::partForm((array) (new OpenApi(Contract::document()))->settingsOf('grid'), ['kind' => 'settings', 'group' => 'grid', 'sections' => ['login']]);

    test('says once under its title what its fields are (the description of its group), none on each field', function () use ($form) {
        $fields = Items::fields(W4OS\Views\FormView::of($form, [], null, true, 250), true, fn (string $key) => "[$key]");

        expect(array_slice(array_keys($fields), 0, 3))->toBe(['id', 'login_help', 'srvHomeUri'])
            ->and($fields)->toHaveKeys(['srvImServerUri', 'srvGroupsServerUri'])
            ->and(json_encode(array_column(array_slice($fields, 2), 'description')))->toBe('[]')
            ->and($fields['login_help'])->toMatchArray(['type' => 'display', 'label' => false, 'content' => '[w4os.login_service_help]']);
    });

    test('shows in a field left empty what it is then, as the engine gives it (meta.placeholders: the login URI)', function () use ($form) {
        $placed = Site::withPlaceholders($form, ['srvHomeUri' => 'http://grid.example.org:8002']);
        $fields = Items::fields(W4OS\Views\FormView::of($placed, [], null, true, 250), true, fn (string $key) => "[$key]");

        expect($fields['srvHomeUri']['placeholder'] ?? null)->toBe('http://grid.example.org:8002')
            ->and($fields['srvImServerUri'])->not->toHaveKey('placeholder');
    });
});

describe('A choice among the grid\'s own', function () {
    test('lists them by name as the engine read them (meta.choices), what none is first; nothing to choose where it read none', function () {
        $form = (array) (new OpenApi(Contract::document()))->settingsOf('webmap');
        $chosen = Site::withChoices($form, ['mapCenter' => [['value' => 'b0b0', 'label' => 'Grand Place'], ['value' => 'a0a0', 'label' => 'Welcome']]]);
        $fields = Items::fields(W4OS\Views\FormView::of($chosen, [], null, true, 250), false, fn (string $key) => "[$key]");
        $none = Items::fields(W4OS\Views\FormView::of(Site::withChoices($form, []), [], null, true, 250), false, fn (string $key) => "[$key]");

        expect($fields['mapCenter'])->toMatchArray(['type' => 'select', 'options' => ['' => 'w4os.map_center_default', 'b0b0' => 'Grand Place', 'a0a0' => 'Welcome']])
            ->and($none['mapCenter']['options'])->toBe(['' => 'w4os.map_center_default']);
    });
});
