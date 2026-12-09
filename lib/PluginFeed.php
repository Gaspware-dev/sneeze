<?php

declare(strict_types=1);

/** Renders an Atom or RSS feed for a plugin (PluginApi::renderFeed). */
final class PluginFeed
{
    /**
     * @param array<string, mixed> $spec title, link (site page the feed describes), url (the feed's own address),
     *        description, format (atom or rss), id (feed id passed to the feed.entries hook), entries
     */
    public static function render(array $spec): string
    {
        $format = ($spec['format'] ?? 'atom') === 'rss' ? 'rss' : 'atom';
        $feedId = (string) ($spec['id'] ?? 'feed');
        $entries = is_array($spec['entries'] ?? null) ? $spec['entries'] : [];
        $filtered = PluginHooks::filter(PluginHooks::FEED_ENTRIES, $entries, ['feed' => $feedId, 'format' => $format]);
        $entries = is_array($filtered) ? $filtered : $entries;
        $clean = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || trim((string) ($entry['title'] ?? '')) === '' || trim((string) ($entry['url'] ?? '')) === '') {
                continue;
            }
            $time = self::time($entry['date'] ?? null);
            $clean[] = [
                'title' => (string) $entry['title'],
                'url' => SiteFiles::absolute((string) $entry['url']),
                'id' => (string) ($entry['id'] ?? ''),
                'summary' => (string) ($entry['summary'] ?? ''),
                'content' => (string) ($entry['content'] ?? ''),
                'author' => (string) ($entry['author'] ?? ''),
                'time' => $time,
            ];
        }
        usort($clean, static fn (array $a, array $b): int => $b['time'] <=> $a['time']);
        $title = (string) ($spec['title'] ?? Config::get(ConfigKeys::SITE_TITLE, 'Feed'));
        $link = SiteFiles::absolute((string) ($spec['link'] ?? ''));
        $self = SiteFiles::absolute((string) ($spec['url'] ?? ''));
        $updated = $clean !== [] ? $clean[0]['time'] : time();
        $x = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        if ($format === 'rss') {
            $out .= '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel>' . "\n";
            $out .= '<title>' . $x($title) . "</title>\n<link>" . $x($link) . "</link>\n";
            $out .= '<description>' . $x((string) ($spec['description'] ?? $title)) . "</description>\n";
            if ($self !== '') {
                $out .= '<atom:link href="' . $x($self) . '" rel="self" type="application/rss+xml"/>' . "\n";
            }
            $out .= '<lastBuildDate>' . gmdate(DATE_RSS, $updated) . "</lastBuildDate>\n";
            foreach ($clean as $e) {
                $out .= '<item><title>' . $x($e['title']) . '</title><link>' . $x($e['url']) . '</link><guid isPermaLink="' . ($e['id'] === '' ? 'true' : 'false') . '">'
                    . $x($e['id'] !== '' ? $e['id'] : $e['url']) . '</guid><pubDate>' . gmdate(DATE_RSS, $e['time']) . '</pubDate>';
                if ($e['summary'] !== '') {
                    $out .= '<description>' . $x($e['summary']) . '</description>';
                }
                if ($e['content'] !== '') {
                    $out .= '<content:encoded>' . $x($e['content']) . '</content:encoded>';
                }
                $out .= "</item>\n";
            }
            return $out . "</channel></rss>\n";
        }
        $out .= '<feed xmlns="http://www.w3.org/2005/Atom">' . "\n";
        $out .= '<title>' . $x($title) . "</title>\n";
        if ($link !== '') {
            $out .= '<link href="' . $x($link) . '"/>' . "\n";
        }
        if ($self !== '') {
            $out .= '<link rel="self" href="' . $x($self) . '"/>' . "\n";
        }
        $out .= '<id>' . $x($self !== '' ? $self : ($link !== '' ? $link : $feedId)) . "</id>\n<updated>" . gmdate(DATE_ATOM, $updated) . "</updated>\n";
        foreach ($clean as $e) {
            $out .= '<entry><title>' . $x($e['title']) . '</title><link href="' . $x($e['url']) . '"/><id>' . $x($e['id'] !== '' ? $e['id'] : $e['url'])
                . '</id><updated>' . gmdate(DATE_ATOM, $e['time']) . '</updated>';
            if ($e['author'] !== '') {
                $out .= '<author><name>' . $x($e['author']) . '</name></author>';
            }
            if ($e['summary'] !== '') {
                $out .= '<summary>' . $x($e['summary']) . '</summary>';
            }
            if ($e['content'] !== '') {
                $out .= '<content type="html">' . $x($e['content']) . '</content>';
            }
            $out .= "</entry>\n";
        }
        return $out . "</feed>\n";
    }

    private static function time(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        $t = is_string($value) ? strtotime($value) : false;
        return $t === false ? time() : $t;
    }
}
