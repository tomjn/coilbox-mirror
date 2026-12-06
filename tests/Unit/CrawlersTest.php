<?php

declare(strict_types=1);

namespace Mirror\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Crawlers stay off the file folders and their listings, so download counts reflect people
 * and the mirror does not pay for crawler bandwidth. These read the shipped web server config.
 */
final class CrawlersTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** @return array<string, array{string}> */
    public static function folders(): array
    {
        return array_combine(
            ['maps', 'games', 'engines', 'replays', 'tracks'],
            [['maps'], ['games'], ['engines'], ['replays'], ['tracks']],
        );
    }

    #[DataProvider('folders')]
    public function test_robots_txt_disallows_the_folder(string $folder): void
    {
        $lines = array_map('trim', file(self::ROOT . '/robots.txt'));

        $this->assertContains('User-agent: *', $lines);
        $this->assertContains("Disallow: /$folder/", $lines);
    }

    #[DataProvider('folders')]
    public function test_apache_sends_the_header_for_the_folder_and_its_listing(string $folder): void
    {
        $htaccess = file_get_contents(self::ROOT . "/$folder/.htaccess");

        // Outside any FilesMatch, so it covers the listing page as well as each file.
        $this->assertMatchesRegularExpression(
            '~^<IfModule mod_headers\.c>\n  Header always set X-Robots-Tag "noindex, nofollow"\n</IfModule>$~m',
            $htaccess,
        );
    }

    #[DataProvider('folders')]
    public function test_apache_adds_nofollow_to_the_listing_links(string $folder): void
    {
        $htaccess = file_get_contents(self::ROOT . "/$folder/.htaccess");

        $this->assertStringContainsString('AddOutputFilterByType SUBSTITUTE text/html', $htaccess);
        $this->assertStringContainsString('Substitute "s|<a href=|<a rel=\"nofollow\" href=|"', $htaccess);
    }

    public function test_nginx_sends_the_header_in_every_folder_location(): void
    {
        $conf = file_get_contents(self::ROOT . '/examples/nginx.conf');
        $folders = $this->block($conf, 'location ~ ^/(maps|games|engines|replays|tracks)(/|$) {');
        $tracks = $this->block($folders, 'location ~ ^/tracks/[^/]+\.cbtrack$ {');

        // add_header in a location replaces the server's headers, so each location repeats them all.
        foreach ([$folders, $tracks] as $location) {
            $this->assertStringContainsString('add_header X-Robots-Tag "noindex, nofollow" always;', $location);
            $this->assertStringContainsString('add_header X-Content-Type-Options "nosniff" always;', $location);
            $this->assertStringContainsString('add_header X-Frame-Options "SAMEORIGIN" always;', $location);
            $this->assertStringContainsString('add_header Referrer-Policy "no-referrer-when-downgrade" always;', $location);
        }
        $this->assertStringContainsString('add_header Access-Control-Allow-Origin "*" always;', $tracks);
    }

    public function test_nginx_adds_nofollow_to_the_listing_links(): void
    {
        $conf = file_get_contents(self::ROOT . '/examples/nginx.conf');
        $folders = $this->block($conf, 'location ~ ^/(maps|games|engines|replays|tracks)(/|$) {');

        $this->assertStringContainsString("sub_filter '<a href=' '<a rel=\"nofollow\" href=';", $folders);
        $this->assertStringContainsString('sub_filter_once off;', $folders);
    }

    public function test_nginx_serves_robots_txt(): void
    {
        $conf = file_get_contents(self::ROOT . '/examples/nginx.conf');

        $this->assertStringContainsString('location = /robots.txt {', $conf);
    }

    /** The text between an opening line and its matching closing brace. */
    private function block(string $text, string $opening): string
    {
        $start = strpos($text, $opening);
        $this->assertNotFalse($start, "missing: $opening");
        $depth = 0;
        for ($i = $start + strlen($opening) - 1, $n = strlen($text); $i < $n; $i++) {
            $depth += match ($text[$i]) { '{' => 1, '}' => -1, default => 0 };
            if ($depth === 0) {
                return substr($text, $start, $i - $start + 1);
            }
        }
        $this->fail("unclosed: $opening");
    }
}
