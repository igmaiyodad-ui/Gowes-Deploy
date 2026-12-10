<?php
session_start();
if (!isset($_SESSION['role']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'petugas')) {
  header("Location: ../auth/login.php");
  exit;
}
require_once '../config/koneksi.php';

$is_admin = ($_SESSION['role'] === 'admin');

/* =========================================
   PARAMETER FILTER
   ========================================= */
$search = isset($_GET['cari']) ? trim($_GET['cari']) : '';
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : '';
if (!in_array($filter_status, ['menunggu', 'aktif', 'mendekati', 'terlambat'], true)) {
  $filter_status = '';
}

function parseRentang($v) {
  return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) ? $v : '';
}
$dari = parseRentang(isset($_GET['dari']) ? trim($_GET['dari']) : '');
$sampai = parseRentang(isset($_GET['sampai']) ? trim($_GET['sampai']) : '');
$label_rentang = '';
if ($dari !== '' || $sampai !== '') {
  $label_rentang = ($dari !== '' ? date('d/m/Y H:i', strtotime(str_replace('T', ' ', $dari))) : '...')
    . ' s/d ' . ($sampai !== '' ? date('d/m/Y H:i', strtotime(str_replace('T', ' ', $sampai))) : '...');
}

$label_status = [
  '' => 'Semua status',
  'menunggu' => 'Menunggu pinjam',
  'aktif' => 'Aktif',
  'mendekati' => 'Mendekati batas',
  'terlambat' => 'Terlambat',
];

/* =========================================
   BATALKAN OTOMATIS "Menunggu" > 15 menit
   (dijalankan SEBELUM SELECT supaya tabel langsung menampilkan data terbaru)
   ========================================= */
