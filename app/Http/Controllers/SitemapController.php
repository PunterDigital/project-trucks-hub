<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\CompanyEvent;
use App\Models\Post;
use App\Models\User;
use App\Support\Guides;
use App\Support\Seo;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * /sitemap.xml (#5149): the public pages, plus every driver, company and event a guest can
 * see. Jobs are left out (thin pages; they're still linked from profiles). URLs are built on
 * APP_URL, like the canonical links.
 */
class SitemapController extends Controller
{
    /** Keeps the file under the sitemap format's 50,000 URL limit. */
    public const PER_TYPE = 15000;

    /** The finished file is kept this long (#7445): crawlers ask far more often than it changes. */
    public const CACHE_SECONDS = 3600;

    private const CACHE_KEY = 'sitemap.xml';

    public function __invoke(): Response
    {
        return response(Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, self::xml(...)), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /** A profile that goes private, is suspended or is deleted leaves the file at once. */
    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private static function xml(): string
    {
        /** @var list<array{loc: string, lastmod: Carbon|null}> $urls */
        $urls = [];

        foreach (Seo::SITEMAP_PAGES as $name) {
            $urls[] = ['loc' => Seo::url((string) parse_url(route($name), PHP_URL_PATH)), 'lastmod' => null];
        }

        User::query()->visibleTo(null)
            ->select(['users.id', 'users.username', 'users.updated_at'])
            ->whereNotNull('users.username')
            ->orderBy('users.id')
            ->limit(self::PER_TYPE)
            ->get()
            ->each(function (User $driver) use (&$urls): void {
                $urls[] = ['loc' => Seo::url('drivers/'.rawurlencode((string) $driver->username)), 'lastmod' => $driver->updated_at];
            });

        Company::query()
            ->select(['id', 'slug', 'updated_at'])
            ->orderBy('id')
            ->limit(self::PER_TYPE)
            ->get()
            ->each(function (Company $company) use (&$urls): void {
                $urls[] = ['loc' => Seo::url('companies/'.rawurlencode((string) $company->slug)), 'lastmod' => $company->updated_at];
            });

        CompanyEvent::query()
            ->whereNull('cancelled_at')
            ->select(['id', 'updated_at'])
            ->orderByDesc('id')
            ->limit(self::PER_TYPE)
            ->get()
            ->each(function (CompanyEvent $event) use (&$urls): void {
                $urls[] = ['loc' => Seo::url('events/'.$event->id), 'lastmod' => $event->updated_at];
            });

        // Blog posts (#5150): published ones only.
        Post::query()->published()
            ->select(['id', 'slug', 'updated_at'])
            ->orderByDesc('published_at')
            ->limit(self::PER_TYPE)
            ->get()
            ->each(function (Post $post) use (&$urls): void {
                $urls[] = ['loc' => Seo::url('blog/'.$post->slug), 'lastmod' => $post->updated_at];
            });

        // Guides (#5151), from resources/guides.
        foreach (Guides::all() as $guide) {
            $urls[] = ['loc' => Seo::url('guides/'.$guide['slug']), 'lastmod' => Carbon::parse($guide['updated'])];
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($urls as $url) {
            $xml .= '  <url><loc>'.htmlspecialchars($url['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc>';
            if ($url['lastmod'] !== null) {
                $xml .= '<lastmod>'.$url['lastmod']->copy()->utc()->format('Y-m-d\TH:i:s\Z').'</lastmod>';
            }
            $xml .= "</url>\n";
        }

        return $xml."</urlset>\n";
    }
}
