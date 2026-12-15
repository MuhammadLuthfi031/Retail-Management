// Toggle fullscreen (Fullscreen API bawaan browser) — KHUSUS halaman POS.
// Tombol [data-fullscreen-toggle] hanya dirender di header kasir/pos.blade.php,
// jadi menu lain tidak punya tombol ini dan tidak ikut masuk fullscreen.
//
// Preferensi "fullscreen sedang aktif" disimpan di localStorage supaya tetap
// berlaku setelah halaman di-refresh (mis. setelah transaksi selesai). Browser
// melarang requestFullscreen() tanpa interaksi user, jadi saat halaman dimuat
// kita coba dulu; kalau ditolak, listener dipasang dan percobaan diulang
// otomatis pada klik/ketukan/tombol keyboard pertama — kasir tidak perlu
// menekan tombol fullscreen lagi.
const STORAGE_KEY = 'tokoapp.pos.fullscreen';

function readFullscreenPreference() {
    try {
        return window.localStorage.getItem(STORAGE_KEY) === '1';
    } catch (e) {
        // localStorage bisa diblokir (mode privat/kebijakan browser) — fitur
        // fullscreen tetap jalan, hanya tidak tersimpan setelah refresh.
        return false;
    }
}

function saveFullscreenPreference(on) {
    try {
        if (on) {
            window.localStorage.setItem(STORAGE_KEY, '1');
        } else {
            window.localStorage.removeItem(STORAGE_KEY);
        }
    } catch (e) {
        // Abaikan: lihat catatan di readFullscreenPreference().
    }
}

