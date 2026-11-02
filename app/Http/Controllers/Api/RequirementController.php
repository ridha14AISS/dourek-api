<?php

namespace App\Http\Controllers\Api;

use App\Enums\DocumentType;
use App\Enums\RequestReason;
use App\Http\Controllers\Controller;
use App\Services\DocumentRequirements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RequirementController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'document_type' => ['required', Rule::enum(DocumentType::class)],
            'reason'        => ['required', Rule::enum(RequestReason::class)],
            'is_student'    => ['nullable', 'boolean'],
        ]);

        $kinds = DocumentRequirements::for(
            DocumentType::from($data['document_type']),
            RequestReason::from($data['reason']),
            (bool) ($data['is_student'] ?? false)
        );

        return response()->json([
            'data' => array_map(fn ($kind) => [
                'kind'  => $kind->value,
                'label' => $kind->label(),
            ], $kinds),
        ]);
    }
}