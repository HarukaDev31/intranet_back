<?php

namespace App\Http\Requests\ChinaCaja;

use App\Services\ChinaCaja\ContainerAreaRules;
use Illuminate\Foundation\Http\FormRequest;

class SaveContainerBlRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'consignee' => ['required', 'string', 'max:200'],
            'tax_id' => ['required', 'digits:11'],
            'goods' => ['required', 'array', 'min:'.ContainerAreaRules::BL_PRODUCTS, 'max:'.ContainerAreaRules::BL_PRODUCTS_MAX],
            'goods.*.name' => ['required', 'string', 'max:200', 'regex:/[\pL\pN]/u'],
            'goods.*.hs_code' => ['required', 'digits:6'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'consignee.required' => 'Escribe la razón social.',
            'tax_id.*' => 'El RUC debe tener 11 dígitos.',
            'goods.*' => 'Registra los '.ContainerAreaRules::BL_PRODUCTS.' productos.',
            'goods.*.name.*' => 'Cada producto necesita su nombre comercial.',
            'goods.*.hs_code.*' => 'Cada HS Code debe tener 6 dígitos.',
        ];
    }

    /** @return array{consignee: string, tax_id: string, goods: array<int, array{name: string, hs_code: string}>} */
    public function bl(): array
    {
        $data = $this->validated();

        return [
            'consignee' => (string) $data['consignee'],
            'tax_id' => (string) $data['tax_id'],
            'goods' => array_map(fn (array $good) => ['name' => (string) $good['name'], 'hs_code' => (string) $good['hs_code']], array_values($data['goods'])),
        ];
    }
}
