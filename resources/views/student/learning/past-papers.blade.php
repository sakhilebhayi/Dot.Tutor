{{-- /learning/past-papers (learning.past-papers.index): the past-paper catalogue. Index and link only: every file
     opens on its publisher's own site (docs/LIBRARY_RIGHTS_CHECK.md). From PastPaperController: $papers, $paginator,
     $filters, $gradeCounts, $subjectOptions, $yearOptions, $paperLanguages, $totalPapers. LearningComposer adds
     $languageNames. --}}
@php
    $f = $filters;
    $currentGrade = isset($f['grade']) ? (int) $f['grade'] : null;
    $stageFor = fn (int $grade) => match (true) { $grade <= 3 => 'foundation', $grade <= 6 => 'intermediate', $grade <= 9 => 'senior', default => 'fet' };
    // Fallbacks when the language table has not been seeded; the seeded native names win.
    $extraNames = ['en' => 'English', 'af' => 'Afrikaans', 'zu' => 'isiZulu', 'xh' => 'isiXhosa', 'nso' => 'Sepedi', 'tn' => 'Setswana',
        'st' => 'Sesotho', 'ts' => 'Xitsonga', 'ss' => 'siSwati', 've' => 'Tshivenda', 'nr' => 'isiNdebele', 'sgn' => 'South African Sign Language'];
    $langName = fn (string $code) => $languageNames[$code] ?? $extraNames[$code] ?? strtoupper($code);
    $langOptions = collect($paperLanguages)->mapWithKeys(fn ($code) => [$code => $langName($code)])->all();
    $filtered = collect($f)->except('grade')->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty();
    $keep = fn (array $over) => array_filter(array_merge($f, $over), fn ($v) => $v !== null && $v !== '');
    $sitting = null;
