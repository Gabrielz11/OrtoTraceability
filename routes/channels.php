<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

// Canal de auditoria do tenant — admin e auditores
Broadcast::channel('tenant.{tenantId}.audit', function (User $user, $tenantId) {
    return $user->tenant_id !== null
        && $user->deactivated_at === null
        && (int) $user->tenant_id === (int) $tenantId
        && in_array($user->role, ['admin', 'auditor']);
});

// Canal de operações do tenant — admin, instrumentadores e auditores
Broadcast::channel('tenant.{tenantId}.operations', function (User $user, $tenantId) {
    return $user->tenant_id !== null
        && $user->deactivated_at === null
        && (int) $user->tenant_id === (int) $tenantId
        && in_array($user->role, ['admin', 'instrumentator', 'auditor']);
});
