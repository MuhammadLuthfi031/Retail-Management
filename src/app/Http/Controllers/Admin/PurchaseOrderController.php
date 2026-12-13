<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseOrderPayment;
use App\Models\Supplier;
use App\Services\PurchaseReturnReport;
use App\Services\PurchaseReturnService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PurchaseOrderController extends Controller
{
    public function index(Request $request): View
    {
        $purchaseOrders = PurchaseOrder::with('supplier')
            ->withCount('items')
            ->when($request->search, fn ($q) => $q->where('po_number', 'like', "%{$request->search}%"))
            ->when($request->supplier_id, fn ($q) => $q->where('supplier_id', $request->supplier_id))
            ->when($request->status, fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('id')
            ->paginate(10)
            ->withQueryString();

        $suppliers = Supplier::active()->orderBy('name')->get();
        $products = $this->productsForForm();

        return view('admin.pembelian.index', compact('purchaseOrders', 'suppliers', 'products'));
    }

    public function show(PurchaseOrder $pembelian): View
    {
        $pembelian->load([
            'supplier', 'createdBy', 'items.product', 'items.productUnit', 'items.receivedBy',
            'payments.uploadedBy', 'receipts.receivedBy',
            'purchaseReturns.items', 'purchaseReturns.user:id,name',
        ]);
        $suppliers = Supplier::active()->orderBy('name')->get();
        $products = $this->productsForForm();

        return view('admin.pembelian.show', [
            'po' => $pembelian,
            'suppliers' => $suppliers,
            'products' => $products,
            'canReturn' => app(PurchaseReturnService::class)->canReturn($pembelian),
            'replacementProgress' => app(PurchaseReturnService::class)->replacementProgress($pembelian->purchaseReturns),
            'valueSummary' => PurchaseReturnReport::forPurchaseOrder($pembelian),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatedHeader($request);
        $items = $this->extractItems($request);

        $po = DB::transaction(function () use ($validated, $items) {
            $po = PurchaseOrder::createWithUniquePoNumber([
                ...$validated,
                'created_by' => auth()->id(),
                'status' => 'draft',
                'payment_status' => 'unpaid',
                'total_amount' => collect($items)->sum('subtotal'),
            ]);

            foreach ($items as $item) {
                // 'id' SELALU ada di setiap baris dari extractItems() (dipakai
                // update() untuk membedakan item lama/baru — lihat method itu),
                // tapi di sini PO-nya baru dibuat, jadi tidak ada item lama sama
                // sekali. 'id' bukan fillable (primary key), jadi WAJIB dibuang
                // dulu sebelum create() — kalau tidak, create() gagal keras
                // dengan MassAssignmentException (preventSilentlyDiscardingAttributes,
                // §QA-007), walau isinya cuma null.
                unset($item['id']);
                $po->items()->create($item);
            }

            return $po;
        });

        return redirect()->route('admin.pembelian.show', $po)->with('success', "PO \"{$po->po_number}\" berhasil dibuat sebagai draft.");
    }

    public function update(Request $request, PurchaseOrder $pembelian): RedirectResponse
    {
        if ($pembelian->status !== 'draft') {
            return back()->with('error', 'PO yang sudah dipesan/diterima tidak bisa diedit lagi. Batalkan & buat PO baru kalau perlu revisi.');
        }

        $validated = $this->validatedHeader($request);
        $items = $this->extractItems($request);

        DB::transaction(function () use ($pembelian, $validated, $items) {
            $pembelian->update([
                ...$validated,
                'total_amount' => collect($items)->sum('subtotal'),
            ]);

            // Ambil semua item EXISTING (yang punya `id` dari form) sekaligus dalam
            // 1 query — sebelumnya PurchaseOrderItem::find($id) dipanggil satu per
            // satu di dalam loop (N+1). Di-scope lewat $pembelian->items() (bukan
            // PurchaseOrderItem::find() polos) sekalian menutup celah: kalau form
            // di-tamper untuk kirim `id` item milik PO LAIN, query ini tidak akan
            // menemukannya sama sekali (bukan cuma soal performa, ini juga proteksi
            // supaya edit PO A tidak bisa diam-diam mengubah qty/harga item milik PO
            // B — pola sama seperti fix di ProductController::syncUnits()).
            $existingIds = collect($items)->pluck('id')->filter()->all();
            $existingItems = $pembelian->items()->whereIn('id', $existingIds)->get()->keyBy('id');

            $keepIds = [];
            foreach ($items as $item) {
                $id = $item['id'] ?? null;
                unset($item['id']);

                if ($id) {
                    $poItem = $existingItems->get($id);

                    // $id ada TAPI tidak ditemukan di scope PO INI (§QA-004,
                    // ditemukan lewat test korektivitas) — bisa karena item
                    // itu sudah dihapus admin lain di tab berbeda (form
                    // basi), atau form di-tamper mengirim id milik PO LAIN.
                    // WAJIB ditolak DI SINI, bukan diam-diam dilewati:
                    // subtotal baris ini SUDAH KEBURU ikut dijumlahkan ke
                    // total_amount di atas (dihitung dari $items MENTAH,
                    // sebelum loop ini tahu baris mana yang beneran valid),
                    // padahal baris itu sendiri tidak pernah tersimpan —
                    // total_amount jadi lebih besar dari SUM(subtotal) item
                    // yang sungguhan ada. Melempar di sini membatalkan
                    // SELURUH transaksi (termasuk total_amount di atas),
                    // jadi PO tidak pernah tersimpan dalam keadaan angkanya
                    // sudah pasti tidak sinkron dengan isinya sendiri.
                    if (! $poItem) {
                        throw ValidationException::withMessages([
                            'items' => 'Salah satu item yang diedit sudah tidak ada lagi di PO ini (mungkin baru saja diubah di sesi lain). Muat ulang halaman lalu coba lagi.',
                        ]);
                    }

                    $poItem->update($item);
                    $keepIds[] = $poItem->id;
                } else {
                    $keepIds[] = $pembelian->items()->create($item)->id;
                }
            }
            $pembelian->items()->whereNotIn('id', $keepIds)->delete();
        });

        return back()->with('success', "PO \"{$pembelian->po_number}\" berhasil diperbarui.");
    }

    public function markOrdered(PurchaseOrder $pembelian): RedirectResponse
    {
        if ($pembelian->status !== 'draft') {
            return back()->with('error', 'Hanya PO berstatus draft yang bisa ditandai "Dipesan".');
        }

        $pembelian->update(['status' => 'ordered']);

        return back()->with('success', "PO \"{$pembelian->po_number}\" ditandai sudah dipesan ke supplier. Sekarang muncul di daftar konfirmasi penerimaan Gudang.");
    }

    public function updatePaymentStatus(Request $request, PurchaseOrder $pembelian): RedirectResponse
    {
        $validated = $request->validate([
            'payment_status' => ['required', 'in:unpaid,partial,paid'],
            // PENTING (keamanan): pakai `mimes:` eksplisit, BUKAN rule `image`
            // generik — rule `image` bawaan Laravel ikut meloloskan SVG yang
            // berpotensi stored-XSS. Sama seperti pola upload foto produk.
            'proof' => ['required', 'mimes:jpeg,jpg,png,webp', 'max:2048'],
        ]);

        // Status pembayaran CUMA BOLEH MAJU — tidak pernah bisa dikembalikan
        // dari "lunas" ke "sebagian", atau dari "sebagian" ke "belum lunas".
        // Ini keputusan bisnis yang disengaja (akuntabilitas keuangan), bukan
        // celah yang lupa ditutup — lihat PurchaseOrder::canAdvancePaymentStatusTo().
        if (! $pembelian->canAdvancePaymentStatusTo($validated['payment_status'])) {
            throw ValidationException::withMessages([
                'payment_status' => "Status pembayaran harus lebih maju dari status saat ini ({$pembelian->payment_status}) — tidak bisa sama atau dikembalikan mundur.",
            ]);
        }

        DB::transaction(function () use ($request, $pembelian, $validated) {
            $proofPath = $request->file('proof')->store('purchase-payments', 'public');

            PurchaseOrderPayment::create([
                'purchase_order_id' => $pembelian->id,
                'from_status' => $pembelian->payment_status,
                'to_status' => $validated['payment_status'],
                'proof_path' => $proofPath,
                'uploaded_by' => auth()->id(),
            ]);

            $pembelian->update(['payment_status' => $validated['payment_status']]);
        });

        return back()->with('success', 'Status pembayaran berhasil diperbarui beserta bukti pembayarannya.');
    }

    public function cancel(PurchaseOrder $pembelian): RedirectResponse
    {
        $anyReceived = $pembelian->items()->where('quantity_received', '>', 0)->exists();

        if ($anyReceived) {
            return back()->with('error', 'PO ini sudah ada barang yang diterima sebagian, tidak bisa dibatalkan lagi. Gunakan menu Stok untuk penyesuaian kalau perlu.');
        }

        if (! in_array($pembelian->status, ['draft', 'ordered'], true)) {
            return back()->with('error', 'PO ini tidak bisa dibatalkan.');
        }

        $pembelian->update(['status' => 'cancelled']);

        return back()->with('success', "PO \"{$pembelian->po_number}\" dibatalkan.");
    }

    public function destroy(PurchaseOrder $pembelian): RedirectResponse
    {
        if ($pembelian->status !== 'draft') {
            return back()->with('error', 'Hanya PO berstatus draft yang bisa dihapus. Gunakan "Batalkan" untuk PO yang sudah dipesan.');
        }

        // PENTING (jejak keuangan): updatePaymentStatus() tidak membatasi status PO,
        // jadi PO draft pun bisa sudah dibayar. Menghapusnya akan ikut menghapus
        // (cascadeOnDelete) riwayat pembayaran + bukti transfernya, dan file bukti
        // di storage tertinggal tanpa pemilik. PO yang sudah punya riwayat bayar
        // cukup di-"Batalkan" (cancel()) — datanya tetap utuh sebagai jejak audit.
        // Dua syarat dicek sekaligus: payment_status (yang dilihat user) DAN
        // keberadaan baris riwayat (invarian sebenarnya, tahan data tak konsisten).
        if ($pembelian->payment_status !== 'unpaid' || $pembelian->payments()->exists()) {
            return back()->with('error', 'PO ini sudah memiliki riwayat pembayaran sehingga tidak bisa dihapus (jejak keuangan harus tetap utuh). Gunakan "Batalkan PO" kalau memang tidak jadi dipakai.');
        }

        $pembelian->delete(); // items ikut terhapus (cascadeOnDelete)

        return redirect()->route('admin.pembelian.index')->with('success', 'PO berhasil dihapus.');
    }

    private function validatedHeader(Request $request): array
    {
        return $request->validate([
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'order_date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    private function extractItems(Request $request): array
    {
        $rawItems = $request->input('items', []);

        if (empty($rawItems)) {
            throw ValidationException::withMessages(['items' => 'Minimal harus ada 1 item produk di PO.']);
        }

        // Ambil semua ProductUnit yang direferensikan sekaligus (1 query,
        // bukan N+1 di dalam loop) untuk validasi bahwa product_unit_id yang
        // dikirim client BENAR milik product_id yang sama di baris yang sama
        // — jangan percaya begitu saja pasangan ID dari client (mis. dropdown
        // yang stale karena produk diedit di tab lain, atau form yang
        // ter-tamper). Kalau sampai lolos tidak cocok, konversi & harga di
        // alur Konfirmasi Penerimaan (§5.3/§6.3) bisa salah total — produk
        // yang di-update stok & HPP-nya jadi bukan produk yang benar. Pola
        // yang sama seperti pengecekan di PosController::checkout().
        $unitIds = collect($rawItems)->pluck('product_unit_id')->filter()->unique();
        $units = ProductUnit::whereIn('id', $unitIds)->get(['id', 'product_id'])->keyBy('id');

        $items = [];
        foreach ($rawItems as $row) {
            $productId = $row['product_id'] ?? null;
            $unitId = $row['product_unit_id'] ?? null;
            $qty = (float) ($row['quantity_ordered'] ?? 0);
            $price = (int) ($row['unit_price'] ?? 0);

            if (! $productId || ! $unitId || $qty <= 0) {
                continue;
            }

            $unit = $units->get($unitId);

            if (! $unit || (int) $unit->product_id !== (int) $productId) {
                throw ValidationException::withMessages([
                    'items' => 'Salah satu satuan yang dipilih tidak sesuai dengan produknya. Muat ulang halaman lalu pilih produk & satuannya lagi.',
                ]);
            }

            $items[] = [
                'id' => $row['id'] ?? null,
                'product_id' => $productId,
                'product_unit_id' => $unitId,
                'quantity_ordered' => $qty,
                'unit_price' => $price,
                'subtotal' => (int) round($qty * $price),
            ];
        }

        if (empty($items)) {
            throw ValidationException::withMessages(['items' => 'Minimal harus ada 1 item produk yang valid (produk, satuan, qty, dan harga wajib diisi).']);
        }

        return $items;
    }

    /** Data produk + satuan-satuannya, untuk dipakai JS mengisi dropdown satuan pembelian secara dinamis. */
    /**
     * Data produk + satuan-satuannya untuk dropdown dinamis di form PO.
     * Cuma ambil kolom yang benar-benar dipakai JS (id, nama, status satuan
     * beli) — sebelumnya eager-load `units` menarik SEMUA kolom (barcode,
     * harga jual, sort_order, timestamps, dst) yang tidak pernah dipakai di
     * sini, memperbesar query & ukuran JSON yang dikirim ke browser tanpa
     * manfaat. Method ini tetap jalan di setiap load index/show PO (bukan
     * di-cache) supaya produk yang baru saja ditambahkan langsung muncul di
     * dropdown tanpa jeda — untuk skala 1 toko, query ini masih ringan;
     * kalau katalog produk sudah sangat besar, opsi lanjutannya adalah ganti
     * jadi pencarian AJAX (mirip yang nanti dibutuhkan Modul Kasir juga).
     */
    private function productsForForm()
    {
        return Product::with(['units' => fn ($q) => $q->orderBy('sort_order')->select(['id', 'product_id', 'unit_name', 'is_purchase_unit'])])
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'sku'])
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'units' => $p->units->map(fn ($u) => [
                    'id' => $u->id,
                    'unit_name' => $u->unit_name,
                    'is_purchase_unit' => (bool) $u->is_purchase_unit,
                ]),
            ]);
    }
}