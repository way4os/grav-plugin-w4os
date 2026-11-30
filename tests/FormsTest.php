<?php

use W4OS\Grav\FormError;
use W4OS\Grav\Forms;

function forms(array $answers, ?array &$log = null, array $config = []): Forms
{
    return new Forms(fakeEngine($answers, $log), $config, fn (string $type) => "https://site.example.org/$type");
}

/** A form of the account of a visitor as the engine describes it, for a site that has these pages. */
function accountForm(string $name, array $pages = []): array
{
    return W4OS\Views\AccountForm::of(new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()), $name, $pages);
}

function formError(callable $call): string
{
    try {
        $call();
    } catch (FormError $e) {
        return $e->key;
    }

    return 'none';
}

describe('register', function () {
    $fields = ['firstName' => 'Ada', 'lastName' => 'Love', 'email' => 'ada@example.org', 'password' => 'secret12', 'passwordConfirm' => 'secret12', 'model' => 'Default Ruth'];

    test('asks for a registration that confirms its email, nothing made until then', function () use ($fields) {
        $said = forms([[202, registrationDocument(['emailConfirmation' => 'sent'])]], $log)->account(accountForm('register'), $fields);

        expect($said)->toMatchArray(['outcome' => 'confirm', 'key' => 'registered_confirm', 'params' => ['Ada Love', '']])
            ->and($said['avatar']['name'])->toBe('Ada Love')
            ->and($log[0]['method'])->toBe('POST')
            ->and($log[0]['url'])->toEndWith('/avatars')
            ->and($log[0]['body']['data']['type'])->toBe('avatars')
            ->and($log[0]['body']['data']['attributes'])->toBe([
                'firstName' => 'Ada', 'lastName' => 'Love', 'email' => 'ada@example.org', 'password' => 'secret12',
                'model' => 'Default Ruth', 'confirmEmail' => true, 'link' => 'https://site.example.org/confirm?token={token}',
            ]);
    });

    test('makes an active avatar when the email is not confirmed', function () use ($fields) {
        $said = forms([[201, avatarDocument()]], $log, ['register' => ['confirm_email' => false]])->account(accountForm('register'), $fields);

        expect($log[0]['body']['data']['attributes'])->toHaveKey('active', true)->not->toHaveKey('confirmEmail')
            ->and($said)->toMatchArray(['outcome' => 'made', 'key' => 'registered']);
    });

    test('refuses two different passwords, or terms not agreed, without asking the engine', function () use ($fields) {
        $forms = forms([], $log);
        expect(formError(fn () => $forms->account(accountForm('register'), ['passwordConfirm' => 'other'] + $fields)))->toBe('w4os.error_password_match')
            ->and(formError(fn () => $forms->account(accountForm('register'), ['email' => ''] + $fields)))->toBe('w4os.error_required')
            ->and($log)->toBe([]);

        try {
            $forms->account(accountForm('register', ['terms']), $fields, ['terms' => '<a href="/terms">/terms</a>']);
        } catch (FormError $e) {
        }
        expect($e->key)->toBe('w4os.error_terms')
            ->and($e->vars)->toBe(['<a href="/terms">/terms</a>'])
            ->and($log)->toBe([])
            // Agreed: asked
            ->and(formError(fn () => forms([[202, registrationDocument()]])->account(accountForm('register', ['terms']), ['terms' => '1'] + $fields)))->toBe('none');
    });

    test('tells what the engine refuses by its code, in the language of the site', function () use ($fields) {
        $refused = fn (string $code) => formError(fn () => forms([[400, problem(400, 'refused', $code)]])->account(accountForm('register'), $fields));

        expect($refused('name-taken'))->toBe('w4os.error_name_taken')
            ->and($refused('name-reserved'))->toBe('w4os.error_name_reserved')
            ->and($refused('password-invalid'))->toBe('w4os.error_password_invalid')
            ->and($refused('model-unknown'))->toBe('w4os.error_model_unknown');
    });

    test('keeps what the engine says, for the log', function () use ($fields) {
        try {
            forms([[400, problem(400, "'x' is not a UUID", 'invalid-request')]])->account(accountForm('register'), $fields);
        } catch (FormError $e) {
        }

        expect($e->key)->toBe('w4os.error_invalid_request')->and($e->detail)->toBe("'x' is not a UUID");
    });

    test('gives what the engine says it did (its notice), none when it says nothing', function () use ($fields) {
        $notice = ['code' => 'registered-confirm', 'params' => ['email' => 'ada@example.org'], 'detail' => 'A link is on its way.'];

        expect(forms([[202, registrationDocument(['emailConfirmation' => 'sent', 'notice' => $notice])]])->account(accountForm('register'), $fields)['notice'])->toBe($notice)
            ->and(forms([[202, registrationDocument(['emailConfirmation' => 'sent'])]])->account(accountForm('register'), $fields)['notice'])->toBeNull();
    });

    test('on a test site, mails nothing and gives the link', function () use ($fields) {
        $answer = registrationDocument(['emailConfirmation' => 'given', 'confirmation' => ['token' => 't', 'link' => 'https://site.example.org/confirm?token=t']]);
        $said = forms([[202, $answer]], $log, ['send_mail' => false])->account(accountForm('register'), $fields);

        expect($log[0]['body']['data']['attributes'])->toHaveKey('send', false)
            ->and($said)->toMatchArray(['outcome' => 'test', 'key' => 'registered_test', 'params' => ['Ada Love', 'https://site.example.org/confirm?token=t'], 'link' => 1]);
    });
});

