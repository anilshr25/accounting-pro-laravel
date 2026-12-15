<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Tenant\Employee\Employee;
use App\Models\Tenant\Salary\Salary;

class GenerateMonthlySalary extends Command
{
    protected $signature = 'app:generate-monthly-salary {month?}';

    protected $description = 'Generate monthly employee salaries';

    public function handle()
    {
        $month = $this->argument('month')
            ?? now()->format('Y-m');

        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $this->error('Invalid month format. Use YYYY-MM.');
            return self::FAILURE;
        }

        $created = 0;

        Employee::where('status', 'active')
            ->chunkById(100, function ($employees) use ($month, &$created) {

                foreach ($employees as $employee) {

                    $salary = Salary::firstOrCreate(
                        [
                            'employee_id' => $employee->id,
                            'month' => $month,
                        ],
                        [
                            'amount' => $employee->salary,
                            'bonus_amount' => 0,
                            'deduction_amount' => 0,
                            'status' => 'pending',
                        ]
                    );

                    if ($salary->wasRecentlyCreated) {
                        $created++;
                    }
                }
            });

        $this->info("Monthly salary generated successfully.");
        $this->info("Month: {$month}");
        $this->info("New salary records: {$created}");

        return self::SUCCESS;
    }
}
