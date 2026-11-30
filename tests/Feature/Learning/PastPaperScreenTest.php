<?php

namespace Tests\Feature\Learning;

use App\Domain\Learning\Models\PastPaper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PastPaperScreenTest extends TestCase
{
    use LearningFixtures;
    use RefreshDatabase;

    private function seedPapers(): void
    {
        PastPaper::factory()->create(['title' => 'Paper 1 (English)', 'languages' => ',en,', 'source_url' => 'https://www.education.gov.za/LinkClick.aspx?fileticket=m1en', 'source_url_hash' => PastPaper::hashUrl('m1en')]);
        PastPaper::factory()->create(['title' => 'Paper 1 (Afrikaans)', 'languages' => ',af,']);
        PastPaper::factory()->create(['title' => 'Memo 1 (Afrikaans and English)', 'kind' => 'memo', 'languages' => ',af,en,']);
        PastPaper::factory()->create(['subject_label' => 'Physical Sciences', 'title' => 'Paper 2 (English)', 'paper_number' => 2, 'year' => 2024]);
        PastPaper::factory()->create(['grade' => 11, 'session' => 'common_paper', 'year' => 2018, 'subject_label' => 'Physical Sciences']);
        PastPaper::factory()->create(['is_active' => false, 'subject_label' => 'History']);
    }

    public function test_papers_are_grouped_with_their_memos_and_open_on_the_publishers_site(): void
    {
        $this->seedPapers();
        $this->actingAs($this->learner());

        $response = $this->get('/learning/past-papers')->assertOk();
        $response->assertSeeText('Past exam papers')
            ->assertSeeText('3 papers')
            ->assertSeeText('November 2025')
            ->assertSee('href="https://www.education.gov.za/LinkClick.aspx?fileticket=m1en"', false)
            ->assertSee('target="_blank" rel="noopener noreferrer external"', false)
            ->assertSeeText('opens education.gov.za in a new tab')
            ->assertSeeText('© Department of Basic Education, copyright reserved. Opens on education.gov.za.')
            ->assertSeeText('Memorandum')->assertSeeText('Afrikaans and English')
            ->assertDontSeeText('History');

        // Maths paper 1 (two question papers and one bilingual memo, one row) plus one file each for Physical Sciences paper 2 and the Grade 11 common paper.
        $this->assertSame(5, preg_match_all('/<a href="https:\/\/www\.education\.gov\.za\/[^"]*"\s+class="pp-open/', $response->getContent()));
        $this->assertSame(3, substr_count($response->getContent(), 'class="pp-paper"'));
    }

    public function test_grade_shelf_filters_and_explains_grades_without_papers(): void
    {
        $this->seedPapers();
        $this->actingAs($this->learner());

        $this->get('/learning/past-papers?grade=11')->assertOk()
            ->assertSeeText('1 paper in Grade 11')
            ->assertSee('aria-current="page"', false)
            ->assertSeeText('Common paper 2018');

        $this->get('/learning/past-papers?grade=4')->assertOk()
            ->assertSeeText('No Grade 4 papers yet')
            ->assertSee('aria-current="page"', false); // EA-9 U-2: a chosen grade is marked even when it has no papers yet

        $this->get('/learning/past-papers?grade=12&subject=Physical+Sciences')->assertOk()
            ->assertSeeText('1 paper in Grade 12')->assertSeeText('Paper 2');

        $this->get('/learning/past-papers?language=af&kind=memo')->assertOk()->assertSeeText('1 paper');
        $this->get('/learning/past-papers?q=nothing-like-this')->assertOk()->assertSeeText('No papers match');
        $this->get('/learning/past-papers?grade=13')->assertSessionHasErrors('grade');
    }

    public function test_json_api_returns_grouped_papers(): void
    {
        $this->seedPapers();
        $this->actingAs($this->learner());

        $this->getJson('/api/tutor/learning/past-papers?grade=12')->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.subject', 'Mathematics')
            ->assertJsonPath('data.0.publisher', 'dbe')
            ->assertJsonCount(3, 'data.0.files')
            ->assertJsonPath('data.0.files.0.kind', 'question_paper')
            ->assertJsonPath('data.0.files.2.kind', 'memo');
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/learning/past-papers')->assertRedirect();
    }

    public function test_open_textbooks_are_listed_for_the_grade_with_licence_and_link(): void
    {
        $this->seedPapers();
        $this->actingAs($this->learner());

        $this->get('/learning/past-papers?grade=8')->assertOk()
            ->assertSeeText('Free textbooks for Grade 8')
            ->assertSee('href="https://www.siyavula.com/read/za/mathematics/grade-8"', false)
            ->assertSee('href="https://www.siyavula.com/read/za/natural-sciences/grade-8"', false)
            ->assertSeeText('© Siyavula Education, CC BY 3.0.')
            ->assertSeeText('No Grade 8 papers yet');

        $this->get('/learning/past-papers?grade=12&subject=Physical+Sciences')->assertOk()
            ->assertSee('https://www.siyavula.com/read/za/physical-sciences/grade-12', false)
            ->assertDontSee('https://www.siyavula.com/read/za/mathematics/grade-12', false);

        $this->get('/learning/past-papers')->assertOk()->assertDontSeeText('Free textbooks');
        $this->get('/learning/past-papers?grade=3')->assertOk()->assertDontSeeText('Free textbooks');
    }

    public function test_textbook_list_only_links_checked_open_licence_pages(): void
    {
        $books = require app_path('Domain/Learning/Data/open_textbooks.php');

        $this->assertNotEmpty($books);
        foreach ($books as $book) {
            $this->assertStringStartsWith('https://www.siyavula.com/read/za/', $book['url']);
            $this->assertSame('CC BY 3.0', $book['licence']);
            $this->assertStringNotContainsString('computer', $book['url']);
            $this->assertStringNotContainsString('information-technology', $book['url']);
        }
    }

    public function test_filter_lists_are_cached_until_the_indexer_runs_again(): void
    {
        // EA-9 P-07: five aggregate queries per view became one cache read; the indexer bumps the version.
        $this->seedPapers();
        $this->actingAs($this->learner());
        $count = function (): int {
            $n = 0;
            DB::listen(function () use (&$n): void {
                $n++;
            });
            $this->get('/learning/past-papers')->assertOk();

            return $n;
        };

        $first = $count();
        $second = $count();
        $this->assertLessThan($first, $second, 'the second view reads the filter lists from the cache');

        PastPaper::factory()->create(['grade' => 9, 'subject_label' => 'Natural Sciences', 'session' => 'annual_assessment', 'year' => 2015]);
        $this->assertArrayNotHasKey(9, $this->get('/learning/past-papers')->viewData('gradeCounts'), 'still the cached counts');

        Cache::increment(PastPaper::CACHE_VERSION_KEY);
        $this->assertSame(1, $this->get('/learning/past-papers')->viewData('gradeCounts')[9] ?? null, 'fresh after the indexer bumps the version');
    }
}
