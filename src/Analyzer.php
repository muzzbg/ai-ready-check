<?php
declare(strict_types=1);

namespace AiReadyCheck;

/**
 * Turns one web page into a score out of 100.
 * To change the scoring, edit the add() calls. The points must still total 100.
 */
final class Analyzer
{
    public const AREAS = [
        'access' => 'AI access',
        'content' => 'Readable content',
        'business' => 'Business details',
        'structure' => 'Page structure',
        'trust' => 'Trust signals',
    ];

    /** These fetch pages to answer people's questions, so blocking them hides the site. */
    public const SEARCH_BOTS = [
        'OAI-SearchBot' => 'ChatGPT search',
        'ChatGPT-User' => 'ChatGPT',
        'Claude-SearchBot' => 'Claude search',
        'Claude-User' => 'Claude',
        'PerplexityBot' => 'Perplexity',
    ];

    /** These collect training data. Blocking them is a fair choice, so they carry no points. */
    public const TRAINING_BOTS = ['GPTBot', 'ClaudeBot', 'Google-Extended', 'CCBot'];

    private const BUSINESS_TYPES = ['organization', 'corporation', 'localbusiness', 'professionalservice', 'store', 'restaurant', 'onlinebusiness', 'onlinestore'];

    /** @var list<array<string,mixed>> */
    private array $checks = [];
    private \DOMXPath $xpath;

    /** @return array<string,mixed> */
    public static function scan(Fetcher $fetcher, string $input): array
    {
        $url = Fetcher::normaliseUrl($input);
        try {
            $page = $fetcher->get($url);
        } catch (CheckError $error) {
            // People rarely type http://, so try it before giving up on an address without a scheme.
            if (preg_match('~^[a-z]+://~i', trim($input))) {
                throw $error;
            }
            try {
                $page = $fetcher->get(preg_replace('~^https:~', 'http:', $url));
            } catch (CheckError) {
                throw $error;
            }
        }
        if (in_array($page['status'], [401, 403, 429, 503], true)) {
            throw new CheckError('That website blocked our checker, so we cannot score it. Its firewall may be blocking AI tools too.');
        }
        if ($page['status'] < 200 || $page['status'] >= 300) {
            throw new CheckError("That page answered with error {$page['status']}. Please check the address.");
        }
        $type = strtolower($page['headers']['content-type'] ?? 'text/html');
        if (!str_contains($type, 'html') || trim($page['body']) === '') {
            throw new CheckError('That address is not a normal web page. Please enter the page people visit.');
        }

        $parts = parse_url($page['url']);
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $robots = self::optional($fetcher, $origin . '/robots.txt', 500_000);
        $hasSitemap = false;
        if ($robots !== null && $robots['status'] === 200) {
            $hasSitemap = (new Robots($robots['body']))->sitemaps !== [];
        }
        if (!$hasSitemap) {
            $sitemap = self::optional($fetcher, $origin . '/sitemap.xml', 5_000);
            $hasSitemap = $sitemap !== null && $sitemap['status'] === 200
                && preg_match('/<(urlset|sitemapindex)\b/i', $sitemap['body']) === 1;
        }
        $llms = self::optional($fetcher, $origin . '/llms.txt', 5_000);
        $hasLlms = $llms !== null && $llms['status'] === 200
            && !str_contains(strtolower($llms['headers']['content-type'] ?? ''), 'html') && trim($llms['body']) !== '';

        return (new self())->analyse($page, $robots, $hasSitemap, $hasLlms);
    }

    private static function optional(Fetcher $fetcher, string $url, int $max): ?array
    {
        try {
            return $fetcher->get($url, $max);
        } catch (CheckError) {
            return null;
        }
    }

