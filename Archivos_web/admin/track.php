<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

date_default_timezone_set((string) admin_config_value('timezone', 'America/Mexico_City'));

$allowedOrigins = [
    'https://nerisatech.com',
    'https://www.nerisatech.com',
];
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    exit;
}

function track_rate_allowed(): bool
{
    $file = analytics_dir() . '/rate.json';
    $key = substr(hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown')), 0, 24);
    $minute = date('Y-m-d-H-i');

    $handle = @fopen($file, 'c+');
    if (!$handle) {
        return true;
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        return true;
    }

    $raw = stream_get_contents($handle);
    $data = json_decode($raw ?: '{}', true);
    if (!is_array($data)) {
        $data = [];
    }

    foreach ($data as $k => $entry) {
        if (!is_array($entry) || ($entry['minute'] ?? '') !== $minute) {
            unset($data[$k]);
        }
    }

    $entry = $data[$key] ?? ['minute' => $minute, 'count' => 0];
    $entry['count'] = (int) ($entry['count'] ?? 0) + 1;
    $entry['minute'] = $minute;
    $data[$key] = $entry;

    rewind($handle);
    ftruncate($handle, 0);
    fwrite($handle, json_encode($data, JSON_UNESCAPED_UNICODE));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    return $entry['count'] <= 120;
}

if (!track_rate_allowed()) {
    http_response_code(204);
    exit;
}

$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 4096) {
    http_response_code(204);
    exit;
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(204);
    exit;
}

$type = (string) ($payload['type'] ?? '');
if (!in_array($type, ['pageview', 'section_view', 'click', 'form_submit'], true)) {
    http_response_code(204);
    exit;
}

$path = analytics_clean($payload['path'] ?? '/', 180);
if ($path === '' || $path[0] !== '/') {
    $path = '/';
}
if ($path === '/index.html') {
    $path = '/';
}

$referrer = '';
if (!empty($payload['referrer'])) {
    $host = parse_url((string) $payload['referrer'], PHP_URL_HOST);
    if (is_string($host) && $host !== '') {
        $referrer = analytics_clean($host, 100);
    }
}

$device = (string) ($payload['device'] ?? 'desktop');
if (!in_array($device, ['mobile', 'tablet', 'desktop'], true)) {
    $device = 'desktop';
}

$visitorId = strtolower(trim((string) ($payload['visitor_id'] ?? '')));
$visitor = preg_match('/^[a-f0-9]{32}$/', $visitorId) ? $visitorId : analytics_visitor_hash();

$utmSource = analytics_clean($payload['utm_source'] ?? '', 80);
$utmMedium = analytics_clean($payload['utm_medium'] ?? '', 80);
$utmCampaign = analytics_clean($payload['utm_campaign'] ?? '', 120);
$clientSource = analytics_clean($payload['source'] ?? '', 100);
$source = analytics_classify_source($clientSource !== '' ? $clientSource : $utmSource, $referrer);

$event = [
    'ts' => time(),
    'type' => $type,
    'path' => $path,
    'section' => analytics_clean($payload['section'] ?? '', 80),
    'label' => analytics_clean($payload['label'] ?? '', 100),
    'detail' => analytics_clean($payload['detail'] ?? '', 120),
    'visitor' => $visitor,
    'device' => $device,
    'referrer' => $referrer,
    'source' => $source,
    'utm_source' => $utmSource,
    'utm_medium' => $utmMedium,
    'utm_campaign' => $utmCampaign,
];

analytics_store_event($event);
if (random_int(1, 100) === 1) {
    analytics_cleanup();
}
http_response_code(204);
