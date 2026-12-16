<?php

namespace App\Jobs\Admin;

use App\Services\BusinessApplicationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class CreateBusinessJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public array $data) {}

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    // Compatibility for portal jobs already queued before the shared reservation workflow.
    public function handle(BusinessApplicationService $applications): void
    {
        $applications->createFromPortal(null, $this->data);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Queued business creation failed.', [
            'name' => $this->data['name'] ?? null,
            'tenant_id' => $this->data['tenant_id'] ?? null,
            'error' => $exception?->getMessage(),
        ]);
    }
}
