<?php

namespace Modules\Foundation\Notification\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Foundation\Notification\Models\AppNotification;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Shared\Services\CurrentPropertyService;

class NotificationController extends Controller
{
    /**
     * Render the Notification Center page.
     */
    public function index(Request $request): Response
    {
        return Inertia::render('Notifications/Index');
    }

    /** Scope to the Property established by existing authenticated security middleware, never a client selector. */
    private function scoped(Request $request): Builder
    {
        $propertyId = app(CurrentPropertyService::class)->getExplicitPropertyId();
        abort_unless(is_string($propertyId) && $propertyId !== '' && $request->user(), 403);
        $requested = $request->header('X-Property-ID');
        abort_if($requested !== null && $requested !== $propertyId, 403);

        return AppNotification::query()->where('property_id', $propertyId)
            ->where('user_id', $request->user()->id);
    }

    public function getNotifications(Request $request): JsonResponse
    {
        $notifications = $this->scoped($request)->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(max(1, min(100, $request->integer('per_page', 15))));

        return response()->json($notifications);
    }

    public function getUnreadCount(Request $request): JsonResponse
    {
        $count = $this->scoped($request)->where('is_read', false)->count();

        return response()->json(['count' => $count]);
    }

    public function markAsRead(Request $request, string $id): JsonResponse
    {
        $notification = $this->scoped($request)->findOrFail($id);
        $notification->markAsRead();

        return response()->json(['success' => true]);
    }

    public function markAllAsRead(Request $request): JsonResponse
    {
        $this->scoped($request)->where('is_read', false)->update([
            'is_read' => true,
            'read_at' => now(),
        ]);

        return response()->json(['success' => true]);
    }
}
