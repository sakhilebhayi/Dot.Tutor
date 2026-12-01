<?php

namespace App\Domain\Learning\Library;

/**
 * Reads the Department of Basic Education's past-paper pages (DNN "Documents" modules) into catalogue entries.
 *
 * Structure relied on (checked 2026-11-30 on pages from 2015 to 2026): each subject is a DNN Documents module whose
 * container title is the subject ("Accounting", "Mathematics: 2018"), with a table of TitleCell links whose text names
 * the file ("Paper 1 (English)", "Afrikaans FAL P1 memo"). The index page links each sitting with text such as
 * "2025 November NSC Examination Papers".
 */
class DbePaperParser
{
    /** Language subject modules on DBE pages, by the name DBE uses, to [catalogue name, language code]. */
    private const LANGUAGES = [
        'afrikaans' => ['Afrikaans', 'af'],
        'english' => ['English', 'en'],
        'isindebele' => ['isiNdebele', 'nr'],
        'isixhosa' => ['isiXhosa', 'xh'],
        'isizulu' => ['isiZulu', 'zu'],
        'sepedi' => ['Sepedi', 'nso'],
        'setswana' => ['Setswana', 'tn'],
        'sesotho' => ['Sesotho', 'st'],
        'siswati' => ['siSwati', 'ss'],
        'tshivenda' => ['Tshivenda', 've'],
        'xitsonga' => ['Xitsonga', 'ts'],
        'xistonga' => ['Xitsonga', 'ts'], // DBE's spelling on the 2012 exemplars
        'south african sign language' => ['South African Sign Language', 'sgn'],
        'sasl' => ['South African Sign Language', 'sgn'],
    ];

    private const TIERS = [
        'hl' => 'Home Language',
        'fal' => 'First Additional Language',
        'sal' => 'Second Additional Language',
    ];

    /** DBE spellings that differ from the subject catalogue. */
    private const SUBJECT_ALIASES = [
        'computer application technology' => 'Computer Applications Technology',
        'engineering graphic and design' => 'Engineering Graphics and Design',
        'agricultural management practice' => 'Agricultural Management Practices',
    ];

    /**
     * The sittings linked from an index page.
     *
     * @return list<array{url: string, label: string, year: ?int, session: string, grade: ?int}>
     */
    public function sittings(string $html, string $baseUrl): array
    {
        $found = [];
        preg_match_all('/<a\b[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/is', $html, $links, PREG_SET_ORDER);
        foreach ($links as [, $href, $text]) {
            $label = $this->text($text);
            if (! preg_match('/\b(19|20)\d{2}\b/', $label) && ! preg_match('/common paper/i', $label)) {
                continue;
            }
            if (! preg_match('/exam|paper|exemplar|common|ana tests|diagnostic test items|\bGEC\b|general education certificate/i', $label)) {
                continue;
            }
            // Pages about the assessments that hold no papers.
            if (preg_match('/guideline|timetable|report|results/i', $label)) {
                continue;
            }
            $url = $this->resolveLink(html_entity_decode($href, ENT_QUOTES | ENT_HTML5), $baseUrl);
            if ($url === null || isset($found[$url])) {
                continue;
            }
            $found[$url] = ['url' => $url, 'label' => $label] + $this->describeSitting($label);
        }

        return array_values($found);
    }

    /** @return array{year: ?int, session: string, grade: ?int} */
    public function describeSitting(string $label): array
    {
        $year = preg_match('/\b((?:19|20)\d{2})\b(?!\s*-\s*\d)/', $label, $m) && ! preg_match('/\d{4}\s*-\s*\d{4}/', $label)
            ? (int) $m[1] : null;
        // Grades 1-9 pages (ANA tests and exemplars, diagnostic items) cover several grades: each module names its own.
        $multiGrade = (bool) preg_match('/\bANA\b|annual national|diagnostic|grades\s/i', $label);
        // The GEC (General Education Certificate) is written at the end of Grade 9.
        $isGec = (bool) preg_match('/\bGEC\b|general education certificate/i', $label);
        $grade = preg_match('/grade\s*(1[0-2]|[1-9])\b/i', $label, $g) ? (int) $g[1] : ($isGec ? 9 : ($multiGrade ? null : 12));

        $session = match (true) {
            $isGec => 'gec',
            (bool) preg_match('/diagnostic/i', $label) => 'diagnostic',
            (bool) preg_match('/\bANA\b|annual national/i', $label) && ! preg_match('/exemplar/i', $label) => 'annual_assessment',
            (bool) preg_match('/common paper/i', $label) => 'common_paper',
            (bool) preg_match('/exemplar/i', $label) => 'exemplar',
            (bool) preg_match('/supplementary/i', $label) => 'supplementary',
            (bool) preg_match('/feb|march/i', $label) => 'feb_march',
            (bool) preg_match('/may|june/i', $label) => 'may_june',
            (bool) preg_match('/nov/i', $label) => 'november',
            default => 'other',
        };

        return ['year' => $year, 'session' => $session, 'grade' => $grade];
    }

