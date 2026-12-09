<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

class DbRestore extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'db:restore {file : O caminho do arquivo de backup criptografado} {--dry-run : Mostra o que seria feito sem executar}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Descriptografa e restaura um backup do banco de dados MySQL';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $encryptedPath = $this->argument('file');

        if (! File::exists($encryptedPath)) {
            $this->error("Arquivo de backup não encontrado: {$encryptedPath}");

            return Command::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info('Modo de simulação ativado. Nenhuma restauração será realizada.');
            $this->info('Ação: openssl enc -d -aes-256-cbc');
            $this->info('Ação: mysql '.Config::get('database.connections.mysql.database'));

            return Command::SUCCESS;
        }

        // Safeguard: Confirmation prompt
        if (! $this->confirm('ATENÇÃO: isso sobrescreverá o banco de dados atual. Tem certeza de que deseja continuar?', false)) {
            $this->info('Restauração cancelada.');

            return Command::SUCCESS;
        }

        $database = Config::get('database.connections.mysql.database');
        $username = Config::get('database.connections.mysql.username');
        $password = Config::get('database.connections.mysql.password');
        $host = Config::get('database.connections.mysql.host', '127.0.0.1');
        $backupPassword = Config::get('database.backup_password');

        if (! $backupPassword) {
            $this->error('DB_BACKUP_PASSWORD não está definido no arquivo .env.');

            return Command::FAILURE;
        }

        $tempDecryptedPath = storage_path('app/temp_restore_'.uniqid().'.sql');

        $this->info('Descriptografando o arquivo de backup...');

        // 1. Decrypt with OpenSSL
        $decryptProcess = new Process([
            'openssl',
            'enc',
            '-d',
            '-aes-256-cbc',
            '-salt',
            '-pbkdf2',
            '-in', $encryptedPath,
            '-out', $tempDecryptedPath,
            '-pass', "pass:{$backupPassword}",
        ]);
        $decryptProcess->run();

        if (! $decryptProcess->isSuccessful()) {
            $this->error('Falha na descriptografia: '.$decryptProcess->getErrorOutput());

            return Command::FAILURE;
        }

        $this->info('Descriptografia bem-sucedida. Importando para o banco de dados...');

        // 2. Import to MySQL
        // We pipe the file into mysql
        $importProcess = new Process([
            'mysql',
            '-h', $host,
            '-u', $username,
            "-p{$password}",
            $database,
        ]);
        $importProcess->setInput(File::get($tempDecryptedPath));
        $importProcess->run();

        if (! $importProcess->isSuccessful()) {
            $this->error('Falha na importação do banco de dados: '.$importProcess->getErrorOutput());
            if (File::exists($tempDecryptedPath)) {
                File::delete($tempDecryptedPath);
            }

            return Command::FAILURE;
        }

        // 3. Cleanup
        File::delete($tempDecryptedPath);

        $this->info("Banco de dados restaurado com sucesso a partir de {$encryptedPath}");

        return Command::SUCCESS;
    }
}
