@php
    use App\Support\Number;
@endphp

{{--
    Konfirmasi penerimaan barang PENGGANTI atas retur ke supplier (Tahap 2b).
    Dirender Gudang\ReturPenggantiController::form. Halaman ini TIDAK memuat harga/nilai sama sekali
    (Gudang tidak boleh melihat uang), dan fotonya WAJIB: penerimaan ini menambah stok.
--}}
<x-app-layout>
    <x-slot name="header">
        <div>
            <a href="{{ route('gudang.pembelian.show', $po) }}" class="text-xs text-primary-600 hover:underline">&larr; Kembali ke PO {{ $po->po_number }}</a>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight mt-1">Terima Barang Pengganti</h2>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-4">
            <x-alert />

            @if ($errors->any())
                <div class="rounded-lg bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700" role="alert">
                    <ul class="list-disc pl-5 space-y-0.5">
                        @foreach ($errors->unique() as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="bg-white shadow-sm sm:rounded-lg p-4 text-sm grid grid-cols-2 gap-x-4 gap-y-2">
                <div><div class="text-[11px] text-gray-400">No. Retur</div><span class="font-semibold text-gray-900">{{ $return->return_number }}</span></div>
                <div><div class="text-[11px] text-gray-400">No. PO</div>{{ $po->po_number }}</div>
                <div><div class="text-[11px] text-gray-400">Supplier</div>{{ $po->supplier->name ?? '—' }}</div>
                <div><div class="text-[11px] text-gray-400">Alasan retur</div>{{ $return->reason }}</div>
            </div>

            <form method="POST" action="{{ route('gudang.pembelian.retur.pengganti.store', [$po, $return]) }}"
                  enctype="multipart/form-data" autocomplete="off" class="space-y-4">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

                <p class="text-xs text-gray-500 px-4 sm:px-0">
                    Isi qty barang pengganti yang <strong>benar-benar datang</strong> sekarang. Boleh sebagian; sisanya
                    bisa dikonfirmasi saat barang berikutnya tiba. Stok langsung bertambah setelah dikonfirmasi.
                </p>

                <div class="space-y-3">
                    @foreach ($states as $id => $s)
                        @php
                            $item = $s['item'];
                            $product = $item->product;
                            $baseName = $s['base_unit_name'];
                            $returned = $s['returned_base_milli'] / 1000;
                            $received = $s['received_base_milli'] / 1000;
                            $remaining = $s['remaining_base_milli'] / 1000;
                            $defaultUnitId = old("items.{$id}.unit_id")
                                ?? $product->units->firstWhere('unit_name', $item->unit_name)?->id
                                ?? $product->units->firstWhere('is_base_unit', true)?->id;
                        @endphp
                        <div class="bg-white shadow-sm sm:rounded-lg border border-gray-100 p-4 {{ $s['remaining_base_milli'] === 0 ? 'opacity-60' : '' }}">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="font-semibold text-gray-900 text-sm">{{ $product->name }}</div>
                                    <div class="text-xs text-gray-500 mt-0.5">
                                        Diretur {{ Number::trim($item->quantity) }} {{ $item->unit_name }}
                                        (= {{ Number::trim($returned) }} {{ $baseName }})
                                        @if ($received > 0) &middot; sudah diganti {{ Number::trim($received) }} {{ $baseName }} @endif
                                    </div>
                                </div>
                                <div class="text-right text-xs flex-none">
                                    <div class="text-gray-400">Belum diganti</div>
                                    <div class="font-semibold text-gray-900">{{ Number::trim($remaining) }} {{ $baseName }}</div>
                                </div>
                            </div>

                            @if ($s['remaining_base_milli'] === 0)
                                <p class="mt-2 text-xs text-gray-500">Sudah diganti penuh.</p>
                            @else
                                <div class="mt-3 grid grid-cols-2 gap-3">
                                    <div>
                                        <label for="qty-{{ $id }}" class="block text-xs font-medium text-gray-500 mb-1">Qty diterima</label>
                                        <input id="qty-{{ $id }}" type="number" inputmode="decimal" min="0" step="any"
                                               name="items[{{ $id }}][qty]" value="{{ old("items.{$id}.qty") }}" placeholder="0"
                                               class="w-full min-h-[44px] rounded-md border-gray-300 shadow-sm text-sm focus:border-primary-500 focus:ring-primary-500">
                                    </div>
                                    <div>
                                        <label for="unit-{{ $id }}" class="block text-xs font-medium text-gray-500 mb-1">Satuan</label>
                                        <select id="unit-{{ $id }}" name="items[{{ $id }}][unit_id]"
                                                class="w-full min-h-[44px] rounded-md border-gray-300 shadow-sm text-sm focus:border-primary-500 focus:ring-primary-500">
                                            @foreach ($product->units as $u)
                                                <option value="{{ $u->id }}" @selected((int) $u->id === (int) $defaultUnitId)>
                                                    {{ $u->unit_name }}@unless ($u->is_base_unit) (= {{ Number::trim($u->conversion_to_base) }} {{ $baseName }})@endunless
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>

                <div class="bg-white shadow-sm sm:rounded-lg p-4">
                    <label for="proof" class="block text-sm font-medium text-gray-700 mb-1">Foto Bukti Penerimaan <span class="text-red-600">*</span></label>
                    <p class="text-xs text-gray-400 mb-2">Foto fisik barang pengganti yang datang / nota dari supplier. Wajib diisi sebelum konfirmasi.</p>
                    <input id="proof" type="file" name="proof" required accept="image/jpeg,image/png,image/webp"
                           data-image-preview="proof-preview"
                           class="w-full text-sm text-gray-600 file:mr-3 file:py-1.5 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-semibold file:bg-primary-50 file:text-primary-700 hover:file:bg-primary-100">
                    <p class="text-xs text-gray-400 mt-1">Format JPG/PNG/WEBP, maksimal 2MB.</p>
                    @error('proof')
                        <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                    @enderror
                    <img id="proof-preview" alt="Pratinjau foto bukti" class="hidden mt-3 max-h-56 rounded-md border border-gray-200">
                </div>

                <div class="flex justify-end">
                    <button type="submit" class="min-h-[44px] px-6 bg-emerald-600 hover:bg-emerald-700 text-white rounded-md text-sm font-semibold">
                        Konfirmasi Penerimaan Pengganti
                    </button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>