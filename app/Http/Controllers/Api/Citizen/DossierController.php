<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDossierRequest;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\DossierResource;
use App\Models\Dossier;
use App\Services\BookingService;
use App\Services\DossierPurger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class DossierController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $dossiers = $request->user()->dossiers()
            ->with(['appointment.timeSlot', 'logs'])
            ->latest()
            ->get();

        return DossierResource::collection($dossiers);
    }

    public function store(StoreDossierRequest $request, BookingService $booking): JsonResponse
    {
        $appointment = $booking->book(
            $request->user(),
            $request->safe()->only([
                'document_type', 'reason', 'is_student', 'birth_date',
                'birth_place', 'address', 'time_slot_id',
            ]),
            $request->file('documents')
        );

        return AppointmentResource::make($appointment)->response()->setStatusCode(201);
    }

    public function show(Request $request, Dossier $dossier): DossierResource
    {
        abort_unless($dossier->citizen_id === $request->user()->id, 404);

        return DossierResource::make($dossier->load(['documents', 'appointment.timeSlot']));
    }

    /** حذف ملف منتهٍ (جاهز / مرفوض / غياب / ملغى) مع وثائقه لتحرير المساحة */
    public function destroy(Request $request, Dossier $dossier, DossierPurger $purger): JsonResponse
    {
        abort_unless($dossier->citizen_id === $request->user()->id, 404);

        if (! $purger->canPurge($dossier)) {
            throw ValidationException::withMessages([
                'dossier' => ['لا يمكن حذف ملف ما زال قيد المعالجة. يمكنك إلغاء موعده أولًا.'],
            ]);
        }

        $purger->purge($dossier);

        return response()->json(['message' => 'تم حذف الملف ووثائقه نهائيًا.']);
    }
}