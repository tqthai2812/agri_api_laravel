<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductPackage extends Model
{
    use HasFactory;

    protected $table = 'product_packages';

    public const DEFAULT_MAX_QUANTITY_PER_ORDER = 999;
    public const MAX_ORDER_QUANTITY = 2_147_483_647;

    protected $attributes = [
        'max_quantity_per_order' => self::DEFAULT_MAX_QUANTITY_PER_ORDER,
    ];

    protected $fillable = [
        'variant_id',
        'sku',
        'size',
        'unit',
        'price',
        'quantity_available',
        'max_quantity_per_order',
        'barcode',
        'box_barcode',
        'reorder_level',
    ];

    protected $casts = [
        'size' => 'decimal:2',
        'price' => 'decimal:2',
        'quantity_available' => 'integer',
        'max_quantity_per_order' => 'integer',
        'reorder_level' => 'integer',
    ];

    const UNIT_KG = 'kg';
    const UNIT_G = 'g';
    const UNIT_ML = 'ml';
    const UNIT_L = 'l';
    const UNIT_PIECE = 'piece';

    public function variant(): BelongsTo
    {
        return $this->belongsTo(
            ProductVariant::class,
            'variant_id'
        );
    }

    public function cartItems(): HasMany
    {
        return $this->hasMany(
            CartItem::class,
            'package_id'
        );
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(
            OrderItem::class,
            'package_id'
        );
    }

    public function inventoryTransactions(): HasMany
    {
        return $this->hasMany(
            InventoryTransaction::class,
            'package_id'
        );
    }

    public function inventoryDocumentItems(): HasMany
    {
        return $this->hasMany(
            InventoryDocumentItem::class,
            'package_id'
        );
    }

    public function stockReservations(): HasMany
    {
        return $this->hasMany(
            StockReservation::class,
            'package_id'
        );
    }

    public function inventoryLots(): HasMany
    {
        return $this->hasMany(
            InventoryLot::class,
            'package_id'
        );
    }
}