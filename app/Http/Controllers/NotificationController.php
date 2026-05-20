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
}
