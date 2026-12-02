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
$filter_tgl  = isset($_GET['tanggal']) ? trim($_GET['tanggal']) : '';

// Validasi format tanggal (YYYY-MM-DD)
$tgl_obj = DateTime::createFromFormat('Y-m-d', $filter_tgl);
if (!$tgl_obj || $tgl_obj->format('Y-m-d') !== $filter_tgl) {
    $filter_tgl = '';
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
if ($filter_tgl !== '') {
    $where_clauses[] = "p.waktu_mulai >= :tgl_a AND p.waktu_mulai < :tgl_b";
    $params['tgl_a'] = $filter_tgl . ' 00:00:00';
    $params['tgl_b'] = date('Y-m-d', strtotime($filter_tgl . ' +1 day')) . ' 00:00:00';
}

$where_sql = implode(" AND ", $where_clauses);
// Menambahkan pm.jurusan ke dalam query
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

$ada_filter = ($search !== '' || $filter_unit !== '' || $filter_tgl !== '');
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
    <style>
        .qr-tag { background: #e0e7ff; color: #4338ca; padding: 4px 10px; border-radius: 6px; font-weight: 700; font-size: 12px; display: inline-block; }
        .time-normal { color: #4f46e5; font-weight: 600; }
        .time-late { color: #dc2626; font-weight: 600; font-size: 12px; }
        .time-waiting { color: #64748b; font-style: italic; font-size: 12px; }
        .action-group { display: flex; flex-direction: row; gap: 6px; justify-content: center; align-items: center; }
        .action-group form { margin: 0; }
        .btn-action { padding: 6px 12px; border-radius: 8px; font-size: 12px; font-weight: 600; text-decoration: none; border: none; cursor: pointer; white-space: nowrap; transition: 0.2s; }
        .btn-primary { background: var(--primary); color: white; }
        .btn-primary:hover { filter: brightness(1.08); }
        .btn-detail { background: #f1f5f9; color: #475569; border: 1px solid #e2e8f0; }
        .btn-detail:hover { background: #e2e8f0; }
        .btn-disabled { background: #f1f5f9; color: #94a3b8; border: 1px solid #e2e8f0; cursor: not-allowed; pointer-events: none; }

        /* Tombol ikon filter (unit & tanggal) */
        .tools-right { display: flex; align-items: center; gap: 8px; }
        .pop-wrap { position: relative; }
        .icon-btn { width: 32px; height: 32px; border-radius: 50%; border: 1.5px solid var(--primary); background: #fff; color: var(--primary); display: inline-flex; align-items: center; justify-content: center; cursor: pointer; padding: 0; transition: 0.2s; }
        .icon-btn:hover, .icon-btn.active { background: var(--primary); color: #fff; }
        .icon-btn svg { width: 16px; height: 16px; }
        .pop { display: none; position: absolute; top: calc(100% + 8px); right: 0; z-index: 50; min-width: 210px; background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 12px; box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.15); }
        .pop.open { display: block; }
        .pop label { display: block; font-size: 12px; font-weight: 600; color: #475569; margin-bottom: 6px; }
        .pop select, .pop input[type="date"] { width: 100%; height: 36px; border: 1px solid #e2e8f0; border-radius: 8px; padding: 0 10px; font-size: 13px; background: #fff; }
        .reset-link { font-size: 12px; font-weight: 600; color: #dc2626; text-decoration: none; white-space: nowrap; }

        /* Modal detail */
        .detail-list { text-align: left; margin: 0 0 20px; display: grid; grid-template-columns: 130px 1fr; gap: 8px 12px; font-size: 14px; }
        .detail-list dt { color: #64748b; }
        .detail-list dd { margin: 0; color: #1e293b; font-weight: 600; word-break: break-word; }

        /* ========================================= */
        /* RESPONSIVE MOBILE                         */
        /* ========================================= */
        @media (max-width: 768px) {
            .main { padding: 16px !important; }
            .topbar-a { flex-direction: column; align-items: flex-start; gap: 10px; }
            .topbar-a h1 { font-size: 22px; line-height: 1.25; }
            .panel { padding: 16px; margin-top: 16px; }
            .panel-head-tools { flex-direction: column; align-items: stretch; gap: 12px; }
            .tools-right { width: 100%; }
            .panel-head-tools .input-wrapper { flex: 1; width: auto; height: 42px; }
            .panel-head-tools .inp-cari { flex: 1; min-width: 0; font-size: 14px; }
            .panel-head-tools .btn-cari { height: 100%; padding: 0 18px; }
            .pop { right: auto; left: 0; }
            .tbl { min-width: 860px; }
            .detail-list { grid-template-columns: 110px 1fr; }
        }
    </style>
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
                <label class="hamburger" for="nav-toggle" aria-label="Buka menu">
                    <span></span><span></span><span></span>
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

        <main class="main">
            <header class="topbar-a">
                <div>
                    <h1>Pengembalian</h1>
                    <p>Verifikasi bukti digital dan konfirmasi pengembalian</p>
                </div>
                <span class="pill"><?= $is_admin ? 'Admin' : 'Petugas - ' . htmlspecialchars($nama_shelter_petugas) ?></span>
            </header>

            <!-- PANEL CARI & FILTER -->
            <section class="panel">
                <div class="panel-head-tools" style="margin-bottom: 0;">
                    <h2>Verifikasi Bukti</h2>

                    <div class="tools-right">
                        <?php if ($ada_filter): ?>
                            <a href="pengembalian.php" class="reset-link">Reset</a>
                        <?php endif; ?>

                        <!-- Filter unit -->
                        <div class="pop-wrap">
                            <button type="button" class="icon-btn<?= $filter_unit !== '' ? ' active' : '' ?>" onclick="togglePop(event, 'popUnit')" title="Filter unit" aria-label="Filter unit">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="4" y1="6" x2="20" y2="6"></line><line x1="7" y1="12" x2="17" y2="12"></line><line x1="10" y1="18" x2="14" y2="18"></line></svg>
                            </button>
                            <div class="pop" id="popUnit">
                                <label for="f-unit">Unit Go-bike</label>
                                <select id="f-unit" name="unit" form="searchForm" onchange="this.form.submit()">
                                    <option value="">Semua unit</option>
                                    <?php foreach ($daftar_unit as $u): ?>
                                        <option value="<?= htmlspecialchars($u) ?>" <?= $u === $filter_unit ? 'selected' : '' ?>><?= htmlspecialchars($u) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <!-- Filter tanggal -->
                        <div class="pop-wrap">
                            <button type="button" class="icon-btn<?= $filter_tgl !== '' ? ' active' : '' ?>" onclick="togglePop(event, 'popTgl')" title="Filter tanggal" aria-label="Filter tanggal">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
                            </button>
                            <div class="pop" id="popTgl">
                                <label for="f-tgl">Tanggal Peminjaman</label>
                                <input type="date" id="f-tgl" name="tanggal" form="searchForm" value="<?= htmlspecialchars($filter_tgl) ?>" onchange="this.form.submit()">
                            </div>
                        </div>

                        <form method="GET" action="" class="input-wrapper" id="searchForm">
                            <input type="search" name="cari" class="inp-cari" placeholder="Cari NIM / Nama / Unit" value="<?= htmlspecialchars($search) ?>">
                            <button type="submit" class="btn-cari">Cari</button>
                        </form>
                    </div>
                </div>
            </section>

            <!-- PANEL TABEL -->
            <section class="panel">
                <div class="panel-head"><h2>Pengembalian</h2></div>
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
                                        $sisa_waktu_text = '<span class="time-late">Lewat ' . sprintf("%d:%02d:%02d", floor($diff / 3600), floor(($diff % 3600) / 60), $diff % 60) . '</span>';
                                        $chip_class = 'chip-bad';
                                        $chip_text  = 'Terlambat';
                                    } else {
                                        $sisa_waktu_text = '<span class="countdown time-normal" data-target="' . date('Y-m-d\TH:i:s', $batas_time) . '">...</span>';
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
                                    ?>
                                    <tr>
                                        <td style="font-weight: 600;"><?= htmlspecialchars($row['nama']) ?></td>
                                        <td><span class="qr-tag"><?= htmlspecialchars($row['kode_qr']) ?></span></td>
                                        <td><?= $jam_batas ?></td>
                                        <td><?= $sisa_waktu_text ?></td>
                                        <td><span class="chip <?= $chip_class ?>"><?= $chip_text ?></span></td>
                                        <td>
                                            <div class="action-group">
                                                <?php if (!$is_admin): ?>
                                                    <form method="POST" action="" onsubmit="return confirm('ACC pengembalian sepeda ini?')">
                                                        <input type="hidden" name="konfirmasi_kembali" value="<?= (int) $row['id_peminjaman'] ?>">
                                                        <button type="submit" class="btn-action btn-primary">Konfirmasi Kembali</button>
                                                    </form>
                                                <?php else: ?>
                                                    <span class="btn-action btn-disabled">Konfirmasi Kembali</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="action-group">
                                                <!-- Menambahkan data-jurusan -->
                                                <button type="button" class="btn-action btn-detail"
                                                    data-nama="<?= htmlspecialchars($row['nama']) ?>"
                                                    data-nim="<?= htmlspecialchars($row['no_identitas']) ?>"
                                                    data-telp="<?= htmlspecialchars($row['no_telp'] ?: '-') ?>"
                                                    data-jurusan="<?= htmlspecialchars($row['jurusan'] ?: '-') ?>"
                                                    data-unit="<?= htmlspecialchars($row['kode_qr']) ?>"
                                                    data-shelter="<?= htmlspecialchars($row['nama_shelter']) ?>"
                                                    data-mulai="<?= date('d/m/Y H.i', strtotime($row['waktu_mulai'])) ?>"
                                                    data-batas="<?= date('d/m/Y H.i', $batas_time) ?>"
                                                    data-durasi="<?= (int) $row['durasi_pinjam'] ?> jam"
                                                    data-status="<?= htmlspecialchars($chip_text) ?>"
                                                    onclick="openDetailModal(this)">Detail</button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="7" style="text-align: center; padding: 36px; color: var(--muted);">Tidak ada sepeda yang sedang dipinjam / menunggu pengembalian.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
    </div>

    <!-- MODAL DETAIL -->
    <div class="modal-overlay" id="detailModal">
        <div class="modal-content">
            <h2>Detail Peminjaman</h2>
            <dl class="detail-list">
                <dt>Nama</dt><dd id="d-nama"></dd>
                <dt>No. Identitas</dt><dd id="d-nim"></dd>
                <dt>No. Telp</dt><dd id="d-telp"></dd>
                <!-- Menambahkan elemen untuk Jurusan -->
                <dt>Jurusan</dt><dd id="d-jurusan"></dd>
                <dt>Unit</dt><dd id="d-unit"></dd>
                <dt>Shelter</dt><dd id="d-shelter"></dd>
                <dt>Waktu mulai</dt><dd id="d-mulai"></dd>
                <dt>Batas kembali</dt><dd id="d-batas"></dd>
                <dt>Durasi</dt><dd id="d-durasi"></dd>
                <dt>Status</dt><dd id="d-status"></dd>
            </dl>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeDetailModal()">Tutup</button>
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

    <script src="../assets/js/countdown.js"></script>
    <script>
        function openLogoutModal() {
            document.getElementById('logoutModal').classList.add('active');
        }
        function closeLogoutModal() {
            document.getElementById('logoutModal').classList.remove('active');
        }
        function openDetailModal(btn) {
            // Menambahkan 'jurusan' ke dalam array iterasi
            ['nama', 'nim', 'telp', 'jurusan', 'unit', 'shelter', 'mulai', 'batas', 'durasi', 'status'].forEach(function (k) {
                document.getElementById('d-' + k).textContent = btn.dataset[k];
            });
            document.getElementById('detailModal').classList.add('active');
        }
        function closeDetailModal() {
            document.getElementById('detailModal').classList.remove('active');
        }

        // Popover filter unit / tanggal
        function togglePop(e, id) {
            e.stopPropagation();
            var el = document.getElementById(id);
            var open = el.classList.contains('open');
            document.querySelectorAll('.pop.open').forEach(function (p) { p.classList.remove('open'); });
            if (!open) el.classList.add('open');
        }
        document.addEventListener('click', function (e) {
            if (!e.target.closest('.pop')) {
                document.querySelectorAll('.pop.open').forEach(function (p) { p.classList.remove('open'); });
            }
        });

        // Auto-refresh tiap 15 detik, kecuali saat popup/filter sedang dipakai
        setInterval(function () {
            var tag = document.activeElement ? document.activeElement.tagName : '';
            var sibuk = document.querySelector('.modal-overlay.active, .pop.open')
                || tag === 'INPUT' || tag === 'SELECT';
            if (!sibuk) location.reload();
        }, 15000);
    </script>
</body>
</html>