describe('sign-in and passwords', function () {
    test('a refused sign-in says why', function () {
        $refused = fn (int $status, ?string $code) => formError(fn () => forms([[$status, problem($status, 'refused', $code)]])->signIn('Ada Love', 'x'));

        expect($refused(403, 'email-unconfirmed'))->toBe('w4os.error_email_unconfirmed')
            ->and($refused(403, 'account-disabled'))->toBe('w4os.error_account_disabled')
            ->and($refused(403, 'account-banned'))->toBe('w4os.error_account_banned')
            ->and($refused(403, 'sign-in-refused'))->toBe('w4os.error_sign_in_refused')
            ->and($refused(503, null))->toBe('w4os.error_channel_unavailable');
    });

    test('the forgotten password mails a link to the reset page, and says what the engine says of it', function () {
        $notice = ['code' => 'mail-sent-if-known', 'params' => [], 'detail' => 'If an avatar has this name or email, a link is on its way.'];
        $said = forms([[202, ['meta' => ['message' => $notice['detail'], 'notice' => $notice]]]], $log)->account(accountForm('forgot'), ['name' => 'ada@example.org']);
        $older = forms([[202, ['meta' => ['message' => 'sent']]]])->account(accountForm('forgot'), ['name' => 'ada@example.org']);

        expect($log[0]['url'])->toEndWith('/password-resets')
            ->and($log[0]['body']['data'])->toBe(['type' => 'password-resets', 'attributes' => ['name' => 'ada@example.org', 'link' => 'https://site.example.org/reset?token={token}']])
            ->and($said)->toMatchArray(['outcome' => 'sent', 'key' => 'forgot_sent', 'notice' => $notice])
            ->and($older['notice'])->toBeNull();
    });

    test('a new confirmation link is mailed, and says what the engine says of it; on a test site, the link', function () {
        $notice = ['code' => 'mail-sent', 'params' => [], 'detail' => 'The mail is sent.'];
        $said = forms([[202, ['meta' => ['message' => $notice['detail'], 'notice' => $notice]]]], $log)->account(accountForm('resend'), ['avatar' => 'Ada Love']);

        expect($log[0]['body']['data'])->toBe(['type' => 'email-confirmations', 'attributes' => ['avatar' => 'Ada Love', 'link' => 'https://site.example.org/confirm?token={token}']])
            ->and($said)->toMatchArray(['outcome' => 'sent', 'key' => 'confirm_resent', 'notice' => $notice])
            ->and(forms([[200, ['data' => [['attributes' => ['link' => 'https://site.example.org/confirm?token=t']]]]]], config: ['send_mail' => false])->account(accountForm('resend'), ['avatar' => 'Ada Love']))
            ->toMatchArray(['outcome' => 'test', 'key' => 'confirm_resent_test', 'params' => ['https://site.example.org/confirm?token=t'], 'link' => 0, 'notice' => null]);
    });

    test('on a test site, the forgotten password mails nothing and shows nothing', function () {
        $said = forms([[200, ['data' => [['attributes' => ['token' => 't']]]]]], $log, ['send_mail' => false])->account(accountForm('forgot'), ['name' => 'Ada Love']);

        expect($log[0]['body']['data']['attributes'])->toHaveKey('send', false)
            ->and($said)->toMatchArray(['outcome' => 'test', 'key' => 'forgot_test', 'link' => null])
            // Nobody has this name: the visitor is told the same
            ->and(forms([[404, problem(404, 'nobody', 'not-found')]], config: ['send_mail' => false])->account(accountForm('forgot'), ['name' => 'Nobody']))->toMatchArray(['outcome' => 'test', 'key' => 'forgot_test'])
            // Another form says it
            ->and(formError(fn () => forms([[404, problem(404, 'nobody', 'not-found')]], config: ['send_mail' => false])->account(accountForm('resend'), ['avatar' => 'Nobody'])))->toBe('w4os.error_not_found');
    });

    test('a new password is sent with the token of its link, never typed twice to the engine', function () {
        $said = forms([[200, avatarDocument()]], $log)->account(accountForm('reset'), ['token' => 't', 'password' => 'a', 'passwordConfirm' => 'a']);

        expect($log[0]['url'])->toEndWith('/password-resets/complete')
            ->and($log[0]['body']['data']['attributes'])->toBe(['token' => 't', 'password' => 'a'])
            ->and($said)->toMatchArray(['outcome' => 'done', 'key' => 'reset_done'])
            ->and(formError(fn () => forms([])->account(accountForm('reset'), ['token' => 't', 'password' => 'a', 'passwordConfirm' => 'b'])))->toBe('w4os.error_password_match')
            ->and(formError(fn () => forms([])->account(accountForm('reset'), ['password' => 'a', 'passwordConfirm' => 'a'])))->toBe('w4os.reset_no_token');
    });

    test('a token refused is told so', function () {
        expect(formError(fn () => forms([[403, problem(403, 'expired', 'token-refused')]])->account(accountForm('reset'), ['token' => 't', 'password' => 'a', 'passwordConfirm' => 'a'])))->toBe('w4os.error_token_refused')
            ->and(formError(fn () => forms([[403, problem(403, 'expired', 'token-refused')]])->confirm('t')))->toBe('w4os.error_token_refused');
    });

    test('a registration whose name was taken before its confirmation is told so', function () {
        expect(formError(fn () => forms([[400, problem(400, 'taken meanwhile', 'name-taken')]])->confirm('t')))->toBe('w4os.error_name_taken');
    });

    test('a new password needs the current one', function () {
        $avatar = ['uuid' => 'u1', 'name' => 'Ada Love'];
        $forms = forms([[403, problem(403, 'wrong', 'sign-in-refused')]], $log);
        expect(formError(fn () => $forms->password($avatar, ['current' => 'bad', 'password' => 'n', 'password_confirm' => 'n'])))->toBe('w4os.error_current_password')
            ->and($log)->toHaveCount(1);

        forms([[200, avatarDocument()], [200, avatarDocument()]], $log)->password($avatar, ['current' => 'old', 'password' => 'n', 'password_confirm' => 'n']);
        expect($log[1]['method'])->toBe('PATCH')->and($log[1]['body']['data']['attributes'])->toBe(['password' => 'n']);
    });
});

