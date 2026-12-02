<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NearestCitiesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        $bounds = config('geo.sri_lanka_bounds');

        return [
            'lat' => [
                'bail',
                'required',
                'numeric',
                "between:{$bounds['latitude']['min']},{$bounds['latitude']['max']}",
            ],
            'lng' => [
                'bail',
                'required',
                'numeric',
                "between:{$bounds['longitude']['min']},{$bounds['longitude']['max']}",
            ],
            'limit' => ['sometimes', 'bail', 'integer', 'min:1', 'max:20'],
        ];
    }
}
