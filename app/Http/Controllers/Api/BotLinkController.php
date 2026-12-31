<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BotLinkToken;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class BotLinkController extends Controller
{
    public function create(Request $request, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $data = $request->validate(['platform' => 'required|in:telegram,bale,eitaa,rubika']);
        $plain = Str::random(48);
        $link = BotLinkToken::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $request->user()->id, 'platform' => $data['platform'], 'token_hash' => hash_hmac('sha256', $plain, (string) config('app.key')), 'expires_at' => now()->addMinutes(10)]);
        $audit->record('bot.link_requested', $org->id, $request->user(), ['platform' => $data['platform']]);

        return response()->json(['platform' => $data['platform'], 'link_code' => $plain, 'expires_at' => $link->expires_at, 'instructions' => 'در ربات مدرسه دستور /start را همراه با کد یک‌بارمصرف ارسال کنید. کد فقط ۱۰ دقیقه معتبر است.']);
    }
}
