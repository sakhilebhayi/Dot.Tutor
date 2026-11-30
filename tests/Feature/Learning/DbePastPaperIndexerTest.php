<?php

namespace Tests\Feature\Learning;

use App\Domain\Learning\Library\DbePaperParser;
use App\Domain\Learning\Library\PoliteFetcher;
use App\Domain\Learning\Models\PastPaper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DbePastPaperIndexerTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = 'https://www.education.gov.za/Curriculum/NationalSeniorCertificate(NSC)Examinations/NSCPastExaminationpapers.aspx';

    private const SITTING = 'https://www.education.gov.za/Curriculum/NationalSeniorCertificate(NSC)Examinations/2025NovemberExamPapers.aspx';

    private string $cacheDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cacheDir = storage_path('framework/testing/past-paper-cache-'.uniqid());
        config([
            'learning.past_papers.dbe_index_url' => self::INDEX,
            'learning.past_papers.cache_dir' => $this->cacheDir,
            'learning.past_papers.delay_seconds' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cacheDir);
        parent::tearDown();
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/past-papers/{$name}"));
    }

    private function fakeDbe(string $robots = ''): void
    {
        Http::fake([
            'www.education.gov.za/robots.txt' => Http::response($robots, $robots === '' ? 404 : 200),
            'www.education.gov.za/Curriculum/NationalSeniorCertificate(NSC)Examinations/NSCPastExaminationpapers.aspx' => Http::response($this->fixture('dbe-index.html')),
            'www.education.gov.za/Curriculum/NationalSeniorCertificate(NSC)Examinations/2025NovemberExamPapers.aspx' => Http::response($this->fixture('dbe-sitting.html')),
            'www.education.gov.za/Default.aspx?tabid=1869' => Http::response($this->fixture('dbe-common.html')),
            '*' => Http::response('not found', 404),
        ]);
    }

    public function test_index_page_yields_dbe_sittings_with_year_session_and_grade(): void
    {
        $sittings = app(DbePaperParser::class)->sittings($this->fixture('dbe-index.html'), self::INDEX);
        $byLabel = collect($sittings)->keyBy('label');

        $this->assertSame(['year' => 2025, 'session' => 'november', 'grade' => 12],
            collect($byLabel['2025 November NSC Examination Papers'])->only(['year', 'session', 'grade'])->all());
        $this->assertSame(self::SITTING, $byLabel['2025 November NSC Examination Papers']['url']);
        $this->assertSame('https://www.education.gov.za/Default.aspx?tabid=1869', $byLabel['Grade 11 Common Paper (2015-2018)']['url']);
        $this->assertNull($byLabel['Grade 11 Common Paper (2015-2018)']['year']);
        $this->assertSame(11, $byLabel['Grade 11 Common Paper (2015-2018)']['grade']);
        $this->assertSame('supplementary', $byLabel['2018 Grade 12 NSC Supplementary Exams (Feb/March)']['session']);
    }

    public function test_sitting_page_files_are_described_by_subject_paper_kind_and_language(): void
    {
        $entries = collect(app(DbePaperParser::class)->papers($this->fixture('dbe-sitting.html'), self::SITTING,
            ['year' => 2025, 'session' => 'november', 'grade' => 12]))->keyBy('title');

        $this->assertSame(['Afrikaans First Additional Language', null, 1, 'question_paper', ['af']],
            array_values(collect($entries['Afrikaans FAL P1'])->only(['subject_label', 'variant', 'paper_number', 'kind', 'languages'])->all()));
        $this->assertSame('https://www.education.gov.za/LinkClick.aspx?fileticket=AAA1%3d&tabid=5742&portalid=0&mid=101', $entries['Afrikaans FAL P1']['source_url']);
        $this->assertSame('Eastern Cape', $entries['Afrikaans SAL P2 memo (Eastern Cape)']['variant']);
        $this->assertSame('memo', $entries['Afrikaans SAL P2 memo (Eastern Cape)']['kind']);
        $this->assertEqualsCanonicalizing(['en', 'af'], $entries['Memo 1 (Afrikaans and English)']['languages']);
        $this->assertSame('answer_book', $entries['Paper 2 Answerbook (English & Afrikaans)']['kind']);
        $this->assertSame('Engineering Graphics and Design', $entries['Memo 1 - Question 4 A3 (English)']['subject_label']);
        $this->assertSame('Question 4 A3', $entries['Memo 1 - Question 4 A3 (English)']['variant']);
        $this->assertSame('data_files', $entries['Data Files']['kind']);
    }

    public function test_common_paper_years_come_from_the_module_or_file_title(): void
    {
        $entries = collect(app(DbePaperParser::class)->papers($this->fixture('dbe-common.html'), 'https://www.education.gov.za/Default.aspx?tabid=1869',
            ['year' => null, 'session' => 'common_paper', 'grade' => 11]))->keyBy('title');

        $this->assertSame(2017, $entries['Paper 1 (English)']['year']);
        $this->assertSame('Physical Sciences', $entries['Paper 1 (English)']['subject_label']);
        $this->assertSame(2018, $entries['English FAL P3 Memo']['year']);
        $this->assertSame('English First Additional Language', $entries['English FAL P3 Memo']['subject_label']);
    }

    public function test_command_records_links_only_skips_foreign_hosts_and_reuses_its_cache(): void
    {
        $this->fakeDbe();

        $this->artisan('library:index-dbe')->assertSuccessful();

        // 7 DBE-hosted files on the sitting page (the Google Drive link is refused) + 2 common-paper files.
        $this->assertSame(9, PastPaper::query()->count());
        $this->assertSame(0, PastPaper::query()->where('source_url', 'like', '%drive.google%')->count());
        $this->assertSame(0, PastPaper::query()->where('source_url', 'like', '%testpapers%')->count());
        $this->assertSame(2, PastPaper::query()->where('grade', 11)->count());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'testpapers') || str_contains($request->url(), 'drive.google'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'fileticket'));
        Http::assertSent(fn (Request $request) => str_contains($request->header('User-Agent')[0] ?? '', 'StudyLibraryIndexer'));

        $pageHits = fn () => Http::recorded(fn (Request $request) => in_array($request->url(), [self::INDEX, self::SITTING, 'https://www.education.gov.za/Default.aspx?tabid=1869'], true))->count();
        $this->assertSame(3, $pageHits());
        $this->artisan('library:index-dbe')->assertSuccessful();
        $this->assertSame(9, PastPaper::query()->count());
        $this->assertSame(3, $pageHits(), 'The second run is served from the cache.');
    }

    public function test_files_gone_from_a_page_are_retired_and_dry_run_writes_nothing(): void
    {
        $this->fakeDbe();
        $this->artisan('library:index-dbe', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, PastPaper::query()->count());

        $this->artisan('library:index-dbe', ['--only' => ['2025 November']])->assertSuccessful();
        $gone = PastPaper::factory()->create(['source_page_url' => self::SITTING, 'last_seen_at' => now()->subDay()]);

        $this->travel(1)->minutes();
        $this->artisan('library:index-dbe', ['--only' => ['2025 November']])->assertSuccessful();
        $this->assertFalse($gone->fresh()->is_active);
        $this->assertSame(7, PastPaper::query()->where('is_active', true)->count());
    }

    public function test_robots_disallow_is_respected(): void
    {
        $this->fakeDbe("User-agent: *\nDisallow: /Curriculum/\n");

        $this->artisan('library:index-dbe')->assertFailed();
        $this->assertSame(0, PastPaper::query()->count());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'NSCPastExaminationpapers'));
    }

    public function test_robots_parser_reads_only_the_generic_agent_block(): void
    {
        $rules = (new PoliteFetcher)->parseRobots("User-agent: PetalBot\nDisallow: /\n\nUser-agent: *\nAllow: /\nDisallow: *?lightbox=\n# comment\n");
        $this->assertSame(['*?lightbox='], $rules);
    }

    public function test_live_requests_pause_between_calls(): void
    {
        config(['learning.past_papers.delay_seconds' => 4]);
        Http::fake(['*' => Http::response('<html></html>')]);
        $slept = [];
        $fetcher = new PoliteFetcher(function (float $seconds) use (&$slept): void {
            $slept[] = $seconds;
        });

        $fetcher->get('https://www.education.gov.za/a.aspx', useCache: false);
        $fetcher->get('https://www.education.gov.za/b.aspx', useCache: false);

        $this->assertNotEmpty($slept);
        $this->assertGreaterThan(3.5, max($slept));
    }
}
