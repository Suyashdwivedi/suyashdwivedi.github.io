<?php
// img-proxy.php: fetches images from diff.wikimedia.org / WordPress CDN with CORS headers
// so HTML5 <canvas> can export PNGs without SecurityError tainting.
// Locked strictly to diff.wikimedia.org and *.wp.com image URLs.

$u = $_GET['u'] ?? '';
$parts = parse_url($u);
$host = $parts['host'] ?? '';
$scheme = $parts['scheme'] ?? '';

if ($scheme !== 'https' || !preg_match('/^(diff\.wikimedia\.org|i[0-3]\.wp\.com)$/i', $host)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid image host';
    exit;
}

$ch = curl_init($u);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS => 3,
    CURLOPT_TIMEOUT => 12,
    CURLOPT_USERAGENT => 'wiki-dyk.toolforge.org (https://meta.wikimedia.org/wiki/User:Suyash.dwivedi)',
]);
$data = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$type = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
curl_close($ch);

if ($code !== 200 || !$data || !preg_match('~^image/(jpeg|png|webp|gif)~i', (string)$type)) {
    http_response_code(502);
    exit;
}

header('Content-Type: ' . $type);
header('Cache-Control: public, max-age=86400');
header('Access-Control-Allow-Origin: *');
echo $data;