<?php
/**
 * db.php — RDS PostgreSQL · Low-latency connection
 * ===================================================
 * Strategi:
 *   - Koneksi dibuat SEKALI per PHP-FPM worker, tidak ada SELECT 1 ping.
 *     PHP-FPM reset static tiap akhir request → ping tidak pernah berguna
 *     di PHP-FPM standard, hanya overhead tambahan ~1ms per call.
 *   - connect_timeout 3s (lebih agresif dari default 5s) — EC2 ↔ RDS
 *     dalam satu VPC/AZ biasanya konek < 5ms, gagal > 3s berarti ada masalah.
 *   - options='-c statement_timeout=30000' di DSN → server-side guard,
 *     query > 30 detik dibunuh otomatis oleh Postgres (bukan PHP).
 *   - EMULATE_PREPARES=false → driver kirim query ke server untuk parse
 *     & binding langsung, lebih aman & tidak ada overhead emulasi.
 *   - Prepared statement cache (static array) — PDO::prepare() overhead
 *     ~0.05ms per call di lokal, tapi di VPC (RDS) bisa 1–3ms karena
 *     round-trip. Cache menghilangkan duplikat prepare untuk query sama.
 *
 * ENV:
 *   DB_HOST  — RDS endpoint
 *   DB_PORT  — default 5432
 *   DB_NAME  — nama database
 *   DB_USER  — username
 *   DB_PASS  — password
 */

define('DB_HOST', getenv('DB_HOST') ?: 'your-rds-endpoint.rds.amazonaws.com');
define('DB_PORT', getenv('DB_PORT') ?: '5432');
define('DB_NAME', getenv('DB_NAME') ?: 'personnahr');
define('DB_USER', getenv('DB_USER') ?: 'postgres');
define('DB_PASS', getenv('DB_PASS') ?: 'your_password');

/**
 * Buat koneksi PDO dengan tuning optimal untuk RDS di VPC yang sama.
 * Tidak dipanggil langsung — pakai db() atau dbp().
 */
function _dbConnect(): PDO
{
    // options=-c... dikirim sebagai startup parameter PostgreSQL
    // statement_timeout: 30 detik — bunuh query runaway di sisi server
    // application_name: visible di pg_stat_activity untuk debugging
    $dsn = sprintf(
        "pgsql:host=%s;port=%s;dbname=%s;options='-c statement_timeout=30000 -c application_name=personnahr'",
        DB_HOST, DB_PORT, DB_NAME
    );

    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,   // native prepared statement
        PDO::ATTR_TIMEOUT            => 3,        // connect timeout: 3s cukup untuk VPC sama AZ
    ]);

    return $pdo;
}

/**
 * Singleton PDO per PHP-FPM request.
 *
 * Tidak ada SELECT 1 ping — di PHP-FPM standar, static $pdo di-reset
 * tiap akhir request sehingga ping tidak pernah relevan dan hanya membuang
 * 1–3ms round-trip ke RDS. Reconnect otomatis hanya saat exception nyata.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    try {
        $pdo = _dbConnect();
    } catch (PDOException $e) {
        http_response_code(500);
        die(json_encode(['error' => 'Database connection failed: ' . $e->getMessage()]));
    }
    return $pdo;
}

/**
 * Prepared statement dengan cache per-request.
 *
 * Problem: PDO::prepare() meski untuk query yang sama tetap kirim
 * round-trip ke RDS (~1–3ms per call via VPC). Untuk action 'list'
 * yang bisa di-call berulang (reload, pagination), cache ini
 * menghilangkan duplicate prepare overhead.
 *
 * Penggunaan:
 *   $stmt = dbp("SELECT * FROM employees WHERE id = :id");
 *   $stmt->execute([':id' => $id]);
 *   $row  = $stmt->fetch();
 *
 * Note: jangan gunakan dbp() untuk query dinamis (WHERE clause berbeda-beda),
 * gunakan db()->prepare() biasa untuk query yang tidak berulang.
 */
function dbp(string $sql): PDOStatement
{
    static $cache = [];
    $key = md5($sql);                   // md5 cukup — bukan keamanan, hanya key
    if (!isset($cache[$key])) {
        $cache[$key] = db()->prepare($sql);
    }
    return $cache[$key];
}
