<?php

namespace App\Services;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\PurchaseReturnReceipt;
use App\Models\PurchaseReturnReceiptItem;
use App\Models\StockMovement;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pintu pembuatan & penyelesaian retur ke supplier (retur pembelian).
 *
 * Invarian yang dijaga di sini:
 *  - Total qty (satuan DASAR) yang diretur per item PO tidak pernah melebihi qty
 *    yang benar-benar DITERIMA — dihitung ulang di dalam lock baris PO, bukan dari form.
 *    Satuan retur boleh beda dari satuan beli (beli 5 dus, retur 3 sachet).
 *  - Nilai retur dihitung SERVER dari HARGA BELI di PO (bukan average_cost), proporsional
 *    qty dasar; retur yang menghabiskan sisa mengambil SISA nilai supaya total nilai per
 *    item tepat = harga beli x qty diterima (tanpa selisih pembulatan).
 *  - Stok berkurang HANYA lewat StockMovement::record() (type 'return_out'); stok tidak
 *    pernah minus. average_cost DIKOREKSI (QA-025, keputusan pemilik): nilai retur (harga PO)
 *    dikeluarkan dari persediaan dan rata-rata dihitung ulang dari sisa stok.
 *  - purchase_orders (status, total_amount) dan quantity_received TIDAK diubah.
 *  - Idempotent per idempotency_key: kirim ulang mengembalikan retur yang sama.
 *
 * Tahap 2b — barang pengganti:
 *  - Admin menandai retur 'replacement' (markReplacement); status TETAP 'pending' sampai semua
 *    barang yang diretur sudah terganti. Setelah ditandai, retur tidak bisa lagi di-refund /
 *    dipotong tagihan (koreksi/pembatalan retur = QA-027, belum ada).
 *  - Gudang mengonfirmasi penerimaan pengganti (receiveReplacement), boleh bertahap. Qty pengganti
 *    kumulatif per item tidak pernah melebihi qty yang diretur; dihitung ulang di dalam lock baris retur.
 *  - Stok bertambah HANYA lewat StockMovement::record() (type 'in'). Biaya persediaan = bagian
 *    proporsional dari NILAI item retur (harga asli di PO), BUKAN harga nol dan BUKAN lewat PO baru,
 *    supaya average_cost konsisten dengan koreksi QA-025 (retur lalu pengganti penuh = rata-rata kembali).
 *    Referensi movement = nomor retur (RTP-...), sengaja BUKAN 'PO:...' agar tidak tercampur angka
 *    penerimaan PO (lihat keputusan D2 grafik barang masuk).
 *  - Idempotent per idempotency_key penerimaan (dobel-klik tidak menambah stok dua kali).
 *  - Penerimaan pengganti WAJIB berfoto bukti (proofPath): ia menambah stok, jadi harus ada jejak fisik.
 *
 * Semua perbandingan kuantitas memakai integer per-seribu agar bebas error float.
 */
class PurchaseReturnService
{
    public const RETURNABLE_STATUSES = ['partially_received', 'received'];

    /**
     * Jenis penyelesaian yang LANGSUNG menuntaskan retur (settle()). 'replacement' sengaja tidak
     * ada di sini: ia tidak menuntaskan retur, hanya menandai menunggu barang pengganti
     * (markReplacement()) dan tuntas lewat receiveReplacement().
     */
    public const SETTLEMENT_TYPES = ['refund', 'credit'];

    public const REPLACEMENT = 'replacement';

