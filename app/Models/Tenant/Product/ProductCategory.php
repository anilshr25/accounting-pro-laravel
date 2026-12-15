<?php

namespace App\Models\Tenant\Product;

use Illuminate\Database\Eloquent\Model;

class ProductCategory extends Model
{
    protected $table = 'product_categories';

    protected $fillable = [
        'name',
    ];

    public $timestamps = false;
}
