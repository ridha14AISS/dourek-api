<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDossierRequest;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\DossierResource;
use App\Models\Dossier;
use App\Services\BookingService;
use App\Services\DossierPurger;
use App\Services\OverdueCatchUp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class DossierController extends Controller
{
    public function index(Request $request, OverdueCatchUp $catchUp): AnonymousResourceCollection
    {
        $catchUp->run(); // الغياب والجهوزية التي فاتت المجدول

        $dossiers = $request->user()->dossiers()
            ->with(['appointment.timeSlot', 'pickupAppointment.timeSlot', 'logs'])
            ->latest()
            ->get();

        return DossierResource::collection($dossiers);
    }

    public function store(StoreDossierRequest $request, BookingService $booking): JsonResponse
    {
        $appointment = $booking->book(
            $request->user(),
            $request->safe()->only(['document_type', 'reason', 'is_student', 'time_slot_id'])
        );

        return AppointmentResource::make($appointment)->response()->setStatusCode(201);
    }

    public function show(Request $request, Dossier $dossier): DossierResource
    {
        abort_unless($dossier->citizen_id === $request->user()->id, 404);

        return DossierResource::make($dossier->load(['appointment.timeSlot', 'pickupAppointment.timeSlot', 'logs']));
    }

    /** حجز موعد استلام الوثيقة بعد أن تصبح جاهزة */
    public function bookPickup(Request $request, Dossier $dossier, BookingService $booking): JsonResponse
    {
        abort_unless($dossier->citizen_id === $request->user()->id, 404);

        $data = $request->validate([
            'time_slot_id' => ['required', 'integer', 'exists:time_slots,id'],
        ]);

        $appointment = $booking->bookPickup($dossier, (int) $data['time_slot_id'], $request->user());

        return AppointmentResource::make($appointment)->response()->setStatusCode(201);
    }

    /** حذف ملف منتهٍ (مُسلَّم / مرفوض / غياب / ملغى) من القائمة نهائيًا */
    public function destroy(Request $request, Dossier $dossier, DossierPurger $purger): JsonResponse
    {
        abort_unless($dossier->citizen_id === $request->user()->id, 404);

        if (! $purger->canPurge($dossier)) {
            throw ValidationException::withMessages([
                'dossier' => ['لا يمكن حذف ملف ما زال قيد المعالجة أو لم تُستلم وثيقته بعد. يمكنك إلغاء موعده أولًا.'],
            ]);
        }

        $purger->purge($dossier);

        return response()->json(['message' => 'تم حذف الملف نهائيًا.']);
    }
}