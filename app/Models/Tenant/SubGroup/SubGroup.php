<?php

namespace App\Models\Tenant\SubGroup;

use App\Models\Tenant\Group\Group;
use App\Models\Tenant\Product\Product;
use Illuminate\Database\Eloquent\Model;

class SubGroup extends Model
{
    protected $table = 'sub_groups';

    protected $fillable = [
        'name',
        'group_id',
    ];

    public $timestamps = false;

    public function group()
    {
        return $this->belongsTo(Group::class, 'group_id');
    }

    public function products()
    {
        return $this->hasMany(Product::class, 'sub_group_id');
    }
}
