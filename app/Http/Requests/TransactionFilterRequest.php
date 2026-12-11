<?php

namespace App\Http\Requests;

use App\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransactionFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'keyword' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in([
                Transaction::STATUS_DRAFT,
                Transaction::STATUS_DISETUJUI,
                Transaction::STATUS_DITOLAK,
            ])],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'budget_stage_id' => [
                'nullable',
                'integer',
                Rule::exists('budget_stages', 'id')->whereNull('deleted_at'),
            ],
        ];
    }
}
