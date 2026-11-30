<?php
$host   = getenv('DB_HOST') ?: 'aws-1-ap-northeast-1.pooler.supabase.com';
$port   = getenv('DB_PORT') ?: '5432';
$dbname = getenv('DB_NAME') ?: 'postgres';
$user   = getenv('DB_USER') ?: 'postgres.tksthsjgupcsdepftqab';
$pass   = getenv('DB_PASS') ?: 'Gowes133122';

$dsn = "pgsql:host=$host;port=$port;dbname=$dbname;sslmode=require";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
    date_default_timezone_set('Asia/Jakarta');
    $pdo->exec("SET TIME ZONE 'Asia/Jakarta'");
} catch (\PDOException $e) {
    die("Koneksi database gagal: " . $e->getMessage());
}
?>
