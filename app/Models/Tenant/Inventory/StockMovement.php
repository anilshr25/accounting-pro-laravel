<?php

namespace App\Models\Tenant\Inventory;

use App\Models\Tenant\Product\Product;
use App\Models\Tenant\Product\ProductType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id',
        'product_type_id',
        'direction',
        'quantity',
        'reference_type',
        'reference_id',
        'reference_line_id',
        'stock_invoice_number',
        'date',
        'remarks',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'date' => 'date',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productType(): BelongsTo
    {
        return $this->belongsTo(ProductType::class, 'product_type_id');
    }
}
