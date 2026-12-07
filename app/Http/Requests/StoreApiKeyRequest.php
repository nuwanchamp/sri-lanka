<?php

namespace App\Http\Requests;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreApiKeyRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (! array_key_exists('abilities', $this->all())) {
            $this->merge(['abilities' => config('geo.api_key_abilities.default')]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'environment' => ['required', 'string', Rule::in(['live', 'test'])],
            'abilities' => ['sometimes', 'array', 'list', 'min:1'],
            'abilities.*' => [
                'required',
                'string',
                'distinct:strict',
                Rule::in(config('geo.api_key_abilities.allowed')),
            ],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $user = $this->user();

                if (! $user instanceof User) {
                    return;
                }

                if ($user->activeApiKeys()->count() >= ApiKey::MAX_ACTIVE_PER_USER) {
                    $validator->errors()->add(
                        'name',
                        sprintf('You may have at most %d active API keys.', ApiKey::MAX_ACTIVE_PER_USER),
                    );
                }
            },
        ];
    }
}
