<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;
    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        // Plain employees with no permissions at all — chat must still work.
        $this->alice = User::factory()->create(['name' => 'Alice', 'status' => 'active']);
        $this->bob = User::factory()->create(['name' => 'Bob', 'status' => 'active']);
    }

    public function test_any_employee_can_open_the_chat_page_and_sees_the_nav_badge(): void
    {
        $this->actingAs($this->alice)->get(route('admin.chat.index'))
            ->assertOk()
            ->assertSee('chatApp', false)
            ->assertSee('data-chat-badge', false);
    }

    public function test_guests_are_redirected(): void
    {
        $this->get(route('admin.chat.index'))->assertRedirect(route('login'));
        $this->getJson(route('admin.chat.unread'))->assertUnauthorized();
    }

    public function test_employee_can_send_and_the_other_receives_with_unread_count(): void
    {
        $this->actingAs($this->alice)
            ->postJson(route('admin.chat.send', $this->bob), ['body' => "  Hello Bob\nhow are you?  "])
            ->assertCreated()
            ->assertJsonPath('message.body', "Hello Bob\nhow are you?")
            ->assertJsonPath('message.mine', true);

        $this->actingAs($this->bob)->getJson(route('admin.chat.unread', ['after' => 0]))
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('new.0.sender_name', 'Alice');

        $contacts = $this->actingAs($this->bob)->getJson(route('admin.chat.contacts'))->assertOk()->json('contacts');
        $this->assertSame('Alice', $contacts[0]['name']);
        $this->assertSame(1, $contacts[0]['unread']);
        $this->assertNotContains($this->bob->id, array_column($contacts, 'id'), 'You never chat with yourself.');
    }

    public function test_opening_the_thread_marks_messages_read_and_reports_seen(): void
    {
        $msg = ChatMessage::create(['sender_id' => $this->alice->id, 'receiver_id' => $this->bob->id, 'body' => 'Hi']);

        $this->actingAs($this->bob)->getJson(route('admin.chat.messages', $this->alice))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.mine', false);

        $this->assertNotNull($msg->fresh()->read_at);
        $this->actingAs($this->bob)->getJson(route('admin.chat.unread'))->assertJsonPath('count', 0);

        $this->actingAs($this->alice)->getJson(route('admin.chat.messages', $this->bob))
            ->assertJsonPath('seen_up_to', $msg->id);
    }

    public function test_polling_after_an_id_returns_only_newer_messages(): void
    {
        $first = ChatMessage::create(['sender_id' => $this->alice->id, 'receiver_id' => $this->bob->id, 'body' => 'one']);
        ChatMessage::create(['sender_id' => $this->bob->id, 'receiver_id' => $this->alice->id, 'body' => 'two']);

        $this->actingAs($this->alice)->getJson(route('admin.chat.messages', ['user' => $this->bob, 'after' => $first->id]))
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.body', 'two');
    }

    public function test_threads_are_private_to_the_two_participants(): void
    {
        $carol = User::factory()->create(['status' => 'active']);
        ChatMessage::create(['sender_id' => $this->alice->id, 'receiver_id' => $this->bob->id, 'body' => 'secret']);

        $this->actingAs($carol)->getJson(route('admin.chat.messages', $this->alice))
            ->assertOk()
            ->assertJsonCount(0, 'messages');
    }

    public function test_cannot_message_yourself_an_inactive_employee_or_send_blank(): void
    {
        $inactive = User::factory()->create(['status' => 'inactive']);

        $this->actingAs($this->alice)->postJson(route('admin.chat.send', $this->alice), ['body' => 'hi'])->assertNotFound();
        $this->actingAs($this->alice)->postJson(route('admin.chat.send', $inactive), ['body' => 'hi'])->assertStatus(422);
        $this->actingAs($this->alice)->postJson(route('admin.chat.send', $this->bob), ['body' => '   '])->assertStatus(422);
        $this->actingAs($this->alice)->postJson(route('admin.chat.send', $this->bob), ['body' => str_repeat('a', 2001)])->assertStatus(422);

        $this->assertSame(0, ChatMessage::count());
    }

    public function test_message_body_is_not_rendered_as_html(): void
    {
        $this->actingAs($this->alice)
            ->postJson(route('admin.chat.send', $this->bob), ['body' => '<script>alert(1)</script>'])
            ->assertCreated()
            ->assertJsonPath('message.body', '<script>alert(1)</script>');
    }
}
