<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseReturn;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Services\Backup\BackupService;
use App\Services\GrossProfitReport;
use App\Services\SalesReturnReport;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Dashboard Admin (§7.1 spesifikasi): HARI INI dan hal yang perlu tindakan, bukan alat analisis.
 * Periode lain dan rincian ada di menu Laporan.
 *
 * Isi: tiga angka hari ini (penjualan bersih, untung kotor, jumlah transaksi), "Perlu perhatian"
 * (retur supplier menunggu, produk habis, status backup), grafik penjualan bersih 7 hari terakhir,
 * dan 5 produk terlaris hari ini. Angka penjualan BERSIH (dikurangi retur menurut tanggal retur)
 * lewat SalesReturnReport, dan untung lewat GrossProfitReport: sama persis dengan Modul Laporan.
 */
class DashboardController extends Controller
{
    /** Jendela grafik: 7 hari terakhir termasuk hari ini (periode lain ada di Laporan). */
    private const HARI_GRAFIK = 7;

    public function index(): View
    {
        $hariIni = Carbon::today();
        // endOfDay() — BUKAN sekadar Carbon::today() (=00:00:00) — supaya whereBetween() tidak
        // kehilangan transaksi hari ini yang timestamp-nya sudah lewat tengah malam (QA-006).
        $akhirHariIni = Carbon::today()->endOfDay();

        return view('admin.dashboard', [
            'kpi' => $this->kpiHariIni(),
            'perhatian' => $this->perluPerhatian(),
            'grafikPenjualan' => $this->grafikPenjualan($hariIni->copy()->subDays(self::HARI_GRAFIK - 1), $akhirHariIni),
            'produkTerlaris' => $this->produkTerlaris($hariIni, $akhirHariIni),
        ]);
    }

    /** Ringkasan HARI INI — selalu hari ini. */
    private function kpiHariIni(): array
    {
        $hariIni = Carbon::today();
        $akhir = Carbon::today()->endOfDay();

        // 1 query gabungan (COUNT + SUM sekaligus); toBase() supaya tidak hydrate model yang tak dipakai.
        $summary = Transaction::where('status', 'completed')->whereDate('created_at', $hariIni)
            ->toBase()->selectRaw('COUNT(*) as jumlah, COALESCE(SUM(grand_total), 0) as total')->first();

        // Retur yang TERJADI hari ini (apa pun tanggal jual transaksinya).
        $retur = SalesReturnReport::summary($hariIni, $akhir);

        return [
            'omzet' => (int) $summary->total - $retur['total'], // BERSIH
            'jumlah_transaksi' => (int) $summary->jumlah,
            // Rumus yang sama dengan Laporan (tab Ringkasan & Untung).
            'untung_kotor' => GrossProfitReport::summary($hariIni, $akhir)['untung'],
        ];
    }

    /**
     * Hal yang butuh tindakan Admin. Semua dihitung saat ini (bukan per periode).
     *
     * @return array{retur_supplier: int, produk_habis: int, backup: array{status: string, label: string, waktu: ?Carbon}}
     */
    private function perluPerhatian(): array
    {
        return [
            // Retur ke supplier yang belum diselesaikan Admin (tab "Menunggu" di halaman Retur ke Supplier).
            'retur_supplier' => PurchaseReturn::where('status', 'pending')->count(),
            // Hanya produk aktif; sama dengan angka "Habis" di Laporan > Stok.
            'produk_habis' => Product::active()->habis()->count(),
            'backup' => $this->statusBackup(),
        ];
    }

    /**
     * Ringkas kesehatan backup jadi satu kata untuk Dashboard (rinciannya ada di menu Backup).
     * Urutan: belum ada > gagal (setelah sukses terakhir) > sudah lama > berhasil.
     */
    private function statusBackup(): array
    {
        $status = app(BackupService::class)->status();
        $sukses = $status['last_success_at'];
        $gagal = $status['last_failure_at'];

        [$kode, $label] = match (true) {
            $sukses === null => ['belum', 'Belum ada'],
            $gagal !== null && $gagal->gt($sukses) => ['gagal', 'Gagal'],
            $status['stale'] => ['lama', 'Sudah lama'],
            default => ['berhasil', 'Berhasil'],
        };

        return ['status' => $kode, 'label' => $label, 'waktu' => $sukses];
    }

