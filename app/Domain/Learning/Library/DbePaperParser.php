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
     * @return list<array{url: string, label: string, year: ?int, session: string, grade: int}>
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
            if (! preg_match('/exam|paper|exemplar|common/i', $label)) {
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

    /** @return array{year: ?int, session: string, grade: int} */
    public function describeSitting(string $label): array
    {
        $year = preg_match('/\b((?:19|20)\d{2})\b(?!\s*-\s*\d)/', $label, $m) && ! preg_match('/\d{4}\s*-\s*\d{4}/', $label)
            ? (int) $m[1] : null;
        $grade = preg_match('/grade\s*(1[0-2]|[1-9])\b/i', $label, $g) ? (int) $g[1] : 12;

        $session = match (true) {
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
     * @param  array{year: ?int, session: string, grade: int}  $sitting
     * @return list<array{publisher: string, grade: int, subject_label: string, variant: ?string, year: int, session: string, paper_number: ?int, kind: string, languages: list<string>, title: string, source_url: string, source_page_url: string}>
     */
    public function papers(string $html, string $pageUrl, array $sitting): array
    {
        $entries = [];
        preg_match_all('/DnnModule-DNN_Documents DnnModule-(\d+).*?eds_containerTitle">(.*?)<\/span>(.*?)End_Module_\1/s', $html, $modules, PREG_SET_ORDER);
        foreach ($modules as [, , $moduleTitle, $body]) {
            $module = $this->text($moduleTitle);
            $moduleYear = preg_match('/:\s*((?:19|20)\d{2})\s*$/', $module, $y) ? (int) $y[1] : null;
            $module = trim(preg_replace('/\s*:\s*[\d\s\-]+$/', '', $module) ?? $module);
            $module = trim(preg_replace('/\s*\((final|revised)\)\s*$/i', '', $module) ?? $module);

            preg_match_all('/ctlTitle_\d+"\s+href="([^"]+)"[^>]*>(.*?)<\/a>/s', $body, $files, PREG_SET_ORDER);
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
                if ($year === null) {
                    continue;
                }

                $entries[] = ['publisher' => 'dbe', 'grade' => $sitting['grade'], 'year' => $year, 'session' => $sitting['session'],
                    'title' => $title, 'source_url' => $url, 'source_page_url' => $pageUrl] + $this->describeFile($module, $title);
            }
        }

        return $entries;
    }

    /** @return array{subject_label: string, variant: ?string, paper_number: ?int, kind: string, languages: list<string>} */
    public function describeFile(string $module, string $title): array
    {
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
        if ($language !== null) {
            [$name, $code] = $language;
            $tier = preg_match('/\b(HL|FAL|SAL)\b/i', $title, $t) ? self::TIERS[strtolower($t[1])] : null;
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
