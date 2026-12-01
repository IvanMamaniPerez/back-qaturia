<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

abstract class CommercialRequest extends FormRequest
{
    /** @return array<string, mixed> */
    abstract public function rules(): array;

    public function authorize(): bool
    {
        return true;
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $known = array_filter(array_keys($this->rules()), fn (string $key): bool => ! str_contains($key, '.'));
            if (array_diff(array_keys($this->all()), $known) !== []) {
                $validator->errors()->add('payload', 'UNEXPECTED_FIELDS');
            }
        }];
    }
}
