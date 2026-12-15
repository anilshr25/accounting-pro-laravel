<?php

namespace App\Models\Tenant\Product;

use Illuminate\Database\Eloquent\Model;

class ProductType extends Model
{
    protected $table = 'product_types';

    protected $fillable = [
        'name',
        'is_default',
    ];

    protected $casts = [
        'is_default' => 'boolean',
    ];

    public $timestamps = false;

    public function productStocks()
    {
        return $this->hasMany(ProductTypeStock::class, 'product_type_id');
    }
}
