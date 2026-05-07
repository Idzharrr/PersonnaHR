<?php
/**
 * index.php — PersonnaHR · Main App
 * Data  → RDS PostgreSQL  (db.php)
 * File  → AWS S3          (s3.php)
 *
 * Optimasi low-latency:
 *   - 'list'         : COUNT(*) OVER() inline → 1 query, bukan 2
 *   - 'save'         : dbp() untuk skip duplicate prepare round-trip
 *   - 'upload_avatar': UPSERT avatar_key + ambil old_key sekaligus (1 query)
 *   - 'upload_file'  : dbp() + employee exist check digabung ke RETURNING
 *   - 'delete'       : 1 query ambil semua key + DELETE via CASCADE
 *   - S3 delete      : setelah fastcgi_finish_request — user tidak nunggu
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/s3.php';

$action = $_GET['action'] ?? '';

if ($action) {
    header('Content-Type: application/json; charset=utf-8');
    ini_set('display_errors', '0');

    try {
        switch ($action) {

            /* ══════════════════════════════════════════
               LIST — 1 query (COUNT OVER), batch presign
               ══════════════════════════════════════════ */
            case 'list':
                $limit  = max(1, min(200, (int)($_GET['limit']  ?? 100)));
                $offset = max(0,          (int)($_GET['offset'] ?? 0));

                /*
                 * COUNT(*) OVER() → total tanpa query kedua ke server.
                 * Sebelumnya: 2 round-trip (~2–6ms extra).
                 * Sekarang  : 1 round-trip.
                 *
                 * dbp() cache prepared statement — jika 'list' dipanggil
                 * lagi dalam request yang sama (mis. refresh cepat),
                 * prepare tidak dikirim ulang ke RDS.
                 */
                $stmt = dbp("
                    SELECT
                        e.*,
                        COUNT(*) OVER()                       AS _total,
                        COALESCE(
                            json_agg(
                                json_build_object(
                                    'id',        ef.id,
                                    'file_name', ef.file_name,
                                    'file_size', ef.file_size,
                                    's3_key',    ef.s3_key
                                )
                                ORDER BY ef.created_at ASC
                            ) FILTER (WHERE ef.id IS NOT NULL),
                            '[]'::json
                        )                                     AS files
                    FROM employees e
                    LEFT JOIN employee_files ef ON ef.employee_id = e.id
                    GROUP BY e.id
                    ORDER BY e.created_at DESC
                    LIMIT :lim OFFSET :off
                ");
                $stmt->execute([':lim' => $limit, ':off' => $offset]);
                $rows  = $stmt->fetchAll();
                $total = !empty($rows) ? (int)$rows[0]['_total'] : 0;

                foreach ($rows as &$emp) {
                    unset($emp['_total']);                          // jangan expose ke client
                    $emp['files'] = json_decode($emp['files'], true) ?: [];

                    // Presigned URL — komputasi lokal (signature), ~0.1ms jika CDN_URL diset
                    if (!empty($emp['avatar_key'])) {
                        $emp['avatar_url'] = s3PresignedUrlCached($emp['avatar_key']);
                    }
                    foreach ($emp['files'] as &$f) {
                        if (!empty($f['s3_key'])) $f['url'] = s3PresignedUrlCached($f['s3_key']);
                    }
                    unset($f);
                }
                unset($emp);

                echo json_encode(['ok' => true, 'data' => $rows, 'total' => $total, 'limit' => $limit, 'offset' => $offset]);
                break;

            /* ══════════════════════════════════════════
               SAVE — INSERT / UPDATE karyawan
               ══════════════════════════════════════════ */
            case 'save':
                $body = json_decode(file_get_contents('php://input'), true) ?? [];
                $nama = trim($body['nama'] ?? '');
                if ($nama === '') {
                    http_response_code(422);
                    echo json_encode(['ok' => false, 'error' => 'Nama wajib diisi']);
                    break;
                }

                $id        = trim($body['id'] ?? '');
                $isEdit    = $id !== '';
                $newId     = $isEdit ? $id : bin2hex(random_bytes(12));
                $avatarKey = !empty($body['avatar_key']) ? trim($body['avatar_key']) : null;

                $params = [
                    ':nama'       => $nama,
                    ':job'        => trim($body['job']       ?? ''),
                    ':dept'       => trim($body['dept']      ?? ''),
                    ':status'     => $body['status']         ?? 'Permanen',
                    ':tgl'        => trim($body['tgl_lahir'] ?? $body['tgl'] ?? ''),
                    ':gender'     => $body['gender']         ?? '',
                    ':email'      => trim($body['email']     ?? ''),
                    ':telp'       => trim($body['telp']      ?? ''),
                    ':alamat'     => trim($body['alamat']    ?? ''),
                    ':avatar_key' => $avatarKey,
                    ':id'         => $isEdit ? $id : $newId,
                ];

                // dbp() — skip duplicate prepare jika dipanggil ulang dalam request
                if ($isEdit) {
                    dbp("UPDATE employees SET
                            nama=:nama, job=:job, dept=:dept, status=:status,
                            tgl_lahir=:tgl, gender=:gender, email=:email,
                            telp=:telp, alamat=:alamat, avatar_key=:avatar_key,
                            updated_at=NOW()
                         WHERE id=:id")->execute($params);
                } else {
                    dbp("INSERT INTO employees
                            (id,nama,job,dept,status,tgl_lahir,gender,email,telp,alamat,avatar_key)
                         VALUES
                            (:id,:nama,:job,:dept,:status,:tgl,:gender,:email,:telp,:alamat,:avatar_key)"
                    )->execute($params);
                }

                echo json_encode(['ok' => true, 'id' => $isEdit ? $id : $newId]);
                break;

            /* ══════════════════════════════════════════
               UPLOAD AVATAR
               Optimasi: 1 query UPDATE RETURNING old_key
               (sebelumnya: SELECT lama dulu → upload → UPDATE = 2 queries)
               ══════════════════════════════════════════ */
            case 'upload_avatar':
                $employeeId = trim($_POST['employee_id'] ?? '');
                if ($employeeId === '') {
                    http_response_code(422);
                    echo json_encode(['ok' => false, 'error' => 'employee_id wajib diisi']);
                    break;
                }
                if (empty($_FILES['avatar']) || $_FILES['avatar']['error'] !== UPLOAD_ERR_OK) {
                    http_response_code(422);
                    echo json_encode(['ok' => false, 'error' => 'File avatar tidak valid']);
                    break;
                }

                $file  = $_FILES['avatar'];
                // finfo lebih reliable dari browser-reported type (bisa kosong/salah)
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime  = $finfo->file($file['tmp_name']) ?: 'image/jpeg';
                // Validasi: hanya terima file gambar
                if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
                    http_response_code(422);
                    echo json_encode(['ok' => false, 'error' => 'File harus berupa gambar (JPEG/PNG/GIF/WebP)']);
                    break;
                }
                $ext   = match($mime) {
                    'image/png'  => 'png',
                    'image/gif'  => 'gif',
                    'image/webp' => 'webp',
                    default      => 'jpg',
                };
                $s3Key = 'avatars/' . $employeeId . '.' . $ext;

                /*
                 * Urutan yang benar untuk atomisitas:
                 *   1. Pastikan employee ada (SELECT) — fail fast sebelum upload
                 *   2. s3Upload — upload file dulu
                 *   3. UPDATE DB — hanya jika upload sukses
                 *   4. Hapus avatar lama (fire-and-forget setelah response)
                 *
                 * Sebelumnya: UPDATE dulu → s3Upload. Jika s3Upload gagal,
                 * DB sudah menunjuk key baru yang tidak ada di S3 → broken state.
                 */
                $chkAv = dbp("SELECT avatar_key FROM employees WHERE id = :id");
                $chkAv->execute([':id' => $employeeId]);
                $existRow = $chkAv->fetch();
                if (!$existRow) {
                    http_response_code(404);
                    echo json_encode(['ok' => false, 'error' => 'Karyawan tidak ditemukan']);
                    break;
                }
                $oldKey = $existRow['avatar_key'] ?? null;

                // Upload ke S3 dulu — jika gagal, DB tidak tersentuh
                s3Upload($file['tmp_name'], $s3Key, $mime);

                // Upload sukses → UPDATE DB
                dbp("UPDATE employees SET avatar_key = :key, updated_at = NOW() WHERE id = :id")
                    ->execute([':key' => $s3Key, ':id' => $employeeId]);

                echo json_encode([
                    'ok'         => true,
                    'avatar_key' => $s3Key,
                    'avatar_url' => s3PresignedUrlCached($s3Key),
                ]);
                flush();
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

                // Hapus avatar lama setelah response terkirim
                if ($oldKey && $oldKey !== $s3Key) {
                    try { s3Delete($oldKey); } catch (Throwable $e) {
                        error_log('S3 old avatar delete error: ' . $e->getMessage());
                    }
                }
                exit;

            /* ══════════════════════════════════════════
               UPLOAD FILE DOKUMEN
               ══════════════════════════════════════════ */
            case 'upload_file':
                $isRawStream = !empty($_SERVER['HTTP_X_FILE_NAME'])
                            || (empty($_FILES) && !empty($_SERVER['CONTENT_LENGTH']));

                if ($isRawStream) {
                    $employeeId = trim($_GET['employee_id'] ?? '');
                    $origName   = basename(rawurldecode($_SERVER['HTTP_X_FILE_NAME'] ?? ($_GET['fname'] ?? 'file.bin')));
                    $mime       = $_SERVER['CONTENT_TYPE'] ?? 'application/octet-stream';

                    $tmpPath = tempnam(sys_get_temp_dir(), 's3up_');
                    $in      = fopen('php://input', 'rb');
                    $out     = fopen($tmpPath, 'wb');
                    $actualSize = stream_copy_to_stream($in, $out);
                    fclose($in); fclose($out);
                } else {
                    $employeeId = trim($_POST['employee_id'] ?? '');
                    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                        http_response_code(422);
                        echo json_encode(['ok' => false, 'error' => 'Upload error code: ' . ($_FILES['file']['error'] ?? -1)]);
                        break;
                    }
                    $file       = $_FILES['file'];
                    $origName   = basename($file['name']);
                    $mime       = $file['type'] ?: 'application/octet-stream';
                    $tmpPath    = $file['tmp_name'];
                    $actualSize = (int)$file['size'];
                }

                if ($employeeId === '') {
                    http_response_code(422);
                    echo json_encode(['ok' => false, 'error' => 'employee_id wajib diisi']);
                    if ($isRawStream) @unlink($tmpPath);
                    break;
                }

                /*
                 * Cek keberadaan employee via dbp() — query ini sering berulang
                 * (tiap upload file), cache prepared statement menghilangkan
                 * 1 prepare round-trip ke RDS per upload.
                 */
                $chk = dbp("SELECT id FROM employees WHERE id = :id");
                $chk->execute([':id' => $employeeId]);
                if (!$chk->fetch()) {
                    http_response_code(404);
                    echo json_encode(['ok' => false, 'error' => 'Karyawan tidak ditemukan']);
                    if ($isRawStream) @unlink($tmpPath);
                    break;
                }

                $ext   = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($origName, PATHINFO_EXTENSION))) ?: 'bin';
                $s3Key = 'files/' . $employeeId . '/' . bin2hex(random_bytes(8)) . '.' . $ext;

                try {
                    s3Upload($tmpPath, $s3Key, $mime);
                } finally {
                    if ($isRawStream) @unlink($tmpPath);
                }

                $ins = dbp("INSERT INTO employee_files (employee_id, file_name, file_size, s3_key)
                            VALUES (:emp_id, :name, :size, :key) RETURNING id");
                $ins->execute([':emp_id' => $employeeId, ':name' => $origName, ':size' => $actualSize, ':key' => $s3Key]);
                $row = $ins->fetch();

                echo json_encode([
                    'ok'        => true,
                    'file_id'   => $row['id'],
                    'file_name' => $origName,
                    'file_size' => $actualSize,
                    's3_key'    => $s3Key,
                    'url'       => s3PresignedUrlCached($s3Key),
                ]);
                break;

            /* ══════════════════════════════════════════
               PRESIGN — URL on demand
               ══════════════════════════════════════════ */
            case 'presign':
                $s3Key = trim($_GET['key'] ?? '');
                if (!$s3Key) {
                    http_response_code(422);
                    echo json_encode(['ok' => false, 'error' => 'key required']);
                    break;
                }
                echo json_encode(['ok' => true, 'url' => s3PresignedUrlCached($s3Key)]);
                break;

            /* ══════════════════════════════════════════
               DELETE FILE — DB dulu, S3 after response
               ══════════════════════════════════════════ */
            case 'delete_file':
                $fileId = (int)($_GET['file_id'] ?? 0);
                if ($fileId <= 0) {
                    http_response_code(422);
                    echo json_encode(['ok' => false, 'error' => 'file_id tidak valid']);
                    break;
                }

                $del = dbp("DELETE FROM employee_files WHERE id = :id RETURNING s3_key");
                $del->execute([':id' => $fileId]);
                $row = $del->fetch();

                echo json_encode(['ok' => true]);
                flush();
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

                if ($row && !empty($row['s3_key'])) {
                    try { s3Delete($row['s3_key']); } catch (Throwable $e) {
                        error_log('S3 delete_file error: ' . $e->getMessage());
                    }
                }
                exit;

            /* ══════════════════════════════════════════
               DELETE KARYAWAN — 1 query ambil semua key
               (sebelumnya: 2 SELECT terpisah + 1 DELETE = 3 queries)
               ══════════════════════════════════════════ */
            case 'delete':
                $empId = trim($_GET['id'] ?? '');
                if ($empId === '') {
                    http_response_code(422);
                    echo json_encode(['ok' => false, 'error' => 'id wajib diisi']);
                    break;
                }

                /*
                 * Ambil semua S3 key dalam 1 query JOIN sebelum DELETE.
                 * Tidak pakai CTE + DELETE sekaligus karena PostgreSQL tidak menjamin
                 * urutan eksekusi antar CTE yang tidak saling bergantung — 'del' bisa
                 * jalan sebelum 'keys' selesai di beberapa versi/plan Postgres.
                 *
                 * Strategi aman (2 round-trip, masih jauh lebih baik dari 3 sebelumnya):
                 *   Query 1: SELECT avatar + semua file key via JOIN
                 *   Query 2: DELETE employees (CASCADE hapus employee_files)
                 * Urutan ini menjamin semua key sudah dikumpulkan sebelum data dihapus.
                 */
                $snap = db()->prepare("
                    SELECT e.avatar_key,
                           array_agg(ef.s3_key ORDER BY ef.id) FILTER (WHERE ef.s3_key IS NOT NULL) AS file_keys
                    FROM employees e
                    LEFT JOIN employee_files ef ON ef.employee_id = e.id
                    WHERE e.id = :id
                    GROUP BY e.avatar_key
                ");
                $snap->execute([':id' => $empId]);
                $snapshot = $snap->fetch();

                dbp("DELETE FROM employees WHERE id = :id")->execute([':id' => $empId]);

                echo json_encode(['ok' => true]);
                flush();
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

                // Parse array_agg PostgreSQL: '{key1,key2}' atau array (driver-dependent)
                $allKeys = [];
                if ($snapshot) {
                    if (!empty($snapshot['avatar_key'])) $allKeys[] = $snapshot['avatar_key'];
                    if (!empty($snapshot['file_keys'])) {
                        $fk = $snapshot['file_keys'];
                        if (is_string($fk)) {
                            // PostgreSQL returns '{elem1,elem2,...}' — strip braces, split, trim per-element
                            $fk = array_map('trim', explode(',', trim($fk, '{}')));
                        }
                        $allKeys = array_merge($allKeys, array_filter($fk, fn($k) => $k !== '' && $k !== 'NULL'));
                    }
                }
                if (!empty($allKeys)) {
                    try { s3Delete($allKeys); } catch (Throwable $e) {
                        error_log('S3 batch delete error: ' . $e->getMessage());
                    }
                }
                exit;

            default:
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Action tidak dikenal: ' . $action]);
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8"/>
<meta name="viewport" content="width=device-width, initial-scale=1.0"/>
<title>PersonnaHR</title>
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&family=Syne:wght@700;800&display=swap" rel="stylesheet"/>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --bg:#0f1117;
  --bg2:#161b27;
  --surface:#1e2433;
  --surface2:#252d40;
  --border:#2a3248;
  --ink:#f0f2f8;
  --ink2:#9aa3b8;
  --ink3:#4a5470;
  --accent:#4f8ef7;
  --accent2:#3a6fd4;
  --accent-glow:rgba(79,142,247,.15);
  --green:#34d399;
  --green-bg:rgba(52,211,153,.1);
  --amber:#f59e0b;
  --amber-bg:rgba(245,158,11,.1);
  --red:#f87171;
  --red-bg:rgba(248,113,113,.1);
  --purple:#a78bfa;
  --purple-bg:rgba(167,139,250,.1);
  --r:12px;
}
body{font-family:'Outfit',sans-serif;background:var(--bg);color:var(--ink);min-height:100vh;font-size:14px}
::-webkit-scrollbar{width:4px}
::-webkit-scrollbar-thumb{background:var(--border);border-radius:4px}

/* ── TOPBAR ── */
.topbar{
  background:var(--bg2);border-bottom:1px solid var(--border);
  height:62px;display:flex;align-items:center;justify-content:space-between;
  padding:0 36px;position:sticky;top:0;z-index:40;
}
.brand{font-family:'Syne',sans-serif;font-size:1.3rem;font-weight:800;color:var(--ink)}
.brand span{color:var(--accent)}
.topbar-right{display:flex;align-items:center;gap:12px}
.topbar-badge{
  font-size:.68rem;font-weight:600;letter-spacing:.12em;text-transform:uppercase;
  background:var(--accent-glow);color:var(--accent);
  padding:4px 11px;border-radius:20px;border:1px solid rgba(79,142,247,.2)
}
.btn-add{
  display:flex;align-items:center;gap:7px;
  background:var(--accent);color:#fff;font-family:'Outfit',sans-serif;
  font-size:.82rem;font-weight:600;border:none;border-radius:9px;
  padding:9px 18px;cursor:pointer;
  box-shadow:0 4px 16px rgba(79,142,247,.3);
  transition:background .15s,transform .1s,box-shadow .15s;
}
.btn-add:hover{background:var(--accent2);transform:translateY(-1px);box-shadow:0 6px 22px rgba(79,142,247,.4)}
.btn-add:active{transform:none}

/* ── MAIN ── */
main{max-width:1080px;margin:0 auto;padding:36px 24px}

/* ── QUOTA WARNING ── */
.quota-warn{
  display:none;align-items:center;gap:10px;
  background:var(--amber-bg);border:1px solid rgba(245,158,11,.3);
  border-radius:10px;padding:11px 14px;margin-bottom:20px;font-size:.8rem;color:var(--amber);
}
.quota-warn.visible{display:flex}

/* ── STAT CARDS ── */
.stats-row{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:32px}
.stat-card{
  background:var(--surface);border:1px solid var(--border);border-radius:var(--r);
  padding:22px 22px 18px;cursor:default;
  transition:border-color .2s,box-shadow .2s;
}
.stat-card:hover{border-color:rgba(79,142,247,.4);box-shadow:0 0 0 1px var(--accent-glow),0 8px 24px rgba(0,0,0,.2)}
.stat-label{font-size:.67rem;font-weight:600;letter-spacing:.12em;text-transform:uppercase;color:var(--ink2);margin-bottom:12px}
.stat-val{font-family:'Syne',sans-serif;font-size:2rem;font-weight:800;line-height:1}
.stat-sub{font-size:.7rem;color:var(--ink3);margin-top:8px;display:flex;align-items:center;gap:5px}
.dot{width:6px;height:6px;border-radius:50%;flex-shrink:0}

/* ── SECTION ── */
.section-hd{display:flex;align-items:center;justify-content:space-between;margin-bottom:14px}
.section-title{font-family:'Syne',sans-serif;font-size:.95rem;font-weight:700}
.search-wrap{position:relative}
.search-wrap input{
  background:var(--surface);border:1px solid var(--border);color:var(--ink);
  font-family:'Outfit',sans-serif;font-size:.82rem;
  border-radius:9px;padding:8px 12px 8px 34px;width:210px;outline:none;
  transition:border-color .2s,width .3s;
}
.search-wrap input:focus{border-color:var(--accent);width:260px}
.search-wrap input::placeholder{color:var(--ink3)}
.search-wrap .ico{position:absolute;left:10px;top:50%;transform:translateY(-50%);opacity:.35;pointer-events:none}

/* ── TABLE ── */
.table-wrap{background:var(--surface);border:1px solid var(--border);border-radius:var(--r);overflow:hidden}
table{width:100%;border-collapse:collapse}
thead tr{background:var(--surface2);border-bottom:1px solid var(--border)}
th{padding:11px 16px;text-align:left;font-size:.66rem;font-weight:600;letter-spacing:.1em;text-transform:uppercase;color:var(--ink2)}
td{padding:13px 16px;border-bottom:1px solid var(--border);font-size:.83rem;color:var(--ink2);vertical-align:middle}
tbody tr:last-child td{border-bottom:none}
tbody tr{transition:background .12s}
tbody tr:hover{background:var(--surface2)}
.emp-cell{display:flex;align-items:center;gap:11px}
.emp-av{width:36px;height:36px;border-radius:50%;object-fit:cover;flex-shrink:0;display:flex;align-items:center;justify-content:center;font-family:'Syne',sans-serif;font-size:.75rem;font-weight:700;color:#fff}
.emp-name{font-weight:600;color:var(--ink);font-size:.84rem}
.emp-sub{font-size:.7rem;color:var(--ink3);margin-top:1px}
.badge{display:inline-flex;align-items:center;font-size:.67rem;font-weight:600;border-radius:20px;padding:3px 10px}
.badge-green{background:var(--green-bg);color:var(--green)}
.badge-amber{background:var(--amber-bg);color:var(--amber)}
.badge-red{background:var(--red-bg);color:var(--red)}
.badge-purple{background:var(--purple-bg);color:var(--purple)}
.act{display:flex;gap:6px}
.btn-t{
  background:none;border:1px solid var(--border);color:var(--ink2);
  border-radius:7px;padding:5px 10px;cursor:pointer;
  font-size:.73rem;font-weight:500;font-family:'Outfit',sans-serif;
  display:flex;align-items:center;gap:4px;transition:all .14s;
}
.btn-t:hover{background:var(--surface2);border-color:var(--accent);color:var(--accent)}
.btn-t.del:hover{border-color:var(--red);color:var(--red);background:var(--red-bg)}
.empty{padding:56px 24px;text-align:center;color:var(--ink3)}
.empty svg{margin:0 auto 12px;display:block;opacity:.25}
.empty p{font-size:.83rem}
.empty strong{color:var(--ink2)}

/* ── OVERLAY ── */
.overlay{
  position:fixed;inset:0;background:rgba(0,0,0,.7);backdrop-filter:blur(5px);
  z-index:200;display:flex;align-items:center;justify-content:center;
  opacity:0;pointer-events:none;transition:opacity .22s;
}
.overlay.open{opacity:1;pointer-events:auto}

/* ── MODAL ── */
.modal{
  background:var(--bg2);border:1px solid var(--border);border-radius:16px;
  width:100%;max-width:600px;max-height:92vh;overflow-y:auto;
  transform:translateY(20px) scale(.97);
  transition:transform .26s cubic-bezier(.34,1.4,.64,1);
}
.overlay.open .modal{transform:none}
.mhd{
  padding:22px 26px 16px;border-bottom:1px solid var(--border);
  display:flex;align-items:center;justify-content:space-between;
  position:sticky;top:0;background:var(--bg2);z-index:2;border-radius:16px 16px 0 0;
}
.mhd-title{font-family:'Syne',sans-serif;font-size:1rem;font-weight:700}
.m-close{
  width:30px;height:30px;border-radius:8px;border:1px solid var(--border);
  background:var(--surface);color:var(--ink2);cursor:pointer;
  display:flex;align-items:center;justify-content:center;transition:all .14s;
}
.m-close:hover{background:var(--red-bg);border-color:var(--red);color:var(--red)}
.mbody{padding:22px 26px}

/* ── AVATAR ROW ── */
.av-row{
  display:flex;align-items:center;gap:16px;
  background:var(--surface);border:1px solid var(--border);border-radius:11px;
  padding:16px 18px;margin-bottom:20px;
}
.av-circle{
  width:58px;height:58px;border-radius:50%;background:var(--surface2);
  border:2px dashed var(--border);display:flex;align-items:center;justify-content:center;
  overflow:hidden;flex-shrink:0;cursor:pointer;transition:border-color .2s;
}
.av-circle:hover{border-color:var(--accent)}
.av-circle img{width:100%;height:100%;object-fit:cover;display:none}
.av-ph{display:flex;align-items:center;justify-content:center;width:100%;height:100%}
.av-info p{font-size:.82rem;font-weight:500;color:var(--ink)}
.av-info small{font-size:.7rem;color:var(--ink3)}
.btn-photo{
  display:inline-block;margin-top:7px;
  background:var(--surface2);border:1px solid var(--border);color:var(--ink2);
  font-family:'Outfit',sans-serif;font-size:.73rem;font-weight:500;
  border-radius:7px;padding:6px 13px;cursor:pointer;transition:all .14s;
}
.btn-photo:hover{border-color:var(--accent);color:var(--accent)}

/* ── FORM ── */
.fgrid{display:grid;grid-template-columns:1fr 1fr;gap:13px 18px}
.fg{display:flex;flex-direction:column;gap:5px}
.fg.full{grid-column:1/-1}
.fg label{font-size:.67rem;font-weight:600;letter-spacing:.09em;text-transform:uppercase;color:var(--ink2)}
.fg input,.fg select,.fg textarea{
  font-family:'Outfit',sans-serif;font-size:.83rem;
  background:var(--surface);border:1px solid var(--border);color:var(--ink);
  border-radius:9px;padding:10px 12px;outline:none;transition:border-color .18s,box-shadow .18s;
}
.fg input:focus,.fg select:focus,.fg textarea:focus{
  border-color:var(--accent);box-shadow:0 0 0 3px var(--accent-glow);background:var(--surface2);
}
.fg input.invalid{border-color:var(--red)!important;box-shadow:0 0 0 3px var(--red-bg)!important}
.fg textarea{resize:vertical;min-height:68px}
.fg select option{background:var(--surface2)}
input::placeholder,textarea::placeholder{color:var(--ink3)}

/* ── FILES ── */
.msec{font-size:.67rem;font-weight:600;letter-spacing:.1em;text-transform:uppercase;color:var(--ink2);margin:20px 0 10px}
.flist{display:flex;flex-direction:column;gap:7px;margin-bottom:9px}
.frow{
  display:flex;align-items:center;gap:9px;
  background:var(--surface);border:1px solid var(--border);border-radius:9px;padding:9px 12px;
  position:relative;overflow:hidden;
}
.frow-progress-bg{
  position:absolute;inset:0;background:var(--accent-glow);
  transform-origin:left;transform:scaleX(0);transition:transform .12s linear;
  pointer-events:none;border-radius:9px;
}
.frow.uploading{border-color:rgba(79,142,247,.4)}
.frow.upload-done{border-color:rgba(52,211,153,.35)}
.frow.upload-error{border-color:var(--red)}
.fico{width:30px;height:30px;border-radius:7px;background:var(--accent-glow);display:flex;align-items:center;justify-content:center;flex-shrink:0;position:relative;z-index:1}
.fico svg{color:var(--accent)}
.fmeta{flex:1;min-width:0;position:relative;z-index:1}
.fname{font-size:.78rem;font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:var(--ink)}
.fsize{font-size:.67rem;color:var(--ink3)}
.fstatus{font-size:.67rem;margin-top:2px;display:flex;align-items:center;gap:4px}
.fstatus.loading{color:var(--accent)}
.fstatus.done{color:var(--green)}
.fstatus.error{color:var(--red)}
.btn-fdel{background:none;border:none;color:var(--ink3);cursor:pointer;padding:3px;border-radius:5px;display:flex;align-items:center;transition:color .14s;position:relative;z-index:1}
.btn-fdel:hover{color:var(--red)}
.btn-fdel:disabled{opacity:.3;cursor:not-allowed;pointer-events:none}
.upload-progress{height:3px;background:var(--accent-glow);border-radius:3px;margin-top:5px;overflow:hidden}
.upload-progress-bar{height:100%;background:var(--accent);border-radius:3px;width:0%;transition:width .15s linear}
.upload-pct{font-size:.62rem;color:var(--accent);margin-left:4px;font-weight:600}
.drop{
  border:2px dashed var(--border);border-radius:10px;padding:16px;text-align:center;
  cursor:pointer;transition:border-color .18s,background .18s;
}
.drop:hover,.drop.drag-over{border-color:var(--accent);background:var(--accent-glow)}
.drop p{font-size:.76rem;color:var(--ink3);margin-top:5px}
.drop strong{color:var(--accent)}

/* ── UPLOAD BANNER ── */
.upload-banner{
  display:none;align-items:center;gap:9px;
  background:rgba(79,142,247,.08);border:1px solid rgba(79,142,247,.25);
  border-radius:9px;padding:9px 13px;margin-top:10px;
  font-size:.76rem;color:var(--accent);
}
.upload-banner.visible{display:flex}
.upload-banner svg{flex-shrink:0;animation:spin .9s linear infinite}

/* ── MODAL FOOTER ── */
.mft{
  padding:16px 26px 22px;border-top:1px solid var(--border);
  display:flex;justify-content:flex-end;gap:9px;margin-top:2px;
}
.btn-cancel{
  background:none;border:1px solid var(--border);color:var(--ink2);
  font-family:'Outfit',sans-serif;font-size:.81rem;font-weight:500;
  border-radius:9px;padding:9px 20px;cursor:pointer;transition:all .14s;
}
.btn-cancel:hover{border-color:var(--ink2);color:var(--ink)}
.btn-save{
  background:var(--accent);color:#fff;border:none;
  font-family:'Outfit',sans-serif;font-size:.81rem;font-weight:600;
  border-radius:9px;padding:9px 24px;cursor:pointer;
  box-shadow:0 4px 14px rgba(79,142,247,.35);
  transition:background .15s,transform .1s,box-shadow .15s;
}
.btn-save:hover{background:var(--accent2);transform:translateY(-1px);box-shadow:0 6px 20px rgba(79,142,247,.4)}
.btn-save:active{transform:none}
.btn-save:disabled{opacity:.6;cursor:not-allowed;transform:none}

/* ── DETAIL ── */
.dp{display:flex;align-items:center;gap:14px;margin-bottom:20px;padding-bottom:18px;border-bottom:1px solid var(--border)}
.da{width:56px;height:56px;border-radius:50%;object-fit:cover;flex-shrink:0;display:flex;align-items:center;justify-content:center;font-family:'Syne',sans-serif;font-size:1rem;font-weight:700;color:#fff}
.dn{font-family:'Syne',sans-serif;font-size:1.05rem;font-weight:700}
.dr{font-size:.77rem;color:var(--ink3);margin-top:2px}
.dgrid{display:grid;grid-template-columns:1fr 1fr;gap:12px 22px;margin-bottom:18px}
.di span{font-size:.64rem;font-weight:600;letter-spacing:.1em;text-transform:uppercase;color:var(--ink3);display:block;margin-bottom:3px}
.di p{font-size:.83rem;color:var(--ink)}

/* ── NOTIFICATION STACK ── */
#notif-stack{position:fixed;bottom:22px;right:22px;z-index:999;display:flex;flex-direction:column;gap:8px;align-items:flex-end;pointer-events:none}
.notif{
  display:flex;align-items:center;gap:10px;
  background:var(--surface2);border:1px solid var(--border);
  border-radius:10px;padding:10px 14px;
  min-width:240px;max-width:300px;
  font-size:12.5px;color:var(--ink2);
  position:relative;overflow:hidden;
  pointer-events:none;
  transform:translateX(16px);opacity:0;
  transition:opacity .2s cubic-bezier(.34,1.4,.64,1),transform .2s cubic-bezier(.34,1.4,.64,1);
  box-sizing:border-box;
}
.notif.show{opacity:1;pointer-events:auto;transform:none}
.notif.leaving{opacity:0;transform:translateX(16px)}
.notif::before{
  content:'';position:absolute;left:0;top:0;bottom:0;width:3px;
  border-radius:10px 0 0 10px;
}
.notif-info::before{background:var(--accent)}
.notif-ok::before  {background:var(--green)}
.notif-warn::before{background:var(--amber)}
.notif-err::before {background:var(--red)}
.notif-icon{
  width:18px;height:18px;border-radius:50%;
  display:flex;align-items:center;justify-content:center;flex-shrink:0;
}
.notif-info .notif-icon{background:rgba(79,142,247,.15);color:var(--accent)}
.notif-ok   .notif-icon{background:rgba(52,211,153,.15);color:var(--green)}
.notif-warn .notif-icon{background:rgba(245,158,11,.15);color:var(--amber)}
.notif-err  .notif-icon{background:rgba(248,113,113,.15);color:var(--red)}
.notif-body{flex:1;min-width:0}
.notif-title{font-weight:600;font-size:12px;color:var(--ink);display:block;margin-bottom:1px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.notif-sub-text{font-size:11.5px;color:var(--ink3);line-height:1.4}
.notif-close{background:none;border:none;color:var(--ink3);cursor:pointer;padding:0;font-size:15px;line-height:1;flex-shrink:0;transition:color .14s;margin-left:2px}
.notif-close:hover{color:var(--ink)}
.notif-timer{position:absolute;bottom:0;left:0;right:0;height:2px;background:var(--border)}
.notif-timer-bar{height:100%;transition:width .1s linear}
.notif-info .notif-timer-bar{background:var(--accent)}
.notif-ok   .notif-timer-bar{background:var(--green)}
.notif-warn .notif-timer-bar{background:var(--amber)}
.notif-err  .notif-timer-bar{background:var(--red)}
#toast{display:none}

/* ── FILTER BAR ── */
.filter-bar{display:flex;align-items:center;gap:8px}
.filter-select{
  background:var(--surface);border:1px solid var(--border);color:var(--ink2);
  font-family:'Outfit',sans-serif;font-size:.78rem;font-weight:500;
  border-radius:9px;padding:8px 30px 8px 12px;outline:none;cursor:pointer;
  appearance:none;-webkit-appearance:none;
  background-image:url("data:image/svg+xml,%3Csvg width='10' height='6' viewBox='0 0 10 6' fill='none' xmlns='http://www.w3.org/2000/svg'%3E%3Cpath d='M1 1l4 4 4-4' stroke='%234a5470' stroke-width='1.5' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
  background-repeat:no-repeat;background-position:right 10px center;
  transition:border-color .18s,color .18s;min-width:150px;
}
.filter-select:focus,.filter-select:hover{border-color:var(--accent);color:var(--ink)}
.filter-select option{background:var(--surface2)}
.filter-active{border-color:var(--accent);color:var(--accent)!important}

/* ── SPINNER ── */
.spinner{display:inline-block;width:14px;height:14px;border:2px solid rgba(255,255,255,.3);border-top-color:#fff;border-radius:50%;animation:spin .6s linear infinite;vertical-align:middle;margin-right:6px}
@keyframes spin{to{transform:rotate(360deg)}}
@keyframes uploading-pulse{0%,100%{opacity:.3}50%{opacity:1}}

/* ── RESPONSIVE ── */
@media(max-width:680px){
  .stats-row{grid-template-columns:1fr 1fr}
  .fgrid{grid-template-columns:1fr}
  .fg.full{grid-column:1}
  main{padding:20px 14px}
  .topbar{padding:0 18px}
  th:nth-child(3),td:nth-child(3){display:none}
}
</style>
</head>
<body>

<header class="topbar">
  <div class="brand">Personna<span>HR</span></div>
  <div class="topbar-right">
    <span class="topbar-badge">Employee Management</span>
    <button class="btn-add" onclick="openModal()">
      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      Tambah Karyawan
    </button>
  </div>
</header>

<main>
  <!-- QUOTA WARNING BANNER -->
  <div class="quota-warn" id="quotaWarn">
    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink:0"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
    <span style="flex:1">Penyimpanan penuh. Hapus beberapa karyawan atau file lampiran untuk memberi ruang.</span>
    <button onclick="document.getElementById('quotaWarn').classList.remove('visible')" style="background:none;border:none;color:var(--amber);cursor:pointer;padding:2px;opacity:.7;flex-shrink:0" aria-label="Tutup peringatan">
      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
    </button>
  </div>
  <div class="stats-row">
    <div class="stat-card">
      <div class="stat-label">Total Karyawan</div>
      <div class="stat-val" id="s-total">—</div>
      <div class="stat-sub"><span class="dot" style="background:var(--accent)"></span>Semua divisi</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Permanen</div>
      <div class="stat-val" id="s-aktif" style="color:var(--green)">—</div>
      <div class="stat-sub"><span class="dot" style="background:var(--green)"></span>Karyawan tetap</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Kontrak / Magang</div>
      <div class="stat-val" id="s-kontrak" style="color:var(--amber)">—</div>
      <div class="stat-sub"><span class="dot" style="background:var(--amber)"></span>Masa kontrak & magang</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Nonaktif</div>
      <div class="stat-val" id="s-nonaktif" style="color:var(--red)">—</div>
      <div class="stat-sub"><span class="dot" style="background:var(--red)"></span>Tidak aktif</div>
    </div>
  </div>

  <div class="section-hd">
    <div class="section-title">Daftar Karyawan</div>
    <div class="filter-bar">
      <select id="deptFilter" class="filter-select" onchange="onFilterChange()">
        <option value="">Semua Departemen</option>
      </select>
      <div class="search-wrap">
        <svg class="ico" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input type="text" id="searchInput" placeholder="Cari karyawan…" oninput="renderTable()"/>
      </div>
    </div>
  </div>

  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Karyawan</th>
          <th>Jabatan</th>
          <th>Departemen</th>
          <th>Status</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody id="tbody"></tbody>
    </table>
    <div id="empty" class="empty" style="display:none">
      <svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
      <p><strong>Belum ada karyawan</strong><br/>Klik "Tambah Karyawan" untuk mulai.</p>
    </div>
  </div>
</main>

<!-- MODAL TAMBAH / EDIT -->
<div class="overlay" id="ov" onclick="ovClick(event)">
  <div class="modal">
    <div class="mhd">
      <div class="mhd-title" id="mTitle">Tambah Karyawan</div>
      <button class="m-close" onclick="closeModal()">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <div class="mbody">
      <div class="av-row">
        <div class="av-circle" id="avCircle" onclick="document.getElementById('avInput').click()">
          <div class="av-ph" id="avPh"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" style="color:var(--ink3)"><circle cx="12" cy="8" r="4"/><path d="M4 20c0-4 3.6-7 8-7s8 3 8 7"/></svg></div>
          <img id="avImg" src="" alt=""/>
        </div>
        <div class="av-info">
          <p>Foto Profil</p>
          <small>JPG, PNG · Maks 5MB</small><br/>
          <label class="btn-photo" for="avInput">Pilih Foto</label>
          <input type="file" id="avInput" accept="image/*" style="display:none" onchange="handleAv(event)"/>
        </div>
      </div>
      <div class="fgrid">
        <div class="fg"><label for="f_nama">Nama Lengkap *</label><input id="f_nama" type="text" placeholder="Cth: Budi Santoso"/></div>
        <div class="fg"><label for="f_job">Jabatan / Posisi</label><input id="f_job" type="text" placeholder="Cth: Staff IT"/></div>
        <div class="fg"><label for="f_dept">Departemen</label>
          <select id="f_dept">
            <option value="">— Pilih Departemen —</option>
            <option value="Creative Production">Creative Production</option>
            <option value="Business Development">Business Development</option>
            <option value="Software and Technology">Software and Technology</option>
            <option value="Human Capital and Finance">Human Capital and Finance</option>
          </select>
        </div>
        <div class="fg"><label for="f_status">Status</label>
          <select id="f_status">
            <option value="Permanen">Permanen</option>
            <option value="Kontrak">Kontrak</option>
            <option value="Magang">Magang</option>
            <option value="Nonaktif">Nonaktif</option>
          </select>
        </div>
        <div class="fg"><label for="f_tgl">Tanggal Lahir</label><input id="f_tgl" type="text" placeholder="DD/MM/YYYY" maxlength="10" oninput="fmtTgl(this)"/></div>
        <div class="fg"><label for="f_gender">Jenis Kelamin</label>
          <select id="f_gender">
            <option value="">— Pilih —</option>
            <option>Laki-laki</option>
            <option>Perempuan</option>
          </select>
        </div>
        <div class="fg"><label for="f_email">Email</label><input id="f_email" type="email" placeholder="email@perusahaan.com"/></div>
        <div class="fg"><label for="f_telp">No. Telepon</label><input id="f_telp" type="tel" placeholder="+62 812 xxxx xxxx"/></div>
        <div class="fg full"><label for="f_alamat">Alamat</label><textarea id="f_alamat" placeholder="Jalan, Kota, Provinsi…"></textarea></div>
      </div>
      <!-- File section hanya tampil saat edit (butuh employee_id) -->
      <div id="filesSection" style="display:none">
        <div class="msec">File Pribadi</div>
        <div class="flist" id="mFileList"></div>
        <div class="drop" onclick="document.getElementById('mFileInput').click()">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:var(--accent);margin:0 auto;display:block"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
          <p><strong>Klik untuk upload</strong> — KTP, Ijazah, CV, Kontrak, dll.</p>
        </div>
        <input type="file" id="mFileInput" multiple style="display:none" onchange="uploadFiles(event)"/>
      </div>
      <p id="fileNote" style="font-size:.73rem;color:var(--ink3);margin-top:14px;display:none">
        💡 File dokumen bisa diupload setelah data karyawan disimpan pertama kali.
      </p>
    </div>
    <div class="mft">
      <button class="btn-cancel" onclick="closeModal()">Batal</button>
      <button class="btn-save" id="btnSave" onclick="saveEmp()">Simpan</button>
    </div>
  </div>
</div>

<!-- MODAL DETAIL -->
<div class="overlay" id="dov" onclick="if(event.target===this)closeDetail()">
  <div class="modal">
    <div class="mhd">
      <div class="mhd-title">Detail Karyawan</div>
      <button class="m-close" onclick="closeDetail()">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <div class="mbody" id="detailBody"></div>
  </div>
</div>

<!-- MODAL KONFIRMASI HAPUS -->
<div class="overlay" id="cov">
  <div class="modal" style="max-width:380px">
    <div class="mhd">
      <div class="mhd-title">Hapus Karyawan</div>
      <button class="m-close" onclick="closeConfirm()">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    <div class="mbody" style="padding:20px 26px">
      <p style="font-size:.88rem;color:var(--ink2)">Yakin ingin menghapus data <strong id="cName" style="color:var(--ink)"></strong>? Semua file di S3 juga akan dihapus dan tindakan ini tidak dapat dibatalkan.</p>
    </div>
    <div class="mft">
      <button class="btn-cancel" onclick="closeConfirm()">Batal</button>
      <button class="btn-save" id="btnDel" style="background:var(--red);box-shadow:0 4px 14px rgba(248,113,113,.3)" onclick="confirmDel()">Hapus</button>
    </div>
  </div>
</div>

<div id="notif-stack"></div>
<div id="toast" style="display:none"></div>

<script>
/* ══════════════════════════════════════
   STATE
   ══════════════════════════════════════ */
let emps      = [];
let editId    = null;
const urlCache    = new Map();

// Counter upload dokumen yang sedang berjalan — dipakai untuk block tombol Simpan
let activeUploads = 0;

// AbortController aktif — hanya di-abort untuk XHR yang BELUM selesai kirim data (fase upload)
// XHR yang sudah masuk fase "Memproses" (xhr.upload.onload sudah fire) TIDAK di-abort —
// data sudah di server, server tetap lanjut ke S3 meski XHR di-abort dari client.
let uploadAbortController = null;

// Set XHR yang sudah selesai upload ke server (fase "Memproses") — TIDAK boleh di-abort
// Tidak perlu menyimpan XHR object — logika guard ada di dalam fetchUploadFile() sendiri
// via closure variable `isProcessing` per-XHR.

function setSaveDisabled(disabled) {
    const btn = document.getElementById('btnSave');
    if (!btn) return;
    btn.disabled = disabled;
    btn.style.opacity = disabled ? '0.5' : '';
    btn.style.cursor  = disabled ? 'not-allowed' : '';
    btn.title = disabled ? 'Tunggu upload file selesai' : '';
}

const COLS  = ['#4f8ef7','#34d399','#f59e0b','#f87171','#a78bfa','#38bdf8','#fb923c','#ec4899'];
const avCol = n => { let h = 0; for (const c of n) h = (h + c.charCodeAt(0)) % COLS.length; return COLS[h]; };
const init  = n => n.trim().split(' ').slice(0, 2).map(w => w[0]).join('').toUpperCase();
const fmtSz = s => s < 1048576 ? (s / 1024).toFixed(1) + ' KB' : (s / 1048576).toFixed(2) + ' MB';
const esc   = s => String(s)
    .replace(/&/g,'&amp;').replace(/</g,'&lt;')
    .replace(/>/g,'&gt;').replace(/"/g,'&quot;');

/* ══════════════════════════════════════
   API — helper terpusat
   GET  → tanpa body, tanpa Content-Type JSON
   POST → dengan JSON body
   ══════════════════════════════════════ */
async function apiGet(action, params = {}) {
    const qs = new URLSearchParams({ action, ...params }).toString();
    const res = await fetch('?' + qs);
    const json = await res.json();
    if (!json.ok) throw new Error(json.error || 'Server error');
    return json;
}

async function apiPost(action, data = {}) {
    const res = await fetch('?action=' + action, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(data),
    });
    const json = await res.json();
    if (!json.ok) throw new Error(json.error || 'Server error');
    return json;
}

/* ══════════════════════════════════════
   PRESIGNED URL — OPTIMASI: embed URL sudah dari server (action=list)
   getUrl() hanya hit server jika belum ada di cache.
   Cache valid 50 menit (URL server expire 1 jam).
   ══════════════════════════════════════ */
const CACHE_TTL = 50 * 60 * 1000; // 50 menit ms

// OPTIMASI: seed cache dari data yang sudah ada di response list
// Ini dipanggil di loadEmps() setelah data tiba — tidak ada network round-trip
function seedUrlCache(empsData) {
    const now = Date.now();
    const exp = now + CACHE_TTL;
    for (const emp of empsData) {
        // Avatar URL sudah di-embed oleh server (s3PresignedUrlCached)
        if (emp.avatar_key && emp.avatar_url) {
            const entry = { url: emp.avatar_url, exp };
            urlCache.set(emp.avatar_key, entry);
            try { sessionStorage.setItem('av_' + emp.avatar_key, JSON.stringify(entry)); } catch(e_) {}
        }
        // File URLs juga sudah di-embed
        for (const f of (emp.files || [])) {
            if (f.s3_key && f.url) {
                const entry = { url: f.url, exp };
                urlCache.set(f.s3_key, entry);
                try { sessionStorage.setItem('av_' + f.s3_key, JSON.stringify(entry)); } catch(e_) {}
            }
        }
    }
}

async function getUrl(s3Key) {
    if (!s3Key) return null;

    // 1. In-memory cache (dalam tab yang sama, ~0ms)
    const cached = urlCache.get(s3Key);
    if (cached && cached.exp > Date.now()) return cached.url;

    // 2. SessionStorage cache (bertahan setelah refresh, ~0.1ms)
    // PENTING: blob: URL yang tersimpan dari sesi lama tidak valid setelah refresh.
    // Filter mereka — hanya pakai https: URL (presigned S3/CDN).
    try {
        const stored = sessionStorage.getItem('av_' + s3Key);
        if (stored) {
            const parsed = JSON.parse(stored);
            if (parsed.exp > Date.now() && parsed.url && parsed.url.startsWith('https://')) {
                urlCache.set(s3Key, parsed);
                return parsed.url;
            } else if (parsed.url && parsed.url.startsWith('blob:')) {
                // Hapus blob URL stale — tidak berguna setelah refresh
                sessionStorage.removeItem('av_' + s3Key);
            }
        }
    } catch(e) {}

    // 3. Fallback: fetch presign dari server (hanya jika cache miss)
    try {
        const r = await fetch('?action=presign&key=' + encodeURIComponent(s3Key));
        const j = await r.json();
        if (j.ok && j.url) {
            const entry = { url: j.url, exp: Date.now() + CACHE_TTL };
            urlCache.set(s3Key, entry);
            try { sessionStorage.setItem('av_' + s3Key, JSON.stringify(entry)); } catch(e) {}
            return j.url;
        }
    } catch(e) {}
    return null;
}

/* ══════════════════════════════════════
   LOAD & RENDER
   ══════════════════════════════════════ */
async function loadEmps() {
    // Jangan refresh data jika ada upload file yang sedang berjalan —
    // refresh akan overwrite emps[] dan menghapus tracking file yang sedang diupload.
    // Upload akan memanggil updateStats() + renderTable() sendiri setelah selesai.
    if (activeUploads > 0) return;

    try {
        const r = await apiGet('list');
        emps = r.data || [];

        // OPTIMASI: seed URL cache dari response — eliminasi serial presign requests
        seedUrlCache(emps);

        refreshDeptFilter();
        renderTable();
        updateStats();
    } catch (e) {
        toast('Gagal memuat data: ' + e.message);
    }
}

function updateStats() {
    document.getElementById('s-total').textContent    = emps.length;
    document.getElementById('s-aktif').textContent    = emps.filter(e => e.status === 'Permanen').length;
    document.getElementById('s-kontrak').textContent  = emps.filter(e => e.status === 'Kontrak' || e.status === 'Magang').length;
    document.getElementById('s-nonaktif').textContent = emps.filter(e => e.status === 'Nonaktif').length;
}

function refreshDeptFilter() {
    const sel   = document.getElementById('deptFilter');
    const cur   = sel.value;
    // filter(Boolean) buang null/undefined/'', trim spasi
    const depts = [...new Set(emps.map(e => (e.dept || '').trim()).filter(Boolean))].sort();
    sel.innerHTML = '<option value="">Semua Departemen</option>' +
        depts.map(d => `<option value="${esc(d)}"${d === cur ? ' selected' : ''}>${esc(d)}</option>`).join('');
    sel.classList.toggle('filter-active', !!sel.value);
}

function onFilterChange() {
    const sel = document.getElementById('deptFilter');
    sel.classList.toggle('filter-active', !!sel.value);
    renderTable();
}

function renderTable() {
    const q    = document.getElementById('searchInput').value.toLowerCase();
    const dept = document.getElementById('deptFilter').value;
    const tb   = document.getElementById('tbody');
    const em   = document.getElementById('empty');

    const list = emps.filter(e =>
        (!dept || e.dept === dept) &&
        (e.nama.toLowerCase().includes(q) ||
         (e.job  || '').toLowerCase().includes(q) ||
         (e.dept || '').toLowerCase().includes(q))
    );

    if (!list.length) { tb.innerHTML = ''; em.style.display = 'block'; return; }
    em.style.display = 'none';

    tb.innerHTML = list.map(e => {
        const sc = e.status === 'Permanen' ? 'badge-green'
                 : e.status === 'Kontrak'  ? 'badge-amber'
                 : e.status === 'Magang'   ? 'badge-purple'
                 : 'badge-red';
        // Avatar: dimensi eksplisit di inline karena class .emp-av pakai display:flex (untuk div)
        // yang tidak berlaku di <img> — tanpa ini onload set display:block tapi ukuran 0x0
        const av = e.avatar_key
            ? `<img class="emp-av" data-s3key="${esc(e.avatar_key)}"
                    style="width:36px;height:36px;border-radius:50%;object-fit:cover;flex-shrink:0;display:none"/>
               <div class="emp-av av-init" style="background:${avCol(e.nama)}">${init(e.nama)}</div>`
            : `<div class="emp-av" style="background:${avCol(e.nama)}">${init(e.nama)}</div>`;
        return `<tr>
          <td><div class="emp-cell">${av}
            <div><div class="emp-name">${esc(e.nama)}</div>
            <div class="emp-sub">${esc(e.email || '—')}</div></div>
          </div></td>
          <td>${esc(e.job  || '—')}</td>
          <td>${esc(e.dept || '—')}</td>
          <td><span class="badge ${sc}">${esc(e.status || 'Aktif')}</span></td>
          <td><div class="act">
            <button class="btn-t" onclick="openDetail('${esc(e.id)}')">
              <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>Detail
            </button>
            <button class="btn-t" onclick="openEdit('${esc(e.id)}')">
              <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4z"/></svg>Edit
            </button>
            <button class="btn-t del" onclick="delEmp('${esc(e.id)}')">
              <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/></svg>
            </button>
          </div></td>
        </tr>`;
    }).join('');

    lazyLoadAvatars();
}

function showAvatar(img) {
    img.style.display = 'block';
    const ph = img.nextElementSibling;
    if (ph && ph.classList.contains('av-init')) ph.style.display = 'none';
}

function lazyLoadAvatars() {
    const imgs = document.querySelectorAll('img[data-s3key]');
    if (!imgs.length) return;

    imgs.forEach(async img => {
        const key = img.dataset.s3key;
        if (!key || img.dataset.loading) return;
        img.dataset.loading = '1';

        const url = await getUrl(key);
        if (!url) return;

        /*
         * CRITICAL ORDER: pasang handler SEBELUM set img.src.
         * Jika src di-set dulu baru handler, dan browser sudah cache gambar ini
         * → onload fire sebelum handler terpasang → showAvatar tidak pernah dipanggil
         * → avatar tetap display:none (blank/hitam).
         *
         * Setelah src di-set, cek img.complete untuk handle kasus browser cache
         * yang langsung resolve tanpa fire onload.
         */
        img.onload  = () => showAvatar(img);
        img.onerror = () => { img.dataset.loading = ''; img.style.display = 'none'; };
        img.src = url;

        // Handle browser cache: jika gambar sudah di-cache browser,
        // img.complete=true dan naturalWidth>0 segera setelah src di-set
        if (img.complete && img.naturalWidth > 0) showAvatar(img);
    });
}

/* ══════════════════════════════════════
   MODAL TAMBAH / EDIT
   ══════════════════════════════════════ */
function openModal() {
    editId = null; curAvFile = null;
    if (_pendingAvObjectUrl) { URL.revokeObjectURL(_pendingAvObjectUrl); _pendingAvObjectUrl = null; }
    document.getElementById('mTitle').textContent = 'Tambah Karyawan';
    clearForm();
    document.getElementById('filesSection').style.display = 'none';
    document.getElementById('fileNote').style.display     = 'block';
    document.getElementById('ov').classList.add('open');
}

function openEdit(id) {
    const e = emps.find(x => x.id === id);
    if (!e) return;
    editId = id; curAvFile = null;
    if (_pendingAvObjectUrl) { URL.revokeObjectURL(_pendingAvObjectUrl); _pendingAvObjectUrl = null; }
    document.getElementById('mTitle').textContent = 'Edit Karyawan';

    document.getElementById('f_nama').value   = e.nama      || '';
    document.getElementById('f_job').value    = e.job       || '';
    document.getElementById('f_dept').value   = e.dept      || '';
    document.getElementById('f_status').value = e.status    || 'Permanen';
    document.getElementById('f_tgl').value    = e.tgl_lahir || '';
    document.getElementById('f_gender').value = e.gender    || '';
    document.getElementById('f_email').value  = e.email     || '';
    document.getElementById('f_telp').value   = e.telp      || '';
    document.getElementById('f_alamat').value = e.alamat    || '';

    if (e.avatar_key) {
        // Load avatar on-demand — pasang onerror agar tidak stuck blank jika URL expired/mati
        getUrl(e.avatar_key).then(url => {
            if (!url) return;
            const avImg = document.getElementById('avImg');
            // Pasang handler sebelum set src (sama seperti lazyLoadAvatars)
            avImg.onerror = () => { avImg.style.display = 'none'; document.getElementById('avPh').style.display = 'flex'; };
            avImg.onload  = () => { avImg.style.display = 'block'; document.getElementById('avPh').style.display = 'none'; };
            avImg.src = url;
            if (avImg.complete && avImg.naturalWidth > 0) {
                avImg.style.display = 'block';
                document.getElementById('avPh').style.display = 'none';
            }
        });
    } else {
        resetAv();
    }

    document.getElementById('filesSection').style.display = 'block';
    document.getElementById('fileNote').style.display     = 'none';
    renderModalFiles(e.files || []);
    document.getElementById('ov').classList.add('open');
}

function closeModal() {
    // Batalkan hanya XHR yang MASIH dalam fase upload (data belum sampai server).
    // XHR yang sudah masuk fase "Memproses" dibiarkan hidup — server tetap lanjut
    // ke S3, dan kita masih butuh response-nya untuk update state lokal.
    // fetchUploadFile() sendiri yang handle: signal.abort() diabaikan jika isProcessing=true.
    if (uploadAbortController) {
        uploadAbortController.abort();
        uploadAbortController = null;
    }
    activeUploads = 0;
    setSaveDisabled(false);
    document.getElementById('ov').classList.remove('open');
}
function ovClick(ev)  { if (ev.target === document.getElementById('ov')) closeModal(); }

function clearForm() {
    ['f_nama','f_job','f_tgl','f_email','f_telp','f_alamat']
        .forEach(id => document.getElementById(id).value = '');
    document.getElementById('f_dept').value   = '';
    document.getElementById('f_status').value = 'Permanen';
    document.getElementById('f_gender').value = '';
    document.getElementById('mFileList').innerHTML = '';
    curAvFile = null;
    resetAv();
}

function resetAv() {
    document.getElementById('avImg').src          = '';
    document.getElementById('avImg').style.display = 'none';
    document.getElementById('avPh').style.display  = 'flex';
}

// Simpan File object hasil kompresi
let curAvFile = null;

function handleAv(e) {
    const f = e.target.files[0];
    if (!f) return;

    // Reset curAvFile — cegah simpan versi lama jika user ganti foto cepat
    curAvFile = null;
    if (_pendingAvObjectUrl) { URL.revokeObjectURL(_pendingAvObjectUrl); _pendingAvObjectUrl = null; }

    // Preview instan dari file asli (sebelum kompresi selesai)
    const origUrl = URL.createObjectURL(f);
    const avImg   = document.getElementById('avImg');
    avImg.src     = origUrl;
    avImg.style.display = 'block';
    document.getElementById('avPh').style.display = 'none';

    // Kompres di background — maxPx=400 cukup untuk modal 58px & preview detail
    compressImage(f, 400, 0.82).then(compressed => {
        URL.revokeObjectURL(origUrl);
        curAvFile           = compressed;
        _pendingAvObjectUrl = URL.createObjectURL(compressed);
        // Refresh preview ke versi compressed jika modal masih terbuka
        if (document.getElementById('ov').classList.contains('open')) {
            avImg.src = _pendingAvObjectUrl;
        }
        const before = (f.size / 1024).toFixed(0);
        const after  = (compressed.size / 1024).toFixed(0);
        // compression ratio logged intentionally for dev — remove in prod if desired
    }).catch(() => {
        // Fallback: pakai file asli jika kompresi gagal
        curAvFile           = f;
        _pendingAvObjectUrl = origUrl;
    });
}

let _pendingAvObjectUrl = null;

/**
 * Kompres + resize gambar di browser sebelum upload ke server.
 *
 * FIX: Two-pass rekursi sebelumnya BROKEN — saat pass 1 set img.src baru,
 * kode tidak return sehingga pass 2 langsung dieksekusi dengan img yang
 * belum selesai load → drawImage menghasilkan canvas hitam → yang diupload
 * adalah JPEG hitam.
 *
 * Sekarang: drawToCanvas() dipanggil dari satu titik terpusat setelah img
 * benar-benar loaded. Pass 1 → canvas sementara (sinkron), Pass 2 → dari
 * canvas itu ke canvas final — tidak ada img.src ulang, tidak ada race.
 */
function compressImage(file, maxPx = 256, quality = 0.72) {
    return new Promise(resolve => {

        // Helper: gambar img ke canvas dengan ukuran target
        function drawToCanvas(source, sw, sh) {
            // Hitung dimensi akhir
            let w = sw, h = sh;
            if (w > maxPx || h > maxPx) {
                if (w > h) { h = Math.round(h * maxPx / w); w = maxPx; }
                else       { w = Math.round(w * maxPx / h); h = maxPx; }
            }
            const canvas = document.createElement('canvas');
            canvas.width  = w;
            canvas.height = h;
            const ctx = canvas.getContext('2d');
            ctx.imageSmoothingEnabled = true;
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(source, 0, 0, w, h);
            canvas.toBlob(blob => {
                if (!blob) { resolve(file); return; }
                const smaller = blob.size < file.size ? blob : file;
                resolve(new File([smaller], file.name.replace(/\.[^.]+$/, '.jpg'), { type: 'image/jpeg' }));
            }, 'image/jpeg', quality);
        }

        const img    = new Image();
        const srcUrl = URL.createObjectURL(file);

        img.onload = () => {
            URL.revokeObjectURL(srcUrl);
            const w = img.naturalWidth;
            const h = img.naturalHeight;

            // Two-pass: jika sangat besar, turun dulu ke 2x target via canvas
            // lalu gambar canvas itu ke canvas final — TIDAK set img.src ulang
            // (itu yang menyebabkan race condition sebelumnya).
            const bigThreshold = maxPx * 4;
            if (w > bigThreshold || h > bigThreshold) {
                const mid  = maxPx * 2;
                let   mw   = w, mh = h;
                if (mw > mh) { mh = Math.round(mh * mid / mw); mw = mid; }
                else         { mw = Math.round(mw * mid / mh); mh = mid; }

                // Pass 1 → canvas sementara (bukan img.src — tidak ada async)
                const c1 = document.createElement('canvas');
                c1.width = mw; c1.height = mh;
                c1.getContext('2d').drawImage(img, 0, 0, mw, mh);
                // Pass 2 → dari c1 ke canvas final (sinkron, tidak ada race)
                drawToCanvas(c1, mw, mh);
            } else {
                drawToCanvas(img, w, h);
            }
        };

        img.onerror = () => { URL.revokeObjectURL(srcUrl); resolve(file); };
        img.src = srcUrl;
    });
}

async function saveEmp() {
    const nama = document.getElementById('f_nama').value.trim();
    if (!nama) { toast('Nama wajib diisi'); return; }

    // Block jika masih ada file dokumen yang sedang diupload ke S3
    if (activeUploads > 0) {
        notif(
            activeUploads === 1
                ? 'Tunggu 1 file selesai diupload sebelum menyimpan.'
                : `Tunggu ${activeUploads} file selesai diupload sebelum menyimpan.`,
            'warn', 4000
        );
        return;
    }

    const btn = document.getElementById('btnSave');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner"></span>Menyimpan…';

    const empData = editId ? emps.find(x => x.id === editId) : null;

    // Payload hanya data teks — avatar dihandle terpisah via FormData
    const payload = {
        nama,
        job:        document.getElementById('f_job').value.trim(),
        dept:       document.getElementById('f_dept').value,
        status:     document.getElementById('f_status').value,
        tgl_lahir:  document.getElementById('f_tgl').value,
        gender:     document.getElementById('f_gender').value,
        email:      document.getElementById('f_email').value.trim(),
        telp:       document.getElementById('f_telp').value.trim(),
        alamat:     document.getElementById('f_alamat').value.trim(),
        // Pertahankan avatar_key lama — akan diupdate setelah save jika ada foto baru
        avatar_key: empData?.avatar_key || null,
    };

    if (editId) payload.id = editId;

    try {
        // Step 1: Simpan data teks dulu
        btn.innerHTML = '<span class="spinner"></span>Menyimpan data…';
        const saved = await apiPost('save', payload);
        const empId = saved.id || editId;

        // Step 2: Upload avatar baru jika ada (terpisah via FormData)
        // avatarResult: { avatar_key, avatar_url } atau null
        let avatarResult = null;
        if (curAvFile) {
            btn.innerHTML = '<span class="spinner"></span>Upload foto…';
            const fd = new FormData();
            fd.append('employee_id', empId);
            fd.append('avatar', curAvFile);
            const res = await fetch('?action=upload_avatar', { method: 'POST', body: fd });
            const j   = await res.json();
            if (!j.ok) throw new Error('Upload foto gagal: ' + j.error);

            if (j.avatar_key) {
                avatarResult = { avatar_key: j.avatar_key, avatar_url: j.avatar_url || null };

                // Cache presigned URL dari server → sessionStorage (aman lintas-refresh)
                if (j.avatar_url) {
                    const entry = { url: j.avatar_url, exp: Date.now() + CACHE_TTL };
                    urlCache.set(j.avatar_key, entry);
                    try { sessionStorage.setItem('av_' + j.avatar_key, JSON.stringify(entry)); } catch(e_) {}
                }
                // blob: URL hanya di in-memory, tidak sessionStorage (mati setelah refresh)
                if (_pendingAvObjectUrl) {
                    if (!j.avatar_url) {
                        urlCache.set(j.avatar_key, { url: _pendingAvObjectUrl, exp: Date.now() + CACHE_TTL });
                    }
                    URL.revokeObjectURL(_pendingAvObjectUrl);
                    _pendingAvObjectUrl = null;
                }
            }
        }

        toast(editId ? 'Data ' + nama + ' diperbarui' : nama + ' ditambahkan');
        closeModal();

        // Optimistic update — patch emps[] lokal, tidak perlu round-trip ke server
        if (editId) {
            const idx = emps.findIndex(x => x.id === empId);
            if (idx !== -1) {
                emps[idx] = { ...emps[idx], ...payload };
                if (avatarResult) {
                    emps[idx].avatar_key = avatarResult.avatar_key;
                    emps[idx].avatar_url = avatarResult.avatar_url || emps[idx].avatar_url;
                }
            } else {
                await loadEmps();
            }
        } else {
            // Karyawan baru — sertakan avatar_key agar avatar muncul langsung di tabel
            const newEmp = {
                ...payload,
                id:         empId,
                files:      [],
                created_at: new Date().toISOString(),
            };
            if (avatarResult) {
                newEmp.avatar_key = avatarResult.avatar_key;
                newEmp.avatar_url = avatarResult.avatar_url;
            }
            emps.unshift(newEmp);
        }
        refreshDeptFilter();
        renderTable();
        updateStats();
    } catch (err) {
        toast('Gagal: ' + err.message);
    } finally {
        btn.disabled = false;
        btn.textContent = 'Simpan';
        curAvFile = null;
    }
}

/* ══════════════════════════════════════
   FILE UPLOAD → S3 (parallel XHR dengan progress per file)
   ══════════════════════════════════════ */
function renderModalFiles(files) {
    document.getElementById('mFileList').innerHTML = files.map(f => `
        <div class="frow" id="frow-${f.id}">
          <div class="fico">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
              <polyline points="14 2 14 8 20 8"/>
            </svg>
          </div>
          <div class="fmeta">
            <div class="fname">${esc(f.file_name)}</div>
            <div class="fsize">${fmtSz(f.file_size || 0)}</div>
          </div>
          <button class="btn-fdel" onclick="deleteFile(${f.id})" title="Hapus file">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
              <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
            </svg>
          </button>
        </div>`).join('');
}

/**
 * Upload satu file via XHR dengan progress tracking real-time.
 *
 * Menggunakan XHR (bukan fetch) karena:
 *   - HTTP/1.1 safe — tidak ada ERR_ALPN_NEGOTIATION_FAILED di server HTTP biasa
 *   - xhr.upload.onprogress native, tidak perlu ReadableStream/duplex mode
 *   - xhr.abort() terhubung langsung ke AbortController signal
 *   - Timeout via xhr.timeout (5 menit untuk file besar)
 */
function fetchUploadFile(file, employeeId, onProgress, signal) {
    // FIX ERR_ALPN_NEGOTIATION_FAILED:
    // fetch() + duplex:'half' + ReadableStream memaksa browser negosiasi HTTP/2,
    // yang butuh HTTPS/TLS. Server HTTP biasa menolak → ALPN error.
    //
    // Solusi: pakai XHR yang selalu HTTP/1.1, dengan progress tracking native
    // via xhr.upload.onprogress — tidak butuh ReadableStream sama sekali.
    // XHR upload progress lebih reliable dan bekerja di semua browser/protokol.
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();

        // Track apakah XHR ini sudah masuk fase "Memproses" (data sudah di server).
        // Setelah fase ini, XHR TIDAK boleh di-abort — server tetap proses ke S3
        // meski koneksi client terputus, tapi kita masih butuh response-nya.
        let isProcessing = false;

        // Dukung AbortController — abort HANYA jika belum masuk fase processing
        if (signal) {
            if (signal.aborted) { reject(new DOMException('Dibatalkan', 'AbortError')); return; }
            signal.addEventListener('abort', () => {
                if (!isProcessing) {
                    // Data belum sampai server — aman di-abort
                    xhr.abort();
                    reject(new DOMException('Dibatalkan', 'AbortError'));
                }
                // Jika sudah processing: biarkan XHR hidup, tunggu server reply
            }, { once: true });
        }

        xhr.upload.onprogress = ev => {
            if (ev.lengthComputable) onProgress(ev.loaded / ev.total, false);
        };

        xhr.upload.onload = () => {
            // Data sudah 100% sampai server — server masih proses ke S3
            // Mulai sekarang XHR ini tidak boleh di-abort
            isProcessing = true;
            onProgress(1, true);
        };

        xhr.onload = () => {
            try {
                const j = JSON.parse(xhr.responseText);
                if (j.ok) { resolve(j); }
                else reject(new Error(j.error || 'Server error'));
            } catch {
                reject(new Error('Response tidak valid'));
            }
        };

        xhr.onerror   = () => reject(new Error('Network error'));
        xhr.ontimeout = () => reject(new Error('Upload timeout'));
        xhr.timeout   = 300_000; // 5 menit untuk file besar

        // Kirim metadata via query param, body = raw file (bukan FormData)
        // Ini yang dideteksi server sebagai MODE B (raw stream)
        const url = `?action=upload_file`
            + `&employee_id=${encodeURIComponent(employeeId)}`
            + `&fname=${encodeURIComponent(file.name)}`
            + `&fsize=${file.size}`;

        xhr.open('POST', url);
        xhr.setRequestHeader('Content-Type',   file.type || 'application/octet-stream');
        xhr.setRequestHeader('X-File-Name',    encodeURIComponent(file.name));
        // Kirim File object langsung — XHR baca sebagai binary, tidak baca ke memory
        xhr.send(file);
    });
}


async function uploadFiles(ev) {
    if (!editId) return;
    const files = Array.from(ev.target.files);
    ev.target.value = '';
    if (!files.length) return;

    const empId = editId;
    activeUploads += files.length;
    setSaveDisabled(true);

    // Buat AbortController baru untuk batch ini — di-abort jika user tekan Batal
    const controller = new AbortController();
    uploadAbortController = controller;

    const flist = document.getElementById('mFileList');

    // Buat row progress untuk setiap file yang dipilih
    const rowIds = files.map((file, i) => {
        const rid = 'up-' + Date.now() + '-' + i;
        const row = document.createElement('div');
        row.id        = rid;
        row.className = 'frow uploading';
        row.innerHTML = `
            <div class="frow-progress-bg" id="${rid}-bg"></div>
            <div class="fico"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
              <polyline points="14 2 14 8 20 8"/>
            </svg></div>
            <div class="fmeta">
              <div class="fname">${esc(file.name)}</div>
              <div class="fstatus loading" id="${rid}-st">
                <svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="animation:spin .7s linear infinite"><path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/></svg>
                Mengupload… <span class="upload-pct" id="${rid}-pct">0%</span>
              </div>
              <div class="upload-progress"><div class="upload-progress-bar" id="${rid}-bar"></div></div>
            </div>`;
        flist.appendChild(row);
        return rid;
    });

    // Upload semua file parallel, tiap file update row-nya sendiri
    const results = await Promise.allSettled(
        files.map((file, i) => {
            const rid = rowIds[i];
            const bar = document.getElementById(rid + '-bar');
            const bg  = document.getElementById(rid + '-bg');
            const pct = document.getElementById(rid + '-pct');

            return fetchUploadFile(file, empId, (p, processing) => {
                const pctVal = Math.round(p * 100);
                if (bar) bar.style.width = pctVal + '%';
                if (bg)  bg.style.transform = `scaleX(${p})`;
                if (pct) pct.textContent   = pctVal + '%';
                const st = document.getElementById(rid + '-st');
                if (st && processing) {
                    st.innerHTML = `<svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="animation:spin .7s linear infinite"><path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/></svg> Memproses…`;
                }
            }, controller.signal);
        })
    );

    // Jika controller ini sudah di-abort (closeModal dipanggil saat upload jalan),
    // hentikan di sini — modal sudah tertutup, row sudah di-clear, state sudah di-reset.
    if (controller.signal.aborted) return;

    // Batch selesai normal — clear controller jika masih milik batch ini
    if (uploadAbortController === controller) uploadAbortController = null;

    // Kurangi counter & enable Simpan
    activeUploads = Math.max(0, activeUploads - files.length);
    if (activeUploads === 0) setSaveDisabled(false);

    // ── Update tiap row sesuai hasil ─────────────────────────────────────────
    const emp = emps.find(x => x.id === empId);

    results.forEach((result, i) => {
        const rid = rowIds[i];
        const row = document.getElementById(rid);
        const st  = document.getElementById(rid + '-st');
        const bg  = document.getElementById(rid + '-bg');

        if (result.status === 'fulfilled') {
            const f = result.value;

            // Patch state
            if (emp) {
                emp.files = emp.files || [];
                emp.files.push({
                    id:        f.file_id,
                    file_name: f.file_name,
                    file_size: f.file_size,
                    s3_key:    f.s3_key,
                    url:       f.url || null,
                });
                if (f.s3_key && f.url) {
                    urlCache.set(f.s3_key, { url: f.url, exp: Date.now() + CACHE_TTL });
                }
            }

            // Row: tampilkan done sebentar lalu ganti ke row normal
            if (row) {
                row.classList.replace('uploading', 'upload-done');
                if (bg)  { bg.style.background = 'rgba(52,211,153,.08)'; bg.style.transform = 'scaleX(1)'; }
                if (st)  st.innerHTML = `<svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Selesai`;
                if (st)  st.className = 'fstatus done';
                setTimeout(() => {
                    if (document.getElementById(rid)) {
                        // Ganti jadi row final dengan tombol hapus
                        row.outerHTML = `
                            <div class="frow" id="frow-${f.file_id}">
                              <div class="fico"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                                <polyline points="14 2 14 8 20 8"/>
                              </svg></div>
                              <div class="fmeta">
                                <div class="fname">${esc(f.file_name)}</div>
                                <div class="fsize">${fmtSz(f.file_size || 0)}</div>
                              </div>
                              <button class="btn-fdel" onclick="deleteFile(${f.file_id})" title="Hapus file">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                  <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
                                </svg>
                              </button>
                            </div>`;
                    }
                }, 900);
            }
        } else {
            // AbortError = user tekan Batal — row sudah hilang, tidak perlu action
            if (result.reason?.name === 'AbortError') return;

            // Error sungguhan: ubah row jadi merah
            if (row) {
                row.classList.replace('uploading', 'upload-error');
                if (bg)  { bg.style.background = 'rgba(248,113,113,.07)'; bg.style.transform = 'scaleX(1)'; }
                if (st)  st.innerHTML = `<svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg> ${esc(result.reason?.message || 'Gagal')}`;
                if (st)  st.className = 'fstatus error';
            }
        }
    });

    updateStats();
}

async function deleteFile(fileId) {
    const row = document.getElementById('frow-' + fileId);

    // Optimistic: animasi keluar dan langsung hapus dari DOM
    if (row) {
        row.style.transition = 'opacity .18s, transform .18s';
        row.style.opacity    = '0';
        row.style.transform  = 'translateX(12px)';
    }

    // Update state lokal segera (sebelum server reply)
    const emp = emps.find(x => x.id === editId);
    let removedFile = null;
    if (emp) {
        const idx = (emp.files || []).findIndex(f => f.id === fileId);
        if (idx !== -1) {
            removedFile = emp.files.splice(idx, 1)[0];
        }
    }

    // Hapus dari DOM setelah animasi (180ms)
    setTimeout(() => row?.remove(), 180);

    try {
        await apiGet('delete_file', { file_id: fileId });
        toast('File dihapus');
    } catch (err) {
        // Rollback: kembalikan file ke state & re-render
        if (emp && removedFile) {
            emp.files = emp.files || [];
            emp.files.push(removedFile);
            emp.files.sort((a, b) => a.id - b.id);
            renderModalFiles(emp.files);
        }
        toast('Gagal hapus file: ' + err.message);
    }
}

/* ══════════════════════════════════════
   HAPUS KARYAWAN
   ══════════════════════════════════════ */
let pendingDelId = null;

function delEmp(id) {
    const e = emps.find(x => x.id === id);
    if (!e) return;
    pendingDelId = id;
    document.getElementById('cName').textContent = e.nama;
    document.getElementById('cov').classList.add('open');
}

async function confirmDel() {
    if (!pendingDelId) return;
    const idToDelete = pendingDelId; // simpan dulu sebelum closeConfirm() reset ke null
    const btn = document.getElementById('btnDel');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner"></span>Menghapus…';
    try {
        await apiGet('delete', { id: idToDelete });
        closeConfirm();
        // Bersihkan upload aktif jika karyawan yang dihapus kebetulan sedang diupload —
        // ini rare case tapi perlu dijaga agar activeUploads tidak stuck > 0
        if (editId === idToDelete) {
            activeUploads = 0;
            setSaveDisabled(false);
            if (uploadAbortController) { uploadAbortController.abort(); uploadAbortController = null; }
        }
        emps = emps.filter(x => x.id !== idToDelete);
        renderTable();
        updateStats();
        toast('Karyawan dihapus');
    } catch (err) {
        toast('Gagal hapus: ' + err.message);
        closeConfirm();
    } finally {
        btn.disabled = false;
        btn.textContent = 'Hapus';
    }
}

function closeConfirm() {
    document.getElementById('cov').classList.remove('open');
    pendingDelId = null;
}

/* ══════════════════════════════════════
   MODAL DETAIL
   ══════════════════════════════════════ */
function openDetail(id) {
    const e = emps.find(x => x.id === id);
    if (!e) return;

    const sc = e.status === 'Permanen' ? 'badge-green'
             : e.status === 'Kontrak'  ? 'badge-amber'
             : e.status === 'Magang'   ? 'badge-purple'
             : 'badge-red';

    // Avatar on-demand
    const avId  = 'av-detail-' + e.id;
    const avHtml = e.avatar_key
        ? `<img id="${avId}" class="da" style="object-fit:cover;display:none"/>
           <div id="${avId}-ph" class="da" style="background:${avCol(e.nama)}">${init(e.nama)}</div>`
        : `<div class="da" style="background:${avCol(e.nama)}">${init(e.nama)}</div>`;

    document.getElementById('detailBody').innerHTML = `
        <div class="dp">${avHtml}
          <div>
            <div class="dn">${esc(e.nama)}</div>
            <div class="dr">${esc(e.job || '—')} · ${esc(e.dept || '—')}</div>
            <span class="badge ${sc}" style="margin-top:7px">${esc(e.status)}</span>
          </div>
        </div>
        <div class="dgrid">
          <div class="di"><span>Tanggal Lahir</span><p>${esc(e.tgl_lahir || '—')}</p></div>
          <div class="di"><span>Jenis Kelamin</span><p>${esc(e.gender   || '—')}</p></div>
          <div class="di"><span>Email</span><p>${esc(e.email  || '—')}</p></div>
          <div class="di"><span>No. Telepon</span><p>${esc(e.telp   || '—')}</p></div>
          <div class="di" style="grid-column:1/-1"><span>Alamat</span><p>${esc(e.alamat || '—')}</p></div>
        </div>
        <div class="msec">File Pribadi</div>
        <div id="detail-file-list"></div>
    `;
    document.getElementById('dov').classList.add('open');

    // Render file list (termasuk placeholder upload jika ada)
    _refreshDetailFiles(e);

    // Load avatar detail on-demand setelah DOM ready
    if (e.avatar_key) {
        getUrl(e.avatar_key).then(url => {
            if (!url) return;
            const img = document.getElementById(avId);
            const ph  = document.getElementById(avId + '-ph');
            if (!img) return;
            img.onerror = () => { img.style.display = 'none'; };
            img.onload  = () => { img.style.display = 'block'; if (ph) ph.style.display = 'none'; };
            img.src = url;
            if (img.complete && img.naturalWidth > 0) {
                img.style.display = 'block';
                if (ph) ph.style.display = 'none';
            }
        });
    }
}

function _refreshDetailFiles(e) {
    const container = document.getElementById('detail-file-list');
    if (!container) return;

    const files = e.files || [];
    if (!files.length) {
        container.innerHTML = `<p style="font-size:.8rem;color:var(--ink3)">Tidak ada file tersimpan.</p>`;
        return;
    }
    container.innerHTML = files.map(f => `
        <div class="frow" style="margin-bottom:6px">
          <div class="fico">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
              <polyline points="14 2 14 8 20 8"/>
            </svg>
          </div>
          <div class="fmeta">
            <div class="fname">${esc(f.file_name)}</div>
            <div class="fsize">${fmtSz(f.file_size || 0)}</div>
          </div>
          <button onclick="downloadFile('${esc(f.s3_key)}', this)"
            style="color:var(--accent);font-size:.7rem;padding:4px 9px;border:1px solid var(--border);border-radius:6px;background:none;cursor:pointer;white-space:nowrap">
            Unduh
          </button>
        </div>`).join('');
}

function closeDetail() { document.getElementById('dov').classList.remove('open'); }

async function downloadFile(s3Key, btn) {
    const orig = btn.textContent;
    btn.textContent = '…';
    btn.disabled = true;
    const url = await getUrl(s3Key);
    btn.textContent = orig;
    btn.disabled = false;
    if (url) window.open(url, '_blank');
    else toast('Gagal mendapatkan URL download');
}

/* ══════════════════════════════════════
   NOTIFICATION SYSTEM
   notif(msg, type, duration)  — type: 'info'|'ok'|'warn'|'err'
   Pisah title/sub dengan '\n' dalam msg
   toast(msg)                  — alias info
   ══════════════════════════════════════ */
const NOTIF_ICONS = {
    info: `<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="9"/><line x1="12" y1="8" x2="12.01" y2="8"/><line x1="12" y1="12" x2="12" y2="16"/></svg>`,
    ok:   `<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>`,
    warn: `<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="9"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>`,
    err:  `<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>`,
};

function notif(msg, type = 'info', duration = 3000) {
    const stack = document.getElementById('notif-stack');
    const el    = document.createElement('div');
    el.className = `notif notif-${type}`;

    // Pisah title dan sub-text jika msg mengandung '\n'
    const parts = msg.split('\n');
    const bodyHtml = parts.length > 1
        ? `<span class="notif-title">${esc(parts[0])}</span><span class="notif-sub-text">${esc(parts.slice(1).join(' '))}</span>`
        : `<span class="notif-title" style="margin-bottom:0">${esc(msg)}</span>`;

    el.innerHTML = `
        <div class="notif-icon">${NOTIF_ICONS[type] || NOTIF_ICONS.info}</div>
        <div class="notif-body">${bodyHtml}</div>
        <button class="notif-close" aria-label="Tutup">×</button>
        ${duration > 0 ? `<div class="notif-timer"><div class="notif-timer-bar" style="width:100%"></div></div>` : ''}
    `;
    stack.appendChild(el);

    requestAnimationFrame(() => requestAnimationFrame(() => el.classList.add('show')));

    function dismiss() {
        el.classList.add('leaving');
        el.classList.remove('show');
        setTimeout(() => el.remove(), 220);
    }

    el.querySelector('.notif-close').addEventListener('click', dismiss);

    let timerId = null;
    if (duration > 0) {
        const bar = el.querySelector('.notif-timer-bar');
        if (bar) {
            // Animasi countdown timer bar dari 100% → 0%
            bar.style.transition = `width ${duration}ms linear`;
            requestAnimationFrame(() => requestAnimationFrame(() => { bar.style.width = '0%'; }));
        }
        timerId = setTimeout(dismiss, duration);
    }

    // Pause timer saat hover
    el.addEventListener('mouseenter', () => {
        if (timerId) { clearTimeout(timerId); timerId = null; }
        const bar = el.querySelector('.notif-timer-bar');
        if (bar) bar.style.transition = 'none';
    });
    el.addEventListener('mouseleave', () => {
        if (duration > 0 && !timerId) {
            const bar = el.querySelector('.notif-timer-bar');
            const remaining = bar ? parseFloat(bar.style.width) / 100 * duration : duration;
            if (bar) {
                bar.style.transition = `width ${remaining}ms linear`;
                requestAnimationFrame(() => requestAnimationFrame(() => { bar.style.width = '0%'; }));
            }
            timerId = setTimeout(dismiss, remaining);
        }
    });

    return { dismiss };
}

function toast(msg) { notif(msg, 'info', 2800); }

function fmtTgl(el) {
    let v = el.value.replace(/\D/g, '');
    if (v.length > 2) v = v.slice(0, 2) + '/' + v.slice(2);
    if (v.length > 5) v = v.slice(0, 5) + '/' + v.slice(5);
    el.value = v.slice(0, 10);
}

/* INIT */
loadEmps();
</script>
</body>
</html>
