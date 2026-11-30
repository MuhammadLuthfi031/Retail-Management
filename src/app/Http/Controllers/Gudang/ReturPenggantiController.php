<?php

namespace App\Http\Controllers\Gudang;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Services\PurchaseReturnService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * Konfirmasi penerimaan BARANG PENGGANTI atas retur ke supplier (Tahap 2b) — Gudang DAN Admin
 * (group role:admin,gudang). Admin yang menandai retur 'barang pengganti'; Gudang yang mengonfirmasi
 * barangnya benar-benar datang, dengan FOTO BUKTI wajib (penerimaan ini menambah stok).
 *
 * Halaman ini sengaja TIDAK memuat harga/nilai sama sekali (Gudang tidak boleh melihat uang).
 * Aturan bisnis, nilai persediaan, & konkurensi ada di PurchaseReturnService.
 */
class ReturPenggantiController extends Controller
{
    public function __construct(private PurchaseReturnService $service)
    {
    }

    public function form(PurchaseOrder $pembelian, PurchaseReturn $purchaseReturn): View|RedirectResponse
    {
        $this->pastikanMilikPo($pembelian, $purchaseReturn);

        if (! $purchaseReturn->isAwaitingReplacement()) {
            return redirect()->route('gudang.pembelian.show', $pembelian)
                ->with('error', 'Retur ini tidak sedang menunggu barang pengganti.');
        }

        $states = $this->service->replacementStates($purchaseReturn);

        if (! $states->contains(fn ($s) => $s['remaining_base_milli'] > 0)) {
            return redirect()->route('gudang.pembelian.show', $pembelian)
                ->with('error', 'Semua barang pengganti untuk retur ini sudah diterima.');
        }

        $pembelian->load('supplier:id,name');

        return view('gudang.pembelian.retur-pengganti', [
            'po' => $pembelian,
            'return' => $purchaseReturn,
            'states' => $states,
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, PurchaseOrder $pembelian, PurchaseReturn $purchaseReturn): RedirectResponse
    {
        $this->pastikanMilikPo($pembelian, $purchaseReturn);

        // Validasi bukti foto DI LUAR transaksi (fail fast), dengan `mimes:` eksplisit — BUKAN rule
        // `image` generik (svg bisa stored-XSS). `mimes` membaca ISI file, jadi svg/PHP yang
        // menyamar sebagai .png ikut ditolak. Pola sama dengan bukti penerimaan PO & pembayaran.
        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'items' => ['required', 'array'],
            'items.*.qty' => ['nullable', 'numeric', 'min:0', 'max:999999999.999', 'decimal:0,3'],
            'items.*.unit_id' => ['nullable', 'integer'],
            'proof' => ['required', 'mimes:jpeg,jpg,png,webp', 'max:2048'],
        ], [
            'items.required' => 'Isi qty pengganti yang diterima minimal pada satu barang.',
            'items.*.qty.numeric' => 'Qty pengganti harus berupa angka.',
            'items.*.qty.min' => 'Qty pengganti tidak boleh negatif.',
            'items.*.qty.max' => 'Qty pengganti terlalu besar.',
            'items.*.qty.decimal' => 'Qty pengganti maksimal 3 angka di belakang koma.',
            'items.*.unit_id.integer' => 'Satuan tidak valid.',
            'proof.required' => 'Foto bukti penerimaan barang pengganti wajib dilampirkan.',
            'proof.mimes' => 'Bukti harus berupa foto JPG, PNG, atau WEBP.',
            'proof.max' => 'Ukuran foto bukti maksimal 2MB.',
            'proof.uploaded' => 'Foto gagal diunggah. Coba lagi atau gunakan foto lain (maksimal 2MB).',
        ]);

        // File disimpan SEBELUM service dipanggil karena path-nya ikut ditulis di baris penerimaan.
        // Karena itu SETIAP jalur yang tidak menghasilkan penerimaan baru wajib menghapusnya lagi
        // (gagal validasi bisnis, error DB, atau replay) — supaya tidak ada foto yatim.
        $path = $request->file('proof')->store('purchase-return-receipts', 'public');

        try {
            $receipt = $this->service->receiveReplacement(
                return: $purchaseReturn,
                lines: $validated['items'],
                idempotencyKey: $validated['idempotency_key'],
                userId: (int) auth()->id(),
                proofPath: $path,
            );
        } catch (Throwable $e) {
            Storage::disk('public')->delete($path);

            throw $e;
        }

        if (! $receipt->wasRecentlyCreated) {
            Storage::disk('public')->delete($path);   // replay: foto yang baru diunggah tidak dipakai

            $message = "Penerimaan pengganti untuk retur {$purchaseReturn->return_number} sudah tercatat sebelumnya (tidak dicatat ganda).";
        } else {
            $selesai = PurchaseReturn::whereKey($purchaseReturn->id)->value('status') === 'settled';
            $message = "Penerimaan barang pengganti retur {$purchaseReturn->return_number} berhasil dicatat. Stok & harga pokok rata-rata sudah diperbarui."
                . ($selesai ? ' Semua barang sudah terganti, retur selesai.' : '');
        }

        $tujuan = auth()->user()->isAdmin()
            ? route('admin.retur-pembelian.show', $purchaseReturn)
            : route('gudang.pembelian.show', $pembelian);

        return redirect($tujuan)->with('success', $message);
    }

    /** Retur harus milik PO di URL — mencegah mengutak-atik retur PO lain lewat URL. */
    private function pastikanMilikPo(PurchaseOrder $pembelian, PurchaseReturn $purchaseReturn): void
    {
        abort_unless((int) $purchaseReturn->purchase_order_id === (int) $pembelian->id, 404);
    }
}