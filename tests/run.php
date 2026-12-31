<?php
/** Run with: php tests/run.php */
declare(strict_types=1);

namespace AiReadyCheck;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/src/app.php';

$failed = $count = 0;
function same(mixed $expected, mixed $actual, string $what): void
{
    global $failed, $count;
    $count++;
    if ($expected !== $actual) {
        $failed++;
        echo "FAIL $what\n  expected " . var_export($expected, true) . "\n  got      " . var_export($actual, true) . "\n";
    }
}
function refuses(callable $run, string $what): void
{
    try {
        $run();
        same('refused', 'accepted', $what);
    } catch (CheckError) {
        same(true, true, $what);
    }
}
function points(array $result): array
{
    return array_column($result['checks'], 'got', 'id');
}
function page(string $body, array $headers = [], string $url = 'https://example.com/'): array
{
    return ['url' => $url, 'status' => 200, 'headers' => $headers + ['content-type' => 'text/html; charset=utf-8'], 'body' => $body];
}
$robotsFile = static fn (string $text): array => ['url' => '', 'status' => 200, 'headers' => [], 'body' => $text];

// Addresses
same('https://example.com/', Fetcher::normaliseUrl(' Example.com '), 'adds https');
same('http://example.com/a?b=1', Fetcher::normaliseUrl('http://example.com/a?b=1#c'), 'keeps path and query');
foreach (['', 'two words', 'ftp://example.com', 'javascript:alert(1)', 'https://user:pass@example.com', "a.com\r\nX: y", 'file:///etc/passwd'] as $bad) {
    refuses(fn () => Fetcher::normaliseUrl($bad), 'refuses address ' . json_encode($bad));
}
same('https://a.com/x/z', Fetcher::resolve('https://a.com/x/y', 'z'), 'relative redirect');
same('https://b.com/', Fetcher::resolve('https://a.com/x', '//b.com/'), 'redirect without scheme');

// The server's own network must stay out of reach
foreach (['127.0.0.1', '10.0.0.5', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '255.255.255.255',
    '::1', '::', 'fe80::1', 'fc00::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::', '2001:db8::1'] as $ip) {
    same(false, Fetcher::isPublicIp($ip), "private $ip");
}
foreach (['8.8.8.8', '172.32.0.1', '192.0.66.2', '2606:4700::1111'] as $ip) {
    same(true, Fetcher::isPublicIp($ip), "public $ip");
}
foreach (['http://127.0.0.1/', 'http://localhost/', 'http://[::1]/', 'http://2130706433/', 'http://0x7f.1/', 'http://8.8.8.8:22/'] as $url) {
    refuses(fn () => (new Fetcher())->get(Fetcher::normaliseUrl($url)), "does not fetch $url");
}

// robots.txt
$robots = new Robots("User-agent: GPTBot\nDisallow: /\n\nUser-agent: *\nDisallow: /private\nAllow: /private/ok\nSitemap: https://a.com/s.xml");
same(false, $robots->allows('GPTBot', '/'), 'own group used');
same(true, $robots->allows('PerplexityBot', '/'), 'star group used');
same(false, $robots->allows('PerplexityBot', '/private/x'), 'path blocked');
same(true, $robots->allows('PerplexityBot', '/private/ok'), 'longest rule wins');
same(['https://a.com/s.xml'], $robots->sitemaps, 'finds sitemap');
same(true, (new Robots("User-agent: *\nDisallow:"))->allows('x', '/'), 'empty disallow allows all');
same(false, (new Robots("User-agent: a\nUser-agent: claude-user\nDisallow: /"))->allows('Claude-User', '/'), 'shared group, any letter case');
$wild = new Robots("User-agent: *\nDisallow: /*.pdf$");
same([false, true], [$wild->allows('x', '/a.pdf'), $wild->allows('x', '/a.pdf?x')], 'wildcards');

// A strong page scores 100
$words = str_repeat('We repair boilers and pipes for homes across the city. ', 40);
$strong = '<!doctype html><html lang="en"><head><title>Emergency plumber in Dublin | Example Plumbing</title>'
    . '<meta name="description" content="Example Plumbing fixes leaks, boilers and blocked drains for homes in Dublin.">'
    . '<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"Plumber","name":"Example Plumbing","telephone":"+353 1 555 0100","address":{"@type":"PostalAddress","addressLocality":"Dublin"}}]}</script></head>'
    . '<body><h1>Emergency plumber</h1><p>' . $words . '</p><h2>How fast can you come?</h2><p>Same day.</p><h2>Do you work weekends?</h2><p>Yes.</p>'
    . '<h2>Customer reviews</h2><img src="a.jpg" alt="A plumber"><a href="/about">About us</a><a href="/contact">Contact</a><a href="tel:+35315550100">Call</a>'
    . '<a href="/privacy">Privacy</a><a href="https://www.facebook.com/example">Facebook</a></body></html>';
