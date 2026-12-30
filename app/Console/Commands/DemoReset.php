<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Recria o banco local com os dados demo. Apaga todos os dados.
 * Só o mantenedor executa: exige APP_ENV=local e o nome do banco digitado.
 */
class DemoReset extends Command
{
    protected $signature   = 'demo:reset';
    protected $description = 'Apaga o banco local e recria os dados demo (somente APP_ENV=local, com confirmação digitada).';

    public function handle(): int
    {
        if (!$this->laravel->environment('local')) {
            $this->error('Recusado: demo:reset só roda com APP_ENV=local (atual: ' . $this->laravel->environment() . ').');

            return self::FAILURE;
        }

        $database = (string) config('database.connections.' . config('database.default') . '.database');

        // Sem terminal interativo a resposta vem vazia e o comando é recusado.
        if ($this->ask("Digite o nome do banco ({$database}) para apagar todos os dados") !== $database) {
            $this->error('Recusado: o nome digitado não confere. Nada foi alterado.');

            return self::FAILURE;
        }

        if ($this->call('migrate:fresh', ['--seed' => true]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        return $this->call('cache:clear');
    }
}
