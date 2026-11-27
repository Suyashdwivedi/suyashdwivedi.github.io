<?php
// shorten.php: silently creates a w.wiki short link for a Wikimedia page via Meta-Wiki's API.
// Runs on Toolforge. If ~/oauth-token.txt exists (owner-only OAuth 2 access token), requests are
// made as that logged-in account, which avoids anonymous-only IP blocks (urlshortener-blocked).
// Results are cached on disk (outside public_html) so repeat links never hit Meta again.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');

$u = trim($_GET['u'] ?? $_POST['u'] ?? '');
$host = parse_url($u, PHP_URL_HOST);
$allowed = '/(^|\.)(wikipedia|wiktionary|wikibooks|wikiquote|wikisource|wikinews|wikiversity|wikivoyage|wikimedia|wikidata|mediawiki|diff)\.org$/i';

if (parse_url($u, PHP_URL_SCHEME) !== 'https' || !$host || !preg_match($allowed, $host) || strlen($u) > 2000) {
    http_response_code(400);
    echo json_encode(['error' => 'not a valid Wikimedia HTTPS link']);
    exit;
}

$home = dirname(__DIR__);

// Disk cache
$cacheDir = $home . '/short-cache';
if (!is_dir($cacheDir)) { @mkdir($cacheDir, 0700, true); }
$cacheFile = $cacheDir . '/' . md5($u) . '.txt';
if (is_file($cacheFile)) {
    $cached = trim((string)file_get_contents($cacheFile));
    if (preg_match('~^https://w\.wiki/[A-Za-z0-9_$-]+$~', $cached)) {
        header('Cache-Control: public, max-age=86400');
        echo json_encode(['shorturl' => $cached]);
        exit;
    }
}

$headers = [];
$tokenFile = $home . '/oauth-token.txt';
if (is_file($tokenFile)) {
    $token = trim((string)file_get_contents($tokenFile));
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
}

$ch = curl_init('https://meta.wikimedia.org/w/api.php');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 8,
    CURLOPT_USERAGENT => 'wiki-dyk.toolforge.org (https://meta.wikimedia.org/wiki/User:Suyash.dwivedi)',
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_POSTFIELDS => http_build_query([
        'action' => 'shortenurl',
        'format' => 'json',
        'url'    => $u,
    ]),
]);
$resp = curl_exec($ch);
curl_close($ch);

$data = json_decode($resp ?: '', true);
$short = $data['shortenurl']['shorturl'] ?? '';
if ($short && preg_match('~^https://w\.wiki/[A-Za-z0-9_$-]+$~', $short)) {
    @file_put_contents($cacheFile, $short);
    header('Cache-Control: public, max-age=86400');
    echo json_encode(['shorturl' => $short]);
    exit;
}

http_response_code(502);
echo json_encode(['error' => $data['error']['code'] ?? 'could not shorten URL']);
