<?php

namespace App\Http\Requests;

use App\Models\Province;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListDistrictsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'province_id' => [
                'sometimes',
                'bail',
                'integer',
                'min:1',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $province = Province::onlyTrashed()->whereKey($value)->first();

                    if ($province !== null) {
                        $fail("Province {$province->id} has been retired.");
                    }
                },
                Rule::exists('provinces', 'id')->withoutTrashed(),
            ],
            'q' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
