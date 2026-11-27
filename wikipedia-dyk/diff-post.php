<?php
// diff-post.php: fetches a Wikimedia Diff post server-side (avoids browser CORS blocks).
// Diff disabled its WordPress REST API for anonymous users (rest_disabled, HTTP 401),
// so this reads the public article HTML and returns JSON shaped like a WP REST post list:
// [ { title:{rendered}, content:{rendered}, _embedded:{"wp:featuredmedia":[{source_url}]} } ]
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

const DIFF_HOST = 'diff.wikimedia.org';
const UA = 'wiki-dyk.toolforge.org (https://meta.wikimedia.org/wiki/User:Suyash.dwivedi)';

function fail($status, $msg, $extra = []) {
    http_response_code($status);
    echo json_encode(array_merge(['error' => $msg], $extra));
    exit;
}

$u = $_GET['u'] ?? '';
$parts = parse_url($u);
$host = strtolower($parts['host'] ?? '');
$scheme = $parts['scheme'] ?? '';
$path = $parts['path'] ?? '';

if ($scheme !== 'https' || $host !== DIFF_HOST) {
    fail(400, 'Invalid Diff URL');
}
// Accepts /YYYY/MM/DD/slug/ and /lang/YYYY/MM/DD/slug/
if (!preg_match('~^/(?:[a-z]{2,3}(?:-[a-z]+)?/)?\d{4}/\d{2}/\d{2}/[^/]+~i', $path)) {
    fail(400, 'Unsupported Diff post path');
}

$pageUrl = 'https://' . DIFF_HOST . $path;

$ch = curl_init($pageUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS => 3,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_ENCODING => '',
    CURLOPT_USERAGENT => UA,
    CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml'],
]);
$html = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$final = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
curl_close($ch);

// A redirect must not leave diff.wikimedia.org
if (strtolower((string)parse_url($final, PHP_URL_HOST)) !== DIFF_HOST) {
    fail(502, 'Unexpected redirect', ['upstream' => $code]);
}
if ($code !== 200 || !$html) {
    fail(502, 'Failed to fetch Diff post', ['upstream' => $code]);
}

libxml_use_internal_errors(true);
$dom = new DOMDocument();
$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
libxml_clear_errors();
$xp = new DOMXPath($dom);

function meta($xp, $prop) {
    $n = $xp->query('//meta[@property="' . $prop . '"]/@content');
    return $n->length ? trim($n->item(0)->nodeValue) : '';
}

// Title
$title = meta($xp, 'og:title');
if ($title === '') {
    $h1 = $xp->query('//h1');
    $title = $h1->length ? trim($h1->item(0)->textContent) : '';
}
if ($title === '') {
    $t = $xp->query('//title');
    $title = $t->length ? trim($t->item(0)->textContent) : '';
}
$title = preg_replace('/\s+[|\x{2013}\x{2014}-]\s+Diff\s*$/u', '', $title);

// Content container: try several common WordPress theme selectors
$cls = function ($c) {
    return "//div[contains(concat(' ',normalize-space(@class),' '),' $c ')]";
};
$queries = [
    $cls('entry-content'),
    $cls('wp-block-post-content'),
    $cls('post-content'),
    $cls('article-content'),
    '//article',
    '//main',
];
$container = null;
foreach ($queries as $q) {
    $nodes = $xp->query($q);
    if ($nodes->length && trim($nodes->item(0)->textContent) !== '') {
        $container = $nodes->item(0);
        break;
    }
}
if (!$container) {
    fail(502, 'Could not find article content');
}

// Remove noise
foreach (['.//script', './/style', './/noscript', './/form', './/iframe'] as $q) {
    foreach (iterator_to_array($xp->query($q, $container)) as $n) {
        $n->parentNode->removeChild($n);
    }
}

// Fix images: lazy-load attributes, relative and protocol-relative URLs
foreach ($xp->query('.//img', $container) as $img) {
    $src = $img->getAttribute('src');
    foreach (['data-src', 'data-lazy-src', 'data-orig-file'] as $attr) {
        $v = $img->getAttribute($attr);
        if ($v !== '' && ($src === '' || strpos($src, 'data:') === 0)) {
            $src = $v;
        }
    }
    if (strpos($src, '//') === 0) {
        $src = 'https:' . $src;
    } elseif ($src !== '' && $src[0] === '/') {
        $src = 'https://' . DIFF_HOST . $src;
    }
    if ($src !== '') {
        $img->setAttribute('src', $src);
    }
}

$content = '';
foreach ($container->childNodes as $child) {
    $content .= $dom->saveHTML($child);
}

$post = [
    'title' => ['rendered' => htmlspecialchars($title, ENT_QUOTES, 'UTF-8')],
    'content' => ['rendered' => $content],
];
$og = meta($xp, 'og:image');
if ($og !== '') {
    $post['_embedded'] = ['wp:featuredmedia' => [['source_url' => $og]]];
}

echo json_encode([$post], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);