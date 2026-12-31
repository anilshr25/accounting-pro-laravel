<?php

namespace App\Console\Commands;

final class DeployVerify extends DeploymentCommand
{
    protected $signature = 'accounting:deploy-verify';

    protected $description = 'Cache events and verify the migrated release';
}
