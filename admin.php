<?php
declare(strict_types=1);

namespace AiReadyCheck;

require __DIR__ . '/src/app.php';
start();

$settings = settings();
$hash = $settings['password'] ?? '';
$error = '';
$errors = [];
$loggedIn = $hash !== '' && hash_equals(hash('sha256', $hash), (string) ($_SESSION['admin'] ?? ''));
$ready = store()->isWritable();

/** Accepts only https/http web links (and mailto where allowed). */
function cleanLink(string $value, bool $mail = false): ?string
{
    if ($value === '') {
        return '';
    }
    if ($mail && preg_match('/^mailto:(.+)$/i', $value, $m)) {
        return filter_var($m[1], FILTER_VALIDATE_EMAIL) ? $value : null;
    }
    if ($mail && filter_var($value, FILTER_VALIDATE_EMAIL)) {
        return 'mailto:' . $value;
    }
    return filter_var($value, FILTER_VALIDATE_URL) && preg_match('~^https?://~i', $value) ? $value : null;
}

/** Stops spreadsheets running a cell that starts like a formula. */
function csvCell(string|int $value): string
{
    $value = (string) $value;
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
}

$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? input('action') : '';
if ($action !== '' && !csrfOk()) {
    $error = 'This page was open for too long. Please try again.';
} elseif ($action === 'setup' && $hash === '' && $ready) {
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    if (mb_strlen($password) < 10) {
        $error = 'Please use at least 10 characters.';
    } else {
        $saved = false;
        $new = password_hash($password, PASSWORD_DEFAULT);
        store()->update('settings', static function (array $data) use ($new, &$saved): array {
            if (empty($data['password'])) {
                $data['password'] = $new;
                $saved = true;
            }
            return $data;
        });
        if ($saved) {
            session_regenerate_id(true);
            $_SESSION['admin'] = hash('sha256', $new);
        }
        redirect('admin.php');
    }
} elseif ($action === 'login' && $hash !== '') {
    if (!store()->allow('login', visitor(), 5, 900)) {
        $error = 'Too many wrong tries. Please wait 15 minutes.';
    } elseif (password_verify(is_string($_POST['password'] ?? null) ? $_POST['password'] : '', $hash)) {
        store()->clear('login', visitor());
        session_regenerate_id(true);
        $_SESSION['admin'] = hash('sha256', $hash);
        redirect('admin.php');
    } else {
        $error = 'That password is not right.';
    }
} elseif ($loggedIn && $action === 'logout') {
    unset($_SESSION['admin']);
    session_regenerate_id(true);
    redirect('admin.php');
} elseif ($loggedIn && $action === 'save') {
    $new = [
        'name' => mb_substr(input('name'), 0, 60) ?: DEFAULTS['name'],
        'logo' => cleanLink(input('logo')),
        'primary' => strtoupper(input('primary')),
        'accent' => strtoupper(input('accent')),
        'contact' => cleanLink(input('contact'), true),
        'privacy' => cleanLink(input('privacy')),
        'lead_email' => input('lead_email'),
        'from_email' => input('from_email'),
        'credit' => isset($_POST['credit']),
    ];
    foreach (['logo' => 'The logo must be a full image address starting with https://.', 'contact' => 'The contact link must be an email address or start with https://.', 'privacy' => 'The privacy link must start with https://.'] as $key => $message) {
        if ($new[$key] === null) {
            $errors[$key] = $message;
            $new[$key] = input($key);
        }
    }
    foreach (['primary', 'accent'] as $key) {
        if (!preg_match('/^#[0-9A-F]{6}$/', $new[$key])) {
            $errors[$key] = 'Please pick a colour.';
            $new[$key] = DEFAULTS[$key];
        }
    }
    foreach (['lead_email', 'from_email'] as $key) {
        if ($new[$key] !== '' && !filter_var($new[$key], FILTER_VALIDATE_EMAIL)) {
            $errors[$key] = 'Please check this email address.';
        }
    }
    if ($errors) {
        $error = 'Nothing was saved. Please fix the marked fields.';
        $settings = array_merge($settings, $new);
    } else {
        store()->update('settings', static fn (array $data): array => array_merge($data, $new));
        $_SESSION['saved'] = true;
        redirect('admin.php');
    }
} elseif ($loggedIn && $action === 'delete') {
    $id = input('id');
    store()->update('leads', static fn (array $leads): array => array_values(array_filter($leads, static fn (array $lead): bool => $lead['id'] !== $id)));
    redirect('admin.php#leads');
} elseif ($loggedIn && $action === 'export') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="ai-ready-check-leads.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Date (UTC)', 'Email', 'Website', 'Score', 'Top fixes'], ',', '"', '');
    foreach (store()->read('leads') as $lead) {
        fputcsv($out, array_map(__NAMESPACE__ . '\csvCell', [$lead['date'], $lead['email'], $lead['url'], $lead['score'], $lead['fixes']]), ',', '"', '');
    }
    exit;
}

