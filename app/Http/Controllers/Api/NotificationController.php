<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LmsNotification;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        return LmsNotification::where('recipient_id', $request->user()->id)->where('organization_id', $request->attributes->get('organization')->id)->latest()->paginate(30);
    }

    public function markRead(Request $request, string $notificationId)
    {
        $notification = LmsNotification::where('organization_id', $request->attributes->get('organization')->id)->where('recipient_id', $request->user()->id)->whereKey($notificationId)->firstOrFail();
        if ($notification->read_at === null) {
            LmsNotification::where('organization_id', $request->attributes->get('organization')->id)
                ->where('recipient_id', $request->user()->id)
                ->whereKey($notification->id)
                ->whereNull('read_at')
                ->update(['read_at' => now(), 'updated_at' => now()]);
            $notification->refresh();
        }

        return response()->json(['status' => 'read', 'read_at' => $notification->read_at]);
    }
}
