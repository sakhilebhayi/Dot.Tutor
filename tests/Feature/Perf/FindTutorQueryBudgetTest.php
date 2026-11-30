<?php

namespace Tests\Feature\Perf;

use App\Domain\Academic\Services\ReferenceDataSync;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsOfferings;
use Tests\TestCase;

/** EA audit P-01: the find-a-tutor page used to run about ten statements per listed tutor (290 with 25 tutors). */
class FindTutorQueryBudgetTest extends TestCase
{
    use BuildsOfferings;
    use RefreshDatabase;

    private function statementsFor(User $viewer, string $url): int
    {
        $count = 0;
        DB::listen(function (QueryExecuted $q) use (&$count): void {
            $count++;
        });
        $this->app['auth']->forgetGuards();
        $this->actingAs($viewer)->get($url)->assertOk();

        return $count;
    }

    private function addTutors(int $n, $subject): void
    {
        for ($i = 0; $i < $n; $i++) {
            $tutor = $this->makeTutor(['headline' => 'Patient matric maths tutor'], $subject, $this->makeUser('Tutor '.uniqid()));
            $this->openWeek($tutor, '14:00', '20:00');
            $this->makeOffering($tutor, $subject);
        }
    }

    public function test_the_statement_count_does_not_grow_with_the_number_of_tutors(): void
    {
        app(ReferenceDataSync::class)->run();
        $maths = $this->makeSubject('Mathematics');
        $learner = User::factory()->create();
        $url = '/find-a-tutor?subject_id='.$maths->id;

        $this->addTutors(5, $maths);
        $few = $this->statementsFor($learner, $url);

        $this->addTutors(15, $maths);
        $many = $this->statementsFor($learner, $url);

        $this->assertLessThanOrEqual($few + 5, $many, "find-a-tutor: {$few} statements with 5 tutors, {$many} with 20");
        $this->assertLessThan(80, $many, 'find-a-tutor statement budget');
    }
}
