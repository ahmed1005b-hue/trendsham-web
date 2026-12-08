<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\StaffGuide;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** دليل الموظف: خطوات كل حالة. الكل يقرأ، والمدير يضيف ويعدّل ويحذف. */
class GuideController extends Controller
{
    public function index(Request $request): View|JsonResponse
    {
        $staff = $request->user();
        $guides = StaffGuide::query()
            ->when(! $staff->isAdmin(), fn ($q) => $q->where(fn ($visible) => $visible
                ->whereNull('section')->orWhereIn('section', $staff->employeeSections())))
            ->orderBy('position')->orderBy('id')->get();

        if ($request->is('api/*')) {
            return response()->json([
                'data' => $guides->map(fn (StaffGuide $guide) => [
                    'id' => $guide->id,
                    'title' => $guide->title,
                    'section' => $guide->section,
                    'steps' => $guide->stepList(),
                ])->all(),
                'sections' => User::EMPLOYEE_SECTIONS,
                'can_edit' => $staff->isAdmin(),
            ]);
        }

        return view('staff.guide', [
            'guides' => $guides,
            'sections' => User::EMPLOYEE_SECTIONS,
            'area' => $staff->isAdmin() ? 'admin' : 'employee',
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $guide = StaffGuide::create([
            ...$this->validated($request),
            'position' => (int) StaffGuide::max('position') + 1,
            'updated_by' => $request->user()->id,
        ]);

        return $this->done($request, __('انضافت الحالة للدليل.'), $guide, 201);
    }

    public function update(Request $request, StaffGuide $guide): RedirectResponse|JsonResponse
    {
        $guide->update([...$this->validated($request), 'updated_by' => $request->user()->id]);

        return $this->done($request, __('انحفظ التعديل.'), $guide);
    }

    public function destroy(Request $request, StaffGuide $guide): RedirectResponse|JsonResponse
    {
        $guide->delete();

        return $this->done($request, __('انحذفت الحالة من الدليل.'), $guide);
    }

    /** @return array{title: string, section: ?string, steps: string} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'section' => ['nullable', 'string', Rule::in(array_keys(User::EMPLOYEE_SECTIONS))],
            'steps' => ['required', 'string', 'max:5000'],
        ]);

        return [
            'title' => trim($data['title']),
            'section' => $data['section'] ?? null,
            'steps' => trim($data['steps']),
        ];
    }

    private function done(Request $request, string $message, StaffGuide $guide, int $status = 200): RedirectResponse|JsonResponse
    {
        return $request->is('api/*')
            ? response()->json(['message' => $message, 'id' => $guide->id], $status)
            : back()->with('success', $message);
    }
}
