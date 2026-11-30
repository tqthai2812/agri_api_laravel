<?php

namespace App\Http\Requests\Client\Cart;

use App\Models\ProductPackage;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCartItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'quantity' => [
                'bail',
                'required',
                'integer',
                'min:1',
                'max:' . ProductPackage::MAX_ORDER_QUANTITY,
            ],

            'package_id' => ['prohibited'],
            'cart_id' => ['prohibited'],
            'user_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'quantity.required' => 'Vui lòng nhập số lượng.',
            'quantity.integer' => 'Số lượng phải là số nguyên.',
            'quantity.min' => 'Số lượng phải lớn hơn 0.',
            'quantity.max' => 'Số lượng vượt giới hạn giỏ hàng.',

            'package_id.prohibited' => 'Không được đổi quy cách của dòng giỏ hàng.',
            'cart_id.prohibited' => 'Không được chuyển dòng hàng sang giỏ khác.',
            'user_id.prohibited' => 'Không được tự chỉ định chủ sở hữu giỏ hàng.',
        ];
    }
}