<?php

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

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

    /** Valor ainda não usado no tenant. Conta os excluídos, como o índice do banco. */
    public static function unique(string $table, string $column): Unique
    {
        return Rule::unique($table, $column)->where('tenant_id', auth()->user()?->tenant_id ?? 0);
    }
}
