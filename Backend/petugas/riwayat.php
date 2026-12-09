<?php
session_start();

// 1. Proteksi Halaman: Hanya Petugas yang bisa masuk
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'petugas') {
  header("Location: ../auth/login.php");
  exit;
}

// 2. Koneksi Database
require_once '../config/koneksi.php';

// 3. Shelter petugas
$id_shelter_petugas = isset($_SESSION['id_shelter']) ? (int) $_SESSION['id_shelter'] : 0;
if ($id_shelter_petugas === 0) {
  echo "<script>alert('Akun petugas Anda belum ditugaskan ke shelter manapun.'); window.location='../auth/login.php?logout=true';</script>";
  exit;
}

$st = $pdo->prepare("SELECT nama_shelter FROM shelter WHERE id_shelter = :id");
$st->execute(['id' => $id_shelter_petugas]);
$nama_shelter_petugas = $st->fetchColumn() ?: '';

// 4. Logika Filter Pencarian, Status & Rentang Waktu
$search = isset($_GET['search']) ? trim($_GET['search']) : (isset($_GET['cari']) ? trim($_GET['cari']) : '');
$status_filter = isset($_GET['status']) ? trim($_GET['status']) : '';
if (!in_array($status_filter, ['tepat', 'terlambat', 'suspen'], true)) {
  $status_filter = '';
}

function parseRentang($v) {
  return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) ? $v : '';
}
$dari = parseRentang(isset($_GET['dari']) ? trim($_GET['dari']) : '');
$sampai = parseRentang(isset($_GET['sampai']) ? trim($_GET['sampai']) : '');

// Filter shelter SELALU aktif
$where_clauses = ["p.id_shelter = :id_shelter"];
$params = ['id_shelter' => $id_shelter_petugas];

if ($search !== '') {
  $where_clauses[] = "(pm.no_identitas ILIKE :search OR pm.nama ILIKE :search OR s.kode_qr ILIKE :search)";
  $params['search'] = "%$search%";
}
if ($status_filter === 'tepat') {
  $where_clauses[] = "p.waktu_kembali IS NOT NULL AND p.status_keterlambatan = 'Tepat Waktu'";
} elseif ($status_filter === 'terlambat') {
  $where_clauses[] = "((p.waktu_kembali IS NOT NULL AND p.status_keterlambatan = 'Terlambat') OR (p.waktu_kembali IS NULL AND p.status_peminjaman != 'Menunggu' AND p.batas_kembali < NOW()))";
}elseif ($status_filter === 'suspen') {
  $where_clauses[] = "EXISTS (SELECT 1 FROM sanksi sx WHERE sx.id_peminjam = p.id_peminjam AND sx.tgl_selesai >= CURRENT_DATE)";
}
if ($dari !== '') {
  $where_clauses[] = "p.waktu_mulai >= :dari";
  $params['dari'] = str_replace('T', ' ', $dari) . ':00';
}
if ($sampai !== '') {
  $dt = new DateTime(str_replace('T', ' ', $sampai));
  $dt->modify('+1 minute');
  $where_clauses[] = "p.waktu_mulai < :sampai";
  $params['sampai'] = $dt->format('Y-m-d H:i:s');
}

$where_sql = "WHERE " . implode(" AND ", $where_clauses);

// 5. Ambil Data Riwayat beserta Kondisi & Sanksi
try {
  $sql = "SELECT p.*, pm.no_identitas, pm.nama, pm.no_telp, pm.jurusan,
                 s.kode_qr, sh.nama_shelter,
                 lk.nilai_ban, lk.nilai_rem, lk.nilai_rantai, lk.nilai_rangka_bodi,
                 sk.tgl_mulai AS sanksi_mulai, sk.tgl_selesai AS sanksi_selesai
          FROM peminjaman p
          JOIN peminjam pm ON p.id_peminjam = pm.id_peminjam
          JOIN sepeda s ON p.id_sepeda = s.id_sepeda
          JOIN shelter sh ON p.id_shelter = sh.id_shelter
          LEFT JOIN LATERAL (
            SELECT nilai_ban, nilai_rem, nilai_rantai, nilai_rangka_bodi
            FROM laporan_kondisi
            WHERE id_peminjaman = p.id_peminjaman
            ORDER BY id_laporankondisi DESC
            LIMIT 1
          ) lk ON TRUE
          LEFT JOIN LATERAL (
            SELECT tgl_mulai, tgl_selesai
            FROM sanksi
            WHERE id_peminjam = p.id_peminjam
              AND tgl_mulai >= DATE(p.waktu_mulai)
            ORDER BY id_sanksi ASC
            LIMIT 1
          ) sk ON TRUE
          $where_sql
          ORDER BY p.waktu_mulai DESC";
  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);
  $riwayat = $stmt->fetchAll();
} catch (PDOException $e) {
  die("Error mengambil data riwayat: " . $e->getMessage());
}

