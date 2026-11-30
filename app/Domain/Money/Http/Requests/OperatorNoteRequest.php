<?php

namespace App\Domain\Money\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A finance operator's note on a manual money action (release an earning, resolve an exception). Shared by the
 * operator screens (Ops\MoneyController) and the finance API (FinanceOpsController), so both accept exactly the
 * same input (EA audit Q-02). Who may act is decided by the routes' middleware (can:money.finance, operator roles,
 * a recent sign-in), not here.
 */
class OperatorNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['note' => ['required', 'string', 'max:500']];
    }
}
