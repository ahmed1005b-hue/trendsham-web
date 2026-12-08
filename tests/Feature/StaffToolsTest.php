<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\ShiftNote;
use App\Models\StaffClaim;
use App\Models\StaffGuide;
use App\Models\StaffMessage;
use App\Models\StaffReply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * أدوات الفريق (الموقع والتطبيق): شغلي اليوم مع الاستلام، تسليم الوردية، البحث السريع،
 * الردود الجاهزة، ودليل الموظف.
 */
class StaffToolsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private function employee(?array $sections = null, string $name = 'سامر'): User
    {
        return User::factory()->create([
            'role' => 'employee', 'employee_status' => 'approved', 'status' => 'active',
            'employee_permissions' => $sections, 'first_name' => $name,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'first_name' => 'مدير']);
    }

    public function test_work_list_puts_the_most_urgent_first_and_shows_only_my_sections(): void
    {
        $a = $this->tenant('a');
        $chat = ChatConversation::create(['user_id' => $a['customer']->id, 'status' => 'escalated', 'escalated_at' => now()]);
        StaffMessage::create(['conversation_id' => $a['supportConversation']->id, 'sender_id' => $a['seller']->id, 'body' => 'مرحبا']);

        $items = $this->actingAs($this->employee(), 'sanctum')->getJson('/api/v1/staff/work')->assertOk()->json('items');
        $this->assertSame(['type' => 'chat', 'id' => $chat->id], ['type' => $items[0]['type'], 'id' => $items[0]['id']]);
        $this->assertContains('support', array_column($items, 'type'));

        $onlySupport = $this->actingAs($this->employee(['support'], 'رنا'), 'sanctum')->getJson('/api/v1/staff/work')->json('items');
        $this->assertSame(['support'], array_values(array_unique(array_column($onlySupport, 'type'))));

        $this->actingAs($this->employee())->get(route('staff.work'))->assertOk()
            ->assertSee('data-work-item="chat-'.$chat->id.'"', false)
            ->assertSee(route('employee.assistant-chats.show', $chat), false);
    }

    public function test_two_people_cannot_take_the_same_task(): void
    {
        $a = $this->tenant('a');
        $chat = ChatConversation::create(['user_id' => $a['customer']->id, 'status' => 'escalated', 'escalated_at' => now()]);
        $samer = $this->employee(null, 'سامر');
        $rana = $this->employee(null, 'رنا');
        $task = ['type' => 'chat', 'id' => $chat->id];

        $this->actingAs($samer, 'sanctum')->postJson('/api/v1/staff/work/claim', $task)->assertOk();
        $this->actingAs($rana, 'sanctum')->postJson('/api/v1/staff/work/claim', $task)
            ->assertUnprocessable()->assertJsonPath('message', 'استلمها سامر قبلك.');

        $item = collect($this->actingAs($rana, 'sanctum')->getJson('/api/v1/staff/work')->json('items'))->firstWhere('id', $chat->id);
        $this->assertSame(['mine' => false, 'name' => 'سامر'], $item['claim']);

        // رنا ما بتقدر تتركها عنه، هو بيقدر
        $this->actingAs($rana, 'sanctum')->postJson('/api/v1/staff/work/release', $task)->assertOk();
        $this->assertSame($samer->id, StaffClaim::sole()->user_id);
        $this->actingAs($samer)->post(route('staff.work.release'), $task)->assertSessionHas('success');
        $this->assertSame(0, StaffClaim::count());

        // استلام قديم انتهت مدته: غيره بيستلمها
        $this->actingAs($samer, 'sanctum')->postJson('/api/v1/staff/work/claim', $task)->assertOk();
        StaffClaim::query()->update(['updated_at' => now()->subHours(13)]);
        $this->actingAs($rana)->post(route('staff.work.claim'), $task)->assertSessionHas('success');
        $this->assertSame($rana->id, StaffClaim::sole()->user_id);
    }

    public function test_an_employee_cannot_take_a_task_outside_their_sections(): void
    {
        $a = $this->tenant('a');
        $chat = ChatConversation::create(['user_id' => $a['customer']->id, 'status' => 'escalated', 'escalated_at' => now()]);

        $this->actingAs($this->employee(['orders']), 'sanctum')
            ->postJson('/api/v1/staff/work/claim', ['type' => 'chat', 'id' => $chat->id])->assertForbidden();
        $this->assertSame(0, StaffClaim::count());
    }

    public function test_the_next_shift_sees_the_handover_note_first(): void
    {
        $samer = $this->employee(null, 'سامر');
        $this->actingAs($samer)->post(route('staff.shift-notes.store'), [])->assertSessionHasErrors('done');
        $this->actingAs($samer, 'sanctum')->postJson('/api/v1/staff/shift-notes', ['pending' => 'طلب 55 ناطر رد البائع'])->assertOk();

        $this->actingAs($this->employee(null, 'رنا'))->get(route('employee.dashboard'))->assertOk()
            ->assertSee('data-handover-alert', false)->assertSee('طلب 55 ناطر رد البائع');
        $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()->assertSee('طلب 55 ناطر رد البائع');

        $notes = $this->actingAs($samer, 'sanctum')->getJson('/api/v1/staff/work')->json('notes');
        $this->assertSame([true, 'طلب 55 ناطر رد البائع'], [$notes[0]['mine'], $notes[0]['pending']]);

        ShiftNote::query()->update(['created_at' => now()->subDays(2)]);
        $this->actingAs($this->employee(null, 'هادي'))->get(route('employee.dashboard'))->assertDontSee('data-handover-alert', false);
    }

    public function test_quick_search_finds_by_order_number_within_my_sections(): void
    {
        $a = $this->tenant('a');
        $order = $a['order'];

        $results = $this->actingAs($this->employee(['orders']), 'sanctum')
            ->getJson('/api/v1/staff/search?q='.urlencode($order->order_number))->assertOk()->json('data');
        $this->assertSame(['order', $order->id], [$results[0]['type'], $results[0]['id']]);

        $this->assertSame([], $this->actingAs($this->employee(['products']), 'sanctum')
            ->getJson('/api/v1/staff/search?q='.urlencode($order->order_number))->json('data'));

        $this->actingAs($this->employee(['orders']))->get(route('staff.search', ['q' => $order->order_number]))->assertOk()
            ->assertSee(route('employee.orders.show', $order), false);

        $stores = collect($this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/staff/search?q='.urlencode($a['store']->store_name))->json('data'))->where('type', 'store');
        $this->assertSame([$a['store']->id], $stores->pluck('id')->all());
    }

    public function test_canned_replies_fill_in_the_name_and_only_the_author_or_admin_deletes(): void
    {
        $a = $this->tenant('a');
        $a['customer']->update(['first_name' => 'ليلى']);
        $chat = ChatConversation::create(['user_id' => $a['customer']->id, 'status' => 'escalated', 'escalated_at' => now()]);
        $samer = $this->employee(null, 'سامر');

        $id = $this->actingAs($samer, 'sanctum')->postJson('/api/v1/staff/replies', [
            'title' => 'مدة التوصيل', 'body' => 'أهلاً {الاسم}، التوصيل بياخد يومين.',
        ])->assertCreated()->json('id');

        $this->actingAs($this->employee(null, 'رنا'), 'sanctum')->getJson('/api/v1/staff/replies?chat='.$chat->id)
            ->assertOk()->assertJsonPath('data.0.body', 'أهلاً ليلى، التوصيل بياخد يومين.')
            ->assertJsonPath('data.0.can_delete', false);
        $this->actingAs($this->employee(['orders']), 'sanctum')->getJson('/api/v1/staff/replies?chat='.$chat->id)->assertForbidden();

        $this->actingAs($samer)->get(route('employee.assistant-chats.show', $chat))->assertOk()
            ->assertSee('data-canned-reply="chat-reply"', false)->assertSee('أهلاً ليلى، التوصيل بياخد يومين.');

        $this->actingAs($this->employee(null, 'رنا'), 'sanctum')->deleteJson("/api/v1/staff/replies/{$id}")->assertForbidden();
        $this->actingAs($this->admin())->delete(route('staff.replies.destroy', $id))->assertSessionHas('success');
        $this->assertSame(0, StaffReply::count());
    }

    public function test_everyone_reads_the_guide_and_only_the_admin_edits_it(): void
    {
        $returnsOnly = $this->employee(['returns']);
        $guides = $this->actingAs($returnsOnly, 'sanctum')->getJson('/api/v1/staff/guide')->assertOk()->json('data');
        $this->assertSame(['returns'], array_values(array_unique(array_column($guides, 'section'))));
        $this->assertNotEmpty($guides[0]['steps']);

        $this->actingAs($returnsOnly, 'sanctum')->postJson('/api/v1/staff/guide', ['title' => 'x', 'steps' => 'y'])->assertForbidden();

        $admin = $this->admin();
        $id = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/staff/guide', [
            'title' => 'زبون نسي كلمة السر', 'section' => null, 'steps' => "خطوة 1\nخطوة 2",
        ])->assertCreated()->json('id');
        $this->actingAs($admin)->put(route('staff.guide.update', $id), ['title' => 'زبون نسي كلمة السر', 'section' => 'chats', 'steps' => "أ\n\nب"])
            ->assertSessionHas('success');
        $this->assertSame(['أ', 'ب'], StaffGuide::findOrFail($id)->stepList());

        $this->actingAs($returnsOnly)->get(route('staff.guide'))->assertOk()->assertDontSee('زبون نسي كلمة السر');
        $this->actingAs($admin)->get(route('staff.guide'))->assertOk()->assertSee('زبون نسي كلمة السر')->assertSee('data-guide-create', false);

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/staff/guide/{$id}")->assertOk();
        $this->assertNull(StaffGuide::find($id));
    }

    public function test_staff_pages_open_for_staff_and_not_for_customers_or_sellers(): void
    {
        $a = $this->tenant('a');
        foreach ([$this->admin(), $this->employee()] as $staff) {
            foreach (['staff.work', 'staff.search', 'staff.replies.index', 'staff.guide'] as $page) {
                $this->actingAs($staff)->get(route($page))->assertOk();
            }
        }
        foreach ([$a['customer'], $a['seller']] as $outsider) {
            $this->actingAs($outsider)->get(route('staff.work'))->assertForbidden();
            $this->actingAs($outsider, 'sanctum')->getJson('/api/v1/staff/search?q=ab')->assertForbidden();
        }
    }
}
