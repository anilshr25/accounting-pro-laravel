<?php

namespace App\Console\Commands;

use App\Models\Tenant\Tenant;
use App\Services\Tenant\Salary\SalaryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class GenerateDueSalaryPayments extends Command
{
    protected $signature = 'salary:generate-due-payments';

    protected $description = 'Generate salary payments when the salary payment date is reached';

    public function handle(): int
    {
        $failedTenants = 0;

        foreach (Tenant::query()->cursor() as $tenant) {
            try {
                $generated = $tenant->run(function (): int {
                    return app(SalaryService::class)->generateDuePayments();
                });

                $this->info("Tenant {$tenant->getTenantKey()}: {$generated} payment(s) generated.");
            } catch (Throwable $exception) {
                $failedTenants++;

                Log::error('Tenant due salary payment generation failed.', [
                    'tenant_id' => (string) $tenant->getTenantKey(),
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);

                $this->error("Tenant {$tenant->getTenantKey()}: {$exception->getMessage()}");
            }
        }

        return $failedTenants === 0 ? self::SUCCESS : self::FAILURE;
    }
}
