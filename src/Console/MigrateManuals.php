<?php

namespace ManualsChatbot\Console;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use ManualsChatbot\Services\Settings;

final class MigrateManuals extends Command
{
    use ConfirmableTrait;

    protected $signature = 'manuals:migrate
                {--force : Force the operation to run when in production}
                {--pretend : Dump the SQL queries that would be run}
                {--step : Use a separate batch for each migration}';

    protected $description = 'Run only the package migrations on the configured manuals PostgreSQL connection';

    public function handle(
        Settings $settings,
        DatabaseManager $database,
        Repository $config,
        Filesystem $files,
        Dispatcher $events,
    ): int {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $connection = $settings->connection();
        if ($database->connection($connection)->getDriverName() !== 'pgsql') {
            throw new InvalidArgumentException('Manuals require the configured PostgreSQL connection.');
        }

        $migrations = $config->get('database.migrations');
        $table = is_array($migrations) ? ($migrations['table'] ?? null) : $migrations;
        if (! is_string($table) || trim($table) === '') {
            throw new InvalidArgumentException('A migration repository table must be configured.');
        }

        $repository = new DatabaseMigrationRepository($database, $table);
        $migrator = new Migrator($repository, $database, $files, $events);

        $migrator->usingConnection($connection, function () use ($repository, $migrator): void {
            if (! $repository->repositoryExists()) {
                $repository->createRepository();
            }

            $migrator->setOutput($this->output)->run([__DIR__.'/../../database/migrations'], [
                'pretend' => (bool) $this->option('pretend'),
                'step' => (bool) $this->option('step'),
            ]);
        });

        return self::SUCCESS;
    }
}
