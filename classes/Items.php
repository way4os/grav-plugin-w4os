<?php

namespace W4OS\Grav;

use W4OS\Views\FormView;

/**
 * The form of an item of the engine for Grav's Form plugin: its inputs from the form of the viewer (w4os-views FormView, which says
 * who the viewer is to the item, the fields it sees and changes, and what a posted form changes), the choices the engine gives the
 * fields of a form of the site, and a form without some of its fields.
 */
final class Items
{
    /**
     * The fields of the form of an item for Grav's Form plugin, from its form for the viewer (w4os-views FormView): the fields it
     * changes, each as an input of its type, their groups as tabs (one group: its fields alone), the id of the item hidden; the ones
     * whose condition the item does not meet marked `w4os-unmet`, for the script of the form to show them as it is changed. With
     * `shown` (a form of settings), what the options of the grid set too, in their place, unchangeable; the tip of a field under its
     * label, its details (several points said in full with `translate`) under it, a path on the address it is under (`base`: the
     * one, meta.service.prefix, or by name, `site` and `helpers`).
     *
     * @param ?\Closure(string): string $translate the text of a key of the catalog
     * @param array<string,array{reason: string|array<string,mixed>, file: ?string, text: string}> $fixed the settings this site cannot write, by field: why (a notice of the engine),
     *     and the line to add by hand in that file (meta.fixed of the engine)
     * @param array<string,string> $pages the pages of the site the address of a page of the grid is chosen among: address => title
     * @param array<string,array{reason: array<string,mixed>}> $locked the settings locked now, by field (meta.locked of the engine): disabled,
     *     a padlock beside them that opens them and says why once (js/locked.js)
     * @param ?list<string> $headings a tab of the admin (x-admin `headings`: `titles`; page › sections, its tabs › headings): the groups
     *     of its form under plain titles, none for the ones named as the tab (these labels, keys of the catalog); null, as tabs (an
     *     item's form, the profile)
     * @return array<string,array<string,mixed>>
     */
    public static function fields(FormView $view, bool $shown = false, ?\Closure $translate = null, string|array $base = '', array $fixed = [], array $pages = [], ?\Closure $placed = null, array $locked = [], ?array $headings = null): array
    {
        $changed = array_column($view->fields, 'name');
        $readOnly = $shown ? array_column($view->shown, 'name') : [];
        $groups = [];
        foreach ((array) ($view->form['fields'] ?? []) as $field) {
            if (isset($fixed[$field['name']]) && in_array($field['name'], $changed, true)) {
                // Not changed here: why, and the line to add by hand
                $line = $fixed[$field['name']];
                // Why, in the language of the page: a notice of the engine (its code and params), or its text
                $reason = Site::noticeText(is_array($line['reason'] ?? null) ? $line['reason'] : (string) ($line['reason'] ?? ''), $translate ?? fn (string $key) => $key);
                $input = array_diff_key(self::input($field, $translate, $base), ['validate' => 1, 'help' => 1]);
                // Its parts too (a database)
                foreach ($input['fields'] ?? [] as $name => $part) {
                    $input['fields'][$name] = ['disabled' => true] + array_diff_key($part, ['validate' => 1]);
                }
                $input = ['disabled' => true, 'help' => $reason] + $input;
                ($field['type'] ?? '') === 'web-address' && $input = self::withPages($input, (string) $field['name'], (array) ($view->item[$field['name']] ?? []), $pages);
                $groups[$field['group']][$field['name']] = FormView::met($field, $view->item) ? $input : self::hidden($input);
                $groups[$field['group']][$field['name'].'_fixed'] = ['type' => 'display', 'label' => self::snippetLabel(['file' => (string) ($line['file'] ?? '')], $translate),
                    'content' => "```ini\n".rtrim((string) ($line['text'] ?? ''))."\n```", 'markdown' => true,
                    'outerclasses' => 'w4os-snippet w4os-snippet-for-'.$field['name'].(FormView::met($field, $view->item) ? '' : ' w4os-unmet')];
                continue;
            }
            if (in_array($field['name'], $changed, true)) {
                $input = self::input($field, $translate, $base);
                // A database whose default is kept now: its parts hidden
                if (! empty($view->values[$field['name']]['useDefault'])) {
                    foreach ($input['fields'] ?? [] as $name => $part) {
                        isset($part['outerclasses']) && $input['fields'][$name]['outerclasses'] .= ' w4os-unmet';
                    }
                }
                // A field the values of the form hide for now (its condition), shown by the script of the form as they change: not
                // required while hidden (the engine checks what it is sent)
                if (! FormView::met($field, $view->item)) {
                    unset($input['validate']['required']);
                    if (($input['validate'] ?? null) === []) {
                        unset($input['validate']);
                    }
                    $input = self::hidden($input);
                }
                // The settings of its service on a page of their own (`settings`): a link to it under its label, named for that page
                if (isset($field['settings']['part']) && $placed !== null && ($url = $placed(['part' => (array) $field['settings']['part']])) !== null) {
                    $input['w4os_link'] = ['url' => $url, 'text' => 'w4os.'.$field['settings']['title']];
                }
                // On and not to be switched off while its condition is met (the search engine for the web search page of the helpers):
                // why, under it (a box has no label column; FormView::changes() never sends it)
                FormView::forced($field, $view->item) && $input = ['disabled' => true, 'default' => true, 'description' => 'w4os.'.$field['forcedOn']['reason']] + $input;
                // Locked: disabled, so never sent until its padlock opens it; why, said when it is opened
                isset($locked[$field['name']]) && $input = ['disabled' => true, 'datasets' => ['w4os-locked' => Site::noticeText((array) $locked[$field['name']]['reason'], $translate ?? fn (string $key) => $key),
                    'w4os-unlock' => ($translate ?? fn (string $key) => $key)('w4os.action_edit')]] + $input;
                // The whole address a web address gives, under its inputs (FormView::finalUrl())
                ($field['type'] ?? '') === 'web-address' && $input['w4os_final'] = FormView::finalUrl($field, (array) ($view->item[$field['name']] ?? []));
                $groups[$field['group']][$field['name']] = $input;
            } elseif (in_array($field['name'], $readOnly, true) && ($field['type'] ?? '') === 'value') {
                $groups[$field['group']][$field['name']] = self::value($field, $view, $translate, $placed);
            } elseif (in_array($field['name'], $readOnly, true)) {
                $input = ['disabled' => true] + array_diff_key(self::input($field, $translate, $base), ['validate' => 1]);
                // Its parts too (a web address: its way, its page, its path, its address)
                foreach ($input['fields'] ?? [] as $name => $part) {
                    $input['fields'][$name] = ['disabled' => true] + array_diff_key($part, ['validate' => 1]);
                }
                // Chosen on a page of its own (`place`): a link to it under its label, named for that page
                if (isset($field['place']) && $placed !== null && ($url = $placed((array) $field['place'])) !== null) {
                    $input['w4os_link'] = ['url' => $url, 'text' => 'w4os.'.(string) ($field['place']['title'] ?? '')];
                }
                ($field['type'] ?? '') === 'web-address' && $input['w4os_final'] = FormView::finalUrl($field, (array) ($view->item[$field['name']] ?? []));
                $groups[$field['group']][$field['name']] = FormView::met($field, $view->item) ? $input : self::hidden($input);
            } else {
                continue;
            }
            // A page of the site: the pages to choose from, the one chosen kept when it is none of them; none chosen is its default
            if (($field['type'] ?? '') === 'page') {
                $chosen = rtrim((string) ($view->item[$field['name']] ?? ''), '/');
                $groups[$field['group']][$field['name']]['options'] = ['' => isset($field['empty']) ? ($translate ?? fn ($key) => $key)('w4os.'.$field['empty']) : ''] + $pages + ($chosen === '' || isset($pages[$chosen]) ? [] : [$chosen => $chosen]);
                empty($field['searchable']) || $groups[$field['group']][$field['name']]['datasets']['w4os-searchable'] = '1';
            }
            // The address of a page for people: the pages of the site to choose from, the base of the helpers its path is under
            ($field['type'] ?? '') === 'web-address' && $groups[$field['group']][$field['name']] = self::withPages(
                $groups[$field['group']][$field['name']], (string) $field['name'], (array) ($view->item[$field['name']] ?? []), $pages);
        }
        $fields = ['id' => ['type' => 'hidden']];
        $shown = array_values(array_filter((array) ($view->form['groups'] ?? []), fn ($group) => isset($groups[$group['name']])));
        // What the fields of a group are, said once under its title (its description), never on each of them
        foreach ($shown as $group) {
            isset($group['description']) && $translate !== null && $groups[$group['name']] = [$group['name'].'_help' => ['type' => 'display', 'label' => false, 'content' => $translate('w4os.'.$group['description'])]] + $groups[$group['name']];
        }
        // A tab of the admin: each group under a plain title (its anchor the one of its place, Site::placeTab()), none for the one
        // named as the tab
        if (count($shown) > 1 && $headings !== null) {
            foreach ($shown as $group) {
                $fields[$group['name']] = ['type' => 'fieldset', 'id' => (string) $group['name'], 'classes' => 'w4os-section', 'fields' => $groups[$group['name']]]
                    + (in_array((string) $group['label'], $headings, true) ? [] : ['legend' => 'w4os.'.$group['label']]);
            }

            return $fields;
        }
        if (count($shown) > 1) {
            $tabs = [];
            foreach ($shown as $group) {
                $tabs[$group['name']] = ['type' => 'tab', 'title' => 'w4os.'.$group['label'], 'fields' => $groups[$group['name']]];
            }

            return $fields + ['groups' => ['type' => 'tabs', 'fields' => $tabs]];
        }

        return $fields + ($groups[$shown[0]['name'] ?? ''] ?? []);
    }

