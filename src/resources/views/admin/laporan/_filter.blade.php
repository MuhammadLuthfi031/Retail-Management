{{--
    Filter bersama Laporan Penjualan & Laba/Rugi (desain ulang menu Laporan, Fase 1).
    Menggantikan dua form (desktop + mobile) yang dulu ditulis ulang di tiap tab.

    - Periode cepat berupa TAUTAN biasa (?from=&to=), tanpa JS; nilai filter lain
      (kasir, metode bayar) ikut terbawa.
    - "Pilih tanggal" dan "Filter lanjutan" dilipat memakai collapse-toggle.js yang sudah ada.
    - Default tanpa from/to = "Bulan ini" (sama dengan default controller).

    Variabel dari view pemanggil: $from, $to (Carbon), $kasirList (hanya bila $advanced).
    Parameter include: $pdfRoute (nama route PDF; null = tanpa tombol PDF, mis. tab Ringkasan), $advanced (bool, tampilkan Kasir & Metode bayar).
--}}
@php
    $sekarang = now();
    $bulanLalu = $sekarang->copy()->subMonthNoOverflow();
    $presets = [
        'Hari ini' => [$sekarang->toDateString(), $sekarang->toDateString()],
        '7 hari' => [$sekarang->copy()->subDays(6)->toDateString(), $sekarang->toDateString()],
        'Bulan ini' => [$sekarang->copy()->startOfMonth()->toDateString(), $sekarang->toDateString()],
        'Bulan lalu' => [$bulanLalu->copy()->startOfMonth()->toDateString(), $bulanLalu->copy()->endOfMonth()->toDateString()],
    ];
    $dari = $from->toDateString();
    $sampai = $to->toDateString();

    // Tanpa from/to di URL berarti default controller = awal bulan s.d. hari ini.
    $aktif = (! request()->filled('from') && ! request()->filled('to'))
        ? 'Bulan ini'
        : collect($presets)->search(fn ($r) => $r[0] === $dari && $r[1] === $sampai);
    $kustom = $aktif === false;

    $bawa = collect(request()->except(['from', 'to', 'page']))->filter(fn ($v) => is_scalar($v) && $v !== '');
    $jumlahLanjutan = $advanced ? (int) request()->filled('user_id') + (int) request()->filled('payment_method') : 0;
    $rute = request()->route()->getName();

    $pill = 'inline-flex items-center justify-center min-h-[44px] px-4 rounded-full border text-sm whitespace-nowrap focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2';
    $pillOn = 'bg-primary-700 border-primary-700 text-white font-semibold';
    $pillOff = 'bg-white border-gray-300 text-gray-800 hover:bg-gray-50';
    $input = 'w-full rounded-md border-gray-300 shadow-sm text-sm focus:border-primary-500 focus:ring-primary-500';
@endphp

<div class="mb-4 space-y-3" id="filter-laporan">
    <div class="flex flex-wrap items-center gap-2">
        @foreach ($presets as $label => [$f, $t])
            <a href="{{ route($rute, $bawa->merge(['from' => $f, 'to' => $t])->all()) }}"
               @if ($aktif === $label) aria-current="true" @endif
               class="{{ $pill }} {{ $aktif === $label ? $pillOn : $pillOff }}">{{ $label }}</a>
        @endforeach

        <button type="button" data-collapse-toggle="laporan-tanggal"
                class="{{ $pill }} {{ $kustom ? $pillOn : $pillOff }}">Pilih tanggal</button>

        @if ($advanced)
            <button type="button" data-collapse-toggle="laporan-lanjutan" class="{{ $pill }} {{ $pillOff }}">
                Filter lanjutan{{ $jumlahLanjutan > 0 ? ' ('.$jumlahLanjutan.' aktif)' : '' }}
            </button>
        @endif

        <span class="flex-1"></span>

        @if (! empty($pdfRoute))
            <a href="{{ route($pdfRoute, request()->query()) }}" class="{{ $pill }} {{ $pillOff }}">Export PDF</a>
        @endif
    </div>

    <form method="GET" id="laporan-tanggal" @class(['bg-white border border-gray-200 rounded-lg p-4', 'hidden' => ! $kustom])>
        @foreach ($bawa as $k => $v)
            <input type="hidden" name="{{ $k }}" value="{{ $v }}">
        @endforeach
        <div class="flex flex-wrap items-end gap-3">
            <div class="flex-1 min-w-[140px]">
                <label for="filter-from" class="block text-xs font-medium text-gray-500 mb-1">Dari tanggal</label>
                <input id="filter-from" type="date" name="from" value="{{ $dari }}" class="{{ $input }}">
            </div>
            <div class="flex-1 min-w-[140px]">
                <label for="filter-to" class="block text-xs font-medium text-gray-500 mb-1">Sampai tanggal</label>
                <input id="filter-to" type="date" name="to" value="{{ $sampai }}" class="{{ $input }}">
            </div>
            <button type="submit" class="min-h-[44px] px-5 rounded-md bg-primary-700 hover:bg-primary-800 text-white text-sm font-semibold">Terapkan</button>
        </div>
    </form>

    @if ($advanced)
        <form method="GET" id="laporan-lanjutan" @class(['bg-white border border-gray-200 rounded-lg p-4', 'hidden' => $jumlahLanjutan === 0])>
            <input type="hidden" name="from" value="{{ $dari }}">
            <input type="hidden" name="to" value="{{ $sampai }}">
            <div class="flex flex-wrap items-end gap-3">
                <div class="flex-1 min-w-[160px]">
                    <label for="filter-kasir" class="block text-xs font-medium text-gray-500 mb-1">Kasir</label>
                    <select id="filter-kasir" name="user_id" class="{{ $input }}">
                        <option value="">Semua</option>
                        @foreach ($kasirList as $k)
                            <option value="{{ $k->id }}" @selected(request('user_id') == $k->id)>{{ $k->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex-1 min-w-[160px]">
                    <label for="filter-metode" class="block text-xs font-medium text-gray-500 mb-1">Metode bayar</label>
                    <select id="filter-metode" name="payment_method" class="{{ $input }}">
                        <option value="">Semua</option>
                        @foreach (['cash' => 'Cash', 'debit' => 'Debit', 'qris' => 'QRIS', 'transfer' => 'Transfer'] as $val => $nama)
                            <option value="{{ $val }}" @selected(request('payment_method') === $val)>{{ $nama }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="min-h-[44px] px-5 rounded-md bg-primary-700 hover:bg-primary-800 text-white text-sm font-semibold">Terapkan</button>
            </div>
        </form>
    @endif
</div>