$pdo->prepare("UPDATE peminjaman SET status_peminjaman = 'Selesai', waktu_kembali = :now
               WHERE status_peminjaman = 'Menunggu' AND waktu_mulai < :batas")
    ->execute(['now' => date('Y-m-d H:i:s'), 'batas' => date('Y-m-d H:i:s', time() - 900)]);

/* =========================================
   QUERY
   ========================================= */
$where_clauses = ["p.waktu_kembali IS NULL"];
$params = [];

if (!empty($search)) {
  $where_clauses[] = "(pm.no_identitas ILIKE :search OR pm.nama ILIKE :search OR s.kode_qr ILIKE :search)";
  $params[':search'] = "%$search%";
}

if ($dari !== '') {
  $where_clauses[] = "p.waktu_mulai >= :dari";
  $params[':dari'] = str_replace('T', ' ', $dari) . ':00';
}
if ($sampai !== '') {
  $dt = new DateTime(str_replace('T', ' ', $sampai));
  $dt->modify('+1 minute');
  $where_clauses[] = "p.waktu_mulai < :sampai";
  $params[':sampai'] = $dt->format('Y-m-d H:i:s');
}

$sql = "SELECT p.*, pm.no_identitas, pm.nama, pm.no_telp, pm.jurusan,
               s.kode_qr, sh.nama_shelter
        FROM peminjaman p
        JOIN peminjam pm ON p.id_peminjam = pm.id_peminjam
        JOIN sepeda s ON p.id_sepeda = s.id_sepeda
        JOIN shelter sh ON s.id_shelter = sh.id_shelter
        WHERE " . implode(" AND ", $where_clauses) . "
        ORDER BY p.waktu_mulai DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$peminjaman = $stmt->fetchAll();

/* =========================================
   HELPER
   ========================================= */
function statusPinjam($row, $now) {
  $status_db = $row['status_peminjaman'] ?? 'Menunggu';
  if ($status_db === 'Menunggu') return 'menunggu';
  $selisih = strtotime($row['batas_kembali']) - $now;
  if ($selisih < 0) return 'terlambat';
  if ($selisih > 0 && $selisih < 1800) return 'mendekati';
  return 'aktif';
}

function tglIndoPanjang($dateString) {
  if (!$dateString) return '-';
  $bulan = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
  $ts = strtotime($dateString);
  return date('d', $ts) . ' ' . $bulan[(int) date('n', $ts)] . ' ' . date('Y', $ts);
}

function formatTanggalWaktuIndo($dateString) {
  if (!$dateString) return '-';
  $date = new DateTime($dateString);
  return $date->format('d/m/Y H.i');
}

function hitungDurasiPinjam($mulai, $batas) {
  if (!$mulai || !$batas) return '-';
  $d = (new DateTime($mulai))->diff(new DateTime($batas));
  $jam = ($d->days * 24) + $d->h;
  if ($jam > 0 && $d->i > 0) return $jam . ' Jam ' . $d->i . ' menit';
  if ($jam > 0) return $jam . ' Jam';
  return $d->i . ' menit';
}

$status_map = [
  'menunggu' => ['chip-info', 'Menunggu Pinjam'],
  'aktif' => ['chip-ok', 'Aktif'],
  'mendekati' => ['chip-warn', 'Mendekati batas'],
  'terlambat' => ['chip-bad', 'Terlambat'],
];

// Filter status dilakukan di PHP supaya selalu sama dengan chip yang tampil
$now = time();
if ($filter_status !== '') {
  $peminjaman = array_values(array_filter($peminjaman, function ($row) use ($filter_status, $now) {
    return statusPinjam($row, $now) === $filter_status;
  }));
}

$ico_sort = '<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg>';
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Peminjaman · GOWES</title>
  <link rel="icon" href="../img/logo.png">
  <link rel="stylesheet" href="../assets/css/fonts.css">
  <link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css">
  <link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css">
  <link rel="stylesheet" href="../assets/css/loader.css">
  <link rel="stylesheet" href="../assets/css/custom.css">

  <style>
    /* ---------- Tabel peminjaman: lebar kolom terkunci & sejajar (desktop) ---------- */
    @media (min-width: 769px) {
      #tblPeminjaman {
        width: 100%;
        min-width: 1050px;      /* layar sempit: tabel di-scroll ke samping, bukan dipadatkan */
        table-layout: auto;     /* lebar kolom mengikuti judul & isinya */
        border-collapse: collapse;
      }
      #tblPeminjaman td.nama { width: 22%; }
      #tblPeminjaman th,
      #tblPeminjaman td {
        padding: 14px 16px !important;
        text-align: left !important;
        vertical-align: middle;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
      }
      #tblPeminjaman .c { text-align: center !important; }
    }

    @media (min-width: 769px) {
      .table-wrap { overflow-x: auto; }
    }

    /* ---------- Header yang bisa diurutkan ---------- */
    #tblPeminjaman th.sortable { padding: 0 !important; }
    #tblPeminjaman th.sortable .sort-btn {
      display: flex;
      align-items: center;
      justify-content: flex-start;
      gap: 6px;
      width: 100%;
      padding: 14px 16px;
      border: none;
      background: transparent;
      font: inherit;
      color: inherit;
      cursor: pointer;
      white-space: nowrap;
      line-height: 1.3;
      box-sizing: border-box;
    }
    #tblPeminjaman th.c .sort-btn { justify-content: center; }
    #tblPeminjaman th.sortable .sort-btn:hover { color: var(--gw-accent, #3b2fa6); }
    #tblPeminjaman th.sortable .sort-btn:focus-visible {
      outline: 2px solid var(--gw-accent, #3b2fa6);
      outline-offset: -2px;
      border-radius: 6px;
    }
    #tblPeminjaman .sort-ico {
      width: 14px; height: 14px; flex: 0 0 auto;
      opacity: .55;
      transition: transform .2s ease, opacity .2s ease;
    }
    #tblPeminjaman th[aria-sort="ascending"] .sort-ico { transform: scaleY(-1); }
    #tblPeminjaman th[aria-sort="ascending"] .sort-btn,
    #tblPeminjaman th[aria-sort="descending"] .sort-btn { color: var(--gw-accent, #3b2fa6); font-weight: 700; }
    #tblPeminjaman th[aria-sort="ascending"] .sort-ico,
    #tblPeminjaman th[aria-sort="descending"] .sort-ico { opacity: 1; }

    #tblPeminjaman td.unit { font-weight: 700; }
    #tblPeminjaman td.waktu,
    #tblPeminjaman td .countdown,
    #tblPeminjaman td .sisa-late { font-variant-numeric: tabular-nums; }

    /* Chip status: teks pas di tengah pill */
    #tblPeminjaman td .chip {
      display: inline-flex !important;
      align-items: center;
      justify-content: center;
      height: 26px !important;
      padding: 0 14px !important;
      line-height: 1 !important;
      font-size: 11.5px;
      vertical-align: middle;
      box-sizing: border-box;
    }

    /* Tombol Detail: ukuran tetap & teks di tengah */
    #tblPeminjaman td .btn-detail {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      height: 30px;
      padding: 0 16px;
      line-height: 1;
      vertical-align: middle;
    }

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
        <a href="peminjaman.php" class="on">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
        <a href="sanksi.php">Sanksi</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
        <a href="manajemen-pengguna.php">Manajemen Pengguna</a>
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a" style="margin-bottom: 24px;">
        <div>
          <h1 class="page-title">Data Peminjaman</h1>
          <p class="page-sub">Verifikasi bukti digital peminjaman</p>
        </div>
        <span class="pill">Admin - RT POLINEMA</span>
      </header>

      <section class="panel">
        <div class="panel-head">
          <h2>Peminjaman</h2>
          <div class="tools">
            <!-- display:contents: isi form ikut tata letak .tools -->
            <form method="GET" action="" id="filterForm" style="display: contents;">
              <input type="hidden" name="status" id="statusInput" value="<?= htmlspecialchars($filter_status) ?>">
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
                <input id="cari" name="cari" type="search" placeholder="Cari NIM / Nama"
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

                <div class="fx-panel" id="fxPanel" role="dialog" aria-label="Filter peminjaman" hidden>
                  <div class="fx-head">
                    <strong>Filter</strong>
                    <button type="button" class="fx-x" id="fxClose" aria-label="Tutup">&times;</button>
                  </div>

                  <div class="fx-body">
                    <!-- Rentang waktu mulai peminjaman -->
                    <section class="fx-sec">
                      <h3>Tanggal peminjaman</h3>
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
                      <h3>Status peminjaman</h3>
                      <div class="fx-chips" id="fxStatus">
                        <button type="button" class="fx-chip" data-status="">Semua</button>
                        <button type="button" class="fx-chip" data-status="menunggu">Menunggu pinjam</button>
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

        <!-- Chip filter aktif (diisi script di bawah) -->
        <div class="fx-aktif" id="fxAktif" hidden></div>

        <div class="table-wrap">
          <table class="tbl" id="tblPeminjaman">
            <thead>
              <tr>
                <th class="sortable" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn"><span class="lbl">Nama</span><?= $ico_sort ?></button>
                </th>
                <th class="sortable c" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn"><span class="lbl">Unit</span><?= $ico_sort ?></button>
                </th>
                <th class="sortable" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn"><span class="lbl">Tanggal Peminjaman</span><?= $ico_sort ?></button>
                </th>
                <th class="sortable c" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn"><span class="lbl">Waktu Peminjaman</span><?= $ico_sort ?></button>
                </th>
                <th class="sortable c" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn"><span class="lbl">Sisa Waktu</span><?= $ico_sort ?></button>
                </th>
                <th class="c">Status</th>
                <th class="c">Info</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($peminjaman) > 0): ?>
                <?php foreach ($peminjaman as $row): ?>
                  <?php
                  $st = statusPinjam($row, $now);
                  [$chip_class, $chip_text] = $status_map[$st];

                  $mulai_ts = strtotime($row['waktu_mulai']);
                  $batas_time = strtotime($row['batas_kembali']);
                  $selisih = $batas_time - $now;
                  $jam_mulai = date('H.i', $mulai_ts);
                  $tgl_pinjam = tglIndoPanjang($row['waktu_mulai']);

                  if ($st === 'menunggu') {
                    $sisa_html = '<span class="sisa-wait">Belum Mulai</span>';
                    $sisa_v = 999999999; // selalu paling bawah saat urut naik
                  } elseif ($st === 'terlambat') {
                    $diff = abs($selisih);
                    $sisa_html = '<span class="sisa-late">Lewat ' . sprintf("%02d:%02d:%02d", floor($diff / 3600), floor(($diff % 3600) / 60), $diff % 60) . '</span>';
                    $sisa_v = $selisih;
                  } else {
                    $sisa_html = '<span class="countdown" data-target="' . date('Y-m-d\TH:i:s', $batas_time) . '">...</span>';
                    $sisa_v = $selisih;
                  }

                  $detail = [
                    'nim' => $row['no_identitas'],
                    'nama' => $row['nama'],
                    'telp' => $row['no_telp'] ?: '-',
                    'jurusan' => $row['jurusan'] ?: '-',
                    'unit' => $row['kode_qr'],
                    'shelter' => $row['nama_shelter'] ?: '-',
                    'mulai' => formatTanggalWaktuIndo($row['waktu_mulai']),
                    'batas' => formatTanggalWaktuIndo($row['batas_kembali']),
                    'durasi' => hitungDurasiPinjam($row['waktu_mulai'], $row['batas_kembali']),
                    'status' => $chip_text,
                  ];
                  ?>
                  <tr>
                    <td class="nama" data-label="Nama" title="<?= htmlspecialchars($row['nama']) ?>"><?= htmlspecialchars($row['nama']) ?></td>
                    <td data-label="Unit" class="unit c"><?= htmlspecialchars($row['kode_qr']) ?></td>
                    <td data-label="Tanggal Peminjaman" class="waktu col-waktu" data-v="<?= (int) $mulai_ts ?>"><?= $tgl_pinjam ?></td>
                    <td data-label="Waktu Peminjaman" class="waktu col-waktu c" data-v="<?= (int) $mulai_ts ?>"><?= $jam_mulai ?></td>
                    <td data-label="Sisa Waktu" class="c" data-v="<?= (int) $sisa_v ?>"><?= $sisa_html ?></td>
                    <td data-label="Status" class="c"><span class="chip <?= $chip_class ?>"><?= $chip_text ?></span></td>
                    <td data-label="" class="col-info c">
                      <button type="button" class="btn-detail" data-detail="<?= htmlspecialchars(json_encode($detail, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" onclick="bukaDetail(this)">Detail</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr class="row-kosong">
                  <td colspan="7" class="empty-state c">Tidak ada peminjaman aktif.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

  <!-- Modal Detail Peminjaman -->
  <div class="dm-overlay" id="detailModal" aria-hidden="true">
    <div class="dm-card" role="dialog" aria-modal="true" aria-labelledby="dmTitle">
      <div class="dm-head">
        <h3 id="dmTitle">Detail Peminjaman</h3>
      </div>
      <div class="dm-list">
        <div class="dm-row"><span>No. Identitas</span><span id="dmNim"></span></div>
        <div class="dm-row"><span>Nama</span><span id="dmNama"></span></div>
        <div class="dm-row"><span>No. Telp</span><span id="dmTelp"></span></div>
        <div class="dm-row"><span>Jurusan</span><span id="dmJurusan"></span></div>
        <div class="dm-row"><span>Unit</span><span id="dmUnit"></span></div>
        <div class="dm-row"><span>Shelter</span><span id="dmShelter"></span></div>
        <div class="dm-row"><span>Waktu Pinjam</span><span id="dmMulai"></span></div>
        <div class="dm-row"><span>Batas Kembali</span><span id="dmBatas"></span></div>
        <div class="dm-row"><span>Durasi</span><span id="dmDurasi"></span></div>
        <div class="dm-row"><span>Status</span><span id="dmStatus"></span></div>
      </div>
      <div class="dm-foot">
        <button type="button" onclick="tutupDetail()">Keluar</button>
      </div>
    </div>
  </div>

  <!-- Modal logout -->
  <div class="modal-overlay" id="logoutModal">
    <div class="modal-content">
      <div class="modal-icon-wrapper">
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
          <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
          <polyline points="16 17 21 12 16 7"></polyline>
          <line x1="21" y1="12" x2="9" y2="12"></line>
        </svg>
      </div>
      <h2 class="modal-title">Konfirmasi Keluar</h2>
      <p class="modal-desc">Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman admin.</p>
      <div class="modal-actions">
        <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
        <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
      </div>
    </div>
  </div>

  <script src="../assets/js/countdown.js"></script>
  <script>
    // ---------- Logout modal ----------
    function openLogoutModal() { document.getElementById('logoutModal').classList.add('active'); }
    function closeLogoutModal() { document.getElementById('logoutModal').classList.remove('active'); }

    // ---------- Modal detail ----------
    const detailModal = document.getElementById('detailModal');
    function bukaDetail(btn) {
      const d = JSON.parse(btn.dataset.detail);
      document.getElementById('dmNim').textContent = d.nim;
      document.getElementById('dmNama').textContent = d.nama;
      document.getElementById('dmTelp').textContent = d.telp;
      document.getElementById('dmJurusan').textContent = d.jurusan;
      document.getElementById('dmUnit').textContent = d.unit;
      document.getElementById('dmShelter').textContent = d.shelter;
      document.getElementById('dmMulai').textContent = d.mulai;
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

    // ---------- Filter panel peminjaman (adaptasi filter.js) ----------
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
          menunggu: 'Menunggu pinjam',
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

    // ---------- Urutkan Tabel (Sorting) ----------
    (function () {
      'use strict';
      var tabel = document.getElementById('tblPeminjaman');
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

    // ---------- Auto-hide notifikasi ----------
    document.addEventListener("DOMContentLoaded", function () {
      const alerts = document.querySelectorAll('.alert-success, .alert-error');
      alerts.forEach(function (alert) {
        setTimeout(function () {
          alert.style.transition = "opacity 0.5s ease, transform 0.5s ease";
          alert.style.opacity = "0";
          alert.style.transform = "translateY(-10px)";
          setTimeout(function () { alert.remove(); }, 500);
        }, 3000);
      });
    });
  </script>
</body>
</html>
