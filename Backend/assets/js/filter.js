/* GOWES — Filter Riwayat Peminjaman (versi tahan error)
   Alur: pilih dulu di panel → klik "Terapkan" → form GET dikirim (halaman dimuat ulang).
   Nilai yang berlaku disimpan di input hidden pada #filterForm:
   statusInput, unitInput, shelterInput, dariInput, sampaiInput (format Y-m-dTH:i).
   Elemen yang tidak ditemukan dilewati, jadi satu elemen yang hilang tidak mematikan filter. */
(function () {
  'use strict';

  function $(id) { return document.getElementById(id); }
  function on(el, ev, fn) { if (el) el.addEventListener(ev, fn); }

  function init() {
    var form = $('filterForm');
    var wrap = $('fxWrap');
    var btn = $('fxBtn');
    var panel = $('fxPanel');
    var back = $('fxBackdrop');

    if (!wrap || !btn || !panel) {
      console.error('[filter.js] Elemen utama tidak ditemukan:',
        { fxWrap: !!wrap, fxBtn: !!btn, fxPanel: !!panel },
        '— pastikan riwayat.php sudah memakai markup filter terbaru.');
      return;
    }

    var badge = $('fxBadge');
    var inDari = $('fxDari'), inSampai = $('fxSampai');
    var inJamDari = $('fxJamDari'), inJamSampai = $('fxJamSampai');
    var selUnit = $('fxUnit'), selShelter = $('fxShelter');
    var boxPreset = $('fxPreset'), boxJam = $('fxJamPreset'), boxStatus = $('fxStatus'), boxAktif = $('fxAktif');
    var info = $('fxInfo');

    var H = {
      status: $('statusInput'),
      unit: $('unitInput'),
      shelter: $('shelterInput'),
      dari: $('dariInput'),
      sampai: $('sampaiInput')
    };
    function hv(k) { return H[k] ? H[k].value : ''; }
    function hs(k, v) { if (H[k]) H[k].value = v; }

    var NAMA_STATUS = { tepat: 'Tepat Waktu', terlambat: 'Terlambat' };
    var JAM_AWAL = '00:00', JAM_AKHIR = '23:59';
    var draft = {};

    /* ---------- util tanggal & jam ---------- */
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function iso(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
    function tgl(v) { return v ? v.split('T')[0] : ''; }
    function jam(v, def) { return (v && v.indexOf('T') > -1 && v.split('T')[1]) || def; }
    function rentang(p) {
      var t = new Date(), a = new Date();
      if (p === 'hari-ini') return { dari: iso(t), sampai: iso(t) };
      if (p === 'kemarin') { a.setDate(t.getDate() - 1); return { dari: iso(a), sampai: iso(a) }; }
      if (p === '7') { a.setDate(t.getDate() - 6); return { dari: iso(a), sampai: iso(t) }; }
      if (p === '30') { a.setDate(t.getDate() - 29); return { dari: iso(a), sampai: iso(t) }; }
      if (p === 'bulan-ini') return { dari: iso(new Date(t.getFullYear(), t.getMonth(), 1)), sampai: iso(t) };
      return { dari: '', sampai: '' };
    }
    function cantik(s) {
      var p = s.split('-');
      return new Date(+p[0], +p[1] - 1, +p[2]).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
    }
    function titik(j) { return j.replace(':', '.'); }
    // jam hanya ditampilkan bila bukan nilai bawaan (00:00 / 23:59)
    function teksTanggal(n) {
      var a = n.dari ? cantik(n.dari) + (n.dariJam !== JAM_AWAL ? ' ' + titik(n.dariJam) : '') : '';
      var b = n.sampai ? cantik(n.sampai) + (n.sampaiJam !== JAM_AKHIR ? ' ' + titik(n.sampaiJam) : '') : '';
      if (a && b) {
        if (n.dari === n.sampai) {
          return (n.dariJam !== JAM_AWAL || n.sampaiJam !== JAM_AKHIR)
            ? cantik(n.dari) + ', ' + titik(n.dariJam) + '–' + titik(n.sampaiJam)
            : cantik(n.dari);
        }
        return a + ' – ' + b;
      }
      if (a) return 'Mulai ' + a;
      if (b) return 'Sampai ' + b;
      return '';
    }

    /* ---------- state ---------- */
    function terapan() {
      return {
        status: hv('status'), unit: hv('unit'), shelter: hv('shelter'),
        dari: tgl(hv('dari')), sampai: tgl(hv('sampai')),
        dariJam: jam(hv('dari'), JAM_AWAL), sampaiJam: jam(hv('sampai'), JAM_AKHIR)
      };
    }
    function salin() { draft = terapan(); }
    function jumlah(d) {
      return (d.status ? 1 : 0) + (d.unit ? 1 : 0) + (d.shelter ? 1 : 0) + ((d.dari || d.sampai) ? 1 : 0);
    }
    function pesan(teks, err) {
      if (!info) return;
      info.textContent = teks;
      info.classList.toggle('err', !!err);
    }

    /* ---------- tampilan panel ---------- */
    function gambar() {
      if (boxPreset) boxPreset.querySelectorAll('.fx-chip').forEach(function (c) {
        var p = c.dataset.preset, r = rentang(p), aktif;
        if (p === '') aktif = !draft.dari && !draft.sampai;
        else aktif = r.dari === draft.dari && r.sampai === draft.sampai;
        c.classList.toggle('on', aktif);
      });
      if (boxStatus) boxStatus.querySelectorAll('.fx-chip').forEach(function (c) {
        c.classList.toggle('on', c.dataset.status === draft.status);
      });

      if (inDari) { inDari.value = draft.dari; inDari.max = draft.sampai || ''; }
      if (inSampai) { inSampai.value = draft.sampai; inSampai.min = draft.dari || ''; }

      // jam aktif hanya bila tanggalnya sudah dipilih
      if (inJamDari) { inJamDari.disabled = !draft.dari; inJamDari.value = draft.dariJam; }
      if (inJamSampai) { inJamSampai.disabled = !draft.sampai; inJamSampai.value = draft.sampaiJam; }
      if (boxJam) boxJam.querySelectorAll('.fx-chip').forEach(function (c) {
        var p = c.dataset.jam.split('-');
        c.classList.toggle('on', p[0] === draft.dariJam && p[1] === draft.sampaiJam);
      });

      if (selUnit) selUnit.value = draft.unit;
      if (selShelter) selShelter.value = draft.shelter;

      var n = jumlah(draft);
      pesan(n ? n + ' filter dipilih' : 'Belum ada filter', false);
    }

    function buka(b) {
      panel.hidden = !b;
      if (back) back.hidden = !b;
      btn.setAttribute('aria-expanded', b ? 'true' : 'false');
      if (b) { salin(); gambar(); }
    }

    /* ---------- kirim ---------- */
    function kirim(n) {
      n = n || {};
      var dJam = n.dariJam || JAM_AWAL, sJam = n.sampaiJam || JAM_AKHIR;

      // validasi: di hari yang sama, jam awal harus lebih kecil dari jam akhir
      if (n.dari && n.sampai && n.dari === n.sampai && dJam > sJam) {
        pesan('Jam awal harus lebih kecil dari jam akhir', true);
        return;
      }

      hs('status', n.status || '');
      hs('unit', n.unit || '');
      hs('shelter', n.shelter || '');
      hs('dari', n.dari ? n.dari + 'T' + dJam : '');
      hs('sampai', n.sampai ? n.sampai + 'T' + sJam : '');

      if (form) form.submit();
    }

    /* ---------- badge & chip filter aktif ---------- */
    function renderAktif() {
      var now = terapan(), n = jumlah(now);
      btn.classList.toggle('active', n > 0);
      if (badge) { badge.textContent = n; badge.hidden = n === 0; }
      if (!boxAktif) return;

      var items = [];
      if (now.dari || now.sampai) items.push({ t: 'Tanggal: ' + teksTanggal(now), hapus: ['dari', 'sampai', 'dariJam', 'sampaiJam'] });
      if (now.status) items.push({ t: 'Status: ' + (NAMA_STATUS[now.status] || now.status), hapus: ['status'] });
      if (now.unit) items.push({ t: 'Unit: ' + now.unit, hapus: ['unit'] });
      if (now.shelter) items.push({ t: 'Shelter: ' + now.shelter, hapus: ['shelter'] });

      boxAktif.innerHTML = '';
      boxAktif.hidden = items.length === 0;

      items.forEach(function (it) {
        var el = document.createElement('span');
        el.className = 'fx-tag';
        el.appendChild(document.createTextNode(it.t));
        var x = document.createElement('button');
        x.type = 'button';
        x.setAttribute('aria-label', 'Hapus filter ' + it.t);
        x.innerHTML = '&times;';
        x.addEventListener('click', function () {
          var d = terapan();
          it.hapus.forEach(function (k) { d[k] = ''; });
          kirim(d);
        });
        el.appendChild(x);
        boxAktif.appendChild(el);
      });

      if (items.length > 1) {
        var all = document.createElement('button');
        all.type = 'button';
        all.className = 'fx-clear';
        all.textContent = 'Hapus semua';
        all.addEventListener('click', function () { kirim({}); });
        boxAktif.appendChild(all);
      }
    }

    /* ---------- buka / tutup (satu listener di level dokumen, fase capture) ---------- */
    document.addEventListener('click', function (e) {
      var t = e.target;
      if (!t || !t.closest) return;

      if (t.closest('#fxBtn')) {
        e.preventDefault();
        buka(panel.hidden);
        return;
      }
      if (t.closest('#fxClose') || t.closest('#fxBackdrop')) {
        buka(false);
        return;
      }
      if (!panel.hidden && !wrap.contains(t)) buka(false);
    }, true);

    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') buka(false); });

    /* ---------- isi panel ---------- */
    // preset tanggal (jam yang sudah dipilih dipertahankan; "Semua" mengembalikan jam bawaan)
    on(boxPreset, 'click', function (e) {
      var c = e.target.closest('.fx-chip'); if (!c) return;
      var r = rentang(c.dataset.preset);
      draft.dari = r.dari; draft.sampai = r.sampai;
      if (!r.dari) { draft.dariJam = JAM_AWAL; draft.sampaiJam = JAM_AKHIR; }
      gambar();
    });

    // preset jam: Seharian / Pagi / Siang / Sore / Malam
    on(boxJam, 'click', function (e) {
      var c = e.target.closest('.fx-chip'); if (!c) return;
      if (!draft.dari && !draft.sampai) {
        // belum ada tanggal: otomatis pakai hari ini agar jam bisa dipakai
        var t = rentang('hari-ini');
        draft.dari = t.dari; draft.sampai = t.sampai;
      }
      var p = c.dataset.jam.split('-');
      draft.dariJam = p[0]; draft.sampaiJam = p[1];
      gambar();
    });

    on(boxStatus, 'click', function (e) {
      var c = e.target.closest('.fx-chip'); if (!c) return;
      draft.status = c.dataset.status;
      gambar();
    });

    on(inDari, 'change', function () {
      draft.dari = inDari.value;
      if (draft.dari && draft.sampai && draft.dari > draft.sampai) draft.sampai = draft.dari;
      gambar();
    });
    on(inSampai, 'change', function () {
      draft.sampai = inSampai.value;
      if (draft.dari && draft.sampai && draft.sampai < draft.dari) draft.dari = draft.sampai;
      gambar();
    });
    on(inJamDari, 'change', function () { draft.dariJam = inJamDari.value || JAM_AWAL; gambar(); });
    on(inJamSampai, 'change', function () { draft.sampaiJam = inJamSampai.value || JAM_AKHIR; gambar(); });

    on(selUnit, 'change', function () { draft.unit = selUnit.value; gambar(); });
    on(selShelter, 'change', function () { draft.shelter = selShelter.value; gambar(); });

    on($('fxApply'), 'click', function () { kirim(draft); });
    on($('fxReset'), 'click', function () { kirim({}); });

    salin();
    gambar();
    renderAktif();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();