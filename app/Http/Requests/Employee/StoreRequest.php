<?php

namespace App\Http\Requests\Employee;

use Illuminate\Foundation\Http\FormRequest;

class StoreRequest extends FormRequest
{
    /**
     * Administrator rolini faqat Administrator bera oladi.
     */
    public function authorize(): bool
    {
        return $this->input('type') !== 'admin' || $this->user()?->type === 'admin';
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20|unique:users,phone',
            'password' => 'required|string|min:8',
            'type' => 'required|string|in:admin,director,deputy_director,buxgalter,header_frp,frp,user',
            'dep_code' => 'required|exists:dep_list,dep_code',
            'senior_id' => 'nullable|required_if:type,frp|exists:users,id',
            'warehouse_id' => 'nullable|required_if:type,frp|exists:warehouse,id',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Необходимо указать имя',
            'phone.required' => 'Необходимо указать телефон',
            'phone.unique' => 'Пользователь с таким телефоном уже существует',
            'password.required' => 'Необходимо указать пароль',
            'password.min' => 'Пароль должен быть не менее 8 символов',
            'password.confirmed' => 'Пароли не совпадают',
            'type.required' => 'Необходимо указать тип пользователя',
            'type.in' => 'Недопустимый тип пользователя',
            'dep_code.required' => 'Необходимо указать отдел',
            'dep_code.exists' => 'Указанный отдел не существует',
            'warehouse_id.required_if' => 'Необходимо указать склад для МОЛ',
            'warehouse_id.exists' => 'Указанный склад не существует',
            'senior_id.required_if' => 'Необходимо указать руководителя для МОЛ',
            'senior_id.exists' => 'Указанный руководитель не существует',
        ];
    }
}
