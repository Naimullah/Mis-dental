<?php

namespace App\Http\Requests;

class UpdateGenderRequest extends StoreGenderRequest
{
    public function rules(): array
    {
        return ['code' => ['missing']] + parent::rules();
    }
}
