<?php

namespace App\Services\Finance;

use App\Models\Finance\PaymentMethod;
use App\Support\SafeText;
use Illuminate\Validation\Rule;

final class PaymentMethodInput
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalize(array $data): array
    {
        if (is_string($data['code'] ?? null)) {
            $data['code'] = strtoupper(trim($data['code']));
        }
        if (is_string($data['english_name'] ?? null)) {
            $data['english_name'] = SafeText::normalize($data['english_name']);
        }

        return $data;
    }

    /** @return array<string, list<mixed>> */
    public static function rules(string $action): array
    {
        $edit = in_array($action, ['store', 'update'], true);

        return [
            'code' => $action === 'store' ? ['bail', 'required', 'string', 'max:40', 'regex:/\A[A-Z][A-Z0-9_]*\z/',
                Rule::notIn(array_keys(PaymentMethod::PROTECTED_METHODS)), Rule::unique('payment_methods', 'code')] : ['missing'],
            'english_name' => $edit ? ['bail', 'required', 'string', 'max:160', SafeText::rule()] : ['missing'],
            'is_active' => $edit ? ['required', 'boolean'] : ['missing'],
            'deleted_at' => ['missing'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'branch_id' => ['missing'],
        ];
    }
}
