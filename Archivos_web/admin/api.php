<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

$config = admin_config();
$sessionName = (string) admin_config_value('session_name', 'nerisatech_admin');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name($sessionName);
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

date_default_timezone_set((string) admin_config_value('timezone', 'America/Mexico_City'));

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, max-age=0');

function api_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    return $_POST;
}

function api_same_origin(): bool
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $allowed = ['nerisatech.com', 'www.nerisatech.com', 'localhost', '127.0.0.1'];
        if (!in_array($host, $allowed, true)) {
            return false;
        }
    }
    $fetchSite = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($fetchSite === 'cross-site') {
        return false;
    }
    return true;
}

function is_configured(): bool
{
    return trim((string) admin_config_value('admin_pass_hash', '')) !== '';
}

function is_logged_in(): bool
{
    if (empty($_SESSION['admin_user'])) {
        return false;
    }
    $last = (int) ($_SESSION['last_activity'] ?? 0);
    if ($last > 0 && (time() - $last) > 7200) {
        logout_session();
        return false;
    }
    $_SESSION['last_activity'] = time();
    return true;
}

function logout_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => 'Lax',
        ]);
    }
    session_destroy();
}

function login_attempts_file(): string
{
    return analytics_dir() . '/login_attempts.json';
}

function client_key(): string
{
    return hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'));
}

function read_attempts(): array
{
    $file = login_attempts_file();
    if (!is_file($file)) {
        return [];
    }
    $decoded = json_decode((string) @file_get_contents($file), true);
    return is_array($decoded) ? $decoded : [];
}

