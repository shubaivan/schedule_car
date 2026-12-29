<?php

namespace App\Plan\Prices\Service;

/**
 * robots.txt за RFC 9309: група нашого агента (або «*»), найдовше правило перемагає,
 * за рівної довжини — Allow; `*` і `$` у шляхах. Плюс Crawl-delay, якщо сайт його просить.
 */
final readonly class RobotsTxt
{
    /** @param list<array{bool, string}> $rules [allow, шаблон] */
    private function __construct(
        private array $rules,
        public ?float $crawlDelay,
    ) {
    }

    public static function allowAll(): self
    {
        return new self([], null);
    }

    /** Сайт недоступний (5xx, мережа) — за RFC вважаємо, що заборонено все. */
    public static function denyAll(): self
    {
        return new self([[false, '/']], null);
    }

    public static function parse(string $text, string $agent): self
    {
        /** @var array<string, array{rules: list<array{bool, string}>, delay: ?float}> $groups */
        $groups = [];
        $current = [];
        $inRules = false;

        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*$/', '', $line));

            if (! str_contains($line, ':')) {
                continue;
            }

            [$field, $value] = array_map(trim(...), explode(':', $line, 2));
            $field = strtolower($field);

            if ($field === 'user-agent') {
                if ($inRules) {
                    $current = [];
                    $inRules = false;
                }

                $current[] = strtolower($value);
                $groups[strtolower($value)] ??= ['rules' => [], 'delay' => null];

                continue;
            }

            if (! in_array($field, ['allow', 'disallow', 'crawl-delay'], true)) {
                continue;
            }

            $inRules = true;

            foreach ($current as $name) {
                if ($field === 'crawl-delay') {
                    $groups[$name]['delay'] = is_numeric($value) ? (float) $value : null;
                } elseif ($value !== '') {
                    $groups[$name]['rules'][] = [$field === 'allow', $value];
                }
            }
        }

        $agent = strtolower($agent);
        $group = $groups[$agent] ?? $groups['*'] ?? ['rules' => [], 'delay' => null];

        return new self($group['rules'], $group['delay']);
    }

    /** $path — шлях із рядком запиту: `/jumpers-bar/page-2/`. */
    public function allows(string $path): bool
    {
        $best = null;

        foreach ($this->rules as [$allow, $pattern]) {
            if (! self::matches($pattern, $path)) {
                continue;
            }

            $length = strlen($pattern);

            if ($best === null || $length > $best[1] || ($length === $best[1] && $allow)) {
                $best = [$allow, $length];
            }
        }

        return $best === null || $best[0];
    }

    private static function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        $regex = str_replace('\*', '.*', preg_quote($anchored ? substr($pattern, 0, -1) : $pattern, '#'));

        return preg_match('#^' . $regex . ($anchored ? '$' : '') . '#', $path) === 1;
    }
}
