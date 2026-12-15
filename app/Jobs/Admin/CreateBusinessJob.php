<?php

namespace App\Jobs\Admin;

use App\Services\Admin\Business\BusinessService;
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

    public function __construct(public array $data)
    {
    }

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(BusinessService $businessService): void
    {
        $business = $businessService->store($this->data);

        if (! $business) {
            Log::warning('Queued business creation was skipped.', [
                'name' => $this->data['name'] ?? null,
                'tenant_id' => $this->data['tenant_id'] ?? null,
            ]);
        }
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