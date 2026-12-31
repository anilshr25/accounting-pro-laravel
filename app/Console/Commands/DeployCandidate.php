<?php

namespace App\Console\Commands;

final class DeployCandidate extends DeploymentCommand
{
    protected $signature = 'accounting:deploy-candidate';

    protected $description = 'Require both release receipts before activation';
}
