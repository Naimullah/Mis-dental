<?php

namespace App\Concerns;

/**
 * The application has no translated validation files, so account fields state their own
 * messages. The validator fills in :attribute and :max.
 */
trait AccountFieldMessages
{
    /** @return array<string, string> */
    protected function accountMessages(): array
    {
        return [
            'username.required' => __('The :attribute field is required.'),
            'username.string' => __('The :attribute field must be text.'),
            'username.max' => __('The :attribute field must not be longer than :max characters.'),
            'username.regex' => __('Use only lower-case letters, digits, dots, underscores and hyphens, starting with a letter or digit.'),
            'username.unique' => __('The :attribute has already been taken.'),
            'email.required' => __('The :attribute field is required.'),
            'email.string' => __('The :attribute field must be text.'),
            'email.email' => __('Enter a valid email address.'),
            'email.max' => __('The :attribute field must not be longer than :max characters.'),
            'email.unique' => __('The :attribute has already been taken.'),
            'name.required' => __('The :attribute field is required.'),
            'name.string' => __('The :attribute field must be text.'),
            'name.max' => __('The :attribute field must not be longer than :max characters.'),
        ];
    }

    /** @return array<string, string> */
    protected function accountAttributes(): array
    {
        return ['username' => __('Username'), 'email' => __('Email address'), 'name' => __('Name')];
    }
}
