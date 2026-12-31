<?php
declare(strict_types=1);

namespace AiReadyCheck;

/** Sends the report to the visitor and the lead to the agency, with PHP's own mail(). */
final class Mailer
{
    public static function report(string $to, array $result, array $settings): bool
    {
        $text = "Your AI readiness report for {$result['host']}\n\n"
            . "Score: {$result['score']} out of 100\n{$result['headline']}\n{$result['summary']}\n";
        $html = '<h1 style="font-size:24px">Your AI readiness report</h1><p>' . e($result['host']) . '</p>'
            . '<p style="font-size:40px;font-weight:bold;margin:0">' . $result['score'] . ' out of 100</p>'
            . '<p><strong>' . e($result['headline']) . '</strong><br>' . e($result['summary']) . '</p>';
        foreach ($result['areas'] as $key => $area) {
            $text .= "\n\n{$area['name']}: {$area['got']} of {$area['max']}\n";
            $html .= '<h2 style="font-size:19px;margin:28px 0 8px">' . e($area['name']) . ": {$area['got']} of {$area['max']}</h2>";
            foreach ($result['checks'] as $check) {
                if ($check['area'] !== $key) {
                    continue;
                }
                $passed = $check['got'] === $check['max'];
                $text .= "\n" . ($passed ? 'Passed: ' : $check['title'] . ': ') . $check['finding'] . ($passed ? '' : "\nHow to fix it: {$check['how']}") . "\n";
                $html .= '<p style="margin:0 0 12px">' . ($passed ? 'Passed: ' : '<strong>' . e($check['title']) . '</strong><br>') . e($check['finding'])
                    . ($passed ? '' : '<br>How to fix it: ' . e($check['how'])) . '</p>';
            }
        }
        foreach ($result['notes'] as $note) {
            $text .= "\n$note\n";
            $html .= '<p>' . e($note) . '</p>';
        }
        $limits = 'This score measures how readable one page is. It does not show whether AI tools recommend you.';
        $text .= "\n$limits\n\n{$settings['name']}" . ($settings['contact'] !== '' ? "\nTalk to an expert: {$settings['contact']}" : '') . "\n";
        $html .= '<p>' . $limits . '</p><p><strong>' . e($settings['name']) . '</strong>'
            . ($settings['contact'] !== '' ? '<br><a href="' . e($settings['contact']) . '">Talk to an expert</a>' : '') . '</p>';
        return self::send($to, "Your AI readiness report for {$result['host']}", $text, $html, $settings, $settings['lead_email']);
    }

    public static function lead(array $lead, array $settings): bool
    {
        if ($settings['lead_email'] === '') {
            return false;
        }
        $text = "Someone asked for an AI readiness report.\n\nEmail: {$lead['email']}\nWebsite: {$lead['url']}\nScore: {$lead['score']} out of 100\nWeakest points: {$lead['fixes']}\n";
        return self::send($settings['lead_email'], "New lead: {$lead['host']} scored {$lead['score']}", $text, nl2br(e($text)), $settings, $lead['email']);
    }

    private static function send(string $to, string $subject, string $text, string $html, array $settings, string $replyTo): bool
    {
        $boundary = 'arc-' . bin2hex(random_bytes(12));
        $headers = ['MIME-Version' => '1.0', 'Content-Type' => "multipart/alternative; boundary=\"$boundary\""];
        if ($settings['from_email'] !== '') {
            $headers['From'] = mb_encode_mimeheader(self::oneLine($settings['name']), 'UTF-8') . ' <' . $settings['from_email'] . '>';
        }
        if ($replyTo !== '') {
            $headers['Reply-To'] = $replyTo;
        }
        $body = '';
        $page = '<!doctype html><html><body style="font-family:Arial,sans-serif;font-size:16px;line-height:1.5;color:#0B1B4D;max-width:620px">' . $html . '</body></html>';
        foreach (['text/plain' => $text, 'text/html' => $page] as $type => $part) {
            $body .= "--$boundary\r\nContent-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($part)) . "\r\n";
        }
        return @mail($to, mb_encode_mimeheader(self::oneLine($subject), 'UTF-8'), $body . "--$boundary--\r\n", $headers);
    }

    private static function oneLine(string $value): string
    {
        return trim(preg_replace('/[\r\n]+/', ' ', $value));
    }
}
