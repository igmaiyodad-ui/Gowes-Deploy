<?php
session_start();
date_default_timezone_set('Asia/Jakarta');

// ==========================================
// 1. PROTEKSI HALAMAN (SUPERADMIN)
// ==========================================
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'superadmin') {
  header("Location: ../auth/login.php");
  exit;
}

// ==========================================
// 2. KONEKSI DATABASE
// ==========================================
require_once '../config/koneksi.php';

// ==========================================
// 3. PARAMETER FILTER & PENCARIAN
// ==========================================
$search = isset($_GET['search']) ? trim($_GET['search']) : (isset($_GET['cari']) ? trim($_GET['cari']) : '');
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : '';
if (!in_array($filter_status, ['aktif', 'mendekati', 'terlambat'], true)) {
  $filter_status = '';
}

function parseRentang($v) {
  return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) ? $v : '';
}
$dari   = parseRentang(isset($_GET['dari'])   ? trim($_GET['dari'])   : '');
$sampai = parseRentang(isset($_GET['sampai']) ? trim($_GET['sampai']) : '');

// ==========================================
// 4. QUERY DATA PENGEMBALIAN (SUDAH ACC PINJAM OLEH PETUGAS)
// ==========================================
$where_clauses = [
  "LOWER(p.status_peminjaman) IN ('aktif', 'dipinjam', 'berjalan', 'menunggu pengembalian', 'proses kembali')"
];
$params = [];

if ($dari !== '') {
  $where_clauses[] = "COALESCE(p.waktu_kembali, p.waktu_mulai) >= :dari";
  $params[':dari'] = str_replace('T', ' ', $dari) . ':00';
}
if ($sampai !== '') {
  $dt = new DateTime(str_replace('T', ' ', $sampai));
  $dt->modify('+1 minute');
  $where_clauses[] = "COALESCE(p.waktu_kembali, p.waktu_mulai) < :sampai";
  $params[':sampai'] = $dt->format('Y-m-d H:i:s');
}

if ($search !== '') {
  $where_clauses[] = "(pm.no_identitas ILIKE :search OR pm.nama ILIKE :search OR s.kode_qr ILIKE :search)";
  $params[':search'] = "%$search%";
}

try {
  $sql = "SELECT p.*, pm.no_identitas, pm.nama, pm.no_telp, pm.jurusan,
                 s.kode_qr, sh.nama_shelter
          FROM peminjaman p
          JOIN peminjam pm ON p.id_peminjam = pm.id_peminjam
          JOIN sepeda s ON p.id_sepeda = s.id_sepeda
          JOIN shelter sh ON s.id_shelter = sh.id_shelter
          WHERE " . implode(" AND ", $where_clauses) . "
          ORDER BY COALESCE(p.waktu_kembali, p.waktu_mulai) DESC";

  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);
  $pengembalian = $stmt->fetchAll();
} catch (PDOException $e) {
  die("Error mengambil data pengembalian: " . $e->getMessage());
}

// ==========================================
// 5. HELPER FORMAT & STATUS
// ==========================================
function tglIndoPanjang($dateString) {
  if (!$dateString) return '-';
  $bulan = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
  $ts = strtotime($dateString);
  return (int) date('j', $ts) . ' ' . $bulan[(int) date('n', $ts)] . ' ' . date('Y', $ts);
}

function formatTanggalWaktuIndo($dateString) {
  if (!$dateString) return '-';
  $date = new DateTime($dateString);
  return $date->format('d/m/Y H.i');
}

function formatDurasiTabel($row) {
  if (empty($row['waktu_mulai'])) return '-';
  $ts_mulai = strtotime($row['waktu_mulai']);
  $ts_akhir = !empty($row['waktu_kembali']) ? strtotime($row['waktu_kembali']) : time();
  $ts_batas = !empty($row['batas_kembali']) ? strtotime($row['batas_kembali']) : null;

  if ($ts_batas && $ts_akhir > $ts_batas) {
    $diff  = $ts_akhir - $ts_batas;
    $jam   = floor($diff / 3600);
    $menit = floor(($diff % 3600) / 60);
    $detik = $diff % 60;
    return sprintf('Lewat %d:%02d:%02d', $jam, $menit, $detik);
  }

  $diff  = max(0, $ts_akhir - $ts_mulai);
  $jam   = floor($diff / 3600);
  $menit = floor(($diff % 3600) / 60);
  $detik = $diff % 60;
  return sprintf('%02d:%02d:%02d', $jam, $menit, $detik);
}