@endphp
<x-student.shell title="Past exam papers">
    <x-td.page-head title="Past exam papers"
        lede="Department of Basic Education question papers and memos from Grade 1 to Grade 12, sorted by grade, subject and sitting. Each file opens on education.gov.za, where the department publishes it." />

    <nav class="pp-shelf" aria-label="Grades">
        <a href="{{ route('learning.past-papers.index', $keep(['grade' => null, 'subject' => null])) }}" class="pp-shelf__all" @if ($currentGrade === null) aria-current="page" @endif>
            <span class="pp-shelf__label">Every grade</span><span class="pp-shelf__grade">All</span>
            <span class="pp-shelf__count">{{ number_format($totalPapers, 0, '.', ' ') }} {{ \Illuminate\Support\Str::plural('paper', $totalPapers) }}</span>
        </a>
        <ol class="pp-shelf__grades">
            @foreach (range(1, 12) as $grade)
                @php $count = $gradeCounts[$grade] ?? 0; @endphp
                <li>
                    @if ($count > 0)
                        <a href="{{ route('learning.past-papers.index', $keep(['grade' => $grade, 'subject' => null])) }}"
                           @class(['pp-spine', 'td-stage--'.$stageFor($grade)]) @if ($currentGrade === $grade) aria-current="page" @endif>
                            <span class="pp-spine__band" aria-hidden="true"></span>
                            <span class="pp-shelf__label">Grade</span><span class="pp-shelf__grade">{{ $grade }}</span>
                            <span class="pp-shelf__count">{{ $count }} <span class="td-sr">{{ \Illuminate\Support\Str::plural('paper', $count) }}</span></span>
                        </a>
                    @else
                        <span @class(['pp-spine', 'pp-spine--empty', 'td-stage--'.$stageFor($grade)]) @if ($currentGrade === $grade) aria-current="page" @endif>
                            <span class="pp-spine__band" aria-hidden="true"></span>
                            <span class="pp-shelf__label">Grade</span><span class="pp-shelf__grade">{{ $grade }}</span>
                            <span class="pp-shelf__count"><span aria-hidden="true">0</span><span class="td-sr">no papers yet</span></span>
                        </span>
                    @endif
                </li>
            @endforeach
        </ol>
    </nav>

    <div class="st-cols">
        <div class="st-stack">
            @if ($textbooks !== [])
                <section class="td-panel" aria-labelledby="pp-books-title">
                    <div class="td-panel__head"><h2 class="td-panel__title" id="pp-books-title">Free textbooks for Grade {{ $currentGrade }}</h2></div>
                    <ul class="st-list">
                        @foreach ($textbooks as $book)
                            <li class="st-row">
                                <div>
                                    <p class="st-row__title"><a href="{{ $book['url'] }}" target="_blank" rel="noopener noreferrer external" class="pp-book">{{ $book['title'] }}<x-td.icon name="external-link" /><span class="td-sr"> (opens siyavula.com in a new tab)</span></a></p>
                                    <p class="st-row__meta">© {{ $book['publisher'] }}, <a href="{{ $book['licence_url'] }}" target="_blank" rel="noopener noreferrer license">{{ $book['licence'] }}</a>. Read online at siyavula.com.</p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
            <section class="td-panel pp-results" aria-labelledby="pp-results-title">
                <div class="td-panel__head">
                    <h2 class="td-panel__title" id="pp-results-title">
                        {{ number_format($paginator->total(), 0, '.', ' ') }} {{ \Illuminate\Support\Str::plural('paper', $paginator->total()) }}@if ($currentGrade) in Grade {{ $currentGrade }}@endif
                    </h2>
                    <a href="#pp-filters" class="pp-jump">Filter papers</a>
                </div>
                @if ($papers->isEmpty())
                    @if ($currentGrade !== null && $currentGrade <= 9 && ! $filtered)
                        <x-td.state kind="empty" title="No Grade {{ $currentGrade }} papers yet">
                            The department's site has no national papers for this grade that Dot.Tutor links to yet. Its national assessments (2012 to 2015) and diagnostic tests cover the lower grades, and its exam papers Grades 10 to 12.
                        </x-td.state>
                    @elseif ($totalPapers === 0)
                        <x-td.state kind="empty" title="The catalogue is being filled">
                            Papers appear here as soon as the department's lists have been indexed.
                        </x-td.state>
                    @else
                        <x-td.state kind="empty" title="No papers match">
                            Try another subject or year, or clear the search.
                            <x-slot:actions><x-td.button variant="secondary" :href="route('learning.past-papers.index', $currentGrade ? ['grade' => $currentGrade] : [])">Clear filters</x-td.button></x-slot:actions>
                        </x-td.state>
                    @endif
                @else
                    <ul class="st-list pp-papers">
                        @foreach ($papers as $paper)
                            @php $thisSitting = $paper['year'].' '.$paper['session_label']; @endphp
                            @if ($thisSitting !== $sitting)
                                @php $sitting = $thisSitting; @endphp
                                <li class="pp-sitting"><h3 class="pp-sitting__title">{{ $paper['session_label'] }} {{ $paper['year'] }}</h3></li>
                            @endif
                            <li class="pp-paper">
                                <div class="pp-paper__head">
                                    <h4 class="pp-paper__title">
                                        {{ $paper['subject'] }}@if ($paper['paper_number']) <span class="pp-paper__number">Paper {{ $paper['paper_number'] }}</span>@endif
                                    </h4>
                                    <p class="st-row__meta st-inline st-dot">
                                        <span>Grade {{ $paper['grade'] }}</span>
                                        @if ($paper['variant'])<span>{{ $paper['variant'] }}</span>@endif
                                        <span>{{ $paper['session_label'] }} {{ $paper['year'] }}</span>
                                    </p>
                                </div>
                                @php $paperName = $paper['subject'].($paper['paper_number'] ? ' paper '.$paper['paper_number'] : '').', '.$paper['session_label'].' '.$paper['year']; @endphp
                                <table class="pp-grid">
                                    <caption class="td-sr">Files for {{ $paperName }}</caption>
                                    <thead>
                                        <tr>
                                            <td></td>
                                            @forelse ($paper['columns'] as $code)
                                                <th scope="col" @if ($code !== 'sgn') lang="{{ $code }}" @endif>{{ $langName($code) }}</th>
                                            @empty
                                                <th scope="col">File</th>
                                            @endforelse
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($paper['rows'] as $row)
                                            <tr>
                                                <th scope="row">{{ $row['kind_label'] }}</th>
                                                @foreach ($row['cells'] as $cell)
                                                    @if ($cell === null)
                                                        <td class="pp-grid__none"><span aria-hidden="true">–</span><span class="td-sr">Not published</span></td>
                                                    @else
                                                        @php $names = collect($cell['file']['languages'])->map($langName)->join(' and '); @endphp
                                                        <td @if ($cell['span'] > 1) colspan="{{ $cell['span'] }}" @endif>
                                                            <a href="{{ $cell['file']['url'] }}" @class(['pp-open', 'pp-open--memo' => $cell['file']['kind'] === 'memo']) target="_blank" rel="noopener noreferrer external">
                                                                <x-td.icon :name="$cell['file']['kind'] === 'memo' ? 'clipboard-check' : 'file'" />
                                                                <span>Open<span class="td-sr"> {{ mb_strtolower($cell['file']['kind_label']) }}{{ $names !== '' ? ', '.$names : '' }}, {{ $paperName }} (opens education.gov.za in a new tab)</span></span>
                                                                @if ($cell['span'] > 1)<span class="pp-open__both" aria-hidden="true">{{ $names }}</span>@endif
                                                                <x-td.icon name="external-link" class="pp-open__out" />
                                                            </a>
                                                        </td>
                                                    @endif
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                                <p class="pp-source"><x-td.icon name="shield-check" /><span>© {{ $paper['publisher_label'] }}, copyright reserved. Opens on education.gov.za.</span></p>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
            <x-td.pagination :paginator="$paginator" label="Past paper pages" />
        </div>

        <aside class="st-stack">
            <x-td.panel title="Find a paper" id="pp-filters">
                <form method="GET" action="{{ route('learning.past-papers.index') }}" role="search" aria-label="Filter past papers" class="st-form">
                    @if ($currentGrade)<input type="hidden" name="grade" value="{{ $currentGrade }}">@endif
                    <x-td.field label="Search" for="pp-q"><x-td.input type="search" name="q" id="pp-q" :value="$f['q'] ?? ''" maxlength="100" placeholder="Subject, year or paper" /></x-td.field>
                    <x-td.field label="Subject" for="pp-subject"><x-td.select name="subject" id="pp-subject" :value="$f['subject'] ?? null" placeholder="Any subject" :options="$subjectOptions" /></x-td.field>
                    <div class="pp-form__pair">
                        <x-td.field label="Year" for="pp-year"><x-td.select name="year" id="pp-year" :value="isset($f['year']) ? (string) $f['year'] : null" placeholder="Any year" :options="$yearOptions" /></x-td.field>
                        <x-td.field label="Sitting" for="pp-session"><x-td.select name="session" id="pp-session" :value="$f['session'] ?? null" placeholder="Any sitting" :options="collect(\App\Domain\Learning\Enums\PaperSession::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" /></x-td.field>
                        <x-td.field label="File" for="pp-kind"><x-td.select name="kind" id="pp-kind" :value="$f['kind'] ?? null" placeholder="Any file" :options="collect(\App\Domain\Learning\Enums\PaperKind::cases())->mapWithKeys(fn ($k) => [$k->value => $k->label()])->all()" /></x-td.field>
                        <x-td.field label="Language" for="pp-language"><x-td.select name="language" id="pp-language" :value="$f['language'] ?? null" placeholder="Any language" :options="$langOptions" /></x-td.field>
                    </div>
                    <div class="st-form__actions">
                        <x-td.button type="submit" variant="primary" icon="search">Show papers</x-td.button>
                        @if ($filtered)<x-td.button variant="quiet" :href="route('learning.past-papers.index', $currentGrade ? ['grade' => $currentGrade] : [])">Clear</x-td.button>@endif
                    </div>
                </form>
            </x-td.panel>
            <x-td.panel title="Where these papers come from">
                <div class="st-prose st-small">
                    <p>The Department of Basic Education publishes these papers and memos for learners to revise with. Dot.Tutor lists them so you can find the right one quickly; the files stay on the department's website and open there.</p>
                    <p>Copyright stays with the department. Memos are the department's marking guidelines, so check your own working against them rather than copying answers.</p>
                </div>
            </x-td.panel>
        </aside>
    </div>
</x-student.shell>