    /**
     * The fields of a form of the account of a visitor (x-account of the engine, AccountForm::of()) for Grav's Form plugin: each
     * of its fields in its order, changed by whoever fills it.
     *
     * @param array<string,mixed> $form
     * @param ?\Closure(string): string $translate the text of a key of the catalog
     * @return array<string,array<string,mixed>>
     */
    public static function account(array $form, ?\Closure $translate = null): array
    {
        return array_diff_key(self::fields(FormView::filled($form), false, $translate), ['id' => 1]);
    }

    /**
     * The input of the address of a page for people (a field `web-address`) for the value the grid has: the pages of the site to
     * choose from, the one the grid has chosen (kept as it is when it is none of them); its path under the base of the helpers,
     * and no way through them for a grid without helpers.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $value the address as the engine gives it (way, url, path, base)
     * @param array<string,string> $pages address => title
     * @return array<string,mixed>
     */
    private static function withPages(array $input, string $name, array $value, array $pages): array
    {
        if (isset($input['fields'][$name.'.page'])) {
            $chosen = ($value['way'] ?? '') === 'page' ? rtrim((string) ($value['url'] ?? ''), '/') : '';
            foreach (array_keys($pages) as $address) {
                rtrim((string) $address, '/') === $chosen && $chosen !== '' && $chosen = (string) $address;
            }
            // The empty choice said as the field says it (None)
            $input['fields'][$name.'.page']['options'] = ['' => (string) ($input['fields'][$name.'.page']['w4os_empty'] ?? '')] + $pages + ($chosen === '' ? [] : [$chosen => $pages[$chosen] ?? $chosen]);
            $chosen === '' || $input['fields'][$name.'.page']['default'] = $chosen;
        }
        if (isset($input['fields'][$name.'.path'])) {
            if ((string) ($value['base'] ?? '') === '') {
                unset($input['fields'][$name.'.path'], $input['fields'][$name.'.way']['options']['helpers']);
            } else {
                $input['fields'][$name.'.path']['datasets']['w4os-base'] = (string) $value['base'];
            }
        }

        return $input;
    }