    /**
     * @param  array<int|string, array{qty?: mixed, unit_id?: mixed}>  $lines  dikunci oleh purchase_order_item_id
     * @return PurchaseReturn  ->wasRecentlyCreated === false berarti REPLAY dari request yang sama
     */
    public function process(
        PurchaseOrder $po,
        array $lines,
        string $reason,
        string $idempotencyKey,
        int $userId
    ): PurchaseReturn {
        if ($existing = $this->findReplay($idempotencyKey, $po, $userId)) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($po, $lines, $reason, $idempotencyKey, $userId) {
                // Kunci baris PO: retur bersamaan (dan penerimaan barang, yang juga mengunci PO)
                // dipaksa antre sehingga hitungan "sisa" di bawah selalu terkini.
                $locked = PurchaseOrder::whereKey($po->id)->lockForUpdate()->firstOrFail();

                if ($existing = $this->findReplay($idempotencyKey, $locked, $userId)) {
                    return $existing;
                }

                if (! in_array($locked->status, self::RETURNABLE_STATUSES, true)) {
                    throw ValidationException::withMessages([
                        'items' => 'PO ini belum ada barang yang diterima, tidak bisa diretur.',
                    ]);
                }

                $states = $this->lineStates($locked);
                $prepared = $this->prepareLines($states, $lines);
                $this->assertStockSufficient($prepared);

                $return = PurchaseReturn::createWithUniqueNumber([
                    'idempotency_key' => $idempotencyKey,
                    'purchase_order_id' => $locked->id,
                    'user_id' => $userId,
                    'reason' => $reason,
                    'total_value' => array_sum(array_column($prepared, 'value')),
                    'status' => 'pending',
                ]);

                foreach ($prepared as $line) {
                    $item = $line['item'];
                    $unit = $line['unit'];

                    PurchaseReturnItem::create([
                        'purchase_return_id' => $return->id,
                        'purchase_order_item_id' => $item->id,
                        'product_id' => $item->product_id,
                        'product_name' => $item->product->name,
                        'unit_name' => $unit->unit_name,
                        'unit_conversion' => $unit->conversion_to_base,
                        'quantity' => $line['qty_milli'] / 1000,
                        'quantity_base' => $line['base_milli'] / 1000,
                        'value' => $line['value'],
                    ]);

                    StockMovement::record(
                        product: $item->product,
                        type: 'return_out',
                        quantity: $line['base_milli'] / 1000,
                        userId: $userId,
                        reference: $return->return_number,
                        note: "Retur ke supplier PO {$locked->po_number}: " . $this->fmt($line['qty_milli']) . " {$unit->unit_name}",
                        totalCost: (float) $line['value'],
                    );
                }

                return $return;
            });
        } catch (QueryException $e) {
            // Jaring terakhir: constraint unique idempotency_key menolak INSERT karena
            // request kembar baru saja commit.
            if ($e->getCode() === '23000' && ($existing = $this->findReplay($idempotencyKey, $po, $userId))) {
                return $existing;
            }

            throw $e;
        }
    }

    /**
     * Keadaan tiap item PO yang SUDAH ada barang diterima: qty diterima/diretur/sisa (satuan
     * dasar, per-seribu) dan nilainya. Dipakai form (tampilan) DAN process() (validasi di
     * dalam lock) agar angkanya pasti sama.
     *
     * @return Collection<int, array{item: \App\Models\PurchaseOrderItem, received_base_milli: int, returned_base_milli: int, remaining_base_milli: int, total_value: int, returned_value: int, remaining_value: int, base_unit_name: string}>
     */
    public function lineStates(PurchaseOrder $po): Collection
    {
        $items = $po->items()->with(['product.units', 'productUnit'])->orderBy('id')->get();

        $returned = PurchaseReturnItem::query()
            ->whereIn('purchase_order_item_id', $items->pluck('id'))
            ->selectRaw('purchase_order_item_id, SUM(quantity_base) as base, SUM(value) as value')
            ->groupBy('purchase_order_item_id')
            ->get()
            ->keyBy('purchase_order_item_id');

        return $items
            ->filter(fn ($item) => $this->milli($item->quantity_received) > 0)
            ->mapWithKeys(function ($item) use ($returned) {
                $receivedBase = (int) round(((float) $item->quantity_received) * (float) $item->productUnit->conversion_to_base * 1000);
                $totalValue = (int) round(((int) $item->unit_price) * (float) $item->quantity_received);

                $row = $returned->get($item->id);
                $returnedBase = $row ? $this->milli($row->base) : 0;
                $returnedValue = $row ? (int) $row->value : 0;

                return [$item->id => [
                    'item' => $item,
                    'received_base_milli' => $receivedBase,
                    'returned_base_milli' => $returnedBase,
                    'remaining_base_milli' => max(0, $receivedBase - $returnedBase),
                    'total_value' => $totalValue,
                    'returned_value' => $returnedValue,
                    'remaining_value' => max(0, $totalValue - $returnedValue),
                    'base_unit_name' => $item->product->units->firstWhere('is_base_unit', true)?->unit_name ?? 'satuan dasar',
                ]];
            });
    }

    /** Apakah PO ini masih punya barang yang bisa diretur (untuk menampilkan tombol "Retur Barang"). */
    public function canReturn(PurchaseOrder $po): bool
    {
        return in_array($po->status, self::RETURNABLE_STATUSES, true)
            && $this->lineStates($po)->contains(fn ($s) => $s['remaining_base_milli'] > 0);
    }

    /** Admin menandai retur selesai (refund / potong tagihan). Hanya dari status 'pending'. */
    public function settle(PurchaseReturn $return, string $type, ?string $note, int $userId): PurchaseReturn
    {
        if (! in_array($type, self::SETTLEMENT_TYPES, true)) {
            throw ValidationException::withMessages(['settlement_type' => 'Jenis penyelesaian tidak valid.']);
        }

        return DB::transaction(function () use ($return, $type, $note, $userId) {
            $locked = PurchaseReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'Retur ini sudah diselesaikan sebelumnya.']);
            }

            if ($locked->settlement_type !== null) {
                throw ValidationException::withMessages(['status' => 'Retur ini sedang menunggu barang pengganti dari supplier, tidak bisa diselesaikan dengan cara lain.']);
            }

            $locked->update([
                'status' => 'settled',
                'settlement_type' => $type,
                'settlement_note' => $note,
                'settled_by' => $userId,
                'settled_at' => now(),
            ]);

            return $locked;
        });
    }

    /**
     * Admin memutuskan retur ini diselesaikan dengan BARANG PENGGANTI. Status tetap 'pending';
     * retur baru 'settled' setelah semua pengganti diterima (receiveReplacement()).
     */
    public function markReplacement(PurchaseReturn $return, ?string $note, int $userId): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $note, $userId) {
            $locked = PurchaseReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'Retur ini sudah diselesaikan sebelumnya.']);
            }

            if ($locked->settlement_type !== null) {
                throw ValidationException::withMessages(['settlement_type' => 'Retur ini sudah ditandai menunggu barang pengganti.']);
            }

            $locked->update([
                'settlement_type' => self::REPLACEMENT,
                'settlement_note' => $note,
                'replacement_marked_by' => $userId,
                'replacement_marked_at' => now(),
            ]);

            return $locked;
        });
    }

    /**
     * Keadaan tiap item retur terkait barang pengganti: qty diretur / sudah diterima pengganti /
     * sisa (satuan dasar, per-seribu) dan nilainya. Dipakai form (tampilan) DAN
     * receiveReplacement() (validasi di dalam lock) agar angkanya pasti sama.
     *
     * @return Collection<int, array{item: PurchaseReturnItem, returned_base_milli: int, received_base_milli: int, remaining_base_milli: int, total_value: int, received_value: int, remaining_value: int, base_unit_name: string}>
     */
    public function replacementStates(PurchaseReturn $return): Collection
    {
        $items = $return->items()->with('product.units')->orderBy('id')->get();

        $received = PurchaseReturnReceiptItem::query()
            ->whereIn('purchase_return_item_id', $items->pluck('id'))
            ->selectRaw('purchase_return_item_id, SUM(quantity_base) as base, SUM(value) as value')
            ->groupBy('purchase_return_item_id')
            ->get()
            ->keyBy('purchase_return_item_id');

        return $items->mapWithKeys(function ($item) use ($received) {
            $returnedBase = $this->milli($item->quantity_base);
            $row = $received->get($item->id);
            $receivedBase = $row ? $this->milli($row->base) : 0;
            $receivedValue = $row ? (int) $row->value : 0;

            return [$item->id => [
                'item' => $item,
                'returned_base_milli' => $returnedBase,
                'received_base_milli' => $receivedBase,
                'remaining_base_milli' => max(0, $returnedBase - $receivedBase),
                'total_value' => (int) $item->value,
                'received_value' => $receivedValue,
                'remaining_value' => max(0, ((int) $item->value) - $receivedValue),
                'base_unit_name' => $item->product->units->firstWhere('is_base_unit', true)?->unit_name ?? 'satuan dasar',
            ]];
        });
    }

    /**
     * Ringkasan ringan untuk daftar retur (kartu di halaman PO): untuk tiap retur yang sedang
     * MENUNGGU PENGGANTI, apakah masih ada qty yang belum diterima dan apakah sudah ada yang diterima.
     * Dua query untuk seluruh daftar (tanpa N+1); dihitung per ITEM karena satuan dasar antar-produk
     * tidak bisa dijumlahkan.
     *
     * @param  Collection<int, PurchaseReturn>  $returns
     * @return array<int, array{can_receive: bool, any_received: bool}>  dikunci oleh purchase_return_id
     */
    public function replacementProgress(Collection $returns): array
    {
        $awaiting = $returns->filter(fn (PurchaseReturn $r) => $r->isAwaitingReplacement());

        if ($awaiting->isEmpty()) {
            return [];
        }

        $items = PurchaseReturnItem::query()
            ->whereIn('purchase_return_id', $awaiting->pluck('id'))
            ->get(['id', 'purchase_return_id', 'quantity_base']);

        $received = PurchaseReturnReceiptItem::query()
            ->whereIn('purchase_return_item_id', $items->pluck('id'))
            ->selectRaw('purchase_return_item_id, SUM(quantity_base) as base')
            ->groupBy('purchase_return_item_id')
            ->pluck('base', 'purchase_return_item_id');

        $progress = [];
        foreach ($awaiting as $return) {
            $progress[$return->id] = ['can_receive' => false, 'any_received' => false];
        }

        foreach ($items as $item) {
            $receivedMilli = $this->milli($received[$item->id] ?? 0);

            if ($receivedMilli > 0) {
                $progress[$item->purchase_return_id]['any_received'] = true;
            }

            if ($receivedMilli < $this->milli($item->quantity_base)) {
                $progress[$item->purchase_return_id]['can_receive'] = true;
            }
        }

        return $progress;
    }

    /** Apakah retur ini menunggu pengganti DAN masih ada qty yang belum diterima (untuk tombol "Terima pengganti"). */
    public function canReceiveReplacement(PurchaseReturn $return): bool
    {
        return $return->isAwaitingReplacement()
            && $this->replacementStates($return)->contains(fn ($s) => $s['remaining_base_milli'] > 0);
    }

    /**
     * Gudang mengonfirmasi penerimaan barang pengganti (boleh sebagian). Stok & average_cost
     * dikoreksi lewat StockMovement::record(); retur menjadi 'settled' saat semua barang terganti.
     *
     * @param  array<int|string, array{qty?: mixed, unit_id?: mixed}>  $lines  dikunci oleh purchase_return_item_id
     * @param  string  $proofPath  path foto bukti di disk 'public' (sudah disimpan caller; dihapus caller bila ini replay/gagal)
     * @return PurchaseReturnReceipt  ->wasRecentlyCreated === false berarti REPLAY dari request yang sama
     */
    public function receiveReplacement(
        PurchaseReturn $return,
        array $lines,
        string $idempotencyKey,
        int $userId,
        string $proofPath
    ): PurchaseReturnReceipt {
        if ($existing = $this->findReceiptReplay($idempotencyKey, $return, $userId)) {
            return $existing;
        }

        // Jalur resmi menambah stok: bukti foto wajib (caller bertanggung jawab menyimpan file-nya).
        if (trim($proofPath) === '') {
            throw ValidationException::withMessages(['proof' => 'Foto bukti penerimaan barang pengganti wajib dilampirkan.']);
        }

        try {
            return DB::transaction(function () use ($return, $lines, $idempotencyKey, $userId, $proofPath) {
                // Kunci baris retur: dua konfirmasi bersamaan antre, sehingga "sisa" di bawah terkini.
                $locked = PurchaseReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();

                if ($existing = $this->findReceiptReplay($idempotencyKey, $locked, $userId)) {
                    return $existing;
                }

                if ($locked->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'items' => 'Retur ini sudah selesai, tidak ada barang pengganti yang perlu diterima.',
                    ]);
                }

                if ($locked->settlement_type !== self::REPLACEMENT) {
                    throw ValidationException::withMessages([
                        'items' => 'Admin belum menandai retur ini menunggu barang pengganti.',
                    ]);
                }

                $states = $this->replacementStates($locked);
                $prepared = $this->prepareReplacementLines($states, $lines);

                $receipt = PurchaseReturnReceipt::create([
                    'idempotency_key' => $idempotencyKey,
                    'purchase_return_id' => $locked->id,
                    'user_id' => $userId,
                    'proof_path' => $proofPath,
                ]);

                foreach ($prepared as $line) {
                    $returnItem = $line['item'];
                    $unit = $line['unit'];
                    $baseQty = $line['base_milli'] / 1000;

                    PurchaseReturnReceiptItem::create([
                        'purchase_return_receipt_id' => $receipt->id,
                        'purchase_return_item_id' => $returnItem->id,
                        'product_id' => $returnItem->product_id,
                        'unit_name' => $unit->unit_name,
                        'unit_conversion' => $unit->conversion_to_base,
                        'quantity' => $line['qty_milli'] / 1000,
                        'quantity_base' => $baseQty,
                        'value' => $line['value'],
                    ]);

                    // Biaya = bagian dari NILAI ASLI item retur (bukan nol): exact ke totalCost
                    // untuk average_cost, versi per-satuan-dasar yang dibulatkan hanya untuk jejak audit.
                    StockMovement::record(
                        product: $returnItem->product,
                        type: 'in',
                        quantity: $baseQty,
                        userId: $userId,
                        reference: $locked->return_number,
                        note: "Barang pengganti retur {$locked->return_number}: " . $this->fmt($line['qty_milli']) . " {$unit->unit_name}",
                        unitCost: (int) round($line['value'] / $baseQty),
                        totalCost: (float) $line['value'],
                    );
                }

                // Tuntas bila tidak ada lagi qty yang belum diganti (dihitung ulang dari DB,
                // sudah termasuk baris yang baru ditulis di transaksi ini).
                if ($this->replacementStates($locked)->every(fn ($s) => $s['remaining_base_milli'] === 0)) {
                    $locked->update([
                        'status' => 'settled',
                        'settled_by' => $userId,
                        'settled_at' => now(),
                    ]);
                }

                return $receipt;
            });
        } catch (QueryException $e) {
            // Jaring terakhir: unique idempotency_key menolak INSERT karena request kembar baru commit.
            if ($e->getCode() === '23000' && ($existing = $this->findReceiptReplay($idempotencyKey, $return, $userId))) {
                return $existing;
            }

            throw $e;
        }
    }

    /**
     * @param  Collection<int, array>  $states
     * @param  array<int|string, array>  $lines
     * @return list<array{item: \App\Models\PurchaseOrderItem, unit: \App\Models\ProductUnit, qty_milli: int, base_milli: int, value: int}>
     */
    private function prepareLines(Collection $states, array $lines): array
    {
        $prepared = [];

        foreach ($lines as $itemId => $input) {
            $qtyRaw = $input['qty'] ?? null;
            if ($qtyRaw === null || $qtyRaw === '' || $this->milli($qtyRaw) <= 0) {
                continue; // item yang tidak diretur
            }

            $state = $states->get((int) $itemId);
            if (! $state) {
                throw ValidationException::withMessages([
                    'items' => 'Ada barang yang bukan bagian dari PO ini atau belum diterima.',
                ]);
            }

            $item = $state['item'];
            $product = $item->product;
            $label = "\"{$product->name}\"";

            // Satuan retur harus salah satu satuan produk ITU (bukan satuan produk lain).
            $unit = $product->units->firstWhere('id', (int) ($input['unit_id'] ?? 0));
            if (! $unit) {
                throw ValidationException::withMessages([
                    'items' => "Pilih satuan retur yang valid untuk {$label}.",
                ]);
            }

            $qtyMilli = $this->milli($qtyRaw);
            $baseMilli = (int) round(((float) $qtyRaw) * (float) $unit->conversion_to_base * 1000);

            if ($baseMilli <= 0) {
                throw ValidationException::withMessages([
                    'items' => "Qty retur {$label} terlalu kecil.",
                ]);
            }

            if ($baseMilli > $state['remaining_base_milli']) {
                throw ValidationException::withMessages([
                    'items' => "Qty retur {$label} melebihi sisa yang bisa diretur ({$this->fmt($state['remaining_base_milli'])} {$state['base_unit_name']}).",
                ]);
            }

            if (! $product->allow_fractional_sale && $baseMilli % 1000 !== 0) {
                throw ValidationException::withMessages([
                    'items' => "Produk {$label} tidak bisa diretur dalam pecahan satuan dasar ({$state['base_unit_name']}).",
                ]);
            }

            $prepared[] = [
                'item' => $item,
                'unit' => $unit,
                'qty_milli' => $qtyMilli,
                'base_milli' => $baseMilli,
                'value' => $this->valueFor($state, $baseMilli),
            ];
        }

        if ($prepared === []) {
            throw ValidationException::withMessages([
                'items' => 'Isi qty retur minimal pada satu barang.',
            ]);
        }

        return $prepared;
    }

    /**
     * Nilai = harga beli x qty diterima, proporsional qty dasar yang diretur. Retur yang
     * menghabiskan sisa mengambil SISA nilai; selain itu dibatasi sisa nilai agar akumulasi
     * pembulatan tidak pernah membuat total nilai melebihi yang dibayar.
     */
    private function valueFor(array $state, int $baseMilli): int
    {
        if ($baseMilli === $state['remaining_base_milli']) {
            return $state['remaining_value'];
        }

        $proportional = (int) round($state['total_value'] * $baseMilli / $state['received_base_milli']);

        return min($proportional, $state['remaining_value']);
    }

    /**
     * Pra-cek stok dengan pesan yang menyebut nama produk (guard resmi tetap di
     * StockMovement::record() setelah lock produk — pesannya generik, tidak menyebut produk).
     * Produk yang sama di beberapa baris dijumlahkan.
     */
    private function assertStockSufficient(array $prepared): void
    {
        $needed = [];
        foreach ($prepared as $line) {
            $pid = $line['item']->product_id;
            $needed[$pid] = ($needed[$pid] ?? 0) + $line['base_milli'];
        }

        $stocks = Product::whereIn('id', array_keys($needed))->pluck('stock', 'id');

        foreach ($prepared as $line) {
            $pid = $line['item']->product_id;
            if (! isset($needed[$pid])) {
                continue; // sudah dicek lewat baris lain produk yang sama
            }

            $stockMilli = $this->milli($stocks[$pid] ?? 0);
            if ($needed[$pid] > $stockMilli) {
                $unitName = $line['item']->product->units->firstWhere('is_base_unit', true)?->unit_name ?? 'satuan dasar';

                throw ValidationException::withMessages([
                    'items' => "Stok \"{$line['item']->product->name}\" tidak cukup untuk diretur (stok saat ini {$this->fmt($stockMilli)} {$unitName}, diminta {$this->fmt($needed[$pid])} {$unitName}). Barang yang sudah terjual tidak bisa dikembalikan ke supplier.",
                ]);
            }

            unset($needed[$pid]);
        }
    }

    /**
     * @param  Collection<int, array>  $states
     * @param  array<int|string, array>  $lines
     * @return list<array{item: PurchaseReturnItem, unit: \App\Models\ProductUnit, qty_milli: int, base_milli: int, value: int}>
     */
    private function prepareReplacementLines(Collection $states, array $lines): array
    {
        $prepared = [];

        foreach ($lines as $itemId => $input) {
            $qtyRaw = $input['qty'] ?? null;
            if ($qtyRaw === null || $qtyRaw === '' || $this->milli($qtyRaw) <= 0) {
                continue; // item yang belum ada penggantinya
            }

            $state = $states->get((int) $itemId);
            if (! $state) {
                throw ValidationException::withMessages([
                    'items' => 'Ada barang yang bukan bagian dari retur ini.',
                ]);
            }

            $item = $state['item'];
            $product = $item->product;
            $label = "\"{$product->name}\"";

            // Satuan penerimaan harus salah satu satuan produk ITU (boleh beda dari satuan retur).
            $unit = $product->units->firstWhere('id', (int) ($input['unit_id'] ?? 0));
            if (! $unit) {
                throw ValidationException::withMessages([
                    'items' => "Pilih satuan yang valid untuk {$label}.",
                ]);
            }

            $qtyMilli = $this->milli($qtyRaw);
            $baseMilli = (int) round(((float) $qtyRaw) * (float) $unit->conversion_to_base * 1000);

            if ($baseMilli <= 0) {
                throw ValidationException::withMessages([
                    'items' => "Qty pengganti {$label} terlalu kecil.",
                ]);
            }

            if ($baseMilli > $state['remaining_base_milli']) {
                throw ValidationException::withMessages([
                    'items' => "Qty pengganti {$label} melebihi sisa yang diharapkan ({$this->fmt($state['remaining_base_milli'])} {$state['base_unit_name']}).",
                ]);
            }

            if (! $product->allow_fractional_sale && $baseMilli % 1000 !== 0) {
                throw ValidationException::withMessages([
                    'items' => "Produk {$label} tidak bisa diterima dalam pecahan satuan dasar ({$state['base_unit_name']}).",
                ]);
            }

            $prepared[] = [
                'item' => $item,
                'unit' => $unit,
                'qty_milli' => $qtyMilli,
                'base_milli' => $baseMilli,
                'value' => $this->replacementValueFor($state, $baseMilli),
            ];
        }

        if ($prepared === []) {
            throw ValidationException::withMessages([
                'items' => 'Isi qty pengganti yang diterima minimal pada satu barang.',
            ]);
        }

        return $prepared;
    }

    /**
     * Biaya persediaan batch pengganti = bagian proporsional dari nilai item retur. Penerimaan yang
     * menghabiskan sisa mengambil SISA nilai; selain itu dibatasi sisa nilai, sehingga total biaya
     * semua penerimaan per item selalu TEPAT sama dengan nilai item retur (tanpa selisih pembulatan).
     */
    private function replacementValueFor(array $state, int $baseMilli): int
    {
        if ($baseMilli === $state['remaining_base_milli']) {
            return $state['remaining_value'];
        }

        $proportional = (int) round($state['total_value'] * $baseMilli / $state['returned_base_milli']);

        return min($proportional, $state['remaining_value']);
    }

    private function findReceiptReplay(string $key, PurchaseReturn $return, int $userId): ?PurchaseReturnReceipt
    {
        $existing = PurchaseReturnReceipt::where('idempotency_key', $key)->first();

        if (! $existing) {
            return null;
        }

        // Key yang sama untuk retur/pelaku lain bukan replay yang sah: tolak jelas.
        if ((int) $existing->purchase_return_id !== (int) $return->id || (int) $existing->user_id !== $userId) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Kode penerimaan ini sudah dipakai. Muat ulang halaman lalu coba lagi.',
            ]);
        }

        return $existing;
    }

    private function findReplay(string $key, PurchaseOrder $po, int $userId): ?PurchaseReturn
    {
        $existing = PurchaseReturn::where('idempotency_key', $key)->first();

        if (! $existing) {
            return null;
        }

        // Key yang sama untuk PO/pelaku lain bukan replay yang sah: tolak jelas.
        if ((int) $existing->purchase_order_id !== (int) $po->id || (int) $existing->user_id !== $userId) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Kode retur ini sudah dipakai. Muat ulang halaman lalu coba lagi.',
            ]);
        }

        return $existing;
    }

    private function milli(mixed $value): int
    {
        return (int) round(((float) $value) * 1000);
    }

    private function fmt(int $milli): string
    {
        return rtrim(rtrim(number_format($milli / 1000, 3, ',', ''), '0'), ',');
    }
}