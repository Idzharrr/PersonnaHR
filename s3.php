<?php
/**
 * s3.php — AWS S3 Helper (ringkas, cURL-first)
 * ================================================
 * Transport  : cURL singleton + connection reuse (HTTP/2 jika tersedia)
 * Auth       : AWS Signature V4
 * Credentials: IMDSv2 → file cache → env fallback
 * Upload     : single PUT  ≤ 5 MB (cURL)
 *              Multipart   > 5 MB (curl_multi paralel, tanpa pcntl_fork)
 * Delete     : single DELETE atau S3 Batch Delete (POST /?delete)
 *
 * ENV:
 *   S3_REGION      — e.g. ap-southeast-3
 *   S3_BUCKET      — nama bucket
 *   CDN_URL        — CloudFront base URL (opsional, untuk presigned URL)
 *   S3_ACCESS_KEY  — untuk dev lokal (bukan EC2)
 *   S3_SECRET_KEY  — untuk dev lokal (bukan EC2)
 */

define('S3_REGION',  getenv('S3_REGION')  ?: 'ap-southeast-3');
define('S3_BUCKET',  getenv('S3_BUCKET')  ?: 'your-bucket');
define('S3_HOST',    S3_BUCKET . '.s3.' . S3_REGION . '.amazonaws.com');
define('S3_BASE',    'https://' . S3_HOST);
define('CDN_URL',    rtrim(getenv('CDN_URL') ?: '', '/'));

define('S3_PART_SIZE',  8  * 1024 * 1024);   // 8 MB per part
define('S3_MP_FLOOR',   5  * 1024 * 1024);   // > 5 MB → multipart
define('S3_TIMEOUT',    300);                 // detik, untuk upload lambat
define('S3_CONN_TIMEOUT', 8);

/* ═══════════════════════════════════════
   SECTION 1 — cURL SINGLETON
   ═══════════════════════════════════════ */

/**
 * Satu cURL handle per PHP worker, di-reuse antar request.
 * Keuntungan: TLS handshake ke S3 hanya sekali (~150-400ms),
 * request berikutnya langsung kirim data via koneksi yang sudah ada.
 */
function _ch(): \CurlHandle
{
    static $ch = null;
    if ($ch !== null) { curl_reset($ch); return $ch; }

    if (!extension_loaded('curl')) {
        throw new RuntimeException('php-curl tidak tersedia. Install: sudo apt install php-curl');
    }
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TCP_KEEPALIVE  => 1,
        CURLOPT_TCP_KEEPIDLE   => 30,
        CURLOPT_TCP_KEEPINTVL  => 15,
        CURLOPT_CONNECTTIMEOUT => S3_CONN_TIMEOUT,
        CURLOPT_TIMEOUT        => S3_TIMEOUT,
        CURLOPT_HTTP_VERSION   => defined('CURL_HTTP_VERSION_2_0')
                                    ? CURL_HTTP_VERSION_2_0
                                    : CURL_HTTP_VERSION_1_1,
    ]);
    return $ch;
}

/**
 * Jalankan cURL dan kembalikan ['status', 'body', 'headers'].
 * Pisahkan header/body berdasarkan CURLINFO_HEADER_SIZE (aman untuk HTTP/2).
 */
function _exec(\CurlHandle $ch): array
{
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_errno($ch);
    if ($err) throw new RuntimeException('cURL error ' . $err . ': ' . curl_error($ch));

    $hdrSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $hdrRaw  = substr($raw, 0, $hdrSize);
    $body    = substr($raw, $hdrSize);

    // Parse response headers ke assoc
    $headers = [];
    foreach (explode("\r\n", $hdrRaw) as $line) {
        if (!str_contains($line, ':')) continue;
        [$k, $v] = explode(':', $line, 2);
        $headers[strtolower(trim($k))] = trim($v);
    }
    return ['status' => $code, 'body' => $body, 'headers' => $headers];
}

/* ═══════════════════════════════════════
   SECTION 2 — CREDENTIALS
   IMDSv2 → file cache → env
   ═══════════════════════════════════════ */

