<?php

namespace App\Services;

use App\Jobs\Admin\ProvisionApprovedBusiness;
use App\Repositories\BusinessApplicationRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BusinessApplicationService
{
    public function __construct(private BusinessApplicationRepository $requests) {}

    public function submit(int $owner, array $data): void
    {
        $this->reserve($owner, $data);
    }

    public function createFromPortal(?int $admin, array $data): void
    {
        $id = $this->reserve(null, $data, [
            'status' => 'queued', 'reviewed_by' => $admin, 'reviewer_email' => $this->requests->reviewerEmail($admin), 'reviewed_at' => now(),
            'tenant_id' => $data['tenant_id'] ?? (string) Str::uuid(),
            'existing_tenant' => ! empty($data['tenant_id']),
            'requested_status' => $data['status'] ?? 'active',
        ]);
        try {
            Bus::dispatch(new ProvisionApprovedBusiness($id));
        } catch (\Throwable $e) {
            $this->requests->transition($id, 'queued', ['status' => 'failed', 'failed_at' => now(), 'failure_code' => 'queue_unavailable'], 0);
            throw $e;
        }
    }

    private function reserve(?int $owner, array $data, array $changes = []): int
    {
        $slug = Str::slug($data['name']);
        if ($slug === '' || strlen($slug) > 255 || ! $this->requests->available($slug, $data['email'])) {
            throw ValidationException::withMessages(['name' => 'Choose a valid, unused business name and email.']);
        }
        try {
            return $this->requests->submit($changes + [
                'owner_user_id' => $owner, 'reserved_slug' => $slug, 'reserved_email' => $data['email'],
                'created_at' => now(), 'updated_at' => now(),
            ] + Arr::only($data, ['name', 'email', 'phone', 'address', 'pan_no']));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A request with this name or email is already open.']);
        }
    }

    public function decide(int $id, int $admin, bool $approve, ?string $reason = null): void
    {
        if (! $approve && blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'A rejection reason is required.']);
        }
        $changes = $approve ? ['status' => 'queued', 'tenant_id' => (string) Str::uuid()]
            : ['status' => 'rejected', 'rejection_reason' => trim($reason), 'reserved_slug' => null, 'reserved_email' => null];
        abort_unless($this->requests->review($id, $approve, $changes + [
            'reviewed_by' => $admin, 'reviewer_email' => $this->requests->reviewerEmail($admin), 'reviewed_at' => now(),
        ]), 409, 'This request is no longer pending.');

        if ($approve) {
            try {
                Bus::dispatch(new ProvisionApprovedBusiness($id));
            } catch (\Throwable $e) {
                $this->requests->transition($id, 'queued', ['status' => 'pending', 'tenant_id' => null, 'reviewed_at' => null, 'reviewed_by' => null, 'reviewer_email' => null], 0);
                throw $e;
            }
        }
    }

    public function closeFailure(int $id, int $admin): void
    {
        $this->requests->close($id, $admin);
    }

    public function recoverStalled(): void
    {
        foreach ($this->requests->stalled() as $row) {
            $generation = $this->requests->recover($row);
            if ($generation !== null) {
                try {
                    Bus::dispatch(new ProvisionApprovedBusiness($row->id, $generation));
                } catch (\Throwable $error) {
                    report($error);
                }
            }
        }
    }

    public function provision(int $id, int $generation = 0): void
    {
        if (! $this->requests->transition($id, 'queued', ['status' => 'processing'], $generation)) {
            return;
        }
        $code = 'setup_failed';
        try {
            $row = $this->requests->find($id);
            if ((int) $row->recovery_count !== $generation || $row->status !== 'processing') {
                return;
            }
            if (! $this->requests->available($row->reserved_slug, $row->email)) {
                $code = 'business_conflict';
                throw new \RuntimeException('Business name or email already in use.');
            }
            $this->requests->provision($row);
        } catch (\Throwable $e) {
            if ($e instanceof ModelNotFoundException) {
                $code = $this->requests->missingRecordCode($e);
            }
            $this->requests->transition($id, 'processing', ['status' => 'failed', 'failed_at' => now(), 'failure_code' => $code], $generation);
            throw $e;
        }
    }
}