    /** @return array<string,mixed> */
    public function analyse(array $page, ?array $robots, bool $hasSitemap, bool $hasLlms): array
    {
        $this->checks = [];
        $this->xpath = new \DOMXPath(self::parse($page['body'], $page['headers']['content-type'] ?? ''));
        $path = parse_url($page['url'], PHP_URL_PATH) ?: '/';
        $query = parse_url($page['url'], PHP_URL_QUERY);

        $training = $this->access($page, $robots, $path . ($query ? "?$query" : ''), $hasSitemap);
        $text = $this->visibleText();
        $this->content($text);
        $nodes = $this->schemaNodes();
        $links = $this->links($page['url']);
        $this->business($nodes, $links, $text);
        $this->structure($nodes);
        $this->trust($nodes, $links, $text);

        return $this->result($page['url'], $training, $hasLlms);
    }

    // --- The five areas -----------------------------------------------------

    /** @return list<string> training crawlers that are blocked */
    private function access(array $page, ?array $robots, string $path, bool $hasSitemap): array
    {
        $blocked = $blockedTraining = [];
        $status = $robots['status'] ?? 0;
        if ($status === 0 || $status >= 500) {
            $this->add('access', 'crawlers', 15, 7, 'Let AI crawlers in', 'robots.txt did not load, so some AI crawlers may stay away.',
                'Open yourdomain.com/robots.txt in a browser. If it shows an error, ask your host or developer to fix it.');
        } else {
            $rules = new Robots($status === 200 ? $robots['body'] : '');
            foreach (self::SEARCH_BOTS as $bot => $label) {
                if (!$rules->allows($bot, $path)) {
                    $blocked[] = $bot;
                }
            }
            foreach (self::TRAINING_BOTS as $bot) {
                if (!$rules->allows($bot, $path)) {
                    $blockedTraining[] = $bot;
                }
            }
            $open = count(self::SEARCH_BOTS) - count($blocked);
            $this->add('access', 'crawlers', 15, $open * 3, 'Let AI crawlers in',
                $blocked ? 'Your robots.txt blocks ' . implode(', ', $blocked) . '.' : 'ChatGPT, Claude and Perplexity are allowed to visit this page.',
                'Edit robots.txt so it does not block ' . ($blocked ? implode(', ', $blocked) : 'these crawlers') . '. In WordPress, check your SEO or security plugin.');
        }

        $directives = strtolower($page['headers']['x-robots-tag'] ?? '');
        foreach ($this->xpath->query('//meta[@name and @content]') as $meta) {
            if (strtolower($meta->getAttribute('name')) === 'robots') {
                $directives .= ',' . strtolower($meta->getAttribute('content'));
            }
        }
        $hidden = preg_match('/\b(noindex|none)\b/', $directives) === 1;
        $this->add('access', 'noindex', 5, $hidden ? 0 : 5, 'Stop hiding this page from search',
            $hidden ? 'This page is marked "noindex", which tells search engines to leave it out.' : 'This page is not hidden from search engines.',
            'Remove the noindex setting. In WordPress, look under Settings, then Reading, and in your SEO plugin.');

        $secure = parse_url($page['url'], PHP_URL_SCHEME) === 'https';
        $this->add('access', 'https', 3, $secure ? 3 : 0, 'Use a secure address',
            $secure ? 'The page uses https.' : 'The page opens on http, which is not secure.',
            'Turn on the free SSL certificate in your hosting panel, then redirect http to https.');

        $this->add('access', 'sitemap', 2, $hasSitemap ? 2 : 0, 'Add a sitemap',
            $hasSitemap ? 'We found a sitemap.' : 'We did not find a sitemap, so crawlers may miss some of your pages.',
            'Create a sitemap with your SEO plugin or website builder and add its address to robots.txt.');

        return $blockedTraining;
    }