function awsCredentials(): array
{
    static $mem = null;

    // 1. In-process static — hidup selama satu PHP-FPM request (0ms)
    if ($mem && $mem['exp'] > time() + 600) return $mem;

    // 2. File cache — shared antar worker via /tmp (~0.1ms disk read)
    $cf = _credFile();
    if ($cf && is_file($cf) && ($raw = @file_get_contents($cf)) !== false) {
        $c = json_decode($raw, true);
        if (!empty($c['key']) && $c['exp'] > time() + 600) {
            return $mem = $c;
        }
    }

    // 3. Env var — untuk dev lokal (tidak di EC2)
    if (($key = getenv('S3_ACCESS_KEY')) && ($secret = getenv('S3_SECRET_KEY'))) {
        $mem = ['key' => $key, 'secret' => $secret, 'token' => null, 'exp' => time() + 3600];
        return $mem;
    }

    // 4. IMDSv2 (~15-45ms, hanya saat cache file expired/kosong)
    //    Credentials IAM valid ~6 jam → file cache cukup, IMDS hanya dipanggil
    //    sekali tiap ~6 jam per server.
    $token = _imdsToken();
    if ($token) {
        $role = _imdsGet('/latest/meta-data/iam/security-credentials/', $token);
        if ($role) {
            $raw  = _imdsGet('/latest/meta-data/iam/security-credentials/' . trim($role), $token);
            $data = $raw ? json_decode($raw, true) : null;
            if (!empty($data['AccessKeyId'])) {
                $mem = [
                    'key'    => $data['AccessKeyId'],
                    'secret' => $data['SecretAccessKey'],
                    'token'  => $data['Token'] ?? null,
                    'exp'    => strtotime($data['Expiration'] ?? '+6 hours'),
                ];
                _credWrite($cf, $mem);
                return $mem;
            }
        }
    }

    throw new RuntimeException('AWS credentials tidak ditemukan. Pastikan IAM Instance Profile ter-attach ke EC2.');
}

function _credFile(): ?string
{
    static $p = false;
    if ($p !== false) return $p;
    foreach (['/var/cache/personnahr/aws_cred.json', sys_get_temp_dir() . '/aws_cred.json'] as $path) {
        if (@is_writable(dirname($path))) { return $p = $path; }
    }
    return $p = null;
}

function _credWrite(?string $file, array $data): void
{
    if (!$file) return;
    $tmp = $file . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, json_encode($data), LOCK_EX) !== false) {
        @chmod($tmp, 0600);
        @rename($tmp, $file);
    } else {
        @unlink($tmp);
    }
}

