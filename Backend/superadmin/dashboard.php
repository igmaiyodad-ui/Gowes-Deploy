<?php
session_start(); // WAJIB ADA DI PALING ATAS
date_default_timezone_set('Asia/Jakarta');

/**
 * Bangun data grafik untuk satu periode.
 * $mode: 'minggu' (7 hari), 'bulan' (30 hari), 'tahun' (12 bulan)
 */
function bangun_grafik(PDO $pdo, string $mode): array
{
    $bln = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    $hr  = ['Min','Sen','Sel','Rab','Kam','Jum','Sab'];
    $keys = [];
    $labels = [];
    $labels_puncak = []; // Label khusus untuk kartu puncak

    if ($mode === 'tahun') {
        $fmt = 'YYYY-MM';
        for ($i = 11; $i >= 0; $i--) {
            $ts = strtotime(date('Y-m-01') . " -$i months");
            $keys[]   = date('Y-m', $ts);
            $labels[] = $bln[(int)date('n', $ts) - 1] . ' ' . date('y', $ts);
            $labels_puncak[] = $bln[(int)date('n', $ts) - 1] . ' ' . date('y', $ts); // Contoh: "Nov 23"
        }
        $start  = $keys[0] . '-01';
        $satuan = 'bulan';
        $rentang = '12 bulan terakhir';
    } else {
        $fmt = 'YYYY-MM-DD';
        $n = ($mode === 'minggu') ? 7 : 30;
        for ($i = $n - 1; $i >= 0; $i--) {
            $ts = strtotime("-$i days");
            $keys[]   = date('Y-m-d', $ts);
            $labels[] = ($mode === 'minggu')
                ? $hr[(int)date('w', $ts)] . ' ' . date('j', $ts)
                : date('j', $ts) . ' ' . $bln[(int)date('n', $ts) - 1];
            $labels_puncak[] = date('j', $ts) . ' ' . $bln[(int)date('n', $ts) - 1]; // Contoh: "26 Nov"
        }
        $start  = $keys[0];
        $satuan = 'hari';
        $rentang = "$n hari terakhir";
    }

    $idx = array_flip($keys);
    $n   = count($keys);
    $total = array_fill(0, $n, 0);

    $units = [];
    foreach ($pdo->query("SELECT id_sepeda, kode_qr FROM sepeda") as $r) {
        $units[$r['id_sepeda']] = ['label' => $r['kode_qr'], 'total' => 0];
    }
    $shelters = [];
    foreach ($pdo->query("SELECT id_shelter, nama_shelter FROM shelter ORDER BY nama_shelter") as $r) {
        $shelters[$r['id_shelter']] = ['label' => $r['nama_shelter'], 'data' => array_fill(0, $n, 0)];
    }

    $stmt = $pdo->prepare("SELECT to_char(pm.waktu_mulai, '$fmt') AS b, sp.id_sepeda, s.id_shelter,
                                  COUNT(*) AS total,
                                  SUM(CASE WHEN pm.waktu_kembali IS NOT NULL AND pm.waktu_kembali <= pm.batas_kembali THEN 1 ELSE 0 END) AS tepat,
                                  SUM(CASE WHEN pm.waktu_kembali > pm.batas_kembali THEN 1 ELSE 0 END) AS telat
                           FROM peminjaman pm
                           JOIN sepeda sp ON pm.id_sepeda = sp.id_sepeda
                           JOIN shelter s ON sp.id_shelter = s.id_shelter
                           WHERE pm.waktu_mulai >= CAST(:start AS date)
                           GROUP BY 1, sp.id_sepeda, s.id_shelter");
    $stmt->execute(['start' => $start]);

    $tepat = 0;
    $telat = 0;
    while ($r = $stmt->fetch()) {
        if (!isset($idx[$r['b']])) continue;
        $i = $idx[$r['b']];
        $c = (int)$r['total'];
        $total[$i] += $c;
        $tepat += (int)$r['tepat'];
        $telat += (int)$r['telat'];
        if (isset($units[$r['id_sepeda']]))    $units[$r['id_sepeda']]['total'] += $c;
        if (isset($shelters[$r['id_shelter']])) $shelters[$r['id_shelter']]['data'][$i] += $c;
    }

    // Semua unit, urut dari unit pertama sampai terakhir (urutan natural: 1, 2, ... 10)
    $sering = array_values($units);
    usort($sering, fn($a, $b) => strnatcasecmp($a['label'], $b['label']));

    // Puncak: hari teramai (mingguan/bulanan) atau bulan teramai (tahunan).
    $puncak = null;
    $maks = 0;
    foreach ($total as $i => $v) {
        if ($v > 0 && $v >= $maks) {
            $maks = $v;
            $puncak = ['label' => $labels_puncak[$i], 'nilai' => $v];
        }
    }

    return [
        'labels'  => $labels,
        'satuan'  => $satuan,
        'rentang' => $rentang,
        'total'   => $total,
        'shelter' => array_values($shelters),
        'pie'     => ['tepat' => $tepat, 'terlambat' => $telat],
        'sering'  => ['label' => array_column($sering, 'label'), 'nilai' => array_column($sering, 'total')],
        'puncak'  => $puncak,
        'judul_puncak' => ($mode === 'tahun') ? 'Bulan teramai' : 'Hari teramai',
    ];
}

// ==========================================
// 1. KONEKSI DATABASE & PROTEKSI HALAMAN
// ==========================================
require_once '../config/koneksi.php';

if (!isset($_SESSION['role'])) {
    // Belum login sama sekali
    header("Location: ../auth/login.php");
    exit;
} elseif ($_SESSION['role'] !== 'superadmin') {
    // Sudah login tapi BUKAN superadmin, lempar ke dashboard asalnya (jangan ke login agar tidak loop)
    if ($_SESSION['role'] === 'admin') {
        header("Location: ../admin/dashboard.php");
    } elseif ($_SESSION['role'] === 'petugas') {
        header("Location: ../petugas/dashboard.php");
    } else {
        header("Location: ../auth/login.php?logout=true");
    }
    exit;
}

$nama_admin = isset($_SESSION['nama']) ? $_SESSION['nama'] : 'Super Admin';

try {
    // ==========================================
    // 2. LOGIKA PENGAMBILAN DATA STATISTIK
    // ==========================================

    // Unit tersedia (sama seperti admin: tidak termasuk perawatan & yang masih dipinjam)
    $stmt = $pdo->query("
        SELECT COUNT(*) FROM sepeda s
        WHERE s.status_ketersediaan IN ('Tersedia', 'Dipinjam')
          AND NOT EXISTS (
              SELECT 1 FROM peminjaman p
              WHERE p.id_sepeda = s.id_sepeda AND p.waktu_kembali IS NULL
          )
    ");
    $unit_tersedia = $stmt->fetchColumn();

    // Unit tidak tersedia (Dipinjam / Perawatan)
    $stmt = $pdo->query("SELECT COUNT(*) FROM sepeda WHERE status_ketersediaan != 'Tersedia'");
    $unit_tidak_tersedia = $stmt->fetchColumn();

    // Peminjaman terlambat aktif
    $stmt = $pdo->query("SELECT COUNT(*) FROM peminjaman WHERE waktu_kembali IS NULL AND CURRENT_TIMESTAMP > batas_kembali");
    $peminjaman_terlambat = $stmt->fetchColumn();

    // User suspen aktif
    $stmt = $pdo->query("SELECT COUNT(*) FROM sanksi WHERE CURRENT_DATE BETWEEN tgl_mulai AND tgl_selesai");
    $user_suspen = $stmt->fetchColumn();

    // Petugas aktif
    $stmt = $pdo->query("SELECT COUNT(*) FROM petugas");
    $petugas_aktif = $stmt->fetchColumn();

    // Admin aktif
    $stmt = $pdo->query("SELECT COUNT(*) FROM admin");
    $admin_aktif = $stmt->fetchColumn();

    // ==========================================
    // 3. DATA UNTUK GRAFIK (dipakai assets/js/grafik.js)
    // ==========================================
    $grafik = [
        'default' => 'bulan',
        'minggu'  => bangun_grafik($pdo, 'minggu'),
        'bulan'   => bangun_grafik($pdo, 'bulan'),
        'tahun'   => bangun_grafik($pdo, 'tahun'),
    ];

    // ==========================================
    // 4. LOGIKA PENGAMBILAN DATA SHELTER
    //    (unit Perawatan tidak dihitung, sama seperti admin)
    // ==========================================
    $sql_shelter = "SELECT
                        sh.id_shelter,
                        sh.nama_shelter,
                        sh.lokasi,
                        COUNT(x.id_sepeda) AS total_unit,
                        COUNT(x.id_sepeda) FILTER (WHERE x.ok) AS unit_tersedia
                    FROM shelter sh
                    LEFT JOIN (
                        SELECT
                            s.id_sepeda,
                            s.id_shelter,
                            (
                                s.status_ketersediaan = 'Tersedia'
                                AND NOT EXISTS (
                                    SELECT 1 FROM peminjaman p
                                    WHERE p.id_sepeda = s.id_sepeda AND p.waktu_kembali IS NULL
                                )
                            ) AS ok
                        FROM sepeda s
                        WHERE s.status_ketersediaan IN ('Tersedia', 'Dipinjam')
                    ) x ON x.id_shelter = sh.id_shelter
                    GROUP BY sh.id_shelter, sh.nama_shelter, sh.lokasi
                    ORDER BY sh.nama_shelter";
    $stmt = $pdo->query($sql_shelter);
    $shelters = $stmt->fetchAll();

    // ==========================================
    // 5. LOGIKA PENGAMBILAN DATA PEMINJAMAN AKTIF (sama dengan admin)
    // ==========================================
    $aktif = $pdo->query("
        SELECT
            p.batas_kembali,
            p.status_peminjaman,
            pm.nama,
            s.kode_qr,
            sh.nama_shelter
        FROM peminjaman p
        JOIN peminjam pm ON p.id_peminjam = pm.id_peminjam
        JOIN sepeda s ON p.id_sepeda = s.id_sepeda
        JOIN shelter sh ON p.id_shelter = sh.id_shelter
        WHERE p.waktu_kembali IS NULL
        ORDER BY p.waktu_mulai DESC
        LIMIT 5
    ")->fetchAll();

} catch (PDOException $e) {
    error_log($e->getMessage());
    die("Terjadi kesalahan pada database.");
}
?>

<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Dashboard Super Admin · GOWES</title>
  <link rel="icon" href="../img/logo.png">

  <link rel="stylesheet" href="../assets/css/fonts.css">
  <link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css">
  <link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css">
  <link rel="stylesheet" href="../assets/css/custom.css">
  <link rel="stylesheet" href="../assets/css/grafik.css?v=<?= @filemtime(__DIR__ . '/../assets/css/grafik.css') ?: time() ?>">

  <style>
    /* Kartu yang bisa diklik */
    a.stat-link, a.shelter-link { display: block; color: inherit; text-decoration: none; cursor: pointer;
      transition: transform .15s ease, box-shadow .15s ease; }
    a.stat-link:hover, a.shelter-link:hover { transform: translateY(-3px); box-shadow: 0 10px 28px rgba(60, 40, 160, .14); }
    a.stat-link:active, a.shelter-link:active { transform: translateY(-1px); }
    a.stat-link:focus-visible, a.shelter-link:focus-visible { outline: 3px solid var(--primary); outline-offset: 3px; }
    .go-hint { display: block; margin-top: 6px; font-size: 12px; color: var(--muted); }
    a.stat-link:hover .go-hint, a.shelter-link:hover .go-hint { color: var(--primary); text-decoration: underline; }
  </style>

  <!-- Chart.js Library -->
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>

<body class="admin" data-peran="superadmin">

  <div class="admin-shell">
    <!-- ===== SIDEBAR ===== -->
    <aside class="sidebar">
      <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Buka atau tutup menu">

      <div class="sidebar-header">
        <div>
          <a class="logo" href="dashboard.php"><img src="../img/logo-white.png" alt="GOWES"></a>
          <div class="role">Super Admin</div>
        </div>
        <label class="hamburger" for="nav-toggle" aria-label="Buka menu">
          <span></span><span></span><span></span>
        </label>
      </div>

      <nav class="menu" aria-label="Menu Super Admin">
        <a href="dashboard.php" class="on">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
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
          <h1 class="page-title">Dashboard Super Admin</h1>
          <p class="page-sub">Senin–Jumat, 08.00–15.30 WIB</p>
        </div>
        <span class="pill">Super Admin</span>
      </header>

      <!-- STATISTIK CARDS -->
      <section class="stats">
        <a class="stat stat-link" href="unit.php?status=Tersedia" title="Lihat unit yang tersedia">
          <div class="k">Unit sepeda tersedia</div>
          <div class="v" style="color:#10b981"><?= $unit_tersedia ?></div>
          <span class="go-hint">Lihat unit tersedia</span>
        </a>
        <a class="stat stat-link" href="unit.php" title="Lihat semua unit">
          <div class="k">Unit sepeda tidak tersedia</div>
          <div class="v" style="color:#475569"><?= $unit_tidak_tersedia ?></div>
          <span class="go-hint">Lihat semua unit</span>
        </a>
        <a class="stat stat-link" href="peminjaman.php?status=terlambat" title="Lihat pengembalian yang terlambat">
          <div class="k">Pengembalian Terlambat</div>
          <div class="v" style="color:#f59e0b"><?= $peminjaman_terlambat ?></div>
          <span class="go-hint">Lihat yang terlambat</span>
        </a>
        <a class="stat stat-link" href="sanksi.php?status=aktif" title="Lihat user suspen aktif">
          <div class="k">User suspen aktif</div>
          <div class="v" style="color:#ef4444"><?= $user_suspen ?></div>
          <span class="go-hint">Lihat suspen aktif</span>
        </a>
        <a class="stat stat-link" href="tambah-petugas-admin.php" title="Manajemen Pengguna">
          <div class="k">Petugas Aktif</div>
          <div class="v" style="color:var(--gw-accent)"><?= $petugas_aktif ?></div>
          <span class="go-hint">Lihat data petugas</span>
        </a>
        <a class="stat stat-link" href="tambah-petugas-admin.php" title="Manajemen Pengguna">
          <div class="k">Admin Aktif</div>
          <div class="v" style="color:var(--gw-accent)"><?= $admin_aktif ?></div>
          <span class="go-hint">Lihat data admin</span>
        </a>
      </section>

      <!-- RINGKASAN SHELTER -->
      <section class="grid-2">
        <?php if (count($shelters) > 0): ?>
            <?php foreach ($shelters as $shelter): ?>
                <a class="shelter-card shelter-link" href="unit.php?shelter=<?= (int) $shelter['id_shelter'] ?>" title="Lihat semua unit di <?= htmlspecialchars($shelter['nama_shelter']) ?>">
                  <h3><?= htmlspecialchars($shelter['nama_shelter']) ?></h3>
                  <p><?= htmlspecialchars($shelter['lokasi']) ?></p>
                  <b><?= (int)$shelter['unit_tersedia'] ?> dari <?= (int)$shelter['total_unit'] ?> unit tersedia</b>
                  <span class="go-hint">Lihat unit di shelter ini</span>
                </a>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="shelter-card"><p>Belum ada data shelter.</p></div>
        <?php endif; ?>
      </section>

      <!-- TABEL PEMINJAMAN AKTIF -->
      <section class="panel">
        <div class="panel-head">
          <h2>Peminjaman Aktif</h2>
          <a class="link" href="peminjaman.php">Lihat semua</a>
        </div>
        <div class="table-wrap">
          <table class="tbl">
            <thead>
              <tr>
                <th>Nama</th>
                <th>Unit</th>
                <th>Shelter</th>
                <th>Batas Kembali</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($aktif) > 0): ?>
                <?php foreach ($aktif as $row): ?>
                  <?php
                  $status_db = $row['status_peminjaman'] ?? 'Menunggu';
                  $selisih   = strtotime($row['batas_kembali']) - time();

                  if ($status_db === 'Menunggu') {
                      $chip_class = 'chip-info';
                      $chip_text  = 'Menunggu Pinjam';
                  } elseif ($status_db === 'Menunggu Kembali') {
                      $chip_class = 'chip-info';
                      $chip_text  = 'Menunggu Kembali';
                  } elseif ($selisih < 0) {
                      $chip_class = 'chip-bad';
                      $chip_text  = 'Terlambat';
                  } elseif ($selisih < 1800) {
                      $chip_class = 'chip-warn';
                      $chip_text  = 'Mendekati batas';
                  } else {
                      $chip_class = 'chip-ok';
                      $chip_text  = 'Aktif';
                  }
                  ?>
                  <tr>
                    <td><?= htmlspecialchars($row['nama']) ?></td>
                    <td><strong><?= htmlspecialchars($row['kode_qr']) ?></strong></td>
                    <td><?= htmlspecialchars($row['nama_shelter']) ?></td>
                    <td><?= date('H.i', strtotime($row['batas_kembali'])) ?> WIB</td>
                    <td><span class="chip <?= $chip_class ?>"><?= $chip_text ?></span></td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="5" style="text-align: center; color: var(--muted); padding: 32px;">
                    Tidak ada peminjaman aktif saat ini.
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <!-- STATISTIK PEMINJAMAN (GRAFIK) -->
      <section class="panel stat-panel">
        <div class="stat-head">
          <div>
            <h2>Statistik Peminjaman</h2>
            <p>Pantau layanan Go-bike lewat jumlah peminjaman, ketepatan pengembalian, peminjaman tiap shelter, dan unit yang paling sering dipinjam.</p>
          </div>
          <div class="periode" role="group" aria-label="Pilih periode grafik">
            <button type="button" data-periode="minggu">Mingguan</button>
            <button type="button" data-periode="bulan">Bulanan</button>
            <button type="button" data-periode="tahun">Tahunan</button>
          </div>
        </div>

        <div class="kpi-row">
          <div class="kpi"><div class="kk">Total peminjaman</div><div class="kv" id="kpiTotal">0</div><div class="ks" id="kpiTotalS">&nbsp;</div></div>
          <div class="kpi"><div class="kk">Rata-rata</div><div class="kv" id="kpiRata">0</div><div class="ks" id="kpiRataS">&nbsp;</div></div>
          <div class="kpi"><div class="kk">Tepat waktu</div><div class="kv" id="kpiTepat">-</div><div class="ks" id="kpiTepatS">&nbsp;</div></div>
          <!-- PERUBAHAN: Ditambahkan id="kpiPuncakK" pada class kk -->
          <div class="kpi"><div class="kk" id="kpiPuncakK">Puncak tertinggi</div><div class="kv" id="kpiPuncak">-</div><div class="ks" id="kpiPuncakS">&nbsp;</div></div>
        </div>

        <div class="chart-card">
          <h3>Jumlah Peminjaman</h3>
          <p class="sub" id="subJumlah">&nbsp;</p>
          <div class="chart-box tall"><canvas id="chartJumlah"></canvas></div>
        </div>

        <div class="chart-row">
          <div class="chart-card">
            <h3>Tepat Waktu vs Terlambat</h3>
            <p class="sub" id="subPie">&nbsp;</p>
            <div class="chart-box mid"><canvas id="chartPie"></canvas></div>
          </div>
          <div class="chart-card">
            <h3>Peminjaman Per Shelter</h3>
            <p class="sub" id="subShelter">&nbsp;</p>
            <div class="chart-box mid"><canvas id="chartShelter"></canvas></div>
          </div>
        </div>

        <div class="chart-card full">
          <h3>Unit Paling Sering Dipinjam</h3>
          <p class="sub" id="subSering">&nbsp;</p>
          <div class="chart-box bars scroll" id="seringBox">
            <div class="chart-inner" id="seringInner"><canvas id="chartSering"></canvas></div>
          </div>
        </div>
      </section>

    </main>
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

  <!-- DATA & SCRIPT GRAFIK -->
  <script>window.GRAFIK_DATA = <?= json_encode($grafik, JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
  <script src="../assets/js/grafik.js?v=<?= @filemtime(__DIR__ . '/../assets/js/grafik.js') ?: time() ?>"></script>

  <!-- PERUBAHAN: SCRIPT UNTUK MENGUBAH TAMPILAN KPI PUNCAK -->
  <script>
    (function () {
      var data = window.GRAFIK_DATA;
      var judul = document.getElementById('kpiPuncakK');
      var nilai = document.getElementById('kpiPuncak');
      var sub = document.getElementById('kpiPuncakS');
      var tombol = document.querySelectorAll('.periode [data-periode]');
      if (!data || !judul || !nilai || !sub) return;

      function periodeAktif() {
        var p = data['default'] || 'bulan';
        tombol.forEach(function (b) {
          if (b.classList.contains('on') || b.classList.contains('active') ||
              b.classList.contains('is-active') || b.getAttribute('aria-pressed') === 'true') {
            p = b.dataset.periode;
          }
        });
        return p;
      }

      function tampil(p) {
        var d = data[p];
        if (!d) return;
        judul.textContent = d.judul_puncak || 'Puncak tertinggi';
        if (d.puncak) {
          nilai.textContent = d.puncak.label;                     // Angka utama: tanggal / bulan
          sub.textContent = d.puncak.nilai + ' peminjaman';       // Sub-teks: jumlah
        } else {
          nilai.textContent = '-';
          sub.textContent = 'belum ada data';
        }
      }

      function terapkan(p) { tampil(p); setTimeout(function () { tampil(p); }, 0); setTimeout(function () { tampil(p); }, 120); }

      tombol.forEach(function (b) {
        b.addEventListener('click', function () { terapkan(b.dataset.periode); });
      });
      terapkan(periodeAktif());
    })();
  </script>

  <script>
      function openLogoutModal() {
          document.getElementById('logoutModal').classList.add('active');
      }
      function closeLogoutModal() {
          document.getElementById('logoutModal').classList.remove('active');
      }
  </script>
  <script src="../assets/js/tabel.js"></script>
</body>

</html>
