<?php
session_start();
date_default_timezone_set('Asia/Jakarta');

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
  header("Location: ../auth/login.php");
  exit;
}

require_once '../config/koneksi.php';

// ---------- Filter params ----------
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

$filter_status = isset($_GET['status']) ? trim($_GET['status']) : '';
if (!in_array($filter_status, ['aktif', 'selesai'], true)) $filter_status = '';

$filter_jenis = isset($_GET['jenis']) ? trim($_GET['jenis']) : '';

function parseTanggal($v) {
  return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
}
$dari = parseTanggal(isset($_GET['dari']) ? trim($_GET['dari']) : '');
$sampai = parseTanggal(isset($_GET['sampai']) ? trim($_GET['sampai']) : '');

$label_rentang = '';
if ($dari !== '' || $sampai !== '') {
  $label_rentang = ($dari !== '' ? date('d/m/Y', strtotime($dari)) : '...')
    . ' s/d ' . ($sampai !== '' ? date('d/m/Y', strtotime($sampai)) : '...');
}

// ---------- Daftar jenis sanksi untuk filter ----------
try {
  $daftar_jenis = $pdo->query("SELECT DISTINCT jenis_tanggungan FROM sanksi ORDER BY jenis_tanggungan")->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
  $daftar_jenis = [];
}
if (!in_array($filter_jenis, $daftar_jenis, true)) $filter_jenis = '';

// ---------- Build query ----------
$where_clauses = [];
$params = [];

if ($search !== '') {
  $where_clauses[] = "(pm.no_identitas ILIKE :search OR pm.nama ILIKE :search)";
  $params[':search'] = "%$search%";
}
if ($filter_status === 'aktif') {
  $where_clauses[] = "CURRENT_DATE BETWEEN s.tgl_mulai AND s.tgl_selesai";
} elseif ($filter_status === 'selesai') {
  $where_clauses[] = "CURRENT_DATE > s.tgl_selesai";
}
if ($filter_jenis !== '') {
  $where_clauses[] = "s.jenis_tanggungan = :jenis";
  $params[':jenis'] = $filter_jenis;
}
// Rentang tanggal periode suspen (overlap)
if ($dari !== '') {
  $where_clauses[] = "s.tgl_selesai >= :dari";
  $params[':dari'] = $dari;
}
if ($sampai !== '') {
  $where_clauses[] = "s.tgl_mulai <= :sampai";
  $params[':sampai'] = $sampai;
}

$where_sql = count($where_clauses) > 0 ? "WHERE " . implode(" AND ", $where_clauses) : "";

try {
  $sql = "SELECT s.*, pm.nama, pm.no_identitas,
          (SELECT COUNT(*) FROM peminjaman p WHERE p.id_peminjam = pm.id_peminjam AND p.status_keterlambatan = 'Terlambat') as total_terlambat
          FROM sanksi s
          JOIN peminjam pm ON s.id_peminjam = pm.id_peminjam
          $where_sql
          ORDER BY s.tgl_selesai DESC";
  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);
  $sanksi = $stmt->fetchAll();
} catch (PDOException $e) {
  die("Error mengambil data sanksi: " . $e->getMessage());
}

$bulan_indo = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];

$NAMA_STATUS = ['' => 'Semua status', 'aktif' => 'Suspen Aktif', 'selesai' => 'Selesai'];
$judul_panel = 'Rekap Sanksi';
if ($filter_status === 'aktif') $judul_panel = 'Suspen Aktif';
elseif ($filter_status === 'selesai') $judul_panel = 'Suspen Selesai';
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sanksi · GOWES</title>
  <link rel="icon" href="../img/logo.png">

  <link rel="stylesheet" href="../assets/css/fonts.css">
  <link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css">
  <link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css">
  <link rel="stylesheet" href="../assets/css/loader.css">
  <link rel="stylesheet" href="../assets/css/custom.css">
</head>

