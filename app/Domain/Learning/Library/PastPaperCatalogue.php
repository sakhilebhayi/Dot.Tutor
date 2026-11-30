<?php

namespace App\Domain\Learning\Library;

use App\Domain\Learning\Enums\PaperKind;
use App\Domain\Learning\Enums\PaperPublisher;
use App\Domain\Learning\Enums\PaperSession;
use App\Domain\Learning\Models\PastPaper;
use App\Models\Subject;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The only way rows enter the past-paper catalogue. It enforces the rights decision (docs/LIBRARY_RIGHTS_CHECK.md):
 * only an approved publisher, only an https link on that publisher's own host, metadata only.
 */
class PastPaperCatalogue
{
    /**
     * Record (or refresh) one catalogued file. Returns the row; `wasRecentlyCreated` tells new from refreshed.
     *
     * @param  array{publisher: string, grade: int, subject_label: string, variant?: ?string, year: int, session: string, paper_number?: ?int, kind: string, languages?: list<string>, title: string, source_url: string, source_page_url?: ?string, curriculum?: string}  $entry
     */
    public function record(array $entry, ?Carbon $seenAt = null): PastPaper
    {
        $publisher = PaperPublisher::tryFrom($entry['publisher'] ?? '')
            ?? throw new InvalidArgumentException('Publisher is not approved for the catalogue.');
        $url = $this->assertPublisherLink($publisher, (string) $entry['source_url']);
        if (isset($entry['source_page_url'])) {
            $this->assertPublisherLink($publisher, (string) $entry['source_page_url']);
        }

        $grade = (int) $entry['grade'];
        if ($grade < 1 || $grade > 12) {
            throw new InvalidArgumentException('Grade must be 1 to 12.');
        }
        $year = (int) $entry['year'];
        if ($year < 1990 || $year > (int) now()->year + 1) {
            throw new InvalidArgumentException('Year is out of range.');
        }
        $session = PaperSession::from($entry['session']);
        $kind = PaperKind::from($entry['kind']);
        $subjectLabel = trim(preg_replace('/\s+/', ' ', (string) $entry['subject_label']) ?? '');
        if ($subjectLabel === '') {
            throw new InvalidArgumentException('Subject is required.');
        }

        $variant = filled($entry['variant'] ?? null) ? trim((string) $entry['variant']) : null;
        $paperNumber = isset($entry['paper_number']) ? (int) $entry['paper_number'] : null;
        $seenAt ??= now();
        $hash = PastPaper::hashUrl($url);
        $paper = PastPaper::query()->firstOrNew(['source_url_hash' => $hash]);
        $paper->fill([
            'publisher' => $publisher,
            'curriculum' => $entry['curriculum'] ?? 'za-caps',
            'grade' => $grade,
            'subject_id' => $this->matchSubject($subjectLabel),
            'subject_label' => $subjectLabel,
            'variant' => $variant,
            'year' => $year,
            'session' => $session,
            'paper_number' => $paperNumber,
            'kind' => $kind,
            'paper_key' => PastPaper::paperKey($publisher->value, $grade, $subjectLabel, $variant, $year, $session->value, $paperNumber),
            'languages' => PastPaper::encodeLanguages($entry['languages'] ?? []),
            'title' => mb_substr(trim((string) $entry['title']), 0, 255),
            'source_url' => $url,
            'source_page_url' => $entry['source_page_url'] ?? null,
            'last_seen_at' => $seenAt,
            'is_active' => true,
        ]);
        $paper->first_seen_at ??= $seenAt;
        $paper->save();

        return $paper;
    }

    /** Only https links on the publisher's own hosts. Returns the normalised URL. */
    public function assertPublisherLink(PaperPublisher $publisher, string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || ! in_array($host, $publisher->allowedHosts(), true)
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException("Link is not on {$publisher->shortLabel()}'s own site over https: {$url}");
        }

        return $url;
    }

    private function matchSubject(string $label): ?int
    {
        $base = trim(preg_replace('/\s*\(.*\)\s*$/', '', $label) ?? $label);

        return Subject::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($base)])->value('id');
    }
}
