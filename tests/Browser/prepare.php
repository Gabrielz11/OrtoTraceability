<?php

/**
 * Prepara o banco descartável do teste em navegador. Uso exclusivo do playwright.config.js.
 */

use App\Models\User;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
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

// Para o teste de fuso: uma cirurgia com rascunho e outra com guia confirmada há minutos e um rascunho mais novo.
Auth::login(User::where('email', 'admin@demo.com')->firstOrFail());
$service = app(AuthorizationService::class);
$draft = function (Surgery $target) use ($service) {
    return $service->store($target, ['plano_saude' => 'Operadora Demo', 'status' => 'recebida'], [
        ['descricao_produto' => 'Item livre', 'quantidade_autorizada' => 1],
    ]);
};
$firstGuide = $surgery->replicate();
$firstGuide->save();
$draft($firstGuide);
$replaced = $surgery->replicate();
$replaced->save();
$service->confirm($draft($replaced), 'complete', now()->subMinutes(10));
$draft($replaced);

URL::forceRootUrl(config('app.url'));

file_put_contents("{$dir}/fixture.json", json_encode([
    'kioskUrl'  => URL::temporarySignedRoute('display.surgery', now()->addHours(config('kiosk.url_ttl_hours')), ['surgery' => $surgery->id]),
    'surgeryId' => $surgery->id,
    'blankSurgeryId' => $blank->id,
    'firstGuideSurgeryId' => $firstGuide->id,
    'replacedSurgeryId' => $replaced->id,
    'materials' => $surgery->materials->pluck('nome')->all(),
    'procedure' => $surgery->procedimento ?: 'Procedimento não informado',
    'hospital'  => $surgery->hospital,
    'private'   => [$surgery->paciente, $surgery->medico],
]));
