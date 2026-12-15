<?php

namespace App\Models;

use App\Models\TransactionDetail;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

class Transaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'invoice_number',
        'idempotency_key',   // QA-002: kunci anti-duplikat checkout, lihat PosController::checkout()
        'user_id',
        'total_amount',
        'discount_amount',
        'grand_total',
        'paid_amount',
        'change_amount',
        'payment_method',
        'status',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function details()
    {
        return $this->hasMany(TransactionDetail::class);
    }

    public function salesReturns()
    {
        return $this->hasMany(SalesReturn::class);
    }

    /**
     * Status retur turunan: 'none' | 'partial' | 'full'. Membutuhkan relasi
     * `details` ter-load dengan withSum('returnItems', 'quantity') — dipakai
     * untuk badge di daftar; keputusan boleh/tidaknya retur TETAP dihitung
     * ulang di dalam lock oleh SalesReturnService.
     */
    public function returnState(): string
    {
        $returnedAny = false;
        $allFull = $this->details->isNotEmpty();

        foreach ($this->details as $d) {
            $returned = (int) round(((float) ($d->return_items_sum_quantity ?? 0)) * 1000);
            $sold = (int) round(((float) $d->quantity) * 1000);
            $returnedAny = $returnedAny || $returned > 0;
            $allFull = $allFull && $returned >= $sold;
        }

        return ! $returnedAny ? 'none' : ($allFull ? 'full' : 'partial');
    }

    /**
     * Retur penjualan hanya boleh pada HARI KALENDER yang sama dengan tanggal
     * transaksi (WIB). Dipakai controller, SalesReturnService, dan tampilan
     * supaya tombol yang disembunyikan dan penolakan server selalu sepakat.
     * Idempotent replay retur yang sudah jadi tidak lewat pemeriksaan ini.
     */
    public function isReturnableOn(CarbonInterface $day): bool
    {
        return $this->created_at->toDateString() === $day->toDateString();
    }

    /**
     * PENTING (race condition): kunci baris invoice TERAKHIR hari ini (kalau
     * sudah ada) dengan `lockForUpdate()` — proses checkout lain yang
     * menghitung invoice_number untuk tanggal yang sama harus menunggu
     * transaksi ini commit dulu, bukan sama-sama baca angka basi yang sama.
     * Pola ini konsisten dengan lock di StockMovement::record().
     *
     * Kalau method ini dipanggil dari luar transaksi DB aktif, lockForUpdate()
     * di sini tidak berefek (tidak ada transaksi utk dikunci) — makanya method
     * ini HARUS selalu dipanggil dari dalam DB::transaction(), lihat
     * createWithUniqueInvoice() di bawah yang jadi satu-satunya pemanggil.
     *
     * CATATAN: lock ini tidak menutup SATU celah — transaksi PERTAMA di hari
     * yang sama (belum ada baris untuk dikunci sama sekali, jadi 2 checkout
     * yang nyaris bersamaan bisa sama-sama hitung sequence=1). Lapis kedua
     * untuk kasus itu ada di createWithUniqueInvoice() lewat retry kalau
     * constraint unique() di DB menolak.
     */
    public static function generateInvoiceNumber(): string
    {
        $prefix = 'INV-' . now()->format('Ymd');
        $lastToday = self::where('invoice_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        $sequence = $lastToday
            ? ((int) substr($lastToday->invoice_number, -4)) + 1
            : 1;

        return $prefix . '-' . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Simpan Transaction baru dengan invoice_number yang DIJAMIN unik, walau
     * ada 2 checkout nyaris bersamaan (mis. 2 device kasir aktif berbarengan
     * saat jam ramai). Dipakai PosController::checkout() sebagai pengganti
     * `self::create([...'invoice_number' => generateInvoiceNumber()...])`
     * langsung.
     *
     * Kenapa perlu lapis retry di sini padahal generateInvoiceNumber() sudah
     * dikunci: lock di atas cuma bekerja kalau SUDAH ADA baris invoice hari
     * itu untuk dikunci. Untuk transaksi PERTAMA di suatu hari, 2 proses bisa
     * sama-sama lolos dengan sequence=1 lalu sama-sama coba INSERT — yang
     * kedua akan gagal karena constraint unique() di kolom invoice_number.
     * Daripada checkout itu gagal total dengan pesan error yang membingungkan
     * kasir, kita tangkap error itu spesifik lalu coba lagi dengan nomor baru.
     *
     * WAJIB dipanggil dari dalam DB::transaction() yang sudah berjalan (lihat
     * catatan di generateInvoiceNumber()) — PosController::checkout() sudah
     * memenuhi ini.
     */
    public static function createWithUniqueInvoice(array $attributes, int $maxAttempts = 3): self
    {
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return self::create([
                    ...$attributes,
                    'invoice_number' => self::generateInvoiceNumber(),
                ]);
            } catch (QueryException $e) {
                $isIntegrityViolation = $e->getCode() === '23000';

                if (! $isIntegrityViolation || $attempt === $maxAttempts) {
                    throw $e;
                }
                // Lanjut ke percobaan berikutnya dengan invoice_number baru.
            }
        }

        // Baris ini secara LOGIKA tidak akan pernah kesampaian — percobaan
        // terakhir ($attempt === $maxAttempts) di atas selalu throw kalau
        // masih gagal. Tetap ditulis eksplisit supaya PHP & static analyzer
        // tidak menganggap method ber-return-type `self` ini diam-diam bisa
        // menghasilkan null — konsisten dengan
        // PurchaseOrder::createWithUniquePoNumber() yang punya pengaman sama.
        throw new \RuntimeException('Gagal membuat invoice_number yang unik setelah beberapa kali percobaan.');
    }
}