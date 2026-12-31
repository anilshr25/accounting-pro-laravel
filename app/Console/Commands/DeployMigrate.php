<?php

namespace App\Console\Commands;

final class DeployMigrate extends DeploymentCommand
{
    protected $signature = 'accounting:deploy-migrate';

    protected $description = 'Verify approval and migrate central and tenant databases';
}
