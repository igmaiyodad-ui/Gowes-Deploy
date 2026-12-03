<?php
session_start();

if (!isset($_SESSION['role']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'petugas')) {
  header("Location: ../auth/login.php");
  exit;
}

require_once '../config/koneksi.php';

$is_admin = ($_SESSION['role'] === 'admin');
$id_shelter_petugas = isset($_SESSION['id_shelter']) ? (int) $_SESSION['id_shelter'] : 0;

function notif_redirect(string $pesan): void
{
  echo "<script>alert(" . json_encode($pesan, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) . "); window.location='pengembalian.php';</script>";
  exit;
}

if (!$is_admin && $id_shelter_petugas === 0) {
  echo "<script>alert('Akun petugas Anda belum ditugaskan ke shelter manapun.'); window.location='../auth/login.php?logout=true';</script>";
  exit;
}

// ==========================================
// KONFIRMASI KEMBALI (UNIT JADI TERSEDIA + AUTO-SANKSI)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['konfirmasi_kembali'])) {
  if ($is_admin) {
    notif_redirect('Hanya petugas yang dapat mengonfirmasi pengembalian.');
  }

  $id_peminjaman = (int) $_POST['konfirmasi_kembali'];

  try {
    $cek = $pdo->prepare("SELECT s.id_shelter, s.id_sepeda, p.id_peminjam,
                                 p.status_peminjaman, p.batas_kembali
                          FROM peminjaman p
                          JOIN sepeda s ON p.id_sepeda = s.id_sepeda
                          WHERE p.id_peminjaman = :id");
    $cek->execute(['id' => $id_peminjaman]);
    $data = $cek->fetch();

    if (!$data || (int) $data['id_shelter'] !== $id_shelter_petugas) {
      notif_redirect('Akses Ditolak.');
    }

    if (!in_array($data['status_peminjaman'], ['Dipinjam', 'Menunggu Kembali'], true)) {
      notif_redirect('Peminjaman ini sudah diproses.');
    }

    // Waktu dihitung di PHP (WIB), konsisten dengan konfirmasi pinjam
    $now     = time();
    $is_late = ($now > strtotime($data['batas_kembali']));

    $pdo->beginTransaction();

    // 1. Selesaikan peminjaman
    $upd = $pdo->prepare("UPDATE peminjaman
                          SET status_peminjaman = 'Selesai',
                              waktu_kembali = :now,
                              status_keterlambatan = :ket
                          WHERE id_peminjaman = :id
                            AND status_peminjaman IN ('Dipinjam', 'Menunggu Kembali')");
    $upd->execute([
      'now' => date('Y-m-d H:i:s', $now),
      'ket' => $is_late ? 'Terlambat' : 'Tepat Waktu',
      'id'  => $id_peminjaman,
    ]);

    if ($upd->rowCount() === 0) {
      $pdo->rollBack();
      notif_redirect('Peminjaman ini sudah diproses.');
    }

    // 2. Unit otomatis kembali Tersedia (Perawatan tidak ditimpa)
    $pdo->prepare("UPDATE sepeda SET status_ketersediaan = 'Tersedia'
                   WHERE id_sepeda = :s AND status_ketersediaan = 'Dipinjam'")
      ->execute(['s' => $data['id_sepeda']]);

    // 3. Sanksi hanya jika terlambat
    if ($is_late) {
      $h = $pdo->prepare("SELECT COUNT(*) FROM peminjaman
                          WHERE id_peminjam = :p AND status_keterlambatan = 'Terlambat'");
      $h->execute(['p' => $data['id_peminjam']]);
      $total_terlambat = (int) $h->fetchColumn();

      $hari_suspen = 3;
      if ($total_terlambat === 2) {
        $hari_suspen = 7;
      } elseif ($total_terlambat >= 3) {
        $hari_suspen = 36500;
      }

      $id_admin = (int) $pdo->query("SELECT id_admin FROM admin ORDER BY id_admin LIMIT 1")->fetchColumn();

      $pdo->prepare("INSERT INTO sanksi (id_peminjam, id_admin, jenis_tanggungan, tgl_mulai, tgl_selesai)
                     VALUES (:p, :a, :j, :m, :s)")
        ->execute([
          'p' => $data['id_peminjam'],
          'a' => $id_admin,
          'j' => 'Keterlambatan',
          'm' => date('Y-m-d', $now),
          's' => date('Y-m-d', strtotime("+$hari_suspen days", $now)),
        ]);
    }

    $pdo->commit();

    notif_redirect($is_late
      ? 'Pengembalian dikonfirmasi. Mahasiswa TERLAMBAT dan dikenakan sanksi!'
      : 'Pengembalian berhasil dikonfirmasi (Tepat Waktu).');
  } catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Konfirmasi kembali gagal: ' . $e->getMessage());
    notif_redirect('Gagal memproses pengembalian. Silakan coba lagi.');
  }
}

// ==========================================
// FILTER + AMBIL DATA
// ==========================================
$search      = isset($_GET['cari']) ? trim($_GET['cari']) : '';
$filter_unit = isset($_GET['unit']) ? trim($_GET['unit']) : '';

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

$where_clauses = [
  "p.waktu_kembali IS NULL",
  "p.status_peminjaman IN ('Dipinjam', 'Menunggu Kembali')",
];
$params = [];

if (!$is_admin) {
  $where_clauses[] = "s.id_shelter = :id_shelter";
  $params['id_shelter'] = $id_shelter_petugas;
}
if ($search !== '') {
  $where_clauses[] = "(pm.no_identitas ILIKE :search OR pm.nama ILIKE :search OR s.kode_qr ILIKE :search)";
  $params['search'] = "%$search%";
}
if ($filter_unit !== '') {
  $where_clauses[] = "s.kode_qr = :unit";
  $params['unit'] = $filter_unit;
}
if ($dari !== '') {
  $where_clauses[] = "p.batas_kembali >= :dari";
  $params['dari'] = str_replace('T', ' ', $dari) . ':00';
}
if ($sampai !== '') {
  $dt = new DateTime(str_replace('T', ' ', $sampai));
  $dt->modify('+1 minute');
  $where_clauses[] = "p.batas_kembali < :sampai";
  $params['sampai'] = $dt->format('Y-m-d H:i:s');
}

$where_sql = implode(" AND ", $where_clauses);
$sql = "SELECT p.id_peminjaman, p.waktu_mulai, p.batas_kembali, p.durasi_pinjam, p.status_peminjaman,
               pm.no_identitas, pm.nama, pm.no_telp, pm.jurusan, s.kode_qr, sh.nama_shelter
        FROM peminjaman p
        JOIN peminjam pm ON p.id_peminjam = pm.id_peminjam
        JOIN sepeda s ON p.id_sepeda = s.id_sepeda
        JOIN shelter sh ON s.id_shelter = sh.id_shelter
        WHERE $where_sql
        ORDER BY p.batas_kembali ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$pengembalian = $stmt->fetchAll();

// Daftar unit untuk filter
if ($is_admin) {
  $stmt_u = $pdo->query("SELECT kode_qr FROM sepeda ORDER BY kode_qr");
} else {
  $stmt_u = $pdo->prepare("SELECT kode_qr FROM sepeda WHERE id_shelter = :sh ORDER BY kode_qr");
  $stmt_u->execute(['sh' => $id_shelter_petugas]);
}
$daftar_unit = $stmt_u->fetchAll(PDO::FETCH_COLUMN);

$nama_shelter_petugas = "";
if (!$is_admin) {
  $stmt_sh = $pdo->prepare("SELECT nama_shelter FROM shelter WHERE id_shelter = :id");
  $stmt_sh->execute(['id' => $id_shelter_petugas]);
  $nama_shelter_petugas = $stmt_sh->fetchColumn();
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
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css">
  <link rel="stylesheet" href="../assets/css/custom.css">
  <style>
    .btn-konfirmasi {
      padding: 6px 18px;
      border: none;
      border-radius: 999px;
      background: var(--gw-accent);
      color: #fff;
      font-family: inherit;
      font-size: 12px;
      font-weight: 600;
      cursor: pointer;
      white-space: nowrap;
      transition: background 0.2s, box-shadow 0.2s;
    }
    .btn-konfirmasi:hover {
      background: var(--gw-accent-d);
      box-shadow: 0 4px 10px rgba(59, 47, 166, 0.25);
    }
    .btn-konfirmasi:disabled {
      background: #e2e8f0;
      color: #94a3b8;
      cursor: not-allowed;
      box-shadow: none;
    }
  </style>
</head>

<body class="admin" data-peran="petugas">
  <div class="admin-shell">

    <!-- ===== SIDEBAR PETUGAS / SATPAM ===== -->
    <aside class="sidebar">
      <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Buka atau tutup menu">

      <div class="sidebar-header">
        <div>
          <a class="logo" href="dashboard.php"><img src="../img/logo-white.png" alt="GOWES"></a>
          <div class="role">Petugas / Satpam</div>
        </div>

        <label class="hamburger" for="nav-toggle" aria-label="Buka menu">
          <span></span>
          <span></span>
          <span></span>
        </label>
      </div>

      <nav class="menu" aria-label="Menu Petugas / Satpam">
        <a href="dashboard.php">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php" class="on">Pengembalian</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
      </nav>

      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <!-- ===== KONTEN UTAMA ===== -->
    <main class="main">
      <header class="topbar-a" style="margin-bottom: 24px;">
        <div>
          <h1 class="page-title">Pengembalian</h1>
          <p class="page-sub">Verifikasi bukti digital dan konfirmasi pengembalian</p>
        </div>
        <span class="pill"><?= $is_admin ? 'Admin' : 'Petugas - Satpam' ?></span>
      </header>

      <!-- ===== Toolbar: Verifikasi Bukti ===== -->
      <section class="panel riwayat">
        <div class="panel-head-tools" style="margin-bottom: 0;">
          <h2>Verifikasi Bukti</h2>
          <div class="toolbar-group">
            <form method="GET" action="" class="toolbar-form" id="filterForm">
              <input type="hidden" name="unit" id="unitInput" value="<?= htmlspecialchars($filter_unit) ?>">
              <input type="hidden" name="dari" id="dariInput" value="<?= htmlspecialchars($dari) ?>">
              <input type="hidden" name="sampai" id="sampaiInput" value="<?= htmlspecialchars($sampai) ?>">

              <!-- Filter Unit -->
              <div class="dd" id="ddUnit">
                <button type="button" class="tool-btn <?= $filter_unit !== '' ? 'active' : '' ?>" title="Filter unit: <?= $filter_unit !== '' ? htmlspecialchars($filter_unit) : 'Semua unit' ?>" aria-label="Filter unit" aria-haspopup="true">
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="4" y1="21" x2="4" y2="14"></line><line x1="4" y1="10" x2="4" y2="3"></line><line x1="12" y1="21" x2="12" y2="12"></line><line x1="12" y1="8" x2="12" y2="3"></line><line x1="20" y1="21" x2="20" y2="16"></line><line x1="20" y1="12" x2="20" y2="3"></line><line x1="1" y1="14" x2="7" y2="14"></line><line x1="9" y1="8" x2="15" y2="8"></line><line x1="17" y1="16" x2="23" y2="16"></line>
                  </svg>
                </button>
                <div class="dd-menu" style="left: 0; right: auto;">
                  <div class="dd-title">Unit Go-bike</div>
                  <button type="button" data-unit="" class="<?= $filter_unit === '' ? 'sel' : '' ?>">Semua unit</button>
                  <?php foreach ($daftar_unit as $u): ?>
                    <button type="button" data-unit="<?= htmlspecialchars($u) ?>" class="<?= $filter_unit === $u ? 'sel' : '' ?>">Unit <?= htmlspecialchars($u) ?></button>
                  <?php endforeach; ?>
                </div>
              </div>

              <!-- Filter Rentang Tanggal & Jam -->
              <div class="calendar-btn-wrap <?= ($dari !== '' || $sampai !== '') ? 'has-date' : '' ?>" id="calendarBtn" title="<?= ($dari !== '' || $sampai !== '') ? 'Rentang: ' . htmlspecialchars($label_rentang) : 'Filter rentang tanggal & jam' ?>">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>
                </svg>
                <input type="text" id="waktuPicker" readonly aria-label="Filter rentang tanggal & jam">
              </div>

              <!-- Pencarian NIM / Nama -->
              <div class="search-box">
                <input type="search" name="cari" placeholder="Cari NIM / Nama" value="<?= htmlspecialchars($search) ?>">
                <button type="submit">Cari</button>
              </div>
            </form>
          </div>
        </div>
      </section>

      <!-- ===== Tabel Pengembalian ===== -->
      <section class="panel riwayat tbl-plain">
        <div class="panel-head-tools">
          <h2>Pengembalian</h2>
        </div>
        <div class="table-wrap">
          <table class="tbl">
            <thead>
              <tr>
                <th>Nama</th>
                <th>Unit</th>
                <th>Waktu Pengembalian</th>
                <th>Sisa waktu</th>
                <th>Status</th>
                <th style="text-align: center;">Aksi</th>
                <th style="text-align: center;">Info</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($pengembalian) > 0): ?>
                <?php foreach ($pengembalian as $row): ?>
                  <?php
                  $batas_time = strtotime($row['batas_kembali']);
                  $selisih    = $batas_time - time();
                  $jam_batas  = date('H.i', $batas_time);
                  $menunggu_kembali = ($row['status_peminjaman'] === 'Menunggu Kembali');

                  if ($selisih < 0) {
                    $diff = abs($selisih);
                    $sisa_waktu_text = '<span class="sisa-late">Lewat ' . sprintf("%d:%02d:%02d", floor($diff / 3600), floor(($diff % 3600) / 60), $diff % 60) . '</span>';
                    $chip_class = 'chip-bad';
                    $chip_text  = 'Terlambat';
                  } else {
                    $sisa_waktu_text = '<span class="countdown" data-target="' . date('Y-m-d\TH:i:s', $batas_time) . '">...</span>';
                    if ($selisih < 1800) {
                      $chip_class = 'chip-warn';
                      $chip_text  = 'Mendekati batas';
                    } else {
                      $chip_class = 'chip-ok';
                      $chip_text  = 'Aktif';
                    }
                  }

                  if ($menunggu_kembali && $selisih >= 0) {
                    $chip_class = 'chip-info';
                    $chip_text  = 'Menunggu Kembali';
                  }

                  $detail = [
                    'nim'     => $row['no_identitas'],
                    'nama'    => $row['nama'],
                    'telp'    => $row['no_telp'] ?: '-',
                    'jurusan' => $row['jurusan'] ?: '-',
                    'unit'    => $row['kode_qr'],
                    'shelter' => $row['nama_shelter'] ?: '-',
                    'mulai'   => date('d/m/Y H.i', strtotime($row['waktu_mulai'])),
                    'batas'   => date('d/m/Y H.i', $batas_time),
                    'durasi'  => (int) $row['durasi_pinjam'] . ' jam',
                    'status'  => $chip_text,
                  ];
                  ?>
                  <tr>
                    <td><?= htmlspecialchars($row['nama']) ?></td>
                    <td><strong><?= htmlspecialchars($row['kode_qr']) ?></strong></td>
                    <td class="col-waktu"><?= $jam_batas ?></td>
                    <td><?= $sisa_waktu_text ?></td>
                    <td><span class="chip <?= $chip_class ?>"><?= $chip_text ?></span></td>
                    <td style="text-align: center;">
                      <?php if (!$is_admin): ?>
                        <form method="POST" action="" style="margin: 0;" onsubmit="return confirm('ACC pengembalian sepeda ini?')">
                          <input type="hidden" name="konfirmasi_kembali" value="<?= (int) $row['id_peminjaman'] ?>">
                          <button type="submit" class="btn-konfirmasi">Konfirmasi Kembali</button>
                        </form>
                      <?php else: ?>
                        <button type="button" class="btn-konfirmasi" disabled>Konfirmasi Kembali</button>
                      <?php endif; ?>
                    </td>
                    <td class="col-info">
                      <button type="button" class="btn-detail" data-detail="<?= htmlspecialchars(json_encode($detail, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" onclick="bukaDetail(this)">Detail</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="7" class="empty-state">Tidak ada sepeda yang sedang dipinjam / menunggu pengembalian.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

    </main>
  </div>

  <!-- MODAL DETAIL PEMINJAMAN -->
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
        <div class="dm-row"><span>Waktu Mulai</span><span id="dmMulai"></span></div>
        <div class="dm-row"><span>Batas Kembali</span><span id="dmBatas"></span></div>
        <div class="dm-row"><span>Durasi</span><span id="dmDurasi"></span></div>
        <div class="dm-row"><span>Status</span><span id="dmStatus"></span></div>
      </div>
      <div class="dm-foot">
        <button type="button" onclick="tutupDetail()">Keluar</button>
      </div>
    </div>
  </div>

  <!-- MODAL LOGOUT -->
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
      <p>Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman petugas.</p>
      <div class="modal-actions">
        <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
        <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
      </div>
    </div>
  </div>

  <script src="../assets/js/common.js"></script>
  <script src="../assets/js/countdown.js"></script>
  <script src="../assets/js/logout-modal.js"></script>
  <script src="../assets/js/loader.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/l10n/id.js"></script>
  <script>
    // ---------- Rentang tanggal & jam (Flatpickr range) ----------
    const inputRange = document.getElementById('waktuPicker');
    const dariInput = document.getElementById('dariInput');
    const sampaiInput = document.getElementById('sampaiInput');
    const formFilter = document.getElementById('filterForm');

    function pecah(v) {
      if (!v || v.indexOf('T') < 0) return null;
      const p = v.split('T');
      return { tgl: p[0], jam: p[1] };
    }

    const awalDari = pecah(dariInput.value);
    const awalSampai = pecah(sampaiInput.value);
    const tglAwal = [];
    if (awalDari) tglAwal.push(awalDari.tgl);
    if (awalSampai) tglAwal.push(awalSampai.tgl);

    let fpInst, elJamDari, elJamSampai, elRingkasan;

    function ringkasan(pesanError) {
      if (pesanError) {
        elRingkasan.textContent = pesanError;
        elRingkasan.classList.add('err');
        return;
      }
      elRingkasan.classList.remove('err');
      const d = fpInst.selectedDates;
      if (!d.length) {
        elRingkasan.textContent = 'Pilih tanggal mulai dan tanggal selesai';
        return;
      }
      const a = fpInst.formatDate(d[0], 'd M Y');
      const b = fpInst.formatDate(d[d.length - 1], 'd M Y');
      elRingkasan.textContent = a + ' ' + elJamDari.value + '  →  ' + b + ' ' + elJamSampai.value;
    }

    function pilihPreset(p) {
      const s = new Date();
      const e = new Date();
      if (p === 'yesterday') { s.setDate(s.getDate() - 1); e.setDate(e.getDate() - 1); }
      else if (p === '7') { s.setDate(s.getDate() - 6); }
      else if (p === 'month') { s.setDate(1); }
      fpInst.setDate([s, e], true);
      fpInst.jumpToDate(s);
      elJamDari.value = '00:00';
      elJamSampai.value = '23:59';
      ringkasan();
    }

    function terapkanRentang() {
      if (!fpInst.selectedDates.length) fpInst.setDate(new Date(), true);
      const d = fpInst.selectedDates;
      const tglA = fpInst.formatDate(d[0], 'Y-m-d');
      const tglB = fpInst.formatDate(d[d.length - 1], 'Y-m-d');
      const jamA = elJamDari.value || '00:00';
      const jamB = elJamSampai.value || '23:59';

      if (tglA === tglB && jamA > jamB) {
        ringkasan('Jam awal harus lebih kecil dari jam akhir');
        return;
      }
      dariInput.value = tglA + 'T' + jamA;
      sampaiInput.value = tglB + 'T' + jamB;
      fpInst.close();
      formFilter.submit();
    }

    function hapusRentang() {
      dariInput.value = '';
      sampaiInput.value = '';
      fpInst.clear();
      fpInst.close();
      formFilter.submit();
    }

    flatpickr(inputRange, {
      mode: 'range',
      locale: 'id',
      dateFormat: 'Y-m-d',
      defaultDate: tglAwal.length ? tglAwal : null,
      disableMobile: true,
      animate: true,
      position: 'auto right',
      onOpen: function () { document.body.classList.add('fp-open'); },
      onClose: function () { document.body.classList.remove('fp-open'); },
      onChange: function () { ringkasan(); },
      onReady: function (selectedDates, dateStr, instance) {
        fpInst = instance;

        const panel = document.createElement('div');
        panel.className = 'fp-extra';
        panel.innerHTML =
          '<div class="fp-presets">' +
          '<button type="button" data-p="today">Hari ini</button>' +
          '<button type="button" data-p="yesterday">Kemarin</button>' +
          '<button type="button" data-p="7">7 hari</button>' +
          '<button type="button" data-p="month">Bulan ini</button>' +
          '</div>' +
          '<div class="fp-time">' +
          '<label>Dari jam<input type="time" id="fpJamDari"></label>' +
          '<label>Sampai jam<input type="time" id="fpJamSampai"></label>' +
          '</div>' +
          '<div class="fp-summary" id="fpSummary"></div>' +
          '<div class="fp-footer">' +
          '<button type="button" class="fp-btn-clear">Hapus</button>' +
          '<button type="button" class="fp-btn-ok">Terapkan</button>' +
          '</div>';
        instance.calendarContainer.appendChild(panel);

        elJamDari = panel.querySelector('#fpJamDari');
        elJamSampai = panel.querySelector('#fpJamSampai');
        elRingkasan = panel.querySelector('#fpSummary');
        elJamDari.value = awalDari ? awalDari.jam : '00:00';
        elJamSampai.value = awalSampai ? awalSampai.jam : '23:59';

        elJamDari.addEventListener('input', function () { ringkasan(); });
        elJamSampai.addEventListener('input', function () { ringkasan(); });
        panel.querySelectorAll('.fp-presets button').forEach(function (b) {
          b.addEventListener('click', function () { pilihPreset(b.dataset.p); });
        });
        panel.querySelector('.fp-btn-clear').addEventListener('click', hapusRentang);
        panel.querySelector('.fp-btn-ok').addEventListener('click', terapkanRentang);

        ringkasan();
      }
    });

    // ---------- Dropdown filter unit ----------
    document.querySelectorAll('.dd').forEach(function (dd) {
      const trigger = dd.querySelector('.tool-btn');
      trigger.addEventListener('click', function (e) {
        e.stopPropagation();
        dd.classList.toggle('open');
      });
    });

    document.addEventListener('click', function (e) {
      if (!e.target.closest('.dd')) {
        document.querySelectorAll('.dd.open').forEach(function (o) { o.classList.remove('open'); });
      }
    });

    document.querySelectorAll('#ddUnit .dd-menu button').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.getElementById('unitInput').value = btn.dataset.unit;
        document.getElementById('filterForm').submit();
      });
    });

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

    // ---------- Auto-refresh tiap 15 detik, kecuali saat popup/filter dipakai ----------
    setInterval(function () {
      const sibuk = document.querySelector('.dm-overlay.show, .modal-overlay.active, .dd.open')
        || document.body.classList.contains('fp-open')
        || (document.activeElement && document.activeElement.tagName === 'INPUT');
      if (!sibuk) location.reload();
    }, 15000);
  </script>
</body>

</html>