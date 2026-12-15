<?php

namespace App\Http\Requests;

use App\Models\District;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\Rule;

class ListCitiesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, Closure|ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'district_id' => [
                'sometimes',
                'bail',
                'integer',
                'min:1',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $district = District::onlyTrashed()->whereKey($value)->first();
                    if ($district !== null) {
                        $fail("District {$district->id} has been retired.");
                    }
                },
                Rule::exists('districts', 'id')->withoutTrashed(),
            ],
            'q' => ['sometimes', 'nullable', 'string', 'max:255'],
            'limit' => ['sometimes', 'bail', 'integer', 'min:1', 'max:100'],
            'cursor' => [
                'sometimes',
                'bail',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $parameters = Cursor::fromEncoded($value)?->toArray() ?? [];

                    if (
                        ! is_string($parameters['name_en'] ?? null)
                        || ! is_int($parameters['id'] ?? null)
                        || ! is_bool($parameters['_pointsToNextItems'] ?? null)
                    ) {
                        $fail('The cursor is invalid.');
                    }
                },
            ],
        ];
    }
}
