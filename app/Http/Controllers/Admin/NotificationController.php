<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The topbar bell: the signed-in user's own in-app alerts (App\Notifications\LeadAlert).
 */
class NotificationController extends Controller
{
    /** Unread count + the latest alerts, polled by the bell every few seconds. */
    public function feed(Request $request): JsonResponse
    {
        $user = $request->user();
        $items = $user->notifications()->latest()->limit(15)->get();

        return response()->json([
            'count' => $user->unreadNotifications()->count(),
            'latest' => $items->first()?->created_at?->getTimestampMs() ?? 0,
            'items' => $items->map(fn (DatabaseNotification $n) => [
                'id' => $n->id,
                'kind' => $n->data['kind'] ?? null,
                'title' => $n->data['title'] ?? '',
                'message' => $n->data['message'] ?? '',
                'unread' => $n->read_at === null,
                'time' => $n->created_at?->diffForHumans(),
                'ts' => $n->created_at?->getTimestampMs() ?? 0,
                'open' => route('admin.notifications.open', $n->id),
            ])->values(),
        ]);
    }

    /** Mark one alert read and go where it points. */
    public function open(Request $request, string $id): RedirectResponse
    {
        $notification = $request->user()->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();

        $url = $notification->data['url'] ?? null;

        // Only ever follow a link back into this app.
        return $url && str_starts_with($url, url('/'))
            ? redirect()->to($url)
            : redirect()->route('admin.leads.index');
    }

    public function readAll(Request $request): JsonResponse|RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return $request->expectsJson() ? response()->json(['count' => 0]) : back();
    }
}
