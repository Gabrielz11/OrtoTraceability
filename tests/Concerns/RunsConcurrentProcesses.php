<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;

/**
 * Processos PHP paralelos, com conexões próprias, na instância descartável mysql_test.
 */
trait RunsConcurrentProcesses
{
    protected function requireDedicatedMysql(): void
    {
        $isDedicated = config('database.default') === 'mysql'
            && config('database.connections.mysql.database') === 'ortotraceability_test'
            && config('database.connections.mysql.username') === 'test_runner'
            && (string) config('database.connections.mysql.port') === '3307';

        if (!$isDedicated) {
            $this->markTestSkipped('Requer: php vendor/phpunit/phpunit/phpunit -c phpunit.mysql.xml');
        }

        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    /** Processo que autentica o usuário, executa o código e escreve "OK:<saida>" ou "ERR:<classe>:<mensagem>". */
    protected function child(int $userId, string $body): Process
    {
        $code = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; '
            . '$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '
            . "auth()->loginUsingId({$userId}); "
            . '$ledger = app(App\Modules\Traceability\Application\Services\CustodyLedgerService::class); '
            . '$workflow = app(App\Modules\Traceability\Application\Services\CaseCustodyWorkflowService::class); '
            . "try { {$body} } catch (Throwable \$e) { echo 'ERR:' . get_class(\$e) . ':' . \$e->getMessage(); exit(1); }";

        $process = new Process([PHP_BINARY, '-r', $code], base_path(), array_merge($_ENV, $_SERVER, [
            'APP_ENV'              => 'testing',
            'DB_CONNECTION'        => 'mysql',
            'DB_HOST'              => '127.0.0.1',
            'DB_PORT'              => '3307',
            'DB_DATABASE'          => 'ortotraceability_test',
            'DB_USERNAME'          => 'test_runner',
            'DB_PASSWORD'          => 'test_password',
            'CACHE_STORE'          => 'array',
            'QUEUE_CONNECTION'     => 'sync',
            'BROADCAST_CONNECTION' => 'null',
        ]));
        $process->setTimeout(120);

        return $process;
    }

    /**
     * Espera o filho escrever READY. Lê a saída acumulada: waitUntil() só avalia o que chega depois dele
     * e, se a saída já tiver sido lida, espera até o timeout.
     */
    protected function awaitReady(Process $process): void
    {
        while (!str_contains($process->getOutput(), 'READY') && $process->isRunning()) {
            $process->checkTimeout();
            usleep(10000);
        }
    }

    protected function describe(Process $process): string
    {
        return trim($process->getOutput() . ' ' . $process->getErrorOutput());
    }
}
