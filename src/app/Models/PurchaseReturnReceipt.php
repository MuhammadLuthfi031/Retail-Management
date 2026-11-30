<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu kali konfirmasi penerimaan barang PENGGANTI atas retur ke supplier (Tahap 2b).
 * Stok & average_cost berubah lewat StockMovement::record() (type 'in'); baris ini adalah
 * dokumen auditnya sekaligus kunci idempotensi.
 */
class PurchaseReturnReceipt extends Model
{
    protected $fillable = [
        'idempotency_key',
        'purchase_return_id',
        'user_id',
        'proof_path',
    ];

    public function purchaseReturn()
    {
        return $this->belongsTo(PurchaseReturn::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function items()
    {
        return $this->hasMany(PurchaseReturnReceiptItem::class);
    }
}