<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Laporan') }}
        </h2>
    </x-slot>

    @php
        // Status stok ditulis dengan kata (bukan hanya warna): [label, kelas badge].
        $statusBadge = [
            'habis' => ['Habis', 'bg-red-100 text-red-800'],
            'hampir' => ['Hampir habis', 'bg-yellow-100 text-yellow-800'],
            'aman' => ['Aman', 'bg-emerald-100 text-emerald-800'],
        ];
        $statusAktif = request('status');
        $urlStatus = fn (?string $st) => route('admin.laporan.stok', array_merge(
            request()->except(['status', 'page', 'low_stock']),
            $st ? ['status' => $st] : []
        ));
        // Banyak produk berstok 0 biasanya berarti stok awal belum diisi, bukan benar-benar habis.
        $banyakHabis = $ringkasanStatus['total'] > 0 && $ringkasanStatus['habis'] * 2 >= $ringkasanStatus['total'];
    @endphp

    <div class="py-8">
        <div class="max-w-6xl mx-auto sm:px-6 lg:px-8">
            @include('admin.laporan._tabs')

            <x-alert />

            <p class="text-sm text-gray-600 mb-3">Kondisi stok saat ini, tidak tergantung periode.</p>

            @if ($banyakHabis)
                <div role="note" class="mb-4 rounded-lg bg-yellow-50 border border-yellow-300 px-4 py-3 text-sm text-yellow-900">
                    {{ number_format($ringkasanStatus['habis'], 0, ',', '.') }} dari {{ number_format($ringkasanStatus['total'], 0, ',', '.') }} produk berstok 0.
                    Kemungkinan stok awal belum diisi. Isi lewat Penerimaan Barang atau Stok Opname.
                    <a href="{{ route('gudang.stok.index') }}" class="font-medium text-primary-700 underline">Buka Stok Opname &rsaquo;</a>
                </div>
            @endif

            <!-- Ringkasan: tiga status (bisa diklik untuk menyaring) + nilai persediaan -->
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
                @foreach (['habis' => 'text-red-700', 'hampir' => 'text-yellow-800', 'aman' => 'text-emerald-700'] as $st => $warna)
                    <a href="{{ $statusAktif === $st ? $urlStatus(null) : $urlStatus($st) }}"
                       @if ($statusAktif === $st) aria-current="true" @endif
                       @class([
                           'block bg-white p-4 rounded-lg shadow-sm hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500',
                           'ring-2 ring-primary-600' => $statusAktif === $st,
                       ])>
                        <div class="text-sm text-gray-600">{{ $statusBadge[$st][0] }}</div>
                        <div class="text-2xl font-bold mt-1 {{ $warna }}">{{ number_format($ringkasanStatus[$st], 0, ',', '.') }}</div>
                        <div class="text-xs text-gray-600 mt-1">{{ $statusAktif === $st ? 'Klik untuk tampilkan semua' : 'Klik untuk menyaring' }}</div>
                    </a>
                @endforeach
                <div class="bg-white p-4 rounded-lg shadow-sm">
                    <div class="text-sm text-gray-600">Nilai persediaan (harga modal)</div>
                    <div class="text-2xl font-bold text-gray-900 mt-1">Rp {{ number_format($totalNilaiInventori, 0, ',', '.') }}</div>
                    <div class="text-xs text-gray-600 mt-1">Stok &times; harga pokok rata-rata, bukan harga jual</div>
                </div>
            </div>

            <!-- Kategori + export -->
            <form method="GET" class="mb-4 bg-white p-4 rounded-lg shadow-sm flex flex-wrap gap-3 items-end">
                @if (in_array($statusAktif, ['habis', 'hampir', 'aman'], true))
                    <input type="hidden" name="status" value="{{ $statusAktif }}">
                @endif
                <div class="flex-1 min-w-[180px]">
                    <label for="filter-kategori" class="block text-xs font-medium text-gray-600 mb-1">Kategori</label>
                    <select id="filter-kategori" name="category_id" class="w-full rounded-md border-gray-300 shadow-sm text-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">Semua kategori</option>
                        @foreach ($categories as $cat)
                            <option value="{{ $cat->id }}" @selected(request('category_id') == $cat->id)>{{ $cat->name }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="min-h-[44px] px-5 rounded-md bg-primary-700 hover:bg-primary-800 text-white text-sm font-semibold">Terapkan</button>
                <a href="{{ route('admin.laporan.stok.pdf', request()->query()) }}"
                   class="inline-flex items-center min-h-[44px] px-5 rounded-md border border-gray-300 bg-white hover:bg-gray-50 text-gray-800 text-sm font-medium">
                    Export PDF
                </a>
            </form>

            <p class="text-sm text-gray-600 mb-2">
                {{ number_format($produk->total(), 0, ',', '.') }} produk. Yang perlu dibeli tampil paling atas.
            </p>

            <!-- Tabel — desktop/tablet (≥768px) -->
            <div class="hidden md:block bg-white shadow-sm sm:rounded-lg overflow-hidden overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-4 py-3 text-left font-medium text-gray-600 uppercase tracking-wider">Produk</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-600 uppercase tracking-wider">Stok</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-600 uppercase tracking-wider">Batas minimum</th>
                            <th class="px-4 py-3 text-center font-medium text-gray-600 uppercase tracking-wider">Status</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-600 uppercase tracking-wider">Modal / satuan dasar</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-600 uppercase tracking-wider">Nilai persediaan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($produk as $p)
                            @php $st = $p->stockStatus(); @endphp
                            <tr>
                                <td class="px-4 py-3">
                                    <div class="font-medium text-gray-900">
                                        {{ $p->name }}
                                        @unless ($p->is_active)
                                            <span class="ml-1 text-xs font-normal text-gray-600">(nonaktif)</span>
                                        @endunless
                                    </div>
                                    <div class="text-xs text-gray-600">{{ $p->category->name }}</div>
                                </td>
                                <td class="px-4 py-3 text-right text-gray-800">{{ $p->formatStock((float) $p->stock) }}</td>
                                <td class="px-4 py-3 text-right text-gray-700">{{ $p->formatStock((float) $p->min_stock) }}</td>
                                <td class="px-4 py-3 text-center">
                                    <span class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-semibold {{ $statusBadge[$st][1] }}">{{ $statusBadge[$st][0] }}</span>
                                </td>
                                <td class="px-4 py-3 text-right text-gray-700">Rp {{ number_format($p->average_cost, 0, ',', '.') }}</td>
                                <td class="px-4 py-3 text-right font-medium text-gray-900">Rp {{ number_format($p->stock * $p->average_cost, 0, ',', '.') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-6 py-10 text-center text-gray-500">
                                    Belum ada produk yang cocok dengan filter ini.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <!-- Kartu — mobile (<768px), data sama dengan tabel -->
            <div class="md:hidden space-y-2.5">
                @forelse ($produk as $p)
                    @php $st = $p->stockStatus(); @endphp
                    <div class="bg-white border border-gray-200 rounded-lg p-3">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="font-medium text-gray-900">
                                    {{ $p->name }}
                                    @unless ($p->is_active)
                                        <span class="ml-1 text-xs font-normal text-gray-600">(nonaktif)</span>
                                    @endunless
                                </div>
                                <div class="text-xs text-gray-600">{{ $p->category->name }}</div>
                            </div>
                            <span class="flex-none inline-flex px-2.5 py-0.5 rounded-full text-xs font-semibold {{ $statusBadge[$st][1] }}">{{ $statusBadge[$st][0] }}</span>
                        </div>
                        <div class="mt-2.5 pt-2.5 border-t border-dashed border-gray-200 grid grid-cols-2 gap-y-1.5 gap-x-3 text-xs">
                            <div class="flex justify-between text-gray-600"><span>Stok</span><span class="text-gray-800 font-medium">{{ $p->formatStock((float) $p->stock) }}</span></div>
                            <div class="flex justify-between text-gray-600"><span>Batas minimum</span><span class="text-gray-800 font-medium">{{ $p->formatStock((float) $p->min_stock) }}</span></div>
                            <div class="flex justify-between text-gray-600"><span>Modal</span><span class="text-gray-800 font-medium">Rp {{ number_format($p->average_cost, 0, ',', '.') }}</span></div>
                            <div class="flex justify-between text-gray-600"><span>Nilai</span><span class="text-gray-800 font-medium">Rp {{ number_format($p->stock * $p->average_cost, 0, ',', '.') }}</span></div>
                        </div>
                    </div>
                @empty
                    <div class="bg-white border border-gray-200 rounded-lg p-6 text-center text-gray-500 text-sm">
                        Belum ada produk yang cocok dengan filter ini.
                    </div>
                @endforelse
            </div>

            <div class="mt-4">
                {{ $produk->links() }}
            </div>
        </div>
    </div>
</x-app-layout>