function _imdsToken(): ?string
{
    static $tok = false;
    if ($tok !== false) return $tok;
    $sock = @stream_socket_client('tcp://169.254.169.254:80', $e, $s, 1.5, STREAM_CLIENT_CONNECT);
    if (!$sock) return $tok = null;
    stream_set_timeout($sock, 2);
    fwrite($sock, "PUT /latest/api/token HTTP/1.1\r\nHost: 169.254.169.254\r\nX-aws-ec2-metadata-token-ttl-seconds: 21600\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    $raw = stream_get_contents($sock);
    fclose($sock);
    $sp = strpos($raw, "\r\n\r\n");
    if (!$sp || !str_contains(substr($raw, 0, $sp), ' 200 ')) return $tok = null;
    return $tok = trim(substr($raw, $sp + 4)) ?: null;
}

function _imdsGet(string $path, string $token): ?string
{
    $sock = @stream_socket_client('tcp://169.254.169.254:80', $e, $s, 2.0, STREAM_CLIENT_CONNECT);
    if (!$sock) return null;
    stream_set_timeout($sock, 2);
    fwrite($sock, "GET $path HTTP/1.1\r\nHost: 169.254.169.254\r\nX-aws-ec2-metadata-token: $token\r\nConnection: close\r\n\r\n");
    $raw = stream_get_contents($sock);
    fclose($sock);
    $sp = strpos($raw, "\r\n\r\n");
    if (!$sp || !str_contains(substr($raw, 0, $sp), ' 200 ')) return null;
    return trim(substr($raw, $sp + 4)) ?: null;
}

/* ═══════════════════════════════════════
   SECTION 3 — AWS SIGNATURE V4
   ═══════════════════════════════════════ */

function _now(): array { return [gmdate('Ymd\THis\Z'), gmdate('Ymd')]; }
function _hmac(string $key, string $data): string { return hash_hmac('sha256', $data, $key, true); }

/**
 * Bangun Authorization headers (array of "Key: Value").
 * $extra: ['content-type' => '...', 'content-md5' => '...', ...]
 */
function _sign(string $method, string $key, string $hash, array $extra, string $dt, string $d, array $cred, string $qs = ''): array
{
    $hmap = array_merge(['host' => S3_HOST, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $dt], $extra);
    if (!empty($cred['token'])) $hmap['x-amz-security-token'] = $cred['token'];
    ksort($hmap);

    $signed = implode(';', array_keys($hmap));
    $canon  = '';
    foreach ($hmap as $k => $v) $canon .= "$k:" . trim($v) . "\n";

    $scope = "$d/" . S3_REGION . "/s3/aws4_request";
    $creq  = implode("\n", [strtoupper($method), '/' . $key, $qs, $canon, $signed, $hash]);
    $sts   = implode("\n", ['AWS4-HMAC-SHA256', $dt, $scope, hash('sha256', $creq)]);
    $sigK  = _hmac(_hmac(_hmac(_hmac('AWS4' . $cred['secret'], $d), S3_REGION), 's3'), 'aws4_request');
    $sig   = bin2hex(hash_hmac('sha256', $sts, $sigK, true));

    $out = [
        "Authorization: AWS4-HMAC-SHA256 Credential={$cred['key']}/$scope,SignedHeaders=$signed,Signature=$sig",
        "x-amz-content-sha256: $hash",
        "x-amz-date: $dt",
    ];
    foreach ($extra as $k => $v) $out[] = "$k: $v";
    if (!empty($cred['token'])) $out[] = "x-amz-security-token: {$cred['token']}";
    return $out;
}

/* ═══════════════════════════════════════
   SECTION 4 — PUBLIC API
   ═══════════════════════════════════════ */

/**
 * Upload file ke S3.
 * ≤ S3_MP_FLOOR : single PUT (cURL)
 * >  S3_MP_FLOOR : S3 Multipart (curl_multi paralel — tanpa fork)
 */
function s3Upload(string $localPath, string $s3Key, string $mimeType): string
{
    $size = filesize($localPath);
    if ($size === false) throw new RuntimeException("Tidak bisa stat: $localPath");

    $t0 = microtime(true);
    if ($size <= S3_MP_FLOOR) {
        _s3PutSingle($localPath, $s3Key, $mimeType, $size);
    } else {
        _s3Multipart($localPath, $s3Key, $mimeType, $size);
    }
    error_log(sprintf('S3 upload OK: %s (%.2f KB, %.2fs)', $s3Key, $size / 1024, microtime(true) - $t0));
    return $s3Key;
}

/**
 * Hapus satu atau banyak key.
 * 1 key → single DELETE; banyak key → S3 Batch Delete (maks 1000/request).
 *
 * @param string|string[] $s3Keys
 */
function s3Delete(string|array $s3Keys): void
{
    $keys = array_values(array_filter(is_array($s3Keys) ? $s3Keys : [$s3Keys]));
    if (!$keys) return;

    if (count($keys) === 1) {
        _s3DeleteOne($keys[0]);
    } else {
        foreach (array_chunk($keys, 1000) as $batch) _s3BatchDelete($batch);
    }
}

/**
 * Pre-signed GET URL (komputasi lokal, tidak ada network call).
 * Jika CDN_URL diset, kembalikan CDN URL langsung tanpa signature.
 */
function s3PresignedUrl(string $s3Key, int $expires = 3600): string
{
    if (CDN_URL !== '') return CDN_URL . '/' . $s3Key;

    $cred = awsCredentials();
    [$dt, $d] = _now();
    $scope  = "$d/" . S3_REGION . "/s3/aws4_request";
    $params = [
        'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
        'X-Amz-Credential'    => $cred['key'] . '/' . $scope,
        'X-Amz-Date'          => $dt,
        'X-Amz-Expires'       => (string)$expires,
        'X-Amz-SignedHeaders' => 'host',
    ];
    if (!empty($cred['token'])) $params['X-Amz-Security-Token'] = $cred['token'];
    uksort($params, 'strcmp');
    $qs = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

    $creq = implode("\n", ['GET', '/' . $s3Key, $qs, 'host:' . S3_HOST . "\n", 'host', 'UNSIGNED-PAYLOAD']);
    $sts  = implode("\n", ['AWS4-HMAC-SHA256', $dt, $scope, hash('sha256', $creq)]);
    $sigK = _hmac(_hmac(_hmac(_hmac('AWS4' . $cred['secret'], $d), S3_REGION), 's3'), 'aws4_request');
    $sig  = bin2hex(hash_hmac('sha256', $sts, $sigK, true));

    return S3_BASE . '/' . $s3Key . '?' . $qs . '&X-Amz-Signature=' . $sig;
}

/**
 * Presigned URL dengan dua lapis cache:
 *   1. Static array per-request (0ms)  — eliminasi disk read duplikat
 *      dalam satu request 'list' yang bisa punya puluhan avatar/file.
 *   2. File cache /tmp (0.1ms)         — shared antar worker, lintas request.
 *
 * TTL cache = $expires - 10 menit (fresh sebelum expire).
 * Untuk CDN: URL statis, tidak perlu cache sama sekali.
 */
function s3PresignedUrlCached(string $s3Key, int $expires = 3600): string
{
    if (CDN_URL !== '') return CDN_URL . '/' . $s3Key;

    // Layer 1: in-memory per-request (0ms) — paling sering berguna saat 'list'
    static $mem = [];
    $now = time();
    if (isset($mem[$s3Key]) && $mem[$s3Key]['exp'] > $now) return $mem[$s3Key]['url'];

    $ttl = max(60, $expires - 600);
    $cf  = sys_get_temp_dir() . '/ps_' . md5($s3Key) . '.url';

    // Layer 2: file cache (0.1ms disk read)
    if (is_file($cf) && ($now - filemtime($cf)) < $ttl) {
        $url = @file_get_contents($cf);
        if ($url && strlen($url) > 10) {
            $mem[$s3Key] = ['url' => $url, 'exp' => $now + $ttl];
            return $url;
        }
    }

    $url = s3PresignedUrl($s3Key, $expires);
    $mem[$s3Key] = ['url' => $url, 'exp' => $now + $ttl];

    $tmp = $cf . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $url, LOCK_EX) !== false) { @rename($tmp, $cf); } else { @unlink($tmp); }
    return $url;
}

