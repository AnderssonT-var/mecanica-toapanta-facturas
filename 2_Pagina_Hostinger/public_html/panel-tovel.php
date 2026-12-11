<?php
// Resumen de SOLO LECTURA para el Panel de Tovel (panel.tovelsoftware.com).
// No cambia nada: solo hace consultas SELECT. No abre sesión ni muestra teléfonos completos.
// Pide la clave del panel en la cabecera X-Panel-Clave; aquí solo vive su huella SHA-256
// (panel-tovel.clave.php). Para cortar el acceso basta con borrar ese archivo.
// Contrato: {ok, sistema, version, fecha, avisos, cifras[], listas[]}.
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$huella = is_file(__DIR__ . '/panel-tovel.clave.php') ? (string)(include __DIR__ . '/panel-tovel.clave.php') : '';
$clave = (string)($_SERVER['HTTP_X_PANEL_CLAVE'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || strlen($huella) !== 64 || strlen($clave) < 32 || !hash_equals($huella, hash('sha256', $clave))) {
    http_response_code(403);
    exit('{"ok":false}');
}

try {
    $config = require __DIR__ . '/config.php';
    $dsn = $config['db']['dsn'] ?? sprintf('mysql:host=%s;dbname=%s;charset=%s', $config['db']['host'], $config['db']['name'], $config['db']['charset'] ?? 'utf8mb4');
    $pdo = new PDO($dsn, $config['db']['user'] ?? null, $config['db']['password'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);

    // Cada consulta va protegida: si una tabla aún no existe, esa cifra simplemente no sale.
    $uno = static function (string $sql, array $p = []) use ($pdo) {
        try { $r = $pdo->prepare($sql); $r->execute($p); $v = $r->fetchColumn(); return $v === false ? null : $v; } catch (Throwable $e) { return null; }
    };
    $filas = static function (string $sql, array $p = []) use ($pdo): array {
        try { $r = $pdo->prepare($sql); $r->execute($p); return $r->fetchAll(); } catch (Throwable $e) { return []; }
    };
    $txt = static fn($v, int $n = 150): string => mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)$v)), 0, $n);
    $dia = static function (?string $ymd): string { $p = explode('-', substr((string)$ymd, 0, 10)); return count($p) === 3 ? $p[2] . '/' . $p[1] . '/' . $p[0] : ''; };
    $ec = new DateTimeZone('America/Guayaquil');
    $hoy = (new DateTimeImmutable('now', $ec))->format('Y-m-d');
    $hace7 = (new DateTimeImmutable('now', $ec))->modify('-6 days')->format('Y-m-d');
    $en3 = (new DateTimeImmutable('now', $ec))->modify('+3 days')->format('Y-m-d');

    $clientes = (int)$uno('SELECT COUNT(*) FROM clients');
    $vigentes = (int)$uno('SELECT COUNT(*) FROM invoices WHERE expires_at >= ?', [$hoy]);
    $deHoy = (int)$uno('SELECT COUNT(*) FROM invoices WHERE invoice_date = ?', [$hoy]);
    $semana = (int)$uno('SELECT COUNT(*) FROM invoices WHERE invoice_date >= ?', [$hace7]);
    $caducan = (int)$uno('SELECT COUNT(*) FROM invoices WHERE expires_at BETWEEN ? AND ?', [$hoy, $en3]);
    $sinLeer = $uno('SELECT COUNT(*) FROM feedback WHERE is_read = 0');
    $intentos = $uno('SELECT COALESCE(SUM(attempts), 0) FROM admin_login_attempts WHERE last_at >= ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
    $ultima = $uno('SELECT MAX(invoice_date) FROM invoices');

    // Las cuatro primeras son las que el panel muestra en la tarjeta del sistema.
    $cifras = [
        ['t' => 'Facturas de hoy', 'v' => (string)$deHoy, 's' => $semana . ' en los últimos 7 días', 'tono' => ''],
        ['t' => 'Facturas vigentes', 'v' => (string)$vigentes, 's' => $caducan . ' caducan en 3 días', 'tono' => ''],
    ];
    if ($sinLeer !== null) $cifras[] = ['t' => 'Sugerencias sin leer', 'v' => (string)(int)$sinLeer, 's' => 'de los clientes', 'tono' => $sinLeer ? 'aviso' : ''];
    if ($intentos !== null) $cifras[] = ['t' => 'Accesos fallidos', 'v' => (string)(int)$intentos, 's' => 'al panel del taller, últimas 24 h', 'tono' => (int)$intentos >= 5 ? 'mal' : ((int)$intentos ? 'aviso' : 'ok')];
    $cifras[] = ['t' => 'Clientes', 'v' => (string)$clientes, 's' => 'con acceso al portal', 'tono' => ''];
    $cifras[] = ['t' => 'Última factura', 'v' => $ultima ? $dia((string)$ultima) : '—', 's' => 'fecha de la más reciente', 'tono' => ''];

    $listas = [];
    $ult = [];
    foreach ($filas('SELECT i.invoice_date, i.expires_at, c.phone FROM invoices i JOIN clients c ON c.id = i.client_id ORDER BY i.id DESC LIMIT 8') as $f) {
        $ult[] = ['a' => 'Factura del ' . $dia((string)$f['invoice_date']), 'b' => 'cliente ···' . substr(preg_replace('/\D/', '', (string)$f['phone']), -4), 'c' => 'disponible hasta ' . $dia((string)$f['expires_at']), 'tono' => ''];
    }
    $listas[] = ['titulo' => 'Últimas facturas subidas', 'vacio' => 'Todavía no hay facturas.', 'filas' => $ult];

    $sug = [];
    foreach ($filas('SELECT name, message, is_read, created_at FROM feedback ORDER BY id DESC LIMIT 6') as $s) {
        $sug[] = ['a' => $txt($s['message'], 160), 'b' => $txt($s['name'], 60) . ((int)$s['is_read'] ? '' : ' · sin leer'), 'c' => $dia((string)$s['created_at']), 'tono' => (int)$s['is_read'] ? '' : 'aviso'];
    }
    if ($sinLeer !== null) $listas[] = ['titulo' => 'Sugerencias de clientes', 'vacio' => 'Sin sugerencias.', 'filas' => $sug];

    echo json_encode(['ok' => true, 'sistema' => 'monitor', 'version' => '', 'fecha' => date('c'),
        'avisos' => (int)$sinLeer + ((int)$intentos >= 5 ? 1 : 0), 'cifras' => $cifras, 'listas' => $listas], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    http_response_code(503);
    echo '{"ok":false,"error":"sin datos"}';
}