<body class="admin" data-peran="admin">
  <div class="admin-shell">
    <aside class="sidebar">
      <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Buka atau tutup menu">
      <div class="sidebar-header">
        <div>
          <a class="logo" href="dashboard.php"><img src="../img/logo-white.png" alt="GOWES"></a>
          <div class="role">Admin / RT POLINEMA</div>
        </div>
        <label class="hamburger" for="nav-toggle" aria-label="Buka menu">
          <span></span><span></span><span></span>
        </label>
      </div>
      <nav class="menu" aria-label="Menu Admin / RT POLINEMA">
        <a href="dashboard.php">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
        <a href="sanksi.php" class="on">Sanksi</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
      </nav>

      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a">
        <div>
          <h1>Sanksi</h1>
          <p>Teguran 1: suspen 3 hari · Teguran 2: 1 minggu · Teguran 3: permanen</p>
        </div>
        <span class="pill">Admin - RT POLINEMA</span>
      </header>

      <section class="panel">
        <div class="panel-head">
          <h2><?= htmlspecialchars($judul_panel) ?></h2>
          <div class="tools">
            <!-- display:contents: isi form ikut tata letak .tools -->
            <form method="GET" action="" id="filterForm" style="display: contents;">
              <input type="hidden" name="status" id="statusInput" value="<?= htmlspecialchars($filter_status) ?>">
              <input type="hidden" name="jenis" id="jenisInput" value="<?= htmlspecialchars($filter_jenis) ?>">
              <input type="hidden" name="dari" id="dariInput" value="<?= htmlspecialchars($dari) ?>">
              <input type="hidden" name="sampai" id="sampaiInput" value="<?= htmlspecialchars($sampai) ?>">

              <!-- CARI (Enter untuk mencari) -->
              <label class="tool-search">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="none"
                  stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"
                  aria-hidden="true">
                  <circle cx="9" cy="9" r="5.5" />
                  <path d="m13.2 13.2 3.6 3.6" />
                </svg>
                <input id="cari" name="search" type="search" placeholder="Cari NIM / Nama"
                  aria-label="Cari NIM atau Nama" value="<?= htmlspecialchars($search) ?>">
              </label>
              <button type="submit" hidden tabindex="-1" aria-hidden="true"></button>

              <!-- FILTER -->
              <div class="fx-wrap" id="fxWrap">
                <button type="button" class="btn-sm solid filter-btn" id="fxBtn" aria-expanded="false"
                  aria-controls="fxPanel">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round">
                    <path d="M3 5h18l-7 8v6l-4-2v-4z" />
                  </svg>
                  Filter <span class="fp-badge" id="fxBadge" hidden>0</span>
                </button>

                <div class="fx-backdrop" id="fxBackdrop" hidden></div>

                <div class="fx-panel" id="fxPanel" role="dialog" aria-label="Filter sanksi" hidden>
                  <div class="fx-head">
                    <strong>Filter</strong>
                    <button type="button" class="fx-x" id="fxClose" aria-label="Tutup">&times;</button>
                  </div>

                  <div class="fx-body">
                    <!-- Periode suspen (tanggal saja — tgl_mulai / tgl_selesai bertipe DATE) -->
                    <section class="fx-sec">
                      <h3>Periode suspen</h3>
                      <div class="fx-chips" id="fxPreset">
                        <button type="button" class="fx-chip" data-preset="">Semua</button>
                        <button type="button" class="fx-chip" data-preset="hari-ini">Hari ini</button>
                        <button type="button" class="fx-chip" data-preset="kemarin">Kemarin</button>
                        <button type="button" class="fx-chip" data-preset="7">7 hari</button>
                        <button type="button" class="fx-chip" data-preset="30">30 hari</button>
                        <button type="button" class="fx-chip" data-preset="bulan-ini">Bulan ini</button>
                      </div>
                      <div class="fx-dates">
                        <label>Dari <input type="date" id="fxDari"></label>
                        <span class="fx-dash">–</span>
                        <label>Sampai <input type="date" id="fxSampai"></label>
                      </div>
                    </section>

                    <section class="fx-sec">
                      <h3>Status sanksi</h3>
                      <div class="fx-chips" id="fxStatus">
                        <button type="button" class="fx-chip" data-status="">Semua</button>
                        <button type="button" class="fx-chip" data-status="aktif">Suspen Aktif</button>
                        <button type="button" class="fx-chip" data-status="selesai">Selesai</button>
                      </div>
                    </section>

                    <section class="fx-sec fx-two">
                      <label>Jenis sanksi
                        <select id="fxJenis">
                          <option value="">Semua jenis</option>
                          <?php foreach ($daftar_jenis as $j): ?>
                            <option value="<?= htmlspecialchars($j) ?>"><?= htmlspecialchars($j) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </label>
                    </section>
                  </div>

                  <div class="fx-foot">
                    <span class="fx-info" id="fxInfo">Belum ada filter</span>
                    <button type="button" class="fx-btn ghost" id="fxReset">Atur ulang</button>
                    <button type="button" class="fx-btn" id="fxApply">Terapkan</button>
                  </div>
                </div>
              </div>
            </form>
          </div>
        </div>

        <!-- Chip filter aktif (diisi script di bawah) -->
        <div class="fx-aktif" id="fxAktif" hidden></div>

        <div class="table-wrap">
          <table class="tbl">
            <thead>
              <tr>
                <th>Nomor Identitas</th>
                <th>Nama</th>
                <th>Status Terlambat</th>
                <th>Periode Suspen</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($sanksi) > 0): ?>
                <?php foreach ($sanksi as $row): ?>
                  <?php
                  $tgl_mulai = strtotime($row['tgl_mulai']);
                  $tgl_selesai = strtotime($row['tgl_selesai']);
                  $format_mulai = date('d', $tgl_mulai) . ' ' . $bulan_indo[(int) date('m', $tgl_mulai)];
                  $format_selesai = date('d', $tgl_selesai) . ' ' . $bulan_indo[(int) date('m', $tgl_selesai)];

                  $is_aktif = ($tgl_selesai >= strtotime(date('Y-m-d')));
                  $is_permanen = ($row['jenis_tanggungan'] === 'Suspen permanen');
                  $status_class = $is_aktif ? 'chip-bad' : 'chip-ok';
                  $status_text = $is_aktif ? 'Suspen Aktif' : 'Selesai';
                  ?>
                  <tr>
                    <td data-label="Nomor Identitas"><?= htmlspecialchars($row['no_identitas']) ?></td>
                    <td data-label="Nama"><?= htmlspecialchars($row['nama']) ?></td>
                    <td data-label="Status Terlambat">
                      <span style="font-size: 13px; margin-right: 8px;"><?= $row['total_terlambat'] ?> kali</span>
                      <span class="chip <?= $status_class ?>"><?= htmlspecialchars($row['jenis_tanggungan']) ?></span>
                    </td>
                    <td data-label="Periode Suspen">
                      <?php if ($is_permanen): ?>
                        <?= $format_mulai ?> – Permanen
                      <?php elseif ($is_aktif): ?>
                        <?= $format_mulai ?> – <?= $format_selesai ?> <?= date('Y', $tgl_selesai) ?>
                      <?php else: ?>
                        Selesai (<?= $format_mulai ?> – <?= $format_selesai ?>)
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="4" style="text-align:center; color: var(--muted); padding: 30px;">Belum ada data sanksi.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

  <div class="modal-overlay" id="logoutModal">
    <div class="modal-content">
      <div class="modal-icon">
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
          <polyline points="16 17 21 12 16 7"></polyline>
          <line x1="21" y1="12" x2="9" y2="12"></line>
        </svg>
      </div>
      <h2>Konfirmasi Keluar</h2>
      <p>Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman admin.</p>
      <div class="modal-actions">
        <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
        <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
      </div>
    </div>
  </div>

  <script src="../assets/js/common.js"></script>
  <script src="../assets/js/logout-modal.js"></script>
  <script>
    // ---------- Filter panel sanksi (adaptasi filter.js untuk status/jenis/tanggal) ----------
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
        if (!wrap || !btn || !panel) return;

        var badge = $('fxBadge');
        var inDari = $('fxDari'), inSampai = $('fxSampai');
        var selJenis = $('fxJenis');
        var boxPreset = $('fxPreset'), boxStatus = $('fxStatus'), boxAktif = $('fxAktif');
        var info = $('fxInfo');

        var H = {
          status: $('statusInput'),
          jenis: $('jenisInput'),
          dari: $('dariInput'),
          sampai: $('sampaiInput')
        };
        function hv(k) { return H[k] ? H[k].value : ''; }
        function hs(k, v) { if (H[k]) H[k].value = v; }

        var NAMA_STATUS = { aktif: 'Suspen Aktif', selesai: 'Selesai' };
        var draft = {};

        /* ---------- util tanggal ---------- */
        function pad(n) { return (n < 10 ? '0' : '') + n; }
        function iso(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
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
        function teksTanggal(d) {
          var a = d.dari ? cantik(d.dari) : '';
          var b = d.sampai ? cantik(d.sampai) : '';
          if (a && b) {
            if (d.dari === d.sampai) return cantik(d.dari);
            return a + ' – ' + b;
          }
          if (a) return 'Mulai ' + a;
          if (b) return 'Sampai ' + b;
          return '';
        }

        /* ---------- state ---------- */
        function terapan() {
          return {
            status: hv('status'), jenis: hv('jenis'),
            dari: hv('dari'), sampai: hv('sampai')
          };
        }
        function salin() { draft = terapan(); }
        function jumlah(d) {
          return (d.status ? 1 : 0) + (d.jenis ? 1 : 0) + ((d.dari || d.sampai) ? 1 : 0);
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

          if (selJenis) selJenis.value = draft.jenis;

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
          hs('status', n.status || '');
          hs('jenis', n.jenis || '');
          hs('dari', n.dari || '');
          hs('sampai', n.sampai || '');
          if (form) form.submit();
        }

        /* ---------- chip filter aktif ---------- */
        function renderAktif() {
          var now = terapan(), n = jumlah(now);
          btn.classList.toggle('active', n > 0);
          if (badge) { badge.textContent = n; badge.hidden = n === 0; }
          if (!boxAktif) return;

          var items = [];
          if (now.dari || now.sampai) items.push({ t: 'Periode: ' + teksTanggal(now), hapus: ['dari', 'sampai'] });
          if (now.status) items.push({ t: 'Status: ' + (NAMA_STATUS[now.status] || now.status), hapus: ['status'] });
          if (now.jenis) items.push({ t: 'Jenis: ' + now.jenis, hapus: ['jenis'] });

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

        /* ---------- buka / tutup ---------- */
        document.addEventListener('click', function (e) {
          var t = e.target;
          if (!t || !t.closest) return;
          if (t.closest('#fxBtn')) { e.preventDefault(); buka(panel.hidden); return; }
          if (t.closest('#fxClose') || t.closest('#fxBackdrop')) { buka(false); return; }
          if (!panel.hidden && !wrap.contains(t)) buka(false);
        }, true);
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') buka(false); });

        /* ---------- isi panel ---------- */
        on(boxPreset, 'click', function (e) {
          var c = e.target.closest('.fx-chip'); if (!c) return;
          var r = rentang(c.dataset.preset);
          draft.dari = r.dari; draft.sampai = r.sampai;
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
        on(selJenis, 'change', function () { draft.jenis = selJenis.value; gambar(); });

        on($('fxApply'), 'click', function () { kirim(draft); });
        on($('fxReset'), 'click', function () { kirim({}); });

        salin();
        gambar();
        renderAktif();
      }

      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
      else init();
    })();
  </script>
</body>

</html>