$result = (new Analyzer())->analyse(page($strong), $robotsFile("User-agent: *\nAllow: /"), true, false);
same(100, $result['score'], 'strong page');
same([], $result['fixes'], 'strong page has no fixes');
same(100, array_sum(array_column($result['checks'], 'max')), 'points total 100');
same([25, 25, 20, 15, 15], array_column($result['areas'], 'max'), 'area totals');

// A page built by JavaScript scores badly
$empty = (new Analyzer())->analyse(page('<html><head></head><body><div id="root"></div><script>var a = "' . $words . '"</script></body></html>', [], 'http://example.com/'), null, false, false);
same(0, points($empty)['text'], 'script text is not page text');
same(5, count($empty['fixes']), 'five fixes');
same(15, $empty['fixes'][0]['max'], 'biggest gain first');
same([14, false], [$empty['fixes'][1]['max'], in_array('details', array_column($empty['fixes'], 'id'), true)], 'missing schema is one fix');
same(true, $empty['score'] < 25, 'weak page is under 25');

// Crawlers and noindex
$blocked = (new Analyzer())->analyse(page($strong, ['x-robots-tag' => 'noindex']), $robotsFile("User-agent: PerplexityBot\nDisallow: /\nUser-agent: GPTBot\nDisallow: /"), true, false);
same(12, points($blocked)['crawlers'], 'one search crawler blocked costs 3');
same(0, points($blocked)['noindex'], 'noindex header');
same(true, str_contains($blocked['notes'][0], 'GPTBot'), 'training crawler noted without losing points');
$missing = (new Analyzer())->analyse(page($strong), ['status' => 404, 'body' => 'x', 'headers' => [], 'url' => ''], true, false);
same(15, points($missing)['crawlers'], 'no robots.txt means allowed');

// Details that are easy to get wrong
$odd = '<html><head><title>Caf' . "\xe9" . '</title><script type="application/ld+json">{broken</script></head><body><p>In 2019-2024 we sold 12,000 items. Order 123456789012.</p></body></html>';
$oddResult = (new Analyzer())->analyse(page($odd, ['content-type' => 'text/html; charset=iso-8859-1']), null, false, false);
same(0, points($oddResult)['phone'], 'years and order numbers are not a phone');
same(0, points($oddResult)['schema'], 'broken schema is not counted');
foreach (['(01) 555 0100', '+44 20 7946 0958', '555-867-5309', '0300 1234567'] as $phone) {
    same(3, points((new Analyzer())->analyse(page("<body>Call $phone now</body>"), null, false, false))['phone'], "phone $phone");
}
$person = (new Analyzer())->analyse(page('<script type="application/ld+json">{"@type":"Person","name":"A","address":"B"}</script>'), null, false, false);
same(0, points($person)['schema'], 'a person is not a business');
$chinese = (new Analyzer())->analyse(page('<body><p>' . str_repeat('我们修理水管', 110) . '</p></body>'), null, false, false);
same(15, points($chinese)['text'], 'counts text without spaces');

// Storage
$dir = sys_get_temp_dir() . '/arc-test-' . bin2hex(random_bytes(4));
$store = new Store($dir);
$store->update('leads', static fn (array $l): array => [...$l, ['email' => 'zoë@example.com']]);
same('zoë@example.com', $store->read('leads')[0]['email'], 'saves and reads');
same(true, str_starts_with(file_get_contents("$dir/leads.php"), '<?php http_response_code(404); exit;'), 'data file is guarded');
same([true, true, false], [$store->allow('t', 'a', 2, 60), $store->allow('t', 'a', 2, 60), $store->allow('t', 'a', 2, 60)], 'limit works');
same(true, $store->allow('t', 'b', 2, 60), 'limit is per visitor');
file_put_contents("$dir/leads.php", 'damaged');
try {
    $store->update('leads', static fn (array $l): array => []);
    same('stopped', 'saved', 'damaged file is not overwritten');
} catch (\RuntimeException) {
    same('damaged', file_get_contents("$dir/leads.php"), 'damaged file is not overwritten');
}
array_map('unlink', glob("$dir/*"));
rmdir($dir);

same('#0B1B4D', textOn('#FFD21F'), 'dark text on yellow');
same('#FFFFFF', textOn('#1D4FE0'), 'white text on blue');

echo $failed ? "\n$failed of $count checks failed\n" : "All $count checks passed\n";
exit($failed ? 1 : 0);
