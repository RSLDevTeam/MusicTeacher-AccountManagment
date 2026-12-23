<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FeedbackTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/feedback';

    public function test_shared_board_votes_and_comments_are_bound_to_the_signed_in_member(): void
    {
        $this->withConfirmedCognitoSetup();
        $this->getJson(self::URL)->assertUnauthorized();
        $owner = User::factory()->create();
        $this->actingAsCognito($owner)->getJson(self::URL.'?status=accepted')->assertJsonCount(5, 'items')
            ->assertJsonPath('items.0.planned_year', 2027)->assertJsonPath('items.0.version', null);
        $this->postJson(self::URL, ['action' => 'create', 'title' => ' '])->assertUnprocessable();
        $id = $this->postJson(self::URL, [
            'action' => 'create', 'kind' => 'bug', 'title' => 'Clipped calendar', 'body' => 'On mobile',
            'staff' => true, 'status' => 'released',
        ])->assertCreated()->json('id');
        $this->getJson(self::URL.'?kind=bug&q=mobile')->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.status', 'open')->assertJsonPath('items.0.staff', 0);
        $vote = ['action' => 'vote', 'item' => $id, 'voted' => true];
        $this->postJson(self::URL, $vote)->assertOk();
        $this->postJson(self::URL, $vote)->assertOk();
        $this->actingAsCognito(User::factory()->create());
        $detail = self::URL.'?item='.$id;
        $this->getJson($detail)->assertJsonPath('item.voted', 0)->assertJsonPath('item.votes', 1);
        $this->postJson(self::URL, $vote)->assertOk();
        $this->postJson(self::URL, ['action' => 'comment', 'body' => 'Same here', 'item' => $id, 'staff' => true])->assertOk();
        $this->getJson($detail)->assertJsonPath('item.votes', 2)->assertJsonPath('comments.0.staff', 0)
            ->assertJsonMissingPath('comments.0.user_id')->assertJsonMissingPath('item.user_id');
        $this->postJson(self::URL, ['voted' => false] + $vote)->assertOk();
        $this->getJson($detail)->assertJsonPath('item.votes', 1)->assertJsonPath('item.voted', 0);
    }

    public function test_admin_can_record_a_release_and_reopen_with_history(): void
    {
        $this->withConfirmedCognitoSetup();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $url = self::URL.'/status';
        $release = ['item' => 1, 'status' => 'released'];
        $this->actingAsCognito(User::factory()->create())->postJson($url, $release)->assertForbidden();
        $this->actingAsCognito($admin)->postJson($url, $release)->assertJsonValidationErrors('version');
        $this->postJson($url, $release + ['version' => 'soon'])->assertUnprocessable();
        $this->postJson(self::URL, ['action' => 'comment', 'item' => 1, 'body' => 'Team reply'])->assertOk();
        $this->postJson($url, $release + ['version' => '2.1'])->assertOk();
        $this->getJson(self::URL.'?status=released')->assertJsonPath('items.0.version', '2.1');
        $this->postJson($url, ['item' => 1, 'status' => 'development'])->assertOk();
        $this->getJson(self::URL.'?item=1')->assertJsonPath('pinned.body', 'Team reply')->assertJsonCount(2, 'comments')->assertJsonPath('item.version', null)
            ->assertJsonPath('comments.1.body', 'Status changed to Released in version 2.1.')->assertJsonPath('comments.1.staff', 1);
    }
}
