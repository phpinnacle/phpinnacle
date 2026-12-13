<?php

namespace PHPinnacle\Common\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;

class ExistingRecords implements ValidationRule
{
    /**
     * @param class-string<Model> $model
     */
    public function __construct(
        private string $model,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $keys = is_array($value) ? $value : [$value];

        foreach ($keys as $key) {
            if (!is_string($key) && !is_int($key)) {
                $fail('validation.exists')->translate();

                return;
            }
        }

        $keys = array_unique($keys);

        if ($this->model::query()->whereKey($keys)->count() !== count($keys)) {
            $fail('validation.exists')->translate();
        }
    }
}
