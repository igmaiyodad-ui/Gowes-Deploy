<?php
// 1. Timezone PHP diset paling awal, di luar try/catch
date_default_timezone_set('Asia/Jakarta');

$host   = getenv('DB_HOST') ?: 'aws-1-ap-northeast-1.pooler.supabase.com';
$port   = getenv('DB_PORT') ?: '5432';   // 5432 = session mode (SET TIME ZONE tetap berlaku)
$dbname = getenv('DB_NAME') ?: 'postgres';
$user   = getenv('DB_USER') ?: 'postgres.tksthsjgupcsdepftqab';
$pass   = getenv('DB_PASS') ?: 'Gowes133122';

if ($pass === false || $pass === '') {
    die("DB_PASS belum diset di environment.");
}

$dsn = "pgsql:host=$host;port=$port;dbname=$dbname;sslmode=require";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);

    // 2. Set timezone sesi PostgreSQL tepat setelah konek
    $pdo->exec("SET TIME ZONE 'Asia/Jakarta'");
    
    // 3. Verifikasi, kalau gagal hentikan supaya tidak menyimpan waktu yang salah
    $tz = $pdo->query("SHOW TIME ZONE")->fetchColumn();
    if ($tz !== 'Asia/Jakarta') {
        throw new RuntimeException("Timezone DB tidak sesuai: $tz");
    }
} catch (Throwable $e) {
    error_log("DB error: " . $e->getMessage());
    die("Koneksi database gagal.");
}