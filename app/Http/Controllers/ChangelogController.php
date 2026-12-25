<?php

namespace App\Http\Controllers;

use App\Support\Changelog\ChangelogEntry;
use App\Support\Changelog\ChangelogParser;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class ChangelogController extends Controller
{
    /**
     * «Novidades» shows the most recent releases only: the whole history is
     * hundreds of releases (about 1 MB of page data) that no teacher reads.
     */
    public const RECENT_RELEASES = 30;

    public function __construct(protected ChangelogParser $parser) {}

    public function index(): Response
    {
        return Inertia::render('changelog/Index', [
            'entries' => $this->recentEntries(base_path('CHANGELOG.md')),
        ]);
    }

    /**
     * Parsed once per CHANGELOG content: the key is the file's hash, so a
     * deploy with a new CHANGELOG is read again and never served stale.
     *
     * @return list<array{version: string, date: string, sections: list<array{category: string, items: list<string>}>}>
     */
    protected function recentEntries(string $path): array
    {
        $build = fn (): array => array_map(fn (ChangelogEntry $entry): array => [
            'version' => $entry->version,
            'date' => $entry->date,
            'sections' => $entry->sections,
        ], $this->parser->parse($path, self::RECENT_RELEASES));

        $hash = is_file($path) ? hash_file('xxh128', $path) : false;

        if ($hash === false) {
            return $build();
        }

        return Cache::remember('changelog:novidades:'.self::RECENT_RELEASES.':'.$hash, now()->addDay(), $build);
    }
}
