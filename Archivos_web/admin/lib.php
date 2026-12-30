<?php
declare(strict_types=1);

if (!defined('ADMIN_DATA_DIR')) {
    define('ADMIN_DATA_DIR', __DIR__ . '/data/analytics');
}

function admin_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $file = __DIR__ . '/config.local.php';
    $config = is_file($file) ? require $file : [];
    if (!is_array($config)) {
        $config = [];
    }
    return $config;
}

function admin_config_value(string $key, mixed $default = null): mixed
{
    $config = admin_config();
    return $config[$key] ?? $default;
}

function analytics_dir(): string
{
    $dir = ADMIN_DATA_DIR;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function analytics_clean(mixed $value, int $max = 100): string
{
    $text = trim((string) $value);
    $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $max, 'UTF-8');
    }
    return substr($text, 0, $max);
}

function analytics_salt(): string
{
    $file = analytics_dir() . '/salt.txt';
    if (!is_file($file)) {
        @file_put_contents($file, bin2hex(random_bytes(24)), LOCK_EX);
    }
    $salt = trim((string) @file_get_contents($file));
    if ($salt === '') {
        return 'nerisatech-analytics-fallback-salt';
    }
    return $salt;
}

function analytics_visitor_hash(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return substr(hash('sha256', $ip . '|' . $ua . '|' . date('Y-m-d') . '|' . analytics_salt()), 0, 24);
}

function analytics_store_event(array $event): bool
{
    $dir = analytics_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        return false;
    }
    $file = $dir . '/events-' . date('Y-m') . '.jsonl';
    $line = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line === false) {
        return false;
    }
    $handle = @fopen($file, 'ab');
    if (!$handle) {
        return false;
    }
    $ok = false;
    if (flock($handle, LOCK_EX)) {
        $ok = fwrite($handle, $line . "\n") !== false;
        fflush($handle);
        flock($handle, LOCK_UN);
    }
    fclose($handle);
    return $ok;
}

function analytics_cleanup(): void
{
    $cutoff = (new DateTimeImmutable('first day of -6 months'))->format('Y-m');
    $files = glob(analytics_dir() . '/events-*.jsonl') ?: [];
    foreach ($files as $file) {
        if (preg_match('/events-(\d{4}-\d{2})\.jsonl$/', $file, $match) && $match[1] < $cutoff) {
            @unlink($file);
        }
    }
}

function analytics_read_events(DateTimeImmutable $from, DateTimeImmutable $to): array
{
    analytics_cleanup();
    $events = [];
    $cursor = $from->modify('first day of this month');
    $last = $to->modify('first day of this month');
    $fromTs = $from->getTimestamp();
    $toTs = $to->getTimestamp();

    while ($cursor <= $last) {
        $file = analytics_dir() . '/events-' . $cursor->format('Y-m') . '.jsonl';
        if (is_file($file)) {
            $handle = @fopen($file, 'rb');
            if ($handle) {
                while (($line = fgets($handle)) !== false) {
                    $decoded = json_decode(trim($line), true);
                    if (!is_array($decoded)) {
                        continue;
                    }
                    $ts = (int) ($decoded['ts'] ?? 0);
                    if ($ts >= $fromTs && $ts <= $toTs) {
                        $events[] = $decoded;
                    }
                }
                fclose($handle);
            }
        }
        $cursor = $cursor->modify('+1 month');
    }

    usort($events, static fn ($a, $b) => ((int) ($a['ts'] ?? 0)) <=> ((int) ($b['ts'] ?? 0)));
    return $events;
}

function analytics_summary(array $events): array
{
    $pageviews = 0;
    $clicks = 0;
    $forms = 0;
    $sectionViews = 0;
    $visitors = [];
    $sections = [];

    foreach ($events as $event) {
        $type = (string) ($event['type'] ?? '');
        if ($type === 'pageview') {
            $pageviews++;
            $visitor = (string) ($event['visitor'] ?? '');
            if ($visitor !== '') {
                $visitors[$visitor] = true;
            }
        } elseif ($type === 'click') {
            $clicks++;
        } elseif ($type === 'form_submit') {
            $forms++;
        } elseif ($type === 'section_view') {
            $sectionViews++;
            $section = (string) ($event['section'] ?? '');
            if ($section !== '') {
                $sections[$section] = ($sections[$section] ?? 0) + 1;
            }
        }
    }

    arsort($sections);
    $topSection = $sections ? (string) array_key_first($sections) : '';

    return [
        'pageviews' => $pageviews,
        'visitors' => count($visitors),
        'clicks' => $clicks,
        'forms' => $forms,
        'section_views' => $sectionViews,
        'top_section' => $topSection,
        'returning' => analytics_returning_visitors($events),
    ];
}

