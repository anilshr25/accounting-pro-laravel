<?php

namespace App\Models\Tenant\Product;

use App\Models\Tenant\Inventory\StockMovement;
use App\Models\Tenant\Procurement\Item\ProcurementItem;
use App\Services\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    public const VAT_PERCENTAGE = 13.0;

    protected $fillable = [
        'product_name',
        'unit',
        'rate',
        'is_vat_included',
        'category',
        'type',
        'quantity',
    ];

    protected $casts = [
        'quantity' => 'float',
        'is_vat_included' => 'boolean',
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

    public function vatAmount(): float
    {
        if (! $this->is_vat_included) {
            return 0.0;
        }

        return round($this->baseAmount() * self::VAT_PERCENTAGE / 100, 2);
    }

    public function baseAmount(): float
    {
        return round((float) $this->rate * (float) $this->quantity, 2);
    }

    public function amountWithVat(): float
    {
        return round($this->baseAmount() + $this->vatAmount(), 2);
    }

    public function rateWithVat(): float
    {
        $rate = (float) $this->rate;

        return $this->is_vat_included
            ? round($rate * (1 + self::VAT_PERCENTAGE / 100), 3)
            : $rate;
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
