<?php

namespace App\Services\Tenant\Customer;

use App\Http\Resources\Tenant\Customer\CustomerResource;
use App\Models\Tenant\Customer\Customer;

class CustomerService
{
    protected $customer;

    public function __construct(Customer $customer)
    {
        $this->customer = $customer;
    }

    protected function applyFilters($query, $request)
    {
        $customerIds = $this->resolveCustomerIds($request);

        return $query
            ->when($customerIds !== [], function ($query) use ($customerIds) {
                $query->whereIn('id', $customerIds);
            })
            ->when($request->filled('search'), function ($query) use ($request) {
                $info = $request->search;

                $query->where(function ($q) use ($info) {
                    $q->where('name', 'like', "%{$info}%")
                        ->orWhere('email', 'like', "%{$info}%")
                        ->orWhere('phone', 'like', "%{$info}%")
                        ->orWhere('address', 'like', "%{$info}%")
                        ->orWhere('credit_balance', 'like', "%{$info}%")
                        ->orWhere('vat', 'like', "%{$info}%");
                });
            })
            ->when($request->filled('address'), function ($query) use ($request) {
                $query->where('address', 'like', "%{$request->address}%");
            })
            ->when($request->filled('credit_balance'), function ($query) use ($request) {
                $query->where('credit_balance', $request->credit_balance);
            })
            ->when($request->filled('vat'), function ($query) use ($request) {
                $query->where('vat', 'like', "%{$request->vat}%");
            });
    }

    protected function resolveCustomerIds($request): array
    {
        $ids = $request->input('customer_ids');

        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }

        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_filter(array_map('intval', $ids), fn ($id) => $id > 0));
    }

    public function paginate($request, $limit = 25)
    {
        $query = $this->applyFilters($this->customer->query(), $request);
        $perPage = $request->integer('limit', $limit);

        if ($perPage === 0) {
            $total = (clone $query)->count();
            $customer = $query->paginate(max(1, $total), ['*'], 'page', 1);
        } else {
            $customer = $query->paginate(max(1, $perPage));
        }

        return CustomerResource::collection($customer);
    }

    public function search($request, $limit = 10)
    {
        $customer = $this->customer
            ->when($request->filled('info'), function ($query) use ($request) {
                $query->where(function ($sub) use ($request) {
                    $info = $request->info;
                    $sub->where('name', 'like', "%{$info}%")
                        ->orWhere('email', 'like', "%{$info}%")
                        ->orWhere('phone', 'like', "%{$info}%")
                        ->orWhere('address', 'like', "%{$info}%");
                });
            })
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get();

        return CustomerResource::collection($customer);
    }

    public function exportCollection($request)
    {
        return $this->applyFilters($this->customer->query(), $request)
            ->orderBy('name')
            ->get();
    }

    public function store($data)
    {
        try {
            return $this->customer->create($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $customer = $this->customer->find($id);
        if (! $customer) {
            return null;
        }

        return $resource ? new CustomerResource($customer) : $customer;
    }

    public function update($id, $data)
    {
        try {
            $customer = $this->find($id);
            if (! $customer) {
                return false;
            }

            return $customer->update($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $customer = $this->find($id);
            if (! $customer) {
                return false;
            }

            return $customer->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }
}
