<?php

namespace Grav\Plugin;

use Grav\Common\Plugin;
use Grav\Common\Utils;
use Grav\Events\PluginsLoadedEvent;
use Grav\Plugin\Login\Events\UserLoginEvent;
use RocketTheme\Toolbox\Event\Event;
use W4OS\Grav\Backdrop;
use W4OS\Views\Blocks;
use W4OS\Engine\Client\EngineException;
use W4OS\Views\Failure;
use W4OS\Grav\FormError;
use W4OS\Grav\Forms;
use W4OS\Grav\Items;
use W4OS\Views\Lists;
use W4OS\Grav\Posts;
use W4OS\Grav\RememberTokens;
use W4OS\Grav\SessionCookies;
use W4OS\Grav\Site;

// The libraries of the plugin first: the client of the engine (its package) and the view models (w4os-views) its classes use
is_file(__DIR__.'/vendor/autoload.php') && require_once __DIR__.'/vendor/autoload.php';
require_once __DIR__.'/classes/FormError.php';
require_once __DIR__.'/classes/Forms.php';
require_once __DIR__.'/classes/Items.php';
require_once __DIR__.'/classes/Bundled.php';
require_once __DIR__.'/classes/Site.php';

/**
 * The website of an OpenSimulator grid, as a thin bridge to the engine API: avatars register (with a model, confirming their
 * email), sign in with the Login plugin, manage their account, find a new password; the managers of the grid manage the avatars;
 * the pages show the blocks of the helpers.
 *
 *   Markdown (shortcode-core)   [grid-status]   [avatar-profile name="First.Last"]
 *   Twig                        w4os_block('grid-status')      w4os_block('profile', {name: 'First.Last'})
 */
class W4osPlugin extends Plugin
{
    /** The forms of the account of a visitor the engine describes (x-account), by the name of their form on the pages of the plugin. */
    private const ACCOUNT_FORMS = ['w4os-register' => 'register', 'w4os-forgot' => 'forgot', 'w4os-reset' => 'reset', 'w4os-resend' => 'resend'];

    private ?Site $site = null;

    /** The avatar signed in, read once per request (the account page). */
    private static ?array $current = null;

    /** Why the avatar signed in could not be read (current()), null when it was. */
    private static ?FormError $currentError = null;

    /** The avatar of the profile page shown, once found. */
    private ?array $profiled = null;

    /** @var array<string,string> the blocks of the helpers the page could not read, and why */
    private array $blockFailures = [];

    /** @var array<string,string> the blocks of the helpers the page shows, by their marker (block()) */
    private array $blocksShown = [];

    /** The page of an earlier version laid out by the splash template of the plugin (now the theme's default page, onPageInitialized). */
    private $splash = null;

    public static function getSubscribedEvents(): array
    {
        return [
            // Before Grav starts the session
            PluginsLoadedEvent::class => ['onPluginsLoaded', 0],
            // Before the Login plugin signs a visitor in by "remember me" (from priority 10000)
            'onPluginsInitialized' => [['rememberTokens', 10001], ['onPluginsInitialized', 0]],
            'onUserLoginGuest' => ['onUserLoginGuest', 0],
            // Before the accounts of the site (priority 0), as the LDAP plugin of the Login plugin does
            'onUserLoginAuthenticate' => ['onUserLoginAuthenticate', 1000],
            // Before the Login plugin, which says a form without its token as a success
            'onTask.login.login' => ['onTaskLogin', 10],
            // Before the Login plugin's own authorization (priority 0): a session back by its remember-me token
            'onUserLoginAuthorize' => ['onUserLoginAuthorize', 1000],
            'onAdminSave' => ['onAdminSave', 0],
            // Grav's admin (admin2, through the API plugin): a way back to the admin of the grid
            'onApiSidebarItems' => ['onApiSidebarItems', 0],
            'onApiPluginPageInfo' => ['onApiPluginPageInfo', 0],
        ];
    }

    /** The entry of the plugin in the sidebar of admin2, for whom has Grav's admin rights (the admins of the grid, Site::gravAdmin()). */
    public function onApiSidebarItems(Event $event): void
    {
        $items = (array) $event['items'];
        $items[] = ['id' => 'w4os', 'plugin' => 'w4os', 'label' => $this->site()->translate('w4os.admin_admin2_menu'), 'icon' => 'fa-earth-europe', 'route' => '/plugin/w4os', 'priority' => 100, 'authorize' => ['api.super', 'admin.super']];
        $event['items'] = $items;
    }

    /**
     * Its page in admin2 (admin-next/pages/w4os.js): it leads at once to the settings of the site in the admin of the grid (`url`), as
     * admin2 links the entries of its sidebar under its own address only.
     */
    public function onApiPluginPageInfo(Event $event): void
    {
        if ($event['plugin'] !== 'w4os') {
            return;
        }
        $site = $this->site();
        $event['definition'] = [
            'id' => 'w4os', 'plugin' => 'w4os', 'title' => $site->translate('w4os.admin_admin2_menu'), 'icon' => 'fa-earth-europe', 'page_type' => 'component',
            'url' => $site->path('settings', true), 'label' => $site->translate('w4os.admin_site_settings'),
        ];
    }

    /** The "remember me" tokens of the Login plugin, with the requests a browser sends at once (RememberTokens). */
    public function rememberTokens(): void
    {
        if (! isset($this->grav['login']) || $this->isAdmin()) {
            return;
        }
        require_once __DIR__.'/classes/RememberTokens.php';
        $timeout = (int) $this->config->get('plugins.login.rememberme.timeout');
        $this->grav['login']->rememberMe()->setStorage(new RememberTokens('user-data://rememberme', $timeout));
    }

    /** A stolen "remember me" cookie: the browser lands on the sign-in page, told why, its cookie gone. */
    public function onUserLoginGuest(): void
    {
        $rememberMe = $this->grav['login']->rememberMe();
        $storage = $rememberMe->getStorage();
        if (! $storage instanceof RememberTokens || ! $storage->stolen()) {
            return;
        }
        $rememberMe->clearCookie(false);
        $this->grav['messages']->add($this->grav['language']->translate('PLUGIN_LOGIN.REMEMBER_ME_STOLEN_COOKIE'), 'error');
        $route = (string) $this->grav['login']->getRoute('login');
        if ($route !== '' && $this->grav['uri']->path() !== '/'.trim($route, '/')) {
            $this->grav->redirectLangSafe($route, 303);
        }
    }

    public function onPluginsInitialized(): void
    {
        if ($this->isAdmin()) {
            return;
        }
        // The pictures of the grid (its web assets, under the helpers' address by default) and the tiles of its map, served by the engine
        if ($answer = $this->site()->asset($this->grav['uri']->path()) ?? $this->site()->mapTile($this->grav['uri']->path())) {
            [$status, $body, $headers] = $answer;
            http_response_code($status);
            foreach ($headers as $name => $value) {
                header("$name: $value");
            }
            echo $body;
            exit;
        }
        // The helpers of the grid (viewers, simulators), when the site serves them
        if ($this->site()->helpers($this->grav['uri']->path())) {
            exit;
        }
        $this->enable([
            'onThemeInitialized' => ['onThemeInitialized', 0],
            'onTwigTemplatePaths' => ['onTwigTemplatePaths', 0],
            'onTwigLoader' => ['onTwigLoader', 0],
            'onTwigInitialized' => ['onTwigInitialized', 0],
            // Last, once the others set their variables: the text of a page with blocks rendered before the theme shows its messages
            'onTwigSiteVariables' => [['onTwigSiteVariables', 0], ['onTwigSiteVariablesLast', -1000]],
            'onShortcodeHandlers' => ['onShortcodeHandlers', 0],
            // Before the Login plugin, whose forgot-password route is the one of this plugin
            'onPagesInitialized' => ['onPagesInitialized', 10],
            'onPageInitialized' => ['onPageInitialized', 0],
            'onFormInitialized' => ['onFormInitialized', 0],
            'onFormProcessed' => ['onFormProcessed', 0],
            'onPageContentProcessed' => ['onPageContentProcessed', 0],
            'onOutputGenerated' => ['onOutputGenerated', 0],
            'onShutdown' => ['onShutdown', 0],
        ]);
    }

    /**
     * The messages given while the page rendered (the notices of the blocks of the helpers) at the marker of the plugin's pages, at
     * the start of their content (`<!-- w4os:messages -->`), the ones the theme showed before being gone.
     */
    public function onOutputGenerated(): void
    {
        // The blocks of the helpers in the page, all asked at once
        $output = $this->withBlocks((string) $this->grav->output);
        $this->grav->output = $output;
        // The sign-in page: "remember me" checked, the links to register and to a lost password under the form
        if (in_array($this->grav['uri']->path(), [$this->grav['config']->get('plugins.login.route', '/login'), $this->site()->signInRoute()], true) && ! ($this->grav['user']->authenticated ?? false)) {
            $output = Site::rememberChecked($output);
            ! str_contains($output, 'w4os-login-links') && ! ($this->grav['user']->authenticated ?? false)
                && $output = Site::withLoginLinks($output, $this->grav['twig']->processTemplate('w4os/login-links.html.twig'));
            $this->grav->output = $output;
        }
        // The blocks of the helpers the page could not show, said with the other messages
        $this->blockFailures === [] || $this->blockNotices();
        // What the engine has to tell a manager on every admin page (the grid to restart...), with the other messages
        str_contains($output, '<!-- w4os:admin-messages -->') && $this->adminNotices();
        // The admin pages: the plugin's alerts; the others: the theme's messages, else the plugin's own
        $twig = $this->grav['twig'];
        foreach (['<!-- w4os:admin-messages -->' => 'w4os/admin-messages.html.twig', '<!-- w4os:messages -->' => null] as $marker => $template) {
            if (! str_contains($output, $marker)) {
                continue;
            }
            $template ??= $twig->twig()->getLoader()->exists('partials/messages.html.twig') ? 'partials/messages.html.twig' : 'w4os/messages.html.twig';
            $messages = $this->grav['messages']->all() ? $twig->processTemplate($template) : '';
            $this->grav->output = $output = str_replace($marker, $messages, $output);
        }
    }

    /**
     * The notices every admin page shows, as the engine gives them now (x-admin.notices: the grid to restart when it does not
     * say what its config says), added to the messages of the page in the language of the visitor; none from an engine that has
     * none, or that cannot be asked.
     */
    private function adminNotices(): void
    {
        $site = $this->site();
        foreach ($this->lastingNotices() as $notice) {
            // What it asks, done from the notice where the engine can (Restart now), the command under it as the other way
            $button = Site::noticeButton($notice, $site->level(), Utils::getNonce('w4os-notice'), fn (string $key) => $site->translate($key));
            $this->grav['messages']->add(\W4OS\Views\Notice::html($site->notice($notice)).$button, $notice['level']);
        }
    }