    /**
     * Files on one sitting page.
     *
     * @param  array{year: ?int, session: string, grade: ?int}  $sitting
     * @return list<array{publisher: string, grade: int, subject_label: string, variant: ?string, year: int, session: string, paper_number: ?int, kind: string, languages: list<string>, title: string, source_url: string, source_page_url: string}>
     */
    public function papers(string $html, string $pageUrl, array $sitting): array
    {
        $entries = [];
        foreach ($this->modules($html) as ['title' => $module, 'body' => $body, 'links' => $isLinkList]) {
            // 2012 ANA exemplars: "GRADE 3 NUMERACY set 2". The set keeps each set's paper and memo paired.
            $set = null;
            if (preg_match('/\s*\bset\s*(\d+)\b\s*/i', $module, $sm)) {
                $set = 'Set '.$sm[1];
                $module = trim(str_replace($sm[0], ' ', $module));
            }
            $moduleYear = preg_match('/:\s*((?:19|20)\d{2})\s*$/', $module, $y) ? (int) $y[1] : null;
            // "Grade 1 literacy", "GRADE 9 NUMERACY", "Grade 3: Mathematics": the module's own grade, then its subject part.
            $moduleGrade = null;
            if (preg_match('/^grade\s*(1[0-2]|[1-9])\b\s*:?\s*(.*)$/i', $module, $mg)) {
                $moduleGrade = (int) $mg[1];
                $module = trim($mg[2]) !== '' ? trim($mg[2]) : $module;
            }
            $module = trim(preg_replace('/\s*:\s*[\d\s\-]+$/', '', $module) ?? $module);
            $module = trim(preg_replace('/\s*\((final|revised)\)\s*$/i', '', $module) ?? $module);

            // Documents modules name each file in a TitleCell link; link-list modules (GEC tests) are plain file links.
            $filePattern = $isLinkList
                ? '/<a\b[^>]*href="([^"]*fileticket=[^"]*)"[^>]*>(.*?)<\/a>/s'
                : '/ctlTitle_\d+"\s+href="([^"]+)"[^>]*>(.*?)<\/a>/s';
            preg_match_all($filePattern, $body, $files, PREG_SET_ORDER);
            foreach ($files as [, $href, $rawTitle]) {
                $title = $this->text($rawTitle);
                $url = $this->resolveLink(html_entity_decode($href, ENT_QUOTES | ENT_HTML5), $pageUrl);
                if ($url === null || $title === '') {
                    continue;
                }
                $docYear = null;
                if (preg_match('/^((?:19|20)\d{2})\s*:\s*(.+)$/', $title, $d)) {
                    $docYear = (int) $d[1];
                    $title = trim($d[2]);
                }
                $year = $docYear ?? $moduleYear ?? $sitting['year'];
                $grade = $moduleGrade ?? (preg_match('/^grade\s*(1[0-2]|[1-9])\b/i', $title, $tg) ? (int) $tg[1] : null) ?? $sitting['grade'];
                if ($year === null || $grade === null) {
                    continue;
                }

                $file = $sitting['session'] === 'gec' ? $this->describeGecFile($module, $title) : $this->describeFile($module, $title);
                if ($set !== null) {
                    $file['variant'] = trim($set.' '.($file['variant'] ?? ''));
                }
                $entries[] = ['publisher' => 'dbe', 'grade' => $grade, 'year' => $year, 'session' => $sitting['session'],
                    'title' => $title, 'source_url' => $url, 'source_page_url' => $pageUrl] + $file;
            }
        }

        return $entries;
    }