    private function content(string $text): void
    {
        $words = self::countWords($text);
        $this->add('content', 'text', 15, $words >= 300 ? 15 : ($words >= 100 ? 8 : 0), 'Show your main text without JavaScript',
            "About $words words are readable before JavaScript runs." . ($words >= 300 ? '' : ' Many AI crawlers read only this version.'),
            'Ask your developer to put your services, areas and prices in the page itself, with at least 300 useful words. If the text only appears after loading, use server-side rendering.');

        $description = $this->meta('description');
        $length = mb_strlen($description);
        $this->add('content', 'description', 5, $length >= 50 ? 5 : ($length > 0 ? 2 : 0), 'Write a clear page description',
            $length === 0 ? 'The page has no meta description.' : "The meta description is $length characters long.",
            'Write one or two sentences saying what you do, who for and where. Add them as the meta description.');

        $images = $this->xpath->query('//img');
        $total = $images->length;
        $described = 0;
        foreach ($images as $image) {
            // An empty alt is correct for decoration, so only a missing one counts against the page.
            $described += $image->hasAttribute('alt') ? 1 : 0;
        }
        $share = $total === 0 ? 1.0 : $described / $total;
        $this->add('content', 'images', 5, $share >= 0.8 ? 5 : ($share >= 0.4 ? 3 : 0), 'Describe your images',
            $total === 0 ? 'There are no images that need describing.' : "$described of $total images have alt text set.",
            'Add short alt text that says what each image shows. Leave it empty only for decoration.');
    }

    private function business(array $nodes, array $links, string $text): void
    {
        $best = null;
        $bestDetails = [];
        foreach ($nodes as $node) {
            $types = array_map('strtolower', array_filter((array) ($node['@type'] ?? []), 'is_string'));
            $details = array_values(array_filter(['name', 'telephone', 'address'], static fn (string $key): bool => !empty($node[$key])));
            // Schema.org has hundreds of business types (Plumber, Dentist...), so also accept anything with business details.
            $isBusiness = array_intersect($types, self::BUSINESS_TYPES)
                || (in_array('name', $details, true) && count($details) > 1 && !in_array('person', $types, true));
            if ($isBusiness && ($best === null || count($details) > count($bestDetails))) {
                $best = $node;
                $bestDetails = $details;
            }
        }
        $microdata = $this->xpath->query('//*[contains(@itemtype, "schema.org/")][.//*[@itemprop="telephone" or @itemprop="address"]]')->length > 0;
        if ($best === null && $microdata) {
            foreach (['name', 'telephone', 'address'] as $key) {
                if ($this->xpath->query("//*[@itemprop=\"$key\"]")->length > 0) {
                    $bestDetails[] = $key;
                }
            }
        }
        $found = $best !== null || $microdata;
        $this->add('business', 'schema', 8, $found ? 8 : 0, 'Mark up your business details',
            $found ? 'The page has business schema.' : 'There is no business schema, so AI tools have to guess who you are.',
            'Add LocalBusiness or Organization schema (JSON-LD). Most SEO plugins can do this from a form.');

        $labels = ['name' => 'name', 'telephone' => 'phone', 'address' => 'address'];
        $missing = array_diff_key($labels, array_flip($bestDetails));
        $this->add('business', 'details', 6, count($bestDetails) * 2, 'Complete your business schema',
            $missing ? 'Missing from the schema: ' . implode(', ', $missing) . '.' : 'Name, phone and address are all in the schema.',
            'Fill in ' . ($missing ? implode(', ', $missing) : 'every detail') . ' in the schema. Use exactly the same details as your Google Business Profile.');

        $hasPhone = $links['tel'] || preg_match('/(?<![\d.,\/-])(?:\+\d{1,3}[\s.-]?)?(?:\(0?\d{1,5}\)|0?\d{2,5})[\s.-]\d{3,4}[\s.-]?\d{3,4}(?![\d\/-])/', $text) === 1;
        $this->add('business', 'phone', 3, $hasPhone ? 3 : 0, 'Show your phone number as text',
            $hasPhone ? 'A phone number is on the page.' : 'We did not find a phone number in the page text.',
            'Add your phone number as text with a tap-to-call link, not only inside an image.');

        $hasContact = $links['mailto'] || $links['contact'] || preg_match('/[\w.+-]+@[\w-]+\.[\w.]{2,}/', $text) === 1;
        $this->add('business', 'contact', 3, $hasContact ? 3 : 0, 'Make it easy to contact you',
            $hasContact ? 'The page has an email address or a contact link.' : 'We did not find an email address or a contact page link.',
            'Link to a contact page from the main menu, or show your email address.');
    }