/* ═══════════════════════════════════════
   SECTION 5 — UPLOAD IMPL
   ═══════════════════════════════════════ */

/** Single PUT via cURL singleton — tidak baca file ke memory (CURLOPT_INFILE). */
function _s3PutSingle(string $localPath, string $s3Key, string $mimeType, int $size): void
{
    $cred = awsCredentials();
    [$dt, $d] = _now();
    // Content-Length wajib eksplisit — tanpanya cURL kirim Transfer-Encoding: chunked
    // yang bisa menyebabkan S3 reject atau retry, menambah latency signifikan.
    // UNSIGNED-PAYLOAD dihapus — beberapa bucket policy (aws:SecureTransport) menolaknya.
    // Gunakan hash isi file yang sebenarnya untuk integritas data.
    $bodyHash = _hashRange($localPath, 0, $size);
    $hdrs = _sign('PUT', $s3Key, $bodyHash, [
        'content-length' => (string)$size,
        'content-type'   => $mimeType,
    ], $dt, $d, $cred);

    $fh = fopen($localPath, 'rb');
    if (!$fh) throw new RuntimeException("Tidak bisa buka: $localPath");

    try {
        $ch = _ch();
        curl_setopt_array($ch, [
            CURLOPT_URL        => S3_BASE . '/' . $s3Key,
            CURLOPT_UPLOAD     => true,
            CURLOPT_INFILE     => $fh,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_HTTPHEADER => $hdrs,
        ]);
        $res = _exec($ch);
    } finally {
        fclose($fh);
    }

    if ($res['status'] !== 200) {
        throw new RuntimeException("S3 PUT gagal ({$res['status']}): {$res['body']}");
    }
}