$saved = !empty($_SESSION['saved']);
unset($_SESSION['saved']);
$field = static function (string $key, string $label, string $help, string $type = 'text') use (&$settings, $errors): void {
    $bad = isset($errors[$key]);
    echo '<div class="row"><label for="' . $key . '">' . e($label) . '</label><input id="' . $key . '" name="' . $key . '" type="' . $type . '" value="' . e($settings[$key]) . '" aria-describedby="' . $key . '-help"' . ($bad ? ' aria-invalid="true"' : '') . '>'
        . '<p class="small" id="' . $key . '-help">' . ($bad ? '<b>' . e($errors[$key]) . '</b> ' : '') . e($help) . '</p></div>';
};

pageTop('Settings and leads | ' . $settings['name'], array_merge($settings, $errors ? ['primary' => DEFAULTS['primary'], 'accent' => DEFAULTS['accent']] : []), true);
?>
<div class="band"><header class="wrap top"><span class="wordmark">Settings and leads</span>
<div class="top-actions"><a class="toplink" href="./">View checker</a><?php if ($loggedIn): ?><form method="post"><?= csrfField() ?><button class="linklike" name="action" value="logout">Log out</button></form><?php endif ?></div></header></div>
<main class="wrap admin">
<?php if ($error): ?><p class="notice bad" role="alert"><?= e($error) ?></p><?php endif ?>
<?php if ($saved): ?><p class="notice" role="status">Your settings are saved.</p><?php endif ?>
<?php if (!$ready): ?>
<h1>One thing to fix first</h1><p>This server cannot write to the <b>data</b> folder. In your hosting file manager, set its permissions to 755 (or 775), then reload this page.</p>
<?php elseif ($hash === ''): ?>
<h1>Choose a password</h1><p>This protects your settings and leads. Do it now: until you do, anyone who opens this page could choose it.</p>
<form method="post" class="narrow"><?= csrfField() ?><div class="row"><label for="password">New password</label><input id="password" name="password" type="password" autocomplete="new-password" required minlength="10"><p class="small">At least 10 characters.</p></div><button class="button solid" name="action" value="setup">Save password</button></form>
<?php elseif (!$loggedIn): ?>
<h1>Log in</h1>
<form method="post" class="narrow"><?= csrfField() ?><div class="row"><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" required></div><button class="button solid" name="action" value="login">Log in</button></form>
<?php else: $leads = array_reverse(store()->read('leads')); ?>
<section id="leads"><div class="section-head"><h1>Leads (<?= count($leads) ?>)</h1><?php if ($leads): ?><form method="post"><?= csrfField() ?><button class="button solid" name="action" value="export">Download as CSV</button></form><?php endif ?></div>
<?php if (!$leads): ?><p>No leads yet. When someone asks for a report, their email, website and score will show here.</p><?php else: ?>
<div class="scroll"><table><thead><tr><th>Date (UTC)</th><th>Email</th><th>Website</th><th class="num">Score</th><th>Top fixes</th><th><span class="hide">Delete</span></th></tr></thead><tbody>
<?php foreach ($leads as $lead): ?><tr><td><?= e($lead['date']) ?></td><td><a href="mailto:<?= e($lead['email']) ?>"><?= e($lead['email']) ?></a></td><td><?= e($lead['host']) ?></td><td class="num"><?= e($lead['score']) ?></td><td><?= e($lead['fixes']) ?></td>
<td><form method="post" data-confirm="Delete this lead? This cannot be undone."><?= csrfField() ?><input type="hidden" name="id" value="<?= e($lead['id']) ?>"><button class="linklike" name="action" value="delete" aria-label="Delete <?= e($lead['email']) ?>">Delete</button></form></td></tr><?php endforeach ?>
</tbody></table></div><?php endif ?></section>
<section><h2>Your branding</h2>
<form method="post" class="settings"><?= csrfField() ?>
<?php
$field('name', 'Business name', 'Shown at the top when there is no logo, and in emails.');
$field('logo', 'Logo address', 'The full https:// address of your logo image. Leave empty to show your business name.');
$field('primary', 'Main colour', 'The large band at the top.', 'color');
$field('accent', 'Accent colour', 'The main button and the report box.', 'color');
$field('contact', '"Talk to an expert" link', 'Your contact page or email address. Leave empty to hide the button.');
$field('privacy', 'Privacy policy link', 'Shown under the email box. Add this if you collect leads.');
$field('lead_email', 'Send new leads to', 'We email you each time someone asks for a report.', 'email');
$field('from_email', 'Send reports from', 'Use an address on this website\'s own domain, or emails may go to spam.', 'email');
?>
<div class="row check-row"><input id="credit" name="credit" type="checkbox"<?= $settings['credit'] ? ' checked' : '' ?>><label for="credit">Show the small "Made by Muzz" link</label></div>
<button class="button solid" name="action" value="save">Save settings</button></form></section>
<?php endif ?>
</main>
</body>
</html>
