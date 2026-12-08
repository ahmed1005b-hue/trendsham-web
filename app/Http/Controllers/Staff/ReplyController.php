<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\ChatConversation;
use App\Models\StaffConversation;
use App\Models\StaffReply;
use App\Services\StaffReplyBook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * الردود الجاهزة: يضيفها أي موظف ويستعملها الكل.
 * مع ?chat= أو ?support= تعود الردود والاسم موضوع مكان {الاسم}.
 */
class ReplyController extends Controller
{
    public function __construct(private StaffReplyBook $book) {}

    public function index(Request $request): View|JsonResponse
    {
        $staff = $request->user();
        $name = null;
        if ($request->filled('chat')) {
            abort_unless($staff->canWorkOn('chats'), 403);
            $name = $this->book->nameForChat(ChatConversation::with('user')->findOrFail((int) $request->query('chat')));
        } elseif ($request->filled('support')) {
            abort_unless($staff->canWorkOn('support'), 403);
            $name = $this->book->nameForSupport(StaffConversation::with('vendor.user')->findOrFail((int) $request->query('support')));
        }
        $replies = $this->book->list($staff, $name);

        if ($request->is('api/*')) {
            return response()->json(['data' => $replies]);
        }

        return view('staff.replies', [
            'replies' => $replies,
            'area' => $staff->isAdmin() ? 'admin' : 'employee',
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate(StaffReplyBook::rules());
        $reply = $this->book->add($request->user(), $data['title'], $data['body']);
        $message = __('انحفظ الرد الجاهز.');

        return $request->is('api/*')
            ? response()->json(['message' => $message, 'id' => $reply->id], 201)
            : back()->with('success', $message);
    }

    public function destroy(Request $request, StaffReply $reply): RedirectResponse|JsonResponse
    {
        abort_unless($this->book->canDelete($request->user(), $reply), 403);
        $reply->delete();
        $message = __('انحذف الرد.');

        return $request->is('api/*')
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }
}
