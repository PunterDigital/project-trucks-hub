<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Help guides at /guides (#5151): pages that answer one common Euro Truck Simulator 2
 * question each. They live in the repo (`resources/guides/<slug>.php`), not in the blog's
 * `posts` table, because they describe what ProjectTrucks and the Hub do: a change to a
 * feature should change its guide in the same pull request.
 *
 * Each file returns an array with `title` (also the page's `<Head title>`), `description`
 * (the meta description, at most 160 characters), `answer` (the short answer at the top,
 * plain text, optional), `body` (Markdown), `faq` (a list of `[question, answer]` pairs, the
 * answer one paragraph of Markdown, also sent as FAQPage JSON-LD; optional), `updated` (Y-m-d)
 * and `order` (position on /guides).
 *
 * Optional: `heading` is the headline on the page when it differs from `title` (#9255). (#9206) `copy` puts a button under the body's first quote that copies it as plain
 * text, and `more` (Markdown) replaces the list of other guides at the end. A picture on its own
 * line with a line in italics below it becomes a figure with that caption, and the first one is
 * the page's share picture. The files are in `public/images/guides/<slug>`.
 *
 * @phpstan-type Guide array{slug: string, title: string, description: string, heading?: string, answer?: string, body: string, faq?: list<array{0: string, 1: string}>, updated: string, order: int, copy?: bool, more?: string}
 * @phpstan-type Cover array{url: string, alt: string, width: int, height: int}
 */
class Guides
{
    /** Guide slugs: lowercase words joined by hyphens (also the route constraint). */
    public const SLUG_PATTERN = '[a-z0-9]+(?:-[a-z0-9]+)*';

    private const MARKDOWN = ['html_input' => 'strip', 'allow_unsafe_links' => false, 'max_nesting_level' => 20];

    /** @var list<Guide>|null */
    private static ?array $cache = null;

    /** @return list<Guide> every guide, in `order` */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $guides = [];
        foreach (glob(resource_path('guides/*.php')) ?: [] as $file) {
            $slug = basename($file, '.php');
            $data = require $file;
            if (! is_array($data) || preg_match('/^'.self::SLUG_PATTERN.'$/', $slug) !== 1) {
                throw new RuntimeException("Guide file {$file} is not a guide.");
            }

            /** @var Guide $guide */
            $guide = ['slug' => $slug, ...$data];
            $guides[] = $guide;
        }

        usort($guides, fn (array $a, array $b) => [$a['order'], $a['slug']] <=> [$b['order'], $b['slug']]);

        return self::$cache = $guides;
    }

    /** @return Guide|null */
    public static function find(string $slug): ?array
    {
        foreach (self::all() as $guide) {
            if ($guide['slug'] === $slug) {
                return $guide;
            }
        }

        return null;
    }

    /**
     * What /guides lists.
     *
     * @param  Guide  $guide
     * @return array{slug: string, title: string, description: string}
     */
    public static function summary(array $guide): array
    {
        return ['slug' => $guide['slug'], 'title' => $guide['title'], 'description' => $guide['description']];
    }

    /**
     * What a guide's page gets: the body rendered with the blog's Markdown rules (raw HTML
     * stripped, unsafe links dropped), and the date already formatted, so the server and the
     * browser print the same text.
     *
     * @param  Guide  $guide
     * @return array{slug: string, title: string, description: string, heading: string, answer: string|null, html: string, copy: string|null, html_after: string, faq: list<array{question: string, answer: string}>, more: string|null, updated: string, updated_label: string}
     */
    public static function page(array $guide): array
    {
        $html = self::render($guide['body']);
        $after = '';
        if ($guide['copy'] ?? false) {
            [$html, $after] = explode('</blockquote>', $html, 2);
            $html .= '</blockquote>';
        }

        return [
            ...self::summary($guide),
            'heading' => $guide['heading'] ?? $guide['title'],
            'answer' => $guide['answer'] ?? null,
            'html' => $html,
            'copy' => ($guide['copy'] ?? false) ? self::quoteAsText($guide['body']) : null,
            'html_after' => $after,
            'faq' => array_map(fn (array $qa) => ['question' => $qa[0], 'answer' => self::inline($qa[1])], $guide['faq'] ?? []),
            'more' => isset($guide['more']) ? self::render($guide['more']) : null,
            'updated' => $guide['updated'],
            'updated_label' => Carbon::parse($guide['updated'])->format('j F Y'),
        ];
    }

    /**
     * The guide's first picture, for link previews.
     *
     * @param  Guide  $guide
     * @return Cover|null
     */
    public static function cover(array $guide): ?array
    {
        if (preg_match('#^!\[([^]]*)]\((/images/[^)]+)\)$#m', $guide['body'], $m) !== 1) {
            return null;
        }
        [$width, $height] = self::size($m[2]);

        return ['url' => Seo::url($m[2]), 'alt' => $m[1], 'width' => $width, 'height' => $height];
    }

    /** A Markdown answer without its markup, for structured data. */
    public static function plain(string $markdown): string
    {
        return html_entity_decode(strip_tags(self::inline($markdown)), ENT_QUOTES | ENT_HTML5);
    }

    private static function inline(string $markdown): string
    {
        return trim(Str::inlineMarkdown($markdown, self::MARKDOWN));
    }

    /** Markdown with a link target on each h2 and h3, tables that scroll, and each captioned picture as a figure. */
    private static function render(string $markdown): string
    {
        $html = (string) preg_replace_callback(
            '#<(h[23])>(.*?)</\1>#',
            fn (array $m) => "<{$m[1]} id=\"".Str::slug(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5))."\">{$m[2]}</{$m[1]}>",
            Str::markdown($markdown, self::MARKDOWN),
        );
        // A wide table scrolls in its own box, so the page never does on a phone.
        $html = str_replace(['<table>', '</table>'], ['<div class="guide-table"><table>', '</table></div>'], $html);

        $first = true;

        return (string) preg_replace_callback(
            '#<p><img src="(/images/[^"]+)" alt="([^"]*)" /></p>\s*<p><em>(.*?)</em></p>#',
            function (array $m) use (&$first): string {
                [$width, $height] = self::size($m[1]);
                $loading = $first ? '' : ' loading="lazy"';
                $first = false;

                return "<figure><img src=\"{$m[1]}\" alt=\"{$m[2]}\" width=\"{$width}\" height=\"{$height}\"{$loading}><figcaption>{$m[3]}</figcaption></figure>";
            },
            $html,
        );
    }

    /** @return array{0: int, 1: int} */
    private static function size(string $path): array
    {
        $size = is_file(public_path($path)) ? getimagesize(public_path($path)) : false;
        if ($size === false) {
            throw new RuntimeException("Guide picture {$path} is missing.");
        }

        return [$size[0], $size[1]];
    }

    /** The first quote of a text as people paste it into a chat: no Markdown signs. */
    private static function quoteAsText(string $markdown): string
    {
        preg_match('/(?:^>.*(?:\n|$))+/m', $markdown, $m);

        return trim((string) preg_replace(['/^> ?/m', '/\*\*/', '/\\\\$/m'], '', $m[0] ?? ''));
    }

    /** Forget the loaded files (tests). */
    public static function flush(): void
    {
        self::$cache = null;
    }
}
