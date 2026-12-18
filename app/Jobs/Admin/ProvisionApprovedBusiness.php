<?php

namespace App\Jobs\Admin;

use App\Repositories\BusinessApplicationRepository;
use App\Services\BusinessApplicationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;

class ProvisionApprovedBusiness implements ShouldQueue
{
    public int $tries = 1;

    public int $timeout = 300;

    public int $generation = 0;

    public function __construct(public int $applicationId, int $generation = 0)
    {
        $this->generation = $generation;
    }

    public function failed(?\Throwable $error): void
    {
        // A redelivery after a worker crash can exhaust the queue attempt before
        // handle() runs. Leave the claim for the bounded recovery sweep.
        if ($error instanceof MaxAttemptsExceededException || $error instanceof TimeoutExceededException) {
            return;
        }
        $repository = app(BusinessApplicationRepository::class);
        foreach (['queued', 'processing'] as $state) {
            $repository->transition($this->applicationId, $state, ['status' => 'failed', 'failed_at' => now(), 'failure_code' => 'worker_failed'], $this->generation);
        }
    }

    public function handle(BusinessApplicationService $service): void
    {
        $service->provision($this->applicationId, $this->generation);
    }
}
