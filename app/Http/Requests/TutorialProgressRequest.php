<?php

namespace App\Http\Requests;

use App\Policies\TutorialProgressPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class TutorialProgressRequest extends FormRequest
{
    private function action(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(TutorialProgressPolicy $policy): bool
    {
        return $policy->allows($this->user(), $this->action() === 'store' ? 'create' : $this->action());
    }

    /** @return array<string,string> */
    public function rules(): array
    {
        $rules = match ($this->action()) {
            'store' => ['user_id' => 'required|integer|min:1', 'step_code' => 'required|string|max:40', 'completed' => 'required|boolean'],
            'update' => ['completed' => 'required|boolean'],
            default => [],
        };
        if (array_diff_key($this->except('_token', '_method'), $rules)) {
            throw ValidationException::withMessages(['progress' => __('Check the progress fields.')]);
        }

        return $rules;
    }
}
