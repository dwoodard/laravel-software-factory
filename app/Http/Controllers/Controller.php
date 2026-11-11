<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /**
     * Make every rule optional so a partial update is valid.
     *
     * @param  array<string, string|list<mixed>>  $rules
     * @return array<string, string|list<mixed>>
     */
    protected function forUpdate(array $rules): array
    {
        return array_map(fn (string|array $rule) => is_array($rule) ? ['sometimes', ...$rule] : 'sometimes|'.$rule, $rules);
    }
}
