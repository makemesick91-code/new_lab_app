<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Queue\Diagnostics\SchemaIdentifierRegistryGenerator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * R2-2 REG-A (68ma AC-R22-34) — DEV-ONLY generator of the schema identifier
 * registry used by the failed-job exception sanitiser. Refuses production and
 * any non-test connection. Reads the catalog only.
 */
final class DiagnosticsSchemaIdentifierRegistryCommand extends Command
{
    protected $signature = 'diagnostics:schema-identifier-registry
        {--connection= : The PostgreSQL test connection (default: the default connection)}
        {--write : Write the generated file (otherwise print a summary only)}';

    protected $description = 'R2-2 dev-only: regenerate the schema identifier registry from a migrated PostgreSQL test schema';

    public function handle(SchemaIdentifierRegistryGenerator $generator): int
    {
        try {
            $connection = DB::connection($this->option('connection') ?: null);
            $generator->assertPermitted((string) $this->laravel->environment(), $connection);

            $registry = $generator->read($connection);
            $signature = $generator->migrationSignature(database_path('migrations'));
            $contents = $generator->render($registry, $signature);
        } catch (Throwable $e) {
            $this->error('Refused: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line(sprintf(
            'tables=%d columns=%d constraints=%d indexes=%d migrations=%d',
            count($registry['tables']),
            count($registry['columns']),
            count($registry['constraints']),
            count($registry['indexes']),
            $signature['count'],
        ));

        if ($this->option('write')) {
            file_put_contents(base_path(SchemaIdentifierRegistryGenerator::TARGET), $contents);
            $this->info('Written '.SchemaIdentifierRegistryGenerator::TARGET);
        }

        return self::SUCCESS;
    }
}
