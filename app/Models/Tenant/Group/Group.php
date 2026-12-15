<?php

namespace App\Models\Tenant\Group;

use App\Models\Tenant\SubGroup\SubGroup;
use Illuminate\Database\Eloquent\Model;

class Group extends Model
{
    protected $table = 'groups';

    protected $fillable = [
        'name',
    ];

    public $timestamps = false;

    public function subGroups()
    {
        return $this->hasMany(SubGroup::class, 'group_id');
    }
}
