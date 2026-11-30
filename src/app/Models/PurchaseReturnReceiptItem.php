<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseReturnReceiptItem extends Model
{
    protected $fillable = [
        'purchase_return_receipt_id',
        'purchase_return_item_id',
        'product_id',
        'unit_name',
        'unit_conversion',
        'quantity',
        'quantity_base',
        'value',
    ];

    protected function casts(): array
    {
        return [
            'unit_conversion' => 'decimal:3',
            'quantity' => 'decimal:3',
            'quantity_base' => 'decimal:3',
        ];
    }

    public function receipt()
    {
        return $this->belongsTo(PurchaseReturnReceipt::class, 'purchase_return_receipt_id');
    }

    public function returnItem()
    {
        return $this->belongsTo(PurchaseReturnItem::class, 'purchase_return_item_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}