    /** Tren omzet harian (transaksi selesai) untuk grafik. */
    private function grafikPenjualan(Carbon $from, Carbon $to): array
    {
        $rows = Transaction::where('status', 'completed')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as tanggal, SUM(grand_total) as total')
            ->groupBy('tanggal')
            ->get();

        // Neto per hari: penjualan hari itu dikurangi retur yang terjadi hari itu. Bisa negatif bila
        // retur hari itu lebih besar dari penjualannya — sengaja TIDAK dipotong ke 0 (angka jujur).
        return $this->buildDailySeries($rows, $from, $to, SalesReturnReport::perDate($from, $to));
    }

    /** Isi tanggal yang kosong dengan 0, supaya grafik tidak bolong/miring. $subtract (opsional) dikurangkan per tanggal. */
    private function buildDailySeries(Collection $rows, Carbon $from, Carbon $to, ?Collection $subtract = null): array
    {
        $byDate = $rows->keyBy('tanggal');
        $minus = $subtract?->keyBy('tanggal');
        $labels = [];
        $values = [];

        for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
            $key = $date->toDateString();
            $labels[] = $date->format('d M');
            $values[] = (isset($byDate[$key]) ? (int) round((float) $byDate[$key]->total) : 0)
                - (isset($minus[$key]) ? (int) round((float) $minus[$key]->total) : 0);
        }

        return ['labels' => $labels, 'values' => $values];
    }

    /**
     * Top 5 produk berdasar OMZET BERSIH (bukan qty mentah — qty tidak bisa dibandingkan antar produk
     * beda satuan). Retur dikurangkan SEBELUM dipotong 5 teratas karena retur bisa mengubah peringkat;
     * produk dengan omzet bersih nol/negatif tidak ikut.
     */
    private function produkTerlaris(Carbon $from, Carbon $to): Collection
    {
        $returPerProduk = SalesReturnReport::perProduct($from, $to);

        $terlaris = TransactionDetail::query()
            ->join('transactions', 'transactions.id', '=', 'transaction_details.transaction_id')
            ->where('transactions.status', 'completed')
            ->whereBetween('transactions.created_at', [$from, $to])
            // Dikelompokkan per product_id + nama (sama seperti LaporanController),
            // BUKAN per nama saja: dua produk BERBEDA yang kebetulan bernama sama
            // (mis. beda ukuran/kategori) sebelumnya tergabung jadi satu baris
            // dan membuat peringkat Top 5 berbeda dari yang tampil di Laporan.
            ->selectRaw('transaction_details.product_id, transaction_details.product_name, SUM(transaction_details.subtotal) as total_omzet, SUM(transaction_details.quantity) as total_qty')
            ->groupBy('transaction_details.product_id', 'transaction_details.product_name')
            ->get()
            ->map(function ($row) use ($returPerProduk) {
                $ret = $returPerProduk->get(SalesReturnReport::key($row));

                return (object) [
                    'product_id' => (int) $row->product_id,
                    'product_name' => $row->product_name,
                    'total_omzet' => (int) $row->total_omzet - ($ret->omzet ?? 0),
                    'total_qty' => (float) $row->total_qty - ($ret->qty_unit ?? 0),
                ];
            })
            ->filter(fn ($row) => $row->total_omzet > 0)
            ->sortByDesc('total_omzet')
            ->take(5)
            ->values();

        // Qty di atas dalam satuan dasar; sertakan nama satuannya (1 query untuk semua baris).
        $satuan = ProductUnit::whereIn('product_id', $terlaris->pluck('product_id'))
            ->where('is_base_unit', true)->pluck('unit_name', 'product_id');

        return $terlaris->each(fn ($row) => $row->unit = $satuan[$row->product_id] ?? '');
    }
}