<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Data;

/**
 * One page, read as a document.
 *
 * The only typed result in this package, and the exception that proves
 * RunResult's rule: that class leaves `result` as an array because its shape is
 * Bridge's BookingData or SearchData, twenty-odd provider classes that change as
 * providers are worked on, and mirroring them here would be a second definition
 * to keep in step. A scrape has none of that — four fields, the same for every
 * page, with no provider anywhere near them — so it is worth naming.
 *
 * `markdown` is the readable content only: navigation, headers, footers,
 * sidebars and cookie banners have been removed on Bridge's side, so it reads as
 * a document. `html` is the rendered DOM, and may be empty if it was not asked
 * for. `links` is every link on the page, navigation included, each one absolute.
 */
final readonly class ScrapeResult
{
    /**
     * @param  list<array{url: string, text: string, internal: bool, rel: string|null}>  $links
     * @param  array<string, mixed>  $raw  The whole response, for anything not surfaced here.
     */
    public function __construct(
        public string $url,
        public string $title,
        public ?string $description = null,
        public string $html = '',
        public string $markdown = '',
        public array $links = [],
        public int $wordCount = 0,
        public bool $truncated = false,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromResponse(array $payload): self
    {
        return new self(
            url: is_string($payload['url'] ?? null) ? $payload['url'] : '',
            title: is_string($payload['title'] ?? null) ? $payload['title'] : '',
            description: is_string($payload['description'] ?? null) ? $payload['description'] : null,
            html: is_string($payload['html'] ?? null) ? $payload['html'] : '',
            markdown: is_string($payload['markdown'] ?? null) ? $payload['markdown'] : '',
            links: self::links($payload['links'] ?? null),
            wordCount: is_numeric($payload['wordCount'] ?? null) ? (int) $payload['wordCount'] : 0,
            truncated: (bool) ($payload['truncated'] ?? false),
            raw: $payload,
        );
    }

    /**
     * The links, as URLs alone. What a caller crawling a site wants.
     *
     * @return list<string>
     */
    public function urls(): array
    {
        return array_map(
            static fn (array $link): string => $link['url'],
            $this->links,
        );
    }

    /**
     * Links pointing back at the same host.
     *
     * @return list<array{url: string, text: string, internal: bool, rel: string|null}>
     */
    public function internalLinks(): array
    {
        return array_values(array_filter(
            $this->links,
            static fn (array $link): bool => $link['internal'],
        ));
    }

    /**
     * Whether the page was cut short before it was read.
     *
     * Worth checking before parsing the markdown for something you expect to be
     * there: a truncated page is missing its end, not its middle.
     */
    public function isTruncated(): bool
    {
        return $this->truncated;
    }

    /**
     * Normalise one link row, dropping anything without a usable URL.
     *
     * @return list<array{url: string, text: string, internal: bool, rel: string|null}>
     */
    private static function links(mixed $links): array
    {
        if (! is_array($links)) {
            return [];
        }

        $normalised = [];

        foreach ($links as $link) {
            if (! is_array($link) || ! is_string($link['url'] ?? null) || $link['url'] === '') {
                continue;
            }

            $normalised[] = [
                'url' => $link['url'],
                'text' => is_string($link['text'] ?? null) ? $link['text'] : '',
                'internal' => (bool) ($link['internal'] ?? false),
                'rel' => is_string($link['rel'] ?? null) ? $link['rel'] : null,
            ];
        }

        return $normalised;
    }
}
