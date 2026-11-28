<?php

use Symfony\Component\Yaml\Yaml;
use W4OS\Grav\Site;

test('a notice of the engine is told in the language of the page, else in English, an old one as it is', function () {
    $french = Yaml::parseFile(dirname(__DIR__).'/languages/fr.yaml')['w4os'];
    $translate = fn (string $key) => $french[substr($key, 5)] ?? $key;
    $notice = ['code' => 'registered-confirm', 'params' => ['email' => 'ada@example.org'], 'detail' => 'A message was sent to ada@example.org'];

    expect(Site::noticeText($notice, $translate))->toStartWith('Un message a été envoyé à ada@example.org')->not->toContain('{')
        ->and(Site::noticeText(['code' => 'unknown-thing', 'detail' => 'In English'], $translate))->toBe('In English')
        ->and(Site::noticeText('An old notice', $translate))->toBe('An old notice');
});

test('a notice keeps its lines on a page: a command as code on a line of its own, its values put in first, everything escaped', function () {
    $french = Yaml::parseFile(dirname(__DIR__).'/languages/fr.yaml')['w4os'];
    $translate = fn (string $key) => $french[substr($key, 5)] ?? $key;
    $notice = ['code' => 'unknown-thing', 'detail' => "Robust.ini of <demo> cannot be written.\nSet it there by hand\nopensim restart demo"];

    expect(Site::noticeHtml($notice, $translate))->toBe('Robust.ini of &lt;demo&gt; cannot be written.<br>Set it there by hand<br><code class="w4os-command">opensim restart demo</code>')
        ->and(Site::noticeHtml('An old notice', $translate))->toBe('An old notice');
});

test('what keeps the site from the engine says what to do on lines of its own, its commands alone on theirs', function () {
    $own = Yaml::parseFile(dirname(__DIR__).'/i18n/en.yaml')['w4os'];

    expect(W4OS\Views\Notice::html("engine: HTTP 401\n".$own['admin_engine_key_refused']))
        ->toBe('engine: HTTP 401<br>Make a key on the machine of the grid, then give it to the site<br><code class="w4os-command">opensim api-key create &lt;label&gt;</code><br><code class="w4os-command">w4os-site setup --key &lt;key&gt;</code>')
        ->and(explode("\n", $own['admin_engine_down']))->toHaveCount(4)
        ->and(explode("\n", $own['admin_api_url_missing']))->toBe(['The engine is remote but has no API address: the site cannot reach the grid without it.', 'Set the Engine API address'])
        ->and($own['admin_engine_key_refused'].$own['admin_engine_down'].$own['admin_api_url_missing'])->not->toContain('(');
});

test('every error a template of the plugin shows is drawn as a notice, with its lines', function () {
    foreach (['health' => 'data.error', 'service' => 'service.error', 'list' => 'error', 'models' => 'rule.error', 'dashboard' => 'card.error'] as $template => $error) {
        $source = (string) file_get_contents(dirname(__DIR__)."/templates/w4os/$template.html.twig");

        expect($source)->toContain("{{ $error|w4os_notice }}", $template)->not->toContain("{{ $error }}");
    }
});
