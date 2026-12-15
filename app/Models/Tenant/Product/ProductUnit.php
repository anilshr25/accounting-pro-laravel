<?php

namespace App\Models\Tenant\Product;

use Illuminate\Database\Eloquent\Model;

class ProductUnit extends Model
{
    protected $table = 'product_units';

    protected $fillable = [
        'name',
    ];

    public $timestamps = false;
}
