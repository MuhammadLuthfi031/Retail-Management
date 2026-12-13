<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Laporan') }}
        </h2>
    </x-slot>

    @php
        // Periode yang sedang dipakai ikut terbawa ke semua tautan "rincian".
        $periode = ['from' => $from->toDateString(), 'to' => $to->toDateString()];
        $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.');

        $beli = request('beli') === 'hampir' ? 'hampir' : 'habis';
        $daftarBeli = $lowStockProducts->filter(fn ($p) => $p->stockStatus() === $beli)->take(5);
        // Banyak produk berstok 0 biasanya berarti stok awal belum diisi, bukan benar-benar habis.
        $banyakHabis = $ringkasanStatus['total'] > 0 && $ringkasanStatus['habis'] * 2 >= $ringkasanStatus['total'];
        $urlBeli = fn (string $st) => route('admin.laporan.ringkasan', array_merge(request()->except('beli'), ['beli' => $st]));
        $chip = 'inline-flex items-center min-h-[44px] px-4 rounded-full border text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2';
    @endphp

    <div class="py-8">
        <div class="max-w-6xl mx-auto sm:px-6 lg:px-8">
            @include('admin.laporan._tabs')

            <x-alert />

            @include('admin.laporan._filter', ['pdfRoute' => null, 'advanced' => false])

            <!-- Tiga angka utama -->
            <div class="grid grid-cols-1 lg:grid-cols-[1.4fr_1fr_1fr] gap-4 mb-4">
                <div class="bg-white p-5 rounded-lg shadow-sm">
                    <div class="text-sm text-gray-600">Penjualan</div>
                    <div class="text-3xl font-bold text-gray-900 mt-1">{{ $rp($jual['total_omzet']) }}</div>
                    <div class="text-sm text-gray-600 mt-1">
                        {{ $rp($jual['penjualan_kotor']) }} &minus; retur {{ $rp($jual['total_retur']) }} ({{ number_format($jual['jumlah_retur'], 0, ',', '.') }} retur)
                    </div>
                    <a href="{{ route('admin.laporan.penjualan', $periode) }}" class="inline-block mt-2 text-sm text-primary-700 underline">Lihat rincian penjualan &rsaquo;</a>
                </div>

                <div class="bg-white p-5 rounded-lg shadow-sm">
                    <div class="text-sm text-gray-600">Untung kotor</div>
                    <div @class([
                        'text-3xl font-bold mt-1',
                        'text-emerald-700' => $untung['totalLaba'] >= 0,
                        'text-red-600' => $untung['totalLaba'] < 0,
                    ])>{{ $rp($untung['totalLaba']) }}</div>
                    <div class="text-sm text-gray-600 mt-1">
                        {{ $untung['margin'] }}% dari penjualan. Belum dikurangi sewa, listrik, gaji, dan biaya lain.
                    </div>
                    @if ($untung['adaDataLegacy'])
                        <div class="text-xs text-gray-600 mt-1">Sebagian memakai perkiraan harga pokok (transaksi lama).</div>
                    @endif
                    <a href="{{ route('admin.laporan.laba-rugi', $periode) }}" class="inline-block mt-2 text-sm text-primary-700 underline">Untung per produk &rsaquo;</a>
                </div>

                <div class="bg-white p-5 rounded-lg shadow-sm">
                    <div class="text-sm text-gray-600">Transaksi</div>
                    <div class="text-3xl font-bold text-gray-900 mt-1">{{ number_format($jual['jumlah_transaksi'], 0, ',', '.') }}</div>
                    <div class="text-sm text-gray-600 mt-1">Rata-rata per transaksi ada di rincian.</div>
                    <a href="{{ route('admin.laporan.penjualan', $periode) }}" class="inline-block mt-2 text-sm text-primary-700 underline">Daftar transaksi &rsaquo;</a>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-5 gap-4 mb-4">
                <!-- 5 produk terlaris -->
                <div class="lg:col-span-3 bg-white p-5 rounded-lg shadow-sm">
                    <h3 class="font-semibold text-gray-900 mb-2">5 produk terlaris <span class="text-xs font-normal text-gray-600">(bersih, setelah retur)</span></h3>
                    @if ($terlaris->isEmpty())
                        <p class="text-sm text-gray-600 py-4">Belum ada penjualan di periode ini.</p>
                    @else
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-xs text-gray-600 border-b border-gray-200">
                                    <th class="text-left font-medium py-2">Produk</th>
                                    <th class="text-right font-medium py-2">Terjual</th>
                                    <th class="text-right font-medium py-2">Penjualan</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach ($terlaris as $row)
                                    <tr>
                                        <td class="py-2.5 text-gray-900">{{ $row->product_name }}</td>
                                        <td class="py-2.5 text-right text-gray-700 whitespace-nowrap">{{ rtrim(rtrim(number_format($row->qty_terjual, 3, ',', '.'), '0'), ',') }}{{ $row->unit !== '' ? ' '.$row->unit : '' }}</td>
                                        <td class="py-2.5 text-right text-gray-900 whitespace-nowrap">{{ $rp($row->omzet) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                    <a href="{{ route('admin.laporan.laba-rugi', $periode) }}" class="inline-block mt-2 text-sm text-primary-700 underline">Lihat semua produk &rsaquo;</a>
                </div>

                <!-- Perlu dibeli -->
                <div class="lg:col-span-2 bg-white p-5 rounded-lg shadow-sm">
                    <h3 class="font-semibold text-gray-900 mb-3">Perlu dibeli</h3>
                    <div class="flex flex-wrap gap-2 mb-3">
                        <a href="{{ $urlBeli('habis') }}" @if ($beli === 'habis') aria-current="true" @endif
                           class="{{ $chip }} {{ $beli === 'habis' ? 'bg-primary-50 border-primary-600 text-primary-800 font-semibold' : 'bg-white border-gray-300 text-gray-800 hover:bg-gray-50' }}">
                            Habis {{ number_format($ringkasanStatus['habis'], 0, ',', '.') }}
                        </a>
                        <a href="{{ $urlBeli('hampir') }}" @if ($beli === 'hampir') aria-current="true" @endif
                           class="{{ $chip }} {{ $beli === 'hampir' ? 'bg-primary-50 border-primary-600 text-primary-800 font-semibold' : 'bg-white border-gray-300 text-gray-800 hover:bg-gray-50' }}">
                            Hampir habis {{ number_format($ringkasanStatus['hampir'], 0, ',', '.') }}
                        </a>
                    </div>

                    @if ($beli === 'habis' && $banyakHabis)
                        <div role="note" class="rounded-lg bg-yellow-50 border border-yellow-300 px-4 py-3 text-sm text-yellow-900">
                            {{ number_format($ringkasanStatus['habis'], 0, ',', '.') }} dari {{ number_format($ringkasanStatus['total'], 0, ',', '.') }} produk berstok 0.
                            Kemungkinan stok awal belum diisi. Isi lewat Penerimaan Barang atau Stok Opname.
                            <a href="{{ route('gudang.stok.index') }}" class="font-medium text-primary-700 underline">Buka Stok Opname &rsaquo;</a>
                        </div>
                    @elseif ($daftarBeli->isEmpty())
                        <p class="text-sm text-gray-600 py-2">{{ $beli === 'habis' ? 'Tidak ada produk yang habis.' : 'Tidak ada produk yang hampir habis.' }}</p>
                    @else
                        <ul class="divide-y divide-gray-100 text-sm">
                            @foreach ($daftarBeli as $p)
                                <li class="flex items-center justify-between gap-3 py-2.5">
                                    <span class="text-gray-900">{{ $p->name }}</span>
                                    <span @class([
                                        'font-semibold whitespace-nowrap',
                                        'text-red-700' => $beli === 'habis',
                                        'text-yellow-800' => $beli === 'hampir',
                                    ])>{{ $beli === 'habis' ? 'Habis' : 'Hampir habis' }} &middot; {{ $p->formatStock((float) $p->stock) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    <a href="{{ route('admin.laporan.stok', ['status' => $beli]) }}" class="inline-block mt-2 text-sm text-primary-700 underline">Lihat semua &rsaquo;</a>
                </div>
            </div>

            <details class="mb-4 bg-white rounded-lg border border-dashed border-gray-300 px-4 py-3 text-sm text-gray-700">
                <summary class="cursor-pointer font-medium text-gray-800">Cara membaca angka ini</summary>
                <ul class="mt-2 space-y-1.5 list-disc pl-5">
                    <li><strong>Penjualan</strong> sudah dikurangi retur pelanggan, dihitung menurut tanggal retur.</li>
                    <li><strong>Untung kotor</strong> = penjualan &minus; modal barang terjual. Ini bukan untung bersih karena belum dikurangi biaya toko.</li>
                    <li><strong>Terlaris</strong> diurutkan dari jumlah terjual terbanyak pada periode yang dipilih.</li>
                    <li><strong>Perlu dibeli</strong> menunjukkan kondisi stok saat ini, tidak tergantung periode.</li>
                </ul>
            </details>
        </div>
    </div>
</x-app-layout>