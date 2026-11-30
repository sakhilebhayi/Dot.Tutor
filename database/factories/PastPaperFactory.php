<?php

namespace Database\Factories;

use App\Domain\Learning\Models\PastPaper;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PastPaper> */
class PastPaperFactory extends Factory
{
    protected $model = PastPaper::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $url = 'https://www.education.gov.za/LinkClick.aspx?fileticket='.fake()->unique()->bothify('????????###').'&tabid=5742';

        return [
            'paper_key' => fn (array $attributes) => PastPaper::paperKey('dbe', (int) $attributes['grade'], (string) $attributes['subject_label'], $attributes['variant'], (int) $attributes['year'], (string) $attributes['session'], $attributes['paper_number']),
            'publisher' => 'dbe',
            'curriculum' => 'za-caps',
            'grade' => 12,
            'subject_label' => 'Mathematics',
            'variant' => null,
            'year' => 2025,
            'session' => 'november',
            'paper_number' => 1,
            'kind' => 'question_paper',
            'languages' => ',en,',
            'title' => 'Paper 1 (English)',
            'source_url' => $url,
            'source_url_hash' => PastPaper::hashUrl($url),
            'source_page_url' => 'https://www.education.gov.za/Curriculum/NationalSeniorCertificate(NSC)Examinations/2025NovemberExamPapers.aspx',
            'link_status' => 'unchecked',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'is_active' => true,
        ];
    }
}
