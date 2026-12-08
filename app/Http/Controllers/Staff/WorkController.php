<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\ShiftNote;
use App\Models\User;
use App\Services\StaffLinks;
use App\Services\StaffWorkQueue;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** «شغلي اليوم» وتسليم الوردية للمدير والموظف (الموقع والتطبيق). */
class WorkController extends Controller
{
    public function __construct(private StaffWorkQueue $queue) {}

    public function index(Request $request): View|JsonResponse
    {
        $staff = $request->user();
        $items = $this->queue->itemsFor($staff);
        $notes = $this->notes($staff);

        if ($request->is('api/*')) {
            return response()->json(['items' => $items, 'notes' => $notes]);
        }

        foreach ($items as &$item) {
            $item['url'] = StaffLinks::web($staff, $item);
        }

        return view('staff.work', [
            'items' => $items,
            'notes' => $notes,
            'area' => $staff->isAdmin() ? 'admin' : 'employee',
        ]);
    }

    public function claim(Request $request): RedirectResponse|JsonResponse
    {
        [$type, $id] = $this->item($request);
        try {
            $this->queue->claim($request->user(), $type, $id);
        } catch (DomainException $e) {
            return $this->fail($request, $e->getMessage());
        }

        return $this->done($request, __('استلمتها. ما حدا غيرك رح يشتغل عليها.'));
    }

    public function release(Request $request): RedirectResponse|JsonResponse
    {
        [$type, $id] = $this->item($request);
        $this->queue->release($request->user(), $type, $id);

        return $this->done($request, __('تركتها لغيرك.'));
    }

    public function storeNote(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'done' => ['nullable', 'string', 'max:2000', 'required_without:pending'],
            'pending' => ['nullable', 'string', 'max:2000'],
        ], [
            'done.required_without' => __('اكتب شو خلّصت أو شو لسا معلّق.'),
        ]);

        ShiftNote::create([
            'user_id' => $request->user()->id,
            'done' => trim((string) ($data['done'] ?? '')) ?: null,
            'pending' => trim((string) ($data['pending'] ?? '')) ?: null,
        ]);

        return $this->done($request, __('انحفظت ملاحظة التسليم. اللي بعدك رح يشوفها.'));
    }

    /**
     * @return list<array{id: int, name: string, mine: bool, done: ?string, pending: ?string, at: ?string}>
     */
    private function notes(User $staff): array
    {
        return ShiftNote::query()->with('user:id,first_name,last_name')
            ->where('created_at', '>=', now()->subHours(ShiftNote::SHOW_HOURS))
            ->latest()->latest('id')->limit(10)->get()
            ->map(fn (ShiftNote $note) => [
                'id' => $note->id,
                'name' => (string) ($note->user?->first_name ?: $note->user?->name),
                'mine' => $note->user_id === $staff->id,
                'done' => $note->done,
                'pending' => $note->pending,
                'at' => $note->created_at?->toIso8601String(),
            ])->all();
    }

    /** @return array{0: string, 1: int} */
    private function item(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(array_keys(StaffWorkQueue::TYPES))],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        return [$data['type'], (int) $data['id']];
    }

    private function done(Request $request, string $message): RedirectResponse|JsonResponse
    {
        return $request->is('api/*')
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }

    private function fail(Request $request, string $message): RedirectResponse|JsonResponse
    {
        return $request->is('api/*')
            ? response()->json(['message' => $message], 422)
            : back()->with('error', $message);
    }
}
