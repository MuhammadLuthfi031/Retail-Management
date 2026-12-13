import { Chart, registerables } from 'chart.js';

Chart.register(...registerables);

document.addEventListener('DOMContentLoaded', function () {
    const dataEl = document.getElementById('dashboard-chart-data');
    if (!dataEl) return; // bukan halaman dashboard, tidak perlu lanjut

    const data = JSON.parse(dataEl.textContent);
    const rupiah = (value) => 'Rp ' + new Intl.NumberFormat('id-ID').format(value);

    const penjualanCanvas = document.getElementById('chart-penjualan');
    if (penjualanCanvas) {
        // Grafik batang penjualan BERSIH per hari. Warna = primary-600 (biru, sama dengan menu Laporan).
        // Nilai bisa negatif (hari dengan retur lebih besar dari penjualan); sengaja tidak dipotong ke 0.
        new Chart(penjualanCanvas, {
            type: 'bar',
            data: {
                labels: data.penjualan.labels,
                datasets: [{
                    label: 'Penjualan bersih',
                    data: data.penjualan.values,
                    backgroundColor: '#2563eb',
                    borderRadius: 4,
                }],
            },
            options: {
                plugins: {
                    legend: { display: false },
                    tooltip: { callbacks: { label: (ctx) => rupiah(ctx.parsed.y) } },
                },
                scales: { y: { ticks: { callback: rupiah }, beginAtZero: true } },
            },
        });
    }
});