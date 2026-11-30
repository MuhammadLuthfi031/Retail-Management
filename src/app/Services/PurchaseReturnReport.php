<?php

namespace App\Services;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnReceiptItem;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * SATU-SATUNYA sumber angka retur ke supplier (dan barang penggantinya) untuk Dashboard dan
 * detail PO — padanan SalesReturnReport untuk sisi pembelian (QA-026), supaya angka di layar tidak
 * bisa saling berbeda.
 *
 * Aturan (diputuskan bersama pemilik, Tahap 2b):
 *  - PO dan baris-barisnya TIDAK pernah diubah retur. Barang masuk BRUTO = penerimaan PO apa adanya.
 *  - Barang masuk NETO per hari = penerimaan PO − retur ke supplier (menurut TANGGAL RETUR)
 *    + barang pengganti yang diterima (menurut TANGGAL PENERIMAAN). Bisa negatif; sengaja tidak dipotong ke 0.
 *  - Barang pengganti BUKAN pembelian baru: ia hanya membatalkan pengurangan retur. Karena itu ia
 *    tidak pernah dijumlahkan ke barang masuk bruto — hanya mengimbangi retur di angka neto.
 *    (Retur Rp 288.000 lalu diganti penuh Rp 288.000 = neto tetap Rp 288.000, bukan 0 dan bukan 576.000.)
 *  - Nilai retur = harga beli di PO (PurchaseReturn.total_value), bukan average_cost.
 *  - "Tagihan setelah potongan" = nilai barang diterima − retur berjenis 'potong tagihan' yang sudah
 *    diputuskan. Refund (uang kembali) dan barang pengganti tidak mengubah tagihan. Sistem BELUM
 *    mencatat jumlah yang sudah dibayar (hanya status), jadi "sisa tagihan" belum bisa dihitung.
 */
class PurchaseReturnReport
{
    /** Nilai retur ke supplier per tanggal retur dalam rentang: baris {tanggal, total}. */
    public static function returnedPerDate(CarbonInterface $from, CarbonInterface $to): Collection
    {
        return PurchaseReturn::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as tanggal, SUM(total_value) as total')
            ->groupBy('tanggal')
            ->get();
    }

    /** Nilai barang pengganti yang DITERIMA per tanggal penerimaan dalam rentang: baris {tanggal, total}. */
    public static function replacedPerDate(CarbonInterface $from, CarbonInterface $to): Collection
    {
        return PurchaseReturnReceiptItem::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as tanggal, SUM(value) as total')
            ->groupBy('tanggal')
            ->get();
    }

    /**
     * Pengurang barang masuk bruto per tanggal (retur − pengganti), siap dipakai sebagai $subtract
     * di DashboardController::buildDailySeries(). Nilainya boleh negatif (hari ketika pengganti
     * diterima lebih besar dari retur hari itu), dan itu benar.
     *
     * @return Collection<int, object{tanggal: string, total: float}>
     */
    public static function netDeductionPerDate(CarbonInterface $from, CarbonInterface $to): Collection
    {
        $net = [];

        foreach (self::returnedPerDate($from, $to) as $row) {
            $net[$row->tanggal] = ($net[$row->tanggal] ?? 0) + (float) $row->total;
        }

        foreach (self::replacedPerDate($from, $to) as $row) {
            $net[$row->tanggal] = ($net[$row->tanggal] ?? 0) - (float) $row->total;
        }

        return collect($net)->map(fn ($total, $tanggal) => (object) ['tanggal' => $tanggal, 'total' => $total])->values();
    }

    /**
     * Ringkasan dalam rentang, untuk keterangan di bawah grafik.
     *
     * @return array{returned: int, replaced: int, count: int}
     */
    public static function summary(CarbonInterface $from, CarbonInterface $to): array
    {
        $returned = PurchaseReturn::query()
            ->whereBetween('created_at', [$from, $to])
            ->toBase()
            ->selectRaw('COALESCE(SUM(total_value), 0) as total, COUNT(*) as jumlah')
            ->first();

        $replaced = PurchaseReturnReceiptItem::query()
            ->whereBetween('created_at', [$from, $to])
            ->toBase()
            ->selectRaw('COALESCE(SUM(value), 0) as total')
            ->first();

        return [
            'returned' => (int) $returned->total,
            'replaced' => (int) $replaced->total,
            'count' => (int) $returned->jumlah,
        ];
    }

    /**
     * Rincian nilai satu PO untuk halaman detail Admin. Semua dihitung dari data, tanpa mengubah PO.
     *
     * Hubungan yang selalu berlaku (dijaga test):
     *   returned = credit + refund + replacement + undecided
     *   replacement = replaced + awaiting
     *   net = received − returned + replaced
     *
     * @return array{
     *   count: int, received: int, returned: int, replaced: int, net: int,
     *   credit: int, refund: int, replacement: int, awaiting: int, undecided: int, billable: int,
     *   paid_with_credit: bool, partial_with_credit: bool
     * }
     */
    public static function forPurchaseOrder(PurchaseOrder $po): array
    {
        // Dibulatkan SEKALI di akhir (sama dengan grafik barang masuk), bukan per baris.
        $received = (int) round((float) PurchaseOrderItem::query()
            ->where('purchase_order_id', $po->id)
            ->toBase()
            ->selectRaw('COALESCE(SUM(quantity_received * unit_price), 0) as total')
            ->first()->total);

        $returns = PurchaseReturn::query()
            ->where('purchase_order_id', $po->id)
            ->get(['id', 'status', 'settlement_type', 'total_value']);

        $replacedByReturn = $returns->isEmpty() ? collect() : PurchaseReturnReceiptItem::query()
            ->join('purchase_return_receipts', 'purchase_return_receipts.id', '=', 'purchase_return_receipt_items.purchase_return_receipt_id')
            ->whereIn('purchase_return_receipts.purchase_return_id', $returns->pluck('id'))
            ->toBase()
            ->selectRaw('purchase_return_receipts.purchase_return_id as rid, SUM(purchase_return_receipt_items.value) as total')
            ->groupBy('purchase_return_receipts.purchase_return_id')
            ->pluck('total', 'rid');

        $returned = $credit = $refund = $replacement = $undecided = 0;

        foreach ($returns as $r) {
            $value = (int) $r->total_value;
            $returned += $value;

            match (true) {
                $r->settlement_type === 'credit' => $credit += $value,
                $r->settlement_type === 'refund' => $refund += $value,
                $r->settlement_type === 'replacement' => $replacement += $value,
                default => $undecided += $value,   // pending tanpa keputusan Admin
            };
        }

        $replaced = (int) round((float) $replacedByReturn->sum());

        return [
            'count' => $returns->count(),
            'received' => $received,
            'returned' => $returned,
            'replaced' => $replaced,
            'net' => $received - $returned + $replaced,
            'credit' => $credit,
            'refund' => $refund,
            'replacement' => $replacement,
            'awaiting' => max(0, $replacement - $replaced),
            'undecided' => $undecided,
            'billable' => $received - $credit,
            'paid_with_credit' => $po->payment_status === 'paid' && $credit > 0,
            'partial_with_credit' => $po->payment_status === 'partial' && $credit > 0,
        ];
    }
}