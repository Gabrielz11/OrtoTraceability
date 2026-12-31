<?php

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Regras de validação que consultam o banco direto e, por isso, não passam pelo global scope.
 */
final class TenantRule
{
    /** `id` de um registro do tenant autenticado. Sem tenant, nada é aceito. */
    public static function exists(string $table, bool $softDeletes = false): Exists
    {
        $rule = Rule::exists($table, 'id')->where('tenant_id', auth()->user()?->tenant_id ?? 0);

        return $softDeletes ? $rule->withoutTrashed() : $rule;
    }
}
