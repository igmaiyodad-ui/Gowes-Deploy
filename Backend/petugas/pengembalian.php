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
// Hanya bisa jika peminjam sudah mengajukan pengembalian
// (status 'Menunggu Kembali')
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

    if ($data['status_peminjaman'] !== 'Menunggu Kembali') {
      notif_redirect('Peminjam belum mengajukan pengembalian.');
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
                            AND status_peminjaman = 'Menunggu Kembali'");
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
$search      = isset($_GET['search']) ? trim($_GET['search']) : (isset($_GET['cari']) ? trim($_GET['cari']) : '');
$filter_unit = isset($_GET['unit']) ? trim($_GET['unit']) : '';

function parseRentang($v) {
  return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) ? $v : '';
}
$dari   = parseRentang(isset($_GET['dari']) ? trim($_GET['dari']) : '');
$sampai = parseRentang(isset($_GET['sampai']) ? trim($_GET['sampai']) : '');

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
      <header class="topbar-a">
        <div>
          <h1 class="page-title">Pengembalian</h1>
          <p class="page-sub">Verifikasi bukti digital dan konfirmasi pengembalian</p>
        </div>
        <span class="pill"><?= $is_admin ? 'Admin' : 'Petugas - Satpam' ?></span>
      </header>

      <!-- ===== PANEL 1: VERIFIKASI BUKTI (SEARCH & FILTER) ===== -->
      <section class="panel panel-verifikasi">
        <div class="panel-head">
          <h2>Verifikasi Bukti</h2>
          <div class="tools">
            <form method="GET" action="" id="filterForm" style="display: contents;">
              <input type="hidden" name="unit" id="unitInput" value="<?= htmlspecialchars($filter_unit) ?>">
              <input type="hidden" name="dari" id="dariInput" value="<?= htmlspecialchars($dari) ?>">
              <input type="hidden" name="sampai" id="sampaiInput" value="<?= htmlspecialchars($sampai) ?>">

              <!-- CARI -->
              <label class="tool-search-rect">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 20 20" fill="none"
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
                <button type="button" class="btn-sm solid filter-btn rect" id="fxBtn" aria-expanded="false"
                  aria-controls="fxPanel">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"
                    stroke-linejoin="round">
                    <line x1="4" y1="6" x2="20" y2="6" />
                    <line x1="7" y1="12" x2="17" y2="12" />
                    <line x1="10" y1="18" x2="14" y2="18" />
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
                      <h3>Batas kembali</h3>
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

                    <section class="fx-sec fx-two">
                      <label>Unit
                        <select id="fxUnit">
                          <option value="">Semua unit</option>
                          <?php foreach ($daftar_unit as $u): ?>
                            <option value="<?= htmlspecialchars($u) ?>"><?= htmlspecialchars($u) ?></option>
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

        <!-- Chip filter aktif -->
        <div class="fx-aktif" id="fxAktif" hidden></div>
      </section>

      <!-- ===== PANEL 2: PENGEMBALIAN AKTIF ===== -->
      <section class="panel">
        <div class="panel-head">
          <h2>Pengembalian Aktif</h2>
        </div>

        <div class="table-wrap clean-wrap">
          <table class="tbl tbl-clean" id="tblKembali">
            <thead>
              <tr>
                <th class="sortable" data-col="0">
                  <span class="th-sort-wrap">Nama
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th class="sortable" data-col="1">
                  <span class="th-sort-wrap">Unit
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th class="sortable" data-col="2">
                  <span class="th-sort-wrap">Waktu Peminjaman
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th class="sortable" data-col="3">
                  <span class="th-sort-wrap">Sisa Waktu
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th class="sortable" data-col="4">
                  <span class="th-sort-wrap">Status
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th>Aksi</th>
                <th>Info</th>
              </tr>
            </thead>
            <tbody id="tbodyKembali">
              <?php if (count($pengembalian) > 0): ?>
                <?php
                $now_ts = time();
                foreach ($pengembalian as $row):
                  $ts_mulai         = strtotime($row['waktu_mulai']);
                  $ts_batas         = strtotime($row['batas_kembali']);
                  $rentang_jam      = date('H.i', $ts_mulai) . ' - ' . date('H.i', $ts_batas);
                  $menunggu_kembali = ($row['status_peminjaman'] === 'Menunggu Kembali');

                  $diff = $ts_batas - $now_ts;
                  if ($diff < 0) {
                    $late         = abs($diff);
                    $sisa_text    = sprintf('Lewat %d:%02d:%02d', floor($late / 3600), floor(($late % 3600) / 60), $late % 60);
                    $status_label = 'Terlambat';
                    $badge_cls    = 'terlambat';
                  } elseif ($diff <= 300) {
                    $sisa_text    = sprintf('%02d:%02d:%02d', floor($diff / 3600), floor(($diff % 3600) / 60), $diff % 60);
                    $status_label = $menunggu_kembali ? 'Menunggu Kembali' : 'Mendekati batas';
                    $badge_cls    = $menunggu_kembali ? 'menunggu' : 'mendekati';
                  } else {
                    $sisa_text    = sprintf('%02d:%02d:%02d', floor($diff / 3600), floor(($diff % 3600) / 60), $diff % 60);
                    $status_label = $menunggu_kembali ? 'Menunggu Kembali' : 'Aktif';
                    $badge_cls    = $menunggu_kembali ? 'menunggu' : 'aktif';
                  }

                  $detail = [
                    'nim'     => $row['no_identitas'],
                    'nama'    => $row['nama'],
                    'telp'    => $row['no_telp'] ?: '-',
                    'jurusan' => $row['jurusan'] ?: '-',
                    'unit'    => $row['kode_qr'],
                    'shelter' => $row['nama_shelter'] ?: '-',
                    'mulai'   => date('d/m/Y H.i', $ts_mulai),
                    'batas'   => date('d/m/Y H.i', $ts_batas),
                    'durasi'  => (int) $row['durasi_pinjam'] . ' jam',
                    'status'  => $status_label,
                  ];
                ?>
                  <tr data-batas="<?= $ts_batas ?>" data-menunggu="<?= $menunggu_kembali ? '1' : '0' ?>">
                    <td><?= htmlspecialchars($row['nama']) ?></td>
                    <td class="unit-bold"><?= htmlspecialchars($row['kode_qr']) ?></td>
                    <td><?= $rentang_jam ?></td>
                    <td class="col-sisa"><?= $sisa_text ?></td>
                    <td class="col-status"><span class="status-pill <?= $badge_cls ?>"><?= $status_label ?></span></td>
                    <td>
                      <?php if (!$is_admin): ?>
                        <div class="actions">
                          <!-- Form Konfirmasi Kembali (aktif setelah KTM Diserahkan diklik) -->
                          <form method="POST" action="" style="margin: 0;" onsubmit="return confirm('ACC pengembalian sepeda ini?')">
                            <input type="hidden" name="konfirmasi_kembali" value="<?= (int) $row['id_peminjaman'] ?>">
                            <button type="submit" class="btn-action btn-konfirmasi" disabled>Konfirmasi Kembali</button>
                          </form>
                          <!-- KTM Diserahkan: aktif hanya jika peminjam sudah mengajukan pengembalian -->
                          <button type="button" class="btn-action btn-konfirmasi" onclick="serahkanKTM(this)"
                            <?= $menunggu_kembali ? '' : 'disabled title="Menunggu peminjam mengajukan pengembalian"' ?>>KTM Diserahkan</button>
                        </div>
                      <?php else: ?>
                        <div class="actions">
                          <button type="button" class="btn-action btn-konfirmasi" disabled>Konfirmasi Kembali</button>
                          <button type="button" class="btn-action btn-konfirmasi" disabled>KTM Diserahkan</button>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <button type="button" class="btn-detail-soft"
                        data-detail="<?= htmlspecialchars(json_encode($detail, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
                        onclick="bukaDetail(this)">Detail</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="7">Tidak ada sepeda yang sedang dipinjam / menunggu pengembalian.</td>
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
  <script src="../assets/js/logout-modal.js"></script>
  <script src="../assets/js/loader.js"></script>
  <script>
    // ==========================================
    // LOGIKA KTM DISERAHKAN
    // ==========================================
    function serahkanKTM(btn) {
      btn.classList.remove('btn-konfirmasi');
      btn.classList.add('btn-ktm', 'success');
      btn.innerHTML = 'KTM Diserahkan <svg viewBox="0 0 24 24" width="16" height="16" stroke="currentColor" stroke-width="2.5" fill="none" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>';
      btn.disabled = true;

      var container = btn.closest('div.actions');
      if (container) {
        var submitBtn = container.querySelector('button[type="submit"]');
        if (submitBtn) {
          submitBtn.disabled = false;
        }
      }
    }

    // ==========================================
    // COUNTDOWN SISA WAKTU REAL-TIME
    // ==========================================
    setInterval(function () {
      const nowSec = Math.floor(Date.now() / 1000);
      const pad = n => (n < 10 ? '0' : '') + n;

      document.querySelectorAll('#tbodyKembali tr[data-batas]').forEach(tr => {
        const batas = parseInt(tr.dataset.batas, 10);
        const menunggu = tr.dataset.menunggu === '1';
        if (!batas) return;

        const diff = batas - nowSec;
        const sisaCell = tr.querySelector('.col-sisa');
        const statusCell = tr.querySelector('.col-status');

        if (diff < 0) {
          const late = Math.abs(diff);
          sisaCell.textContent = `Lewat ${Math.floor(late / 3600)}:${pad(Math.floor((late % 3600) / 60))}:${pad(late % 60)}`;
          statusCell.innerHTML = '<span class="status-pill terlambat">Terlambat</span>';
        } else {
          sisaCell.textContent = `${pad(Math.floor(diff / 3600))}:${pad(Math.floor((diff % 3600) / 60))}:${pad(diff % 60)}`;
          if (menunggu) {
            statusCell.innerHTML = '<span class="status-pill menunggu">Menunggu Kembali</span>';
          } else {
            statusCell.innerHTML = diff <= 300
              ? '<span class="status-pill mendekati">Mendekati batas</span>'
              : '<span class="status-pill aktif">Aktif</span>';
          }
        }
      });
    }, 1000);

    // ==========================================
    // SORTING KOLOM PENGEMBALIAN AKTIF
    // ==========================================
    document.querySelectorAll('#tblKembali th.sortable').forEach(th => {
      th.addEventListener('click', () => {
        const tbody = document.getElementById('tbodyKembali');
        const rows = Array.from(tbody.querySelectorAll('tr[data-batas]'));
        if (!rows.length) return;

        const col = Number(th.dataset.col);
        const asc = !th.classList.contains('asc');
        document.querySelectorAll('#tblKembali th.sortable').forEach(h => h.classList.remove('asc', 'desc'));
        th.classList.add(asc ? 'asc' : 'desc');

        rows.sort((a, b) => {
          const tA = a.children[col].innerText.trim();
          const tB = b.children[col].innerText.trim();
          return asc
            ? tA.localeCompare(tB, 'id', { numeric: true })
            : tB.localeCompare(tA, 'id', { numeric: true });
        });
        rows.forEach(r => tbody.appendChild(r));
      });
    });

    const formFilter = document.getElementById('filterForm');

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

    // ---------- Filter panel pengembalian ----------
    (function () {
      'use strict';
      function $(id) { return document.getElementById(id); }
      function on(el, ev, fn) { if (el) el.addEventListener(ev, fn); }

      function init() {
        var wrap = $('fxWrap');
        var btn = $('fxBtn');
        var panel = $('fxPanel');
        var back = $('fxBackdrop');
        if (!wrap || !btn || !panel) return;

        var badge = $('fxBadge');
        var inDari = $('fxDari'), inSampai = $('fxSampai');
        var inJamDari = $('fxJamDari'), inJamSampai = $('fxJamSampai');
        var selUnit = $('fxUnit');
        var boxPreset = $('fxPreset'), boxJam = $('fxJamPreset'), boxAktif = $('fxAktif');
        var info = $('fxInfo');

        var H = {
          unit: $('unitInput'),
          dari: $('dariInput'),
          sampai: $('sampaiInput')
        };
        function hv(k) { return H[k] ? H[k].value : ''; }
        function hs(k, v) { if (H[k]) H[k].value = v; }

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
            unit: hv('unit'),
            dari: tgl(hv('dari')), sampai: tgl(hv('sampai')),
            dariJam: jam(hv('dari'), JAM_AWAL), sampaiJam: jam(hv('sampai'), JAM_AKHIR)
          };
        }
        function salin() { draft = terapan(); }
        function jumlah(d) {
          return (d.unit ? 1 : 0) + ((d.dari || d.sampai) ? 1 : 0);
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

          if (inDari) { inDari.value = draft.dari; inDari.max = draft.sampai || ''; }
          if (inSampai) { inSampai.value = draft.sampai; inSampai.min = draft.dari || ''; }

          if (inJamDari) { inJamDari.disabled = !draft.dari; inJamDari.value = draft.dariJam; }
          if (inJamSampai) { inJamSampai.disabled = !draft.sampai; inJamSampai.value = draft.sampaiJam; }
          if (boxJam) boxJam.querySelectorAll('.fx-chip').forEach(function (c) {
            var p = c.dataset.jam.split('-');
            c.classList.toggle('on', p[0] === draft.dariJam && p[1] === draft.sampaiJam);
          });

          if (selUnit) selUnit.value = draft.unit;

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
          hs('unit', n.unit || '');
          hs('dari', n.dari ? n.dari + 'T' + dJam : '');
          hs('sampai', n.sampai ? n.sampai + 'T' + sJam : '');
          if (formFilter) formFilter.submit();
        }

        function renderAktif() {
          var now = terapan(), n = jumlah(now);
          btn.classList.toggle('active', n > 0);
          if (badge) { badge.textContent = n; badge.hidden = n === 0; }
          if (!boxAktif) return;

          var items = [];
          if (now.dari || now.sampai) items.push({ t: 'Batas Kembali: ' + teksTanggal(now), hapus: ['dari', 'sampai', 'dariJam', 'sampaiJam'] });
          if (now.unit) items.push({ t: 'Unit: ' + now.unit, hapus: ['unit'] });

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

        on($('fxApply'), 'click', function () { kirim(draft); });
        on($('fxReset'), 'click', function () { kirim({}); });

        salin();
        gambar();
        renderAktif();
      }

      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
      else init();
    })();

    // ---------- Auto-refresh tiap 15 detik ----------
    // Ditahan saat popup/filter dipakai, ada input difokus, atau
    // petugas sudah menekan "KTM Diserahkan" (supaya tombol tidak ter-reset).
    // Saat peminjam mengajukan kembali, tombol petugas menyala otomatis setelah refresh.
    setInterval(function () {
      const sibuk = document.querySelector('.dm-overlay.show, .modal-overlay.active, .fx-panel:not([hidden]), .btn-ktm.success')
        || (document.activeElement && document.activeElement.tagName === 'INPUT');
      if (!sibuk) location.reload();
    }, 15000);
  </script>
</body>

</html>