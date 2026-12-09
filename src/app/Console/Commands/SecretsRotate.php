<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

class SecretsRotate extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'secrets:rotate {--key=app}';

    /**
     * The console command description.
     */
    protected $description = 'Rotaciona segredos da aplicação, como APP_KEY. Atualmente suporta apenas a chave da aplicação Laravel.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $key = $this->option('key');

        if ($key !== 'app') {
            $this->error('Apenas a rotação do APP_KEY do Laravel é suportada no momento.');

            return 1;
        }

        $this->info('Rotacionando o APP_KEY do Laravel...');
        // Calls the built‑in key:generate command, which updates the .env file.
        Artisan::call('key:generate', ['--force' => true]);
        $output = Artisan::output();
        $this->line($output);
        $this->info('APP_KEY rotacionado. Lembre-se de reiniciar os contêineres da aplicação se estiver usando Docker.');

        return 0;
    }
}
