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

describe('a notice of a restart', function () {
    $action = ['label' => 'action_restart_robust', 'method' => 'POST', 'path' => '/instances/{name}/restart', 'operation' => 'restartInstance', 'name' => 'demo',
        'attributes' => ['simulators' => false], 'ask' => 'ask_restart_robust', 'access' => ['level' => 200, 'self' => false]];
    $notice = ['level' => 'warning', 'kind' => 'restart', 'code' => 'restart-robust', 'params' => [], 'detail' => "robust service needs to be restarted\nopensim restart demo --robust", 'action' => $action];
    $translate = fn (string $key) => "[$key]";

    test('has the button that does it, asked first, for who may; the command stays under it', function () use ($notice, $translate) {
        $html = Site::noticeButton($notice, 250, 'n0nce', $translate);

        expect($html)->toContain('<form method="post" class="w4os-notice-action', 'name="w4os_notice" value="restart-robust"', 'name="nonce" value="n0nce"',
            'data-w4os-ask="[w4os.ask_restart_robust]"', '>[w4os.action_restart_robust]</button>')
            // Not for who may not, nor for a notice with nothing to do
            ->and(Site::noticeButton($notice, 100, 'n0nce', $translate))->toBe('')
            ->and(Site::noticeButton(array_diff_key($notice, ['action' => 1]), 250, 'n0nce', $translate))->toBe('');
    });

    test('of simulators offers its ways with its button, the avatars warned first chosen; one line above them says what they do; the one posted done', function () use ($notice, $translate) {
        $choices = [['name' => 'wait', 'label' => 'restart_choice_wait', 'attributes' => ['now' => false], 'default' => true], ['name' => 'now', 'label' => 'restart_choice_now', 'attributes' => ['now' => true]]];
        $html = Site::noticeButton(['code' => 'restart-simulator', 'action' => ['choices' => $choices, 'choicesHelp' => 'restart_choices_help', 'ask' => 'ask_restart_instance', 'label' => 'action_restart_named', 'labelParams' => ['alpha']] + $notice['action']] + $notice, 250, 'n0nce', fn (string $key) => $key === 'w4os.action_restart_named' ? 'Restart %s' : "[$key]");

        expect($html)->toContain('<p class="w4os-choices-help mb-1">[w4os.restart_choices_help]</p>', '>Restart alpha</button>')
            ->and(strpos($html, 'w4os-choices-help'))->toBeLessThan(strpos($html, 'w4os_choice'))
            ->and($html)->toContain('<input class="form-check-input" type="radio" name="w4os_choice" value="wait" checked>', '[w4os.restart_choice_wait]', 'name="w4os_choice" value="now">', '[w4os.restart_choice_now]')
            ->and(strpos($html, 'w4os_choice'))->toBeLessThan(strpos($html, '<button'))
            ->and(Site::noticeButton($notice, 250, 'n0nce', $translate))->not->toContain('w4os_choice')
            ->and((string) file_get_contents(dirname(__DIR__).'/w4os.php'))->toContain("Notice::request(\$action, isset(\$post['w4os_choice'])", 'ActionView::chosen($action, $way)')
            ->and((string) file_get_contents(dirname(__DIR__).'/templates/w4os/list-cells.html.twig'))->toContain("{% for way in action.choices ?: [null] %}");
    });

    test('is done on any page of the admin, by the operation the engine gives it now, never one posted', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');

        expect($plugin)->toContain("isset(\$_POST['w4os_notice'])", '\\W4OS\\Views\\Notice::request($action, ', "Utils::verifyNonce((string) (\$post['nonce'] ?? ''), 'w4os-notice')");
    });
});

describe('what a save leaves to do', function () {
    test('is said after the message of the save, each reminder with the button that does it', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');

        // The reminders of the engine (meta.reminders of the PATCH of each group of settings), with the notes of the page
        expect($plugin)->toContain("\$reminders = [...\$reminders, ...(array) (\$site->engine()->call('PATCH', '/settings/'.rawurlencode((string) \$group)", 'notes: [...$reminders,')
            // Each with its button, as on every page of the admin
            ->and($plugin)->toContain('$this->grav[\'messages\']->add(\\W4OS\\Views\\Notice::html($this->site()->notice(is_array($note) ? $note : (string) $note)).(is_array($note) ? Site::noticeButton($note,')
            // Its button does what the engine said, kept for the session, once
            ->and($plugin)->toContain('$this->grav[\'session\']->w4os_reminders = $actions;', '$action = $notices[$code][\'action\'] ?? $kept[$code] ?? null;');
    });
});
