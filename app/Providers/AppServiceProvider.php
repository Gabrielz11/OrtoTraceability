<?php

namespace App\Providers;

use App\Modules\Kit\Domain\Models\SurgeryKit;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Na API o usuário só é resolvido depois do grupo de middleware; o token é recusado na origem.
        Sanctum::authenticateAccessTokensUsing(
            fn ($token, bool $isValid) => $isValid && $token->tokenable?->deactivated_at === null
        );

        Relation::morphMap([
            'material' => Material::class,
            'surgery'  => Surgery::class,
            'kit'      => SurgeryKit::class,
            'stock'    => StockItem::class,
        ]);
    }
}