    /**
     * An input hidden for now (shown by the script of the form as the values change): a field, its line; a fieldset (a database),
     * whole.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private static function hidden(array $input): array
    {
        if (($input['type'] ?? '') === 'fieldset') {
            $input['classes'] = trim(($input['classes'] ?? '').' w4os-unmet');

            return $input;
        }

        $input['outerclasses'] = trim(($input['outerclasses'] ?? '').' w4os-unmet');

        return $input;
    }

    /**
     * What lines of a file of the grid are, as the engine names them (`label`, a key of the catalog: Lines to add to %s, the file):
     * the lines to add to their file, else an example.
     *
     * @param array<string,mixed> $snippet
     */
    private static function snippetLabel(array $snippet, ?\Closure $translate): string
    {
        $translate ??= fn (string $key) => $key;
        $file = (string) ($snippet['file'] ?? '');
        $text = $translate('w4os.'.(string) ($snippet['label'] ?? ($file === '' ? 'snippet_example' : 'snippet_ini')));

        return str_contains($text, '%s') ? sprintf($text, $file) : $text;
    }

    /**
     * A value chosen on another page (`value`), as a text the Form plugin shows: its value alone, an address its whole address and a
     * link to it, none said so. That page: a sentence of its description where the engine says one (`value_set_on`, the page linked
     * in it: Set on the Grid Info settings page.), else a link under its label (the page of its service).
     *
     * @param array<string,mixed> $field
     * @return array<string,mixed>
     */
    private static function value(array $field, FormView $view, ?\Closure $translate, ?\Closure $placed): array
    {
        $translate ??= fn (string $key) => $key;
        $value = $view->item[$field['name']] ?? '';
        $text = is_array($value) ? FormView::finalUrl($field, $value) : (string) $value;
        $input = ['type' => 'display', 'label' => 'w4os.'.$field['label'], 'outerclasses' => 'w4os-value',
            'content' => $text === '' ? 'w4os.value_none' : (preg_match('#^https?://#i', $text) === 1 ? '<a href="'.htmlspecialchars($text).'">'.htmlspecialchars($text).'</a>' : htmlspecialchars($text))]
            + (isset($field['tip']) ? ['help' => 'w4os.'.$field['tip']] : []);
        $url = isset($field['place']) && $placed !== null ? $placed((array) $field['place']) : null;
        $title = $translate('w4os.'.(string) ($field['place']['title'] ?? ''));
        if (in_array('value_set_on', (array) ($field['description'] ?? []), true)) {
            $input['description'] = sprintf(htmlspecialchars($translate('w4os.value_set_on')), $url === null ? htmlspecialchars($title) : '<a href="'.htmlspecialchars($url).'">'.htmlspecialchars($title).'</a>');
        } elseif ($url !== null) {
            $input['w4os_link'] = ['url' => $url, 'text' => 'w4os.'.(string) ($field['place']['title'] ?? '')];
        }

        return FormView::met($field, $view->item) ? $input : self::hidden($input);
    }

