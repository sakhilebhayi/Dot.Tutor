<?php

namespace App\Domain\Money\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Why a payout failed; one rule set for the operator screen and the finance API (EA audit Q-02). */
class PayoutFailedRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:255']];
    }
}
