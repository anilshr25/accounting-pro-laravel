<?php

namespace App\Console\Commands;

use App\Services\Infrastructure\ReleaseMigration;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

final class DeployMigrate extends Command
{
    protected $signature = 'accounting:deploy-migrate';

    protected $description = 'Verify one-time release approval and migrate central and tenant databases';

    public function handle(ReleaseMigration $migration): int
    {
        if (realpath(base_path()) !== getcwd()) {
            $this->error('Run from the candidate release directory.');

            return self::FAILURE;
        }

        try {
            $migration->run(fn (string $line) => $this->output->write($line, false, OutputInterface::OUTPUT_RAW));

            return self::SUCCESS;
        } catch (RuntimeException $e) {
            $this->error('Accounting Pro migrations blocked. '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
