<?php
session_start();
date_default_timezone_set('Asia/Jakarta');

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'petugas') {
    header("Location: ../auth/login.php");
    exit;
}
require_once '../config/koneksi.php';

// Petugas hanya mengelola shelternya sendiri
$sid = (int) ($_SESSION['id_shelter'] ?? 0);
$st = $pdo->prepare("SELECT nama_shelter, lokasi FROM shelter WHERE id_shelter = ?");
$st->execute([$sid]);
$shelter = $st->fetch();
if (!$shelter) {
    echo "<script>alert('Akun petugas Anda belum ditugaskan ke shelter manapun.'); window.location='../auth/login.php?logout=true';</script>";
    exit;
}

/** Data grafik: 'minggu' (7 hari), 'bulan' (30 hari), 'tahun' (12 bulan) */
function bangun_grafik(PDO $pdo, string $mode, int $sid, string $nama_shelter): array
{
    $bln = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    $hr  = ['Min','Sen','Sel','Rab','Kam','Jum','Sab'];
    $keys = [];
    $labels = [];

    if ($mode === 'tahun') {
        $fmt = 'YYYY-MM';
        for ($i = 11; $i >= 0; $i--) {
            $ts = strtotime(date('Y-m-01') . " -$i months");
            $keys[]   = date('Y-m', $ts);
            $labels[] = $bln[date('n', $ts) - 1] . ' ' . date('y', $ts);
        }
        $start   = $keys[0] . '-01';
        $satuan  = 'bulan';
        $rentang = '12 bulan terakhir';
    } else {
        $fmt = 'YYYY-MM-DD';
        $hari = ($mode === 'minggu') ? 7 : 30;
        for ($i = $hari - 1; $i >= 0; $i--) {
            $ts = strtotime("-$i days");
            $keys[]   = date('Y-m-d', $ts);
            $labels[] = ($mode === 'minggu')
                ? $hr[(int) date('w', $ts)] . ' ' . date('j', $ts)
                : date('j', $ts) . ' ' . $bln[date('n', $ts) - 1];
        }
        $start   = $keys[0];
        $satuan  = 'hari';
        $rentang = "$hari hari terakhir";
    }

    $idx   = array_flip($keys);
    $total = array_fill(0, count($keys), 0);
    $tepat = 0;
    $telat = 0;

    $units = [];
    $st = $pdo->prepare("SELECT id_sepeda, kode_qr FROM sepeda WHERE id_shelter = ?");
    $st->execute([$sid]);
    foreach ($st as $r) {
        $units[$r['id_sepeda']] = ['label' => $r['kode_qr'], 'total' => 0];
    }

    $st = $pdo->prepare("SELECT to_char(waktu_mulai, '$fmt') AS b, id_sepeda, COUNT(*) AS total,
            COUNT(*) FILTER (WHERE waktu_kembali <= batas_kembali) AS tepat,
            COUNT(*) FILTER (WHERE waktu_kembali > batas_kembali) AS telat
        FROM peminjaman
        WHERE id_shelter = :sid AND waktu_mulai >= CAST(:start AS date)
        GROUP BY 1, id_sepeda");
    $st->execute(['sid' => $sid, 'start' => $start]);

    foreach ($st as $r) {
        if (!isset($idx[$r['b']])) continue;
        $total[$idx[$r['b']]] += (int) $r['total'];
        $tepat += (int) $r['tepat'];
        $telat += (int) $r['telat'];
        if (isset($units[$r['id_sepeda']])) $units[$r['id_sepeda']]['total'] += (int) $r['total'];
    }

    $units = array_values($units);
    usort($units, fn($a, $b) => strnatcasecmp($a['label'], $b['label']));

    return [
        'labels'  => $labels,
        'satuan'  => $satuan,
        'rentang' => $rentang,
        'total'   => $total,
        'shelter' => [['label' => $nama_shelter, 'data' => $total]],
        'pie'     => ['tepat' => $tepat, 'terlambat' => $telat],
        'sering'  => ['label' => array_column($units, 'label'), 'nilai' => array_column($units, 'total')],
    ];
}

// ---------- Status unit shelter petugas (definisinya sama dengan unit.php) ----------
$st = $pdo->prepare("SELECT COUNT(*) AS total,
        COUNT(*) FILTER (WHERE status = 'Tersedia') AS tersedia,
        COUNT(*) FILTER (WHERE status = 'Dipinjam') AS dipinjam,
        COUNT(*) FILTER (WHERE status = 'Perawatan') AS perawatan
    FROM (
        SELECT CASE
            WHEN EXISTS (SELECT 1 FROM peminjaman p WHERE p.id_sepeda = s.id_sepeda AND p.waktu_kembali IS NULL) THEN 'Dipinjam'
            WHEN s.status_ketersediaan = 'Dipinjam' THEN 'Tersedia'
            ELSE s.status_ketersediaan
        END AS status
        FROM sepeda s WHERE s.id_shelter = ?
    ) u");
$st->execute([$sid]);
$unit = $st->fetch();

// ---------- Tugas petugas ----------
$st = $pdo->prepare("SELECT
        COUNT(*) FILTER (WHERE p.status_peminjaman = 'Menunggu') AS menunggu,
        COUNT(*) FILTER (WHERE p.status_peminjaman IN ('Dipinjam', 'Menunggu Kembali') AND p.batas_kembali < :now) AS terlambat
    FROM peminjaman p
    JOIN sepeda s ON p.id_sepeda = s.id_sepeda
    WHERE p.waktu_kembali IS NULL AND s.id_shelter = :sid");
$st->execute(['now' => date('Y-m-d H:i:s'), 'sid' => $sid]);
$tugas = $st->fetch();

// ---------- Peminjaman aktif ----------
$st = $pdo->prepare("SELECT pm.nama, s.kode_qr, p.batas_kembali
    FROM peminjaman p
    JOIN peminjam pm ON p.id_peminjam = pm.id_peminjam
    JOIN sepeda s ON p.id_sepeda = s.id_sepeda
    WHERE p.waktu_kembali IS NULL AND s.id_shelter = ?
      AND p.status_peminjaman IN ('Dipinjam', 'Menunggu Kembali')
    ORDER BY p.batas_kembali
    LIMIT 5");
$st->execute([$sid]);
$aktif = $st->fetchAll();

// ---------- Ringkasan semua shelter (milik sendiri tampil pertama) ----------
$st = $pdo->prepare("SELECT sh.id_shelter, sh.nama_shelter, sh.lokasi,
        COUNT(u.id_shelter) AS total,
        COUNT(*) FILTER (WHERE u.status = 'Tersedia') AS tersedia
    FROM shelter sh
    LEFT JOIN (
        SELECT s.id_shelter,
               CASE
                   WHEN EXISTS (SELECT 1 FROM peminjaman p WHERE p.id_sepeda = s.id_sepeda AND p.waktu_kembali IS NULL) THEN 'Dipinjam'
                   WHEN s.status_ketersediaan::text = 'Dipinjam' THEN 'Tersedia'
                   ELSE s.status_ketersediaan::text
               END AS status
        FROM sepeda s
    ) u ON u.id_shelter = sh.id_shelter
    GROUP BY sh.id_shelter, sh.nama_shelter, sh.lokasi
    ORDER BY (sh.id_shelter = :sid) DESC, sh.id_shelter");
$st->execute(['sid' => $sid]);
$semua_shelter = $st->fetchAll();

$kartu = [
    ['Menunggu Konfirmasi', $tugas['menunggu'], 'peminjaman.php', 'Proses sekarang'],
    ['Unit Tersedia', $unit['tersedia'], 'unit.php?status=Tersedia', 'Lihat unit tersedia'],
    ['Sedang Dipinjam', $unit['dipinjam'], 'unit.php?status=Dipinjam', 'Termasuk yang belum dikonfirmasi'],
    ['Sedang Perawatan', $unit['perawatan'], 'unit.php?status=Perawatan', 'Lihat unit perawatan'],
    ['Pengembalian Terlambat', $tugas['terlambat'], 'pengembalian.php?status=terlambat', 'Lihat yang terlambat'],
];

$grafik = ['default' => 'bulan'];
foreach (['minggu', 'bulan', 'tahun'] as $m) {
    $grafik[$m] = bangun_grafik($pdo, $m, $sid, $shelter['nama_shelter']);
}
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Dashboard Petugas · GOWES</title>
  <link rel="icon" href="../img/logo.png">
  <link rel="stylesheet" href="../assets/css/fonts.css"><link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css"><link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css"><link rel="stylesheet" href="../assets/css/loader.css">
  <link rel="stylesheet" href="../assets/css/grafik.css?v=<?= @filemtime(__DIR__ . '/../assets/css/grafik.css') ?: time() ?>">
  <style>
    a.stat-link, a.shelter-link { display: block; color: inherit; text-decoration: none !important; transition: transform .15s; }
    a.stat-link:hover, a.shelter-link:hover { transform: translateY(-3px); }
    a.stat-link:focus-visible, a.shelter-link:focus-visible { outline: 3px solid var(--primary); outline-offset: 3px; }
    .go-hint { display: block; margin-top: 6px; font-size: 12px; color: var(--muted); }
    .panel-head .link { text-decoration: none; }
    #tblDash th, #tblDash td { text-align: left; }
    @media (min-width: 1100px) { .stats { grid-template-columns: repeat(5, minmax(0, 1fr)) !important; } }
    @media (max-width: 768px) {
      .main { padding: 16px !important; }
      .stats { grid-template-columns: repeat(2, 1fr); gap: 12px; }
    }
  </style>
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body class="admin" data-peran="petugas">
  <div class="admin-shell">
    <aside class="sidebar">
      <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Buka atau tutup menu">
      <div class="sidebar-header">
        <div>
          <a class="logo" href="dashboard.php"><img src="../img/logo-white.png" alt="GOWES"></a>
          <div class="role">Petugas / Satpam</div>
        </div>
        <label class="hamburger" for="nav-toggle" aria-label="Buka menu"><span></span><span></span><span></span></label>
      </div>
      <nav class="menu" aria-label="Menu Petugas / Satpam">
        <a href="dashboard.php" class="on">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a">
        <div>
          <h1>Dashboard Petugas</h1>
          <p><?= htmlspecialchars($shelter['nama_shelter']) ?> · Senin–Jumat, 08.00–15.30 WIB</p>
        </div>
        <span class="pill">Petugas - Satpam</span>
      </header>

      <section class="stats">
        <?php foreach ($kartu as [$judul, $nilai, $link, $ket]): ?>
          <a class="stat stat-link" href="<?= $link ?>">
            <div class="k"><?= $judul ?></div>
            <div class="v" style="color:var(--primary)"><?= (int) $nilai ?></div>
            <span class="go-hint"><?= $ket ?></span>
          </a>
        <?php endforeach; ?>
      </section>

      <section class="grid-2">
        <?php foreach ($semua_shelter as $sh):
              $milik_sendiri = ((int) $sh['id_shelter'] === $sid);
              $href = $milik_sendiri ? 'unit.php' : 'unit.php?shelter=' . (int) $sh['id_shelter'];
        ?>
          <a class="shelter-card shelter-link" href="<?= $href ?>">
            <h3><?= htmlspecialchars($sh['nama_shelter']) ?><?= $milik_sendiri ? ' (Shelter Anda)' : '' ?></h3>
            <p><?= htmlspecialchars($sh['lokasi']) ?></p>
            <b><?= (int) $sh['tersedia'] ?> dari <?= (int) $sh['total'] ?> unit tersedia</b>
            <span class="go-hint"><?= $milik_sendiri ? 'Lihat unit di shelter ini' : 'Lihat unit (hanya lihat)' ?></span>
          </a>
        <?php endforeach; ?>
      </section>

      <section class="panel">
        <div class="panel-head"><h2>Peminjaman Aktif</h2><a class="link" href="pengembalian.php">Lihat semua</a></div>
        <div class="table-wrap">
          <table class="tbl" id="tblDash">
            <thead><tr><th>Nama</th><th>Unit</th><th>Batas Kembali</th><th>Status</th></tr></thead>
            <tbody>
              <?php foreach ($aktif as $row): $batas = strtotime($row['batas_kembali']); ?>
                <tr data-batas="<?= $batas ?>">
                  <td><?= htmlspecialchars($row['nama']) ?></td>
                  <td><b><?= htmlspecialchars($row['kode_qr']) ?></b></td>
                  <td><?= date('H.i', $batas) ?> WIB</td>
                  <td class="col-status"></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$aktif): ?>
                <tr><td colspan="4" style="text-align:center; color:var(--muted); padding:24px;">Tidak ada peminjaman aktif saat ini.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel stat-panel">
        <div class="stat-head">
          <div>
            <h2>Statistik Peminjaman</h2>
            <p>Ringkasan peminjaman di <?= htmlspecialchars($shelter['nama_shelter']) ?>.</p>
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
          <div class="kpi"><div class="kk">Puncak tertinggi</div><div class="kv" id="kpiPuncak">-</div><div class="ks" id="kpiPuncakS">&nbsp;</div></div>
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
            <h3>Peminjaman Shelter</h3>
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

  <div class="modal-overlay" id="logoutModal">
    <div class="modal-content">
      <h2>Konfirmasi Keluar</h2>
      <p>Apakah Anda yakin ingin keluar dari akun ini?</p>
      <div class="modal-actions">
        <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
        <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
      </div>
    </div>
  </div>

  <script>window.GRAFIK_DATA = <?= json_encode($grafik, JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
  <script src="../assets/js/grafik.js?v=<?= @filemtime(__DIR__ . '/../assets/js/grafik.js') ?: time() ?>"></script>
  <script src="../assets/js/common.js"></script>
  <script src="../assets/js/logout-modal.js"></script>
  <script src="../assets/js/loader.js"></script>
  <script>
    function perbaruiStatus() {
      const now = Math.floor(Date.now() / 1000);
      document.querySelectorAll('#tblDash tr[data-batas]').forEach(tr => {
        const sisa = tr.dataset.batas - now;
        const [kelas, teks] = sisa < 0 ? ['chip-bad', 'Terlambat']
          : sisa <= 300 ? ['chip-warn', 'Mendekati batas'] : ['chip-ok', 'Aktif'];
        tr.querySelector('.col-status').innerHTML = `<span class="chip ${kelas}">${teks}</span>`;
      });
    }
    perbaruiStatus();
    setInterval(perbaruiStatus, 1000);

    setInterval(() => {
      if (!document.querySelector('.modal-overlay.active')) location.reload();
    }, 30000);
  </script>
</body>
</html>