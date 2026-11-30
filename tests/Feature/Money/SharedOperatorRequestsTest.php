<?php

namespace Tests\Feature\Money;

use App\Domain\Money\Http\Controllers\FinanceOpsController;
use App\Domain\Money\Http\Requests\DisputeOutcomeRequest;
use App\Domain\Money\Http\Requests\DraftPayoutBatchRequest;
use App\Domain\Money\Http\Requests\OperatorNoteRequest;
use App\Domain\Money\Http\Requests\PayoutFailedRequest;
use App\Domain\Ops\Http\Controllers\MoneyController;
use Illuminate\Support\Carbon;
use ReflectionMethod;
use Tests\TestCase;

/**
 * EA audit Q-02: the operator screens and the finance API perform the same money actions; they share one request
 * class each, so their rules cannot drift again (the payout batch date had: "today" on one, "now" on the other).
 */
class SharedOperatorRequestsTest extends TestCase
{
    public function test_both_controllers_use_the_same_request_for_each_shared_action(): void
    {
        foreach ([
            [OperatorNoteRequest::class, 'releaseLine', 'release'],
            [OperatorNoteRequest::class, 'resolveIssue', 'resolveIssue'],
            [DisputeOutcomeRequest::class, 'disputeOutcome', 'disputeOutcome'],
            [DraftPayoutBatchRequest::class, 'draftBatch', 'draftBatch'],
            [PayoutFailedRequest::class, 'payoutFailed', 'payoutFailed'],
        ] as [$request, $api, $screen]) {
            $this->assertSame($request, (string) (new ReflectionMethod(FinanceOpsController::class, $api))->getParameters()[0]->getType(), "API {$api}");
            $this->assertSame($request, (string) (new ReflectionMethod(MoneyController::class, $screen))->getParameters()[0]->getType(), "screen {$screen}");
        }
    }

    public function test_a_batch_is_cut_at_the_end_of_the_chosen_day_and_never_later_than_now(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));

        $past = DraftPayoutBatchRequest::create('/', 'POST', ['period_end' => '2026-11-30']);
        $past->setContainer($this->app)->validateResolved();
        $this->assertSame('2026-11-30 23:59:59', $past->periodEnd()->format('Y-m-d H:i:s'));

        $today = DraftPayoutBatchRequest::create('/', 'POST', ['period_end' => '2026-12-02 09:00']);
        $today->setContainer($this->app)->validateResolved();
        $this->assertSame('2026-12-02 10:00:00', $today->periodEnd()->format('Y-m-d H:i:s'));
    }
}
