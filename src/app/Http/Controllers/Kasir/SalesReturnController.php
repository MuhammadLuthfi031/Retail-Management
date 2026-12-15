<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\SalesReturn;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Daftar & detail retur penjualan MILIK KASIR SENDIRI.
 *
 * Halaman Admin (Admin\SalesReturnController) menampilkan retur dari semua
 * kasir; versi ini adalah jalur kasir dari menu sidebar "Retur Penjualan".
 * Kasir hanya bisa mencari transaksinya sendiri dan melihat retur yang ia
 * proses. Proses retur tetap lewat modal Riwayat Transaksi / tombol di sini.
 */
class SalesReturnController extends Controller
{
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'cari' => ['nullable', 'string', 'max:50'],
        ]);

        $cari = $validated['cari'] ?? '';
        $hasil = null;

        if ($cari !== '') {
            // Escape wildcard LIKE supaya "%" / "_" dicari apa adanya, sama
            // seperti halaman admin.
            $needle = addcslashes($cari, '%_\\');

            $hasil = Transaction::query()
                ->where('user_id', auth()->id())
                ->where('status', 'completed')
                ->where('invoice_number', 'like', "%{$needle}%")
                ->with(['user:id,name', 'details' => fn ($q) => $q->withSum('returnItems', 'quantity')])
                ->latest()
                ->limit(10)
                ->get();
        }

        $returns = SalesReturn::query()
            ->where('user_id', auth()->id())
            ->with(['transaction:id,invoice_number', 'user:id,name'])
            ->withCount('items')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return view('admin.retur-penjualan.index', [
            'hasil' => $hasil,
            'cari' => $cari,
            'returns' => $returns,
            'isAdmin' => false,
            'indexRoute' => 'kasir.retur-penjualan.index',
            'showRoute' => 'kasir.retur-penjualan.show',
        ]);
    }

    public function show(SalesReturn $salesReturn): View
    {
        abort_unless(
            $salesReturn->user_id === auth()->id(),
            403,
            'Anda tidak punya akses ke retur ini.'
        );

        $salesReturn->load(['items', 'transaction', 'user:id,name']);

        return view('admin.retur-penjualan.show', [
            'return' => $salesReturn,
            'indexRoute' => 'kasir.retur-penjualan.index',
        ]);
    }
}
