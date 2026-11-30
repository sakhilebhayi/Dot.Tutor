<?php

namespace App\Domain\Learning\Console;

use App\Domain\Learning\Enums\PaperPublisher;
use App\Domain\Learning\Library\DbePaperParser;
use App\Domain\Learning\Library\PastPaperCatalogue;
use App\Domain\Learning\Library\PoliteFetcher;
use App\Domain\Learning\Models\PastPaper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Index the Department of Basic Education's past papers into the catalogue: links and metadata only, never the files
 * (docs/LIBRARY_RIGHTS_CHECK.md). One-off command; cron runs essential jobs only.
 */
class IndexDbePastPapers extends Command
{
    protected $signature = 'library:index-dbe
        {--only=* : Index only sittings whose label contains this text (e.g. "2025 November")}
        {--dry-run : Parse and report without writing}
        {--fresh : Ignore the page cache}';

    protected $description = 'Index DBE past-paper links into the past-paper catalogue (metadata and links only)';

    public function handle(DbePaperParser $parser, PastPaperCatalogue $catalogue, PoliteFetcher $fetcher): int
    {
        $indexUrls = array_values(array_filter([
            (string) config('learning.past_papers.dbe_index_url'),
            (string) config('learning.past_papers.dbe_grades_1_9_index_url'),
        ]));
        $useCache = ! $this->option('fresh');
        $dryRun = (bool) $this->option('dry-run');
        $only = array_map('mb_strtolower', (array) $this->option('only'));

        $sittings = [];
        $indexesRead = 0;
        foreach ($indexUrls as $indexUrl) {
            try {
                $sittings = array_merge($sittings, $parser->sittings($fetcher->get($indexUrl, $useCache), $indexUrl));
                $indexesRead++;
            } catch (Throwable $e) {
                $this->warn('Could not read the index page '.$indexUrl.': '.$e->getMessage());
            }
        }
        if ($indexesRead === 0) {
            $this->error('Could not read any index page.');

            return self::FAILURE;
        }
        $sittings = collect($sittings)->unique('url')->values()->all();

        $sittings = array_values(array_filter($sittings, function (array $sitting) use ($catalogue, $only) {
            try {
                $catalogue->assertPublisherLink(PaperPublisher::Dbe, $sitting['url']);
            } catch (Throwable) {
                return false;
            }

            return $only === [] || collect($only)->contains(fn (string $needle) => str_contains(mb_strtolower($sitting['label']), $needle));
        }));
        $this->info(count($sittings).' sittings found.');

        $totals = ['new' => 0, 'refreshed' => 0, 'skipped' => 0, 'retired' => 0, 'failed_pages' => 0];
        foreach ($sittings as $sitting) {
            $runStartedAt = now();
            try {
                $entries = $parser->papers($fetcher->get($sitting['url'], $useCache), $sitting['url'], $sitting);
            } catch (Throwable $e) {
                $totals['failed_pages']++;
                $this->warn("  {$sitting['label']}: {$e->getMessage()}");

                continue;
            }

            $new = $refreshed = $skipped = 0;
            foreach ($entries as $entry) {
                if ($dryRun) {
                    $new++;

                    continue;
                }
                try {
                    $catalogue->record($entry, $runStartedAt)->wasRecentlyCreated ? $new++ : $refreshed++;
                } catch (Throwable $e) {
                    $skipped++;
                    $this->line("    skipped \"{$entry['title']}\": {$e->getMessage()}", verbosity: 'v');
                }
            }

            $retired = 0;
            if (! $dryRun && $entries !== []) {
                $retired = PastPaper::query()->where('source_page_url', $sitting['url'])->where('is_active', true)
                    ->where('last_seen_at', '<', $runStartedAt)->update(['is_active' => false]);
            }

            $totals['new'] += $new;
            $totals['refreshed'] += $refreshed;
            $totals['skipped'] += $skipped;
            $totals['retired'] += $retired;
            $this->line(sprintf('  %-55s %4d files (%d new, %d refreshed, %d skipped, %d retired)',
                $sitting['label'], count($entries), $new, $refreshed, $skipped, $retired));
        }

        if (! $dryRun) {
            Cache::add(PastPaper::CACHE_VERSION_KEY, 0);
            Cache::increment(PastPaper::CACHE_VERSION_KEY);
        }

        $this->info(sprintf('%s: %d new, %d refreshed, %d skipped, %d retired, %d pages failed, %d live requests.',
            $dryRun ? 'Dry run' : 'Done', $totals['new'], $totals['refreshed'], $totals['skipped'], $totals['retired'],
            $totals['failed_pages'], $fetcher->liveRequests));

        return $totals['failed_pages'] > 0 && $totals['new'] + $totals['refreshed'] === 0 ? self::FAILURE : self::SUCCESS;
    }
}
