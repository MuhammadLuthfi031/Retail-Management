{{--
    Ringkasan nilai PO setelah retur ke supplier (QA-026). HANYA Admin (memuat uang); dirender
    di admin/pembelian/show.blade.php bila PO punya retur. Angka dari PurchaseReturnReport::forPurchaseOrder().

    Variabel: $po, $valueSummary (array).
--}}
@php
    $rp = fn ($n) => 'Rp ' . number_format($n, 0, ',', '.');
    $v = $valueSummary;
@endphp

<div class="bg-white shadow-sm sm:rounded-lg p-4" id="ringkasan-nilai-retur">
    <h3 class="text-sm font-semibold text-gray-700 mb-3">Nilai PO Setelah Retur</h3>

    <dl class="text-sm space-y-1.5">
        <div class="flex justify-between gap-4">
            <dt class="text-gray-500">Nilai barang diterima</dt>
            <dd class="text-gray-900">{{ $rp($v['received']) }}</dd>
        </div>
        <div class="flex justify-between gap-4">
            <dt class="text-gray-500">Retur ke supplier <span class="text-xs text-gray-400">({{ $v['count'] }} retur)</span></dt>
            <dd class="text-red-600">&minus; {{ $rp($v['returned']) }}</dd>
        </div>
        @if ($v['replaced'] > 0)
            <div class="flex justify-between gap-4">
                <dt class="text-gray-500">Barang pengganti diterima</dt>
                <dd class="text-emerald-700">+ {{ $rp($v['replaced']) }}</dd>
            </div>
        @endif
        <div class="flex justify-between gap-4 pt-2 border-t border-gray-100">
            <dt class="font-semibold text-gray-700">Nilai barang neto</dt>
            <dd class="font-semibold text-gray-900">{{ $rp($v['net']) }}</dd>
        </div>
    </dl>

    <div class="mt-4 pt-3 border-t border-gray-100">
        <div class="text-xs font-medium text-gray-500 uppercase tracking-wider mb-2">Penyelesaian retur</div>
        <dl class="text-sm space-y-1">
            @if ($v['credit'] > 0)
                <div class="flex justify-between gap-4"><dt class="text-gray-500">Potong tagihan</dt><dd class="text-gray-900">{{ $rp($v['credit']) }}</dd></div>
            @endif
            @if ($v['refund'] > 0)
                <div class="flex justify-between gap-4"><dt class="text-gray-500">Refund (uang kembali dari supplier)</dt><dd class="text-gray-900">{{ $rp($v['refund']) }}</dd></div>
            @endif
            @if ($v['replacement'] > 0)
                <div class="flex justify-between gap-4">
                    <dt class="text-gray-500">Barang pengganti</dt>
                    <dd class="text-gray-900">{{ $rp($v['replacement']) }}@if ($v['awaiting'] > 0) <span class="text-xs text-sky-700">(menunggu {{ $rp($v['awaiting']) }})</span>@endif</dd>
                </div>
            @endif
            @if ($v['undecided'] > 0)
                <div class="flex justify-between gap-4"><dt class="text-amber-700">Belum diputuskan</dt><dd class="text-amber-700">{{ $rp($v['undecided']) }}</dd></div>
            @endif
        </dl>
    </div>

    <div class="mt-4 pt-3 border-t border-gray-100 flex justify-between gap-4 text-sm">
        <span class="font-semibold text-gray-700">Tagihan setelah potongan retur</span>
        <span class="font-semibold text-gray-900">{{ $rp($v['billable']) }}</span>
    </div>
    <p class="text-xs text-gray-400 mt-1">
        = nilai barang diterima &minus; retur berjenis potong tagihan. Refund dan barang pengganti tidak mengubah tagihan.
        @if ($v['undecided'] > 0) Belum termasuk retur yang belum diputuskan ({{ $rp($v['undecided']) }}). @endif
        Sistem baru mencatat <em>status</em> pembayaran, bukan jumlahnya, sehingga sisa tagihan belum bisa dihitung.
    </p>

    @if ($v['paid_with_credit'])
        <div class="mt-3 rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-800" role="alert">
            PO ini sudah ditandai <strong>lunas</strong>, padahal ada potongan tagihan dari retur sebesar {{ $rp($v['credit']) }}.
            Pastikan selisihnya sudah dikembalikan atau dikompensasi supplier.
        </div>
    @elseif ($v['partial_with_credit'])
        <div class="mt-3 rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-800" role="alert">
            PO ini <strong>dibayar sebagian</strong> dan ada potongan tagihan dari retur sebesar {{ $rp($v['credit']) }}.
            Sesuaikan sisa pembayaran dengan potongan tersebut.
        </div>
    @endif
</div>