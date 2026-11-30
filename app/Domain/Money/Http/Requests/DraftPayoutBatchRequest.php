<?php

namespace App\Domain\Money\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Drafting a payout batch up to a date. The screen allowed "today or earlier" and the API "now or earlier"; both now
 * accept any moment up to now, and the batch is cut at the end of that day, never later than now (EA audit Q-02).
 */
class DraftPayoutBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['period_end' => ['nullable', 'date', 'before_or_equal:now']];
    }

    public function periodEnd(): CarbonImmutable
    {
        $end = $this->validated('period_end');

        return $end !== null ? CarbonImmutable::parse($end)->endOfDay()->min(now()) : CarbonImmutable::now();
    }
}
