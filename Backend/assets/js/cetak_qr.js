// ==========================================
// LOGIKA MODAL QR CODE & TAMBAH UNIT
// ==========================================

// ---------- Pemuat QR dengan retry + layanan cadangan ----------
// Beberapa QR gagal muncul karena API gratis menolak request yang
// dikirim bersamaan. Di sini setiap gambar yang gagal dicoba lagi,
// lalu dialihkan ke layanan cadangan.
function urlQr(provider, data, cacheBust) {
    const d = encodeURIComponent(data);
    let url;
    if (provider === 0) {
        url = 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=' + d;
    } else {
        url = 'https://quickchart.io/qr?size=200&margin=1&text=' + d;
    }
    return cacheBust ? url + '&_=' + Date.now() : url;
}

function pasangRetryQr(img) {
    const data = img.dataset.qr;
    if (!data) return;

    // urutan percobaan: layanan utama, cadangan, utama lagi, cadangan lagi
    const urutan = [1, 0, 1, 0];
    let percobaan = 0;

    function coba() {
        if (percobaan >= urutan.length) return; // menyerah, alt text tetap tampil
        const provider = urutan[percobaan];
        percobaan++;
        setTimeout(function () {
            img.src = urlQr(provider, data, true);
        }, 400 * percobaan);
    }

    img.addEventListener('error', coba);

    // Jika gambar sudah terlanjur gagal sebelum listener terpasang
    if (img.complete && img.naturalWidth === 0) {
        coba();
    }
}

// ---------- Modal QR ----------
function openQrModal() {
    const modal = document.getElementById('qrModal');
    if (modal) {
        modal.classList.add('active');
        // Scroll ke QR unit yang baru ditambahkan (jika ada)
        const baru = modal.querySelector('.qr-card-new');
        if (baru) {
            baru.scrollIntoView({ block: 'center' });
        }
        // Muat ulang QR yang masih gagal saat modal dibuka
        modal.querySelectorAll('.qr-card img[data-qr]').forEach(function (img) {
            if (img.complete && img.naturalWidth === 0) {
                img.src = urlQr(1, img.dataset.qr, true);
            }
        });
    }
}

function closeQrModal() {
    const modal = document.getElementById('qrModal');
    if (modal) {
        modal.classList.remove('active');
    }
}

function printQrCodes() {
    window.print();
}

// ---------- Modal Tambah Unit ----------
function openTambahModal() {
    const modal = document.getElementById('tambahModal');
    if (modal) {
        modal.classList.add('active');
        const sel = document.getElementById('id_shelter');
        if (sel) sel.focus();
    }
}

function closeTambahModal() {
    const modal = document.getElementById('tambahModal');
    if (modal) {
        modal.classList.remove('active');
    }
}

// ---------- Modal Ubah Unit ----------
function openUbahModal(btn) {
    const modal = document.getElementById('ubahModal');
    if (!modal) return;

    const status = btn.dataset.status;
    document.getElementById('ubah_id_sepeda').value = btn.dataset.id;
    document.getElementById('ubah_kode').value = btn.dataset.kode;
    document.getElementById('ubah_id_shelter').value = btn.dataset.shelter;

    const sel  = document.getElementById('ubah_status');
    const note = document.getElementById('ubah_note');
    sel.value = status;

    // Sepeda yang sedang dipinjam: status dikunci
    const dipinjam = (status === 'Dipinjam');
    sel.disabled = dipinjam;
    note.style.display = dipinjam ? 'block' : 'none';

    modal.classList.add('active');
}

function closeUbahModal() {
    const modal = document.getElementById('ubahModal');
    if (modal) {
        modal.classList.remove('active');
    }
}

// ---------- Pesan sukses / error ----------
function closeFlash() {
    const el = document.getElementById('flashMsg');
    if (el) {
        el.classList.add('hide');
        setTimeout(function () { el.remove(); }, 300);
    }
}

document.addEventListener("DOMContentLoaded", function () {
    // Pasang retry untuk semua gambar QR
    document.querySelectorAll('.qr-card img[data-qr]').forEach(pasangRetryQr);

    // Pesan otomatis hilang setelah 6 detik
    if (document.getElementById('flashMsg')) {
        setTimeout(closeFlash, 6000);
    }

    // Tutup modal jika klik di luar kotak modal
    ['qrModal', 'tambahModal', 'ubahModal'].forEach(function (id) {
        const modal = document.getElementById(id);
        if (modal) {
            modal.addEventListener('click', function (e) {
                if (e.target === this) {
                    modal.classList.remove('active');
                }
            });
        }
    });

    // Tutup modal dengan tombol Esc
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeQrModal();
            closeTambahModal();
            closeUbahModal();
        }
    });

    // Setelah unit baru disimpan, otomatis tampilkan QR-nya
    if (document.body.dataset.openQr === '1') {
        openQrModal();
        // Bersihkan ?added= dari URL agar tidak muncul lagi saat refresh
        if (window.history.replaceState) {
            window.history.replaceState({}, '', window.location.pathname);
        }
    }
});