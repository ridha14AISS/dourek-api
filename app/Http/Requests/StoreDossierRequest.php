<?php

namespace App\Http\Requests;

use App\Enums\DocumentType;
use App\Enums\RequestReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** طلب وثيقة وحجز موعد الإيداع. الوثائق لا تُرفع: تُحضَر يوم الموعد. */
class StoreDossierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'document_type' => ['required', Rule::enum(DocumentType::class)],
            'reason'        => ['required', Rule::enum(RequestReason::class)],
            'is_student'    => ['nullable', 'boolean'],
            'time_slot_id'  => ['required', 'integer', 'exists:time_slots,id'],
        ];
    }
}