    /**
     * What a form changes without the settings this site cannot write (meta.fixed): their inputs are disabled, so never sent.
     *
     * @param array<string,mixed> $changes
     * @param array<string,mixed> $fixed
     * @return array<string,mixed>
     */
    public static function unfixed(array $changes, array $fixed): array
    {
        return array_diff_key($changes, $fixed);
    }

    /**
     * The fields of a form of the site (Grav's, nested in tabs and fieldsets) with the choices the engine gives for the item's
     * fields of the same name (their options), whatever the form says of them.
     *
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $form the item's description (Contract::itemOf())
     * @return array<string,mixed>
     */
    public static function withOptions(array $fields, array $form): array
    {
        $engine = array_column(array_filter($form['fields'], fn ($field) => isset($field['options'])), null, 'name');
        foreach ($fields as $name => $field) {
            if (! is_array($field)) {
                continue;
            }
            isset($engine[$name]) && $fields[$name]['options'] = self::options($engine[$name]);
            isset($field['fields']) && $fields[$name]['fields'] = self::withOptions((array) $field['fields'], $form);
        }

        return $fields;
    }

    /**
     * The fields of a form of the site (Grav's, nested in tabs and fieldsets) without some of them, by name.
     *
     * @param array<string,mixed> $fields
     * @param list<string> $names
     * @return array<string,mixed>
     */
    public static function without(array $fields, array $names): array
    {
        foreach ($fields as $name => $field) {
            if (in_array((string) $name, $names, true)) {
                unset($fields[$name]);
            } elseif (is_array($field) && isset($field['fields'])) {
                $fields[$name]['fields'] = self::without((array) $field['fields'], $names);
                // A tab or a section left without a field goes with them
                if ($fields[$name]['fields'] === [] && $field['fields'] !== [] && in_array($field['type'] ?? '', ['tab', 'section', 'fieldset'], true)) {
                    unset($fields[$name]);
                }
            }
        }

        return $fields;
    }

