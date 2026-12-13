@php
    // 'periode' => true: pilihan periode ikut terbawa saat pindah tab (Stok tidak memakai periode).
    $tabs = [
        ['route' => 'admin.laporan.ringkasan', 'label' => 'Ringkasan', 'periode' => true],
        ['route' => 'admin.laporan.penjualan', 'label' => 'Penjualan', 'periode' => true],
        ['route' => 'admin.laporan.laba-rugi', 'label' => 'Untung', 'periode' => true],
        ['route' => 'admin.laporan.stok', 'label' => 'Stok', 'periode' => false],
    ];
    $periodeTerpilih = request()->only(['from', 'to']);
@endphp

<div class="mb-4 border-b border-gray-200 overflow-x-auto">
    <nav class="-mb-px flex gap-6">
        @foreach ($tabs as $tab)
            <a href="{{ route($tab['route'], $tab['periode'] ? $periodeTerpilih : []) }}"
               @if (request()->routeIs($tab['route'])) aria-current="page" @endif
               @class([
                   'whitespace-nowrap border-b-2 px-1 py-3 text-sm font-medium',
                   'border-primary-600 text-primary-700' => request()->routeIs($tab['route']),
                   'border-transparent text-gray-600 hover:text-gray-800 hover:border-gray-300' => ! request()->routeIs($tab['route']),
               ])>
                {{ $tab['label'] }}
            </a>
        @endforeach
    </nav>
</div>