<?php
declare(strict_types=1);

namespace AiReadyCheck;

require __DIR__ . '/src/app.php';
start();

$settings = settings();
$result = isset($_GET['result']) ? ($_SESSION['result'] ?? null) : null;
$error = '';
$typed = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = input('action');
    if (!csrfOk()) {
        $error = 'This page was open for too long. Please try again.';
    } elseif (!store()->isWritable()) {
        $error = 'This checker is not set up yet. The site owner needs to make the data folder writable.';
    } elseif ($action === 'check') {
        $typed = input('site');
        try {
            Fetcher::normaliseUrl($typed);
            if (!store()->allow('check', visitor(), 10, 3600)) {
                throw new CheckError('You have run 10 checks this hour. Please come back a little later.');
            }
            // Let the visitor's other tabs load while we wait for the website.
            session_write_close();
            $checked = Analyzer::scan(new Fetcher(\defined('ARC_ALLOW_PRIVATE') && \ARC_ALLOW_PRIVATE), $typed);
            session_start();
            $_SESSION['result'] = $checked;
            unset($_SESSION['report']);
            redirect('?result=1');
        } catch (CheckError $problem) {
            $error = $problem->getMessage();
        }
    } elseif ($action === 'report' && ($result = $_SESSION['result'] ?? null) !== null) {
        $typed = input('email');
        if (strlen($typed) > 254 || !filter_var($typed, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please check your email address.';
        } elseif (!store()->allow('report', visitor(), 3, 3600)) {
            $error = 'You have asked for 3 reports this hour. Please come back a little later.';
        } else {
            $lead = [
                'id' => bin2hex(random_bytes(8)),
                'date' => gmdate('Y-m-d H:i'),
                'email' => $typed,
                'host' => $result['host'],
                'url' => $result['url'],
                'score' => $result['score'],
                'fixes' => implode('; ', array_column($result['fixes'], 'title')),
            ];
            store()->update('leads', static function (array $leads) use ($lead): array {
                $leads[] = $lead;
                return $leads;
            });
            Mailer::lead($lead, $settings);
            $_SESSION['report'] = Mailer::report($typed, $result, $settings) ? 'sent' : 'shown';
            redirect('?result=1#report');
        }
    }
}

if (isset($_GET['result']) && $result === null && $error === '') {
    redirect('./');
}
$report = $result !== null ? ($_SESSION['report'] ?? '') : '';
$contact = static fn (string $class): string => $settings['contact'] !== ''
    ? '<a class="' . $class . '" href="' . e($settings['contact']) . '">Talk to an expert</a>' : '';