    /**
     * The fields of an item the grid does not allow, as the contract says: the ones whose `setting` is off in the settings of the
     * item's grid (its `meta.settings`), the web address of a profile with AllowUserProfileWebURLs false.
     *
     * @param array<string,mixed> $described the form of the model (x-form)
     * @param array<string,mixed> $settings the settings of the grid of the item
     * @return list<string>
     */
    public static function unallowed(array $described, array $settings): array
    {
        $names = [];
        foreach ((array) ($described['fields'] ?? []) as $field) {
            isset($field['setting']) && ($settings[$field['setting']] ?? true) === false && $names[] = (string) $field['name'];
        }

        return $names;
    }

    /**
     * The conditions of the fields of a form that the fields of the form meet (FormView::live()), by field: what the script of the
     * form (js/conditions.js) shows or hides them by as the form is changed.
     *
     * @return array<string,array<string,list<mixed>>>
     */
    public static function conditions(FormView $view): array
    {
        // On the fields of the form, the ones shown and unchangeable included (the script reads them too)
        $names = [...array_column($view->fields, 'name'), ...array_column($view->shown, 'name')];
        $conditions = [];
        foreach ([...$view->fields, ...$view->shown] as $field) {
            FormView::live($field, $names) && $conditions[$field['name']] = array_map(fn ($values) => array_values((array) $values), (array) $field['condition']);
        }

        return $conditions;
    }

    /**
     * The values of the fields of a form as the Form plugin fills them in: a list left empty has one empty line of its own
     * (data[name][0]), which the lines its script adds are numbered after.
     *
     * @param array<string,array<string,mixed>> $fields the fields of the form (Items::fields)
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    public static function values(array $fields, array $values): array
    {
        foreach ($values as $name => $value) {
            ($fields[$name]['type'] ?? '') === 'array' && in_array($value, [[], null], true) && $values[$name] = [''];
        }

        return $values;
    }

    /**
     * The data of a form with each Use default (a database, an address) as posted: unchecked, nothing is posted for it, and the data
     * of the form keep what it was filled with.
     *
     * @param array<string,mixed> $data
     * @param \Closure(string): mixed $posted what was posted for a field (`name.part`)
     * @return array<string,mixed>
     */
    public static function posted(array $data, \Closure $posted): array
    {
        foreach ($data as $name => $value) {
            is_array($value) && array_key_exists('useDefault', $value) && $data[$name]['useDefault'] = (bool) $posted("$name.useDefault");
        }

        return $data;
    }

    /** Whether a form has a field with a Use default (a database, an address), whose parts its script hides while it is checked. */
    public static function defaulted(FormView $view): bool
    {
        return array_filter($view->fields, fn (array $field) => isset($field['fallback'])) !== [];
    }

    /**
     * The options of a field (value => catalog key) for Grav (value => `w4os.` key).
     *
     * @param array<string,mixed> $field
     * @return array<string,string>
     */
    public static function options(array $field): array
    {
        return array_map(fn ($key) => 'w4os.'.$key, (array) ($field['options'] ?? []));
    }

