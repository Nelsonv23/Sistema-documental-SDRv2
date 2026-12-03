<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function __construct(
        private readonly NotificationService $notificationService,
    ) {}

    public function unreadCount(Request $request): JsonResponse
    {
        $user = $request->user();

        // Liberar bloqueo de sesión temprano en polling periódico.
        $request->session()->save();

        $unreadCount = $this->notificationService->unreadCountForUser($user);
        $recent = $this->notificationService->presentRecentForUser($user);

        return response()->json([
            'unread_count' => $unreadCount,
            'notifications' => $recent,
        ]);
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        $filter = $request->string('filter')->toString() === 'unread' ? 'unread' : 'all';

        $baseQuery = $this->notificationService->visibleQueryForUser($user);

        $unreadCount = $this->notificationService->unreadCountForUser($user);
        $totalCount = (clone $baseQuery)->count();

        $notifications = (clone $baseQuery)
            ->when($filter === 'unread', static fn ($query) => $query->whereNull('read_at'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $presentedNotifications = $this->notificationService->presentCollection(
            $user,
            $notifications->getCollection()
        );

        return view('notifications.index', [
            'notifications' => $notifications,
            'presentedNotifications' => $presentedNotifications,
            'filter' => $filter,
            'unreadCount' => $unreadCount,
            'totalCount' => $totalCount,
        ]);
    }

    public function open(Request $request, Notification $notification): RedirectResponse
    {
        if ((int) $notification->user_id !== (int) $request->user()->id) {
            abort(403);
        }

        if ($notification->read_at === null) {
            $notification->forceFill([
                'read_at' => now(),
            ])->save();
        }

        $resolved = $this->notificationService->resolveOpenTarget($request->user(), $notification);

        if (! $resolved['available']) {
            $flashKey = $resolved['reason'] === 'forbidden' ? 'error' : 'info';

            return redirect()
                ->to($resolved['target_url'])
                ->with($flashKey, $resolved['message']);
        }

        return redirect()->to($resolved['target_url']);
    }

    public function markRead(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'notification_id' => ['nullable', 'integer'],
        ]);

        $query = Notification::query()
            ->where('user_id', $request->user()->id)
            ->whereNull('read_at');

        if (! empty($validated['notification_id'])) {
            $query->where('id', (int) $validated['notification_id']);
        }

        $query->update(['read_at' => now()]);
        $this->notificationService->flushCache();

        if ($request->expectsJson()) {
            $remaining = $this->notificationService->unreadCountForUser($request->user());

            return response()->json(['unread_count' => $remaining]);
        }

        return back()->with('status', 'Notificaciones marcadas como leídas.');
    }

    public function destroy(Request $request, Notification $notification): RedirectResponse
    {
        if ((int) $notification->user_id !== (int) $request->user()->id) {
            abort(403);
        }

        $notification->delete();

        return back()->with('status', 'Notificación eliminada.');
    }
}
