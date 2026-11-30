<?php

namespace App\Domain\Learning\Http\Controllers;

use App\Domain\Learning\Enums\PaperKind;
use App\Domain\Learning\Enums\PaperSession;
use App\Domain\Learning\Models\PastPaper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Past-paper catalogue: browse and search by grade, subject, year, sitting, kind and language. Index and link only;
 * every file opens on its publisher's site (docs/LIBRARY_RIGHTS_CHECK.md).
 */
class PastPaperController extends LearningController
{
    private const SESSION_ORDER = "CASE MIN(session) WHEN 'november' THEN 1 WHEN 'may_june' THEN 2 WHEN 'feb_march' THEN 3 WHEN 'supplementary' THEN 4 WHEN 'common_paper' THEN 5 WHEN 'exemplar' THEN 6 WHEN 'annual_assessment' THEN 7 ELSE 9 END";

    public function index(Request $request): JsonResponse|View
    {
        $filters = $request->validate([
            'grade' => ['nullable', 'integer', 'between:1,12'],
            'subject' => ['nullable', 'string', 'max:160'],
            'year' => ['nullable', 'integer', 'between:1990,2100'],
            'session' => ['nullable', Rule::in(PaperSession::values())],
            'kind' => ['nullable', Rule::in(PaperKind::values())],
            'language' => ['nullable', 'string', 'regex:/^[a-z]{2,3}$/'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $page = PastPaper::query()->browse($filters)
            ->select('paper_key')
            ->selectRaw('MAX(year) AS sort_year, MIN(subject_label) AS sort_subject, MIN(COALESCE(variant, \'\')) AS sort_variant, MIN(paper_number) AS sort_paper')
            ->groupBy('paper_key')
            ->orderByDesc('sort_year')->orderByRaw(self::SESSION_ORDER)->orderBy('sort_subject')->orderBy('sort_variant')->orderBy('sort_paper')
            ->paginate(20)->withQueryString();

        $keys = $page->getCollection()->pluck('paper_key')->all();
        $files = PastPaper::query()->browse($filters)->whereIn('paper_key', $keys)->get()->groupBy('paper_key');
        $papers = collect($keys)->map(fn (string $key) => $this->presentPaper($files->get($key, collect())))->filter()->values();

        if ($this->wantsJson($request)) {
            return response()->json(['data' => $papers, 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
        }

        return view('student.learning.past-papers', [
            'papers' => $papers,
            'paginator' => $page,
            'filters' => $filters,
            ...$this->facets($filters['grade'] ?? null),
            'textbooks' => $this->textbooks($filters),
        ]);
    }

    /**
     * The filter lists and counts, which change only when the indexer runs: cached per grade under a version the indexer
     * bumps (EA-9 P-07; they were five aggregate queries over the whole catalogue on every view).
     *
     * @return array{gradeCounts: array<int, int>, subjectOptions: array<string, string>, yearOptions: array<string, string>, paperLanguages: list<string>, totalPapers: int}
     */
    private function facets(int|string|null $grade): array
    {
        $version = (int) Cache::get(PastPaper::CACHE_VERSION_KEY, 0);

        return Cache::remember("past-papers:facets:v{$version}:g".($grade ?: 'all'), now()->addHours(6), function () use ($grade): array {
            $active = PastPaper::query()->where('is_active', true);

            return [
                'gradeCounts' => (clone $active)->selectRaw('grade, COUNT(DISTINCT paper_key) AS papers')->groupBy('grade')->pluck('papers', 'grade')->map(fn ($n) => (int) $n)->all(),
                'subjectOptions' => (clone $active)->when($grade, fn ($q, $g) => $q->where('grade', (int) $g))
                    ->distinct()->orderBy('subject_label')->pluck('subject_label')->mapWithKeys(fn ($s) => [$s => $s])->all(),
                'yearOptions' => (clone $active)->distinct()->orderByDesc('year')->pluck('year')->mapWithKeys(fn ($y) => [(string) $y => (string) $y])->all(),
                'paperLanguages' => (clone $active)->distinct()->pluck('languages')
                    ->flatMap(fn ($codes) => array_filter(explode(',', (string) $codes)))->unique()->sort()->values()->all(),
                'totalPapers' => (clone $active)->distinct()->count('paper_key'),
            ];
        });
    }

    /**
     * Openly licensed textbooks for the chosen grade (and subject), linked on the publisher's site.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function textbooks(array $filters): array
    {
        if (blank($filters['grade'] ?? null)) {
            return [];
        }

        return collect(require app_path('Domain/Learning/Data/open_textbooks.php'))
            ->where('grade', (int) $filters['grade'])
            ->when(filled($filters['subject'] ?? null), fn (Collection $books) => $books->where('subject', $filters['subject']))
            ->sortBy('subject')->values()->all();
    }

    /**
     * @param  Collection<int, PastPaper>  $files
     * @return array<string, mixed>|null
     */
    private function presentPaper(Collection $files): ?array
    {
        $first = $files->first();
        if ($first === null) {
            return null;
        }

        return [
            'key' => $first->paper_key,
            'grade' => $first->grade,
            'subject' => $first->subject_label,
            'variant' => $first->variant,
            'paper_number' => $first->paper_number,
            'year' => $first->year,
            'session' => $first->session->value,
            'session_label' => $first->session->label(),
            'publisher' => $first->publisher->value,
            'publisher_label' => $first->publisher->label(),
            'publisher_short' => $first->publisher->shortLabel(),
            'attribution' => $first->publisher->attribution(),
            'files' => $presented = $files
                ->sortBy(fn (PastPaper $file) => sprintf('%d|%s|%s', $file->kind->position(), $file->variant, $file->languages))
                ->map(fn (PastPaper $file) => [
                    'id' => $file->id,
                    'kind' => $file->kind->value,
                    'kind_label' => $file->kind->label(),
                    'title' => $file->title,
                    'languages' => $file->languageCodes(),
                    'url' => $file->source_url,
                    'link_status' => $file->link_status,
                ])->values()->all(),
            ...$this->grid($presented),
        ];
    }

    /**
     * Lay a paper's files out as rows (question paper, memo, extras) by language columns, so a paper and its memo in
     * the same language sit in one column. A bilingual file spans the columns it covers.
     *
     * @param  list<array<string, mixed>>  $files
     * @return array{columns: list<string>, rows: list<array{kind: string, kind_label: string, cells: list<array{file: array<string, mixed>, span: int}|null>}>}
     */
    private function grid(array $files): array
    {
        $columns = collect($files)->flatMap(fn (array $file) => $file['languages'])->unique()
            ->sortBy(fn (string $code) => match ($code) {
                'en' => '0', 'af' => '1', default => '2'.$code
            })->values()->all();
        $width = max(1, count($columns));

        $rows = [];
        foreach (collect($files)->groupBy('kind') as $kindFiles) {
            $pending = $kindFiles->values()->all();
            while ($pending !== []) {
                $cells = [];
                $used = [];
                for ($i = 0; $i < $width;) {
                    $match = null;
                    foreach ($pending as $index => $file) {
                        if (! in_array($index, $used, true) && ($file['languages'] === [] || $columns === [] || in_array($columns[$i], $file['languages'], true))) {
                            $match = $index;
                            break;
                        }
                    }
                    if ($match === null) {
                        $cells[] = null;
                        $i++;

                        continue;
                    }
                    $used[] = $match;
                    $span = 1;
                    $languages = $pending[$match]['languages'];
                    while ($i + $span < $width && ($languages === [] || in_array($columns[$i + $span], $languages, true))) {
                        $span++;
                    }
                    $cells[] = ['file' => $pending[$match], 'span' => $span];
                    $i += $span;
                }
                if ($used === []) {
                    // Nothing placed (should not happen): list the rest one per row rather than loop forever.
                    $used = [array_key_first($pending)];
                    $cells = [['file' => $pending[$used[0]], 'span' => $width]];
                }
                $rows[] = ['kind' => $pending[$used[0]]['kind'], 'kind_label' => $pending[$used[0]]['kind_label'], 'cells' => $cells];
                $pending = array_values(array_diff_key($pending, array_flip($used)));
            }
        }

        return ['columns' => $columns, 'rows' => $rows];
    }
}
