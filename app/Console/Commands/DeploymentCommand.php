<?php

namespace App\Console\Commands;

use App\Services\Infrastructure\AccountingRelease;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

abstract class DeploymentCommand extends Command
{
    public function handle(AccountingRelease $release): int
    {
        if (realpath(base_path()) !== getcwd()) {
            $this->error('Run from the candidate release directory.');

            return self::FAILURE;
        }

        try {
            $release->run($this->getName(), fn (string $line) => $this->output->write($line, false, OutputInterface::OUTPUT_RAW));

            return self::SUCCESS;
        } catch (RuntimeException $e) {
            $this->error('Accounting Pro release blocked. '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
