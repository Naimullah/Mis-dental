<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * T02.06 create and update share these rules. Times are wall-clock values in the branch time
 * zone; the service converts them to UTC. Identity and creator are never accepted.
 */
class SaveBranchClosureRequest extends FormRequest
{
    private const TIME = 'Y-m-d\TH:i';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('reason');
        if (is_string($reason)) {
            // Trim ASCII and Unicode whitespace plus zero-width space and byte order mark.
            $this->merge(['reason' => preg_replace('/^[\s\p{Z}\x{200B}\x{FEFF}]+|[\s\p{Z}\x{200B}\x{FEFF}]+$/u', '', $reason) ?? $reason]);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'starts_at' => ['required', 'string', 'date_format:'.self::TIME],
            'ends_at' => ['required', 'string', 'date_format:'.self::TIME],
            'reason' => ['required', 'string', 'max:500'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'branch_id' => ['missing'],
            'created_by' => ['missing'],
            'created_at' => ['missing'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $reason = $this->input('reason');
            if (is_string($reason) && $reason !== '' && ! preg_match('/[^\s\p{Z}\p{Cc}\x{200B}\x{FEFF}]/u', $reason)) {
                $validator->errors()->add('reason', __('The reason must contain visible text.'));
            }
        });
    }
}
