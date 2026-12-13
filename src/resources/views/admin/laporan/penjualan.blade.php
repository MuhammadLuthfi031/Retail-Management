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

            @include('admin.laporan._filter', ['pdfRoute' => 'admin.laporan.penjualan.pdf', 'advanced' => true])

            @php
                // Penanda retur per baris (turunan qty teretur, lihat Transaction::returnState()).
                $returBadge = [
                    'partial' => ['Diretur sebagian', 'bg-amber-100 text-amber-800'],
                    'full' => ['Diretur penuh', 'bg-gray-200 text-gray-700'],
                ];
            @endphp

            <!-- Ringkasan: satu angka utama (penjualan bersih) beserta rumusnya, bukan 5 kartu sejajar -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-2">
                <div class="md:col-span-2 bg-white p-5 rounded-lg shadow-sm ring-1 ring-primary-100">
                    <div class="text-sm text-gray-600">Penjualan bersih</div>
                    <div class="text-3xl font-bold text-gray-900 mt-1">Rp {{ number_format($total_omzet, 0, ',', '.') }}</div>
                    <div class="text-sm text-gray-600 mt-1">
                        Rp {{ number_format($penjualan_kotor, 0, ',', '.') }} &minus; retur Rp {{ number_format($total_retur, 0, ',', '.') }}
                        ({{ number_format($jumlah_retur, 0, ',', '.') }} retur)
                        @if ($jumlah_retur > 0)
                            &middot; <a href="{{ route('admin.retur-penjualan.index') }}" class="text-primary-700 hover:underline">Lihat retur</a>
                        @endif
                    </div>
                </div>
                <div class="bg-white p-5 rounded-lg shadow-sm">
                    <div class="text-sm text-gray-600">Rata-rata per transaksi</div>
                    <div class="text-2xl font-semibold text-gray-900 mt-1">Rp {{ number_format($rata_rata, 0, ',', '.') }}</div>
                    <div class="text-sm text-gray-600 mt-1">dari {{ number_format($jumlah_transaksi, 0, ',', '.') }} transaksi, sebelum retur</div>
                </div>
            </div>
            <p class="text-xs text-gray-600 mb-4">
                Retur dihitung menurut tanggal retur, jadi bisa berasal dari penjualan periode lain.
                Total per baris di bawah adalah nilai asli sebelum retur.
            </p>

            <!-- Tabel — desktop/tablet (≥768px) -->
            <div class="hidden md:block bg-white shadow-sm sm:rounded-lg overflow-hidden overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-4 py-3 text-left font-medium text-gray-500 uppercase tracking-wider">Invoice</th>
                            <th class="px-4 py-3 text-left font-medium text-gray-500 uppercase tracking-wider">Tanggal</th>
                            <th class="px-4 py-3 text-left font-medium text-gray-500 uppercase tracking-wider">Kasir</th>
                            <th class="px-4 py-3 text-center font-medium text-gray-500 uppercase tracking-wider">Metode Bayar</th>
                            <th class="px-4 py-3 text-right font-medium text-gray-500 uppercase tracking-wider">Total</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($transaksi as $trx)
                            @php $returState = $trx->returnState(); @endphp
                            <tr>
                                <td class="px-4 py-3 font-medium text-gray-900">
                                    {{ $trx->invoice_number }}
                                    @if (isset($returBadge[$returState]))
                                        <span class="ml-1.5 inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $returBadge[$returState][1] }}">{{ $returBadge[$returState][0] }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-gray-500">{{ $trx->created_at->format('d/m/Y H:i') }}</td>
                                <td class="px-4 py-3 text-gray-500">{{ $trx->user->name }}</td>
                                <td class="px-4 py-3 text-center text-gray-500">{{ ucfirst($trx->payment_method) }}</td>
                                <td class="px-4 py-3 text-right font-medium text-gray-900">Rp {{ number_format($trx->grand_total, 0, ',', '.') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-6 py-10 text-center text-gray-400">
                                    Belum ada transaksi pada rentang & filter ini.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <!-- Kartu — mobile (<768px), menggantikan tabel yang tadinya harus digeser horizontal -->
            <div class="md:hidden space-y-2.5">
                @forelse ($transaksi as $trx)
                    @php $returState = $trx->returnState(); @endphp
                    <div class="bg-white border border-gray-200 rounded-xl p-3.5">
                        <div class="flex items-center justify-between gap-3">
                            <span class="text-sm font-semibold text-gray-900">{{ $trx->invoice_number }}</span>
                            <span class="text-sm font-bold text-gray-900 whitespace-nowrap">Rp {{ number_format($trx->grand_total, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center flex-wrap gap-x-2 gap-y-1.5 mt-2 text-xs text-gray-500">
                            <span>{{ $trx->user->name }}</span>
                            <span>&middot;</span>
                            <span>{{ $trx->created_at->format('d/m/Y H:i') }}</span>
                            <span @class([
                                'px-2 py-0.5 rounded-full text-[10px] font-semibold uppercase tracking-wide',
                                'bg-emerald-100 text-emerald-700' => $trx->payment_method === 'cash',
                                'bg-purple-100 text-purple-700' => $trx->payment_method === 'qris',
                                'bg-blue-100 text-blue-700' => $trx->payment_method === 'debit',
                                'bg-amber-100 text-amber-700' => $trx->payment_method === 'transfer',
                            ])>
                                {{ $trx->payment_method }}
                            </span>
                            @if (isset($returBadge[$returState]))
                                <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $returBadge[$returState][1] }}">{{ $returBadge[$returState][0] }}</span>
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="bg-white border border-gray-200 rounded-xl py-10 text-center text-gray-400 text-sm">
                        Belum ada transaksi pada rentang &amp; filter ini.
                    </div>
                @endforelse
            </div>

            <div class="mt-4">
                {{ $transaksi->links() }}
            </div>
        </div>
    </div>
</x-app-layout>