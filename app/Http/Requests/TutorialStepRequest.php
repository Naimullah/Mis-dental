<?php

namespace App\Http\Requests;

use App\Policies\TutorialStepPolicy;
use App\Policies\TutorialStepTranslationPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class TutorialStepRequest extends FormRequest
{
    private function action(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(TutorialStepPolicy $policy, TutorialStepTranslationPolicy $translations): bool
    {
        $actor = $this->user();
        if (! $policy->allows($actor, $this->action() === 'store' ? 'create' : $this->action())) {
            return false;
        }
        if ($this->action() === 'store') {
            return $translations->allows($actor, 'create');
        }

        return ! $this->routeIs('*.languages.update') || $translations->allows($actor, 'create')
            || $translations->allows($actor, 'update');
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['description.required' => __('Enter a tutorial description.')];
    }

    /** The service applies normalized text, role, locale and uniqueness rules to HTTP and internal calls alike.
     * @return array<string,string>
     */
    public function rules(): array
    {
        $settings = ['sort_order' => 'required|integer|between:0,9999', 'applies_to_role' => 'nullable|string|max:160'];
        $text = ['title' => 'required|string', 'description' => 'required|string|max:4000'];
        $rules = match ($this->action()) {
            'store' => $settings + $text + ['step_code' => 'required|string', 'locale_code' => 'required|string|max:20', 'is_active' => 'sometimes|boolean'],
            'update' => $this->routeIs('*.languages.update') ? $text : $settings + ['is_active' => 'required|boolean'],
            default => [],
        };
        foreach (array_diff_key($this->except('_token', '_method'), $rules) as $field => $value) {
            throw ValidationException::withMessages([$field => __('Check the tutorial step fields.')]);
        }

        return $rules;
    }
}