    /**
     * An input of the Form plugin for a field of the engine, by its type; one it needs (`required`) or whose length it limits
     * (`maxLength`) is checked so.
     *
     * @param array<string,mixed> $field
     * @param ?\Closure(string): string $translate the text of a key of the catalog (a help of several points, a note)
     * @param string $base the address of the site, before the path of a field `path`
     * @return array<string,mixed>
     */
    public static function input(array $field, ?\Closure $translate = null, string|array $base = ''): array
    {
        $help = self::help($field, $translate);
        // A few words under the label where it is not enough, its details (its help) under the field
        $words = (isset($field['tip']) ? ['help' => 'w4os.'.$field['tip']] : []) + ($help === null ? [] : ['description' => $help]);
        // A note: its points as text, no input
        if ($field['type'] === 'note') {
            return ['type' => 'display', 'label' => 'w4os.'.$field['label'], 'content' => $help ?? '', 'markdown' => true];
        }
        // What comes with the address of the page (the token of a link): never typed
        if ($field['type'] === 'hidden') {
            return ['type' => 'hidden'];
        }
        // About a page of the site (its terms): the field of the site, which shows its link; why it is refused is said by the form
        if (($field['site'] ?? '') === 'terms') {
            return ['type' => 'w4os_terms', 'validate' => ['type' => 'bool']];
        }
        // The address of a page for people: the choice of its way, then the input of each (data[<name>][way], [page], [path], [url]),
        // shown when its way is chosen
        if ($field['type'] === 'web-address') {
            $name = (string) $field['name'];
            $ways = array_map(fn ($key) => 'w4os.'.$key, (array) ($field['ways'] ?? []));
            $parts = [$name.'.way' => ['type' => 'radio', 'label' => false, 'options' => $ways, 'wrapper_classes' => 'form-check form-check-inline']];
            // The input of each way, in the order the engine offers the ways (the helpers first)
            $inputs = [
                // The path alone, the whole address under the field (js/web-address.js): never the base before it
                'helpers' => [$name.'.path', ['type' => 'w4os_path', 'label' => false, 'base' => '', 'placeholder' => (string) ($field['helpersPath'] ?? ''), 'outerclasses' => 'w4os-way w4os-way-helpers',
                    'datasets' => ['w4os-default' => (string) ($field['helpersPath'] ?? '')]]],
                // The pages of the site chosen by typing a part of their name, each with its address (two pages may have one name)
                'page' => [$name.'.page', ['type' => 'select', 'label' => false, 'options' => ['' => ''], 'outerclasses' => 'w4os-way w4os-way-page']
                    + (empty($field['searchable']) ? [] : ['datasets' => ['w4os-searchable' => '1']])
                    + (isset($field['empty']) ? ['w4os_empty' => ($translate ?? fn ($key) => $key)('w4os.'.$field['empty'])] : [])],
                'url' => [$name.'.url', ['type' => 'url', 'label' => false, 'outerclasses' => 'w4os-way w4os-way-url']],
            ];
            foreach (array_keys($ways) as $way) {
                isset($inputs[$way]) && $parts[$inputs[$way][0]] = $inputs[$way][1];
            }

            return ['type' => 'fieldset', 'id' => 'w4os-field-'.$name, 'label' => 'w4os.'.$field['label'], 'classes' => 'w4os-web-address', 'fields' => $parts] + $words;
        }
        // A database: its parts, each its input (data[<name>][<part>])
        if ($field['type'] === 'connection-string') {
            $parts = [];
            // Its default (a database the grid has without it) first: its parts hidden while it is checked
            isset($field['fallback']) && $parts[$field['name'].'.useDefault'] = ['type' => 'checkbox', 'label' => 'w4os.'.$field['fallback']];
            foreach ((array) ($field['fields'] ?? []) as $part) {
                $parts[$field['name'].'.'.$part['name']] = self::input($part + ['type' => 'string'], $translate, $base)
                    + (isset($field['fallback']) ? ['outerclasses' => 'w4os-fallback-of-'.$field['name']] : []);
            }

            return ['type' => 'fieldset', 'id' => 'w4os-field-'.$field['name'], 'label' => 'w4os.'.$field['label'], 'classes' => 'w4os-database', 'fields' => $parts]
                + (isset($field['tip']) ? ['help' => 'w4os.'.$field['tip']] : []) + ($help === null ? [] : ['description' => $help]);
        }
        // Another field with a default the grid takes without it (an address): its Use default, its value hidden while it is checked
        if (isset($field['fallback'])) {
            $value = self::input(array_diff_key($field, ['fallback' => 1, 'tip' => 1, 'description' => 1]), $translate, $base);

            return ['type' => 'fieldset', 'id' => 'w4os-field-'.$field['name'], 'label' => 'w4os.'.$field['label'], 'classes' => 'w4os-defaulted',
                'fields' => [$field['name'].'.useDefault' => ['type' => 'checkbox', 'label' => 'w4os.'.$field['fallback']],
                    $field['name'].'.value' => ['label' => false, 'outerclasses' => 'w4os-fallback-of-'.$field['name']] + $value]]
                + (isset($field['tip']) ? ['help' => 'w4os.'.$field['tip']] : []) + ($help === null ? [] : ['description' => $help]);
        }
        // A path on the address it is under, which is not changed here, ending with the slash the path never starts with
        if ($field['type'] === 'path') {
            $under = is_array($base) ? (string) ($base[$field['base'] ?? 'site'] ?? '') : $base;

            return ['type' => 'w4os_path', 'base' => rtrim($under, '/').'/', 'label' => 'w4os.'.$field['label']] + $words;
        }
        // Several addresses or words (the registers of other search engines, the names an avatar may not take): a list, one by line
        if (! empty($field['multiple']) && in_array($field['type'], ['url', 'string'], true) && empty($field['readOnly'])) {
            // A list: its first default in its first line
            $empty = self::placeholder((isset($field['default']) ? ['default' => ((array) $field['default'])[0] ?? null] : []) + $field, $translate);

            return ['type' => 'array', 'value_only' => true, 'label' => 'w4os.'.$field['label']]
                + ($empty === null ? [] : ['placeholder_value' => $empty]) + $words;
        }
        // Several addresses the options of the grid set: one by line
        ! empty($field['multiple']) && ! empty($field['readOnly']) && $field['type'] = 'text';
        $input = match ($field['type']) {
            'text' => ['type' => 'textarea', 'classes' => 'w4os-autogrow', 'rows' => 3],
            'integer', 'number' => ['type' => 'number'],
            // A switch, as w4os-wp shows Provide
            'boolean' => ['type' => 'checkbox'] + (($field['widget'] ?? '') === 'switch' ? ['wrapper_classes' => 'form-check form-switch'] : []),
            // The choices of a short list side by side (its widget radio), else a list
            'select', 'status', 'role' => ($field['widget'] ?? '') === 'radio'
                ? ['type' => 'radio', 'options' => self::options($field), 'wrapper_classes' => 'form-check form-check-inline']
                : ['type' => 'select', 'options' => self::options($field)],
            'checkboxes' => ['type' => 'checkboxes', 'options' => self::options($field)],
            'secret' => ['type' => 'password', 'autocomplete' => (string) ($field['autocomplete'] ?? 'new-password')],
            'url' => ['type' => 'url'],
            'email' => ['type' => 'email'],
            'avatar' => ['type' => 'w4os_avatar'],
            // A page of the site, chosen among its pages (fields() gives them)
            'page' => ['type' => 'select', 'options' => ['' => '']],
            default => ['type' => 'text'],
        };
        // The avatar models to choose from, as pictures (the choice of a new avatar), none for the default outfit
        str_ends_with((string) ($field['source']['path'] ?? ''), '/avatar-models') && $input = ['type' => 'w4os_models', 'validate' => ['type' => 'radio']];
        // What a browser fills it with, as the engine says
        isset($field['autocomplete']) && in_array($input['type'], ['text', 'email'], true) && $input['autocomplete'] = (string) $field['autocomplete'];
        // What a value must be: its length, its form (the names the viewers take)
        isset($field['maxLength']) && in_array($input['type'], ['text', 'email', 'password', 'url'], true) && $input['maxlength'] = (int) $field['maxLength'];

        // A field of several values (the avatars of a list): an array
        ! empty($field['multiple']) && $field['type'] === 'avatar' && $input += ['multiple' => true];
        $validate = array_filter(['required' => ! empty($field['required']) ?: null, 'max' => isset($field['maxLength']) ? (int) $field['maxLength'] : null,
            'type' => ! empty($field['multiple']) ? 'array' : null, 'pattern' => isset($field['pattern']) ? (string) $field['pattern'] : null], fn ($rule) => $rule !== null);
        $validate = ($input['validate'] ?? []) + $validate;

        // What an empty field shows: its default as it is, an example as one, else a text of the catalog; a choice shows its default
        // chosen, never an empty choice of its own (Grav makes a placeholder one)
        if (in_array($input['type'], ['select', 'radio', 'checkboxes'], true) && isset($field['default'])) {
            $default = is_scalar($field['default']) ? (string) $field['default'] : null;
            $default === null || ! array_key_exists($default, (array) ($input['options'] ?? [])) || $input['default'] = $default;
        } else {
            ($empty = self::placeholder($field, $translate)) === null || $input['placeholder'] = $empty;
        }

        // The pictures of the models say their help themselves
        return $input + ['label' => 'w4os.'.$field['label']] + ($input['type'] !== 'w4os_models' ? $words : []) + ($validate === [] ? [] : ['validate' => $validate]);
    }

