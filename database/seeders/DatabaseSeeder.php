<?php

namespace Database\Seeders;

use App\Modules\Traceability\Application\Services\LocationProvisioner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            SystemSeeder::class,
            DemoCatalogAndStockSeeder::class,
            DemoSurgeriesAndKitsSeeder::class,
            AcceptanceDemoSeeder::class,
        ]);

        // Os seeders gravam a cirurgia só com o nome do hospital, e o último deixa um usuário autenticado.
        Auth::forgetUser();
        app(LocationProvisioner::class)->linkSurgeries();

        // Depois do AcceptanceDemoSeeder, que cria o almoxarifado demo: a carga usa o que já existe.
        Artisan::call('custody:backfill-stock');
    }
}