function analytics_daily(array $events, int $days): array
{
    $start = (new DateTimeImmutable('today'))->sub(new DateInterval('P' . max(1, $days - 1) . 'D'));
    $daily = [];
    for ($i = 0; $i < $days; $i++) {
        $date = $start->add(new DateInterval('P' . $i . 'D'))->format('Y-m-d');
        $daily[$date] = ['date' => $date, 'pageviews' => 0, 'clicks' => 0, 'visitors' => []];
    }

    foreach ($events as $event) {
        $date = date('Y-m-d', (int) ($event['ts'] ?? 0));
        if (!isset($daily[$date])) {
            continue;
        }
        $type = (string) ($event['type'] ?? '');
        if ($type === 'pageview') {
            $daily[$date]['pageviews']++;
            $visitor = (string) ($event['visitor'] ?? '');
            if ($visitor !== '') {
                $daily[$date]['visitors'][$visitor] = true;
            }
        } elseif ($type === 'click') {
            $daily[$date]['clicks']++;
        }
    }

    foreach ($daily as &$row) {
        $row['visitors'] = count($row['visitors']);
    }
    unset($row);

    return array_values($daily);
}

function analytics_breakdown(array $events, string $type, string $field, int $limit = 10): array
{
    $counts = [];
    foreach ($events as $event) {
        if ((string) ($event['type'] ?? '') !== $type) {
            continue;
        }
        $value = trim((string) ($event[$field] ?? ''));
        if ($value === '') {
            continue;
        }
        $counts[$value] = ($counts[$value] ?? 0) + 1;
    }
    arsort($counts);
    $result = [];
    foreach (array_slice($counts, 0, $limit, true) as $label => $count) {
        $result[] = ['label' => $label, 'count' => $count];
    }
    return $result;
}

function analytics_source_slug(string $value): string
{
    $value = strtolower(trim($value));
    if ($value === '') {
        return '';
    }
    $map = [
        'ig' => 'instagram',
        'insta' => 'instagram',
        'instagram' => 'instagram',
        'fb' => 'facebook',
        'facebook' => 'facebook',
        'meta' => 'facebook',
        'tiktok' => 'tiktok',
        'tw' => 'x',
        'twitter' => 'x',
        'x' => 'x',
        'linkedin' => 'linkedin',
        'yt' => 'youtube',
        'youtube' => 'youtube',
        'pinterest' => 'pinterest',
        'whatsapp' => 'whatsapp',
        'wa' => 'whatsapp',
        'nfc' => 'nfc',
        'qr' => 'qr',
        'google' => 'google',
        'email' => 'email',
        'newsletter' => 'email',
        'direct' => 'directo',
        'directo' => 'directo',
    ];
    return $map[$value] ?? $value;
}

function analytics_classify_source(string $utmSource, string $referrer): string
{
    $source = analytics_source_slug($utmSource);
    if ($source !== '') {
        return $source;
    }
    $host = strtolower(trim($referrer));
    if ($host === '' || str_contains($host, 'nerisatech.com')) {
        return 'directo';
    }
    if (str_contains($host, 'instagram')) return 'instagram';
    if (str_contains($host, 'facebook') || str_contains($host, 'fb.com')) return 'facebook';
    if (str_contains($host, 'tiktok')) return 'tiktok';
    if ($host === 't.co' || str_contains($host, 'twitter') || $host === 'x.com') return 'x';
    if (str_contains($host, 'linkedin')) return 'linkedin';
    if (str_contains($host, 'youtube') || str_contains($host, 'youtu.be')) return 'youtube';
    if (str_contains($host, 'pinterest')) return 'pinterest';
    if (str_contains($host, 'wa.me') || str_contains($host, 'whatsapp')) return 'whatsapp';
    if (str_contains($host, 'google')) return 'google';
    return $host;
}

function analytics_event_source(array $event): string
{
    $source = analytics_source_slug((string) ($event['source'] ?? ''));
    if ($source === '') {
        $source = analytics_classify_source(
            (string) ($event['utm_source'] ?? ''),
            (string) ($event['referrer'] ?? '')
        );
    }
    return $source;
}

function analytics_source_label(string $source): string
{
    $labels = [
        'instagram' => 'Instagram',
        'facebook' => 'Facebook',
        'tiktok' => 'TikTok',
        'x' => 'X / Twitter',
        'linkedin' => 'LinkedIn',
        'youtube' => 'YouTube',
        'pinterest' => 'Pinterest',
        'whatsapp' => 'WhatsApp',
        'google' => 'Google',
        'nfc' => 'NFC',
        'qr' => 'Código QR',
        'email' => 'Email',
        'directo' => 'Directo',
    ];
    if (isset($labels[$source])) {
        return $labels[$source];
    }
    return str_contains($source, '.') ? $source : ucfirst($source);
}