    /**
     * The file modules on a page, each read only up to its own end marker, so one module in an older container (the
     * 2012 exemplars' first module uses "title01" and has no files) cannot swallow its neighbours.
     *
     * @return list<array{title: string, body: string, links: bool}>
     */
    private function modules(string $html): array
    {
        $modules = [];
        preg_match_all('/DnnModule-(DNN_Documents|DNN_Links) DnnModule-(\d+)/', $html, $starts, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($starts as $start) {
            $from = $start[0][1] + strlen($start[0][0]);
            $end = strpos($html, 'End_Module_'.$start[2][0], $from);
            if ($end === false) {
                continue;
            }
            $chunk = substr($html, $from, $end - $from);
            if (! preg_match('/class="(?:eds_containerTitle|title01)">(.*?)<\/span>/s', $chunk, $t, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $modules[] = [
                'title' => $this->text($t[1][0]),
                'body' => substr($chunk, $t[0][1] + strlen($t[0][0])),
                'links' => $start[1][0] === 'DNN_Links',
            ];
        }

        return $modules;
    }

    /** GEC (General Education Certificate) subject abbreviations in Grade 9 file names, to [subject, variant]. */
    private const GEC_SUBJECTS = [
        'maths' => ['Mathematics', null],
        'mathematics' => ['Mathematics', null],
        'ems' => ['Economic and Management Sciences', null],
        'ns' => ['Natural Sciences', null],
        'lo' => ['Life Orientation', null],
        'technology' => ['Technology', null],
        'ss' => ['Social Sciences', null],
        'geography' => ['Social Sciences', 'Geography'],
        'history' => ['Social Sciences', 'History'],
        'dance' => ['Creative Arts', 'Dance'],
        'drama' => ['Creative Arts', 'Drama'],
        'music' => ['Creative Arts', 'Music'],
        'visual' => ['Creative Arts', 'Visual Arts'],
    ];

    /**
     * GEC Grade 9 file names: "Grade 9 Maths English Paper 1", "Grade 9 SS History Afrikaans", "Grade 9 Afrikaans NS",
     * "Grade 9 Dance English Memo", "Grade 9 Sepedi FAL". A module titled "Memos" holds memos.
     *
     * @return array{subject_label: string, variant: ?string, paper_number: ?int, kind: string, languages: list<string>}
     */
    public function describeGecFile(string $module, string $title): array
    {
        $words = preg_split('/\s+/', mb_strtolower(trim(preg_replace('/^grade\s*\d{1,2}\b/i', '', $title) ?? $title))) ?: [];
        $kind = in_array('memo', $words, true) || preg_match('/^memos?$/i', trim($module)) ? 'memo' : 'question_paper';
        $paperNumber = preg_match('/\bpaper\s*(\d)\b/i', $title, $n) ? (int) $n[1] : null;
        $language = collect($words)->map(fn (string $w) => self::LANGUAGES[$w] ?? null)->filter()->first();
        $tier = collect($words)->map(fn (string $w) => self::TIERS[$w] ?? null)->filter()->first();

        $subject = null;
        $variant = null;
        foreach ($words as $word) {
            if (isset(self::GEC_SUBJECTS[$word])) {
                [$subject, $wordVariant] = self::GEC_SUBJECTS[$word];
                $variant = $wordVariant ?? $variant;
            }
        }

        if ($subject === null && $language !== null) {
            // A language paper: "Sepedi FAL".
            return [
                'subject_label' => $tier !== null ? "{$language[0]} {$tier}" : $language[0],
                'variant' => null,
                'paper_number' => $paperNumber,
                'kind' => $kind,
                'languages' => [$language[1]],
            ];
        }

        return [
            'subject_label' => $subject ?? trim(preg_replace('/\b(memo|paper\s*\d)\b/i', '', $title) ?? $title),
            'variant' => $variant,
            'paper_number' => $paperNumber,
            'kind' => $kind,
            // The language a content subject is written in.
            'languages' => $language !== null ? [$language[1]] : [],
        ];
    }

    /** @return array{subject_label: string, variant: ?string, paper_number: ?int, kind: string, languages: list<string>} */
    public function describeFile(string $module, string $title): array
    {
        // Grades 1-9 file names: "Grade 1 Afrikaans Mathematics HL Exemplar memo", "Mathematics: Afrikaans", or just
        // "Afrikaans" under a Mathematics module. The grade lives in the module; "Exemplar" is the sitting.
        $title = trim(preg_replace('/^grade\s*\d{1,2}\s*:?\s*|\bexemplar\b/i', ' ', $title) ?? $title);
        $title = trim(preg_replace('/\s+/', ' ', $title) ?? $title);
        // Only the Grades 1-9 naming: NSC files always say "Paper 1 (English)" and take the general path below.
        $gradesOneToNineNaming = ! preg_match('/[()]|\bpaper\b|\bP\d\b|answer\s*book/i', $title);
        $titleIsMaths = (bool) preg_match('/mathematics/i', $title);
        $moduleIsMathsOnly = preg_match('/numeracy|mathematics/i', $module) && ! preg_match('/languag|literacy/i', $module);
        if ($gradesOneToNineNaming && ($titleIsMaths || $moduleIsMathsOnly) && ! preg_match('/^data\s*files?/i', $title)) {
            $words = preg_split('/[\s:]+/', mb_strtolower($title)) ?: [];
            $language = collect($words)->map(fn (string $w) => self::LANGUAGES[$w][1] ?? null)->filter()->first();

            return [
                'subject_label' => 'Mathematics',
                'variant' => null,
                'paper_number' => preg_match('/\b(?:paper|P)\s*(\d)\b/i', $title, $pn) ? (int) $pn[1] : null,
                'kind' => preg_match('/memo|marking guideline/i', $title) ? 'memo' : 'question_paper',
                'languages' => $language !== null ? [$language] : [],
            ];

        }

        $kind = match (true) {
            (bool) preg_match('/memo|marking guideline/i', $title) => 'memo',
            (bool) preg_match('/answer\s*book/i', $title) => 'answer_book',
            (bool) preg_match('/addendum|annexure/i', $title) => 'addendum',
            (bool) preg_match('/data\s*files?/i', $title) => 'data_files',
            (bool) preg_match('/paper|\bP\d\b/i', $title) => 'question_paper',
            default => 'other',
        };
        $paperNumber = preg_match('/\b(?:paper|memo|P)\s*(\d)\b/i', $title, $n) ? (int) $n[1] : null;

        $language = self::LANGUAGES[mb_strtolower($module)] ?? null;
        if ($language === null && preg_match('/^(\w+)\s+(HL|FAL|SAL)\b/i', $title, $lt)) {
            $language = self::LANGUAGES[mb_strtolower($lt[1])] ?? null;
        }
        // A bare language name ("Sepedi") under a "Home Language" module (diagnostic items).
        $language ??= self::LANGUAGES[mb_strtolower($title)] ?? null;
        if ($language !== null) {
            [$name, $code] = $language;
            $tier = preg_match('/\b(HL|FAL|SAL)\b/i', $title, $t) ? self::TIERS[strtolower($t[1])]
                : (preg_match('/first additional/i', $module) ? self::TIERS['fal'] : (preg_match('/home language/i', $module) ? self::TIERS['hl'] : null));
            // A named language paper with no other marker is a question paper (Grades 1-9 file names carry no "Paper").
            if ($kind === 'other') {
                $kind = 'question_paper';
            }
            $rest = preg_replace('/^\S+\s+(HL|FAL|SAL)\b|\b(P|Paper|Memo)\s*\d\b|\bmemo\b|\bpaper\b/i', ' ', $title) ?? '';
            $variant = trim(preg_replace('/\s+/', ' ', $rest) ?? '', " ()-\t");

            return [
                'subject_label' => $tier !== null ? "{$name} {$tier}" : $name,
                'variant' => $variant !== '' ? $variant : null,
                'paper_number' => $paperNumber,
                'kind' => $kind,
                'languages' => [$code],
            ];
        }

        $languages = [];
        if (preg_match('/\(([^)]*)\)\s*$/', $title, $p)) {
            if (preg_match('/english/i', $p[1])) {
                $languages[] = 'en';
            }
            if (preg_match('/afrikaans/i', $p[1])) {
                $languages[] = 'af';
            }
        }
        $variant = trim(preg_replace('/\s+/', ' ', preg_replace(
            '/\([^)]*\)\s*$|\b(paper|memo)\s*\d\b|\banswer\s*book\b|\baddendum\b|\bdata\s*files?\b|^\s*-|\s-\s*$/i', ' ', $title) ?? '') ?? '');
        $variant = trim($variant, " -\t");

        return [
            'subject_label' => self::SUBJECT_ALIASES[mb_strtolower($module)] ?? $module,
            'variant' => $variant !== '' ? $variant : null,
            'paper_number' => $paperNumber,
            'kind' => $kind,
            'languages' => $languages,
        ];
    }

    /** Absolute https URL on the same host, with DNN "LinkClick?link=" redirects unwrapped. */
    public function resolveLink(string $href, string $baseUrl): ?string
    {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, '#') || str_starts_with(strtolower($href), 'javascript:') || str_starts_with(strtolower($href), 'mailto:')) {
            return null;
        }
        $base = parse_url($baseUrl);
        $origin = ($base['scheme'] ?? 'https').'://'.($base['host'] ?? '');

        if (preg_match('/LinkClick\.aspx\?link=([^&]+)/i', $href, $l)) {
            $target = trim(rawurldecode($l[1]), ' +');
            $href = ctype_digit($target) ? "/Default.aspx?tabid={$target}" : $target;
        }
        $href = preg_replace('/&forcedownload=true/i', '', $href) ?? $href;

        $url = match (true) {
            (bool) preg_match('#^https?://#i', $href) => $href,
            str_starts_with($href, '//') => 'https:'.$href,
            str_starts_with($href, '/') => $origin.$href,
            default => rtrim(dirname($baseUrl), '/').'/'.$href,
        };

        return preg_replace('#^http://#i', 'https://', $url);
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)) ?? '');
    }
}
