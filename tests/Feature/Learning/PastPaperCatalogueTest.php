<?php

namespace Tests\Feature\Learning;

use App\Domain\Learning\Enums\PaperKind;
use App\Domain\Learning\Library\PastPaperCatalogue;
use App\Domain\Learning\Models\PastPaper;
use App\Models\Subject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class PastPaperCatalogueTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function entry(array $overrides = []): array
    {
        return array_merge([
            'publisher' => 'dbe',
            'grade' => 12,
            'subject_label' => 'Mathematics',
            'year' => 2025,
            'session' => 'november',
            'paper_number' => 1,
            'kind' => 'question_paper',
            'languages' => ['en'],
            'title' => 'Paper 1 (English)',
            'source_url' => 'https://www.education.gov.za/LinkClick.aspx?fileticket=abc123&tabid=5742',
            'source_page_url' => 'https://www.education.gov.za/Curriculum/NationalSeniorCertificate(NSC)Examinations/2025NovemberExamPapers.aspx',
        ], $overrides);
    }

    public function test_records_metadata_and_the_publisher_link_and_refreshes_instead_of_duplicating(): void
    {
        $subject = Subject::query()->create(['name' => 'Mathematics', 'level' => 'Grade 12', 'is_active' => true]);
        $catalogue = app(PastPaperCatalogue::class);

        $paper = $catalogue->record($this->entry());
        $this->assertTrue($paper->wasRecentlyCreated);
        $this->assertSame($subject->id, $paper->subject_id);
        $this->assertSame(PaperKind::QuestionPaper, $paper->kind);
        $this->assertSame(['en'], $paper->languageCodes());
        $this->assertNotNull($paper->first_seen_at);

        $memo = $catalogue->record($this->entry(['kind' => 'memo', 'title' => 'Memo 1 (English)', 'source_url' => 'https://www.education.gov.za/LinkClick.aspx?fileticket=memo1']));
        $this->assertSame($paper->paper_key, $memo->paper_key, 'A paper and its memo share a key.');
        $paper2 = $catalogue->record($this->entry(['paper_number' => 2, 'source_url' => 'https://www.education.gov.za/LinkClick.aspx?fileticket=p2']));
        $this->assertNotSame($paper->paper_key, $paper2->paper_key);

        $again = $catalogue->record($this->entry(['title' => 'Paper 1 (English) revised']));
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame(3, PastPaper::query()->count());
        $this->assertSame('Paper 1 (English) revised', $again->title);
    }

    public function test_refuses_links_that_are_not_on_the_publishers_own_site(): void
    {
        $catalogue = app(PastPaperCatalogue::class);

        foreach ([
            'https://www.testpapers.co.za/gr12-mathematics',
            'https://drive.google.com/file/d/abc/view',
            'http://www.education.gov.za/LinkClick.aspx?fileticket=abc',
            'https://www.education.gov.za.evil.example/LinkClick.aspx',
            'https://user:pass@www.education.gov.za/x',
            'https://www.ieb.co.za/paper.pdf',
        ] as $url) {
            try {
                $catalogue->record($this->entry(['source_url' => $url]));
                $this->fail("Accepted {$url}");
            } catch (InvalidArgumentException) {
                // refused, as it should be
            }
        }

        $this->expectException(InvalidArgumentException::class);
        $catalogue->record($this->entry(['publisher' => 'testpapers']));
    }

    public function test_refuses_out_of_range_grades_and_years(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(PastPaperCatalogue::class)->record($this->entry(['grade' => 13]));
    }

    public function test_browse_filters_by_grade_subject_year_kind_language_and_search(): void
    {
        PastPaper::factory()->create(['title' => 'Paper 1 (English)', 'languages' => ',en,']);
        PastPaper::factory()->create(['title' => 'Paper 1 (Afrikaans)', 'languages' => ',af,']);
        PastPaper::factory()->create(['title' => 'Memo 1 (Afrikaans and English)', 'kind' => 'memo', 'languages' => ',af,en,']);
        PastPaper::factory()->create(['subject_label' => 'Physical Sciences', 'title' => 'Paper 2 (English)', 'paper_number' => 2, 'year' => 2024]);
        PastPaper::factory()->create(['grade' => 11, 'session' => 'common_paper', 'year' => 2018]);
        PastPaper::factory()->create(['is_active' => false]);

        $this->assertSame(5, PastPaper::query()->browse([])->count());
        $this->assertSame(4, PastPaper::query()->browse(['grade' => 12])->count());
        $this->assertSame(1, PastPaper::query()->browse(['subject' => 'Physical Sciences'])->count());
        $this->assertSame(1, PastPaper::query()->browse(['year' => 2024])->count());
        $this->assertSame(1, PastPaper::query()->browse(['kind' => 'memo'])->count());
        $this->assertSame(2, PastPaper::query()->browse(['language' => 'af'])->count());
        $this->assertSame(1, PastPaper::query()->browse(['q' => 'physical 2024'])->count());
        $this->assertSame(1, PastPaper::query()->browse(['session' => 'common_paper'])->count());
        $this->assertSame(5, PastPaper::query()->browse(['kind' => 'nonsense', 'language' => "en' OR 1=1"])->count());
    }
}
