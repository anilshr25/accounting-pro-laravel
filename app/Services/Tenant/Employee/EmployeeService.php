<?php

namespace App\Services\Tenant\Employee;

use App\Http\Resources\Tenant\Employee\EmployeeResource;
use App\Models\Tenant\Customer\Customer;
use App\Models\Tenant\Employee\Employee;
use Illuminate\Support\Facades\DB;

class EmployeeService
{
    protected $employee;

    public function __construct(Employee $employee)
    {
        $this->employee = $employee;
    }

    public function paginate($request, $limit = 25)
    {
        $employee = $this->employee
            ->when($request->filled('search'), function ($query) use ($request) {
                $query->where(function ($sub) use ($request) {
                    $info = $request->search;
                    $sub->where('first_name', 'like', "%{$info}%")
                        ->orWhere('last_name', 'like', "%{$info}%")
                        ->orWhere('email', 'like', "%{$info}%")
                        ->orWhere('phone', 'like', "%{$info}%")
                        ->orWhere('address', 'like', "%{$info}%")
                        ->orWhere('designation', 'like', "%{$info}%")
                        ->orWhere('department', 'like', "%{$info}%")
                        ->orWhere('pan_no', 'like', "%{$info}%")
                        ->orWhere('license_no', 'like', "%{$info}%")
                        ->orWhere('bank_name', 'like', "%{$info}%")
                        ->orWhere('status', 'like', "%{$info}%");
                });
            })
            ->when($request->filled('address'), function ($query) use ($request) {
                $query->where('address', 'like', "%{$request->address}%");
            })
            ->when($request->filled('designation'), function ($query) use ($request) {
                $query->where('designation', 'like', "%{$request->designation}%");
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->status);
            })
            ->when($request->filled('date_from'), function ($query) use ($request) {
                $query->where('joining_date', '>=', $request->date_from);
            })
            ->when($request->filled('date_upto'), function ($query) use ($request) {
                $query->where('joining_date', '<=', $request->date_upto);
            })
            ->paginate($request->limit ?? $limit);

        return EmployeeResource::collection($employee);
    }

    public function store($data)
    {
        try {
            $wantsCustomer = $this->wantsCustomer($data) ?? false;
            unset($data['is_customer'], $data['create_customer']);

            if (isset($data['image'])) {
                $file = $data['image'];

                $filename = time().'_'.$file->getClientOriginalName();

                $destinationPath = public_path('uploads/employee/');

                if (! file_exists($destinationPath)) {
                    mkdir($destinationPath, 0777, true);
                }

                $file->move($destinationPath, $filename);

                $data['image'] = 'uploads/employee/'.$filename;
            }

            return DB::transaction(function () use ($data, $wantsCustomer) {
                $employee = $this->employee->create($data);

                if ($wantsCustomer) {
                    $this->syncCustomer($employee, $data);
                }

                return $employee->fresh();
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $employee = $this->employee
            ->with([
                'kye.addresses',
                'kye.educations',
                'kye.experiences',
                'kye.emergencyContacts',
                'kye.services',
            ])
            ->find($id);
        if (! $employee) {
            return null;
        }

        return $resource ? new EmployeeResource($employee) : $employee;
    }

    public function update($id, $data)
    {
        try {
            $employee = $this->employee->find($id);

            if (! $employee) {
                return false;
            }

            $data = array_filter($data, fn ($v) => $v !== null);
            $wantsCustomer = $this->wantsCustomer($data);
            unset($data['is_customer'], $data['create_customer']);

            if (request()->hasFile('image')) {

                if ($employee->image && file_exists(public_path($employee->image))) {
                    unlink(public_path($employee->image));
                }

                $file = request()->file('image');
                $filename = time().'_'.$file->getClientOriginalName();

                $destinationPath = public_path('uploads/employee/');

                if (! file_exists($destinationPath)) {
                    mkdir($destinationPath, 0777, true);
                }

                $file->move($destinationPath, $filename);

                $data['image'] = 'uploads/employee/'.$filename;
            }

            return DB::transaction(function () use ($employee, $data, $wantsCustomer) {
                $employee->fill($data);
                $employee->save();

                if ($wantsCustomer === true) {
                    $this->syncCustomer($employee, $data);
                } elseif ($wantsCustomer === false && $employee->customer_id) {
                    $employee->update(['customer_id' => null]);
                }

                return true;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    private function wantsCustomer(array $data): ?bool
    {
        if (! array_key_exists('is_customer', $data) && ! array_key_exists('create_customer', $data)) {
            return null;
        }

        return filter_var(
            $data['is_customer'] ?? $data['create_customer'],
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        );
    }

    private function syncCustomer(Employee $employee, array $data): void
    {
        $customer = $employee->customer;

        if (! $customer) {
            $name = trim(($employee->first_name ?? '').' '.($employee->last_name ?? ''));

            $customer = Customer::create([
                'name' => $name !== '' ? $name : 'Employee '.$employee->id,
                'email' => $data['email'] ?? $employee->email,
                'phone' => $data['phone'] ?? $employee->phone ?? '',
                'address' => $data['address'] ?? $employee->address,
            ]);

            $employee->update(['customer_id' => $customer->id]);

            return;
        }

        $updates = [];

        if (array_key_exists('first_name', $data) || array_key_exists('last_name', $data)) {
            $name = trim(($employee->first_name ?? '').' '.($employee->last_name ?? ''));

            if ($name !== '') {
                $updates['name'] = $name;
            }
        }

        foreach (['email', 'phone', 'address'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $employee->{$field};
            }
        }

        if ($updates) {
            $customer->update($updates);
        }
    }

    public function delete($id)
    {
        try {
            $employee = $this->find($id);
            if (! $employee) {
                return false;
            }

            return $employee->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }
}
