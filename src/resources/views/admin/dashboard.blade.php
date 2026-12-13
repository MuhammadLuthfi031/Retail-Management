<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Dashboard') }}
        </h2>
    </x-slot>

    @php
        $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.');
        $backup = $perhatian['backup'];
        $badgeBackup = [
            'berhasil' => 'bg-emerald-100 text-emerald-800',
            'lama' => 'bg-yellow-100 text-yellow-800',
            'gagal' => 'bg-red-100 text-red-800',
            'belum' => 'bg-red-100 text-red-800',
        ][$backup['status']];
        $tautan = 'text-sm text-primary-700 underline whitespace-nowrap focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 rounded';
    @endphp

    <div class="py-8">
        <div class="max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-4">
            <x-alert />
            <x-backup-alert />

            <!-- Tiga angka HARI INI -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div class="bg-white p-5 rounded-lg shadow-sm">
                    <div class="text-sm text-gray-600">Penjualan hari ini</div>
                    <div class="text-3xl font-bold text-gray-900 mt-1">{{ $rp($kpi['omzet']) }}</div>
                    <div class="text-sm text-gray-600 mt-1">sudah dikurangi retur</div>
                </div>

                <div class="bg-white p-5 rounded-lg shadow-sm">
                    <div class="text-sm text-gray-600">Untung kotor hari ini</div>
                    <div @class([
                        'text-3xl font-bold mt-1',
                        'text-emerald-700' => $kpi['untung_kotor'] >= 0,
                        'text-red-600' => $kpi['untung_kotor'] < 0,
                    ])>{{ $rp($kpi['untung_kotor']) }}</div>
                    <div class="text-sm text-gray-600 mt-1">belum dikurangi biaya operasional</div>
                </div>

                <div class="bg-white p-5 rounded-lg shadow-sm">
                    <div class="text-sm text-gray-600">Transaksi hari ini</div>
                    <div class="text-3xl font-bold text-gray-900 mt-1">{{ number_format($kpi['jumlah_transaksi'], 0, ',', '.') }}</div>
                    <a href="{{ route('kasir.riwayat') }}" class="inline-block mt-1 {{ $tautan }}">Lihat daftar &rsaquo;</a>
                </div>
            </div>

            <!-- Perlu perhatian -->
            <div class="bg-white p-5 rounded-lg shadow-sm">
                <h3 class="font-semibold text-gray-900 mb-1">Perlu perhatian</h3>
                <ul class="divide-y divide-gray-100 text-sm">
                    <li class="flex items-center justify-between gap-3 py-3">
                        <span class="text-gray-800">Retur ke supplier menunggu keputusan</span>
                        <span class="flex items-center gap-4">
                            <strong @class(['text-red-700' => $perhatian['retur_supplier'] > 0, 'text-gray-600' => $perhatian['retur_supplier'] === 0])>{{ number_format($perhatian['retur_supplier'], 0, ',', '.') }}</strong>
                            <a href="{{ route('admin.retur-pembelian.index') }}" class="{{ $tautan }}">Buka &rsaquo;</a>
                        </span>
                    </li>
                    <li class="flex items-center justify-between gap-3 py-3">
                        <span class="text-gray-800">Produk habis, perlu dibeli</span>
                        <span class="flex items-center gap-4">
                            <strong @class(['text-red-700' => $perhatian['produk_habis'] > 0, 'text-gray-600' => $perhatian['produk_habis'] === 0])>{{ number_format($perhatian['produk_habis'], 0, ',', '.') }}</strong>
                            <a href="{{ route('admin.laporan.stok', ['status' => 'habis']) }}" class="{{ $tautan }}">Lihat &rsaquo;</a>
                        </span>
                    </li>
                    <li class="flex items-center justify-between gap-3 py-3">
                        <span class="text-gray-800">
                            Backup terakhir:
                            @if ($backup['waktu'])
                                {{ $backup['waktu']->copy()->locale('id')->translatedFormat('j M Y, H:i') }}
                            @else
                                belum ada
                            @endif
                        </span>
                        <span class="flex items-center gap-4">
                            <span class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-semibold {{ $badgeBackup }}">{{ $backup['label'] }}</span>
                            <a href="{{ route('admin.backup.index') }}" class="{{ $tautan }}">Atur &rsaquo;</a>
                        </span>
                    </li>
                </ul>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-5 gap-4">
                <!-- Grafik batang: penjualan bersih 7 hari terakhir -->
                <div class="lg:col-span-3 bg-white p-5 rounded-lg shadow-sm">
                    <h3 class="font-semibold text-gray-900">Penjualan 7 hari terakhir <span class="text-xs font-normal text-gray-600">(bersih, setelah retur)</span></h3>
                    <div class="mt-3">
                        <canvas id="chart-penjualan" height="220" role="img" aria-label="Grafik batang penjualan bersih per hari selama 7 hari terakhir"></canvas>
                    </div>
                </div>

                <!-- 5 terlaris hari ini -->
                <div class="lg:col-span-2 bg-white p-5 rounded-lg shadow-sm">
                    <h3 class="font-semibold text-gray-900">5 terlaris hari ini <span class="text-xs font-normal text-gray-600">(menurut nilai penjualan)</span></h3>
                    @if ($produkTerlaris->isEmpty())
                        <p class="text-sm text-gray-600 py-6">Belum ada penjualan hari ini.</p>
                    @else
                        <ol class="mt-2 divide-y divide-gray-100 text-sm">
                            @foreach ($produkTerlaris as $row)
                                <li class="flex items-center justify-between gap-3 py-2.5">
                                    <span class="text-gray-900">{{ $row->product_name }}</span>
                                    <span class="font-semibold text-gray-800 whitespace-nowrap">{{ rtrim(rtrim(number_format($row->total_qty, 3, ',', '.'), '0'), ',') }}{{ $row->unit !== '' ? ' '.$row->unit : '' }}</span>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </div>
            </div>

            <p class="text-xs text-gray-600">
                Dashboard menampilkan hari ini dan hal yang perlu tindakan. Periode lain dan rincian ada di
                <a href="{{ route('admin.laporan.ringkasan') }}" class="text-primary-700 underline">Laporan</a>.
            </p>
        </div>
    </div>

    <script type="application/json" id="dashboard-chart-data">{!! json_encode([
        'penjualan' => $grafikPenjualan,
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
</x-app-layout>