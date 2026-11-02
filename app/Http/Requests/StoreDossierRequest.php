<?php

namespace App\Http\Requests;

use App\Enums\DocumentType;
use App\Enums\RequestReason;
use App\Services\DocumentRequirements;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
            'birth_date'    => ['required', 'date', 'before:today', 'after:1900-01-01'],
            'birth_place'   => ['required', 'string', 'max:100'],
            'address'       => ['required', 'string', 'max:255'],
            'time_slot_id'  => ['required', 'integer', 'exists:time_slots,id'],
            'documents'     => ['required', 'array'],
            'documents.*'   => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:4096'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $type   = DocumentType::tryFrom((string) $this->input('document_type'));
                $reason = RequestReason::tryFrom((string) $this->input('reason'));

                if (! $type || ! $reason) {
                    return;
                }

                $student = $this->boolean('is_student') && DocumentRequirements::studentEligible($type, $reason);

                foreach (DocumentRequirements::for($type, $reason, $student) as $kind) {
                    if (! $this->hasFile("documents.{$kind->value}")) {
                        $validator->errors()->add(
                            "documents.{$kind->value}",
                            'الوثيقة مطلوبة: ' . $kind->label()
                        );
                    }
                }
            },
        ];
    }
}
