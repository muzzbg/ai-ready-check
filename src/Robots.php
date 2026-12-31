<?php
declare(strict_types=1);

namespace AiReadyCheck;

/** Reads robots.txt the way crawlers do: most specific group, then longest rule. */
final class Robots
{
    /** @var list<array{agents:list<string>,rules:list<array{0:bool,1:string}>}> */
    private array $groups = [];
    /** @var list<string> */
    public array $sitemaps = [];

    public function __construct(string $text)
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $current = null;
        $lastWasAgent = false;
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line));
            if (!str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ($field === 'sitemap') {
                $this->sitemaps[] = $value;
            } elseif ($field === 'user-agent') {
                if (!$lastWasAgent) {
                    $this->groups[] = ['agents' => [], 'rules' => []];
                    $current = count($this->groups) - 1;
                }
                $this->groups[$current]['agents'][] = strtolower($value);
                $lastWasAgent = true;
            } elseif ($field === 'allow' || $field === 'disallow') {
                if ($current !== null && $value !== '') {
                    $this->groups[$current]['rules'][] = [$field === 'allow', $value];
                }
                $lastWasAgent = false;
            }
        }
    }

    public function allows(string $bot, string $path): bool
    {
        $rules = $this->rulesFor(strtolower($bot)) ?? $this->rulesFor('*') ?? [];
        $allowed = true;
        $best = -1;
        foreach ($rules as [$allow, $pattern]) {
            $length = strlen($pattern);
            if ($length < $best || !self::matches($pattern, $path)) {
                continue;
            }
            // On a tie the more generous rule wins.
            $allowed = $length === $best ? ($allowed || $allow) : $allow;
            $best = $length;
        }
        return $allowed;
    }

    /** @return list<array{0:bool,1:string}>|null */
    private function rulesFor(string $agent): ?array
    {
        $found = null;
        foreach ($this->groups as $group) {
            if (in_array($agent, $group['agents'], true)) {
                $found = array_merge($found ?? [], $group['rules']);
            }
        }
        return $found;
    }

    private static function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        $pieces = array_map(
            static fn (string $p): string => preg_quote($p, '~'),
            explode('*', $anchored ? substr($pattern, 0, -1) : $pattern)
        );
        return preg_match('~^' . implode('.*?', $pieces) . ($anchored ? '$' : '') . '~s', $path) === 1;
    }
}
