<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Arr;

class NotificationController extends Controller
{
    /** إشعاراتي (الأحدث أولًا) مع عدد غير المقروء */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = $user->notifications()->paginate(20);

        return response()->json([
            'unread_count' => $user->unreadNotifications()->count(),
            'data'         => $page->getCollection()->map(fn ($n) => $this->format($n))->values(),
            'meta'         => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
            ],
        ]);
    }

    /** تعليم إشعار واحد كمقروء (يخص صاحبه فقط) */
    public function read(Request $request, string $id): JsonResponse
    {
        $notification = $request->user()->notifications()->where('id', $id)->firstOrFail();
        $notification->markAsRead();

        return response()->json(['data' => $this->format($notification)]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['message' => 'تم تعليم كل الإشعارات كمقروءة.']);
    }

    /** حذف إشعار واحد (يخص صاحبه فقط) */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $request->user()->notifications()->where('id', $id)->firstOrFail()->delete();

        return response()->json(['message' => 'تم حذف الإشعار.']);
    }

    /** حذف كل الإشعارات المقروءة (غير المقروءة تبقى) */
    public function destroyRead(Request $request): JsonResponse
    {
        $count = $request->user()->readNotifications()->count();
        $request->user()->readNotifications()->delete();

        return response()->json(['message' => 'تم حذف الإشعارات المقروءة.', 'deleted' => $count]);
    }

    private function format(DatabaseNotification $n): array
    {
        return [
            'id'         => $n->id,
            'type'       => $n->data['type'] ?? null,
            'title'      => $n->data['title'] ?? '',
            'message'    => $n->data['message'] ?? '',
            'data'       => Arr::except($n->data, ['type', 'title', 'message']),
            'is_read'    => $n->read_at !== null,
            'created_at' => $n->created_at->toIso8601String(),
        ];
    }
}