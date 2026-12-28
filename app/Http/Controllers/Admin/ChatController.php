<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Employee-to-employee direct chat. Every signed-in (active) employee can
 * message every other active employee — no permission is required.
 *
 * The UI stays live by polling the JSON endpoints below (there is no
 * websocket server in this project): the open thread polls messages(),
 * and every admin page polls unread() for the badge and notifications.
 */
class ChatController extends Controller
{
    private const PAGE_SIZE = 50;

    public function index(Request $request): View
    {
        $selected = null;
        if ($request->filled('user')) {
            $selected = User::where('id', '!=', $request->user()->id)->find($request->integer('user'));
        }

        return view('admin.chat.index', ['selectedUserId' => $selected?->id]);
    }

    /** Every other active employee, with their last message and unread count. */
    public function contacts(Request $request): JsonResponse
    {
        $me = $request->user()->id;

        $unread = ChatMessage::unreadFor($me)
            ->select('sender_id', DB::raw('COUNT(*) as total'))
            ->groupBy('sender_id')
            ->pluck('total', 'sender_id');

        $lastIds = ChatMessage::query()
            ->where(fn ($q) => $q->where('sender_id', $me)->orWhere('receiver_id', $me))
            ->selectRaw('CASE WHEN sender_id = ? THEN receiver_id ELSE sender_id END as partner_id, MAX(id) as last_id', [$me])
            ->groupBy('partner_id')
            ->pluck('last_id', 'partner_id');

        $lastMessages = ChatMessage::whereIn('id', $lastIds->values())->get()->keyBy('id');

        $contacts = User::query()
            ->where('id', '!=', $me)
            ->where('status', 'active')
            ->with('roles:id,name')
            ->orderBy('name')
            ->get()
            ->map(function (User $user) use ($me, $unread, $lastIds, $lastMessages) {
                $last = isset($lastIds[$user->id]) ? $lastMessages->get($lastIds[$user->id]) : null;

                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'role' => $user->roles->first()->name ?? null,
                    'photo' => $user->profilePhotoUrl(),
                    'initial' => strtoupper(substr($user->name, 0, 1)),
                    'unread' => (int) ($unread[$user->id] ?? 0),
                    'last_id' => $last?->id ?? 0,
                    'last_message' => $last ? Str::limit($last->body, 60) : null,
                    'last_mine' => $last ? $last->sender_id === $me : false,
                    'last_time' => $last ? $this->shortTime($last) : null,
                ];
            })
            // Recent conversations first, then everyone else alphabetically.
            ->sortByDesc('last_id')
            ->values();

        return response()->json(['contacts' => $contacts]);
    }

    /**
     * Messages with one employee. ?after=<id> returns only newer ones (polling),
     * ?before=<id> returns an older page (scroll back); neither returns the latest page.
     * Fetching marks that employee's messages to me as read.
     */
    public function messages(Request $request, User $user): JsonResponse
    {
        $me = $request->user()->id;
        abort_if($user->id === $me, 404);

        $query = ChatMessage::between($me, $user->id);

        if ($request->filled('after')) {
            $messages = $query->where('id', '>', $request->integer('after'))->orderBy('id')->limit(200)->get();
        } else {
            if ($request->filled('before')) {
                $query->where('id', '<', $request->integer('before'));
            }
            $messages = $query->orderByDesc('id')->limit(self::PAGE_SIZE)->get()->reverse()->values();
        }

        ChatMessage::unreadFor($me)->where('sender_id', $user->id)->update(['read_at' => now()]);

        // Highest id of my messages the other person has read (for "Seen" ticks).
        $seenUpTo = (int) ChatMessage::where('sender_id', $me)->where('receiver_id', $user->id)
            ->whereNotNull('read_at')->max('id');

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->roles->first()->name ?? null,
                'photo' => $user->profilePhotoUrl(),
                'initial' => strtoupper(substr($user->name, 0, 1)),
                'active' => $user->isActive(),
            ],
            'messages' => $messages->map->toChatArray($me),
            'has_more' => ! $request->filled('after') && $messages->count() === self::PAGE_SIZE,
            'seen_up_to' => $seenUpTo,
        ]);
    }

    public function send(Request $request, User $user): JsonResponse
    {
        $me = $request->user()->id;
        abort_if($user->id === $me, 404);
        abort_unless($user->isActive(), 422, 'This employee is inactive and cannot receive messages.');

        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $body = trim($data['body']);
        abort_if($body === '', 422, 'Message cannot be empty.');

        $message = ChatMessage::create([
            'sender_id' => $me,
            'receiver_id' => $user->id,
            'body' => $body,
        ]);

        return response()->json(['message' => $message->toChatArray($me)], 201);
    }

    /**
     * Polled by every admin page: total unread count, plus messages newer than
     * ?after=<id> so the page can raise a toast / browser notification for them.
     */
    public function unread(Request $request): JsonResponse
    {
        $me = $request->user()->id;

        $total = ChatMessage::unreadFor($me)->count();
        $latestId = (int) ChatMessage::where('receiver_id', $me)->max('id');

        $new = collect();
        if ($request->filled('after')) {
            $new = ChatMessage::unreadFor($me)
                ->where('id', '>', $request->integer('after'))
                ->with('sender:id,name')
                ->orderByDesc('id')
                ->limit(5)
                ->get()
                ->map(fn (ChatMessage $m) => [
                    'id' => $m->id,
                    'sender_id' => $m->sender_id,
                    'sender_name' => $m->sender->name ?? 'Employee',
                    'body' => Str::limit($m->body, 100),
                ]);
        }

        return response()->json([
            'count' => $total,
            'latest_id' => $latestId,
            'new' => $new->values(),
        ]);
    }

    private function shortTime(ChatMessage $message): string
    {
        $at = $message->created_at;

        return $at->isToday() ? $at->format('h:i A') : ($at->isYesterday() ? 'Yesterday' : $at->format('d M'));
    }
}
