<?php

namespace App\Models\Tenant\Product;

use App\Models\Tenant\Inventory\StockMovement;
use App\Models\Tenant\Procurement\Item\ProcurementItem;
use App\Models\Tenant\SubGroup\SubGroup;
use App\Services\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    public const DEFAULT_VAT_PERCENTAGE = 13.0;

    public const VAT_PERCENTAGE = 13.0;

    protected $fillable = [
        'product_name',
        'unit',
        'product_unit_id',
        'sell_price',
        'cost_price',
        'is_vat_included',
        'vat_percentage',
        'category',
        'product_category_id',
        'type',
        'product_type_id',
        'sub_group_id',
        'quantity',
    ];

    protected $casts = [
        'quantity' => 'float',
        'sell_price' => 'float',
        'cost_price' => 'float',
        'is_vat_included' => 'boolean',
        'vat_percentage' => 'float',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($product) {

            $lastCode = self::withTrashed()
                ->lockForUpdate()
                ->max('code');

            $product->code = $lastCode ? $lastCode + 1 : 01;
        });
    }

    public function setCostPriceFromRate(float $rate): void
    {
        $rate = (float) $rate;
        $vatPercentage = $this->vat_percentage ?? self::DEFAULT_VAT_PERCENTAGE;

        $costPrice = $this->is_vat_included
            ? round($rate * (1 + $vatPercentage / 100), 3)
            : round($rate, 3);

        $this->update(['cost_price' => $costPrice]);
    }

    public function setSellPrice(float $sellPrice): void
    {
        $this->update(['sell_price' => round((float) $sellPrice, 3)]);
    }

    public function subGroup()
    {
        return $this->belongsTo(SubGroup::class, 'sub_group_id');
    }

    public function productType()
    {
        return $this->belongsTo(ProductType::class, 'product_type_id');
    }

    public function productUnit()
    {
        return $this->belongsTo(ProductUnit::class, 'product_unit_id');
    }

    public function productCategory()
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    public function typeStocks()
    {
        return $this->hasMany(ProductTypeStock::class, 'product_id');
    }

    public function procurementItems()
    {
        return $this->hasMany(ProcurementItem::class);
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }
}
