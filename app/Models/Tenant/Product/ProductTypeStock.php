<?php

namespace App\Models\Tenant\Product;

use Illuminate\Database\Eloquent\Model;

class ProductTypeStock extends Model
{
    protected $table = 'product_type_stocks';

    protected $fillable = [
        'product_id',
        'product_type_id',
        'quantity',
    ];

    protected $casts = [
        'quantity' => 'float',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function productType()
    {
        return $this->belongsTo(ProductType::class, 'product_type_id');
    }
}