    /**
     * What an empty field shows: what the engine says it is for this grid (`placeholderValue`, Site::withPlaceholders()), the value it
     * takes when left empty as it is (`default`: the guide of 2do.directory, 3306), a value
     * given as an example said as one (`example`: e.g.: YC$, the engine's example_value), else a text of the catalog
     * (`placeholder`, its key); null for none.
     *
     * @param array<string,mixed> $field
     * @param ?\Closure(string): string $translate
     */
    private static function placeholder(array $field, ?\Closure $translate = null): ?string
    {
        // What the engine says the field is when left empty, for this grid (meta.placeholders: the login URI)
        if (isset($field['placeholderValue']) && is_scalar($field['placeholderValue'])) {
            return (string) $field['placeholderValue'];
        }
        if (isset($field['default']) && is_scalar($field['default'])) {
            return (string) $field['default'];
        }
        if (isset($field['example']) && is_scalar($field['example'])) {
            return $translate === null ? (string) $field['example'] : sprintf($translate('w4os.example_value'), $field['example']);
        }

        return isset($field['placeholder']) ? 'w4os.'.$field['placeholder'] : null;
    }

    /**
     * The help of a field: the key of its text, or its points said in full when it has several (`translate`; the key of the first
     * one without it); null for none.
     *
     * @param array<string,mixed> $field
     * @param ?\Closure(string): string $translate
     */
    private static function help(array $field, ?\Closure $translate): ?string
    {
        $keys = array_values(array_filter(array_map('strval', (array) ($field['description'] ?? [])), fn (string $key) => $key !== ''));
        // What each of its choices is, as a list: a line a choice, its name then what it is
        $choices = $translate === null ? [] : (array) ($field['optionDescriptions'] ?? []);
        if ($choices !== []) {
            $lines = [];
            foreach ($choices as $value => $key) {
                $name = isset($field['options'][$value]) ? $translate('w4os.'.$field['options'][$value]) : (string) $value;
                $lines[] = '<li><strong>'.htmlspecialchars($name).'</strong>: '.htmlspecialchars($translate('w4os.'.$key)).'</li>';
            }
            $before = $keys === [] ? '' : htmlspecialchars(implode(' ', array_map(fn (string $key) => $translate('w4os.'.$key), $keys)));

            return $before.'<ul class="w4os-option-help">'.implode('', $lines).'</ul>';
        }
        if ($keys === []) {
            return null;
        }
        if (count($keys) === 1 && ! is_array($field['description'])) {
            return 'w4os.'.$keys[0];
        }

        return $translate === null ? 'w4os.'.$keys[0] : implode(' ', array_map(fn (string $key) => $translate('w4os.'.$key), $keys));
    }
}
