<?php
declare(strict_types=1);

namespace AiReadyCheck;

if (PHP_VERSION_ID < 80000) {
    exit('AI Ready Check needs PHP 8.0 or newer. You can change the PHP version in your hosting panel.');
}
foreach (['curl', 'dom', 'mbstring', 'session'] as $extension) {
    if (!extension_loaded($extension)) {
        exit("AI Ready Check needs the PHP extension \"$extension\". You can turn it on in your hosting panel.");
    }
}

require __DIR__ . '/Fetcher.php';
require __DIR__ . '/Robots.php';
require __DIR__ . '/Analyzer.php';
require __DIR__ . '/Store.php';
require __DIR__ . '/Mailer.php';

const DEFAULTS = [
    'name' => 'AI Ready Check',
    'logo' => '',
    'primary' => '#1D4FE0',
    'accent' => '#FFD21F',
    'contact' => '',
    'privacy' => '',
    'lead_email' => '',
    'from_email' => '',
    'credit' => true,
];

function store(): Store
{
    static $store = null;
    return $store ??= new Store(\defined('ARC_DATA_DIR') ? \ARC_DATA_DIR : dirname(__DIR__) . '/data');
}

/** @return array<string,mixed> */
function settings(): array
{
    return array_merge(DEFAULTS, store()->read('settings'));
}

function e(string|int|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function start(): void
{
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('ai_ready_check');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $secure]);
    ini_set('session.use_strict_mode', '1');
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' https: data:; style-src 'self' 'nonce-" . nonce()
        . "'; script-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'");
}

function nonce(): string
{
    static $nonce = null;
    return $nonce ??= bin2hex(random_bytes(12));
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
}

function csrfOk(): bool
{
    return is_string($_POST['csrf'] ?? null) && hash_equals($_SESSION['csrf'], $_POST['csrf']);
}

/** One field from a form, never an array. */
function input(string $name): string
{
    return is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';
}

function visitor(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

/** Dark or white text, whichever is easier to read on this colour. */
function textOn(string $hex): string
{
    return contrast($hex, '#FFFFFF') >= contrast($hex, '#0B1B4D') ? '#FFFFFF' : '#0B1B4D';
}

function contrast(string $a, string $b): float
{
    $light = static function (string $hex): float {
        $sum = 0.0;
        foreach ([[1, 0.2126], [3, 0.7152], [5, 0.0722]] as [$at, $weight]) {
            $c = hexdec(substr($hex, $at, 2)) / 255;
            $sum += $weight * ($c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4);
        }
        return $sum;
    };
    $x = $light($a);
    $y = $light($b);
    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}

function pageTop(string $title, array $settings, bool $private = false): void
{
    $primary = $settings['primary'];
    $accent = $settings['accent'];
    $onPrimary = textOn($primary);
    // The big score uses the accent colour only where it can be read on the main colour.
    $score = contrast($primary, $accent) >= 3 ? $accent : $onPrimary;
    // Colours that are too pale for bars and buttons on white fall back to dark blue.
    $solid = contrast($primary, '#FFFFFF') >= 3 ? $primary : '#0B1B4D';
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<?php if ($private): ?><meta name="robots" content="noindex"><?php else: ?>
<meta name="description" content="Check how well ChatGPT, Claude and Perplexity can read your website. Get a free score out of 100 and the fixes that matter most."><?php endif ?>

<link rel="stylesheet" href="assets/style.css">
<style nonce="<?= e(nonce()) ?>">:root{--primary:<?= e($primary) ?>;--on-primary:<?= e($onPrimary) ?>;--accent:<?= e($accent) ?>;--on-accent:<?= e(textOn($accent)) ?>;--score:<?= e($score) ?>;--solid:<?= e($solid) ?>;--on-solid:<?= e(textOn($solid)) ?>}</style>
<script src="assets/app.js" defer></script>
</head>
<body>
    <?php
}

function brand(array $settings): string
{
    return $settings['logo'] !== ''
        ? '<img class="logo" src="' . e($settings['logo']) . '" alt="' . e($settings['name']) . '">'
        : '<span class="wordmark">' . e($settings['name']) . '</span>';
}