/**
 * S3 Multipart Upload via curl_multi (paralel, tanpa pcntl_fork).
 * Semua part dikirim serentak dalam satu process menggunakan curl_multi_exec.
 * Lebih ringan dari pcntl_fork dan bekerja di semua lingkungan PHP.
 *
 * Alur:
 *   1. CreateMultipartUpload  → UploadId
 *   2. UploadPart × N (curl_multi paralel)
 *   3. CompleteMultipartUpload
 *   4. AbortMultipartUpload jika ada error
 */
function _s3Multipart(string $localPath, string $s3Key, string $mimeType, int $size): void
{
    $cred     = awsCredentials();
    $uploadId = null;

    try {
        // ── Step 1: CreateMultipartUpload ──────────────────────────────────────
        $uploadId = _s3MpCreate($s3Key, $mimeType, $cred);

        // ── Step 2: UploadPart (paralel via curl_multi) ────────────────────────
        $parts  = [];
        $offset = 0;
        $num    = 1;
        while ($offset < $size) {
            $parts[] = ['num' => $num, 'offset' => $offset, 'len' => min(S3_PART_SIZE, $size - $offset)];
            $offset += S3_PART_SIZE;
            $num++;
        }

        $etags = _s3MpParallel($localPath, $s3Key, $uploadId, $parts, $cred);

        // ── Step 3: CompleteMultipartUpload ────────────────────────────────────
        _s3MpComplete($s3Key, $uploadId, $etags, $cred);

    } catch (\Throwable $e) {
        if ($uploadId) _s3MpAbort($s3Key, $uploadId, $cred);
        throw $e;
    }
}

function _s3MpCreate(string $s3Key, string $mimeType, array $cred): string
{
    [$dt, $d] = _now();
    $qs   = 'uploads=';
    $hdrs = _sign('POST', $s3Key, hash('sha256', ''), ['content-type' => $mimeType], $dt, $d, $cred, $qs);

    $ch = _ch();
    curl_setopt_array($ch, [
        CURLOPT_URL        => S3_BASE . '/' . $s3Key . '?' . $qs,
        CURLOPT_POST       => true,
        CURLOPT_POSTFIELDS => '',
        CURLOPT_HTTPHEADER => $hdrs,
    ]);
    $res = _exec($ch);

    if ($res['status'] !== 200) throw new RuntimeException("CreateMultipartUpload gagal ({$res['status']}): {$res['body']}");
    if (!preg_match('/<UploadId>([^<]+)</', $res['body'], $m)) throw new RuntimeException('UploadId tidak ditemukan');
    return $m[1];
}

/**
 * Upload semua part secara paralel menggunakan curl_multi.
 * Setiap part membuat handle cURL baru (bukan singleton) agar bisa jalan bersamaan.
 * Return array ['part' => N, 'etag' => '...'] terurut ascending.
 */