$bulan_indo = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];

function formatWaktu($ts, $durasi = 0) {
  global $bulan_indo;
  $t = strtotime($ts);
  $jam_durasi = (int) $durasi > 0 ? (int) $durasi : (int) date('G', $t);
  return date('j', $t) . ' ' . $bulan_indo[(int) date('n', $t)] . ' ' . date('Y', $t) . ' - ' . $jam_durasi . ' jam ' . date('H.i', $t) . ' WIB';
}

function formatTanggalDetail($ts) {
  return date('d/m/Y H.i', strtotime($ts));
}

function formatDurasiDetail($mulai, $kembali, $durasi_jam) {
  if (!empty($kembali)) {
    $diff = max(0, strtotime($kembali) - strtotime($mulai));
    $jam = (int) floor($diff / 3600);
    $menit = (int) floor(($diff % 3600) / 60);
    if ($jam > 0 && $menit > 0) return $jam . ' Jam ' . $menit . ' menit';
    if ($jam > 0) return $jam . ' Jam';
    return $menit . ' menit';
  }
  return ((int) $durasi_jam) . ' Jam';
}
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Riwayat Peminjaman · GOWES</title>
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
        <a href="pengembalian.php">Pengembalian</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php" class="on">Riwayat Peminjaman</a>
      </nav>

      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <!-- ===== KONTEN UTAMA ===== -->
    <main class="main">
      <header class="topbar-a">
        <div>
          <h1 class="page-title">Riwayat Peminjaman</h1>
          <p class="page-sub">Rekap peminjaman Go-bike di shelter <?= htmlspecialchars($nama_shelter_petugas) ?></p>
        </div>
        <span class="pill">Petugas - Satpam</span>
      </header>

      <section class="panel">
        <div class="panel-head">
          <h2>Data Riwayat</h2>
          <div class="tools">
            <form method="GET" action="" id="filterForm" style="display: contents;">
              <input type="hidden" name="status" id="statusInput" value="<?= htmlspecialchars($status_filter) ?>">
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

                <div class="fx-panel" id="fxPanel" role="dialog" aria-label="Filter riwayat" hidden>
                  <div class="fx-head">
                    <strong>Filter</strong>
                    <button type="button" class="fx-x" id="fxClose" aria-label="Tutup">&times;</button>
                  </div>

                  <div class="fx-body">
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
                      <h3>Status pengembalian</h3>
                      <div class="fx-chips" id="fxStatus">
                        <button type="button" class="fx-chip" data-status="">Semua</button>
                        <button type="button" class="fx-chip" data-status="tepat">Tepat Waktu</button>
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

              <!-- EKSPOR -->
              <div class="ekspor-wrap" id="eksporWrap">
                <button type="button" class="btn-sm solid ekspor" id="eksporBtn" aria-expanded="false"
                  aria-controls="eksporMenu" style="height: 38px; border-radius: 9px; padding: 0 16px;">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round" aria-hidden="true">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                    <polyline points="14 2 14 8 20 8" />
                    <path d="M12 18v-6" />
                    <path d="m9 15 3-3 3 3" />
                  </svg>
                  Ekspor
                  <svg class="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                    stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="6 9 12 15 18 9" />
                  </svg>
                </button>
                <ul class="filter-menu" id="eksporMenu" role="menu" hidden>
                  <li role="menuitem" data-ekspor="csv">Ekspor Excel (.csv)</li>
                  <li role="menuitem" data-ekspor="print">Cetak / Simpan PDF</li>
                </ul>
              </div>
            </form>
          </div>
        </div>

        <!-- Chip filter aktif -->
        <div class="fx-aktif" id="fxAktif" hidden></div>

        <div class="table-wrap clean-wrap" style="overflow-x: auto;">
          <table class="tbl tbl-clean" id="tblRiwayat" style="min-width: 0; width: 100%; table-layout: auto;">
            <thead>
              <tr style="background: #f8f9fc;">
                <th class="sortable" data-col="0" style="background: #f8f9fc; padding: 12px 8px; white-space: nowrap;">
                  <span class="th-sort-wrap">Nomor Identitas
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th class="sortable" data-col="1" style="background: #f8f9fc; padding: 12px 8px;">
                  <span class="th-sort-wrap">Nama
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th class="sortable" data-col="2" style="background: #f8f9fc; padding: 12px 8px; white-space: nowrap;">
                  <span class="th-sort-wrap">Unit
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th class="sortable" data-col="3" style="background: #f8f9fc; padding: 12px 8px;">
                  <span class="th-sort-wrap">Waktu Mulai
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th class="sortable" data-col="4" style="background: #f8f9fc; padding: 12px 8px;">
                  <span class="th-sort-wrap">Waktu Kembali
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th style="background: #f8f9fc; padding: 12px 8px; text-align: center; white-space: nowrap;">Info</th>
              </tr>
            </thead>
            <tbody id="tbodyRiwayat">
              <?php if (count($riwayat) > 0): ?>
                <?php foreach ($riwayat as $row): ?>
                  <?php
                  $selesai = !empty($row['waktu_kembali']);
                  $durasi_jam = (int) $row['durasi_pinjam'];
                  $waktu_mulai_str = formatWaktu($row['waktu_mulai'], $durasi_jam);
                  $waktu_kembali_str = $selesai ? formatWaktu($row['waktu_kembali'], $durasi_jam) : 'Belum kembali';

                  if ($selesai) {
                    $terlambat = $row['status_keterlambatan'] === 'Terlambat';
                    $status_label = $terlambat ? 'Terlambat' : 'Tepat Waktu';
                  } elseif (($row['status_peminjaman'] ?? '') === 'Menunggu') {
                    $terlambat = false;
                    $status_label = 'Menunggu';
                  } else {
                    $sisa = strtotime($row['batas_kembali']) - time();
                    if ($sisa <= 0) {
                      $terlambat = true;
                      $status_label = 'Terlambat';
                    } else {
                      $terlambat = false;
                      $status_label = 'Dipinjam';
                    }
                  }

                  // Hitung teks Sanksi
                  $sanksi_text = 'Tidak ada';
                  if ($terlambat) {
                    if (!empty($row['sanksi_mulai']) && !empty($row['sanksi_selesai'])) {
                      $hari = (int) round((strtotime($row['sanksi_selesai']) - strtotime($row['sanksi_mulai'])) / 86400);
                      $sanksi_text = ($hari >= 3650) ? 'Blokir Permanen' : ('Suspen ' . max(1, $hari) . ' hari');
                    } else {
                      $sanksi_text = 'Suspen 3 hari';
                    }
                  }

                  // Hitung teks Kondisi Go-bike
                  $kondisi_text = '-';
                  if ($row['nilai_ban'] !== null) {
                    $rata = ((float) $row['nilai_ban'] + (float) $row['nilai_rem'] + (float) $row['nilai_rantai'] + (float) $row['nilai_rangka_bodi']) / 4;
                    if ($rata >= 4) {
                      $kondisi_text = 'Baik';
                    } elseif ($rata >= 2.5) {
                      $kondisi_text = 'Perlu perawatan';
                    } else {
                      $kondisi_text = 'Rusak';
                    }
                  }

                  $detail = [
                    'nim'     => $row['no_identitas'],
                    'nama'    => $row['nama'] ?: '-',
                    'telp'    => $row['no_telp'] ?: '-',
                    'jurusan' => $row['jurusan'] ?: '-',
                    'unit'    => $row['kode_qr'],
                    'shelter' => $row['nama_shelter'] ?: '-',
                    'mulai'   => formatTanggalDetail($row['waktu_mulai']),
                    'batas'   => formatTanggalDetail($row['batas_kembali']),
                    'kembali' => $selesai ? formatTanggalDetail($row['waktu_kembali']) : 'Belum kembali',
                    'durasi'  => formatDurasiDetail($row['waktu_mulai'], $row['waktu_kembali'], $durasi_jam),
                    'status'  => $status_label,
                    'sanksi'  => $sanksi_text,
                    'kondisi' => $kondisi_text,
                  ];
                  ?>
                  <tr data-row="1" data-ts-mulai="<?= strtotime($row['waktu_mulai']) ?>" data-ts-kembali="<?= $selesai ? strtotime($row['waktu_kembali']) : 0 ?>">
                    <td style="padding: 13px 8px; font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap;"><?= htmlspecialchars($row['no_identitas']) ?></td>
                    <td style="padding: 13px 8px; white-space: normal; word-break: break-word;"><?= htmlspecialchars($row['nama']) ?></td>
                    <td style="padding: 13px 8px; white-space: nowrap;"><span style="display: inline-flex; align-items: center; padding: 4px 10px; border-radius: 999px; background: var(--tint); color: var(--primary); font-size: 12px; font-weight: 700;"><?= htmlspecialchars($row['kode_qr']) ?></span></td>
                    <td style="padding: 13px 8px; font-size: 13px; white-space: normal;"><?= $waktu_mulai_str ?></td>
                    <td style="padding: 13px 8px; font-size: 13px; white-space: normal;"><?= $waktu_kembali_str ?></td>
                    <td style="padding: 13px 8px; text-align: center; white-space: nowrap;">
                      <button type="button" class="btn-detail-soft" style="padding: 5px 14px;" data-detail="<?= htmlspecialchars(json_encode($detail, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" onclick="bukaDetail(this)">Detail</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="6">Tidak ada riwayat peminjaman yang sesuai.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

  <!-- MODAL DETAIL RIWAYAT -->
  <div class="dm-overlay" id="detailModal" aria-hidden="true">
    <div class="dm-card" role="dialog" aria-modal="true" aria-labelledby="dmTitle"
      style="max-width: 440px; border-radius: 22px; padding: 28px 32px 24px; box-shadow: 0 20px 50px rgba(15, 23, 42, 0.22);">
      <div class="dm-head" style="text-align: center; margin-bottom: 22px;">
        <h3 id="dmTitle" style="margin: 0; font-size: 20px; font-weight: 700; color: #36348e;">Detail Riwayat Peminjaman</h3>
      </div>
      <div class="dm-list" style="display: flex; flex-direction: column; gap: 12px;">
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">No. Identitas</span>
          <span id="dmNim" style="color: #111827; font-weight: 600; font-variant-numeric: tabular-nums;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">Nama</span>
          <span id="dmNama" style="color: #111827; font-weight: 600;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">No. Telp</span>
          <span id="dmTelp" style="color: #111827; font-weight: 600; font-variant-numeric: tabular-nums;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">Jurusan</span>
          <span id="dmJurusan" style="color: #111827; font-weight: 600;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">Unit</span>
          <span id="dmUnit" style="color: #111827; font-weight: 600;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">Shelter</span>
          <span id="dmShelter" style="color: #111827; font-weight: 600;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">Waktu Peminjaman</span>
          <span id="dmMulai" style="color: #111827; font-weight: 600; font-variant-numeric: tabular-nums;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">Batas Kembali</span>
          <span id="dmBatas" style="color: #111827; font-weight: 600; font-variant-numeric: tabular-nums;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">Waktu Pengembalian</span>
          <span id="dmKembali" style="color: #111827; font-weight: 600; font-variant-numeric: tabular-nums;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">Durasi</span>
          <span id="dmDurasi" style="color: #111827; font-weight: 600;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">Status</span>
          <span id="dmStatus" style="color: #111827; font-weight: 600;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">Sanksi</span>
          <span id="dmSanksi" style="color: #111827; font-weight: 600;"></span>
        </div>
        <div class="dm-row" style="display: grid; grid-template-columns: 165px 1fr; align-items: baseline; padding: 0; border: 0; font-size: 14px;">
          <span style="color: #6b7280; font-weight: 500;">Kondisi Go-bike</span>
          <span id="dmKondisi" style="color: #111827; font-weight: 600;"></span>
        </div>
      </div>
      <div class="dm-foot" style="margin-top: 24px;">
        <button type="button" onclick="tutupDetail()"
          style="width: 100%; height: 42px; border-radius: 999px; border: 1px solid #d1d5db; background: #ffffff; color: #111827; font-size: 14px; font-weight: 700; cursor: pointer; box-shadow: 0 2px 6px rgba(15, 23, 42, 0.08);">
          Tutup
        </button>
      </div>
    </div>
  </div>

  <!-- MODAL LOGOUT -->
  <div class="modal-overlay" id="logoutModal">
    <div class="modal-content">
      <div class="modal-icon">
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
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
    const formFilter = document.getElementById('filterForm');

    // ==========================================
    // SORTING KOLOM RIWAYAT
    // ==========================================
    document.querySelectorAll('#tblRiwayat th.sortable').forEach(th => {
      th.addEventListener('click', () => {
        const tbody = document.getElementById('tbodyRiwayat');
        const rows = Array.from(tbody.querySelectorAll('tr[data-row]'));
        if (!rows.length) return;

        const col = Number(th.dataset.col);
        const asc = !th.classList.contains('asc');
        document.querySelectorAll('#tblRiwayat th.sortable').forEach(h => h.classList.remove('asc', 'desc'));
        th.classList.add(asc ? 'asc' : 'desc');

        rows.sort((a, b) => {
          if (col === 3) {
            const tsA = Number(a.dataset.tsMulai || 0);
            const tsB = Number(b.dataset.tsMulai || 0);
            return asc ? tsA - tsB : tsB - tsA;
          }
          if (col === 4) {
            const tsA = Number(a.dataset.tsKembali || 0);
            const tsB = Number(b.dataset.tsKembali || 0);
            return asc ? tsA - tsB : tsB - tsA;
          }
          const tA = a.children[col].innerText.trim();
          const tB = b.children[col].innerText.trim();
          return asc
            ? tA.localeCompare(tB, 'id', { numeric: true })
            : tB.localeCompare(tA, 'id', { numeric: true });
        });
        rows.forEach(r => tbody.appendChild(r));
      });
    });

    // ==========================================
    // EKSPOR CSV / PRINT PDF
    // ==========================================
    (function () {
      const wrap = document.getElementById('eksporWrap');
      const btn = document.getElementById('eksporBtn');
      const menu = document.getElementById('eksporMenu');
      if (!wrap || !btn || !menu) return;

      btn.addEventListener('click', function (e) {
        e.preventDefault();
        const open = menu.hidden;
        menu.hidden = !open;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      });

      document.addEventListener('click', function (e) {
        if (!wrap.contains(e.target)) {
          menu.hidden = true;
          btn.setAttribute('aria-expanded', 'false');
        }
      });

      menu.addEventListener('click', function (e) {
        const item = e.target.closest('[data-ekspor]');
        if (!item) return;
        menu.hidden = true;
        btn.setAttribute('aria-expanded', 'false');

        const tipe = item.dataset.ekspor;
        if (tipe === 'print') {
          window.print();
          return;
        }
        if (tipe === 'csv') {
          const rows = Array.from(document.querySelectorAll('#tbodyRiwayat tr[data-row]'));
          if (!rows.length) {
            alert('Tidak ada data riwayat untuk diekspor.');
            return;
          }
          const csvLines = ['Nomor Identitas,Nama,Unit,Waktu Mulai,Waktu Kembali'];
          rows.forEach(tr => {
            const cols = Array.from(tr.children).slice(0, 5).map(td => {
              const txt = td.innerText.trim().replace(/"/g, '""');
              return '"' + txt + '"';
            });
            csvLines.push(cols.join(','));
          });
          const blob = new Blob(['\uFEFF' + csvLines.join('\n')], { type: 'text/csv;charset=utf-8;' });
          const url = URL.createObjectURL(blob);
          const a = document.createElement('a');
          a.href = url;
          a.download = 'riwayat-peminjaman-gowes.csv';
          document.body.appendChild(a);
          a.click();
          document.body.removeChild(a);
          URL.revokeObjectURL(url);
        }
      });
    })();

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
      document.getElementById('dmKembali').textContent = d.kembali;
      document.getElementById('dmDurasi').textContent = d.durasi;
      document.getElementById('dmStatus').textContent = d.status;
      document.getElementById('dmSanksi').textContent = d.sanksi;
      document.getElementById('dmKondisi').textContent = d.kondisi;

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

    // ---------- Filter panel riwayat ----------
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
        var boxPreset = $('fxPreset'), boxJam = $('fxJamPreset'), boxStatus = $('fxStatus'), boxAktif = $('fxAktif');
        var info = $('fxInfo');

        var H = {
          status: $('statusInput'),
          dari: $('dariInput'),
          sampai: $('sampaiInput')
        };
        function hv(k) { return H[k] ? H[k].value : ''; }
        function hs(k, v) { if (H[k]) H[k].value = v; }

        var NAMA_STATUS = { tepat: 'Tepat Waktu', terlambat: 'Terlambat' };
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
          if (formFilter) formFilter.submit();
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