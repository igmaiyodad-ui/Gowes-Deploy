/* GOWES — FOOTER. Sumber markup yang sama dengan footer.html.
   Cukup muat footer.css + footer.js; footer disisipkan otomatis ke akhir halaman
   (di dalam .main untuk panel, atau sebelum tab bar untuk mahasiswa).
   Ubah isi footer (nomor CP, jam, shelter) di sini. */
(function () {
  var CP = '0877-2327-8078';          /* <- isi nomor CP Pihak GOWES */
  
  // --- TAMBAHAN: Logika untuk membuat link WhatsApp otomatis ---
  var waNumber = CP.replace(/-/g, ''); // Hapus tanda hubung
  if (waNumber.startsWith('0')) {
      waNumber = '62' + waNumber.substring(1); // Ubah awalan 0 menjadi 62
  }
  var waLink = 'https://wa.me/' + waNumber;
  // -------------------------------------------------------------

  var html =
  '<footer class="site-footer" id="siteFooter">' +
    '<div class="ft-top"><a class="ft-logo" href="#"><img src="__IMG__logo-white.png" alt="GOWES"></a>' +
    '<span class="ft-tag">Pinjam Go-bike, Jelajahi Kampus!</span></div>' +
    '<div class="ft-grid">' +
      '<div><h4>Info Shelter</h4>' +
        '<div class="ft-item"><b>Shelter 1</b><span>Pos Satpam Gedung Direktorat AA</span></div>' +
        '<div class="ft-item"><b>Shelter 2</b><span>Pos Satpam Gedung Teknik Sipil</span></div></div>' +
      '<div><h4>Jam Operasional</h4>' +
        '<div class="ft-hours"><span>Senin – Jumat</span><span>08.00 – 15.30 WIB</span></div>' +
        '<div class="ft-hours"><span>Sabtu – Minggu</span><span>Tutup</span></div>' +
        '<div class="ft-hours"><span>Durasi pinjam</span><span>1 / 2 / 3 jam</span></div></div>' +
      '<div><h4>Contact Person</h4>' +
        
        // --- TAMBAHAN: Mengubah div menjadi a (link) dan menambahkan atribut style ---
        '<a href="' + waLink + '" target="_blank" class="ft-cp" style="text-decoration: none; color: inherit; display: flex; align-items: center; gap: 12px;">' +
        // -----------------------------------------------------------------------------
        
        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>' +
        '<div><small>Pihak GOWES</small><strong>' + CP + '</strong></div></a></div>' + // <-- Penutup diubah menjadi </a>
    '</div>' +
    '<div class="ft-bar"><span>© 2026 GOWES – Go With Easy System</span><span>Politeknik Negeri Malang</span></div>' +
  '</footer>';

  function mount() {
    if (document.getElementById('siteFooter')) return;
    var s = document.currentScript || document.querySelector('script[src$="footer.js"]');
    var base = s ? s.src.replace(/assets\/js\/footer\.js.*$/, '') : '../';
    var el = document.createElement('div');
    el.innerHTML = html.replace('__IMG__', base + 'img/');
    var f = el.firstChild;
    var host = document.querySelector('main.main') || document.querySelector('.main');
    if (host) { host.appendChild(f); return; }
    var tab = document.querySelector('.tabbar');
    if (tab) tab.parentNode.insertBefore(f, tab); else document.body.appendChild(f);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount); else mount();
})();
