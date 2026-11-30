<?php

namespace App\Domain\Money\Http\Requests;

use App\Domain\Money\Models\Dispute;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The outcome of a payment dispute; one rule set for the operator screen and the finance API (EA audit Q-02). */
class DisputeOutcomeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(Dispute::STATUSES)],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