    private function structure(array $nodes): void
    {
        $title = trim($this->xpath->query('//head/title')->item(0)?->textContent ?? '');
        $length = mb_strlen($title);
        $this->add('structure', 'title', 3, $length >= 10 && $length <= 70 ? 3 : ($length > 0 ? 1 : 0), 'Improve your page title',
            $length === 0 ? 'The page has no title.' : "The page title is $length characters long.",
            'Use 10 to 70 characters with your main service, your area and your business name.');

        $h1 = 0;
        foreach ($this->xpath->query('//h1') as $heading) {
            $h1 += trim($heading->textContent) !== '' ? 1 : 0;
        }
        $this->add('structure', 'h1', 3, $h1 === 1 ? 3 : ($h1 > 1 ? 1 : 0), 'Use one main heading',
            $h1 === 1 ? 'The page has one main heading.' : "The page has $h1 main headings (H1).",
            'Use a single H1 that says what the page is about.');

        $headings = $this->xpath->query('//h2|//h3');
        $sections = $this->xpath->query('//h2')->length;
        $this->add('structure', 'h2', 3, $sections >= 2 ? 3 : ($sections === 1 ? 1 : 0), 'Add section headings',
            $sections === 1 ? 'The page has 1 section heading (H2).' : "The page has $sections section headings (H2).",
            'Break the page into sections, each with an H2 that says what it covers.');

        $hasLanguage = trim($this->xpath->query('//html')->item(0)?->getAttribute('lang') ?? '') !== '';
        $this->add('structure', 'language', 2, $hasLanguage ? 2 : 0, 'Set the page language',
            $hasLanguage ? 'The page says which language it uses.' : 'The page does not say which language it uses.',
            'Add a lang setting to the html tag, for example lang="en".');

        $questions = 0;
        foreach ($this->xpath->query('//summary|//dt') as $item) {
            $questions += preg_match('/[?？؟]\s*$/u', trim($item->textContent));
        }
        foreach ($headings as $heading) {
            $questions += preg_match('/[?？؟]\s*$/u', trim($heading->textContent));
        }
        $faqSchema = false;
        foreach ($nodes as $node) {
            $faqSchema = $faqSchema || in_array('FAQPage', (array) ($node['@type'] ?? []), true);
        }
        $this->add('structure', 'questions', 4, $faqSchema || $questions >= 2 ? 4 : ($questions === 1 ? 2 : 0), 'Answer common customer questions',
            $faqSchema || $questions >= 2 ? 'The page answers customer questions.' : 'We found few or no customer questions with answers.',
            'Make each real customer question a heading, then answer it in two or three sentences.');
    }

    private function trust(array $nodes, array $links, string $text): void
    {
        $this->add('trust', 'about', 5, $links['about'] ? 5 : 0, 'Say who runs the business',
            $links['about'] ? 'The page links to information about the business.' : 'We did not find a link to an About page.',
            'Create an About page with names, experience and qualifications, and link to it from the menu.');

        $reviews = preg_match('/\b(testimonials?|reviews?|rated \d|what (our )?(clients|customers|patients) say)\b/i', $text) === 1;
        foreach ($nodes as $node) {
            $types = (array) ($node['@type'] ?? []);
            $reviews = $reviews || !empty($node['aggregateRating']) || !empty($node['review'])
                || in_array('Review', $types, true) || in_array('AggregateRating', $types, true);
        }
        $this->add('trust', 'reviews', 5, $reviews ? 5 : 0, 'Put real reviews on your site',
            $reviews ? 'The page mentions reviews or testimonials.' : 'We did not find any reviews in the page text.',
            'Add a few genuine customer reviews as text, with names if the customers agree. AI may not read reviews inside images or widgets.');

        $social = $links['social'];
        foreach ($nodes as $node) {
            $social = $social || !empty($node['sameAs']);
        }
        $this->add('trust', 'social', 3, $social ? 3 : 0, 'Link your social profiles',
            $social ? 'The page links to other profiles of the business.' : 'We did not find links to your social or business profiles.',
            'Link to your active profiles, such as Facebook, LinkedIn or Google, and list them as sameAs in your schema.');

        $this->add('trust', 'privacy', 2, $links['privacy'] ? 2 : 0, 'Link to a privacy page',
            $links['privacy'] ? 'The page links to a privacy policy.' : 'We did not find a link to a privacy policy.',
            'Add a privacy policy and link to it in the footer.');
    }

