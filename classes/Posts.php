<?php

namespace W4OS\Grav;

use W4OS\Views\PostsView;

/**
 * The stream of a profile for its avatar, with Grav's Form plugin: the field that writes a post (w4os-views PostsView, from the
 * engine's description), and the profile of the helpers with the form at the top of its stream and the actions of each post in it.
 */
final class Posts
{
    /**
     * The fields of the form that writes a post, for Grav's Form plugin: compact, a text of one line that grows as it is written,
     * its label as its placeholder (the Form plugin's display_label: false).
     *
     * @return array<string,array<string,mixed>>
     */
    public static function fields(PostsView $view): array
    {
        $fields = [];
        foreach ($view->fields as $field) {
            $input = Items::input($field);
            $input['type'] === 'textarea' && $input = ['classes' => $input['classes'].' w4os-post-field', 'rows' => 1, 'placeholder' => $input['label'], 'display_label' => false] + $input;
            unset($input['label'], $input['help'], $input['description']);
            $fields[(string) $field['name']] = $input;
        }

        return $fields;
    }
}
