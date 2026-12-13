<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Laporan') }}
        </h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-6xl mx-auto sm:px-6 lg:px-8">
            @include('admin.laporan._tabs')

            <x-alert />

            @if ($adaDataLegacy)
                <div class="mb-4 rounded-lg bg-amber-50 border border-amber-200 px-4 py-3 text-sm text-amber-800">
                    Sebagian transaksi di rentang ini dibuat sebelum sistem mencatat snapshot harga pokok per baris.
                    Untuk baris tersebut, laporan memakai harga pokok rata-rata TERKINI sebagai perkiraan
                    (bukan harga pokok asli saat transaksi itu terjadi).
                </div>
            @endif

            @include('admin.laporan._filter', ['pdfRoute' => 'admin.laporan.laba-rugi.pdf', 'advanced' => false])

            <!-- Ringkasan: dibaca sebagai rumus (Penjualan − Modal = Untung kotor). Semua angka BERSIH dari retur pelanggan -->
            <div class="bg-white p-5 rounded-lg shadow-sm mb-3">
                <div class="grid grid-cols-1 md:grid-cols-[1fr_auto_1fr_auto_1fr] items-center gap-3 md:gap-5">
                    <div>
                        <div class="text-sm text-gray-600">Penjualan</div>
                        <div class="text-2xl md:text-3xl font-bold text-gray-900 mt-1">Rp {{ number_format($totalOmzet, 0, ',', '.') }}</div>
                        <div class="text-xs text-gray-600 mt-1">
                            Rp {{ number_format($penjualanKotor, 0, ',', '.') }} &minus; retur Rp {{ number_format($totalRetur, 0, ',', '.') }} ({{ number_format($jumlahRetur, 0, ',', '.') }} retur)
                        </div>
                    </div>
                    <div class="text-2xl text-gray-500 md:text-center" aria-hidden="true">&minus;</div>
                    <div>
                        <div class="text-sm text-gray-600">Modal barang terjual</div>
                        <div class="text-2xl md:text-3xl font-bold text-gray-900 mt-1">Rp {{ number_format($totalHpp, 0, ',', '.') }}</div>
                    </div>
                    <div class="text-2xl text-gray-500 md:text-center" aria-hidden="true">=</div>
                    <div>
                        <div class="text-sm text-gray-600">Untung kotor</div>
                        <div @class([
                            'text-2xl md:text-3xl font-bold mt-1',
                            'text-emerald-700' => $totalLaba >= 0,
                            'text-red-600' => $totalLaba < 0,
                        ])>Rp {{ number_format($totalLaba, 0, ',', '.') }}</div>
                        <div class="text-xs text-gray-600 mt-1">
                            <span>Persen untung</span>
                            <span class="font-semibold text-gray-800">{{ $margin }}%</span>
                        </div>
                    </div>
                </div>
            </div>

            <div role="note" class="mb-3 rounded-lg bg-yellow-50 border border-yellow-300 px-4 py-3 text-sm text-yellow-900">
                <strong>Ini bukan untung bersih.</strong> Belum dikurangi sewa, listrik, gaji, dan biaya lain.
            </div>

            <details class="mb-4 bg-white rounded-lg border border-dashed border-gray-300 px-4 py-3 text-sm text-gray-700">
                <summary class="cursor-pointer font-medium text-gray-800">Cara membaca angka ini</summary>
                <ul class="mt-2 space-y-1.5 list-disc pl-5">
                    <li>Penjualan sudah dikurangi retur pelanggan. Retur dihitung menurut <strong>tanggal retur</strong>, jadi bisa berasal dari penjualan periode lain.</li>
                    <li>Modal barang terjual dihitung dari harga pokok rata-rata saat barang terjual. Untuk satu produk atau satu transaksi, anggap sebagai perkiraan yang baik.</li>
                    <li>Persen untung = Untung kotor &divide; Penjualan.</li>
                    @if ($jumlahRetur > 0)
                        <li>
                            Modal sudah dikurangi biaya barang retur yang <strong>layak jual</strong> dan kembali ke stok
                            (Rp {{ number_format($hppRetur, 0, ',', '.') }}); barang retur yang <strong>rusak</strong> tidak mengurangi modal,
                            sehingga menjadi kerugian di untung.
                        </li>
                    @endif
                </ul>
            </details>

            <!-- Tabel — desktop/tablet (≥768px) -->
            <div class="hidden md:block bg-white shadow-sm sm:rounded-lg overflow-hidden overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-4 py-3 text-left font-medium text-gray-600 uppercase tracking-wider">Produk</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-600 uppercase tracking-wider">Terjual</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-600 uppercase tracking-wider">Penjualan</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-600 uppercase tracking-wider">Modal</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-600 uppercase tracking-wider">Untung</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-600 uppercase tracking-wider">Persen untung</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($perProduk as $row)
                            <tr>
                                <td class="px-4 py-3 font-medium text-gray-900">{{ $row->product_name }}</td>
                                <td class="px-4 py-3 text-right text-gray-700">{{ rtrim(rtrim(number_format($row->qty_terjual, 3, ',', '.'), '0'), ',') }}{{ $row->unit !== '' ? ' '.$row->unit : '' }}</td>
                                <td class="px-4 py-3 text-right text-gray-700">Rp {{ number_format($row->omzet, 0, ',', '.') }}</td>
                                <td class="px-4 py-3 text-right text-gray-700">Rp {{ number_format($row->hpp, 0, ',', '.') }}</td>
                                <td @class([
                                    'px-4 py-3 text-right font-medium',
                                    'text-emerald-700' => $row->laba >= 0,
                                    'text-red-600' => $row->laba < 0,
                                ])>Rp {{ number_format($row->laba, 0, ',', '.') }}</td>
                                <td class="px-4 py-3 text-right text-gray-700">{{ $row->margin }}%</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-6 py-10 text-center text-gray-500">
                                    Belum ada penjualan pada rentang tanggal ini.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <!-- Kartu — mobile (<768px), data sama persis dengan tabel di atas -->
            <div class="md:hidden space-y-2.5">
                @forelse ($perProduk as $row)
                    <div class="bg-white border border-gray-200 rounded-lg p-3">
                        <div class="flex items-center justify-between gap-2">
                            <div class="font-medium text-gray-900 truncate">{{ $row->product_name }}</div>
                            <div @class([
                                'flex-none font-semibold whitespace-nowrap',
                                'text-emerald-700' => $row->laba >= 0,
                                'text-red-600' => $row->laba < 0,
                            ])>Rp {{ number_format($row->laba, 0, ',', '.') }}</div>
                        </div>
                        <div class="mt-2.5 pt-2.5 border-t border-dashed border-gray-200 grid grid-cols-2 gap-y-1.5 gap-x-3 text-xs">
                            <div class="flex justify-between text-gray-600">
                                <span>Terjual</span>
                                <span class="text-gray-800 font-medium">{{ rtrim(rtrim(number_format($row->qty_terjual, 3, ',', '.'), '0'), ',') }}{{ $row->unit !== '' ? ' '.$row->unit : '' }}</span>
                            </div>
                            <div class="flex justify-between text-gray-600">
                                <span>Persen untung</span>
                                <span class="text-gray-800 font-medium">{{ $row->margin }}%</span>
                            </div>
                            <div class="flex justify-between text-gray-600">
                                <span>Penjualan</span>
                                <span class="text-gray-800 font-medium">Rp {{ number_format($row->omzet, 0, ',', '.') }}</span>
                            </div>
                            <div class="flex justify-between text-gray-600">
                                <span>Modal</span>
                                <span class="text-gray-800 font-medium">Rp {{ number_format($row->hpp, 0, ',', '.') }}</span>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="bg-white border border-gray-200 rounded-lg p-6 text-center text-gray-500 text-sm">
                        Belum ada penjualan pada rentang tanggal ini.
                    </div>
                @endforelse
            </div>
        </div>
    </div>
</x-app-layout>