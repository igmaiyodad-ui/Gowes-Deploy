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

// Format periode seperti desain: "03–06 Okt 2026", "28 Sep–05 Okt 2026"
function formatPeriode($mulai, $selesai, $bulan)
{
  $d1 = date('d', $mulai);
  $d2 = date('d', $selesai);
  $m1 = $bulan[(int) date('n', $mulai)];
  $m2 = $bulan[(int) date('n', $selesai)];
  $y1 = date('Y', $mulai);
  $y2 = date('Y', $selesai);
  $en = '–';
  if ($y1 !== $y2) return $d1 . ' ' . $m1 . ' ' . $y1 . $en . $d2 . ' ' . $m2 . ' ' . $y2;
  if ($m1 !== $m2) return $d1 . ' ' . $m1 . $en . $d2 . ' ' . $m2 . ' ' . $y2;
  return $d1 . $en . $d2 . ' ' . $m2 . ' ' . $y2;
}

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

  <style>
    /* ---------- Header tabel yang bisa diurutkan ---------- */
    .tbl th.sortable { padding: 0; }
    .tbl th.sortable .sort-btn {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      width: 100%;
      padding: 12px 14px;
      border: none;
      background: transparent;
      font: inherit;
      color: inherit;
      text-align: left;
      cursor: pointer;
      white-space: nowrap;
    }
    .tbl th.sortable .sort-btn:hover { color: var(--gw-accent, #3b2fa6); }
    .tbl th.sortable .sort-ico {
      width: 14px;
      height: 14px;
      flex: 0 0 auto;
      opacity: .55;
      transition: transform .2s ease, opacity .2s ease;
    }
    .tbl th.sortable[aria-sort="ascending"] .sort-ico { transform: scaleY(-1); }
    .tbl th.sortable[aria-sort="ascending"] .sort-btn,
    .tbl th.sortable[aria-sort="descending"] .sort-btn { color: var(--gw-accent, #3b2fa6); font-weight: 700; }
    .tbl th.sortable[aria-sort="ascending"] .sort-ico,
    .tbl th.sortable[aria-sort="descending"] .sort-ico { opacity: 1; }

    /* ---------- Toolbar sesuai desain: cari outline, Filter & Ekspor sejajar ---------- */
    .tools { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .tools .tool-search {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      height: 36px;
      padding: 0 12px;
      background: #fff !important;
      border: 1.5px solid var(--gw-accent, #3b2fa6) !important;
      border-radius: 10px;
      color: var(--gw-accent, #3b2fa6);
    }
    .tools .tool-search svg { width: 16px; height: 16px; flex: 0 0 auto; }
    .tools .tool-search input {
      width: 190px;
      border: none !important;
      outline: none;
      background: transparent !important;
      box-shadow: none !important;
      font-size: 13px;
      color: var(--gw-text, #1b1850);
    }
    .tools .filter-btn,
    .tools .btn-export {
      height: 36px;
      border-radius: 10px;
      font-size: 12.5px;
      font-weight: 700;
    }
    .tbl td .chip { font-size: 11.5px; padding: 4px 12px; }

    /* ==========================================
       PERBAIKAN EMPTY STATE (TIDAK ADA DATA) DI MOBILE
       ========================================== */
    @media (max-width: 768px) {
      .row-kosong td {
        position: sticky !important;
        left: 0 !important;
        width: calc(100vw - 64px) !important; /* Memaksa lebar sesuai layar HP */
        max-width: 100% !important;
        display: block !important;
        text-align: center !important;
        padding: 40px 20px !important;
        white-space: normal !important;
        border-bottom: none !important;
        box-sizing: border-box !important;
      }
    }

    /* ---------- Cetak / PDF ---------- */
    @media print {
      @page { size: A4 landscape; margin: 14mm; }
      .sidebar, .topbar-a .pill, .tools, .fx-aktif, .fx-backdrop, .fx-panel,
      .modal-overlay, .sort-ico { display: none !important; }
      .admin-shell { display: block !important; }
      .main { padding: 0 !important; margin: 0 !important; width: 100% !important; }
      body.admin, body.admin .main, body.admin .panel { background: #fff !important; box-shadow: none !important; }
      body.admin .panel { padding: 0 !important; }
      .tbl th.sortable .sort-btn { padding: 8px 10px; }
    }
  </style>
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

              <!-- EXPORT (di sebelah kanan Filter) -->
              <div class="dd" id="ddExport">
                <button type="button" class="btn-export" id="exportBtn" aria-haspopup="true" aria-expanded="false">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round" aria-hidden="true">
                    <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z" />
                    <path d="M14 3v5h5" />
                    <path d="M9 14h6m-2.5-2.5L15 14l-2.5 2.5" />
                  </svg>
                  Ekspor
                  <svg class="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                    stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m6 9 6 6 6-6" />
                  </svg>
                </button>
                <div class="dd-menu" role="menu">
                  <div class="dd-title">Ekspor data</div>
                  <button type="button" role="menuitem" data-export="xls">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                      stroke-linejoin="round" aria-hidden="true">
                      <rect x="3" y="3" width="18" height="18" rx="2" />
                      <path d="M3 9h18M3 15h18M9 3v18" />
                    </svg>
                    Excel (.xls)
                  </button>
                  <button type="button" role="menuitem" data-export="csv">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                      stroke-linejoin="round" aria-hidden="true">
                      <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z" />
                      <path d="M14 3v5h5M9 13h6M9 17h6" />
                    </svg>
                    CSV (.csv)
                  </button>
                  <button type="button" role="menuitem" data-export="pdf">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                      stroke-linejoin="round" aria-hidden="true">
                      <path d="M6 9V3h12v6" />
                      <rect x="3" y="9" width="18" height="9" rx="2" />
                      <path d="M7 14h10v7H7z" />
                    </svg>
                    PDF (cetak)
                  </button>
                </div>
              </div>
            </form>
          </div>
        </div>

        <!-- Chip filter aktif (diisi script di bawah) -->
        <div class="fx-aktif" id="fxAktif" hidden></div>

        <div class="table-wrap">
          <table class="tbl" id="tblSanksi">
            <thead>
              <tr>
                <th class="sortable" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn">Nomor Identitas<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn">Nama<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn">Status Terlambat<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th>Keterangan</th>
                <th class="sortable" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn">Periode Suspen<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($sanksi) > 0): ?>
                <?php foreach ($sanksi as $row): ?>
                  <?php
                  $tgl_mulai = strtotime($row['tgl_mulai']);
                  $tgl_selesai = strtotime($row['tgl_selesai']);

                  $is_aktif = ($tgl_selesai >= strtotime(date('Y-m-d')));
                  $is_permanen = ($row['jenis_tanggungan'] === 'Suspen permanen');

                  // Sedang disuspen: chip merah berisi jenis sanksi.
                  // Sudah selesai: chip hijau "Aktif" (peminjam bisa meminjam lagi).
                  if ($is_aktif) {
                    $ket_class = 'chip-bad';
                    $ket_text = $row['jenis_tanggungan'];
                  } else {
                    $ket_class = 'chip-ok';
                    $ket_text = 'Aktif';
                  }

                  if (!$is_aktif) {
                    $periode_text = 'Selesai';
                  } elseif ($is_permanen) {
                    $periode_text = date('d', $tgl_mulai) . ' ' . $bulan_indo[(int) date('n', $tgl_mulai)] . ' ' . date('Y', $tgl_mulai) . ' – Permanen';
                  } else {
                    $periode_text = formatPeriode($tgl_mulai, $tgl_selesai, $bulan_indo);
                  }
                  ?>
                  <tr>
                    <td data-label="Nomor Identitas"><?= htmlspecialchars($row['no_identitas']) ?></td>
                    <td data-label="Nama"><?= htmlspecialchars($row['nama']) ?></td>
                    <td data-label="Status Terlambat" data-v="<?= (int) $row['total_terlambat'] ?>"><?= (int) $row['total_terlambat'] ?> kali</td>
                    <td data-label="Keterangan"><span class="chip <?= $ket_class ?>"><?= htmlspecialchars($ket_text) ?></span></td>
                    <td data-label="Periode Suspen" data-v="<?= (int) $tgl_mulai ?>"><?= htmlspecialchars($periode_text) ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr class="row-kosong">
                  <td colspan="5" style="text-align:center; color: var(--muted); padding: 30px;">Belum ada data sanksi.</td>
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

  <!-- ========== URUTKAN TABEL + EKSPOR ========== -->
  <script>
    (function () {
      'use strict';

      var tabel = document.getElementById('tblSanksi');
      if (!tabel) return;
      var tbody = tabel.querySelector('tbody');
      var semuaTh = Array.prototype.slice.call(tabel.querySelectorAll('thead th'));
      var ths = semuaTh.filter(function (th) { return th.classList.contains('sortable'); });

      function barisData() {
        return Array.prototype.slice.call(tbody.querySelectorAll('tr:not(.row-kosong)'));
      }
      function teks(el) { return (el ? el.textContent : '').replace(/\s+/g, ' ').trim(); }

      /* ---------- Urutkan: klik = naik (1→10 / A→Z), klik lagi = turun (10→1 / Z→A) ---------- */
      function urutkan(th, arah) {
        var idx = semuaTh.indexOf(th);
        var tipe = th.dataset.type;
        var rows = barisData();
        rows.sort(function (a, b) {
          var ca = a.children[idx], cb = b.children[idx], hasil;
          if (tipe === 'num') {
            var na = parseFloat(ca.dataset.v), nb = parseFloat(cb.dataset.v);
            if (isNaN(na)) na = 0;
            if (isNaN(nb)) nb = 0;
            hasil = na - nb;
            if (hasil === 0) hasil = teks(ca).localeCompare(teks(cb), 'id', { numeric: true, sensitivity: 'base' });
          } else {
            hasil = teks(ca).localeCompare(teks(cb), 'id', { numeric: true, sensitivity: 'base' });
          }
          return arah === 'ascending' ? hasil : -hasil;
        });
        rows.forEach(function (r) { tbody.appendChild(r); });

        ths.forEach(function (t) {
          t.setAttribute('aria-sort', t === th ? arah : 'none');
        });
      }

      ths.forEach(function (th) {
        th.querySelector('.sort-btn').addEventListener('click', function () {
          var arah = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
          urutkan(th, arah);
        });
      });

      /* ---------- Ekspor ---------- */
      var dd = document.getElementById('ddExport');
      var btnExport = document.getElementById('exportBtn');

      function tutupMenu() {
        dd.classList.remove('open');
        btnExport.setAttribute('aria-expanded', 'false');
      }
      btnExport.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var buka = !dd.classList.contains('open');
        dd.classList.toggle('open', buka);
        btnExport.setAttribute('aria-expanded', buka ? 'true' : 'false');
      });
      document.addEventListener('click', function (e) {
        if (!dd.contains(e.target)) tutupMenu();
      });
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape') tutupMenu(); });

      // Data diambil dari tabel yang sedang tampil (ikut filter & urutan terakhir)
      function ambilData() {
        var kepala = semuaTh.map(teks);
        var isi = barisData().map(function (tr) {
          return Array.prototype.slice.call(tr.children).map(teks);
        });
        return { kepala: kepala, isi: isi };
      }

      function namaFile(ext) {
        var d = new Date();
        function p(n) { return (n < 10 ? '0' : '') + n; }
        return 'sanksi_' + d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + '.' + ext;
      }
      function unduh(blob, nama) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = nama;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
      }
      function esc(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
      }

      function exportCsv(data) {
        // Pemisah titik koma + BOM agar langsung rapi di Excel (pengaturan regional Indonesia)
        function sel(v) { return '"' + String(v).replace(/"/g, '""') + '"'; }
        var baris = [data.kepala].concat(data.isi).map(function (r) { return r.map(sel).join(';'); });
        var blob = new Blob(['\ufeff' + baris.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
        unduh(blob, namaFile('csv'));
      }

      function exportXls(data) {
        var h = '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">'
          + '<head><meta charset="utf-8"></head><body><table border="1"><thead><tr>';
        data.kepala.forEach(function (k) { h += '<th style="background:#e6e4f8">' + esc(k) + '</th>'; });
        h += '</tr></thead><tbody>';
        data.isi.forEach(function (r) {
          h += '<tr>';
          r.forEach(function (c) { h += '<td style="mso-number-format:\'\\@\'">' + esc(c) + '</td>'; });
          h += '</tr>';
        });
        h += '</tbody></table></body></html>';
        unduh(new Blob(['\ufeff' + h], { type: 'application/vnd.ms-excel;charset=utf-8;' }), namaFile('xls'));
      }

      dd.addEventListener('click', function (e) {
        var item = e.target.closest('[data-export]');
        if (!item) return;
        var jenis = item.dataset.export;
        tutupMenu();

        var data = ambilData();
        if (data.isi.length === 0) {
          alert('Tidak ada data untuk diekspor.');
          return;
        }
        if (jenis === 'csv') exportCsv(data);
        else if (jenis === 'xls') exportXls(data);
        else if (jenis === 'pdf') window.print(); // di dialog cetak pilih "Simpan sebagai PDF"
      });
    })();
  </script>

  <!-- ========== FILTER PANEL ========== -->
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

        // Pindahkan backdrop ke <body> supaya benar-benar menutup seluruh halaman
        if (back && back.parentNode !== document.body) document.body.appendChild(back);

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
          document.body.classList.toggle('fx-open', b);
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