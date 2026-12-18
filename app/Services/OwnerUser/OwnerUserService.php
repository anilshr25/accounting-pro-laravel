<?php

namespace App\Services\OwnerUser;

use App\Http\Resources\OwnerUser\OwnerUserResource;
use App\Models\OwnerUser\OwnerUser;
use App\Repositories\OwnerBusinessRepository;
use App\Services\Service;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class OwnerUserService extends Service
{
    protected $uploadPath = 'owner-user';

    protected $ownerUser;

    public function __construct(OwnerUser $ownerUser, private OwnerBusinessRepository $ownership)
    {
        $this->ownerUser = $ownerUser;
    }

    public function paginate($limit, $request)
    {
        $actingOwner = auth('owner')->user();
        $actingAdmin = auth('admin')->user();

        $ownerUsers = $this->ownerUser
            ->with(['businesses.tenant'])
            ->when($request->filled('name'), function ($query) use ($request) {
                $query->where(function ($query) use ($request) {
                    $query->where('first_name', 'like', '%'.$request->name.'%')
                        ->orWhere('last_name', 'like', '%'.$request->name.'%')
                        ->orWhere('email', 'like', '%'.$request->name.'%');
                });
            })
            ->when($request->filled('is_active'), function ($query) use ($request) {
                $query->where('is_active', $request->is_active);
            })
            ->orderByDesc('id')
            ->paginate(max(1, min(100, $limit)));

        return OwnerUserResource::collection($ownerUsers);
    }

    public function store($data)
    {
        try {
            return DB::connection('central')->transaction(function () use ($data) {

                $businessIds = $data['business_ids'] ?? [];

                unset($data['business_ids'], $data['expected_business_ids']);

                if (isset($data['file']) && $data['file'] !== null) {
                    $data['image'] = $this->uploadFile($data['file'], $this->uploadPath, 'image');
                }
                if (isset($data['doc_one_file']) && $data['doc_one_file'] !== null) {
                    $data['doc_one'] = $this->uploadFile($data['doc_one_file'], $this->uploadPath, 'doc/one', 'private');
                }
                if (isset($data['doc_two_file']) && $data['doc_two_file'] !== null) {
                    $data['doc_two'] = $this->uploadFile($data['doc_two_file'], $this->uploadPath, 'doc/two', 'private');
                }
                if (isset($data['doc_three_file']) && $data['doc_three_file'] !== null) {
                    $data['doc_three'] = $this->uploadFile($data['doc_three_file'], $this->uploadPath, 'doc/three', 'private');
                }
                $data['password'] = getHashedPassword($data['password']);

                $data['approved_by'] = auth('admin')->id();
                $data['is_active'] = true;
                $data['status'] = 'approved';

                return $this->ownership->create($data, $businessIds);
            });
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($userId, $resource = true)
    {
        $actingOwner = auth('owner')->user();
        $actingAdmin = auth('admin')->user();

        $query = $this->ownerUser->with('businesses')->where('id', $userId);

        if ($actingOwner && ! $actingAdmin) {
            $query->whereHas('businesses.owners', function ($q) use ($actingOwner) {
                $q->where('owner_users.id', $actingOwner->id);
            });
        }

        $ownerUser = $query->first();

        if ($ownerUser) {
            return $resource
                ? new OwnerUserResource($ownerUser)
                : $ownerUser;
        }

        return null;
    }

    public function update($id, $data)
    {
        try {
            return DB::connection('central')->transaction(function () use ($id, $data) {
                $ownerUser = $this->ownership->lockAndSync($id, $data);
                unset($data['business_ids'], $data['expected_business_ids']);

                if (! empty($data['password'])) {
                    $data['password'] = getHashedPassword($data['password']);
                } else {
                    unset($data['password']);
                }

                if (isset($data['file']) && $data['file'] !== null) {
                    if (! empty($ownerUser->image)) {
                        $this->deleteFile(
                            $this->uploadPath,
                            $ownerUser->image
                        );
                    }

                    $data['image'] = $this->uploadFile(
                        $data['file'],
                        $this->uploadPath,
                        'image'
                    );
                }

                if (isset($data['doc_one_file']) && $data['doc_one_file'] !== null) {
                    if (! empty($ownerUser->doc_one)) {
                        $this->deleteFile(
                            $this->uploadPath,
                            $ownerUser->doc_one
                        );
                    }

                    $data['doc_one'] = $this->uploadFile(
                        $data['doc_one_file'],
                        $this->uploadPath,
                        'doc/one',
                        'private'
                    );
                }

                if (isset($data['doc_two_file']) && $data['doc_two_file'] !== null) {
                    if (! empty($ownerUser->doc_two)) {
                        $this->deleteFile(
                            $this->uploadPath,
                            $ownerUser->doc_two
                        );
                    }

                    $data['doc_two'] = $this->uploadFile(
                        $data['doc_two_file'],
                        $this->uploadPath,
                        'doc/two',
                        'private'
                    );
                }

                if (isset($data['doc_three_file']) && $data['doc_three_file'] !== null) {
                    if (! empty($ownerUser->doc_three)) {
                        $this->deleteFile(
                            $this->uploadPath,
                            $ownerUser->doc_three
                        );
                    }

                    $data['doc_three'] = $this->uploadFile(
                        $data['doc_three_file'],
                        $this->uploadPath,
                        'doc/three',
                        'private'
                    );
                }

                unset(
                    $data['file'],
                    $data['doc_one_file'],
                    $data['doc_two_file'],
                    $data['doc_three_file']
                );

                $ownerUser->update($data);

                return $ownerUser->load('businesses');
            });
        } catch (HttpExceptionInterface|ModelNotFoundException $e) {
            throw $e;
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        return $this->ownership->delete($id);
    }
}
