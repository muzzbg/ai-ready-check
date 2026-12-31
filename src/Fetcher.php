<?php
declare(strict_types=1);

namespace AiReadyCheck;

/** A problem we can explain to the visitor in plain words. */
final class CheckError extends \RuntimeException
{
}

/**
 * Downloads public web pages safely.
 *
 * Visitors choose the address, so this class must never be usable to reach
 * the server's own network. Every hop is resolved, checked and pinned.
 */
final class Fetcher
{
    private const MAX_REDIRECTS = 5;
    private const USER_AGENT = 'Mozilla/5.0 (compatible; AIReadyCheck/1.0)';

    /** @param bool $allowPrivate Only for the automated tests. */
    public function __construct(private bool $allowPrivate = false)
    {
    }

    public static function normaliseUrl(string $input): string
    {
        $input = trim($input);
        if ($input === '' || strlen($input) > 2000 || preg_match('/[\s\x00-\x1f\x7f\\\\]/', $input)) {
            throw new CheckError('Please enter a website address, such as www.yourbusiness.com.');
        }
        if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $input)) {
            $input = 'https://' . $input;
        }
        $parts = parse_url($input);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(rtrim($parts['host'] ?? '', '.'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new CheckError('That does not look like a website address. Try something like www.yourbusiness.com.');
        }
        if (preg_match('/[^\x20-\x7e]/', $host)) {
            $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($host) : false;
            if ($ascii === false) {
                throw new CheckError('Please enter the address in its xn-- form. This server cannot convert it.');
            }
            $host = $ascii;
        }
        $isIpv6 = $host[0] === '[';
        if (!$isIpv6 && !preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/', $host)) {
            throw new CheckError('That does not look like a website address. Try something like www.yourbusiness.com.');
        }
        $url = $scheme . '://' . $host;
        if (isset($parts['port'])) {
            $url .= ':' . $parts['port'];
        }
        $url .= $parts['path'] ?? '/';
        if (isset($parts['query'])) {
            $url .= '?' . $parts['query'];
        }
        return $url;
    }

    public static function isPublicIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            // Only 2000::/3 is public IPv6. Refuse the ranges in it that can wrap an IPv4 address.
            if ((ord($packed[0]) & 0xe0) !== 0x20) {
                return false;
            }
            $start = bin2hex(substr($packed, 0, 4));
            if (str_starts_with($start, '2002') || $start === '20010000' || $start === '20010db8') {
                return false;
            }
            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        [$a, $b, $c] = array_map('intval', explode('.', $ip));
        return !(
            $a === 0 || $a === 10 || $a === 127 || $a >= 224
            || ($a === 100 && $b >= 64 && $b <= 127)
            || ($a === 169 && $b === 254)
            || ($a === 192 && $b === 0 && ($c === 0 || $c === 2))
            || ($a === 198 && ($b === 18 || $b === 19))
        );
    }

    /** @return array{url:string,status:int,headers:array<string,string>,body:string} */
    public function get(string $url, int $maxBytes = 2_000_000): array
    {
        $deadline = microtime(true) + 15;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = $this->request($url, $maxBytes, max(1, (int) ceil($deadline - microtime(true))));
            $location = $response['headers']['location'] ?? '';
            if ($location === '' || !in_array($response['status'], [301, 302, 303, 307, 308], true)) {
                return $response;
            }
            $url = self::normaliseUrl(self::resolve($url, $location));
            if (microtime(true) > $deadline) {
                break;
            }
        }
        throw new CheckError('That site redirects too many times, so we could not check it.');
    }

    public static function resolve(string $base, string $target): string
    {
        $target = trim($target);
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $target)) {
            return $target;
        }
        $parts = parse_url($base);
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($target, '//')) {
            return $parts['scheme'] . ':' . $target;
        }
        if (str_starts_with($target, '/')) {
            return $origin . $target;
        }
        $path = $parts['path'] ?? '/';
        if (str_starts_with($target, '?')) {
            return $origin . $path . $target;
        }
        return $origin . substr($path, 0, (int) strrpos($path, '/') + 1) . $target;
    }

    /** @return list<string> */
    private function lookup(string $host): array
    {
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP)) {
            return [$bare];
        }
        $ips = gethostbynamel($host) ?: [];
        if ($ips === []) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
                $ips[] = $record['ipv6'];
            }
        }
        return $ips;
    }

    private function request(string $url, int $maxBytes, int $timeout): array
    {
        $parts = parse_url($url);
        $host = $parts['host'];
        $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);
        if (!$this->allowPrivate && !in_array($port, [80, 443], true)) {
            throw new CheckError('Only normal public websites can be checked.');
        }
        $ips = $this->lookup($host);
        if ($ips === []) {
            throw new CheckError('We could not find that website. Please check the spelling.');
        }
        foreach ($ips as $ip) {
            if (!$this->allowPrivate && !self::isPublicIp($ip)) {
                throw new CheckError('Only normal public websites can be checked.');
            }
        }
        $ip = $ips[0];
        $headers = [];
        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            // Connect to the address we just checked, whatever DNS says next.
            CURLOPT_RESOLVE => [trim($host, '[]') . ":$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)],
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,text/plain;q=0.9,*/*;q=0.5'],
            CURLOPT_HEADERFUNCTION => function ($c, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower(trim($name));
                    $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . trim($value) : trim($value);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($c, string $chunk) use (&$body, $maxBytes): int {
                $body .= substr($chunk, 0, max(0, $maxBytes - strlen($body)));
                return strlen($body) >= $maxBytes ? 0 : strlen($chunk);
            },
        ]);
        curl_exec($curl);
        $error = curl_errno($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        unset($curl);

        $stoppedAtLimit = $error === CURLE_WRITE_ERROR && strlen($body) >= $maxBytes;
        if ($error !== 0 && !$stoppedAtLimit) {
            throw new CheckError(match ($error) {
                CURLE_OPERATION_TIMEOUTED => 'That website took too long to answer. Please try again in a minute.',
                CURLE_SSL_CACERT, CURLE_SSL_CONNECT_ERROR, CURLE_SSL_PEER_CERTIFICATE => 'That website has a problem with its security certificate, so we could not check it.',
                default => 'We could not connect to that website. Please check the address and try again.',
            });
        }
        return ['url' => $url, 'status' => $status, 'headers' => $headers, 'body' => $body];
    }
}
