<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SetActiveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'is_active' => 'required|boolean',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'is_active.required' => 'Не указан статус активности',
            'is_active.boolean' => 'Статус активности должен быть булевым значением',
        ];
    }
}