describe('account', function () {
    $current = ['uuid' => 'u1', 'email' => 'ada@example.org', 'about' => 'Hi', 'languages' => ''];

    test('sends what changed only', function () use ($current) {
        $result = forms([[200, avatarDocument()]], $log)->profile($current, ['email' => 'ada@example.org', 'about' => 'Hello', 'languages' => '']);

        expect($log[0]['url'])->toEndWith('/avatars/u1')
            ->and($log[0]['body']['data']['attributes'])->toBe(['about' => 'Hello'])
            ->and($result['email'])->toBeNull();
    });

    test('a new email waits for the link mailed to it', function () use ($current) {
        $result = forms([[200, avatarDocument() + ['meta' => ['emailConfirmation' => 'sent']]]], $log)->profile($current, ['email' => 'new@example.org', 'about' => 'Hi']);

        expect($log[0]['body']['data']['attributes'])->toBe(['email' => 'new@example.org', 'confirmEmail' => true, 'link' => 'https://site.example.org/confirm?change=1&token={token}'])
            ->and($result['email'])->toBe('new@example.org')
            ->and($result['link'])->toBeNull();
    });

    test('sends the check boxes as lists of names when they changed, none to clear them', function () use ($current) {
        $current += ['wantsList' => ['meet', 'build'], 'skillsList' => ['scripting']];
        $forms = forms([[200, avatarDocument()]], $log);
        $forms->profile($current, ['email' => 'ada@example.org', 'wantsList' => ['build', 'meet'], 'skillsList' => []]);
        $forms->profile($current, ['email' => 'ada@example.org', 'wantsList' => ['wantslist-build' => 'build', 'wantslist-meet' => 'meet'], 'skillsList' => ['scripting']]);

        expect($log)->toHaveCount(1)
            ->and($log[0]['body']['data']['attributes'])->toBe(['skillsList' => []]);
    });

    test('sends "show in search" when it changed', function () use ($current) {
        $forms = forms([[200, avatarDocument()]], $log);
        $forms->profile($current + ['published' => false], ['email' => 'ada@example.org', 'published' => true]);
        $forms->profile($current + ['published' => true], ['email' => 'ada@example.org', 'published' => true]);

        expect($log)->toHaveCount(1)->and($log[0]['body']['data']['attributes'])->toBe(['published' => true]);
    });

    test('keeps the languages as the viewer does, whatever the separators typed', function () use ($current) {
        forms([[200, avatarDocument()]], $log)->profile($current, ['email' => 'ada@example.org', 'languages' => 'Français,English ; Deutsch,']);

        expect($log[0]['body']['data']['attributes'])->toBe(['languages' => 'Français, English, Deutsch']);
    });

    test('asks nothing when nothing changed', function () use ($current) {
        forms([], $log)->profile($current, ['email' => 'ada@example.org', 'about' => 'Hi']);

        expect($log)->toBe([]);
    });

    test('a request that mails a token gets the page that takes it, and mails nothing on a test site', function () {
        expect(forms([])->tokenAttributes('reset'))->toBe(['link' => 'https://site.example.org/reset?token={token}'])
            ->and(forms([], config: ['send_mail' => false])->tokenAttributes('reset'))->toBe(['link' => 'https://site.example.org/reset?token={token}', 'send' => false]);
    });

    test('a manager changes the profile, the email at once (cleared too), and the role only when another one is picked (the engine knows the roles)', function () {
        $edited = ['uuid' => 'u1', 'name' => 'Ada Love', 'email' => 'ada@example.org', 'about' => '', 'role' => 'resident', 'level' => 5];
        forms([[200, avatarDocument()]], $log)->edit($edited, ['role' => 'resident', 'email' => 'new@example.org', 'about' => 'Hi']);
        forms([[200, avatarDocument()]], $log2)->edit($edited, ['role' => 'liaison', 'email' => 'ada@example.org']);
        $forms3 = forms([[422, problem(422, 'unknown role', 'role-unknown')]], $log3);
        $emperor = formError(fn () => $forms3->edit($edited, ['role' => 'emperor', 'email' => 'ada@example.org']));

        $model = ['uuid' => 'm1', 'name' => 'Default Ruth', 'email' => '', 'role' => 'resident'];
        forms([[200, avatarDocument()]], $log6)->edit($model, ['role' => 'resident', 'email' => '', 'about' => 'A model']);
        forms([[200, avatarDocument()]], $log4)->edit($edited, ['role' => 'resident', 'email' => 'ada@example.org', 'password' => 'secret12', 'password_confirm' => 'secret12']);
        forms([[200, avatarDocument()]], $log7)->edit($edited, ['role' => 'resident', 'email' => '']);
        $forms5 = forms([], $log5);

        expect($log[0]['body']['data']['attributes'])->toBe(['about' => 'Hi', 'email' => 'new@example.org'])
            ->and($log4[0]['body']['data']['attributes'])->toBe(['password' => 'secret12'])
            ->and($log6[0]['body']['data']['attributes'])->toBe(['about' => 'A model'])
            ->and($log7[0]['body']['data']['attributes'])->toBe(['email' => ''])
            ->and(formError(fn () => $forms5->edit($edited, ['email' => 'ada@example.org', 'password' => 'a12345', 'password_confirm' => 'b12345'])))->toBe('w4os.error_password_match')
            ->and($log2[0]['body']['data']['attributes'])->toBe(['role' => 'liaison'])
            ->and($log3[0]['body']['data']['attributes'])->toBe(['role' => 'emperor'])
            ->and($emperor)->toBe('w4os.error_role_unknown');
    });
});