function _s3MpParallel(string $localPath, string $s3Key, string $uploadId, array $parts, array $cred): array
{
    $mh      = curl_multi_init();
    $handles = [];
    $files   = [];

    foreach ($parts as $part) {
        $qs  = 'partNumber=' . $part['num'] . '&uploadId=' . rawurlencode($uploadId);
        [$dt, $d] = _now();
        $hash = _hashRange($localPath, $part['offset'], $part['len']);
        $hdrs = _sign('PUT', $s3Key, $hash, [], $dt, $d, $cred, $qs);

        $fh = fopen($localPath, 'rb');
        fseek($fh, $part['offset']);
        $files[] = $fh;

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => S3_BASE . '/' . $s3Key . '?' . $qs,
            CURLOPT_UPLOAD         => true,
            CURLOPT_INFILE         => $fh,
            CURLOPT_INFILESIZE     => $part['len'],
            CURLOPT_HTTPHEADER     => $hdrs,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_TCP_KEEPALIVE  => 1,
            CURLOPT_CONNECTTIMEOUT => S3_CONN_TIMEOUT,
            CURLOPT_TIMEOUT        => S3_TIMEOUT,
            CURLOPT_HTTP_VERSION   => defined('CURL_HTTP_VERSION_2_0')
                                        ? CURL_HTTP_VERSION_2_0
                                        : CURL_HTTP_VERSION_1_1,
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[] = ['ch' => $ch, 'part' => $part['num']];
    }

    // Jalankan semua handle serentak
    $running = null;
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.1);
    } while ($running > 0);

    // Helper: bersihkan semua resource sekaligus
    $cleanup = static function () use ($mh, $handles, $files): void {
        foreach ($handles as $h) {
            curl_multi_remove_handle($mh, $h['ch']);
            curl_close($h['ch']);
        }
        foreach ($files as $fh) { @fclose($fh); }
        curl_multi_close($mh);
    };

    // Kumpulkan ETag — jika ada error, cleanup semua dulu baru throw
    $etags     = [];
    $firstErr  = null;

    foreach ($handles as $i => $h) {
        $raw  = curl_multi_getcontent($h['ch']);
        $code = curl_getinfo($h['ch'], CURLINFO_HTTP_CODE);
        $err  = curl_errno($h['ch']);

        if ($firstErr === null) {
            if ($err) {
                $firstErr = new RuntimeException("cURL error part #{$h['part']}: " . curl_strerror($err));
            } elseif ($code !== 200) {
                $body     = substr($raw, curl_getinfo($h['ch'], CURLINFO_HEADER_SIZE));
                $firstErr = new RuntimeException("UploadPart #{$h['part']} gagal (HTTP $code): $body");
            } else {
                $hdrSize = curl_getinfo($h['ch'], CURLINFO_HEADER_SIZE);
                $hdrRaw  = substr($raw, 0, $hdrSize);
                $etag    = '';
                foreach (explode("\r\n", $hdrRaw) as $line) {
                    if (stripos($line, 'etag:') === 0) { $etag = trim(substr($line, 5)); break; }
                }
                if (!$etag) {
                    $firstErr = new RuntimeException("ETag kosong untuk part #{$h['part']}");
                } else {
                    $etags[] = ['part' => $h['part'], 'etag' => $etag];
                }
            }
        }
    }

    $cleanup();   // selalu cleanup semua resource

    if ($firstErr) throw $firstErr;

    usort($etags, fn($a, $b) => $a['part'] - $b['part']);
    return $etags;
}

function _s3MpComplete(string $s3Key, string $uploadId, array $etags, array $cred): void
{
    $xmlParts = '';
    foreach ($etags as $p) {
        $xmlParts .= "<Part><PartNumber>{$p['part']}</PartNumber><ETag>{$p['etag']}</ETag></Part>";
    }
    $xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?><CompleteMultipartUpload>$xmlParts</CompleteMultipartUpload>";
    $qs   = 'uploadId=' . rawurlencode($uploadId);
    [$dt, $d] = _now();
    $hdrs = _sign('POST', $s3Key, hash('sha256', $xml), ['content-type' => 'application/xml'], $dt, $d, $cred, $qs);

    $ch = _ch();
    curl_setopt_array($ch, [
        CURLOPT_URL        => S3_BASE . '/' . $s3Key . '?' . $qs,
        CURLOPT_POST       => true,
        CURLOPT_POSTFIELDS => $xml,
        CURLOPT_HTTPHEADER => $hdrs,
    ]);
    $res = _exec($ch);
    if ($res['status'] !== 200) throw new RuntimeException("CompleteMultipartUpload gagal ({$res['status']}): {$res['body']}");
}