    /**
     * The notices every admin page shows, as the engine gives them now (x-admin.notices, Notice::listed()); none for a visitor who
     * is no manager, from an engine that has none, or that cannot be asked.
     *
     * @return list<array<string,mixed>>
     */
    private function lastingNotices(): array
    {
        $site = $this->site();
        $asked = $site->openApi()->adminOf()['notices'] ?? null;
        if (! is_array($asked) || ! $site->isManager()) {
            return [];
        }
        try {
            return \W4OS\Views\Notice::listed($site->engine()->call($asked['method'], $asked['path']));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * What a notice of every admin page asks, done (its action: the restart of an instance): the notice as the engine gives it
     * now, found by its code, never an operation posted; for a manager whose level may; said, then the page again.
     *
     * @param array<string,mixed> $post
     */
    private function noticeAction(array $post): void
    {
        $site = $this->site();
        $asked = $site->openApi()->adminOf()['notices'] ?? null;
        if (! Utils::verifyNonce((string) ($post['nonce'] ?? ''), 'w4os-notice') || ! is_array($asked) || ! $site->isManager()) {
            $this->grav['messages']->add($site->translate('w4os.error_nonce'), 'error');

            return;
        }
        try {
            $notices = array_column(\W4OS\Views\Notice::listed($site->engine()->call($asked['method'], $asked['path'])), null, 'code');
            $code = (string) ($post['w4os_notice'] ?? '');
            // A notice of every page as the engine gives it now, else a reminder of the last save shown with its button
            $kept = (array) ($this->grav['session']->w4os_reminders ?? []);
            $action = $notices[$code]['action'] ?? $kept[$code] ?? null;
            unset($kept[$code]);
            $this->grav['session']->w4os_reminders = $kept;
            // The way chosen among the ones it offers, its default otherwise
            $request = is_array($action) && \W4OS\Views\Notice::allows($action, $site->level()) ? \W4OS\Views\Notice::request($action, isset($post['w4os_choice']) ? (string) $post['w4os_choice'] : null) : null;
            $request === null && throw new FormError('w4os.error_invalid_request');
            $site->engine()->call($request['method'], $request['path'], $request['data'], [], false);
            $this->done('w4os.'.\W4OS\Views\Done::key('restart'), $this->grav['uri']->path(), [(string) $action['name']]);
        } catch (EngineException $e) {
            $this->grav['messages']->add(\W4OS\Views\Notice::html($this->failureText($e, 'restart')), 'error');
        } catch (FormError $e) {
            $this->grav['messages']->add(\W4OS\Views\Notice::html($this->errorText($e)), 'error');
        }
    }

    /**
     * Once the page is sent: the blocks of the helpers past their time read again, what the engine the plugin bundles left for after
     * its answer (a health checked again after a change of the settings).
     */
    public function onShutdown(): void
    {
        $this->site?->refreshBlocks();
        $this->site?->finishEngine();
    }

    /**
     * The name (First Last) or the email of an avatar and its password, checked by the engine. A refusal lets the accounts of the
     * site try (an administrator of the site who is no avatar).
     */
    public function onUserLoginAuthenticate(UserLoginEvent $event): void
    {
        $credentials = $event->getCredentials();
        $login = trim((string) ($credentials['username'] ?? ''));
        $password = (string) ($credentials['password'] ?? '');
        if ($login === '' || $password === '' || ! $this->site()->engine()->ready()) {
            return;
        }
        try {
            $avatar = $this->site()->forms()->signIn($login, $password);
        } catch (FormError $e) {
            // A wrong name or password: the accounts of the site try, and the Login plugin says it failed, without a reason
            if ($e->key === 'w4os.error_sign_in_refused') {
                return;
            }
            // One message: the failure, then its reason; the engine that cannot be asked said to the visitor as the grid unreachable,
            // its reason in the log (Health and the dashboard say it to a manager)
            $trouble = $this->troubleText($e, true);
            $event->setMessage(sprintf(
                '<strong>%s</strong><br>%s',
                htmlspecialchars($this->site()->translate('w4os.'.($this->accountForm('signIn')['failed'] ?? 'sign_in_failed'))),
                \W4OS\Views\Notice::html($trouble === null ? $this->errorText($e) : Failure::line(Failure::of($e), 'engine')),
            ), 'error');
            $trouble === null
                ? $this->grav['log']->info('w4os: sign-in of '.$login.': '.$e->getMessage())
                : $this->grav['log']->error('w4os: sign-in of '.$login.' impossible: '.str_replace("\n", ' — ', $trouble).' ('.$e->getMessage().')');
            // The avatar exists and is refused: no other account signs in with its name
            if (in_array($e->key, Site::REFUSED, true)) {
                $event->setStatus(UserLoginEvent::AUTHENTICATION_FAILURE);
                $event->stopPropagation();
            }

            return;
        }
        // The Login plugin counts every attempt under the name as typed and clears them under the account's (the avatar's slug):
        // cleared here under the name typed, else five sign-ins in a row lock the avatar out
        $this->grav['login']->resetLoginRateLimit($this->grav['login']->rateLimitName((string) ($credentials['username'] ?? ''), $event->getUser()));
        $event->setUser($this->site()->user($avatar));
        $event->setStatus($event::AUTHENTICATION_SUCCESS);
        // The avatar lands on its profile, unless the sign-in was asked by a page it goes back to (Site::landing())
        $session = $this->grav['session'];
        $asked = $session->w4os_after_login ?? null;
        unset($session->w4os_after_login);
        $onLoginPage = in_array($this->grav['uri']->path(), ['/'.trim((string) $this->grav['config']->get('plugins.login.route', '/login'), '/'), $this->site()->signInRoute()], true);
        $event->setRedirect(Site::landing($asked, $onLoginPage, $session->redirect_after_login ?? null, $this->site()->profilePage((string) $avatar['name'])));
        $event->stopPropagation();
    }

    /**
     * A browser that sends the cookie of the session more than once (an older one of other attributes, a domain or a path, which
     * a cookie of the site never replaces, sent first, where PHP takes it): the session the site keeps is the one read, the other
     * cookies of that name expired with the answer, so the browser keeps one. Nothing for a single cookie, nor for other cookies.
     */
    public function onPluginsLoaded(): void
    {
        if (\PHP_SAPI === 'cli') {
            return;
        }
        // The session of the site at every address of its host, the pages it serves outside its base too, found by its name alone
        // (a hash of the root of the site: another site of the host has its own); a setting of the site's own wins
        $this->config->get('system.session.path') === null && $this->config->set('system.session.path', '/');
        // The language chosen in the cookie every application of the suite reads (oli-langswitcher), unless the site names another
        in_array($this->config->get('plugins.oli-langswitcher.cookie'), [null, 'oli_lang'], true) && $this->config->set('plugins.oli-langswitcher.cookie', 'w4os_lang');
        $settled = SessionCookies::settle($this->sessionNames(), (string) ($_SERVER['HTTP_COOKIE'] ?? ''),
            strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))),
            (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH),
            SessionCookies::files((array) $this->config->get('system.session.options', []), GRAV_ROOT));
        foreach ($settled as $name => $live) {
            $this->grav['log']->info("w4os: the cookie $name sent more than once (an older one of other attributes): ".($live === null ? 'a new session' : 'the session of the site kept').', the others expired');
        }
    }

    /**
     * The names of the cookies of the sessions of this site, the site's and the admin's, as Grav makes them (SessionServiceProvider):
     * its `system.session.name`, then a hash of its root (or of its salt).
     *
     * @return list<string>
     */
    private function sessionNames(): array
    {
        $raw = (string) $this->config->get('system.session.name', 'grav-site');
        $prefix = method_exists(\Grav\Common\Service\SessionServiceProvider::class, 'resolveSessionPrefix')
            ? \Grav\Common\Service\SessionServiceProvider::resolveSessionPrefix($this->grav['inflector'], $raw)
            : (string) $this->grav['inflector']->hyphenize($raw);
        $unique = match (true) {
            $this->config->get('system.session.uniqueness', 'path') === 'path' => substr(md5(GRAV_ROOT), 0, 7),
            method_exists(\Grav\Common\Security::class, 'getNonceKey') => md5(\Grav\Common\Security::getNonceKey()),
            default => md5((string) $this->config->get('security.salt')),
        };

        return [$prefix.'-'.$unique, $prefix.'-'.$unique.'-admin'];
    }

    /**
     * A sign-in form that comes back without the token of its session (its page older than the session, or the sessions of the site
     * not kept): said as the error it is, the form shown again, why in the log. The Login plugin would say "Access denied" as a
     * success (info).
     */
    public function onTaskLogin(Event $event): void
    {
        if (Utils::verifyNonce((string) ($_POST['login-form-nonce'] ?? ''), 'login-form')) {
            return;
        }
        $this->grav['messages']->add(htmlspecialchars($this->site()->translate('w4os.site_sign_in_expired')), 'error');
        $this->grav['log']->warning('w4os: a sign-in form came back without the token of its session: its page was older than the session, or the sessions are not kept (the folder of system.session.options.save_path, writable by the web user?)');
        $event->stopPropagation();
    }

    /**
     * What keeps the site from working with the engine (Site::trouble()), with what to do: in the language of the page, or in English
     * for the log; null for any other failure.
     */
    private function troubleText(\Throwable $e, bool $english = false): ?string
    {
        $key = Site::trouble($e);
        if ($key === null) {
            return null;
        }
        $vars = [$this->site()->engine()->address()];
        $text = $english ? (string) $this->grav['language']->translate(array_merge([$key], $vars), ['en']) : $this->site()->translate($key, $vars);

        return Failure::line(Failure::of($e), 'engine')."\n".$text;
    }

    /**
     * A session that comes back by its remember-me token (the Login plugin, `remember_me_login`): the avatar as the engine has it
     * now, its level and its access with it (the admin pages, each action). A banned, disabled or deleted avatar is refused and its
     * tokens dropped; an engine that cannot be asked refuses this time and keeps them.
     */
    public function onUserLoginAuthorize(UserLoginEvent $event): void
    {
        $user = $event->getUser();
        $uuid = (string) (((array) $user->get('w4os', []))['uuid'] ?? '');
        if (! $event->getOption('remember_me_login') || $uuid === '') {
            return;
        }
        $gone = false;
        try {
            $avatar = $this->site()->forms()->avatar($uuid);
        } catch (FormError $e) {
            $avatar = null;
            $gone = $e->key === 'w4os.error_not_found';
        }
        if (! Site::resumes($avatar)) {
            if ($avatar !== null || $gone) {
                $remember = $this->grav['login']->rememberMe();
                $remember->clearCookie();
                $remember->getStorage()->cleanAllTriplets((string) $user->username);
            }
            $event->setStatus($event::AUTHORIZATION_DENIED);
            $event->stopPropagation();

            return;
        }
        // The user the Login plugin signed in, updated in place: it keeps its state (authenticated)
        $this->site()->user($avatar, $user);
    }

    /** The API key and the password of the database typed on the settings page are kept out of the configuration (and of git). */
    public function onAdminSave(Event $event): void
    {
        $object = $event['object'] ?? null;
        $file = is_object($object) && method_exists($object, 'file') ? $object->file() : null;
        if (! $file || ! str_ends_with(str_replace('\\', '/', (string) $file->filename()), '/plugins/w4os.yaml')) {
            return;
        }
        $key = trim((string) $object->get('api_key', ''));
        $key === '' || $this->site()->saveApiKey($key);
        $object->undef('api_key');
        $password = (string) $object->get('bundled.database.password', '');
        $password === '' || $this->site()->saveDatabasePassword($password);
        $object->undef('bundled.database.password');
        // A remote engine is reached at its own address only
        if ($object->get('engine', 'remote') !== 'bundled' && Site::apiUrl((array) $object->toArray()) === '') {
            $text = \W4OS\Views\Notice::html($this->site()->translate('w4os.admin_api_url_missing'));
            isset($this->grav['admin']) ? $this->grav['admin']->setMessage($text, 'warning') : $this->grav['messages']->add($text, 'warning');
        }
    }

    /** Templates of the plugin come last, so a theme can override them. */
    /**
     * The settings the plugin gives the active theme (the leftovers of a demo out), then the brand of the site, whatever the theme,
     * and in Grav's admins (written only when it changed).
     */
    public function onThemeInitialized(): void
    {
        try {
            $this->site()->applyThemeFixes();
        } catch (\Throwable $e) {
            $this->grav['log']->warning('w4os: the settings of the theme not given: '.$e->getMessage());
        }
        $this->site()->applyBrand();
        try {
            $this->site()->syncAdminBrand();
        } catch (\Throwable $e) {
            $this->grav['log']->warning('w4os: the brand of the site not given to Grav\'s admins: '.$e->getMessage());
        }
    }

    public function onTwigTemplatePaths(): void
    {
        $this->grav['twig']->twig_paths[] = __DIR__.'/templates';
    }

    /** The templates of the plugin also as @w4os, for a theme that extends one of them rather than copying it. */
    public function onTwigLoader(): void
    {
        $this->grav['twig']->addPath(__DIR__.'/templates', 'w4os');
    }

    public function onTwigInitialized(): void
    {
        $twig = $this->grav['twig']->twig();
        $twig->addFunction(new \Twig\TwigFunction('w4os_block', fn (string $name, array $args = []) => $this->block($name, $args), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_models', fn () => $this->site()->models()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_avatar', fn () => self::current()));
        // Why the avatar signed in could not be read, as a failure says it (errorText())
        $twig->addFunction(new \Twig\TwigFunction('w4os_avatar_failure', fn () => self::current() === null && self::$currentError !== null ? $this->errorText(self::$currentError, 'account') : null));
        $twig->addFunction(new \Twig\TwigFunction('w4os_list', fn (array $options) => $this->listing($options)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_item', fn () => $this->item()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_avatar_of', fn (string $uuid) => $this->avatarOf($uuid)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_count', fn (string $key, int $n) => $this->site()->count($key, $n)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_route', fn (string $type) => $this->site()->routes()[$type] ?? null));
        // The menu of the visitor as the engine says it (x-menu, Site::userMenu()), for the top bar of a theme (w4os/user-menu.html.twig)
        $twig->addFunction(new \Twig\TwigFunction('w4os_user_menu', fn () => $this->site()->userMenu()));
        // The links of the page of a form of an account to the other forms, as the engine says them (x-account)
        $twig->addFunction(new \Twig\TwigFunction('w4os_account_links', fn (string $form) => $this->accountLinks($form)));
        // A form of an account as the engine describes it (x-account), with what its page is missing of what its address gives
        $twig->addFunction(new \Twig\TwigFunction('w4os_account', fn (string $form, array $given = []) => ($described = $this->accountForm($form)) === null ? []
            : $described + ['missing' => \W4OS\Views\AccountForm::missing($described, $given)]));
        // A link of the site for the page shown: its base, the language of the visitor, never a prefix twice (the engine's Url::build())
        $twig->addFunction(new \Twig\TwigFunction('w4os_url', fn (?string $target, array $args = []) => $this->site()->links()->build((string) $target, $args)));
        // A link of the site by its kind (plain, more, button, primary: W4OS\Views\Link), its address built for the page shown
        $twig->addFunction(new \Twig\TwigFunction('w4os_link', fn (?string $target, string $text, string $kind = 'plain', array $args = [], string $class = '') => \W4OS\Views\Link::to($this->site()->links(), (string) $target, $text, $kind, $args, $class, Site::BUTTONS), ['is_safe' => ['html']]));
        // A link to an address built already (another grid, a viewer), by its kind (W4OS\Views\Link)
        $twig->addFunction(new \Twig\TwigFunction('w4os_anchor', fn (string $href, string $text, string $kind = 'plain', string $class = '') => \W4OS\Views\Link::html($href, $text, $kind, $class, Site::BUTTONS), ['is_safe' => ['html']]));
        // The visit of the grid from another one (w4os/hypergrid-visit.html.twig), null when it is not reachable by hypergrid
        $twig->addFunction(new \Twig\TwigFunction('w4os_hypergrid', fn () => $this->site()->hypergrid()));
        // A text a site gives a block (Markdown, inline HTML), as the text of a page, its links in the language of the visitor
        // A text of the engine with its lines (an error, a notice): each on its own, a command as code (w4os-views' Notice)
        $twig->addFilter(new \Twig\TwigFilter('w4os_notice', fn (?string $text, bool $continued = false) => \W4OS\Views\Notice::html((string) $text, $continued), ['is_safe' => ['html']]));
        $twig->addFilter(new \Twig\TwigFilter('w4os_text', fn (?string $text, bool $more = false) => $this->site()->text($text, $more), ['is_safe' => ['html']]));
        // The grid added to a viewer (w4os/add-grid.html.twig) and the Connect block (w4os/getting-started.html.twig)
        $twig->addFunction(new \Twig\TwigFunction('w4os_add_grid', fn () => $this->site()->addGrid()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_login_uri', fn () => $this->site()->loginUri()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_grid_name', fn () => $this->site()->gridName()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_login_link', fn () => Site::loginLink($this->site()->loginUri())));
        // The news page of the site (/news), whose last posts the home page shows; null when the site has none
        $twig->addFunction(new \Twig\TwigFunction('w4os_home_news', fn () => $this->grav['pages']->find(Site::NEWS_ROUTE)));
        // Its steps from the avatar signed in: logged in-world once when it has a last visit, unknown when the engine does not say
        $twig->addFunction(new \Twig\TwigFunction('w4os_start_steps', function () {
            $avatar = self::current() ?? [];

            return \W4OS\Views\StartSteps::of($avatar !== [], array_key_exists('lastSeen', $avatar) ? $avatar['lastSeen'] !== null : null, $this->site()->registrationOpen());
        }));
        $twig->addFunction(new \Twig\TwigFunction('w4os_logout_route', fn () => Site::logoutRoute($this->site()->routes())));
        $twig->addFunction(new \Twig\TwigFunction('w4os_is_manager', fn () => $this->site()->isManager()));
        // The classes of an icon of the engine: Tabler Icons, or the setting icons
        $twig->addFunction(new \Twig\TwigFunction('w4os_icon', fn (string $icon) => \W4OS\Grav\Assets::icon((array) $this->config->get('plugins.w4os.icons', []), $icon)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_can', fn (string $type, string $what = 'change') => $this->site()->can($type, $what)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_is_viewer', fn () => $this->site()->isViewer()));
        // The layer of the styles of the client: web (a browser) or viewer (Site::layer())
        $twig->addFunction(new \Twig\TwigFunction('w4os_layer', fn () => Site::layer($this->site()->client())));
        $twig->addFunction(new \Twig\TwigFunction('w4os_page_args', fn () => $this->pageArgs()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_slogan', fn () => $this->site()->slogan()));
        // The fields of the settings of the site for the active theme, again before the form shows (settingsFields())
        $twig->addFunction(new \Twig\TwigFunction('w4os_settings_fields', fn ($form) => $form === null ? null : $this->settingsFields($form)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_admin_menu', fn () => $this->site()->adminMenu()));
        // The identity of the site for its admin pages (their layout, w4os-admin.html.twig)
        $twig->addFunction(new \Twig\TwigFunction('w4os_brand', fn () => $this->site()->brand()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_admin_css', fn (string $html) => Site::adminCss($html)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_health', fn () => $this->health()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_health_problems', fn () => $this->healthProblems()));
        // "3 errors, 5 warnings", or no problem
        $twig->addFunction(new \Twig\TwigFunction('w4os_health_counts', fn (int $errors, int $warnings) => Site::healthCounts($errors, $warnings, fn (string $key, int $count) => $this->site()->translate($key, [$count]))));
        // A cell of a row of the health, its lines drawn by the rule every site and the command line say them by
        $twig->addFunction(new \Twig\TwigFunction('w4os_health_cell', fn (array $lines) => \W4OS\Views\HealthReport::cellHtml($lines,
            fn (string $key, array $vars = []) => ($text = $this->site()->translate('w4os.'.$key, $vars)) === 'w4os.'.$key ? $key : $text), ['is_safe' => ['html']]));
        // "6 configuration issues detected, see Diagnostics page.", the page a link
        $twig->addFunction(new \Twig\TwigFunction('w4os_health_issues', fn (int $errors, int $warnings, string $url) => \W4OS\Views\HealthReport::issuesHtml($errors, $warnings,
            fn (string $key, array $vars = []) => $this->site()->translate('w4os.'.$key, $vars), $url, 'alert-link'), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_models_rule', fn () => $this->modelsRule()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_service', fn () => $this->service()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_area', function ($m2) {
            [$unit, $number] = Site::areaText((float) $m2, $this->language());

            return $this->site()->translate('w4os.'.$unit, [$number]);
        }));
        // A number in the language of the page (Intl)
        $twig->addFunction(new \Twig\TwigFunction('w4os_number', fn ($value, int $decimals = 2) => Site::number((float) $value, $this->language(), $decimals)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_create', fn (string $type) => $this->site()->createLink($type)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_shortcodes', fn () => Site::shortcodeList($this->site()->openApi()->shortcodesOf())));
        $twig->addFunction(new \Twig\TwigFunction('w4os_creation', fn () => $this->creation()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_profile_page', fn (?string $name = null) => $this->site()->profilePage($name)));
        $twig->addFilter(new \Twig\TwigFilter('w4os_date', fn (int|string|null $value, string $style = 'date') => \W4OS\Views\Dates::format($value, (string) ($this->grav['language']->getLanguage() ?: $this->grav['language']->getDefault() ?: 'en'), $style)));
        // A time of the admin, told again by the browser in its own time (js/dates.js); its zone after it on its own, once for a list
        $twig->addFunction(new \Twig\TwigFunction('w4os_time', fn (int|string|null $value, string $style = 'list', bool $zoned = false) => Site::timeTag($value, (string) ($this->grav['language']->getLanguage() ?: $this->grav['language']->getDefault() ?: 'en'), $style, null, $zoned), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_zone', fn () => Site::zoneTag(), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_dashboard', fn () => $this->dashboard()));
        // The pages of the grid the site serves the engine was not told yet, for a manager who can announce them (Site::pendingPages())
        $twig->addFunction(new \Twig\TwigFunction('w4os_pending_pages', fn () => $this->pendingPages()));
        // The view of a list (w4os-views): its actions only for a manager, from their level, never on their own row when it says so;
        // the column and the filter of a filter the page fixes (the grid of the site) left out
        $twig->addFunction(new \Twig\TwigFunction('w4os_list_view', fn (array $list, array $items, array $meta = [], array $query = [], array $links = [], array $fixed = []) => \W4OS\Views\ListView::of(
            $this->site()->isManager() ? $list : ['actions' => []] + $list, $items, $meta, $query, $links, $this->site()->avatar()['uuid'] ?? null, $this->site()->isManager() ? $this->site()->level() : null, $fixed)));
        // The view of the item of a page (w4os_item()): its header and its details (w4os-views ItemView); its actions for a manager
        $twig->addFunction(new \Twig\TwigFunction('w4os_item_view', fn (array $page) => \W4OS\Views\ItemView::of(
            $this->site()->openApi()->listOf((string) $page['type']) ?? ['columns' => []],
            (array) $page['item'],
            (array) ($page['groups'] ?? []),
            $this->site()->isManager() && is_array($page['form'] ?? null) ? \W4OS\Views\Rows::actions($page['form'], (array) $page['item'], $this->site()->avatar()['uuid'] ?? null, $this->site()->level()) : [],
        )));
        // The stream of the profile shown, for its own avatar signed in on the site (not in a viewer): the form that writes a post,
        // the actions of its posts; and the profile of the helpers with them in its stream
        $twig->addFunction(new \Twig\TwigFunction('w4os_posts', fn () => $this->profiled !== null && ! $this->site()->isViewer() && ($this->profiled['uuid'] ?? null) === ($this->site()->avatar()['uuid'] ?? false) ? $this->ownPosts() : null));
        // The page of a profile, the engine's drawn by w4os-views (Site::profileHtml()); for its own avatar, the form of a post and the
        // actions of its posts in its stream
        $twig->addFunction(new \Twig\TwigFunction('w4os_profile', fn (string $compose = '', ?\W4OS\Views\PostsView $view = null, bool $titled = false) => $this->profileHtml($compose, $view, $titled), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_profile_edit_url', fn () => $this->profiled === null ? null : $this->site()->profileEditUrl($this->profiled)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_logo', fn (string $name) => $this->site()->logo($name)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_grid_logo', fn () => $this->site()->gridLogo()));
        $twig->addFunction(new \Twig\TwigFunction('w4os_picture', fn (?string $uuid, ?string $default = null) => $this->site()->picture($uuid, $default)));
        $twig->addFunction(new \Twig\TwigFunction('w4os_has_picture', fn (?string $uuid) => Site::hasPicture($uuid)));
        // A teleport link that fits where it is seen, browser or viewer (Site::tpLink(), W4OS\Views\TeleportLink)
        // The parts of the site drawn by the views, as on every site: the address of a grid to give a viewer, the visit from another
        // grid, the steps of a newcomer (the shortcodes tp-link, hypergrid-visit, getting-started)
        // The line under the name of a row of a list, drawn by the views (its teleport link for a destination)
        $twig->addFunction(new \Twig\TwigFunction('w4os_subtitle', fn (\W4OS\Views\RowView $row) => \W4OS\Views\ListHtml::subtitle($row, Site::cellOptions(fn (string $key, array $vars = []) => $this->site()->translate($key, $vars), $this->language(), $this->pictureTag(...), fn (string $uuid) => $this->avatarOf($uuid), 'list', false, true, $this->site()->client())), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_address', fn (string $uri, string $prefer = 'addgrid', array $only = ['addgrid', 'copy']) => \W4OS\Views\TeleportLink::address($this->site()->place($uri), $uri, $this->site()->client(), $this->site()->texts(), $prefer, array_values(array_map('strval', $only))), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_hypergrid_visit', fn (?string $title = null, string $level = 'h2') => \W4OS\Views\HypergridVisit::html($visit = $this->site()->hypergrid(), $visit === null ? [] : $this->site()->place($visit['address']), $this->site()->client(), $this->site()->texts(), $title, $level), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_start', fn (?string $title = null, string $level = 'h2', string $content = '', string $footer = '') => $this->startHtml($title, $level, $content, $footer), ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('w4os_tp_link', fn (?string $destination, ?string $label = null, ?string $html = null, ?string $prefer = null, ?array $only = null) => $this->site()->tpLink((string) $destination, $label, $html, $prefer, $only), ['is_safe' => ['html']]));
        // A picture of the grid that never shows broken: its picture, else for a person the engine's silhouette, faint (Site::pictureTag());
        // a size of 0, the one its class gives
        $pictureTag = $this->pictureTag(...);
        $twig->addFunction(new \Twig\TwigFunction('w4os_picture_tag', $pictureTag, ['is_safe' => ['html']]));
        // A cell of a list or of an item, drawn by w4os-views as on every site (ListHtml::cell()), its pictures and its times the admin's
        $twig->addFunction(new \Twig\TwigFunction('w4os_cell', fn (array $column, array $item, string $dates = 'list', bool $zoned = false, bool $counted = true) => \W4OS\Views\ListHtml::cell($column, $item,
            Site::cellOptions(fn (string $key, array $vars = []) => $this->site()->translate($key, $vars), $this->language(), $pictureTag, fn (string $uuid) => $this->avatarOf($uuid), $dates, $zoned, $counted, $this->site()->client())), ['is_safe' => ['html']]));
    }

    /**
     * The backdrop of the site on its pages (Backdrop): its style, and for a theme that dresses its pages for it, w4os_backdrop in
     * Twig. An image Grav can't serve never breaks the page.
     */
    private function backdrop(): void
    {
        $page = $this->grav['page'] ?? null;
        $uri = $this->grav['uri'];
        $splash = Backdrop::isSplash((string) $uri->path(), (string) $uri->rootUrl(false), $this->site()->welcomeAddress(), (string) $uri->host());
        if (! Backdrop::shown($page?->template(), $this->grav['twig']->template ?? null, $this->site()->isViewer(), $splash)) {
            return;
        }
        try {
            $css = $this->site()->backdropCss();
        } catch (\Throwable $e) {
            $this->grav['log']->warning('w4os: no backdrop: '.$e->getMessage());
            $css = '';
        }
        $this->grav['twig']->twig_vars['w4os_backdrop'] = $css !== '';
        $css === '' || $this->grav['assets']->addInlineCss($css);
    }

    public function onTwigSiteVariables(): void
    {
        $page = $this->grav['page'] ?? null;
        $site = Site::siteStyles($page?->template(), $page ? ($page->header()->w4os ?? null) : null);
        // The files of the views on every page, of the site and of the admin, always, for its client (Assets::page()): the teleport
        // links' (a link can be anywhere: a menu, the text of a page, a block, a shortcode), the lists with the detail of their item
        // (the results of a search), the style of what the views draw
        $views = \W4OS\Views\Assets::page($this->site()->client());
        foreach ($views['css'] as $file) {
            $this->grav['assets']->addCss('plugin://w4os/vendor/way4os/w4os-views/assets/'.$file);
        }
        foreach ($views['js'] as $file) {
            $this->grav['assets']->addJs('plugin://w4os/vendor/way4os/w4os-views/assets/'.$file, ['group' => 'bottom', 'loading' => 'defer']);
        }
        if ($site) {
            // Its styles: the common ones, then the ones of the client alone (w4os.web.css in a browser, w4os.viewer.css in a viewer)
            if ($this->config->get('plugins.w4os.built_in_css', true)) {
                $this->grav['assets']->addCss('plugin://w4os/css/w4os.css');
                $this->grav['assets']->addCss('plugin://w4os/css/w4os.'.Site::layer($this->site()->client()).'.css');
            }
            // The pages of the admin menu beside it, inside the window (a browser's: a viewer shows no admin menu)
            Site::layer($this->site()->client()) === 'web' && $this->grav['assets']->addJs('plugin://w4os/js/menus.js', ['group' => 'bottom', 'loading' => 'defer']);
            $this->backdrop();
        }
        // The files of the blocks the text of a page shows (its shortcodes), before the theme writes its head
        if ($page !== null && ! $this->sitePage()) {
            foreach (Site::shortcodeBlocks(($page === $this->splash ? '[w4os-home]' : '').$page->rawMarkdown()) as $block) {
                $this->blockFiles($block);
            }
        }
        // The files of the page before the theme writes its head: a theme may write its assets before its content
        if ($this->sitePage()) {
            ($block = (string) ($page->header()->w4os_block ?? '')) === '' || $this->blockFiles($block);
            // The tabs of the Form plugin need jQuery (Grav's collection); js/form-tabs.js makes them keyboard tabs, keeps the tab
            // open in the address, and grows the text areas where the browser cannot
            if ((string) $page->header()->w4os === 'account') {
                $this->grav['assets']->add('jquery', 101);
                $this->grav['assets']->addJs('plugin://w4os/js/form-tabs.js', ['group' => 'bottom', 'loading' => 'defer']);
            }
            in_array((string) $page->header()->w4os, ['profile', 'account'], true) && $this->grav['assets']->addJs('plugin://w4os/js/keep-tab.js', ['group' => 'bottom', 'loading' => 'defer']);
        }
    }

    /**
     * The shortcodes the engine says (`x-shortcodes` of its contract), one by block, by the names of w4os-wp and the other names
     * they were written by: [grid-info], [grid-status], [avatar-profile
     * name="First.Last"], [popular-places max=5 include-hypergrid], [web-search], [new-avatars]...; [login-uri] ([login-uri
     * add-grid] with the button that adds the grid to a viewer), [getting-started title="..." content="..." footer="..."], [hypergrid-visit title="..."], [tp-link destination="..." label="..."], [base_url], [grid-name], [site-title], [site-slogan]. The
     * closing slash is free ([grid-info] or [grid-info /]).
     * [w4os-guest]...[/w4os-guest]: shown only to a visitor with no avatar signed in (the page has `cache_enable: false`)
     * [getting-started] shows the steps of the visitor: the page has `cache_enable: false` too
     * [w4os-register]...[/w4os-register]: shown only while registration is open (the engine's setting of the grid)
     * [w4os-home]...[/w4os-home]: the home page of a grid around the text, its blocks beside it where there is room
     */
    public function onShortcodeHandlers(): void
    {
        $handlers = $this->grav['shortcode']->getHandlers();
        // The shortcodes of the blocks, as the engine says them: what is written in one becomes the arguments of its block by its rule
        foreach ($this->site()->openApi()->shortcodesOf() as $said) {
            foreach (isset($said['block']) ? [$said['name'], ...(array) $said['aliases']] : [] as $name) {
                $handlers->add((string) $name, fn ($shortcode) => $this->block(
                    str_replace('-', '_', (string) $said['block']),
                    \W4OS\Engine\Api\Shortcodes::argumentsOf($said, (array) $shortcode->getParameters())
                ));
            }
        }
        // The shortcodes of a value of the grid, as the engine lists them (`value`): where the site finds each value; [login-uri]
        // the address alone in a text, with its add_grid option the button that adds the grid to a viewer
        $values = [
            'loginUri' => fn (array $args) => ! empty($args['add_grid'])
                ? $this->grav['twig']->processTemplate('w4os/add-grid.html.twig')
                : $this->grav['twig']->processTemplate('w4os/login-uri.html.twig', ['uri' => $this->site()->loginUri()]),
            'gridName' => fn () => htmlspecialchars($this->site()->gridName()),
            'siteUrl' => fn () => htmlspecialchars(rtrim((string) $this->grav['uri']->rootUrl(true), '/')),
        ];
        foreach ($this->site()->openApi()->shortcodesOf() as $said) {
            foreach (isset($said['value'], $values[$said['value']]) ? [$said['name'], ...(array) ($said['aliases'] ?? [])] : [] as $name) {
                $handlers->add((string) $name, fn ($shortcode) => $values[$said['value']](\W4OS\Engine\Api\Shortcodes::argumentsOf($said, (array) $shortcode->getParameters())));
            }
        }
        // [getting-started title="..." content="..." footer="..."]: the Connect block, the next step to do standing out, the texts of
        // the site above and under its steps (templates/w4os/getting-started.html.twig)
        $handlers->add('getting-started', fn ($shortcode) => $this->grav['twig']->processTemplate('w4os/getting-started.html.twig', [
            'start_title' => trim((string) $shortcode->getParameter('title', '')),
            'start_content' => trim((string) $shortcode->getParameter('content', '')),
            'start_footer' => trim((string) $shortcode->getParameter('footer', '')),
        ]));
        // [tp-link destination="host:port:Region/x/y/z" label="..."]: a teleport link that fits where it is seen, browser or viewer
        $handlers->add('tp-link', fn ($shortcode) => $this->site()->tpLink((string) $shortcode->getParameter('destination', ''), ((string) $shortcode->getParameter('label', '')) ?: null));
        // [hypergrid-visit title="..." level=h2]: the visit of the grid for the avatars of other grids, nothing without hypergrid
        $handlers->add('hypergrid-visit', fn ($shortcode) => $this->grav['twig']->processTemplate('w4os/hypergrid-visit.html.twig', [
            'hg_title' => trim((string) $shortcode->getParameter('title', '')),
            'hg_level' => preg_match('/^h[2-6]$/', (string) $shortcode->getParameter('level', '')) === 1 ? (string) $shortcode->getParameter('level') : 'h2',
        ]));
        $handlers->add('site-title', fn () => htmlspecialchars($this->site()->title()));
        $handlers->add('site-slogan', fn () => htmlspecialchars($this->site()->slogan()));
        $handlers->add('w4os-guest', fn ($shortcode) => $this->site()->avatar() === null ? (string) $shortcode->getContent() : '');
        $handlers->add('w4os-register', fn ($shortcode) => isset($this->site()->routes()['register']) ? (string) $shortcode->getContent() : '');
        // [w4os-home]...[/w4os-home]: the home page of a grid around its text (templates/w4os/home.html.twig)
        $handlers->add('w4os-home', fn ($shortcode) => $this->grav['twig']->processTemplate('w4os/home.html.twig', ['content' => (string) $shortcode->getContent()]));
    }

    public function onPagesInitialized(): void
    {
        // An admin page at its address of before (under /account): its own now, for good (301), its query kept
        if (($moved = Site::movedRoute($this->grav['uri']->path(), $this->site()->routes())) !== null) {
            $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
            $this->grav->redirectLangSafe($moved.($query === '' ? '' : "?$query"), 301);
        }
        // The previous addresses of the grid on this site's host, served by Grav's own redirects after the site's own list
        $config = $this->grav['config'];
        $config->set('site.redirects', Site::redirectsFrom($this->site()->previousAddresses(), (string) $this->grav['uri']->host(), (array) $config->get('site.redirects', [])));
        // The about page the grid announces (its grid info: /about), where the site has none (the default home says what the grid is): the
        // home, for good, in its language
        if ($this->grav['uri']->path() === Site::ABOUT_ROUTE && $this->grav['pages']->find(Site::ABOUT_ROUTE) === null) {
            $this->grav->redirectLangSafe('/', 301);
        }
        $this->site()->addMenu();
        $this->site()->hideMapPage();
        $this->site()->addPage($this->grav['uri']->path());
        $this->loginTexts();
    }

    /**
     * The title and the heading of the sign-in page of the Login plugin, from the catalog: the texts it translates them with
     * (its own page, before it adds it).
     */
    private function loginTexts(): void
    {
        // The title of the sign-in, as the engine says it (x-account)
        $title = $this->site()->translate('w4os.'.($this->accountForm('signIn')['title'] ?? 'login_title'));
        $lang = $this->grav['language']->getLanguage() ?: 'en';
        foreach (['LOGIN_PAGE_TITLE', 'LOGIN_PAGE_HEADING'] as $key) {
            $this->grav['languages']->set("$lang.PLUGIN_LOGIN.$key", $title);
        }
    }

    /**
     * What a page of the plugin does before it is shown: the link of a confirmation mail, the actions of the managers, the pages
     * that need an avatar signed in.
     */
    public function onPageInitialized(): void
    {
        // A page an earlier version laid out with the splash template of the plugin (w4os/splash, gone): the theme's default page,
        // the blocks of the home page around its text, as [w4os-home] does; nothing to change on an upgrade
        $page = $this->grav['page'] ?? null;
        if ($page !== null && Site::isSplash($page->template())) {
            $page->template('default');
            $this->splash = $page;
        }
        $path = $this->grav['uri']->path();
        $routes = $this->site()->routes();
        $type = array_search($path, $routes, true);
        // A page of the plugin needs the grid: a site not connected to it says so (to whoever administers the site, what to set)
        $page !== null && isset($page->header()->w4os) && ! $this->site()->engine()->ready() && $this->grav['messages']->add(\W4OS\Views\Notice::html($this->unconnectedText()), 'warning');
        if ($type === 'confirm' && ($token = (string) $this->grav['uri']->query('token')) !== '') {
            $this->confirm($token);
        } elseif (in_array($type, ['account', 'dashboard', 'shortcodes', 'settings', ...array_keys(Site::ADMIN_TYPES)], true) && $this->site()->avatar() === null) {
            // The page goes back there once signed in (Site::landing())
            $this->grav['session']->redirect_after_login = $this->grav['session']->w4os_after_login = $path;
            $this->grav->redirectLangSafe($this->site()->signInRoute());
        } elseif ($type === 'register' && ($elsewhere = $this->site()->registrationElsewhere()) !== null) {
            // The grid has its registration page elsewhere: every link to the registration of the site gets there
            $this->grav->redirect($elsewhere, 302);
        } elseif ($type === 'register' && $this->site()->avatar() !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            // The registration is a visitor's: an avatar signed in has its profile (and a visitor's profile is the registration)
            $this->grav->redirectLangSafe($routes['profile'] ?? $routes['account']);
        } elseif (isset(Site::ADMIN_OPERATIONS[$type]) && $this->site()->avatar() === null) {
            $this->grav['session']->redirect_after_login = $this->grav['session']->w4os_after_login = $path;
            $this->grav->redirectLangSafe($this->site()->signInRoute());
        } elseif (isset(Site::ADMIN_OPERATIONS[$type]) && ! $this->site()->canOperation($type)) {
            $this->grav->redirectLangSafe($this->site()->isManager() && isset($routes['dashboard']) ? $routes['dashboard'] : $routes['account']);
        } elseif (in_array($type, ['dashboard', 'shortcodes', ...array_keys(Site::ADMIN_TYPES)], true) && ! $this->site()->isManager()) {
            $this->grav->redirectLangSafe($routes['account']);
        } elseif ($type === 'settings' && ! $this->site()->canSettings()) {
            $this->grav->redirectLangSafe(isset($routes['dashboard']) && $this->site()->isManager() ? $routes['dashboard'] : $routes['account']);
        } elseif (isset(Site::ADMIN_TYPES[$type]) && ! $this->site()->can(Site::ADMIN_TYPES[$type], $type === 'edit' ? 'change' : 'read')) {
            // The admin pages open from the level of the setting; each one then from the level the contract gives it
            $this->grav->redirectLangSafe($type === 'edit' && isset($routes['manage']) ? $routes['manage'] : $routes['account']);
        } elseif ($path === Site::logoutRoute($routes)) {
            // Sign out, as the Login plugin does it (its task, with its nonce)
            $this->grav->redirectLangSafe(\Grav\Common\Uri::addNonce('/task'.$this->grav['config']->get('system.param_sep', ':').'login.logout', 'logout-form', 'logout-nonce'));
        } elseif (($page = $this->site()->pageAt($path))[0] === 'profile') {
            $this->profilePage($page[1]);
            ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['action'], $_POST['post']) && $this->postAction((array) $_POST);
        } elseif ($page[0] === 'search') {
            $this->grav['page']->title($this->site()->translate('w4os.search'));
        } elseif ($type !== false && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['w4os_notice'])) {
            // The button of a notice of the admin (Restart now), on any page of it
            $this->noticeAction((array) $_POST);
        } elseif ($type === 'dashboard' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'announce_pages') {
            $this->announcePages((string) ($_POST['nonce'] ?? ''));
        } elseif (Site::serviceGroup((string) $type) !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'run_task') {
            $this->runTask((string) ($_POST['task'] ?? ''), (string) ($_POST['nonce'] ?? ''));
        } elseif (in_array($type, ['manage', 'regions', 'region', 'simulators', 'simulator', 'flux', 'edit'], true) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['action'])) {
            $this->listAction((array) ($_POST ?? []));
        } elseif ($type === 'manage' && $this->grav['uri']->query('format') === 'avatars') {
            $this->avatarsFound((string) $this->grav['uri']->query('search'));
        } elseif ($type === 'health' && (string) $this->grav['uri']->query('check') !== '') {
            $this->healthLine((string) $this->grav['uri']->query('check'));
        } elseif ($type === 'models' && $this->grav['uri']->query('format') === 'preview') {
            $this->modelsPreview((array) ($_GET['filter'] ?? []));
        } elseif (in_array($type, ['region', 'simulator', 'edit'], true)) {
            // The name of the item in the title
            $name = (string) ($this->item()['item']['name'] ?? '');
            $name === '' || $this->grav['page']->title($name);
        }
        // A page of the plugin in a viewer's panel: its own bare page, not the theme's (as the sitemap plugin gives its own)
        $this->sitePage() && $this->site()->isViewer() && $this->grav['twig']->template = 'w4os-viewer.html.twig';
        // The page a viewer shows before the login: alone whatever asks it, titled by the site, the files of its blocks in its head
        if ($type === 'welcome' && $this->sitePage()) {
            $this->grav['page']->title($this->site()->title());
            $this->grav['twig']->template = 'w4os-welcome.html.twig';
            array_map($this->blockFiles(...), Site::WELCOME_BLOCKS);
        }
    }

    /** Whether a page (the one shown by default) is one of the plugin's that shows in the site (pages/*.md), not an admin page. */
    private function sitePage($page = null): bool
    {
        $page ??= $this->grav['page'] ?? null;

        return $page !== null && isset($page->header()->w4os) && $page->template() !== 'w4os-admin';
    }

    /**
     * The content of a page of the plugin, in the default page of the theme (any theme has one): its part, rendered by the plugin
     * (w4os/page.html.twig), as shortcode-core fills a page with what it renders.
     */
    public function onPageContentProcessed(Event $event): void
    {
        $page = $event['page'];
        $this->sitePage($page) && $page === ($this->grav['page'] ?? null)
            && $page->setRawContent($this->grav['twig']->processTemplate('w4os/page.html.twig', ['page' => $page]));
        $page === $this->splash && $page->setRawContent($this->grav['twig']->processTemplate('w4os/home.html.twig', ['content' => (string) $page->getRawContent()]));
    }

    /**
     * The fields of the forms of the plugin (formFields()); the form of an item keeps the page the visitor came from, for where it
     * goes once saved (keepBack()).
     */
    public function onFormInitialized(Event $event): void
    {
        $form = $event['form'];
        $this->formFields($form);
        $form->getName() === 'w4os-item' && $this->keepBack($form);
    }

    /**
     * The page a visitor came from, kept by the form (its hidden field `back`): the one it posts back, else the one their browser
     * gives (Site::cameFrom()).
     */
    private function keepBack($form): void
    {
        $form->setFields((array) $form->get('fields') + ['back' => ['type' => 'hidden', 'name' => 'back']]);
        $posted = Site::localPath((string) $this->grav['uri']->post('data.back'));
        $form->setData('back', $posted !== '' ? $posted : Site::cameFrom($_SERVER['HTTP_REFERER'] ?? null, (string) $this->grav['uri']->rootUrl(true), (string) ($this->grav['language']->getActive() ?: ''), (string) $this->grav['uri']->path()));
    }

    /**
     * Where a form of an item goes once saved, as the engine says for its type (x-list pages.edit.after: Site::afterSave()), the
     * page the visitor came from as the form posts it back.
     */
    private function savedTo(string $type, string $list, string $item, string $page = 'edit'): string
    {
        $after = (string) ($this->site()->openApi()->listOf($type)['pages'][$page]['after'] ?? '');

        return Site::afterSave($after, Site::localPath((string) $this->grav['uri']->post('data.back')), $list, $item, $this->site()->profilePage());
    }

    /** The account form shows what the engine has of the avatar signed in, the form of a manager the avatar it changes. */
    private function formFields($form): void
    {
        if ($form->getName() === 'w4os-item') {
            $this->itemForm($form);

            return;
        }
        if ($form->getName() === 'w4os-settings') {
            $this->settingsFields($form);

            return;
        }
        if (isset(self::ACCOUNT_FORMS[$form->getName()])) {
            $this->accountFields($form, self::ACCOUNT_FORMS[$form->getName()]);

            return;
        }
        if ($form->getName() === 'w4os-new') {
            // The fields of a new avatar as the engine describes them (x-form of its creation), its button
            $creation = $this->creation();
            if ($creation['view'] !== null) {
                $this->viewForm($form, $creation['view']);
                $form->set('buttons', array_map(fn (array $button) => ['value' => 'w4os.'.$creation['form']['submit']] + $button, (array) $form->get('buttons')));
            }

            return;
        }
                if ($form->getName() === 'w4os-models') {
            // The fields of the rule as the engine describes them (x-form of the settings `models`), its values as the grid has them,
            // its button
            $rule = $this->modelsRule();
            if ($rule['view'] !== null) {
                $this->viewForm($form, $rule['view']);
                $form->set('buttons', array_map(fn (array $button) => ['value' => 'w4os.'.$rule['submit']] + $button, (array) $form->get('buttons')));
            }

            return;
        }
        if ($form->getName() === 'w4os-service') {
            // The settings of the service of the page as the engine describes them, what the options of the grid set shown, its button
            $service = $this->service();
            if ($service['view'] !== null) {
                // The address its path is under, as the engine says it, else the site or its helpers
                $site = rtrim((string) ($service['meta']['service']['base'] ?? '') ?: (string) $this->grav['uri']->rootUrl(true), '/');
                $bases = (string) ($service['meta']['service']['prefix'] ?? '')
                    ?: ['site' => $site, 'helpers' => rtrim((string) ($service['meta']['service']['helpers'] ?? '') ?: "$site/helpers", '/')];
                // The pages of the site, for an address of the grid that is one of them
                $pages = array_filter($service['view']->fields, fn (array $field) => in_array($field['type'] ?? '', ['web-address', 'page'], true)) === [] ? []
                    : Site::pageChoices($this->grav['pages']->all()->routable()->published(), (string) $this->grav['uri']->rootUrl(true), $this->servedTitles());
                $this->viewForm($form, $service['view'], true, $bases, (array) ($service['meta']['fixed'] ?? []), $pages, (array) ($service['meta']['locked'] ?? []), $service['headings']);
                $form->set('buttons', $service['changeable'] ? array_map(fn (array $button) => ['value' => 'w4os.'.$service['submit']] + $button, (array) $form->get('buttons')) : []);
            }

            return;
        }
        if ($form->getName() === 'w4os-post') {
            // The field the engine describes, its button
            if (($posts = $this->ownPosts()) !== null) {
                $form->setFields(Posts::fields($posts));
                $form->set('buttons', array_map(fn (array $button) => ['value' => 'w4os.'.$posts->submit] + $button, (array) $form->get('buttons')));
            }

            return;
        }
    }

    /** The forms of the pages of the plugin: `process: [{w4os: register}]` in their front matter. */
    public function onFormProcessed(Event $event): void
    {
        if ($event['action'] !== 'w4os') {
            return;
        }
        $form = $event['form'];
        $data = $form->getData()->toArray();
        // The boxes checked, the email and "show in search", as posted: nothing is posted for a box not checked, and an empty email
        // is not kept in the data of the form (which keeps what it was filled with)
        $data = Items::posted($data, fn (string $key) => $this->grav['uri']->post("data.$key"));
        $site = $this->site();
        $forms = $site->forms();
        $routes = $site->routes();
        $login = $this->site()->signInRoute();
        try {
            switch ((string) $event['params']) {
                case 'register':
                case 'resend':
                case 'forgot':
                case 'reset':
                    // A form of the account as the engine describes it: sent to its operation, the visitor told what it says
                    // for the outcome, on the page that goes with it
                    $name = (string) $event['params'];
                    $name !== 'register' || ($minutes = $this->registrationsLimited()) === null || throw new FormError('w4os.error_too_many_registrations', vars: [$minutes]);
                    $described = $this->accountForm($name) ?? throw new FormError('w4os.error_channel_unavailable');
                    $said = $forms->account($described, $data, ['terms' => $this->termsLink()]);
                    $name === 'register' && $site->forgetProfile((string) ($said['avatar']['name'] ?? ''));
                    $vars = $said['params'];
                    $said['link'] === null || $vars[$said['link']] = $this->link($vars[$said['link']]);
                    // What the engine says it did, in the language of the page; the text of the form with an engine that says nothing
                    $this->done('w4os.'.$said['key'], match ($name) {
                        'register' => $said['outcome'] === 'made' ? $login : $routes['confirm'],
                        'resend' => $routes['confirm'],
                        'forgot' => $routes['forgot'],
                        default => $login,
                    }, $vars, text: $said['notice'] === null ? null : $site->notice($said['notice']));
                    // no break: done() redirects
                case 'create':
                    // A new avatar a manager makes: what the form was given, active at once; its page next
                    $creation = $this->creation();
                    $creation['view'] !== null && $site->canOperation('new') || throw new FormError('w4os.error_forbidden');
                    $avatar = $site->forms()->create(array_diff_key($creation['view']->changes($data), ['id' => 1]));
                    $this->done('w4os.admin_avatar_created', isset($routes['edit']) ? $routes['edit'].'?'.http_build_query(['avatar' => (string) ($avatar['uuid'] ?? '')]) : $routes['manage'], [(string) ($avatar['name'] ?? '')]);
                    // no break
                case 'models':
                    // The rule of the avatar models, its fields the visitor changes only (FormView), written by the engine
                    $rule = $this->modelsRule();
                    $rule['changeable'] || throw new FormError('w4os.error_forbidden');
                    $changes = $rule['view']->changes($data);
                    if ($changes !== []) {
                        try {
                            $site->engine()->updateSettings('models', $changes);
                        } catch (EngineException $e) {
                            throw $forms->error($e);
                        }
                        $site->forgetModels();
                    }
                    $this->done('w4os.admin_models_saved', $routes['models']);
                    // no break
                case 'service':
                    // The settings of a service, the fields the visitor changes only (FormView), written by the engine
                    $service = $this->service();
                    $service['changeable'] || throw new FormError('w4os.error_forbidden');
                    // A locked field as posted: disabled, nothing; opened by its padlock, its value (Grav's form drops what a disabled
                    // field posts, and keeps what it was filled with); the rule of the change is the views' (FormView::changes())
                    $locked = (array) ($service['meta']['locked'] ?? []);
                    foreach (array_keys($locked) as $name) {
                        $data[$name] = $this->grav['uri']->post("data.$name");
                    }
                    $changes = Items::unfixed($service['view']->changes($data, $locked), (array) ($service['meta']['fixed'] ?? []));
                    $unlock = (array) ($changes['unlock'] ?? []);
                    unset($changes['unlock']);
                    // Each change back where its field came from: a group of settings of the engine, the settings of the site
                    $split = Site::splitChanges($changes, (array) $service['origins']);
                    if ($split['site'] !== []) {
                        $site->canSettings() || throw new FormError('w4os.error_forbidden');
                        $stored = Site::siteSettings($split['site']);
                        foreach ($stored['config'] as $setting => $value) {
                            $site->saveSetting('plugins/w4os', $setting, $value);
                        }
                        isset($stored['secrets']['api_key']) && $site->saveApiKey($stored['secrets']['api_key']);
                        isset($stored['secrets']['database_password']) && $site->saveDatabasePassword($stored['secrets']['database_password']);
                    }
                    // What each save leaves to do (the engine's reminders: a restart), said after its message
                    $reminders = [];
                    foreach ($split['settings'] as $group => $changed) {
                        try {
                            // The fields of this group its padlocks opened
                            ($opened = array_values(array_intersect($unlock, array_keys($changed)))) === [] || $changed['unlock'] = $opened;
                            $reminders = [...$reminders, ...(array) ($site->engine()->call('PATCH', '/settings/'.rawurlencode((string) $group), ['type' => 'settings', 'id' => (string) $group, 'attributes' => $changed])['meta']['reminders'] ?? [])];
                            $group === 'assets' && $site->forgetAssetsRoute();
                            $group === 'avatars' && $site->forgetRegistration();
                        } catch (EngineException $e) {
                            throw $forms->error($e);
                        }
                    }
                    // What the notices of every page say already (the engine checks the grid again with the change): said once, there
                    $reminders = \W4OS\Views\Notice::unsaid($reminders, $this->lastingNotices());
                    $this->done('w4os.'.$service['saved'], $this->grav['uri']->path(), notes: [...$reminders, ...($service['group'] === 'parts' ? [] : $this->servicePageNotes((string) $service['group']))]);
                    // no break
                case 'settings':
                    $site->canSettings() || throw new FormError('w4os.error_forbidden');
                    $theme = (string) ($data['theme'] ?? '');
                    array_key_exists($theme, $this->grav['themes']->all()) || throw new FormError('w4os.error_invalid_request');
                    // The brand of the site, its own (the plugin's setting brand), the files uploaded with their original names; what
                    // the active theme kept of its own before is the site's now, out of the theme's configuration
                    $active = (string) $this->grav['config']->get('system.pages.theme');
                    $has = fn (string $field) => $site->themeField($field) !== null;
                    $fields = Site::brandFields($has);
                    foreach (array_keys(Site::BRAND_FOLDERS) as $setting) {
                        $files = (array) ($form->getData()->get($setting) ?? []);
                        // The theme's own file is no brand of the site: each theme keeps its own
                        isset($fields[$setting]) && Site::isDefault($files, $site->themeDefault($active, $fields[$setting])) && $files = [];
                        $files === [] ? $site->removeSetting('plugins/w4os', "brand.$setting") : $site->saveSetting('plugins/w4os', "brand.$setting", $files);
                    }
                    foreach ([...array_values($fields), ...array_keys(Site::brandSwitches($has))] as $field) {
                        $site->removeSetting("themes/$active", $field);
                    }
                    // The backdrop, shown or not (as posted: nothing is posted for a box not checked), and the site's own series (none:
                    // the theme's)
                    $site->saveSetting('plugins/w4os', 'backdrop.enabled', (bool) $this->grav['uri']->post('data.backdrop'));
                    foreach (array_keys(Backdrop::FOLDERS) as $mode) {
                        $files = (array) ($form->getData()->get("backdrop_$mode") ?? []);
                        $files === [] ? $site->removeSetting('plugins/w4os', "backdrop.$mode") : $site->saveSetting('plugins/w4os', "backdrop.$mode", $files);
                    }
                    // Grav's own setting of the theme, as its admin writes it
                    $site->saveSetting('system', 'pages.theme', $theme);
                    // The pages of the grid the site serves, declared to the engine: what it leaves to do, the ones the grid keeps, said
                    $this->done('w4os.admin_site_saved', $routes['settings'], notes: $site->declarePages(true));
                    // no break
                case 'post':
                    $posts = $this->ownPosts() ?? throw new FormError('w4os.error_forbidden');
                    try {
                        $site->engine()->call(...$this->postRequest($posts->write(trim((string) ($data['content'] ?? '')))));
                    } catch (EngineException $e) {
                        throw $forms->error($e);
                    }
                    $site->forgetProfile((string) $site->avatar()['name']);
                    // Written: the field empty again
                    $form->reset();
                    $this->done('w4os.'.\W4OS\Views\Done::key('post'), $site->profilePage());
                    // no break
                case 'item':
                    $page = $this->item();
                    $page['item'] === null && throw new FormError('w4os.error_not_found');
                    $changes = $page['view']->changes(array_diff_key((array) ($this->grav['uri']->post('data') ?? []), ['back' => 1]));
                    // What the page adds: a new email of one's own waits for its confirmation where the site confirms emails
                    $changes = \W4OS\Views\AccountForm::itemSends((array) ($site->openApi()->listOf($page['type'])['pages'][$page['page']] ?? []), $changes, [
                        'link' => fn (string $form) => $forms->tokenLink($form), 'sends' => $forms->sends(), 'confirm' => (bool) ($site->config()['register']['confirm_email'] ?? true),
                    ]);
                    $id = \W4OS\Views\Rows::id($page['item']);
                    try {
                        $saved = $changes === [] ? [] : $site->engine()->call('PATCH', '/'.rawurlencode($page['type']).'/'.rawurlencode($id), ['type' => $page['type'], 'id' => $id, 'attributes' => $changes], [], ! empty($page['form']['scoped']));
                    } catch (EngineException $e) {
                        throw $forms->error($e);
                    }
                    $page['type'] === 'avatars' && $site->forgetProfile((string) ($page['item']['name'] ?? ''));
                    // Saved: where the engine says (back where one came from), with what is left to do (the engine's reminders)
                    $here = $page['own'] ? $this->grav['page']->route() : $this->grav['page']->route().'?'.http_build_query([$page['param'] => $id]);
                    // One's own: the new email waiting for its confirmation (its link on a test site), else saved
                    $confirmation = $saved['meta']['confirmation'] ?? null;
                    $page['own'] && $this->done(isset($changes['confirmEmail']) ? (($confirmation['link'] ?? null) ? 'w4os.email_pending_test' : 'w4os.email_pending') : 'w4os.profile_saved',
                        $this->savedTo($page['type'], $here, $here, $page['page']), [htmlspecialchars((string) ($changes['email'] ?? '')), $this->link($confirmation['link'] ?? null)]);
                    $this->done('w4os.manage_saved', $this->savedTo($page['type'], $page['list'] !== null ? $routes[$page['list']] ?? $here : $here, $here), [(string) ($page['item']['name'] ?? '')], (array) ($saved['meta']['reminders'] ?? []));
            }
        } catch (FormError $e) {
            $this->grav->fireEvent('onFormValidationError', new Event(['form' => $form, 'message' => $this->errorText($e, (string) $event['params'])]));
            $event->stopPropagation();
        }
    }

    /**
     * The registrations from the address of the visitor, counted the way the Login plugin counts its own (its limiter `registrations`,
     * settings `user_registration.max_attempts_count` and `max_attempts_interval`).
     *
     * @return ?int the minutes to wait when there were too many, else null
     */
    private function registrationsLimited(): ?int
    {
        $login = $this->grav['login'] ?? null;
        if ($login === null) {
            return null;
        }
        $limiter = $login->getRateLimiter('registrations');
        $ip = $login->getIpKey();
        $limiter->registerRateLimitedAction($ip, 'ip');

        return $limiter->isRateLimited($ip, 'ip') ? (int) $limiter->getInterval() : null;
    }

    /** The link of a confirmation mail: the new avatar is active, it can sign in; or the new email of an avatar is its email. */
    private function confirm(string $token): void
    {
        try {
            $document = $this->site()->forms()->confirmation($token);
        } catch (FormError $e) {
            // The name of a registration taken meanwhile: the person registers again with another one
            $again = $e->key === 'w4os.error_name_taken' && isset($this->site()->routes()['register'])
                ? ' <a href="'.htmlspecialchars($this->site()->url('register')).'">'.htmlspecialchars($this->site()->translate('w4os.register_title')).'</a>'
                : '';
            $this->grav['messages']->add(\W4OS\Views\Notice::html($this->errorText($e, 'confirm')).$again, 'error');

            return;
        }
        $login = $this->site()->signInRoute();
        // What it confirmed, as the engine says (x-account confirm `done`): the new email of an avatar, else an avatar made
        $said = \W4OS\Views\AccountForm::outcome($this->accountForm('confirm') ?? ['done' => ['done' => 'confirmed', 'changed' => 'email_changed']], $document);
        $avatar = $said['avatar'];
        if ($said['outcome'] === 'changed') {
            $this->site()->avatar() === null || $this->grav['user']->set('email', (string) ($avatar['email'] ?? ''));
            $this->done('w4os.'.$said['key'], $this->site()->avatar() === null ? $login : $this->site()->routes()['account'], array_map('htmlspecialchars', array_map('strval', $said['params'])));
        }
        $this->done('w4os.'.$said['key'], $login, [(string) ($avatar['name'] ?? '')]);
    }

    /** A link of a message (the confirmation link of a test site, which mails nothing). */
    private function link(?string $url): string
    {
        return $url ? '<a href="'.htmlspecialchars($url).'">'.htmlspecialchars($url).'</a>' : '';
    }

    /**
     * The fields of the settings of the site for the active theme: the themes installed (Grav's list, their names), the one of the
     * site chosen; the brand of the site in the active theme's own fields (where it keeps the files, the ones it takes), none of
     * them for a theme without such a field. Set when the form is made and again before it shows: the Form plugin keeps a form it
     * made in its cache, and the active theme may have changed since.
     */
    private function settingsFields($form): void
    {
        // From the fields the page gives (a field left out for a theme comes back for another), the themes installed (Grav's list),
        // each by the name its blueprint gives, the one of the site chosen
        $fields = (array) ($form->getPage()->header()->form['fields'] ?? $form->get('fields'));
        $themes = [];
        $thumbnails = [];
        foreach ($this->grav['themes']->all() as $folder => $theme) {
            $themes[$folder] = (string) ($theme->blueprints()->get('name') ?: $folder);
            // The picture of the theme, as Grav gives it (its thumbnail.jpg, the address Themes::get() sets in its blueprint)
            $thumbnails[$folder] = (string) ($theme->blueprints()->get('thumbnail') ?: '');
        }
        $fields['appearance']['fields']['theme']['options'] = $themes;
        $fields['appearance']['fields']['theme']['thumbnails'] = $thumbnails;
        // The brand of the site, its own whatever the theme (applyBrand() gives it to the active one): its files in its data; a
        // notice under a field the active theme has no place for
        $supported = $this->site()->brandSupport();
        $notices = ['logo' => 'w4os.admin_site_logo_unsupported', 'favicon' => 'w4os.admin_site_favicon_unsupported'];
        foreach (Site::BRAND_FOLDERS as $setting => $folder) {
            $fields['appearance']['fields'][$setting]['destination'] = (string) $this->grav['locator']->findResource($folder, false, true);
            isset($supported[$setting]) || $fields['appearance']['fields'][$setting]['description'] = $notices[$setting];
        }
        foreach (Backdrop::FOLDERS as $mode => $folder) {
            $fields['appearance']['fields']["backdrop_$mode"]['destination'] = (string) $this->grav['locator']->findResource($folder, false, true);
        }
        $form->setFields($fields);
        // The values as the site has them now, whatever the form kept: its brand, else what the active theme kept of its own
        // before the brand was the site's (a site saved before; its first save makes it the site's)
        $active = (string) $this->grav['config']->get('system.pages.theme');
        $form->setData('theme', $active);
        $brand = (array) $this->grav['config']->get('plugins.w4os.brand', []);
        $fields = Site::brandFields(fn (string $field) => $this->site()->themeField($field) !== null);
        foreach (array_keys(Site::BRAND_FOLDERS) as $setting) {
            $files = (array) ($brand[$setting] ?? []);
            if ($files === [] && isset($fields[$setting])) {
                $own = (array) $this->grav['config']->get("themes.$active.{$fields[$setting]}", []);
                $files = Site::isDefault($own, $this->site()->themeDefault($active, $fields[$setting])) ? [] : $own;
            }
            $form->setData($setting, $files);
        }
        // The backdrop: shown or not, the site's own series
        $backdrop = (array) $this->grav['config']->get('plugins.w4os.backdrop', []);
        $form->setData('backdrop', (bool) ($backdrop['enabled'] ?? true));
        foreach (array_keys(Backdrop::FOLDERS) as $mode) {
            $form->setData("backdrop_$mode", (array) ($backdrop[$mode] ?? []));
        }
    }

    /**
     * The form that makes an avatar, as the engine describes it (Contract::creationOf()), for the manager who may: its description
     * and its view (w4os-views FormView, an item that is not there yet).
     *
     * @return array{form: ?array<string,mixed>, view: ?\W4OS\Views\FormView}
     */
    private function creation(): array
    {
        static $creation = null;
        if ($creation !== null) {
            return $creation;
        }
        $form = $this->site()->canOperation('new') ? $this->site()->openApi()->creationOf('avatars') : null;

        return $creation = ['form' => $form, 'view' => $form === null ? null : \W4OS\Views\FormView::of($form, [], null, $this->site()->isManager(), $this->site()->level())];
    }

    /**
     * The rule of the avatar models of the grid (its settings `models`): its form as the engine describes it, for the visitor (what
     * the contract lets them change), its values, or why it could not be read.
     *
     * @return array{view: ?\W4OS\Views\FormView, changeable: bool, values: array<string,mixed>, error: ?string}
     */
    private function modelsRule(): array
    {
        return $this->settingsOf('models', 'models');
    }

    /**
     * The settings of the service of the page (a settings page of the admin: settings_economy...), as settingsOf() gives them; none
     * on another page.
     *
     * @return array{view: ?\W4OS\Views\FormView, changeable: bool, values: array<string,mixed>, error: ?string, group: ?string}
     */
    private function service(): array
    {
        static $made = [];
        $type = (string) $this->site()->pageAt($this->grav['uri']->path())[0];
        if (isset($made[$type])) {
            return $made[$type];
        }
        $site = $this->site();
        $none = ['group' => null, 'view' => null, 'changeable' => false, 'values' => [], 'error' => null, 'warnings' => [], 'help' => [], 'preview' => null, 'submit' => 'action_save',
            'saved' => 'settings_saved', 'tasks' => [], 'run' => false, 'origins' => [], 'meta' => [], 'headings' => null];
        // What the page shows, as the engine says for its place: forms of settings of the grid and of the site, for the visitor
        // The settings pages, and the page of the shortcodes (the settings of the site they read)
        $parts = str_starts_with($type, 'settings_') || $type === 'shortcodes'
            ? array_values(array_filter(Site::partsAt($site->openApi()->adminOf()['pages'], $type), fn (array $part) => $site->sees($part)))
            : [];
        if ($parts === []) {
            return $made[$type] = $none;
        }
        // Page › sections (its tabs) › headings: the groups of its parts as the engine says a tab shows them (x-admin `headings`):
        // under plain titles, none for the ones named as the tab (its label, or the one of its own entry among its children)
        $admin = $site->openApi()->adminOf();
        $entry = array_column(Site::adminItems($admin['pages'])[0], null, 'type')[$type] ?? [];
        $headings = ($admin['headings'] ?? 'tabs') === 'titles' ? array_values(array_filter([(string) ($entry['label'] ?? ''), (string) ($entry['own'] ?? '')])) : null;
        // A page of one group of settings is the page of that service: its help, its preview, its tasks
        $single = count($parts) === 1 && $parts[0]['kind'] === 'settings' ? (string) $parts[0]['group'] : null;
        $read = [];
        $metas = [];
        $failed = [];
        foreach ($parts as $part) {
            try {
                if ($part['kind'] === 'site') {
                    ($described = $site->openApi()->siteFormOf()) === null
                        || $read[] = ['part' => $part, 'form' => \W4OS\Views\Contract::partForm($described, $part), 'values' => ['loginPage' => $site->loginPage()] + Site::siteValues($site->config())];
                    continue;
                }
                $group = (string) $part['group'];
                if (($described = $site->openApi()->settingsOf($group)) === null) {
                    continue;
                }
                ['values' => $values, 'meta' => $metas[$group]] = $site->engine()->settingsPage($group);
                $form = Site::withPlaceholders(\W4OS\Views\Contract::partForm($described, $part), (array) ($metas[$group]['placeholders'] ?? []));
                $read[] = ['part' => $part, 'form' => Site::withChoices($form, (array) ($metas[$group]['choices'] ?? [])), 'values' => $values];
            } catch (\Throwable $e) {
                // A part that cannot be read never hides the others (the connection of the site, when the engine does not answer)
                $failed[] = $this->failureText($e, 'settings: '.($part['group'] ?? $type));
            }
        }
        if ($read === []) {
            return $made[$type] = ['group' => $single ?? 'parts', 'error' => $failed[0] ?? null] + $none;
        }
        $merged = Site::mergedForm($read);
        // A page of this site is one whatever site the grid knows
        $merged['values'] = \W4OS\Views\FormView::onSite($merged['form'], $merged['values'], (string) $this->grav['uri']->rootUrl(true));
        $view = \W4OS\Views\FormView::of($merged['form'], $merged['values'], null, $site->isManager(), $site->level());
        $tasks = [];
        if ($single !== null && isset(Site::SERVICE_TASKS[$single])) {
            try {
                $tasks = Site::serviceTasks($site->engine()->tasks(), $site->engine()->gridNick(), $single);
            } catch (\Throwable) {
                $tasks = [];
            }
        }
        $first = $read[0]['form'];
        // What the options of the grid fix, of every group shown
        $fixed = array_merge([], ...array_values(array_map(fn (array $meta) => (array) ($meta['fixed'] ?? []), $metas)));
        // What is locked now, of every group shown, and by group (the unlock goes with the changes of its own)
        $locked = array_merge([], ...array_values(array_map(fn (array $meta) => (array) ($meta['locked'] ?? []), $metas)));

        return $made[$type] = [
            'group' => $single ?? 'parts', 'view' => $view, 'changeable' => $view->changeable, 'values' => $merged['values'], 'origins' => $merged['origins'], 'warnings' => $failed,
            'meta' => $single !== null ? (array) ($metas[$single] ?? []) : ['fixed' => $fixed, 'locked' => $locked],
            'locked' => array_map(fn (array $meta) => (array) ($meta['locked'] ?? []), $metas),
            'headings' => $headings,
            // What the page is in one sentence, at its top; the points of its help, beside it
            'intro' => $single !== null && isset($first['intro']) ? (string) $first['intro'] : null,
            'help' => $single !== null ? (array) ($first['description'] ?? []) : [], 'preview' => $single !== null ? ($first['preview'] ?? null) : null,
            'submit' => (string) ($first['submit'] ?? 'action_save'), 'saved' => (string) ($first['saved'] ?? 'settings_saved'),
            'tasks' => $tasks, 'run' => $tasks !== [] && $site->canRunTask(),
            // What is set by hand in the files of the grid: why, once, and one block for each file
            // Without the engine API, where to enable it; with it, why the engine cannot write them
            'byHand' => ['reasons' => array_map(fn ($reason) => Site::noticeText(is_array($reason) ? $reason : (string) $reason, fn (string $key) => $site->translate($key)), ($hand = $view->byHand($fixed))['reasons']),
                'connection' => $site->viaApi() ? null : rtrim((string) $this->grav['uri']->rootUrl(), '/').$this->grav['config']->get('plugins.admin.route', '/admin').'/plugins/w4os'] + $hand,
        ] + $none;
    }

    /**
     * A group of settings of the grid (the engine's settings of `group`): its form as the engine describes it, for the visitor (what
     * the contract lets them change), its values, or why it could not be read; none for whom the contract does not let read it (the
     * operation of the admin page `type`).
     *
     * @return array{view: ?\W4OS\Views\FormView, changeable: bool, values: array<string,mixed>, error: ?string}
     */
    private function settingsOf(string $group, string $type): array
    {
        static $read = [];
        if (isset($read[$group])) {
            return $read[$group];
        }
        $described = $this->site()->openApi()->settingsOf($group);
        $none = ['view' => null, 'changeable' => false, 'values' => [], 'error' => null, 'help' => [], 'preview' => null, 'submit' => 'action_save', 'saved' => 'settings_saved'];
        if ($described === null || ! $this->site()->canOperation($type)) {
            return $read[$group] = $none;
        }
        $none = ['help' => $described['description'], 'preview' => $described['preview'], 'submit' => $described['submit'], 'saved' => $described['saved'] ?? 'settings_saved'] + $none;
        try {
            ['values' => $values, 'meta' => $meta] = $this->site()->engine()->settingsPage($group);
            $described = Site::withChoices($described, (array) ($meta['choices'] ?? []));
            $values = \W4OS\Views\FormView::onSite($described, $values, (string) $this->grav['uri']->rootUrl(true));
            $view = \W4OS\Views\FormView::of($described, $values, null, $this->site()->isManager(), $this->site()->level());

            return $read[$group] = ['view' => $view, 'changeable' => $view->changeable, 'values' => $values, 'meta' => $meta] + $none;
        } catch (\Throwable $e) {
            return $read[$group] = ['error' => $this->failureText($e, "settings: $group")] + $none;
        }
    }

    /** Runs a task of the service of the page now (its button), for whom the contract lets; says what it said, back to the page. */
    private function runTask(string $id, string $nonce): void
    {
        $path = $this->grav['uri']->path();
        $tasks = array_column($this->service()['tasks'], null, 'id');
        if (! Utils::verifyNonce($nonce, 'w4os-task') || ! isset($tasks[$id]) || ! $this->site()->canRunTask()) {
            $this->grav['messages']->add($this->site()->translate('w4os.error_invalid_request'), 'error');
            $this->grav->redirectLangSafe($path, 303);
        }
        try {
            $task = $this->site()->engine()->runTask($id);
            $this->grav['messages']->add($this->site()->translate('w4os.admin_task_ran', [(string) ($tasks[$id]['label'] ?? $id), (string) ($task['message'] ?? '')]), ($task['status'] ?? '') === 'failed' ? 'error' : 'info');
        } catch (EngineException $e) {
            $this->grav['messages']->add(\W4OS\Views\Notice::html($this->failureText($e, "tasks: $id")), 'error');
        }
        $this->grav->redirectLangSafe($path, 303);
    }

    /**
     * The pages of the grid the site serves announced to the engine, as the manager asked it on the dashboard (the ones never
     * announced, or moved): what it leaves to do (a restart of the grid), the ones the grid keeps, said there.
     */
    private function announcePages(string $nonce): void
    {
        $path = $this->grav['uri']->path();
        if (! Utils::verifyNonce($nonce, 'w4os-pages') || ! $this->site()->canSettings()) {
            $this->grav['messages']->add($this->site()->translate('w4os.error_invalid_request'), 'error');
            $this->grav->redirectLangSafe($path, 303);
        }
        $this->done('w4os.admin_site_pages_announced', $path, notes: $this->site()->declarePages());
    }

    /**
     * The pages of the grid the site serves the engine was not told yet, for a manager who can announce them, each its address,
     * whether it moved and the label of its setting; none for another visitor, or when the engine cannot tell.
     *
     * @return list<array{url: string, moved: bool, label: string}>
     */
    private function pendingPages(): array
    {
        if (! $this->site()->canSettings()) {
            return [];
        }
        $pages = [];
        foreach ($this->site()->pendingPages() as $name => $page) {
            $pages[] = $page + ['label' => 'w4os.'.Site::SITE_PAGES[$name]['label']];
        }

        return $pages;
    }

    /** The language of the page (fr, pt-BR), for what is said or written in it. */
    private function language(): string
    {
        $language = $this->grav['language'];

        return (string) ($language->getLanguage() ?: ($language->getDefault() ?: 'en'));
    }

    /** A text of the language files with the values of its placeholders, as the health of the grid gives them. */
    private function said(string $key, array $params): string
    {
        return $this->site()->translate($key, $params);
    }

    /**
     * What a saved service says of the page of the site that handles it (the engine's meta.service: handledBy `site`, its block):
     * a warning when the site has no page at its path, or one without the block.
     *
     * @return list<string> the warnings, in the language of the visitor
     */
    private function servicePageNotes(string $group): array
    {
        try {
            ['values' => $values, 'meta' => $meta] = $this->site()->engine()->settingsPage($group);
        } catch (\Throwable) {
            return [];
        }
        $service = (array) ($meta['service'] ?? []);
        $block = (string) ($service['block'] ?? '');
        if (($service['handledBy'] ?? null) !== 'site' || $block === '') {
            return [];
        }
        $path = '/'.trim((string) ($values['path'] ?? ''), '/');
        [$type] = $this->site()->pageAt($path);
        $page = $this->grav['pages']->find($path);
        $holds = ($type !== false && Site::blockOfPage((string) $type) === str_replace('-', '_', $block))
            || ($page !== null && Site::holdsBlock((string) $page->rawMarkdown(), $block));

        return $holds ? [] : [$this->site()->translate($page === null && $type === false ? 'w4os.admin_service_no_page' : 'w4os.admin_service_no_block', [$path, $block])];
    }

    /**
     * The problems of the last health report of the grid, for the notice of the dashboard, with the address of the Health page;
     * none for whom the contract does not let read it, or when the report cannot be read (the Health page says why).
     *
     * @return array{count: int, labels: list<string>, url: string}
     */
    private function healthProblems(): array
    {
        $none = ['count' => 0, 'warnings' => 0, 'labels' => [], 'url' => '', 'trouble' => null];
        if (! $this->site()->canOperation('health')) {
            return $none;
        }
        try {
            return Site::healthProblems(Site::healthSaid($this->site()->engine()->health(), $this->said(...))) + ['url' => $this->site()->url('health'), 'trouble' => null];
        } catch (\Throwable $e) {
            // The engine that cannot be asked at all: why, for the manager
            return ['trouble' => Site::trouble($e) === null ? null : $this->failureText($e, 'health'), 'url' => $this->site()->url('health')] + $none;
        }
    }

    /**
     * The health of the grid and its addresses: checked again when the page asks it (`?refresh=1`), else the engine's last report;
     * why it could not tell, or could not check again (Site::healthReport()).
     *
     * @return array{health: ?array<string,mixed>, addresses: ?array<string,mixed>, error: ?string, refreshError: ?string}
     */
    private function health(): array
    {
        if (! $this->site()->canOperation('health')) {
            return ['health' => null, 'addresses' => null, 'error' => null, 'refreshError' => null];
        }
        $engine = $this->site()->engine();
        // Checked again when the page is asked so (its button), else the last report
        // Said in the language of the page (the texts of its lines)
        $report = Site::healthReport(fn (bool $refresh) => Site::healthSaid($engine->health($refresh), $this->said(...)), $this->grav['uri']->query('refresh') === '1',
            fn (\Throwable $e) => $this->failureText($e, 'health'));
        try {
            $addresses = $report['error'] === null ? $engine->addresses() : null;
        } catch (\Throwable) {
            $addresses = null;
        }

        // Each group its title, as the engine names it, in the language of the page; each row the page where its setting is changed
        foreach ((array) ($report['health']['groups'] ?? []) as $g => $group) {
            $report['health']['groups'][$g]['heading'] = Site::healthTitle((array) $group, fn (string $key) => $this->site()->translate($key));
            // How many errors and warnings it has, said in its title, and their tone
            [$errors, $warnings] = \W4OS\Views\HealthReport::counts((array) $group);
            $report['health']['groups'][$g]['tone'] = \W4OS\Views\HealthReport::tone($errors, $warnings);
            $report['health']['groups'][$g]['summary'] = Site::healthCounts($errors, $warnings, fn (string $key, int $count) => $this->site()->translate($key, [$count]));
            foreach ((array) ($group['rows'] ?? []) as $r => $row) {
                $report['health']['groups'][$g]['rows'][$r] = $this->placed((array) $row);
            }
        }

        return $report + ['addresses' => Site::addressesByPlace($addresses), 'problems' => Site::healthProblems((array) ($report['health'] ?? []))];
    }

    /** The stream of the avatar signed in, for itself (w4os-views PostsView): null when the engine describes none. */
    private function ownPosts(): ?\W4OS\Views\PostsView
    {
        $avatar = $this->site()->avatar();
        $posts = $avatar === null ? null : $this->site()->openApi()->postsOf();

        return $posts === null ? null : \W4OS\Views\PostsView::of($posts, (string) $avatar['uuid'], (string) $avatar['uuid'], $this->site()->level());
    }

    /**
     * The arguments of Engine::call() for a request of PostsView.
     *
     * @param array{string, string, array<string,mixed>, bool} $request
     * @return array{string, string, ?array<string,mixed>, array<string,scalar>, bool}
     */
    private function postRequest(array $request): array
    {
        [$method, $path, $data, $scoped] = $request;

        return [$method, $path, $method === 'DELETE' ? null : $data, [], $scoped];
    }

    /** An action of an avatar on a post of its own stream, from its profile page (a form with its nonce). */
    private function postAction(array $post): void
    {
        if (! Utils::verifyNonce((string) ($post['nonce'] ?? ''), 'w4os-post')) {
            $this->grav['messages']->add($this->site()->translate('w4os.error_nonce'), 'error');

            return;
        }
        $name = (string) $post['action'];
        try {
            $request = $this->ownPosts()?->request($name, (string) $post['post']) ?? throw new FormError('w4os.error_invalid_request');
            $this->site()->engine()->call(...$this->postRequest($request));
            $this->site()->forgetProfile((string) $this->site()->avatar()['name']);
            $this->done('w4os.'.\W4OS\Views\Done::key($name), $this->site()->profilePage());
        } catch (EngineException $e) {
            $this->grav['messages']->add(\W4OS\Views\Notice::html($this->failureText($e, "posts: $name")), 'error');
        } catch (FormError $e) {
            $this->grav['messages']->add(\W4OS\Views\Notice::html($this->errorText($e)), 'error');
        }
    }

    /**
     * An action of a manager on a row of the list of a page, or on the item of an item page (a form with its nonce): the engine's
     * operation, checked against the row as the engine has it now.
     */
    private function listAction(array $post): void
    {
        $header = $this->grav['page']->header();
        $item = isset($header->w4os_item);
        $options = (array) ($item ? $header->w4os_item : ($header->w4os_list ?? []));
        $route = $this->grav['page']->route();
        if (! Utils::verifyNonce((string) ($post['nonce'] ?? ''), 'w4os-list')) {
            $this->grav['messages']->add($this->site()->translate('w4os.error_nonce'), 'error');

            return;
        }
        $type = (string) ($options['type'] ?? '');
        // The engine's description of the list, or of the item (the same actions)
        $described = $item ? $this->site()->openApi()->itemOf($type) : $this->site()->openApi()->listOf($type);
        // The action, and the way chosen among the ones it offers (restart:now)
        [$name, $way] = explode(':', (string) ($post['action'] ?? ''), 2) + [1 => null];
        try {
            $row = $described === null ? [] : $this->site()->engine()->item($type, (string) ($post['id'] ?? ''), ! empty($described['scoped']));
            $action = array_column($described === null ? [] : \W4OS\Views\Rows::actions($described, $row, $this->site()->avatar()['uuid'] ?? null, $this->site()->level()), null, 'name')[$name] ?? null;
            $action === null && throw new FormError('w4os.error_invalid_request');
            // The page of the site that takes the token of a mail the action sends (`link`)
            [$method, $path, $data, $scoped] = \W4OS\Views\Rows::request($action, $row, (isset($action['link']) ? $this->site()->forms()->tokenAttributes((string) $action['link']) : []) + \W4OS\Views\ActionView::chosen($action, $way));
            $this->site()->engine()->call($method, $path, $data, [], $scoped);
            $type === 'avatars' && $this->site()->forgetProfile((string) ($row['name'] ?? ''));
            $query = $item
                ? http_build_query([(string) ($options['param'] ?? 'id') => \W4OS\Views\Rows::id($row)])
                : http_build_query(Lists::query(Lists::showing($described, isset($options['filters']) ? (array) $options['filters'] : null), $_GET, 1)['page'] + array_intersect_key($_GET, ['page' => 1]));
            $this->done('w4os.'.\W4OS\Views\Done::key($name), $route.($query === '' ? '' : "?$query"), [(string) ($row['name'] ?? '')]);
        } catch (EngineException $e) {
            $this->grav['messages']->add(\W4OS\Views\Notice::html($this->failureText($e, "$type: $name")), 'error');
        } catch (FormError $e) {
            $this->grav['messages']->add(\W4OS\Views\Notice::html($this->errorText($e)), 'error');
        }
    }

    /**
     * A form of the account of a visitor as the engine describes it (x-account: register, forgot, reset, resend), the site's part
     * done: its terms asked when the site has a terms page. Null for a form the engine has not.
     *
     * @return ?array<string,mixed>
     */
    private function accountForm(string $name): ?array
    {
        $terms = (string) ($this->site()->config()['register']['terms'] ?? '') !== '';

        return \W4OS\Views\AccountForm::of($this->site()->openApi(), $name, $terms ? ['terms'] : []);
    }

    /**
     * A form of the account on its page: the fields the engine describes after the page's own (its honeypot), what its address
     * gives (the token of a link) filled in, its button.
     */
    private function accountFields($form, string $name): void
    {
        if (($described = $this->accountForm($name)) === null) {
            return;
        }
        $own = array_filter((array) $form->get('fields'), fn ($field) => is_array($field) && ($field['type'] ?? '') === 'honeypot');
        $form->setFields($own + Items::account($described, fn (string $key) => $this->site()->translate($key)));
        foreach (\W4OS\Views\AccountForm::fromQuery($described) as $field) {
            $form->getData()->get($field) === null && $form->setData($field, (string) ($this->grav['uri']->query($field) ?? ''));
        }
        $form->set('buttons', array_map(fn (array $button) => ['value' => 'w4os.'.$described['submit']] + $button, (array) $form->get('buttons')));
    }

    /**
     * The pages the plugin serves for the grid (its profiles, its search, its guide, its splash...), each by the name of what it
     * is: route => title, for the choice of a page of the site.
     *
     * @return array<string,string>
     */
    private function servedTitles(): array
    {
        $routes = $this->site()->routes();
        $titles = [];
        foreach (Site::SITE_PAGES as $definition) {
            $route = (string) ($routes[$definition['route']] ?? '');
            $route === '' || $route === '/' || $titles[$route] = $this->site()->translate('w4os.'.$definition['label']);
        }

        return $titles;
    }

    /**
     * The links of the page of a form of an account (signIn, register, forgot, reset) to the other forms, as the engine says them:
     * the registration while the grid takes new avatars, the sign-in when nobody is signed in; each at the page the site has for it.
     *
     * @return list<array{url: string, label: string, intro: ?string}>
     */
    private function accountLinks(string $name): array
    {
        $site = $this->site();
        $form = \W4OS\Views\AccountForm::of($site->openApi(), $name);
        if ($form === null) {
            return [];
        }
        $routes = $site->routes();
        $login = $site->signInRoute();

        return Site::accountLinks($form, ['guest' => ! ($this->grav['user']->authenticated ?? false), 'open' => isset($routes['register'])],
            ['signIn' => $login, 'register' => $routes['register'] ?? null, 'forgot' => $routes['forgot'] ?? null]);
    }

    /** The link of the terms page of the registration. */
    private function termsLink(): string
    {
        // The terms page of the site (termsPage of x-admin.site)
        $chosen = (string) ($this->site()->config()['register']['terms'] ?? '');
        $href = (string) $this->site()->pageHref($chosen);

        return '<a href="'.htmlspecialchars($href).'" target="_blank">'.htmlspecialchars($chosen).'</a>';
    }

    /**
     * A message for the next page, and the redirect to it (the form is not sent twice by a reload).
     *
     * @param list<string|array<string,mixed>> $notes what is left to do, as the engine says it (its notices, shown after the message, as warnings)
     * @param ?string $text the message as the engine says it (a notice in the language of the page), instead of the one of the key
     */
    private function done(string $key, string $route, array $vars = [], array $notes = [], ?string $text = null): never
    {
        $this->grav['messages']->add($text === null ? $this->site()->translate($key, $vars) : \W4OS\Views\Notice::html($text), 'info');
        // The reminders shown with their button are kept: the button does what the engine said, never what is posted
        $actions = array_column(array_filter($notes, fn ($note) => is_array($note) && is_array($note['action'] ?? null)), 'action', 'code');
        $actions === [] || $this->grav['session']->w4os_reminders = $actions;
        foreach ($notes as $note) {
            $this->grav['messages']->add(\W4OS\Views\Notice::html($this->site()->notice(is_array($note) ? $note : (string) $note)).(is_array($note) ? Site::noticeButton($note, $this->site()->level(), Utils::getNonce('w4os-notice'), fn (string $key) => $this->site()->translate($key)) : ''), 'warning');
        }
        $this->grav->redirectLangSafe($route, 303);
        exit;
    }

    /** The text of a refusal in the language of the visitor; what the engine said stays in the log, in English. */
    private function errorText(FormError $e, string $asked = ''): string
    {
        $e->detail === '' || $this->grav['log']->info("w4os: {$e->key}: {$e->detail}");
        $engine = $e->getPrevious();
        // A failure of the engine, not a problem of what was asked: its status, what was asked; a refused key what to do
        if ($engine instanceof EngineException && ! $engine->answered()) {
            $line = Failure::line(Failure::of($engine), $asked === '' ? 'engine' : "engine: $asked");

            return $engine->trouble() === 'key' ? $line."\n".$this->site()->translate('w4os.admin_engine_key_refused') : $line;
        }

        return $this->site()->translate($e->key, $e->vars);
    }

    /** What a failure says on a page (errorText()): a problem of the engine as such, any other by its status. */
    private function failureText(\Throwable $e, string $asked): string
    {
        return match (true) {
            // A site with no engine to ask: said once by the page (onPageInitialized), in plain words
            \W4OS\Views\Unconnected::is($e) => $this->site()->translate('w4os.site_not_connected'),
            $e instanceof FormError => $this->errorText($e, $asked),
            $e instanceof EngineException => $this->errorText($this->site()->forms()->error($e), $asked),
            default => Failure::line(Failure::of($e), $asked),
        };
    }

    /**
     * What a site not connected to its grid says (Unconnected): a plain line to a visitor; to an administrator of the site (Grav's
     * own accounts, signed in), where its connection is set: its settings file and the key's, or the command on its server.
     */
    private function unconnectedText(): string
    {
        $user = $this->grav['user'] ?? null;
        $admin = $user !== null && ($user->authorize('admin.super') || $user->authorize('api.super'));

        return \W4OS\Views\Unconnected::text((bool) $admin, 'user/config/plugins/w4os.yaml (api_url, grid; the key in user/data/w4os/api.json)', $this->site()->texts());
    }

    /** @return array{uuid: string, name: string, level: int} */
    private function requireAvatar(): array
    {
        return $this->site()->avatar() ?? throw new FormError('w4os.error_forbidden');
    }

    /** The HTML of a block of the helpers; the search and the profile take their arguments from the address too. */
    private function block(string $name, array $args = []): string
    {
        $uri = $this->grav['uri'];
        $args += array_filter([
            'q' => $uri->query('q'),
            'topic' => $uri->query('topic'),
            'name' => $name === 'profile' ? $uri->query('name') : null,
            // The stream of a profile alone, when the page asks it (a viewer gets it so anyway, the helpers know it by its class)
            'feed_only' => $name === 'profile' ? $uri->query('feed_only') : null,
            // The category of the guide its cards open (?category=)
            'category' => $name === 'destination_guide' ? $uri->query('category') : null,
            // The page of the guide its categories open on, wherever the block is (the home)
            'guide_page' => \W4OS\Views\Blocks::name($name) === 'destination_guide' && isset($this->site()->routes()['guide']) ? $this->site()->path('guide', true) : null,
            // The map: its tiles on the site (Site::mapTile())
            'map_tiles' => \W4OS\Views\Blocks::name($name) === 'map' ? $this->site()->path('map_tiles') : null,
            // The message of the day welcomes the avatar signed in on the site by its name (the grid's own welcome otherwise)
            'avatar' => \W4OS\Views\Blocks::name($name) === 'motd' ? ($this->site()->avatar()['name'] ?? null) : null,
            // The class of the visitor, as the engine tells it (viewer or browser): the links of the block are the ones it takes (the
            // helpers see the site, not the visitor); one copy of a block per class is kept
            'client' => $this->site()->client(),
        ]);
        // A search: every parameter of its form the helpers list (Blocks::searchParameters()), as the page has them
        if (\W4OS\Views\Blocks::name($name) === 'search') {
            foreach (\W4OS\Views\Blocks::searchParameters() as $parameter) {
                $args[$parameter] ??= $uri->query($parameter);
            }
        }
        // The helpers translate their blocks: they are asked in the language of the page
        $language = $this->grav['language'];
        $args['lang'] = (string) ($language->getActive() ?: ($language->getDefault() ?: 'en'));
        // The pictures of the grid at the addresses of this site
        $args['assets'] = $this->site()->assetsUrl();
        // The links of the helpers to the pages of this site, in the language of the page
        $routes = $this->site()->routes();
        ($routes['search'] ?? '/') === '/' || $args['search_url'] = $this->site()->url('search');
        ($routes['profile'] ?? '/') === '/' || $args['web_profile_url'] = $this->site()->url('profile').'/[AGENT_NAME]';
        if ($name === 'profile' && empty($args['name']) && ($avatar = $this->site()->avatar())) {
            $args['name'] = str_replace(' ', '.', $avatar['name']);
        }

        $asked = \W4OS\Views\Blocks::asked($name, $args);
        if ($asked === null) {
            return '';
        }
        $this->blockFiles($asked[0]);

        // Its marker, the block in its place once all the blocks of the page are read at once (withBlocks())
        return '<!-- w4os:block '.base64_encode((string) json_encode($asked)).' -->';
    }

    /**
     * A text with the blocks of the helpers in place of their markers (block()): the ones not read yet asked all at once. A block
     * that cannot be read is said with the messages of the page; the block that is the whole page empty too.
     */
    private function withBlocks(string $html): string
    {
        if (! str_contains($html, '<!-- w4os:block ') || preg_match_all('/<!-- w4os:block ([A-Za-z0-9+\/=]+) -->/', $html, $found) === 0) {
            return $html;
        }
        $asked = [];
        foreach (array_unique($found[0]) as $i => $marker) {
            $block = isset($this->blocksShown[$marker]) ? null : json_decode((string) base64_decode($found[1][$i]), true);
            is_array($block) && is_string($block[0] ?? null) && is_array($block[1] ?? null) && $asked[$marker] = [$block[0], $block[1]];
        }
        foreach ($asked === [] ? [] : $this->site()->takeBlocks($asked) as $marker => $taken) {
            $name = $asked[$marker][0];
            if ($taken instanceof \W4OS\Views\BlockUnavailable) {
                $this->blockUnavailable($name, $taken->reason(fn (string $key, array $vars) => $this->site()->translate($key, $vars)), $taken->getMessage());
                $taken = '';
            }
            $taken = trim($taken);
            // The block that is the whole page (profile, guide, search) empty: the helpers gave nothing to show
            $taken === '' && $this->pageBlock() === $name && $this->blockUnavailable($name, 'No Content', 'empty answer');
            $this->blocksShown[$marker] = $taken;
        }

        return strtr($html, array_intersect_key($this->blocksShown, array_flip($found[0])));
    }

    /** The block of the helpers that is the whole page (its header w4os_block: profile, guide, search), null for another page. */
    private function pageBlock(): ?string
    {
        $block = (string) ($this->grav['page']->header()->w4os_block ?? '');

        return $block === '' ? null : \W4OS\Views\Blocks::name($block);
    }

    /**
     * The text of a page that shows blocks of the helpers (its shortcodes), rendered before the theme shows its messages (Grav
     * renders it when its template asks it, after them): the blocks it could not read are said with the messages of the page.
     */
    public function onTwigSiteVariablesLast(): void
    {
        $page = $this->grav['page'] ?? null;
        // A page of the site in a viewer: its own template, without the bar at the top and the footer of the theme
        $twig = $this->grav['twig'];
        if ($page !== null && Site::viewerFrame($this->site()->isViewer(), $twig->template ?? null, $page->template(), (string) ($page->templateFormat() ?: 'html'))) {
            $twig->twig_vars['w4os_framed'] = $twig->getPageTwigTemplate($page);
            $twig->template = 'w4os-viewer-frame.html.twig';
            // No room kept for a bar at the top that is not there (the theme's option of a fixed one, body_class())
            $this->grav['config']->set('theme.header-fixed', false);
        }
        $page !== null && ! $this->sitePage() && Site::shortcodeBlocks(($page === $this->splash ? '[w4os-home]' : '').$page->rawMarkdown()) !== []
            && $this->withBlocks((string) $page->content());
        $this->blockFailures === [] || $this->blockNotices();
    }

    /**
     * A block of the helpers that could not be read: logged (`logged`), and said on the page in its language (`reason`,
     * blockNotices()): before the theme shows its messages for the blocks of the text of the page, once the page is rendered for
     * the ones of its template.
     */
    private function blockUnavailable(string $name, string $reason, string $logged): void
    {
        $name = \W4OS\Views\Blocks::name($name);
        if (! isset($this->blockFailures[$name])) {
            $this->grav['log']->warning("w4os: the block $name of the helpers cannot be read: $logged");
            $this->blockFailures[$name] = $reason;
        }
    }

    /**
     * What the page says of its blocks that could not be read, in the zone of messages: to a manager the reason and a link to the
     * health of the grid, to a visitor that the page is unavailable for now when the block is the whole page (Blocks::notices()).
     */
    private function blockNotices(): void
    {
        $site = $this->site();
        $manager = $site->isManager();
        $health = $manager && isset($site->routes()['health']) && $site->canOperation('health') ? $site->path('health', true) : null;
        foreach (\W4OS\Views\Blocks::notices($this->blockFailures, $manager, $this->pageBlock(), $health, fn (string $key, array $vars) => $site->translate($key, $vars)) as $notice) {
            $this->grav['messages']->add($notice['text'], $notice['level']);
        }
        $this->blockFailures = [];
    }

    /** The styles and the script a block of the helpers needs, from the helpers the plugin bundles (View::blockFiles()). */
    private function blockFiles(string $name): void
    {
        \W4OS\Grav\Bundled::library();
        $view = \W4OS\Helpers\View\View::class;
        if (! class_exists($view) || ! method_exists($view, 'blockFiles')) {
            return;
        }
        $assets = $this->grav['assets'];
        $files = $view::blockFiles($name, $this->site()->client());
        foreach ($files['css'] as $file) {
            $assets->addCss(Site::helpersAsset($file));
        }
        foreach ($files['js'] as $file) {
            $assets->addJs(Site::helpersAsset($file), ['group' => 'bottom', 'loading' => 'defer']);
        }
        // The results of a search (a list with the detail of the item it selects): their files are the views' of every page (Assets::page())
    }

    /**
     * A list of the engine for a page (`w4os_list` in its front matter: type, the filters it shows, the ones it always asks, the
     * rows of a page): the list as the engine describes it, a page of its rows from the search, filters, sort and page of the
     * address.
     *
     * @param array<string,mixed> $options type, filters, fixed, per_page
     * @return array{list: ?array<string,mixed>, items: list<array<string,mixed>>, meta: array<string,mixed>, query: array<string,string>, error: ?string}
     */
    private function listing(array $options, ?array $get = null): array
    {
        $type = (string) ($options['type'] ?? '');
        $list = $this->site()->openApi()->listOf($type);
        // A list the engine does not describe
        $error = ['list' => $list, 'items' => [], 'meta' => [], 'query' => [], 'error' => Failure::line(Failure::status(501), "engine: $type")];
        if ($list === null) {
            return $error;
        }
        $list = Lists::showing($list, isset($options['filters']) ? (array) $options['filters'] : null);
        $perPage = (int) ($options['per_page'] ?? $this->config->get('plugins.w4os.manage.per_page') ?: $list['pageSize'] ?: 50);
        // A list of the machine (its simulators) shows the grid of the site only, when it is filtered by grid
        $fixed = (array) ($options['fixed'] ?? []);
        $grid = $this->site()->engine()->grid();
        empty($list['scoped']) && $grid !== '' && in_array('grid', array_column($this->site()->openApi()->listOf($type)['filters'] ?? [], 'name'), true) && $fixed += ['grid' => $grid];
        $query = Lists::query($list, $get ?? $_GET, $perPage, $fixed);
        try {
            [$items, $meta] = $this->site()->engine()->items($type, $query['api'], ! empty($list['scoped']));

            return ['list' => Lists::offering($list, $meta, $query['page']), 'items' => $items, 'meta' => $meta, 'query' => $query['page'], 'fixed' => $fixed, 'error' => null];
        } catch (EngineException $e) {
            return ['list' => $list, 'query' => $query['page'], 'fixed' => $fixed, 'error' => $this->failureText($e, $type)] + $error;
        }
    }

    /**
     * The cards of the dashboard, as the engine says them (the part `dashboard` of its admin, Site::dashboardPart()), in its order:
     * a block of the helpers (`block`); how many of a list (`type`) its `filter` keeps of all it knows, as a text of the catalog
     * (`text`: the regions online of the known ones); the counts of a list in one card (`filters`: one each); the first `rows` of
     * a list as it sorts them, each leading to its page. A list the visitor may not read, or the plugin has no page for, gives no
     * card.
     *
     * @return list<array<string,mixed>>
     */
    private function dashboard(): array
    {
        $cards = [];
        foreach (Site::dashboardPart($this->site()->openApi()->adminOf()['pages'])['cards'] as $card) {
            $card = (array) $card;
            $kind = (string) ($card['kind'] ?? '');
            $title = 'w4os.'.(string) ($card['title'] ?? '');
            if ($kind === 'block') {
                $cards[] = ['kind' => 'block', 'block' => (string) $card['block'], 'title' => $title, 'args' => []];
                continue;
            }
            $type = (string) ($card['type'] ?? '');
            $key = Site::listPage($type);
            $options = $key === null ? [] : (array) ($this->site()->pageHeader($key)['w4os_list'] ?? []);
            if ($options === [] || ! $this->site()->can($type, 'read')) {
                continue;
            }
            $url = fn (array $query) => $this->site()->url($key).($query === [] ? '' : '?'.http_build_query($query));
            $count = function (array $filter) use ($options, $url): array {
                $data = $this->listing(['per_page' => 1] + $options, $filter);

                return ['list' => $data['list'], 'filter' => $data['query'], 'url' => $url($data['query']), 'error' => $data['error'],
                    'total' => $data['error'] === null ? (int) ($data['meta']['total'] ?? count($data['items'])) : null];
            };
            if ($kind === 'counts') {
                $counts = array_map(fn ($filter) => $count((array) $filter), array_values((array) ($card['filters'] ?? [])));
                $all = $count([]);
                $cards[] = ['kind' => 'counts', 'page' => $key, 'title' => $title, 'list' => $counts[0]['list'] ?? null, 'url' => $url([]), 'total' => $all['total'], 'counts' => $counts,
                    'error' => array_values(array_filter(array_column($counts, 'error')))[0] ?? null];
                continue;
            }
            if ($kind === 'count') {
                $all = $count([]);
                $part = $count((array) ($card['filter'] ?? []));
                $cards[] = ['kind' => 'count', 'page' => $key, 'title' => $title, 'list' => $all['list'], 'text' => 'w4os.'.(string) ($card['text'] ?? 'label_value'),
                    'part' => $part['total'], 'total' => $all['error'] === null && $part['error'] === null ? $all['total'] : null,
                    'url' => $url([]), 'partUrl' => $part['url'], 'error' => $all['error'] ?? $part['error']];
                continue;
            }
            if ($kind !== 'rows') {
                continue;
            }
            $rows = max(1, (int) ($card['rows'] ?? 5));
            $data = $this->listing(['per_page' => $rows] + $options, []);
            $item = Site::itemPage($key);
            $cards[] = [
                'kind' => 'rows',
                'page' => $key,
                'title' => $title,
                'list' => $data['list'],
                'url' => $url([]),
                'items' => $data['items'],
                'item' => $item === null ? null : ['url' => $this->site()->url($item), 'param' => (string) ($this->site()->pageHeader($item)['w4os_item']['param'] ?? 'id')],
                'error' => $data['error'],
            ];
        }

        return $cards;
    }

    /**
     * The web profile of an avatar (/profile/First.Last): titled with its name, a 404 for a name that is no avatar's. The profile
     * page alone (/profile, my avatar in the menu) is the one of the avatar signed in; for a visitor, the sign-in: here when it is
     * the login page of the site (as the Login plugin shows it on a protected page), else on that page.
     */
    private function profilePage(string $name): void
    {
        $page = $this->grav['page'];
        if ($name === '') {
            $own = $this->site()->avatar();
            if ($own === null) {
                $path = $this->grav['uri']->path();
                if ($this->site()->signInRoute() !== $path || ! isset($this->grav['login']) || $this->grav['login']->getPage('login') === null) {
                    $this->grav->redirectLangSafe($this->site()->signInRoute());
                }
                // The Login plugin's own page (the one at its route): the profile page is the page at this one
                $login = $this->grav['login']->getPage('login');
                unset($this->grav['page']);
                $this->grav['page'] = $login;
                $this->grav['twig']->twig_vars['form'] = new \Grav\Plugin\Form\Form($login);

                return;
            }
            $name = str_replace(' ', '.', (string) $own['name']);
        }
        $error = null;
        try {
            $avatar = $name === '' ? null : $this->site()->forms()->avatar(str_replace('.', ' ', $name));
        } catch (FormError $e) {
            [$avatar, $error] = [null, $e];
        }
        $this->profiled = $avatar;
        // A grid that cannot be reached is no missing profile
        $avatar === null
            ? $page->modifyHeader('http_response_code', Site::profileStatus($error))
            : $page->title((string) $avatar['name']);
    }

    /**
     * The steps of a newcomer drawn by the views (StartSteps), from the avatar signed in (logged in-world once when it has a last
     * visit, unknown when the engine does not say) and the pages of the site; the site's texts above and under them (HTML).
     */
    private function startHtml(?string $title, string $level, string $content, string $footer): string
    {
        $site = $this->site();
        $avatar = self::current() ?? [];
        $uri = $site->loginUri();
        $routes = $site->routes();

        return \W4OS\Views\StartSteps::html(\W4OS\Views\StartSteps::of($avatar !== [], array_key_exists('lastSeen', $avatar) ? $avatar['lastSeen'] !== null : null, $site->registrationOpen()), [
            'avatar' => $avatar === [] ? null : (string) ($avatar['name'] ?? ''), 'profile' => $site->profilePage(),
            // The pages of the site in the language of the page (its links, as every link of the site)
            'register' => isset($routes['register']) ? (string) $site->links()->build($routes['register']) : null, 'signIn' => (string) $site->links()->build($site->signInRoute()),
            'uri' => $uri, 'place' => $site->place($uri), 'addGrid' => $site->addGrid()['hop'] ?? null, 'client' => $site->client(), 'buttons' => Site::BUTTONS,
            'title' => $title, 'level' => $level, 'content' => $content, 'footer' => $footer,
        ], $site->texts());
    }

    /** A picture of the grid that never shows broken: its picture, else for a person the engine's silhouette, faint (Site::pictureTag()). */
    private function pictureTag(?string $uuid, ?string $default = null, string $class = '', int $size = 32): string
    {
        return Site::pictureTag(Site::hasPicture($uuid) ? $this->site()->picture($uuid, $default) : null, $default === 'person' ? ($this->site()->silhouetteUrl() ?? $this->site()->picture(null, 'person')) : null, $class, $size ?: null);
    }

    /**
     * The page of the profile the address names (/profile/First.Last, the avatar signed in on /profile), as the engine gives it
     * (`GET /avatars/{name}/profile`, the sections of a viewer in a viewer's panel), drawn by Site::profileHtml(), its name its title
     * when the page has none of its own (`titled`: a viewer's panel); what the engine said when it fails.
     */
    private function profileHtml(string $compose, ?\W4OS\Views\PostsView $view, bool $titled = false): string
    {
        $name = trim(str_replace(' ', '.', (string) ($this->profiled['name'] ?? $this->pageArgs()['name'] ?? '')));
        $options = [
            't' => fn (string $key, array $vars = []) => $this->site()->translate('w4os.'.$key, $vars),
            'language' => $this->language(),
            'picture' => fn (?string $picture, ?string $default, string $of) => $this->pictureTag($picture, $default, 'profile-photo', 256),
            'profile' => fn (string $other) => $this->site()->profilePage($other),
            'teleport' => fn (string $link, string $label) => $this->site()->tpLink($link, $label),
            // Its name its title in a viewer's panel; on a page of the theme, the theme's title
            'title' => $titled,
        ];
        try {
            $document = $name === '' ? null : $this->site()->engine()->call('GET', '/avatars/'.rawurlencode($name).'/profile', null, $this->site()->isViewer() ? ['client' => 'viewer'] : []);
        } catch (EngineException $e) {
            // A site not connected: said once, by the page (onPageInitialized)
            if (\W4OS\Views\Unconnected::is($e)) {
                return '';
            }

            return $e->status === 404 ? Site::profileHtml(null, $options, '', '') : '<div class="w4os-block w4os-block-profile"><p class="profile-none">'.htmlspecialchars($this->failureText($e, 'profile')).'</p></div>';
        }
        $page = $document === null ? null : (array) ($document['data']['attributes'] ?? []);

        return Site::profileHtml($page, $options, (string) $this->grav['uri']->query('section'), $this->site()->profilePage((string) ($page['name'] ?? $name)), $compose,
            $view === null ? null : fn (string $post) => $this->grav['twig']->processTemplate('w4os/post-actions.html.twig', ['view' => $view, 'post' => $post]));
    }

    /**
     * The arguments of the block of a page of the grid the site serves: the name of a profile and the topic of a search from the path
     * (/profile/First.Last, /search/places), the rest from the query.
     *
     * @return array<string,string>
     */
    private function pageArgs(): array
    {
        [$type, $rest] = $this->site()->pageAt($this->grav['uri']->path());

        return match ($type) {
            'profile' => ['name' => $rest],
            'search' => $rest !== '' ? ['topic' => $rest] : [],
            // The map is the page: the whole height left in the window
            'map' => ['fill' => 'true'],
            default => [],
        };
    }

    /**
     * The item of the page of an item (?id=, or the id its form posts; w4os_item in its front matter): its description by the
     * engine (Contract::itemOf()), the item, the roles of the visitor for it.
     *
     * @return array{type: string, list: ?string, form: ?array<string,mixed>, item: ?array<string,mixed>, roles: list<string>, error: ?string, lists: list<array<string,string>>, tab: ?string}
     */
    private function item(): array
    {
        static $page = null;
        if ($page === null) {
            $options = (array) ($this->grav['page']->header()->w4os_item ?? []);
            $type = (string) ($options['type'] ?? '');
            $list = $this->site()->openApi()->listOf($type) ?? [];
            $page = ['type' => $type, 'page' => (string) ($options['page'] ?? 'edit'), 'own' => ! empty($options['own']), 'param' => (string) ($options['param'] ?? 'id'), 'list' => isset($options['list']) ? (string) $options['list'] : null, 'back' => $list['pages']['edit']['back']['label'] ?? null, 'form' => $this->site()->openApi()->itemOf($type), 'item' => null, 'view' => null, 'roles' => [], 'error' => null, 'groups' => [], 'changeable' => false, 'edit' => false];
            $uri = $this->grav['uri'];
            // The lists of its own its page shows as tabs, as the engine says (x-list pages: the parcels of a region, each its type, the
            // filter that keeps it to the item), named by their own texts; the one asked (?tab=)
            $lists = [];
            foreach ((array) ($list['pages'][$page['page']]['lists'] ?? []) as $own) {
                $texts = (array) (is_array($own) && isset($own['type'], $own['filter']) ? ($this->site()->openApi()->listOf((string) $own['type'])['texts'] ?? null) : null);
                $texts === [] || $lists[] = ['type' => (string) $own['type'], 'filter' => (string) $own['filter'], 'label' => (string) ($texts['title'] ?? $own['type']),
                    'search' => (string) ($texts['placeholder'] ?? 'search'), 'empty' => (string) ($texts['empty'] ?? 'list_empty'), 'count' => (string) ($texts['count'] ?? '')];
            }
            $tab = (string) $uri->query('tab');
            $page += ['lists' => $lists, 'tab' => in_array($tab, array_column($lists, 'type'), true) ? $tab : null];
            // Its UUID: in the address (?id=, or the parameter of the page: ?avatar=), posted by its form or by an action
            $param = (string) ($options['param'] ?? 'id');
            // The avatar signed in on the page of its own (`own`)
            $id = $page['own'] ? (string) ($this->site()->avatar()['uuid'] ?? '') : trim((string) ($uri->post("data.$param") ?: $uri->post('id') ?: $uri->query($param)));
            try {
                $page['item'] = $id === '' || $page['form'] === null ? null : ($this->site()->engine()->item($type, $id, ! empty($page['form']['scoped'])) ?: null);
            } catch (EngineException $e) {
                $page['error'] = $e->status === 404 ? null : $this->failureText($e, $type);
            }
            if ($page['item'] !== null) {
                // Its form for the visitor (w4os-views FormView): who it is to the item, the fields it sees, the ones it changes (of its
                // level, the contract's)
                $view = \W4OS\Views\FormView::of($page['form'], $page['item'], $this->site()->avatar()['uuid'] ?? null, $this->site()->isManager(), $this->site()->level());
                $page['view'] = $view;
                $page['roles'] = $view->roles;
                $page['groups'] = $view->groups;
                $page['changeable'] = $view->changeable;
                // The page shows the item; its form (&edit=1, or posted) the fields the visitor changes
                $page['edit'] = $page['changeable'] && ($page['own'] || $uri->query('edit') !== null || $uri->post('__form-name__') === 'w4os-item');
            }
        }

        return $page;
    }

    /**
     * A form of the site from the form of the viewer (w4os-views FormView): its fields, filled with the values of the item, and the
     * conditions its script shows or hides them by as it is changed (js/conditions.js).
     */
    private function viewForm($form, \W4OS\Views\FormView $view, bool $shown = false, string|array $base = '', array $fixed = [], array $pages = [], array $locked = [], ?array $headings = null): void
    {
        $base = $base !== '' ? $base : rtrim((string) $this->grav['uri']->rootUrl(true), '/');
        // The pages of the site chosen by typing, a web address shown whole as it is chosen
        $this->grav['assets']->addJs('plugin://w4os/vendor/npm-asset/tom-select/dist/js/tom-select.popular.min.js', ['group' => 'bottom', 'loading' => 'defer']);
        $this->grav['assets']->addJs('plugin://w4os/js/web-address.js', ['group' => 'bottom', 'loading' => 'defer']);
        // A setting locked now, opened by its padlock
        $locked === [] || $this->grav['assets']->addJs('plugin://w4os/js/locked.js', ['group' => 'bottom', 'loading' => 'defer']);
        $fields = Items::fields($view, $shown, fn (string $key) => $this->site()->translate($key), $base, $fixed, $pages,
            // A setting set on a page of its own: the page of the plugin that shows its part
            function (array $place): ?string {
                $pages = $this->site()->openApi()->adminOf()['pages'];
                $type = Site::settingPage($pages, $place);

                // On the tab of its field where the page has several
                return $type !== null && isset($this->site()->routes()[$type]) ? $this->site()->url($type).Site::placeTab($pages, $type, $place) : null;
            }, $locked, $headings);
        $form->setFields($fields);
        foreach (Items::values($fields, $view->values) as $key => $value) {
            $form->getData()->get($key) === null && $form->setData($key, $value);
        }
        // What the options of the grid set, as it is (several addresses one by line)
        foreach ($shown ? $view->shown : [] as $field) {
            $value = $view->item[$field['name']] ?? '';
            $form->setData($field['name'], is_array($value) ? implode("\n", array_map('strval', $value)) : $value);
        }
        // The script of the form for its conditions, and for the parts a Use default hides
        $conditions = Items::conditions($view);
        ($conditions === [] && ! Items::defaulted($view)) || $form->set('attributes', ['data-w4os-conditions' => json_encode($conditions, JSON_UNESCAPED_SLASHES)] + (array) $form->get('attributes'));
    }

    /** The form of the page of an item: the engine's fields (x-form) as the visitor sees and changes them, filled with the item. */
    private function itemForm($form): void
    {
        $page = $this->item();
        if ($page['form'] === null || $page['item'] === null) {
            return;
        }
        $this->viewForm($form, $page['view']);
        // The button next to Save leads back to the page of the item
        $buttons = (array) $form->get('buttons');
        foreach ($buttons as $i => $button) {
            ($button['id'] ?? '') === 'w4os-view-item' && ($buttons[$i]['url'] = $this->grav['page']->url().'?'.http_build_query([$page['param'] => \W4OS\Views\Rows::id($page['item'])]));
        }
        $form->set('buttons', $page['changeable'] ? $buttons : []);
    }

    /**
     * The avatars whose name has what a manager types (the avatar picker of the forms), as JSON: their UUID, name and picture; the
     * accounts of the services left out.
     */
    /**
     * The models a rule picks as it is changed, before it is saved (the preview of the form of the models, js/models-preview.js):
     * the filters the engine gives the preview (`match`, `pattern`, `list`), the others left out; its HTML, for whom reads the rule.
     *
     * @param array<string,mixed> $filters
     */
    private function modelsPreview(array $filters): never
    {
        $rule = $this->modelsRule();
        if ($rule['preview'] === null) {
            http_response_code(403);
            exit;
        }
        $asked = [];
        foreach ((array) $rule['preview']['filters'] as $name) {
            isset($filters[$name]) && is_scalar($filters[$name]) && $asked[$name] = mb_substr(trim((string) $filters[$name]), 0, 2000);
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo $this->grav['twig']->processTemplate('w4os/models-preview.html.twig', ['models' => $this->site()->models($asked), 'rule' => $rule]);
        exit;
    }

    /**
     * A row of the health with the address of the page where its setting is changed (`settingUrl`), for a visitor who may open
     * that page; the row as it is otherwise.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function placed(array $row): array
    {
        $site = $this->site();
        $type = isset($row['part']) && is_array($row['part']) && $site->sees($row['part'])
            ? Site::settingPage($site->openApi()->adminOf()['pages'], $row)
            : null;

        return $type !== null && isset($site->routes()[$type]) ? $row + ['settingUrl' => $site->url($type)] : $row;
    }

    /**
     * One line of the health checked again now (the engine's check of that line), as the page draws it, for whom reads the health
     * (js/health.js); why it could not be checked, as text, with a 502.
     */
    private function healthLine(string $id): never
    {
        $this->site()->canOperation('health') || (http_response_code(403) && exit);
        header('Cache-Control: no-store');
        try {
            $row = $this->placed(['id' => $id] + Site::rowSaid($this->site()->engine()->healthCheck($id), $this->said(...)));
        } catch (\Throwable $e) {
            http_response_code(502);
            header('Content-Type: text/plain; charset=utf-8');
            echo $e->getMessage();
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo $this->grav['twig']->processTemplate('w4os/health-row.html.twig', ['row' => $row]);
        exit;
    }

    private function avatarsFound(string $search): never
    {
        $found = [];
        if (mb_strlen(trim($search)) >= 2) {
            try {
                [$items] = $this->site()->engine()->items('avatars', ['search' => trim($search), 'filter[technical]' => 'no', 'sort' => 'name', 'page[size]' => 20]);
                foreach ($items as $avatar) {
                    $found[] = ['value' => (string) ($avatar['uuid'] ?? ''), 'text' => (string) ($avatar['name'] ?? ''), 'picture' => Site::hasPicture($avatar['profileImage'] ?? null) ? $this->site()->picture($avatar['profileImage'], 'person') : ($this->site()->silhouetteUrl() ?? $this->site()->picture(null, 'person')), 'none' => ! Site::hasPicture($avatar['profileImage'] ?? null)];
                }
            } catch (EngineException) {
                $found = [];
            }
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($found, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** @return ?array<string,mixed> an avatar of the grid by its UUID (its name and picture for a field), null when none */
    private function avatarOf(string $uuid): ?array
    {
        static $known = [];
        if (! array_key_exists($uuid, $known)) {
            try {
                $known[$uuid] = $uuid === '' ? null : ($this->site()->engine()->item('avatars', $uuid) ?: null);
            } catch (EngineException) {
                $known[$uuid] = null;
            }
        }

        return $known[$uuid];
    }

    /**
     * The avatar signed in, as the engine has it now (the account page), once per request.
     *
     * @return ?array<string,mixed>
     */
    public static function current(): ?array
    {
        if (self::$current === null) {
            $site = new Site(\Grav\Common\Grav::instance());
            $avatar = $site->avatar();
            try {
                self::$current = $avatar === null ? [] : $site->forms()->avatar($avatar['uuid']);
            } catch (FormError $e) {
                self::$current = [];
                self::$currentError = $e;
            }
        }

        return self::$current ?: null;
    }

    private function site(): Site
    {
        return $this->site ??= new Site($this->grav);
    }
}
