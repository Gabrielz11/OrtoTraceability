<?php

/**
 * Prepara o banco descartável do teste em navegador. Uso exclusivo do playwright.config.js.
 */

use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\URL;

$dir = getenv('BROWSER_TEST_DIR');

if (!$dir) {
    fwrite(STDERR, "BROWSER_TEST_DIR ausente: execute pelo Playwright.\n");
    exit(1);
}

foreach (['app/private', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'] as $sub) {
    is_dir("{$dir}/storage/{$sub}") || mkdir("{$dir}/storage/{$sub}", 0777, true);
}

$database = getenv('DB_DATABASE');
file_put_contents($database, '');

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Um config:cache antigo ignoraria as variáveis acima e apontaria para o banco de desenvolvimento.
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== $database) {
    fwrite(STDERR, "Recusado: a conexão não é o SQLite descartável. Rode php artisan config:clear.\n");
    exit(1);
}

Artisan::call('migrate:fresh', ['--seed' => true, '--force' => true]);

$surgery = Surgery::where('paciente', 'Paciente A-001')->with('materials')->firstOrFail();
// Cirurgia sem guia nem cobrança, para o teste preencher pela tela.
$blank = $surgery->replicate();
$blank->save();

URL::forceRootUrl(config('app.url'));

file_put_contents("{$dir}/fixture.json", json_encode([
    'kioskUrl'  => URL::temporarySignedRoute('display.surgery', now()->addHours(config('kiosk.url_ttl_hours')), ['surgery' => $surgery->id]),
    'surgeryId' => $surgery->id,
    'blankSurgeryId' => $blank->id,
    'materials' => $surgery->materials->pluck('nome')->all(),
]));
