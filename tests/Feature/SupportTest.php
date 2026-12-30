<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupportTest extends TestCase
{
    use RefreshDatabase;

    public function test_support_categories_are_validated_persisted_and_filterable(): void
    {
        $this->withConfirmedCognitoSetup();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $url = '/api/v1/support';
        $request = ['action' => 'create', 'subject' => 'Invoice', 'body' => 'Where is my invoice?'];
        $this->actingAsCognito(User::factory()->create());
        $this->postJson($url, $request + ['category' => 'invalid'])->assertJsonValidationErrors('category');
        $id = $this->postJson($url, $request + ['category' => 'billing'])->assertCreated()->json('id');
        $this->postJson($url, $request)->assertCreated();
        $subject = 'Please add a new option to Languages spoken';
        $option = $this->postJson($url, [
            'action' => 'create', 'category' => 'profile_option', 'subject' => $subject, 'body' => 'Please add Icelandic.',
        ])->assertCreated()->json('id');
        $this->getJson($url.'?ticket='.$option)->assertJsonPath('ticket.category', 'profile_option')
            ->assertJsonPath('ticket.subject', $subject);
        $this->getJson($url.'?ticket='.$id)->assertJsonPath('ticket.category', 'billing');
        $this->actingAsCognito($admin)->getJson($url.'/admin?category=billing&status=open')
            ->assertJsonCount(1, 'tickets')->assertJsonPath('tickets.0.id', $id);
        $this->getJson($url.'/admin?category=other')->assertJsonCount(1, 'tickets');
        $this->getJson($url.'/admin?category=profile_option&status=open')
            ->assertJsonCount(1, 'tickets')->assertJsonPath('tickets.0.id', $option);
        $this->getJson($url.'/admin?category=billing&status=resolved')->assertJsonCount(0, 'tickets');
    }

    public function test_private_ticket_conversation_and_admin_queue(): void
    {
        $this->withConfirmedCognitoSetup();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $url = '/api/v1/support';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAsCognito($owner)->postJson($url, ['action' => 'create', 'subject' => '  ', 'body' => '  '])->assertUnprocessable();
        $id = $this->postJson($url, [
            'action' => 'create', 'subject' => 'Course access', 'body' => 'Private question',
            'staff' => true, 'user_id' => $other->id,
        ])->assertCreated()->json('id');
        $thread = '?ticket='.$id;
        $reply = ['action' => 'reply', 'ticket' => $id, 'body' => 'Support response'];
        $resolve = ['action' => 'resolve', 'ticket' => $id];
        $this->actingAsCognito($other)->getJson($url)->assertJsonCount(0, 'tickets');
        $this->getJson($url.$thread)->assertNotFound();
        $this->postJson($url, $reply)->assertNotFound();
        $this->postJson($url, $resolve)->assertNotFound();
        $this->getJson($url.'/admin')->assertForbidden();
        $this->postJson($url.'/admin', $reply)->assertForbidden();
        $this->actingAsCognito($admin)->getJson($url.'/admin?status=open')->assertJsonPath('tickets.0.email', $owner->email);
        $this->getJson($url.'/admin'.$thread)->assertJsonPath('messages.0.body', 'Private question');
        $this->postJson($url.'/admin', $reply)->assertOk();
        $this->getJson($url.'/admin?status=open')->assertJsonCount(0, 'tickets');
        $this->actingAsCognito($owner)->getJson($url.$thread)->assertJsonPath('ticket.status', 'answered')
            ->assertJsonMissingPath('ticket.email')->assertJsonPath('messages.0.staff', 0)
            ->assertJsonPath('messages.1.staff', 1)->assertJsonPath('messages.1.body', 'Support response');
        $this->travel(30)->minutes();
        $this->postJson($url, $resolve)->assertOk();
        $this->getJson($url)->assertJsonPath('tickets.0.status', 'resolved');
        $this->postJson($url, array_replace($reply, ['body' => 'A follow-up']))->assertOk();
        $this->getJson($url.$thread)->assertJsonPath('ticket.status', 'open')->assertJsonCount(3, 'messages');
        $this->travel(10)->minutes();
        $this->actingAsCognito($admin)->postJson($url.'/admin', $resolve)->assertOk();
        $this->getJson('/api/v1/insights/forum?period=7')->assertJsonPath('turnaround.support.count', 1)
            ->assertJsonPath('turnaround.support.average', 1800);
        $this->travel(8)->days();
        $this->getJson('/api/v1/insights/forum?period=7')->assertJsonMissingPath('turnaround.support');
    }
}
