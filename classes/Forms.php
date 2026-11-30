<?php

namespace W4OS\Grav;

use W4OS\Engine\Client\Engine;
use W4OS\Engine\Client\EngineException;
use W4OS\Views\AccountForm;

/**
 * What the forms of the site ask of the engine: register an avatar, confirm its email, forgotten password, the account of the
 * avatar signed in, the avatars for the managers of the grid. The rules of the names, the passwords and the models are the
 * engine's; only what the form itself adds (the password typed twice, the terms) is checked here.
 * Plain PHP: a refusal is a FormError that carries the key of its text in the language files, from the code of the engine's problem.
 */
final class Forms
{


    /**
     * @param array<string,mixed> $config the settings of the plugin
     * @param \Closure(string $type): string $link the absolute address of a page of the plugin (register, confirm, reset...)
     */
    public function __construct(private Engine $engine, private array $config, private \Closure $link) {}

    /** Whether the engine mails the links; off on a test site, where the links of a registration are shown instead. */
    public function sends(): bool
    {
        return (bool) ($this->config['send_mail'] ?? true);
    }

    /**
     * A form of the account of a visitor (x-account of the engine: register, forgot, reset, resend) sent to its operation: what
     * the form has the site check and add (AccountForm::sent()), then what it says for the outcome (AccountForm::outcome()).
     *
     * @param array<string,mixed> $form the form (AccountForm::of())
     * @param array<string,mixed> $data what was posted
     * @param array<string,string> $pages the link of each page of the site a field is about (`terms`), for the text of its refusal
     * @return array{outcome: string, key: string, params: list<string>, link: ?int, level: string, avatar: array<string,mixed>, notice: ?array<string,mixed>}
     */
    public function account(array $form, array $data, array $pages = []): array
    {
        $sent = AccountForm::sent($form, $data, [
            'link' => fn (string $page) => $this->tokenLink($page),
            'sends' => $this->sends(),
            'confirm' => (bool) ($this->config['register']['confirm_email'] ?? true),
        ]);
        if ($sent['refused'] !== null) {
            throw new FormError('w4os.'.$sent['refused']['key'], vars: isset($sent['refused']['site']) ? [(string) ($pages[$sent['refused']['site']] ?? '')] : []);
        }
        $request = AccountForm::request($form);
        try {
            $document = $this->engine->call($request['method'], $request['path'], ['type' => $request['type'], 'attributes' => $sent['attributes']]);
        } catch (EngineException $e) {
            // A problem the form keeps quiet (nobody has this name or email): the visitor is told the same as when it is done
            if (! AccountForm::quiet($form, $e->problemCode)) {
                throw $this->error($e);
            }
            $document = [];
        }

        return AccountForm::outcome($form, $document, $this->sends());
    }

    /**
     * An avatar a manager makes (the form of its creation, Contract::creationOf()): what the form was given only, active at once, as
     * w4os-wp makes it from its admin; no mail to confirm.
     *
     * @param array<string,mixed> $attributes firstName, lastName, email, password, model
     * @return array<string,mixed> the avatar made
     */
    public function create(array $attributes): array
    {
        $given = array_filter(array_map(fn ($value) => is_string($value) ? trim($value) : $value, $attributes), fn ($value) => $value !== null && $value !== '');
        isset($attributes['password']) && $given['password'] = (string) $attributes['password'];
        [$avatar] = $this->ask(fn () => $this->engine->createAvatar($given + ['active' => true]));

        return $avatar;
    }

    /** @return array<string,mixed> the avatar, now active, or with its new email */
    public function confirm(string $token): array
    {
        return $this->ask(fn () => $this->engine->confirmEmail(trim($token)));
    }

    /** The same, the whole answer of the engine: what the token confirmed too (meta emailChanged: the new email of an avatar). */
    public function confirmation(string $token): array
    {
        return $this->ask(fn () => $this->engine->call('POST', '/email-confirmations/complete', ['type' => 'email-confirmations', 'attributes' => ['token' => trim($token)]]));
    }

    /**
     * Sign an avatar in.
     *
     * @return array<string,mixed> the avatar
     */
    public function signIn(string $login, string $password): array
    {
        return $this->ask(fn () => $this->engine->signIn($login, $password));
    }

    /** @return array<string,mixed> the avatar */
    public function avatar(string $uuid): array
    {
        return $this->ask(fn () => $this->engine->avatar($uuid));
    }

    /**
     * What the site adds to a request of the engine that mails a link with a token: the page that takes it, and whether the
     * engine sends the mail.
     *
     * @param string $type the page (reset, confirm)
     * @return array{link: string, send?: false}
     */
    public function tokenAttributes(string $type): array
    {
        return ['link' => $this->tokenLink($type)] + ($this->sends() ? [] : ['send' => false]);
    }

    /**
     * The address of a page that takes a token, `{token}` where the engine puts it.
     *
     * @param array<string,scalar> $query more of the address
     */
    public function tokenLink(string $type, array $query = []): string
    {
        $url = ($this->link)($type);

        return $url.(str_contains($url, '?') ? '&' : '?').($query === [] ? '' : http_build_query($query).'&').'token={token}';
    }

    /** A call to the engine, its problems as form errors. */
    private function ask(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (EngineException $e) {
            throw $this->error($e);
        }
    }

    /**
     * The text of a problem: the key the catalog of the engine gives its code (Catalog::errorKey(), the resource it is about named
     * when the catalog has it: error_not_found_avatar), the one of its kind for a code it has no text for; what the engine says
     * (English) goes with it, for the log.
     */
    public function error(EngineException $e): FormError
    {
        $key = \W4OS\Engine\I18n\Catalog::errorKey($e->problemCode, (string) ($e->problem['resource'] ?? ''));
        isset(\W4OS\Engine\I18n\Catalog::MESSAGES[$key]) || $key = $e->status >= 500 ? 'error_internal_error' : 'error_invalid_request';

        return new FormError('w4os.'.$key, $e->getMessage(), $e);
    }
}