function write_attempts(array $attempts): void
{
    @file_put_contents(login_attempts_file(), json_encode($attempts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}

function too_many_attempts(): bool
{
    $attempts = read_attempts();
    $key = client_key();
    if (!isset($attempts[$key])) {
        return false;
    }
    $entry = $attempts[$key];
    $first = (int) ($entry['first'] ?? 0);
    $count = (int) ($entry['count'] ?? 0);
    if ((time() - $first) > 900) {
        unset($attempts[$key]);
        write_attempts($attempts);
        return false;
    }
    return $count >= 5;
}

function register_failed_attempt(): void
{
    $attempts = read_attempts();
    $key = client_key();
    $now = time();
    if (!isset($attempts[$key]) || ($now - (int) ($attempts[$key]['first'] ?? 0)) > 900) {
        $attempts[$key] = ['count' => 1, 'first' => $now, 'last' => $now];
    } else {
        $attempts[$key]['count'] = (int) ($attempts[$key]['count'] ?? 0) + 1;
        $attempts[$key]['last'] = $now;
    }
    write_attempts($attempts);
}

function clear_attempts(): void
{
    $attempts = read_attempts();
    unset($attempts[client_key()]);
    write_attempts($attempts);
}

function valid_days(mixed $value): int
{
    $days = (int) $value;
    if (!in_array($days, [7, 30, 90], true)) {
        return 30;
    }
    return $days;
}

function csv_safe(mixed $value): string
{
    $text = (string) $value;
    if ($text !== '' && preg_match('/^[=+\-@]/', $text)) {
        return "'" . $text;
    }
    return $text;
}

$action = (string) ($_GET['action'] ?? '');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($action === 'session' && $method === 'GET') {
    $authenticated = is_logged_in();
    api_json([
        'ok' => true,
        'configured' => is_configured(),
        'authenticated' => $authenticated,
        'user' => $authenticated ? (string) $_SESSION['admin_user'] : null,
    ]);
}

if ($action === 'login' && $method === 'POST') {
    if (!api_same_origin()) {
        api_json(['ok' => false, 'message' => 'Origen no permitido.'], 403);
    }
    if (!is_configured()) {
        api_json(['ok' => false, 'message' => 'El panel aún no está configurado.'], 503);
    }
    if (too_many_attempts()) {
        api_json(['ok' => false, 'message' => 'Demasiados intentos fallidos. Espera 15 minutos e intenta de nuevo.'], 429);
    }

    $body = api_body();
    $username = trim((string) ($body['username'] ?? ''));
    $password = (string) ($body['password'] ?? '');

    $expectedUser = (string) admin_config_value('admin_user', 'admin');
    $hash = (string) admin_config_value('admin_pass_hash', '');
    $userOk = hash_equals($expectedUser, $username);
    $passOk = $hash !== '' && password_verify($password, $hash);

    if ($userOk && $passOk) {
        session_regenerate_id(true);
        $_SESSION['admin_user'] = $username;
        $_SESSION['login_at'] = time();
        $_SESSION['last_activity'] = time();
        clear_attempts();
        api_json(['ok' => true, 'user' => $username]);
    }

    register_failed_attempt();
    usleep(350000);
    api_json(['ok' => false, 'message' => 'Usuario o contraseña incorrectos.'], 401);
}

if ($action === 'logout' && $method === 'POST') {
    if (!api_same_origin()) {
        api_json(['ok' => false, 'message' => 'Origen no permitido.'], 403);
    }
    logout_session();
    api_json(['ok' => true]);
}

if ($action === 'summary' && $method === 'GET') {
    if (!is_logged_in()) {
        api_json(['ok' => false, 'message' => 'Inicia sesión para continuar.'], 401);
    }

    $days = valid_days($_GET['days'] ?? 30);
    $to = new DateTimeImmutable('today 23:59:59');
    $from = (new DateTimeImmutable('today'))->sub(new DateInterval('P' . ($days - 1) . 'D'))->setTime(0, 0, 0);

    $events = analytics_read_events($from, $to);
    $summary = analytics_summary($events);
    $daily = analytics_daily($events, $days);
    $topButtons = analytics_breakdown($events, 'click', 'label', 10);
    $topForms = analytics_breakdown($events, 'form_submit', 'label', 8);
    $pages = analytics_breakdown($events, 'pageview', 'path', 8);
    $sections = analytics_sections($events);
    $sources = analytics_source_breakdown($events, 8);
    $campaigns = analytics_campaign_breakdown($events, 6);
    $returningVisitors = analytics_visitor_summary($events, 10);

    $baseUrl = rtrim((string) admin_config_value('public_base_url', 'https://nerisatech.com'), '/') . '/';
    $rangeLabels = [7 => 'Últimos 7 días', 30 => 'Últimos 30 días', 90 => 'Últimos 90 días'];

    $maxDaily = 1;
    foreach ($daily as $row) {
        $maxDaily = max($maxDaily, (int) $row['pageviews']);
    }

    api_json([
        'ok' => true,
        'days' => $days,
        'rangeLabel' => $rangeLabels[$days],
        'generatedAt' => time(),
        'events' => count($events),
        'summary' => $summary,
        'daily' => $daily,
        'topButtons' => $topButtons,
        'topForms' => $topForms,
        'pages' => $pages,
        'sections' => $sections,
        'sources' => $sources,
        'campaigns' => $campaigns,
        'returningVisitors' => $returningVisitors,
        'campaignLinks' => analytics_campaign_links($baseUrl),
        'max' => [
            'daily' => $maxDaily,
            'button' => max(1, (int) ($topButtons[0]['count'] ?? 1)),
            'form' => max(1, (int) ($topForms[0]['count'] ?? 1)),
            'source' => max(1, (int) ($sources[0]['count'] ?? 1)),
            'campaign' => max(1, (int) ($campaigns[0]['count'] ?? 1)),
        ],
    ]);
}

if ($action === 'export' && $method === 'GET') {
    if (!is_logged_in()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'message' => 'Inicia sesión para continuar.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $days = valid_days($_GET['days'] ?? 30);
    $to = new DateTimeImmutable('today 23:59:59');
    $from = (new DateTimeImmutable('today'))->sub(new DateInterval('P' . ($days - 1) . 'D'))->setTime(0, 0, 0);
    $events = analytics_read_events($from, $to);

    $filename = 'nerisatech-analitica-' . $from->format('Y-m-d') . '_' . $to->format('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    if (!$output) {
        exit;
    }

    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, [
        'Fecha',
        'Hora',
        'Tipo',
        'Página',
        'Sección',
        'Botón / etiqueta',
        'Detalle',
        'Fuente',
        'UTM Source',
        'UTM Medium',
        'UTM Campaign',
        'Dispositivo',
        'Visitante anónimo',
        'Referrer',
    ]);

    $typeLabels = [
        'pageview' => 'Visita',
        'section_view' => 'Sección vista',
        'click' => 'Clic',
        'form_submit' => 'Formulario',
    ];

    foreach ($events as $event) {
        $ts = (int) ($event['ts'] ?? 0);
        $source = analytics_event_source($event);
        $row = [
            date('Y-m-d', $ts),
            date('H:i:s', $ts),
            $typeLabels[(string) ($event['type'] ?? '')] ?? (string) ($event['type'] ?? ''),
            (string) ($event['path'] ?? ''),
            (string) ($event['section'] ?? ''),
            (string) ($event['label'] ?? ''),
            (string) ($event['detail'] ?? ''),
            analytics_source_label($source),
            (string) ($event['utm_source'] ?? ''),
            (string) ($event['utm_medium'] ?? ''),
            (string) ($event['utm_campaign'] ?? ''),
            (string) ($event['device'] ?? ''),
            (string) ($event['visitor'] ?? ''),
            (string) ($event['referrer'] ?? ''),
        ];
        fputcsv($output, array_map('csv_safe', $row));
    }

    fclose($output);
    exit;
}

api_json(['ok' => false, 'message' => 'Acción no encontrada.'], 404);
