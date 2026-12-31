<?php

namespace App\Console\Commands;

final class DeployWorkers extends DeploymentCommand
{
    protected $signature = 'accounting:deploy-workers';

    protected $description = 'Restart queues on the verified active release';
}
