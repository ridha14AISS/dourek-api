<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Enums\DocumentKind;
use App\Enums\DossierStatus;
use App\Enums\ReviewStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\DossierResource;
use App\Models\Dossier;
use App\Models\DossierDocument;
use App\Models\User;
use App\Notifications\DossierCorrected;
use App\Services\DocumentRequirements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class DossierDocumentController extends Controller
{
    public function update(Request $request, Dossier $dossier): DossierResource
    {
        abort_unless($dossier->citizen_id === $request->user()->id, 404);

        $request->validate([
            'documents'   => ['required', 'array', 'min:1'],
            'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:4096'],
        ]);

        $allowed = array_map(
            fn ($kind) => $kind->value,
            DocumentRequirements::for($dossier->document_type, $dossier->reason, (bool) $dossier->is_student_priority)
        );

        $files = $request->file('documents', []);

        foreach (array_keys($files) as $kind) {
            if (! in_array($kind, $allowed, true)) {
                throw ValidationException::withMessages([
                    "documents.{$kind}" => ['هذه الوثيقة غير مطلوبة في ملفك.'],
                ]);
            }
        }

        $stored   = [];
        $replaced = [];
        $notify   = null; // [reviewerId, labels] إن كان الملف قد أُخطر بنقصه

        try {
            DB::transaction(function () use ($dossier, $files, &$stored, &$replaced, &$notify) {
                $locked = Dossier::whereKey($dossier->id)
                    ->lockForUpdate()
                    ->with('appointment.timeSlot')
                    ->firstOrFail();

                $started = $locked->appointment
                    && $locked->appointment->timeSlot->startsAt()->lt(now());

                if ($locked->status !== DossierStatus::Waiting || ! $locked->appointment || $started) {
                    throw ValidationException::withMessages([
                        'documents' => ['لا يمكن تعديل وثائق هذا الملف في حالته الحالية.'],
                    ]);
                }

                $correctedAt = now();
                $wasFlagged  = $locked->review_status === ReviewStatus::NeedsCorrection;
                $reviewerId  = $locked->reviewed_by;

                foreach ($files as $kind => $file) {
                    $path     = $file->store("dossiers/{$locked->id}", 'local');
                    $stored[] = $path;

                    $document = DossierDocument::where('dossier_id', $locked->id)
                        ->where('kind', $kind)
                        ->first();

                    if ($document) {
                        $replaced[] = $document->path;
                        $document->update([
                            'path'          => $path,
                            'original_name' => $file->getClientOriginalName(),
                            'corrected_at'  => $correctedAt, // يظهر للعون أن هذه الوثيقة صُحّحت
                        ]);
                    } else {
                        DossierDocument::create([
                            'dossier_id'    => $locked->id,
                            'kind'          => DocumentKind::from($kind),
                            'path'          => $path,
                            'original_name' => $file->getClientOriginalName(),
                        ]);
                    }
                }

                $locked->update([
                    // نحتفظ بما طلبه العون ليراه عند المراجعة بعد التصحيح
                    'correction_note' => $locked->review_note ?: $locked->correction_note,
                    'review_status' => ReviewStatus::Pending,
                    'review_note'   => null,
                    'reviewed_at'   => null,
                    'reviewed_by'   => null,
                ]);

                $labels = implode('، ', array_map(
                    fn ($kind) => DocumentKind::from($kind)->label(),
                    array_keys($files)
                ));

                $locked->logs()->create([
                    'from_status' => DossierStatus::Waiting->value,
                    'to_status'   => DossierStatus::Waiting->value,
                    'changed_by'  => $locked->citizen_id,
                    'note'        => "استبدال وثائق من طرف المواطن: {$labels}",
                ]);

                if ($wasFlagged) {
                    $notify = [$reviewerId, array_map(fn ($kind) => DocumentKind::from($kind)->label(), array_keys($files))];
                }
            });
        } catch (Throwable $e) {
            // لا نترك ملفات يتيمة إذا فشلت المعاملة
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        // بعد نجاح المعاملة نحذف الملفات القديمة
        foreach ($replaced as $old) {
            Storage::disk('local')->delete($old);
        }

        $dossier->refresh()->load(['citizen', 'documents', 'appointment.timeSlot']);

        // نُعلم العون الذي أخطر المواطن (وإن لم يوجد أو جُمّد حسابه فكل الأعوان النشطين)
        if ($notify) {
            [$reviewerId, $labels] = $notify;

            $recipients = User::query()
                ->where('role', 'agent')
                ->where('is_active', true)
                ->when($reviewerId, fn ($q) => $q->whereKey($reviewerId))
                ->get();

            if ($recipients->isEmpty() && $reviewerId) {
                $recipients = User::query()->where('role', 'agent')->where('is_active', true)->get();
            }

            // المدير النشط يتلقى الإشعار أيضًا ليتابع نفس ما يتابعه الأعوان
            $recipients = $recipients
                ->merge(User::query()->where('role', 'admin')->where('is_active', true)->get())
                ->unique('id');

            foreach ($recipients as $agent) {
                $agent->notify(new DossierCorrected($dossier, $labels));
            }
        }

        return DossierResource::make($dossier);
    }
}

