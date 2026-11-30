<?php

namespace App\Domain\Learning\Models;

use App\Domain\Learning\Enums\PaperKind;
use App\Domain\Learning\Enums\PaperPublisher;
use App\Domain\Learning\Enums\PaperSession;
use App\Models\Subject;
use Database\Factories\PastPaperFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One past-paper file on a publisher's own site. Index and link only: Dot.Tutor keeps the metadata and the
 * publisher's link, never the file (docs/LIBRARY_RIGHTS_CHECK.md).
 */
class PastPaper extends Model
{
    /** Bumped after every indexer run so the cached filter lists (PastPaperController::facets) refresh. */
    public const CACHE_VERSION_KEY = 'past-papers:version';

    /** @use HasFactory<PastPaperFactory> */
    use HasFactory;

    protected $fillable = [
        'publisher', 'curriculum', 'grade', 'subject_id', 'subject_label', 'variant', 'year', 'session', 'paper_number',
        'kind', 'paper_key', 'languages', 'title', 'source_url', 'source_url_hash', 'source_page_url', 'link_status',
        'link_checked_at', 'first_seen_at', 'last_seen_at', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'publisher' => PaperPublisher::class,
            'session' => PaperSession::class,
            'kind' => PaperKind::class,
            'grade' => 'integer',
            'year' => 'integer',
            'paper_number' => 'integer',
            'is_active' => 'boolean',
            'link_checked_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    protected static function newFactory(): PastPaperFactory
    {
        return PastPaperFactory::new();
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return list<string> */
    public function languageCodes(): array
    {
        return array_values(array_filter(explode(',', (string) $this->languages)));
    }

    /** @param  list<string>  $codes */
    public static function encodeLanguages(array $codes): ?string
    {
        $codes = array_values(array_unique(array_filter(array_map(fn ($code) => strtolower(trim((string) $code)), $codes))));
        sort($codes);

        return $codes === [] ? null : ','.implode(',', $codes).',';
    }

    /** Files of the same paper (question paper, memo, addendum, answer book, in every language) share this key. */
    public static function paperKey(string $publisher, int $grade, string $subjectLabel, ?string $variant, int $year, string $session, ?int $paperNumber): string
    {
        return sha1(implode('|', [$publisher, $grade, mb_strtolower($subjectLabel), mb_strtolower((string) $variant), $year, $session, (string) $paperNumber]));
    }

    public static function hashUrl(string $url): string
    {
        return hash('sha256', $url);
    }

    /**
     * Visible, filtered catalogue.
     *
     * @param  Builder<self>  $query
     * @param  array{grade?: int|string|null, subject?: string|null, year?: int|string|null, session?: string|null, kind?: string|null, language?: string|null, q?: string|null}  $filters
     * @return Builder<self>
     */
    public function scopeBrowse(Builder $query, array $filters): Builder
    {
        $query->where('is_active', true);

        if (filled($filters['grade'] ?? null)) {
            $query->where('grade', (int) $filters['grade']);
        }
        if (filled($filters['subject'] ?? null)) {
            $query->where('subject_label', (string) $filters['subject']);
        }
        if (filled($filters['year'] ?? null)) {
            $query->where('year', (int) $filters['year']);
        }
        if (filled($filters['session'] ?? null) && PaperSession::tryFrom((string) $filters['session'])) {
            $query->where('session', (string) $filters['session']);
        }
        if (filled($filters['kind'] ?? null) && PaperKind::tryFrom((string) $filters['kind'])) {
            $query->where('kind', (string) $filters['kind']);
        }
        if (filled($filters['language'] ?? null) && preg_match('/^[a-z]{2,3}$/', (string) $filters['language'])) {
            $query->where('languages', 'like', '%,'.$filters['language'].',%');
        }
        if (filled($filters['q'] ?? null)) {
            foreach (preg_split('/\s+/', mb_strtolower(trim((string) $filters['q']))) ?: [] as $term) {
                $term = str_replace(['%', '_', '\\'], '', $term);
                if ($term === '') {
                    continue;
                }
                $like = '%'.$term.'%';
                $query->where(fn (Builder $q) => $q
                    ->whereRaw('LOWER(subject_label) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(title) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(variant, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('CAST(year AS CHAR(4)) LIKE ?', [$like]));
            }
        }

        return $query;
    }
}
