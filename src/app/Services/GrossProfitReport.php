<?php

namespace App\Services;

use App\Models\TransactionDetail;
use Carbon\Carbon;

/**
 * Ringkasan Untung kotor pada satu rentang waktu: Penjualan bersih − Modal barang terjual.
 *
 * SATU-SATUNYA tempat rumus ini ditulis. Dipakai Laporan (tab Ringkasan & Untung) dan Dashboard,
 * sehingga angka "Untung kotor" tidak mungkin berbeda antar halaman.
 *
 * Semua angka BERSIH dari retur pelanggan (lihat SalesReturnReport):
 *  - Penjualan bersih = penjualan kotor − nilai retur (retur dihitung menurut TANGGAL RETUR).
 *  - Modal bersih     = modal penjualan − modal barang retur yang LAYAK JUAL (kembali ke stok).
 *    Barang retur rusak tidak mengurangi modal, jadi kerugiannya tampil di untung.
 *  - Modal per baris memakai unit_cost yang dibekukan saat transaksi; bila kosong (data lama sebelum
 *    kolom itu ada) memakai average_cost produk SAAT INI sebagai perkiraan (ditandai 'legacy').
 */
class GrossProfitReport
{
    /**
     * @return array{penjualan_kotor: int, retur: int, jumlah_retur: int, penjualan_bersih: int,
     *               modal_retur: int, modal: int, untung: int, persen_untung: float, legacy: bool}
     */
    public static function summary(Carbon $from, Carbon $to): array
    {
        $base = fn () => TransactionDetail::query()
            ->join('transactions', 'transactions.id', '=', 'transaction_details.transaction_id')
            ->join('products', 'products.id', '=', 'transaction_details.product_id')
            ->where('transactions.status', 'completed')
            ->whereBetween('transactions.created_at', [$from, $to]);

        $row = $base()->selectRaw(
            'COALESCE(SUM(transaction_details.subtotal), 0) as total_omzet,
             COALESCE(SUM(COALESCE(transaction_details.unit_cost, products.average_cost) * transaction_details.quantity * transaction_details.unit_conversion), 0) as total_hpp'
        )->first();

        $retur = SalesReturnReport::summary($from, $to);

        $penjualanKotor = (int) $row->total_omzet;
        $penjualanBersih = $penjualanKotor - $retur['total'];
        $modal = (int) round($row->total_hpp - $retur['hpp']);
        $untung = $penjualanBersih - $modal;

        return [
            'penjualan_kotor' => $penjualanKotor,
            'retur' => $retur['total'],
            'jumlah_retur' => $retur['count'],
            'penjualan_bersih' => $penjualanBersih,
            'modal_retur' => (int) round($retur['hpp']),
            'modal' => $modal,
            'untung' => $untung,
            'persen_untung' => $penjualanBersih > 0 ? round($untung / $penjualanBersih * 100, 1) : 0.0,
            'legacy' => $base()->whereNull('transaction_details.unit_cost')->exists() || $retur['legacy'],
        ];
    }
}