    // --- Results ------------------------------------------------------------

    private function add(string $area, string $id, int $max, int $got, string $title, string $finding, string $how): void
    {
        $this->checks[] = compact('area', 'id', 'max', 'got', 'title', 'finding', 'how');
    }

    private function result(string $url, array $blockedTraining, bool $hasLlms): array
    {
        $areas = [];
        foreach (self::AREAS as $key => $name) {
            $mine = array_filter($this->checks, static fn (array $c): bool => $c['area'] === $key);
            $got = array_sum(array_column($mine, 'got'));
            $max = array_sum(array_column($mine, 'max'));
            $share = $got / $max;
            $areas[$key] = ['name' => $name, 'got' => $got, 'max' => $max, 'word' => $share >= 0.8 ? 'good' : ($share >= 0.4 ? 'needs work' : 'poor')];
        }
        $score = array_sum(array_column($areas, 'got'));
        $fixes = array_values(array_filter($this->checks, static fn (array $c): bool => $c['got'] < $c['max']));
        // With no schema at all, adding it and completing it are one job, so show one fix.
        $ids = array_column($fixes, null, 'id');
        if (($ids['schema']['got'] ?? null) === 0 && isset($ids['details'])) {
            $ids['schema']['max'] += $ids['details']['max'];
            unset($ids['details']);
            $fixes = array_values($ids);
        }
        usort($fixes, static fn (array $a, array $b): int => ($b['max'] - $b['got']) <=> ($a['max'] - $a['got']));

        [$headline, $summary] = self::verdict($score, $areas);
        return [
            'url' => $url,
            'host' => parse_url($url, PHP_URL_HOST),
            'date' => gmdate('Y-m-d H:i') . ' UTC',
            'score' => $score,
            'headline' => $headline,
            'summary' => $summary,
            'areas' => $areas,
            'checks' => $this->checks,
            'fixes' => array_slice($fixes, 0, 5),
            'notes' => [
                $blockedTraining
                    ? 'Crawlers that collect AI training data are blocked: ' . implode(', ', $blockedTraining) . '. That is your choice and does not change the score.'
                    : 'Crawlers that collect AI training data are allowed. You can block them without losing points.',
                $hasLlms
                    ? 'You have an llms.txt file. It gives no points, because its benefit is not proven.'
                    : 'You have no llms.txt file. That costs no points, because its benefit is not proven.',
            ],
        ];
    }

    /** @return array{0:string,1:string} */
    private static function verdict(int $score, array $areas): array
    {
        $weakest = null;
        foreach ($areas as $area) {
            if ($weakest === null || $area['got'] / $area['max'] < $weakest['got'] / $weakest['max']) {
                $weakest = $area;
            }
        }
        $weak = $weakest['name'] === 'AI access' ? $weakest['name'] : strtolower($weakest['name']);
        if ($score === 100) {
            return ['AI can read this page very well', 'It passed every check. Run it again after your next big website change.'];
        }
        $next = "Your weakest area is $weak. Start with the first fixes below.";
        if ($areas['access']['got'] < 13) {
            return ['AI tools may not be able to visit this page', 'Fix AI access first. The other improvements only help once AI tools can get in.'];
        }
        return match (true) {
            $score >= 85 => ['AI can read this page well', "A few small fixes would make it better. Your weakest area is $weak."],
            $score >= 50 => ['AI can visit your site, but it misses key details', $next],
            default => ['AI tools will struggle to understand this page', $next],
        };
    }