function analytics_source_breakdown(array $events, int $limit = 10): array
{
    $counts = [];
    foreach ($events as $event) {
        if ((string) ($event['type'] ?? '') !== 'pageview') {
            continue;
        }
        $source = analytics_event_source($event);
        if ($source === '') {
            $source = 'directo';
        }
        $counts[$source] = ($counts[$source] ?? 0) + 1;
    }
    arsort($counts);
    $result = [];
    foreach (array_slice($counts, 0, $limit, true) as $source => $count) {
        $result[] = ['source' => $source, 'label' => analytics_source_label($source), 'count' => $count];
    }
    return $result;
}

function analytics_campaign_breakdown(array $events, int $limit = 10): array
{
    $counts = [];
    foreach ($events as $event) {
        if ((string) ($event['type'] ?? '') !== 'pageview') {
            continue;
        }
        $campaign = trim((string) ($event['utm_campaign'] ?? ''));
        if ($campaign === '') {
            continue;
        }
        $counts[$campaign] = ($counts[$campaign] ?? 0) + 1;
    }
    arsort($counts);
    $result = [];
    foreach (array_slice($counts, 0, $limit, true) as $campaign => $count) {
        $result[] = ['label' => $campaign, 'count' => $count];
    }
    return $result;
}

function analytics_returning_visitors(array $events): int
{
    $days = [];
    foreach ($events as $event) {
        if ((string) ($event['type'] ?? '') !== 'pageview') {
            continue;
        }
        $visitor = (string) ($event['visitor'] ?? '');
        if ($visitor === '') {
            continue;
        }
        $date = date('Y-m-d', (int) ($event['ts'] ?? 0));
        $days[$visitor][$date] = true;
    }
    $returning = 0;
    foreach ($days as $visitorDays) {
        if (count($visitorDays) >= 2) {
            $returning++;
        }
    }
    return $returning;
}

function analytics_visitor_summary(array $events, int $limit = 10): array
{
    $visitors = [];
    foreach ($events as $event) {
        if ((string) ($event['type'] ?? '') !== 'pageview') {
            continue;
        }
        $id = (string) ($event['visitor'] ?? '');
        if ($id === '') {
            continue;
        }
        $ts = (int) ($event['ts'] ?? 0);
        if (!isset($visitors[$id])) {
            $visitors[$id] = [
                'id' => $id,
                'pageviews' => 0,
                'days' => [],
                'first' => $ts,
                'last' => $ts,
                'source' => analytics_event_source($event),
                'device' => (string) ($event['device'] ?? ''),
            ];
        }
        $visitors[$id]['pageviews']++;
        $visitors[$id]['days'][date('Y-m-d', $ts)] = true;
        $visitors[$id]['first'] = min($visitors[$id]['first'], $ts);
        $visitors[$id]['last'] = max($visitors[$id]['last'], $ts);
    }

    $rows = [];
    foreach ($visitors as $visitor) {
        if (count($visitor['days']) < 2) {
            continue;
        }
        $visitor['days'] = count($visitor['days']);
        $visitor['source_label'] = analytics_source_label($visitor['source']);
        $rows[] = $visitor;
    }

    usort($rows, static function ($a, $b) {
        if ($a['days'] === $b['days']) {
            return $b['pageviews'] <=> $a['pageviews'];
        }
        return $b['days'] <=> $a['days'];
    });

    return array_slice($rows, 0, $limit);
}

function analytics_section_label(string $name): string
{
    $labels = [
        'header' => 'Encabezado',
        'inicio' => 'Hero / Inicio',
        'servicios' => 'Servicios',
        'proyectos' => 'Proyectos',
        'proceso' => 'Proceso',
        'nosotros' => 'Nosotros',
        'equipo' => 'Equipo · Neri + Isa',
        'problema' => 'El problema',
        'solucion' => 'La solución',
        'comparativa' => 'Comparativa',
        'redes' => 'Redes vs. web propia',
        'ejemplos' => 'Ejemplos',
        'promesa' => 'Nuestra promesa',
        'faq' => 'Preguntas frecuentes',
        'como' => 'Cómo funciona',
        'cumplimiento' => 'Cumplimiento',
        'funciones' => 'Funciones',
        'error_404' => 'Página 404',
        'contacto' => 'Contacto',
        'footer' => 'Footer',
        'flotante' => 'WhatsApp flotante',
        'global' => 'General',
    ];
    if (isset($labels[$name])) {
        return $labels[$name];
    }
    return ucwords(str_replace(['_', '-'], ' ', $name));
}