pageTop($result ? "{$result['host']} scored {$result['score']} | {$settings['name']}" : "Can AI read your website? | {$settings['name']}", $settings, $result !== null);
if ($result === null): ?>
<div class="band">
<header class="wrap top"><?= brand($settings) ?><?= $contact('toplink') ?></header>
<main class="wrap hero">
<div class="hero-copy">
<h1>Can AI read your website?</h1>
<p class="lead">Enter your address to get a score out of 100 and the five fixes that will help ChatGPT, Claude and Perplexity understand your business.</p>
<form method="post" action="./" data-busy="Checking...">
<?= csrfField() ?><input type="hidden" name="action" value="check">
<label for="site">Your website address</label>
<div class="field">
<input id="site" name="site" type="text" inputmode="url" autocomplete="url" autocapitalize="none" spellcheck="false" required maxlength="2000" placeholder="www.yourbusiness.com" value="<?= e($typed) ?>"<?= $error ? ' aria-invalid="true" aria-describedby="error"' : '' ?>>
<button class="button accent" type="submit">Check my site</button>
</div>
<?php if ($error): ?><p class="error" id="error" role="alert"><?= e($error) ?></p><?php else: ?><p class="small">Free. No account needed to see your score.</p><?php endif ?>
</form>
</div>
<div class="sees" role="img" aria-label="A plumber's web page. The parts AI can read are highlighted and the parts it cannot read are empty outlines.">
<div class="sees-bar"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18"/></svg>What AI sees on your page</div>
<div class="sees-page">
<p class="sees-title"><mark>Emergency plumber, open 24/7</mark></p>
<p><mark>We fix leaks, boilers and blocked drains.</mark></p>
<div class="sees-gaps"><div>Services list<strong>Not readable</strong></div><div>Address and phone<strong>Not readable</strong></div></div>
<div class="sees-key"><span><i class="key-on"></i>AI can read this</span><span><i class="key-off"></i>AI misses this</span></div>
</div>
</div>
</main>
</div>
<section class="wrap checks">
<div class="checks-intro"><h2>What we check</h2>
<p>The score shows how well AI tools can read and understand the page you enter. It does not show whether they already recommend you.</p></div>
<dl>
<div><dt>AI access</dt><dd>Are AI crawlers allowed to visit your site?</dd></div>
<div><dt>Readable content</dt><dd>Does your text appear without JavaScript?</dd></div>
<div><dt>Business details</dt><dd>Are your name, address and phone clearly marked?</dd></div>
<div><dt>Page structure</dt><dd>Do your headings and answers make sense on their own?</dd></div>
<div><dt>Trust signals</dt><dd>Can AI find your reviews and who runs the business?</dd></div>
</dl>
</section>
<?php else: ?>
<div class="band">
<header class="wrap top"><?= brand($settings) ?><a class="toplink" href="./">Check another site</a></header>
<div class="wrap score">
<p class="score-number"><strong><?= e($result['score']) ?></strong> <span>out of 100</span></p>
<div class="score-copy">
<p class="site"><?= e($result['url']) ?></p>
<h1><?= e($result['headline']) ?></h1>
<p class="lead"><?= e($result['summary']) ?></p>
</div>
</div>
</div>
<main>
<section class="wrap detail">
<div class="areas"><h2>Your score by area</h2>
<?php foreach ($result['areas'] as $area): ?>
<div class="area"><p><b><?= e($area['name']) ?></b><span><b><?= e($area['got']) ?></b> of <?= e($area['max']) ?>, <?= e($area['word']) ?></span></p>
<svg class="bar" aria-hidden="true" width="100%" height="14"><rect class="bar-on" width="<?= round($area['got'] / $area['max'] * 100) ?>%" height="14" rx="7"/></svg></div>
<?php endforeach ?>
</div>
<div class="fixes"><h2><?= count($result['fixes']) === 5 ? 'Your top five fixes' : ($result['fixes'] ? 'What to fix' : 'Nothing to fix') ?></h2>
<?php if (!$result['fixes']): ?><p>This page passed every check.</p><?php endif ?>
<ol>
<?php foreach ($result['fixes'] as $fix): $points = $fix['max'] - $fix['got']; ?>
<li><div><h3><?= e($fix['title']) ?></h3><p><?= e($fix['finding']) ?></p></div><span class="points">+<?= $points ?> <?= $points === 1 ? 'point' : 'points' ?></span></li>
<?php endforeach ?>
</ol></div>
</section>
<section class="wrap" id="report">
<?php if ($report === ''): ?>
<div class="get">
<div class="get-copy"><h2>Get the full report</h2><p>Every check we ran, with instructions you can give to your web developer.</p></div>
<form method="post" action="?result=1#report" data-busy="Sending...">
<?= csrfField() ?><input type="hidden" name="action" value="report">
<label for="email">Your email</label>
<div class="field"><input id="email" name="email" type="email" autocomplete="email" required maxlength="254" placeholder="you@yourbusiness.com" value="<?= e($typed) ?>"<?= $error ? ' aria-invalid="true" aria-describedby="error"' : '' ?>>
<button class="button dark" type="submit">Email my report</button></div>
<?php if ($error): ?><p class="error" id="error" role="alert"><?= e($error) ?></p><?php endif ?>
<p class="small">We will send your report and may email you once about the results.<?php if ($settings['privacy'] !== ''): ?> <a href="<?= e($settings['privacy']) ?>">Privacy policy</a><?php endif ?></p>
</form>
</div>
<?php else: ?>
<div class="get done" role="status"><h2>Here is your full report</h2>
<p><?= $report === 'sent' ? 'We have also emailed you a copy. If you cannot see it, check your spam folder.' : 'We could not send the email, but everything is below. You can print it or save it as a PDF.' ?></p>
<button class="button dark" type="button" data-print>Print or save as PDF</button></div>
<div class="report">
<?php foreach ($result['areas'] as $key => $area): ?>
<h2><?= e($area['name']) ?>: <?= e($area['got']) ?> of <?= e($area['max']) ?></h2>
<?php foreach ($result['checks'] as $check): if ($check['area'] !== $key) { continue; } $passed = $check['got'] === $check['max']; ?>
<div class="check"><p class="check-state"><?= $passed ? 'Passed' : e($check['got']) . ' of ' . e($check['max']) ?></p>
<div><p><?php if (!$passed): ?><b><?= e($check['title']) ?>.</b> <?php endif ?><?= e($check['finding']) ?></p><?php if (!$passed): ?><p><b>How to fix it:</b> <?= e($check['how']) ?></p><?php endif ?></div></div>
<?php endforeach; endforeach ?>
<h2>Good to know</h2>
<?php foreach ($result['notes'] as $note): ?><p><?= e($note) ?></p><?php endforeach ?>
<p>Checked on <?= e($result['date']) ?>.</p>
</div>
<?php endif ?>
<?php if ($settings['contact'] !== ''): ?><div class="help"><p>Would you rather have someone fix it for you?</p><?= $contact('button solid') ?></div><?php endif ?>
</section>
</main>
<?php endif ?>
<footer class="foot"><div class="wrap"><span>This score measures how readable one page is. It does not show whether AI tools recommend you.</span>
<?php if ($settings['credit']): ?><a href="https://www.tiktok.com/@muzzbg" rel="noopener">Made by Muzz</a><?php endif ?></div></footer>
</body>
</html>