document.addEventListener('DOMContentLoaded', function () {
    const buttons = document.querySelectorAll('[data-fullscreen-toggle]');
    if (buttons.length === 0) return;

    const docEl = document.documentElement;

    // Beberapa browser (paling terkenal: Safari di iPhone) tidak dukung
    // Fullscreen API sama sekali untuk elemen sembarang. Deteksi dulu —
    // kalau tidak didukung, sembunyikan tombolnya daripada nampilin tombol
    // yang diam kalau diklik dan bikin bingung.
    const requestFn = docEl.requestFullscreen || docEl.webkitRequestFullscreen
        || docEl.mozRequestFullScreen || docEl.msRequestFullscreen;

    if (!requestFn) {
        saveFullscreenPreference(false);
        buttons.forEach((btn) => btn.classList.add('hidden'));
        return;
    }

    // true = user ingin fullscreen (tersimpan dari sesi sebelumnya, atau baru
    // diklik). Saat true tapi layar belum fullscreen, kita sedang menunggu
    // gesture pertama untuk restore.
    let wantsFullscreen = readFullscreenPreference();
    let wasFullscreen = false;
    let userExited = false;
    let enterInFlight = false;
    let lastGestureAttemptAt = 0;

    const gestureEvents = ['click', 'keydown'];

    function isFullscreen() {
        return !!(
            document.fullscreenElement
            || document.webkitFullscreenElement
            || document.mozFullScreenElement
            || document.msFullscreenElement
        );
    }

    function enterFullscreen() {
        if (isFullscreen() || enterInFlight) return;

        enterInFlight = true;

        let result;
        try {
            result = requestFn.call(docEl);
        } catch (e) {
            enterInFlight = false;
            return;
        }

        // requestFullscreen() modern me-return Promise; versi lama/prefixed
        // tidak. Tangani dua-duanya tanpa error kalau browser MENOLAK
        // (mis. dipanggil saat halaman baru dimuat, bukan dari user gesture).
        if (result && typeof result.then === 'function') {
            result.then(() => {
                enterInFlight = false;
            }).catch(() => {
                enterInFlight = false;
            });
        } else {
            enterInFlight = false;
        }
    }

    function exitFullscreen() {
        const exitFn = document.exitFullscreen || document.webkitExitFullscreen
            || document.mozCancelFullScreen || document.msExitFullscreen;
        if (exitFn) exitFn.call(document);
    }

    // Pakai fase capture supaya restore tetap jalan walau ada handler lain
    // yang memanggil stopPropagation().
    function removeGestureListeners() {
        gestureEvents.forEach((evt) => document.removeEventListener(evt, onFirstGesture, true));
    }

    function addGestureListeners() {
        removeGestureListeners();
        gestureEvents.forEach((evt) => document.addEventListener(evt, onFirstGesture, true));
    }

    // Restore fullscreen yang tertunda: dipanggil pada interaksi pertama
    // setelah halaman dimuat/refresh. requestFullscreen() di sini sah karena
    // berada di dalam event user gesture.
    function onFirstGesture(event) {
        if (!wantsFullscreen || isFullscreen()) {
            removeGestureListeners();
            return;
        }

        // keydown beruntun (mis. scanner barcode auto-repeat) jangan sampai
        // memanggil requestFullscreen puluhan kali per detik.
        if (event && event.type === 'keydown') {
            const now = Date.now();
            if (now - lastGestureAttemptAt < 500) return;
            lastGestureAttemptAt = now;
        }

        enterFullscreen();
    }

    function renderButtonState() {
        const active = isFullscreen();
        buttons.forEach((btn) => {
            btn.setAttribute('aria-pressed', active ? 'true' : 'false');

            const label = btn.querySelector('[data-fullscreen-label]');
            if (label) {
                label.textContent = active
                    ? 'Keluar Fullscreen'
                    : (wantsFullscreen ? 'Lanjutkan Fullscreen' : 'Fullscreen');
            }

            const iconExpand = btn.querySelector('[data-fullscreen-icon-expand]');
            const iconCompress = btn.querySelector('[data-fullscreen-icon-compress]');
            if (iconExpand) iconExpand.classList.toggle('hidden', active);
            if (iconCompress) iconCompress.classList.toggle('hidden', ! active);
        });
    }

    function handleFullscreenChange() {
        const active = isFullscreen();

        if (active) {
            wantsFullscreen = true;
            userExited = false;
            saveFullscreenPreference(true);
            removeGestureListeners();
        } else if (wasFullscreen) {
            // Baru saja keluar fullscreen. Kalau bukan karena tombol/Esc,
            // kemungkinan besar karena pindah halaman atau refresh — jangan
            // hapus preferensi supaya fullscreen bisa dipulihkan lagi di POS.
            // Pengecekan ditunda sebentar agar pagehide/beforeunload sempat
            // berjalan dan menandai bahwa halaman memang sedang ditinggalkan.
            if (userExited) {
                wantsFullscreen = false;
                saveFullscreenPreference(false);
            } else {
                setTimeout(function () {
                    if (!isFullscreen() && !leavingPage) {
                        wantsFullscreen = false;
                        saveFullscreenPreference(false);
                        renderButtonState();
                    }
                }, 300);
            }
        }

        wasFullscreen = active;
        renderButtonState();
    }

    let leavingPage = false;
    window.addEventListener('beforeunload', function () { leavingPage = true; });
    window.addEventListener('pagehide', function () { leavingPage = true; });

    buttons.forEach((btn) => {
        btn.addEventListener('click', function () {
            if (isFullscreen()) {
                userExited = true;
                wantsFullscreen = false;
                saveFullscreenPreference(false);
                exitFullscreen();
            } else {
                wantsFullscreen = true;
                saveFullscreenPreference(true);
                addGestureListeners();
                enterFullscreen();
            }
        });
    });

    // Esc adalah cara standar keluar dari fullscreen. Di beberapa browser
    // event ini tidak sampai ke halaman, jadi handleFullscreenChange() juga
    // punya deteksi cadangan di atas.
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && isFullscreen()) {
            userExited = true;
        }
    });

    ['fullscreenchange', 'webkitfullscreenchange', 'mozfullscreenchange', 'MSFullscreenChange'].forEach((evt) => {
        document.addEventListener(evt, handleFullscreenChange);
    });

    // Halaman dipulihkan dari back-forward cache: DOMContentLoaded tidak jalan
    // lagi, sementara fullscreen tidak ikut dipulihkan browser. Siapkan ulang.
    window.addEventListener('pageshow', function (event) {
        leavingPage = false;

        if (! event.persisted) return;

        wantsFullscreen = readFullscreenPreference();
        wasFullscreen = isFullscreen();
        userExited = false;

        if (wantsFullscreen && ! isFullscreen()) {
            addGestureListeners();
            enterFullscreen();
        }

        renderButtonState();
    });

    // Saat halaman baru dimuat, coba langsung masuk fullscreen. Sebagian besar
    // browser akan menolaknya tanpa gesture; listener di bawah jadi fallback
    // yang aktif pada klik/ketukan/ketikan pertama.
    if (wantsFullscreen && ! isFullscreen()) {
        addGestureListeners();
        enterFullscreen();
    }

    wasFullscreen = isFullscreen();
    renderButtonState();
});