describe('the pages of an account', function () {
    $routes = ['signIn' => '/login', 'register' => '/register', 'forgot' => '/forgot_password'];

    test('lead to each other by the links the engine says: one form a page, the registration only while it is open, the sign-in only when nobody is signed in', function () use ($routes) {
        expect(W4OS\Grav\Site::accountLinks(accountForm('signIn'), ['guest' => true, 'open' => true], $routes))
            ->toBe([['url' => '/register', 'label' => 'w4os.register', 'intro' => null], ['url' => '/forgot_password', 'label' => 'w4os.forgot_title', 'intro' => null]])
            ->and(W4OS\Grav\Site::accountLinks(accountForm('signIn'), ['guest' => true, 'open' => false], ['register' => null] + $routes))
            ->toBe([['url' => '/forgot_password', 'label' => 'w4os.forgot_title', 'intro' => null]])
            ->and(W4OS\Grav\Site::accountLinks(accountForm('register'), ['guest' => true], $routes))->toBe([['url' => '/login', 'label' => 'w4os.log_in', 'intro' => 'w4os.have_avatar']])
            ->and(W4OS\Grav\Site::accountLinks(accountForm('register'), ['guest' => false], $routes))->toBe([])
            ->and(W4OS\Grav\Site::accountLinks(accountForm('forgot'), [], $routes))->toBe([['url' => '/login', 'label' => 'w4os.log_in', 'intro' => null]])
            ->and(W4OS\Grav\Site::accountLinks(accountForm('reset'), [], $routes))->toBe([['url' => '/forgot_password', 'label' => 'w4os.forgot_title', 'intro' => null]]);
        foreach (['register' => 'register', 'forgot' => 'forgot', 'reset' => 'reset', 'login-links' => 'signIn'] as $template => $form) {
            expect((string) file_get_contents(dirname(__DIR__)."/templates/w4os/$template.html.twig"))->toContain("w4os_account_links('$form')")->not->toContain('config.plugins.login.route');
        }
    });

    test('have the sign-in where the site chose it: a page of the site, else the page of the Login plugin', function () {
        expect(W4OS\Grav\Site::loginRoute('', 'https://example.org', '/login'))->toBe('/login')
            ->and(W4OS\Grav\Site::loginRoute('https://example.org/profile', 'https://example.org/', '/login'))->toBe('/profile')
            ->and(W4OS\Grav\Site::loginRoute('/members/', 'https://example.org', '/login'))->toBe('/members')
            // A page of another site is no page of this one
            ->and(W4OS\Grav\Site::loginRoute('https://other.example.org/login', 'https://example.org', '/signin'))->toBe('/signin')
            ->and(W4OS\Grav\Site::SITE_SETTINGS['loginPage'])->toBe('login_page')
            ->and(W4OS\Grav\Site::siteValues(['login_page' => 'https://example.org/profile'])['loginPage'])->toBe('https://example.org/profile');
    });

    test('have the sign-in on the page the engine says when the site chose none: the profile page, as in w4os-wp', function () {
        $form = (new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->siteFormOf();
        $served = W4OS\Grav\Site::servedPages(['profile' => '/profile', 'search' => '/search'], 'https://example.org');

        expect(W4OS\Grav\Site::defaultPage($form, 'loginPage', $served))->toBe('https://example.org/profile')
            ->and(W4OS\Grav\Site::loginRoute(W4OS\Grav\Site::defaultPage($form, 'loginPage', $served), 'https://example.org', '/login'))->toBe('/profile')
            // A site without a profile page: the page of the Login plugin
            ->and(W4OS\Grav\Site::defaultPage($form, 'loginPage', []))->toBe('')
            ->and(W4OS\Grav\Site::defaultPage($form, 'helpersUrl', $served))->toBe('')
            ->and(W4OS\Grav\Site::defaultPage(null, 'loginPage', $served))->toBe('')
            // The visitor gets the sign-in on the profile page itself, as the Login plugin shows it on a protected page
            ->and((string) file_get_contents(dirname(__DIR__).'/w4os.php'))->toContain("\$login = \$this->grav['login']->getPage('login');")
            ->and((string) file_get_contents(dirname(__DIR__).'/w4os.php'))->not->toContain("redirectLangSafe(\$this->grav['config']->get('plugins.login.route'");
    });

    test('have their settings with the avatars: the login page a page of the site to choose, the registration page a page or a custom URL', function () {
        $contract = new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document());
        $pages = ['https://example.org/profile' => 'Avatar profile (/profile)'];
        $site = W4OS\Views\Contract::sections($contract->siteFormOf(), ['avatars']);
        $fields = W4OS\Grav\Items::fields(W4OS\Views\FormView::of($site, ['loginPage' => 'https://example.org/members'], null, true, 250), shown: true, pages: $pages);
        $avatars = W4OS\Grav\Items::fields(W4OS\Views\FormView::of($contract->settingsOf('avatars'), ['registration' => 'open', 'registerPage' => ['way' => '', 'url' => '', 'path' => '', 'base' => '']], null, true, 250), shown: true, pages: $pages);

        expect($fields['loginPage'])->toMatchArray(['type' => 'select', 'label' => 'w4os.site_login_page'])
            // The page chosen before is kept when it is none of the pages now
            ->and($fields['loginPage']['options'])->toBe(['' => '', 'https://example.org/profile' => 'Avatar profile (/profile)', 'https://example.org/members' => 'https://example.org/members'])
            ->and($avatars['registerPage'])->toMatchArray(['type' => 'fieldset', 'classes' => 'w4os-web-address', 'label' => 'w4os.setting_register'])
            // The helpers have no registration page
            ->and(array_keys($avatars['registerPage']['fields']))->toBe(['registerPage.way', 'registerPage.page', 'registerPage.url']);
    });
});

describe('a problem of the engine', function () {
    test('is told by the text the catalog gives its code, the resource it is about named when the catalog has it', function () {
        $error = fn (int $status, array $problem) => forms([])->error(new W4OS\Engine\Client\EngineException($status, (string) ($problem['detail'] ?? 'Problem'), $problem))->key;

        expect($error(404, ['code' => 'not-found', 'resource' => 'avatars', 'detail' => 'There is no avatar called x']))->toBe('w4os.error_not_found_avatar')
            ->and($error(404, ['code' => 'not-found', 'resource' => 'nothing-known']))->toBe('w4os.error_not_found')
            ->and($error(409, ['code' => 'name-taken']))->toBe('w4os.error_name_taken')
            // A code the catalog has no text for: the one of its kind
            ->and($error(500, ['code' => 'something-new']))->toBe('w4os.error_internal_error')
            ->and($error(400, ['code' => 'something-new']))->toBe('w4os.error_invalid_request')
            // The plugin keeps no list of the codes of its own
            ->and(defined(W4OS\Grav\Forms::class.'::CODES'))->toBeFalse();
    });
});
