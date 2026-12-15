<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Stok') }}
        </h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <x-alert />

            <!-- Filter -->
            <form method="GET" class="mb-4 bg-white p-4 rounded-lg shadow-sm flex flex-wrap gap-3 items-end">
                <div class="flex-1 min-w-[180px]">
                    <label class="block text-xs font-medium text-gray-500 mb-1">Cari</label>
                    <input type="text" name="search" value="{{ request('search') }}" placeholder="Nama atau SKU..."
                           class="w-full rounded-md border-gray-300 shadow-sm text-sm focus:border-primary-500 focus:ring-primary-500">
                </div>
                <div class="min-w-[160px]">
                    <label class="block text-xs font-medium text-gray-500 mb-1">Kategori</label>
                    <select name="category_id" class="w-full rounded-md border-gray-300 shadow-sm text-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">Semua Kategori</option>
                        @foreach ($categories as $cat)
                            <option value="{{ $cat->id }}" @selected(request('category_id') == $cat->id)>{{ $cat->name }}</option>
                        @endforeach
                    </select>
                </div>
                <label class="flex items-center gap-2 text-sm text-gray-600 pb-2">
                    <input type="checkbox" name="low_stock" value="1" @checked(request('low_stock'))
                           class="rounded border-gray-300 text-primary-600 focus:ring-primary-500">
                    Stok menipis
                </label>
                <button type="submit" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 rounded-md text-sm font-medium text-gray-700">Filter</button>
                @if (request()->anyFilled(['search', 'category_id', 'low_stock']))
                    <a href="{{ route('gudang.stok.index') }}" class="px-4 py-2 text-sm font-medium text-gray-500 hover:text-gray-700">Reset</a>
                @endif
            </form>

            <!-- ====== Desktop/tablet: tabel (≥768px) ====== -->
            <div class="hidden md:block bg-white shadow-sm sm:rounded-lg overflow-hidden overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-4 py-3 text-left font-medium text-gray-500 uppercase tracking-wider">Produk</th>
                            <th class="px-4 py-3 text-left font-medium text-gray-500 uppercase tracking-wider">Kategori</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-500 uppercase tracking-wider">Stok Saat Ini</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-500 uppercase tracking-wider">Ambang Menipis</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-500 uppercase tracking-wider">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($products as $product)
                            <tr>
                                <td class="px-4 py-3 font-medium text-gray-900">
                                    {{ $product->name }}
                                    <div class="text-xs text-gray-400 font-normal">{{ $product->sku }}</div>
                                </td>
                                <td class="px-4 py-3 text-gray-500">{{ $product->category->name }}</td>
                                <td class="px-4 py-3 text-right">
                                    <span @class([
                                        'inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium whitespace-nowrap',
                                        'bg-red-100 text-red-700' => $product->isLowStock(),
                                        'bg-gray-100 text-gray-700' => ! $product->isLowStock(),
                                    ])>
                                        {{ $product->formatStock((float) $product->stock) }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-right text-gray-500">
                                    {{ $product->formatStock((float) $product->min_stock) }}
                                </td>
                                <td class="px-4 py-3 text-right whitespace-nowrap space-x-1">
                                    <a href="{{ route('gudang.stok.show', $product) }}" class="text-xs font-medium text-gray-500 hover:text-gray-700 px-2 py-1">
                                        Riwayat
                                    </a>
                                    <button type="button" data-modal-open="stok-sesuaikan-{{ $product->id }}"
                                            class="text-xs font-semibold uppercase tracking-wide text-gray-700 hover:bg-gray-100 px-2 py-1 rounded-md">
                                        Sesuaikan Stok
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-6 py-10 text-center text-gray-400">Belum ada produk yang cocok dengan filter ini.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <!-- ====== Mobile: kartu (<768px), menggantikan tabel yang tadinya harus digeser horizontal ====== -->
            <div class="md:hidden space-y-2.5">
                @forelse ($products as $product)
                    <div class="bg-white border border-gray-200 rounded-xl p-3.5">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <div class="font-semibold text-gray-900 text-sm truncate">{{ $product->name }}</div>
                                <div class="text-xs text-gray-400 truncate">{{ $product->sku }} &middot; {{ $product->category->name }}</div>
                            </div>
                            <span @class([
                                'inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-semibold whitespace-nowrap flex-none',
                                'bg-red-100 text-red-700' => $product->isLowStock(),
                                'bg-emerald-100 text-emerald-700' => ! $product->isLowStock(),
                            ])>
                                {{ $product->isLowStock() ? 'Stok Menipis' : 'Stok Aman' }}
                            </span>
                        </div>
                        <div class="flex items-end justify-between gap-2 mt-3 pt-3 border-t border-dashed border-gray-200">
                            <div class="min-w-0">
                                <div class="text-base font-bold text-gray-900 leading-tight truncate">
                                    {{ $product->formatStock((float) $product->stock) }}
                                </div>
                                <div class="text-[11px] text-gray-400 mt-0.5">
                                    Ambang menipis: {{ $product->formatStock((float) $product->min_stock) }}
                                </div>
                            </div>
                            <div class="flex gap-1.5 flex-none">
                                <a href="{{ route('gudang.stok.show', $product) }}"
                                   class="text-xs font-medium text-gray-500 px-2.5 py-2 rounded-md hover:bg-gray-100">
                                    Riwayat
                                </a>
                                <button type="button" data-modal-open="stok-sesuaikan-{{ $product->id }}"
                                        class="text-xs font-semibold text-primary-700 bg-primary-50 px-2.5 py-2 rounded-md">
                                    Sesuaikan
                                </button>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="bg-white border border-gray-200 rounded-xl py-10 text-center text-gray-400 text-sm">
                        Belum ada produk yang cocok dengan filter ini.
                    </div>
                @endforelse
            </div>

            <!-- ====== Modal Sesuaikan Stok — 1x per produk, dipakai bareng oleh tombol tabel & kartu di atas ====== -->
            @foreach ($products as $product)
                <x-modal.modal name="stok-sesuaikan-{{ $product->id }}">
                    <div class="p-6">
                        <h3 class="text-lg font-medium text-gray-900 mb-1">Sesuaikan Stok</h3>
                        <p class="text-sm text-gray-500 mb-4">{{ $product->name }}</p>

                        <div class="flex gap-1 border-b border-gray-200 mb-4">
                            <button type="button" data-stock-tab="keluar"
                                    class="px-3 py-2 text-sm font-medium border-b-2 -mb-px border-primary-600 text-primary-600">
                                Stok Keluar
                            </button>
                            <button type="button" data-stock-tab="opname"
                                    class="px-3 py-2 text-sm font-medium border-b-2 -mb-px border-transparent text-gray-500 hover:text-gray-700">
                                Stok Opname
                            </button>
                        </div>

                        <!-- Panel: Stok Keluar -->
                        <div data-stock-panel="keluar">
                            <form method="POST" action="{{ route('gudang.stok.keluar', $product) }}">
                                @csrf
                                <input type="hidden" name="form_id" value="stok-keluar-{{ $product->id }}">
                                <p class="text-xs text-gray-500 mb-3">Untuk barang rusak, hilang, atau kadaluarsa.</p>

                                <x-input-label value="Qty Keluar (satuan dasar: {{ $product->baseUnit->unit_name ?? '-' }})" />
                                <x-text-input type="number" step="0.001" min="0.001" max="{{ (float) $product->stock }}"
                                              name="quantity" value="{{ old('form_id') === 'stok-keluar-' . $product->id ? old('quantity') : '' }}"
                                              class="mt-1 block w-full" required />
                                <p class="mt-1 text-xs text-gray-400">Stok saat ini: {{ $product->formatStock((float) $product->stock) }}</p>

                                <div class="mt-3">
                                    <x-input-label value="Keterangan (wajib)" />
                                    <textarea name="note" rows="2" required
                                              class="mt-1 block w-full rounded-md border-gray-300 shadow-sm text-sm focus:border-primary-500 focus:ring-primary-500"
                                              placeholder="Contoh: 2 pcs pecah saat penataan rak">{{ old('form_id') === 'stok-keluar-' . $product->id ? old('note') : '' }}</textarea>
                                </div>

                                <div class="flex justify-end gap-2 mt-6">
                                    <x-secondary-button type="button" data-modal-close>Batal</x-secondary-button>
                                    <x-danger-button>Catat Stok Keluar</x-danger-button>
                                </div>
                            </form>
                        </div>

                        <!-- Panel: Stok Opname -->
                        <div data-stock-panel="opname" class="hidden">
                            <form method="POST" action="{{ route('gudang.stok.opname', $product) }}">
                                @csrf
                                <input type="hidden" name="form_id" value="stok-opname-{{ $product->id }}">
                                <p class="text-xs text-gray-500 mb-3">Masukkan hasil hitung fisik, sistem otomatis hitung selisihnya.</p>

                                <x-input-label value="Stok Fisik Hasil Hitung (satuan dasar: {{ $product->baseUnit->unit_name ?? '-' }})" />
                                @php $oldPhysical = old('form_id') === 'stok-opname-' . $product->id ? old('physical_stock') : null; @endphp
                                <x-text-input type="number" step="0.001" min="0" name="physical_stock"
                                              value="{{ $oldPhysical ?? \App\Support\Number::trim((float) $product->stock) }}"
                                              class="mt-1 block w-full" required />
                                <p class="mt-1 text-xs text-gray-400">Stok menurut sistem: {{ $product->formatStock((float) $product->stock) }}</p>

                                <div class="mt-3">
                                    <x-input-label value="Keterangan (opsional)" />
                                    <textarea name="note" rows="2"
                                              class="mt-1 block w-full rounded-md border-gray-300 shadow-sm text-sm focus:border-primary-500 focus:ring-primary-500"
                                              placeholder="Contoh: opname rutin akhir bulan">{{ old('form_id') === 'stok-opname-' . $product->id ? old('note') : '' }}</textarea>
                                </div>

                                <div class="flex justify-end gap-2 mt-6">
                                    <x-secondary-button type="button" data-modal-close>Batal</x-secondary-button>
                                    <x-primary-button>Simpan Hasil Opname</x-primary-button>
                                </div>
                            </form>
                        </div>
                    </div>
                </x-modal.modal>
            @endforeach

            <div class="mt-4">{{ $products->links() }}</div>
        </div>
    </div>

    @if ($errors->any() && old('form_id'))
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var formId = @json(old('form_id'));
                // form_id polanya "stok-keluar-{id}" atau "stok-opname-{id}" --
                // keduanya sekarang berbagi 1 modal yang sama: "stok-sesuaikan-{id}".
                var modalName = formId.replace(/^stok-(keluar|opname)-/, 'stok-sesuaikan-');
                var trigger = document.querySelector('[data-modal-open="' + modalName + '"]');
                if (trigger) trigger.click();

                // Kalau yang error form Opname, pastikan tab yang aktif juga
                // Opname -- bukan cuma modal-nya kebuka doang di tab default (Keluar).
                if (formId.indexOf('stok-opname-') === 0) {
                    var modal = document.getElementById('modal-' + modalName);
                    var opnameTab = modal ? modal.querySelector('[data-stock-tab="opname"]') : null;
                    if (opnameTab) opnameTab.click();
                }
            });
        </script>
    @endif
</x-app-layout>