    // --- Reading the page ---------------------------------------------------

    private static function parse(string $html, string $contentType): \DOMDocument
    {
        $charset = null;
        if (preg_match('/charset=["\']?([\w-]+)/i', $contentType, $m) || preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', substr($html, 0, 4096), $m)) {
            $charset = $m[1];
        }
        if ($charset !== null && strcasecmp($charset, 'utf-8') !== 0) {
            try {
                $html = mb_convert_encoding($html, 'UTF-8', $charset);
            } catch (\ValueError) {
                // Unknown charset name: carry on as UTF-8.
            }
        }
        $html = mb_scrub($html, 'UTF-8');
        $document = new \DOMDocument();
        $before = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        return $document;
    }

    private function meta(string $name): string
    {
        foreach ($this->xpath->query('//meta[@name and @content]') as $meta) {
            if (strtolower($meta->getAttribute('name')) === $name) {
                return trim($meta->getAttribute('content'));
            }
        }
        return '';
    }

    private function visibleText(): string
    {
        $pieces = [];
        foreach ($this->xpath->query('//body//text()[not(ancestor::script or ancestor::style or ancestor::noscript or ancestor::template or ancestor::svg)]') as $node) {
            $pieces[] = $node->textContent;
        }
        return trim(preg_replace('/\s+/u', ' ', implode(' ', $pieces)) ?? '');
    }

    private static function countWords(string $text): int
    {
        // Chinese, Japanese and Thai do not put spaces between words.
        $dense = preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]/u', $text);
        $rest = preg_replace('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]+/u', ' ', $text);
        return intdiv($dense, 2) + preg_match_all('/[\p{L}\p{N}][\p{L}\p{M}\p{N}\'’-]*/u', $rest);
    }

    /** @return list<array<string,mixed>> every object found in the page's JSON-LD */
    private function schemaNodes(): array
    {
        $nodes = [];
        $walk = static function (mixed $value) use (&$walk, &$nodes): void {
            if (!is_array($value) || count($nodes) > 2000) {
                return;
            }
            if (isset($value['@type'])) {
                $nodes[] = $value;
            }
            foreach ($value as $child) {
                $walk($child);
            }
        };
        foreach ($this->xpath->query('//script[@type]') as $script) {
            if (strtolower(trim($script->getAttribute('type'))) === 'application/ld+json') {
                $walk(json_decode(trim($script->textContent), true, 64));
            }
        }
        return $nodes;
    }

    /** @return array<string,bool> */
    private function links(string $pageUrl): array
    {
        $found = array_fill_keys(['tel', 'mailto', 'contact', 'about', 'privacy', 'social'], false);
        foreach ($this->xpath->query('//a[@href]') as $link) {
            $href = strtolower(trim($link->getAttribute('href')));
            $label = strtolower(trim(preg_replace('/\s+/u', ' ', $link->textContent) ?? ''));
            $path = (string) parse_url($href, PHP_URL_PATH) . '#' . (string) parse_url($href, PHP_URL_FRAGMENT);
            $found['tel'] = $found['tel'] || str_starts_with($href, 'tel:');
            $found['mailto'] = $found['mailto'] || str_starts_with($href, 'mailto:');
            $found['contact'] = $found['contact'] || str_contains($path, 'contact') || str_contains($label, 'contact');
            $found['about'] = $found['about'] || preg_match('~[/#](about|who-we-are|our-story|our-team|meet-the-team|team)~', $path)
                || preg_match('/^(about|who we are|our story|our team|meet the team)\b/', $label);
            $found['privacy'] = $found['privacy'] || str_contains($path, 'privacy') || str_contains($label, 'privacy');
            $found['social'] = $found['social'] || preg_match('~^(https?:)?//([\w-]+\.)*(facebook|instagram|linkedin|youtube|tiktok|twitter|x|yelp|trustpilot|pinterest)\.com/[\w@]|^https?://(g\.page|maps\.app\.goo\.gl)/~', $href);
        }
        return array_map('boolval', $found);
    }
}