function analytics_section_order(string $name): int
{
    $order = [
        'header' => 0,
        'inicio' => 1,
        'servicios' => 2,
        'problema' => 3,
        'solucion' => 4,
        'comparativa' => 5,
        'redes' => 6,
        'ejemplos' => 7,
        'proceso' => 8,
        'como' => 9,
        'cumplimiento' => 10,
        'funciones' => 11,
        'nosotros' => 12,
        'equipo' => 13,
        'promesa' => 14,
        'faq' => 15,
        'error_404' => 16,
        'contacto' => 17,
        'footer' => 90,
        'flotante' => 91,
        'global' => 92,
    ];
    return $order[$name] ?? 50;
}

function analytics_sections(array $events): array
{
    $sections = [];
    foreach ($events as $event) {
        $name = trim((string) ($event['section'] ?? ''));
        if ($name === '') {
            continue;
        }
        $type = (string) ($event['type'] ?? '');
        if (!in_array($type, ['section_view', 'click', 'form_submit'], true)) {
            continue;
        }
        if (!isset($sections[$name])) {
            $sections[$name] = [
                'name' => $name,
                'label' => analytics_section_label($name),
                'views' => 0,
                'clicks' => 0,
                'forms' => 0,
                'score' => 0,
                'heat' => 0,
            ];
        }
        if ($type === 'section_view') {
            $sections[$name]['views']++;
        } elseif ($type === 'click') {
            $sections[$name]['clicks']++;
        } elseif ($type === 'form_submit') {
            $sections[$name]['forms']++;
        }
    }

    $max = 0;
    foreach ($sections as &$section) {
        $section['score'] = $section['views'] + ($section['clicks'] * 2) + ($section['forms'] * 2);
        $max = max($max, $section['score']);
    }
    unset($section);

    foreach ($sections as &$section) {
        $section['heat'] = $max > 0 ? (int) round(($section['score'] / $max) * 100) : 0;
    }
    unset($section);

    uksort($sections, static function ($a, $b) {
        $orderA = analytics_section_order((string) $a);
        $orderB = analytics_section_order((string) $b);
        if ($orderA === $orderB) {
            return strcmp((string) $a, (string) $b);
        }
        return $orderA <=> $orderB;
    });

    return array_values($sections);
}

function analytics_heat_color(int $heat): string
{
    $alpha = 0.10 + (max(0, min(100, $heat)) / 100) * 0.48;
    return 'rgba(0, 221, 202, ' . round($alpha, 2) . ')';
}

function analytics_campaign_links(string $baseUrl): array
{
    $links = [
        [
            'channel' => 'Instagram',
            'type' => 'Red social',
            'campaign' => 'instagram_bio',
            'params' => ['utm_source' => 'instagram', 'utm_medium' => 'social', 'utm_campaign' => 'instagram_bio'],
        ],
        [
            'channel' => 'Facebook',
            'type' => 'Red social',
            'campaign' => 'facebook',
            'params' => ['utm_source' => 'facebook', 'utm_medium' => 'social', 'utm_campaign' => 'facebook'],
        ],
        [
            'channel' => 'TikTok',
            'type' => 'Red social',
            'campaign' => 'tiktok',
            'params' => ['utm_source' => 'tiktok', 'utm_medium' => 'social', 'utm_campaign' => 'tiktok'],
        ],
        [
            'channel' => 'WhatsApp',
            'type' => 'Mensajería',
            'campaign' => 'whatsapp',
            'params' => ['utm_source' => 'whatsapp', 'utm_medium' => 'social', 'utm_campaign' => 'whatsapp'],
        ],
        [
            'channel' => 'Google',
            'type' => 'Búsqueda',
            'campaign' => 'google_business',
            'params' => ['utm_source' => 'google', 'utm_medium' => 'organic', 'utm_campaign' => 'google_business'],
        ],
        [
            'channel' => 'QR',
            'type' => 'Impreso',
            'campaign' => 'volante',
            'params' => ['utm_source' => 'qr', 'utm_medium' => 'print', 'utm_campaign' => 'volante'],
        ],
        [
            'channel' => 'NFC',
            'type' => 'Tarjeta física',
            'campaign' => 'tarjeta',
            'params' => ['utm_source' => 'nfc', 'utm_medium' => 'physical', 'utm_campaign' => 'tarjeta'],
        ],
        [
            'channel' => 'Email',
            'type' => 'Newsletter',
            'campaign' => 'newsletter',
            'params' => ['utm_source' => 'email', 'utm_medium' => 'email', 'utm_campaign' => 'newsletter'],
        ],
    ];
    foreach ($links as &$link) {
        $link['url'] = $baseUrl . '?' . http_build_query($link['params']);
    }
    unset($link);
    return $links;
}