function _s3MpAbort(string $s3Key, string $uploadId, array $cred): void
{
    try {
        $qs = 'uploadId=' . rawurlencode($uploadId);
        [$dt, $d] = _now();
        $hdrs = _sign('DELETE', $s3Key, hash('sha256', ''), [], $dt, $d, $cred, $qs);
        $ch = _ch();
        curl_setopt_array($ch, [
            CURLOPT_URL           => S3_BASE . '/' . $s3Key . '?' . $qs,
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_HTTPHEADER    => $hdrs,
        ]);
        _exec($ch);
    } catch (\Throwable $e) {
        error_log('AbortMultipartUpload gagal: ' . $e->getMessage());
    }
}

/* ═══════════════════════════════════════
   SECTION 6 — DELETE
   ═══════════════════════════════════════ */

function _s3DeleteOne(string $s3Key): void
{
    $cred = awsCredentials();
    [$dt, $d] = _now();
    $hdrs = _sign('DELETE', $s3Key, hash('sha256', ''), [], $dt, $d, $cred);

    $ch = _ch();
    curl_setopt_array($ch, [
        CURLOPT_URL           => S3_BASE . '/' . $s3Key,
        CURLOPT_CUSTOMREQUEST => 'DELETE',
        CURLOPT_HTTPHEADER    => $hdrs,
    ]);
    $res = _exec($ch);
    if ($res['status'] !== 204 && $res['status'] !== 404) {
        throw new RuntimeException("S3 DELETE gagal ({$res['status']}): {$res['body']}");
    }
}

/** Batch Delete — satu request untuk banyak key (maks 1000). */
function _s3BatchDelete(array $keys): void
{
    $cred = awsCredentials();
    $xmlKeys = implode('', array_map(
        fn($k) => '<Object><Key>' . htmlspecialchars($k, ENT_XML1, 'UTF-8') . '</Key></Object>',
        $keys
    ));
    $xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?><Delete><Quiet>true</Quiet>$xmlKeys</Delete>";
    $md5  = base64_encode(md5($xml, true));
    $qs   = 'delete=';
    [$dt, $d] = _now();
    $hdrs = _sign('POST', '', hash('sha256', $xml), ['content-md5' => $md5, 'content-type' => 'application/xml'], $dt, $d, $cred, $qs);

    $ch = _ch();
    curl_setopt_array($ch, [
        CURLOPT_URL        => S3_BASE . '/?' . $qs,
        CURLOPT_POST       => true,
        CURLOPT_POSTFIELDS => $xml,
        CURLOPT_HTTPHEADER => $hdrs,
    ]);
    $res = _exec($ch);
    if ($res['status'] !== 200) throw new RuntimeException("S3 BatchDelete gagal ({$res['status']}): {$res['body']}");
    if (str_contains($res['body'], '<Error>')) error_log('S3 BatchDelete partial error: ' . $res['body']);
}

/* ═══════════════════════════════════════
   SECTION 7 — MISC HELPERS
   ═══════════════════════════════════════ */

/** SHA-256 hanya range file tertentu — tidak baca seluruh file ke memory. */
function _hashRange(string $path, int $offset, int $length): string
{
    $ctx = hash_init('sha256');
    $fh  = fopen($path, 'rb');
    fseek($fh, $offset);
    $rem = $length;
    try {
        while ($rem > 0 && !feof($fh)) {
            $chunk = fread($fh, min(262144, $rem));
            if (!$chunk) break;
            hash_update($ctx, $chunk);
            $rem -= strlen($chunk);
        }
    } finally {
        fclose($fh);
    }
    return hash_final($ctx);
}

/* PRE-WARM: fetch credentials saat file di-include. */
(static function () {
    try { awsCredentials(); } catch (\Throwable) { /* retry on demand */ }
})();