function cekStatusKembali($row) {
  if (empty($row['batas_kembali'])) return 'aktif';
  $ts_akhir = !empty($row['waktu_kembali']) ? strtotime($row['waktu_kembali']) : time();
  $ts_batas = strtotime($row['batas_kembali']);

  if ($ts_akhir > $ts_batas) {
    return 'terlambat';
  }
  if (($ts_batas - $ts_akhir) <= 900) {
    return 'mendekati';
  }
  return 'aktif';
}

$status_map = [
  'aktif'     => ['chip-ok', 'Aktif'],
  'mendekati' => ['chip-warn', 'Mendekati batas'],
  'terlambat' => ['chip-bad', 'Terlambat'],
];

if ($filter_status !== '') {
  $pengembalian = array_values(array_filter($pengembalian, function ($row) use ($filter_status) {
    return cekStatusKembali($row) === $filter_status;
  }));
}
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Pengembalian · GOWES</title>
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
      width: 14px; height: 14px; flex: 0 0 auto;
      opacity: .55;
      transition: transform .2s ease, opacity .2s ease;
    }
    .tbl th.sortable[aria-sort="ascending"] .sort-ico { transform: scaleY(-1); }
    .tbl th.sortable[aria-sort="ascending"] .sort-btn,
    .tbl th.sortable[aria-sort="descending"] .sort-btn { color: var(--gw-accent, #3b2fa6); font-weight: 700; }
    .tbl th.sortable[aria-sort="ascending"] .sort-ico,
    .tbl th.sortable[aria-sort="descending"] .sort-ico { opacity: 1; }

    /* ---------- Empty state mobile ---------- */
    @media (max-width: 768px) {
      .row-kosong td {
        position: sticky !important;
        left: 0 !important;
        width: calc(100vw - 64px) !important;
        max-width: 100% !important;
        display: block !important;
        text-align: center !important;
        padding: 40px 20px !important;
        white-space: normal !important;
        border-bottom: none !important;
        box-sizing: border-box !important;
      }
    }
  </style>
</head>

<body class="admin" data-peran="superadmin">
  <div class="admin-shell">

    <!-- ===== SIDEBAR SUPER ADMIN ===== -->
    <aside class="sidebar">
      <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Buka atau tutup menu">

      <div class="sidebar-header">
        <div>
          <a class="logo" href="dashboard.php"><img src="../img/logo-white.png" alt="GOWES"></a>
          <div class="role">Super Admin</div>
        </div>

        <label class="hamburger" for="nav-toggle" aria-label="Buka menu">
          <span></span>
          <span></span>
          <span></span>
        </label>
      </div>

      <nav class="menu" aria-label="Menu Super Admin">
        <a href="dashboard.php">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php" class="on">Pengembalian</a>
        <a href="sanksi.php">Sanksi</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
        <a href="tambah-petugas-admin.php">Manajemen Pengguna</a>
      </nav>

      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <!-- ===== KONTEN UTAMA ===== -->
    <main class="main">
      <header class="topbar-a">
        <div>
          <h1 class="page-title">Pengembalian</h1>
          <p class="page-sub">Verifikasi bukti digital pengembalian</p>
        </div>
        <span class="pill">Super Admin</span>
      </header>

      <section class="panel">
        <div class="panel-head">
          <h2>Verifikasi Bukti</h2>
          <div class="tools">
            <!-- Filter form (display:contents supaya anak-anaknya ikut flex .tools) -->
            <form method="GET" action="" id="filterForm" style="display: contents;">
              <input type="hidden" name="status" id="statusInput" value="<?= htmlspecialchars($filter_status) ?>">
              <input type="hidden" name="dari"   id="dariInput"   value="<?= htmlspecialchars($dari) ?>">
              <input type="hidden" name="sampai" id="sampaiInput" value="<?= htmlspecialchars($sampai) ?>">

              <!-- CARI (tekan Enter untuk mencari) -->
              <label class="tool-search">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="none"
                  stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"
                  aria-hidden="true">
                  <circle cx="9" cy="9" r="5.5" />
                  <path d="m13.2 13.2 3.6 3.6" />
                </svg>
                <input id="cari" name="search" type="search" placeholder="Cari NIM / Nama"
                  aria-label="Cari NIM, Nama, atau Unit" value="<?= htmlspecialchars($search) ?>">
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

                <div class="fx-panel" id="fxPanel" role="dialog" aria-label="Filter pengembalian" hidden>
                  <div class="fx-head">
                    <strong>Filter</strong>
                    <button type="button" class="fx-x" id="fxClose" aria-label="Tutup">&times;</button>
                  </div>

                  <div class="fx-body">
                    <section class="fx-sec">
                      <h3>Tanggal kembali</h3>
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

                      <h3 class="fx-sub">Jam</h3>
                      <div class="fx-chips" id="fxJamPreset">
                        <button type="button" class="fx-chip" data-jam="00:00-23:59">Seharian</button>
                        <button type="button" class="fx-chip" data-jam="06:00-11:59">Pagi</button>
                        <button type="button" class="fx-chip" data-jam="12:00-14:59">Siang</button>
                        <button type="button" class="fx-chip" data-jam="15:00-17:59">Sore</button>
                        <button type="button" class="fx-chip" data-jam="18:00-23:59">Malam</button>
                      </div>
                      <div class="fx-dates">
                        <label>Dari jam <input type="time" id="fxJamDari" value="00:00" disabled></label>
                        <span class="fx-dash">–</span>
                        <label>Sampai jam <input type="time" id="fxJamSampai" value="23:59" disabled></label>
                      </div>
                    </section>

                    <section class="fx-sec">
                      <h3>Status pengembalian</h3>
                      <div class="fx-chips" id="fxStatus">
                        <button type="button" class="fx-chip" data-status="">Semua</button>
                        <button type="button" class="fx-chip" data-status="aktif">Aktif</button>
                        <button type="button" class="fx-chip" data-status="mendekati">Mendekati batas</button>
                        <button type="button" class="fx-chip" data-status="terlambat">Terlambat</button>
                      </div>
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

        <!-- Chip filter aktif -->
        <div class="fx-aktif" id="fxAktif" hidden></div>

        <div class="table-wrap">
          <table class="tbl" id="tblPengembalian">
            <thead>
              <tr>
                <th class="sortable" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn">Nama<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn">Unit<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn">Tanggal Peminjaman<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn">Waktu Pengembalian<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn">Durasi Pinjam<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th>Status</th>
                <th>Info</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($pengembalian) > 0): ?>
                <?php foreach ($pengembalian as $row): ?>
                  <?php
                    $st = cekStatusKembali($row);
                    [$chip_class, $chip_text] = $status_map[$st];

                    $jam_kembali = !empty($row['waktu_kembali']) ? date('H.i', strtotime($row['waktu_kembali'])) : '-';
                    $tgl_pinjam  = tglIndoPanjang($row['waktu_mulai']);
                    $durasi      = formatDurasiTabel($row);

                    $ts_mulai     = $row['waktu_mulai'] ? strtotime($row['waktu_mulai']) : 0;
                    $ts_kembali   = !empty($row['waktu_kembali']) ? strtotime($row['waktu_kembali']) : 0;
                    $ts_akhir     = $ts_kembali ?: time();
                    $durasi_detik = max(0, $ts_akhir - $ts_mulai);

                    $detail = [
                      'nim'     => $row['no_identitas'],
                      'nama'    => $row['nama'],
                      'telp'    => $row['no_telp'] ?: '-',
                      'jurusan' => $row['jurusan'] ?: '-',
                      'unit'    => $row['kode_qr'],
                      'shelter' => $row['nama_shelter'] ?: '-',
                      'kembali' => !empty($row['waktu_kembali']) ? formatTanggalWaktuIndo($row['waktu_kembali']) : 'Belum dikembalikan',
                      'batas'   => formatTanggalWaktuIndo($row['batas_kembali']),
                      'durasi'  => $durasi,
                      'status'  => $chip_text,
                    ];
                  ?>
                  <tr>
                    <td data-label="Nama"><?= htmlspecialchars($row['nama']) ?></td>
                    <td data-label="Unit"><strong><?= htmlspecialchars($row['kode_qr']) ?></strong></td>
                    <td data-label="Tanggal Peminjaman" class="col-waktu" data-v="<?= (int) $ts_mulai ?>"><?= $tgl_pinjam ?></td>
                    <td data-label="Waktu Pengembalian" class="col-waktu" data-v="<?= (int) $ts_kembali ?>"><?= $jam_kembali ?></td>
                    <td data-label="Durasi Pinjam" data-v="<?= (int) $durasi_detik ?>"><?= $durasi ?></td>
                    <td data-label="Status"><span class="chip <?= $chip_class ?>"><?= $chip_text ?></span></td>
                    <td data-label="" class="col-info">
                      <button type="button" class="btn-detail" data-detail="<?= htmlspecialchars(json_encode($detail, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" onclick="bukaDetail(this)">Detail</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr class="row-kosong">
                  <td colspan="7" style="text-align:center; color: var(--muted); padding: 30px;">Tidak ada pengembalian yang menunggu verifikasi petugas.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

  <!-- MODAL DETAIL PENGEMBALIAN -->
  <div class="dm-overlay" id="detailModal" aria-hidden="true">
    <div class="dm-card" role="dialog" aria-modal="true" aria-labelledby="dmTitle">
      <div class="dm-head">
        <h3 id="dmTitle">Detail Pengembalian</h3>
      </div>
      <div class="dm-list">
        <div class="dm-row"><span>No. Identitas</span><span id="dmNim"></span></div>
        <div class="dm-row"><span>Nama</span><span id="dmNama"></span></div>
        <div class="dm-row"><span>No. Telp</span><span id="dmTelp"></span></div>
        <div class="dm-row"><span>Jurusan</span><span id="dmJurusan"></span></div>
        <div class="dm-row"><span>Unit</span><span id="dmUnit"></span></div>
        <div class="dm-row"><span>Shelter</span><span id="dmShelter"></span></div>
        <div class="dm-row"><span>Waktu Pengembalian</span><span id="dmKembali"></span></div>
        <div class="dm-row"><span>Batas Kembali</span><span id="dmBatas"></span></div>
        <div class="dm-row"><span>Durasi</span><span id="dmDurasi"></span></div>
        <div class="dm-row"><span>Status</span><span id="dmStatus"></span></div>
      </div>
      <div class="dm-foot">
        <button type="button" onclick="tutupDetail()">Tutup</button>
      </div>
    </div>
  </div>

  <!-- MODAL POP-UP LOGOUT -->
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
      <p>Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman superadmin.</p>
      <div class="modal-actions">
        <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
        <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
      </div>
    </div>
  </div>

  <script src="../assets/js/common.js"></script>
  <script src="../assets/js/logout-modal.js"></script>

  <!-- ========== URUTKAN TABEL ========== -->
  <script>
    (function () {
      'use strict';
      var tabel = document.getElementById('tblPengembalian');
      if (!tabel) return;
      var tbody = tabel.querySelector('tbody');
      var semuaTh = Array.prototype.slice.call(tabel.querySelectorAll('thead th'));
      var ths = semuaTh.filter(function (th) { return th.classList.contains('sortable'); });

      function barisData() {
        return Array.prototype.slice.call(tbody.querySelectorAll('tr:not(.row-kosong)'));
      }
      function teks(el) { return (el ? el.textContent : '').replace(/\s+/g, ' ').trim(); }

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
    })();
  </script>

  <!-- ========== MODAL DETAIL ========== -->
  <script>
    const detailModal = document.getElementById('detailModal');
    function bukaDetail(btn) {
      const d = JSON.parse(btn.dataset.detail);
      document.getElementById('dmNim').textContent = d.nim;
      document.getElementById('dmNama').textContent = d.nama;
      document.getElementById('dmTelp').textContent = d.telp;
      document.getElementById('dmJurusan').textContent = d.jurusan;
      document.getElementById('dmUnit').textContent = d.unit;
      document.getElementById('dmShelter').textContent = d.shelter;
      document.getElementById('dmKembali').textContent = d.kembali;
      document.getElementById('dmBatas').textContent = d.batas;
      document.getElementById('dmDurasi').textContent = d.durasi;
      document.getElementById('dmStatus').textContent = d.status;

      detailModal.classList.add('show');
      detailModal.setAttribute('aria-hidden', 'false');
    }
    function tutupDetail() {
      detailModal.classList.remove('show');
      detailModal.setAttribute('aria-hidden', 'true');
    }
    detailModal.addEventListener('click', function (e) {
      if (e.target === detailModal) tutupDetail();
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') tutupDetail();
    });
  </script>

  <!-- ========== FILTER PANEL ========== -->
  <script>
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

        if (back && back.parentNode !== document.body) document.body.appendChild(back);

        var badge = $('fxBadge');
        var inDari = $('fxDari'), inSampai = $('fxSampai');
        var inJamDari = $('fxJamDari'), inJamSampai = $('fxJamSampai');
        var boxPreset = $('fxPreset'), boxJam = $('fxJamPreset'), boxStatus = $('fxStatus'), boxAktif = $('fxAktif');
        var info = $('fxInfo');

        var H = {
          status: $('statusInput'),
          dari: $('dariInput'),
          sampai: $('sampaiInput')
        };
        function hv(k) { return H[k] ? H[k].value : ''; }
        function hs(k, v) { if (H[k]) H[k].value = v; }

        var NAMA_STATUS = {
          aktif: 'Aktif',
          mendekati: 'Mendekati batas',
          terlambat: 'Terlambat'
        };
        var JAM_AWAL = '00:00', JAM_AKHIR = '23:59';
        var draft = {};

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

        function terapan() {
          return {
            status: hv('status'),
            dari: tgl(hv('dari')), sampai: tgl(hv('sampai')),
            dariJam: jam(hv('dari'), JAM_AWAL), sampaiJam: jam(hv('sampai'), JAM_AKHIR)
          };
        }
        function salin() { draft = terapan(); }
        function jumlah(d) {
          return (d.status ? 1 : 0) + ((d.dari || d.sampai) ? 1 : 0);
        }
        function pesan(teks, err) {
          if (!info) return;
          info.textContent = teks;
          info.classList.toggle('err', !!err);
        }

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

          if (inJamDari) { inJamDari.disabled = !draft.dari; inJamDari.value = draft.dariJam; }
          if (inJamSampai) { inJamSampai.disabled = !draft.sampai; inJamSampai.value = draft.sampaiJam; }
          if (boxJam) boxJam.querySelectorAll('.fx-chip').forEach(function (c) {
            var p = c.dataset.jam.split('-');
            c.classList.toggle('on', p[0] === draft.dariJam && p[1] === draft.sampaiJam);
          });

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

        function kirim(n) {
          n = n || {};
          var dJam = n.dariJam || JAM_AWAL, sJam = n.sampaiJam || JAM_AKHIR;
          if (n.dari && n.sampai && n.dari === n.sampai && dJam > sJam) {
            pesan('Jam awal harus lebih kecil dari jam akhir', true);
            return;
          }
          hs('status', n.status || '');
          hs('dari', n.dari ? n.dari + 'T' + dJam : '');
          hs('sampai', n.sampai ? n.sampai + 'T' + sJam : '');
          if (form) form.submit();
        }

        function renderAktif() {
          var now = terapan(), n = jumlah(now);
          btn.classList.toggle('active', n > 0);
          if (badge) { badge.textContent = n; badge.hidden = n === 0; }
          if (!boxAktif) return;

          var items = [];
          if (now.dari || now.sampai) items.push({ t: 'Tanggal: ' + teksTanggal(now), hapus: ['dari', 'sampai', 'dariJam', 'sampaiJam'] });
          if (now.status) items.push({ t: 'Status: ' + (NAMA_STATUS[now.status] || now.status), hapus: ['status'] });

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

        document.addEventListener('click', function (e) {
          var t = e.target;
          if (!t || !t.closest) return;
          if (t.closest('#fxBtn')) { e.preventDefault(); buka(panel.hidden); return; }
          if (t.closest('#fxClose') || t.closest('#fxBackdrop')) { buka(false); return; }
          if (!panel.hidden && !wrap.contains(t)) buka(false);
        }, true);
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') buka(false); });

        on(boxPreset, 'click', function (e) {
          var c = e.target.closest('.fx-chip'); if (!c) return;
          var r = rentang(c.dataset.preset);
          draft.dari = r.dari; draft.sampai = r.sampai;
          if (!r.dari) { draft.dariJam = JAM_AWAL; draft.sampaiJam = JAM_AKHIR; }
          gambar();
        });
        on(boxJam, 'click', function (e) {
          var c = e.target.closest('.fx-chip'); if (!c) return;
          if (!draft.dari && !draft.sampai) {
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