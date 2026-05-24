<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class NotificationController extends Controller
{
    public function index(): JsonResponse
    {
        $user = Auth::user();
        $unread = $user->unreadNotifications()->latest()->limit(8)->get();
        $read   = $user->readNotifications()->latest()->limit(4)->get();

        return response()->json([
            'unread_count' => $user->unreadNotifications()->count(),
            'unread'       => $unread,
            'read'         => $read,
        ]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $n = Auth::user()->notifications()->where('id', $id)->firstOrFail();
        $n->markAsRead();
        return response()->json(['ok' => true]);
    }

    public function markAllRead(): JsonResponse
    {
        Auth::user()->unreadNotifications->markAsRead();
        return response()->json(['ok' => true]);
    }

    /**
     * Delete a single notification. Scoped to the current user's own
     * notifications via the relation — you can't reach into anyone else's
     * inbox even with their notification id.
     */
    public function destroy(string $id): JsonResponse
    {
        $n = Auth::user()->notifications()->where('id', $id)->firstOrFail();
        $n->delete();
        return response()->json(['ok' => true]);
    }

    /**
     * Wipe all notifications already marked read. Lets users keep their
     * inbox tidy without losing pending pings.
     */
    public function clearRead(): JsonResponse
    {
        Auth::user()->readNotifications()->delete();
        return response()->json(['ok' => true]);
    }

    /**
     * Nuclear option — drop everything in the inbox, read or not.
     * Frontend should confirm before calling this.
     */
    public function clearAll(): JsonResponse
    {
        Auth::user()->notifications()->delete();
        return response()->json(['ok' => true]);
    }
}
