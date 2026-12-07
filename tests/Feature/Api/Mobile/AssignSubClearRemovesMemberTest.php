<?php

namespace Tests\Feature\Api\Mobile;

use App\Models\BandOwners;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\EventMember;
use App\Models\Events;
use App\Models\Roster;
use App\Models\RosterMember;
use App\Models\RosterSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Clearing a roster slot from the mobile app (removing a member without
 * picking a sub) must remove the EventMember row, not blank it — a blanked
 * row showed up on the web app as an "Unknown" member on the performance.
 */
class AssignSubClearRemovesMemberTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerToken;
    private Bands $band;
    private Events $event;
    private RosterSlot $slot;
    private RosterMember $rosterMember;
    private EventMember $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('db:seed', ['--class' => 'SubRolesPermissionsSeeder']);
        \setPermissionsTeamId(0);

        $owner      = User::factory()->create();
        $this->band = Bands::factory()->create();
        BandOwners::create(['user_id' => $owner->id, 'band_id' => $this->band->id]);
        $this->ownerToken = $owner->createToken('test-device')->plainTextToken;

        $roster     = Roster::factory()->create(['band_id' => $this->band->id]);
        $this->slot = RosterSlot::create(['roster_id' => $roster->id, 'name' => 'Drums', 'quantity' => 1]);

        $player             = User::factory()->create();
        $this->rosterMember = RosterMember::factory()->user($player)->create([
            'roster_id' => $roster->id,
            'slot_id'   => $this->slot->id,
        ]);

        $booking     = Bookings::factory()->create(['band_id' => $this->band->id]);
        $this->event = Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'date'           => now()->addDays(7)->format('Y-m-d'),
            'roster_id'      => $roster->id,
        ]);

        // Creating an event with a roster seeds its members from the roster.
        $this->member = EventMember::where('event_id', $this->event->id)
            ->where('roster_member_id', $this->rosterMember->id)
            ->firstOrFail();
    }

    private function assignSub(int $memberId, array $body)
    {
        return $this->withToken($this->ownerToken)
            ->postJson("/api/mobile/events/{$this->event->key}/members/{$memberId}/sub", $body);
    }

    public function test_clear_removes_the_member_instead_of_blanking_it(): void
    {
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        $this->assertSoftDeleted('event_members', ['id' => $this->member->id]);
        $this->assertSame(0, EventMember::where('event_id', $this->event->id)->count());
    }

    public function test_cleared_slot_shows_as_unfilled_on_mobile(): void
    {
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        $members = $this->withToken($this->ownerToken)
            ->withHeaders(['X-Band-ID' => $this->band->id])
            ->getJson("/api/mobile/events/{$this->event->key}")
            ->assertOk()
            ->json('event.members');

        $this->assertCount(1, $members);
        $this->assertNull($members[0]['id']);
        $this->assertSame($this->slot->id, $members[0]['slot_id']);
        $this->assertFalse($members[0]['is_filled']);
    }

    public function test_reassigning_same_person_to_cleared_slot_restores_their_row(): void
    {
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        // Fresh client sees a synthetic slot (id null) and posts memberId 0.
        $this->assignSub(0, [
            'slot_id'          => $this->slot->id,
            'roster_member_id' => $this->rosterMember->id,
        ])->assertOk();

        $this->assertNotSoftDeleted('event_members', ['id' => $this->member->id]);
        $this->assertSame(1, EventMember::where('event_id', $this->event->id)->count());
    }

    public function test_stale_client_can_assign_into_cleared_member_id(): void
    {
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        $this->assignSub($this->member->id, ['name' => 'Fill In Drummer'])->assertOk();

        $fresh = $this->member->fresh();
        $this->assertFalse($fresh->trashed());
        $this->assertSame('Fill In Drummer', $fresh->name);
    }

    public function test_invalid_body_does_not_revive_a_cleared_member(): void
    {
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        $this->assignSub($this->member->id, [])->assertStatus(422);

        $this->assertSoftDeleted('event_members', ['id' => $this->member->id]);
    }

    private function showMembers(): array
    {
        return $this->withToken($this->ownerToken)
            ->withHeaders(['X-Band-ID' => $this->band->id])
            ->getJson("/api/mobile/events/{$this->event->key}")
            ->assertOk()
            ->json('event.members');
    }

    private function listRosterStatus(): string
    {
        $events = $this->withToken($this->ownerToken)
            ->withHeaders(['X-Band-ID' => $this->band->id])
            ->getJson("/api/mobile/bands/{$this->band->id}/events")
            ->assertOk()
            ->json('events');

        return collect($events)->firstWhere('key', $this->event->key)['roster_status'];
    }

    public function test_clearing_one_of_a_multi_person_slot_leaves_a_vacancy(): void
    {
        $this->slot->update(['quantity' => 2]);
        $this->assignSub(0, ['slot_id' => $this->slot->id, 'name' => 'Second Drummer'])->assertOk();
        $this->assertCount(2, array_filter($this->showMembers(), fn ($m) => $m['is_filled']));

        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        $members = $this->showMembers();
        $this->assertCount(2, $members);
        $vacant = array_values(array_filter($members, fn ($m) => !$m['is_filled']));
        $this->assertCount(1, $vacant);
        $this->assertNull($vacant[0]['id']);
        $this->assertSame($this->slot->id, $vacant[0]['slot_id']);
    }

    public function test_list_roster_status_counts_a_cleared_slot_as_unfilled(): void
    {
        $this->assertSame('green', $this->listRosterStatus());

        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        $this->assertSame('red', $this->listRosterStatus());
    }

    public function test_re_adding_a_cleared_registered_custom_sub_relinks_their_account(): void
    {
        $subUser = User::factory()->create(['email' => 'custom.sub@example.com']);
        $this->assignSub($this->member->id, ['name' => 'Custom Sub', 'email' => 'custom.sub@example.com'])->assertOk();
        $this->assertEquals($subUser->id, $this->member->fresh()->user_id);

        $this->assignSub($this->member->id, ['clear' => true])->assertOk();
        $this->assignSub(0, [
            'slot_id' => $this->slot->id,
            'name'    => 'Custom Sub',
            'email'   => 'custom.sub@example.com',
        ])->assertOk();

        $this->assertNotSoftDeleted('event_members', ['id' => $this->member->id]);
        $this->assertEquals($subUser->id, $this->member->fresh()->user_id);
    }

    public function test_assigning_a_cleared_player_into_another_row_releases_their_old_row(): void
    {
        $player = $this->member->user_id;
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        // Someone else fills the vacancy, then the original player is put back
        // into that new row.
        $memberId = $this->assignSub(0, ['slot_id' => $this->slot->id, 'name' => 'Fill In'])
            ->assertOk()->json('member_id');
        $this->assignSub($memberId, ['roster_member_id' => $this->rosterMember->id])->assertOk();

        $this->assertEquals($player, EventMember::find($memberId)->user_id);
        $this->assertSoftDeleted('event_members', ['id' => $this->member->id]);
        $this->assertSame(1, EventMember::where('event_id', $this->event->id)->count());
    }

    public function test_failed_reassignment_does_not_revive_the_cleared_row(): void
    {
        // Another player already holds a live row on this event, so assigning
        // them into the cleared row hits the (event_id, user_id) unique index.
        $other       = User::factory()->create();
        $otherRoster = RosterMember::factory()->user($other)->create(['roster_id' => $this->rosterMember->roster_id]);
        EventMember::create([
            'event_id' => $this->event->id,
            'band_id'  => $this->band->id,
            'user_id'  => $other->id,
            'name'     => $other->name,
        ]);

        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        $this->assignSub($this->member->id, ['roster_member_id' => $otherRoster->id])->assertServerError();

        $this->assertSoftDeleted('event_members', ['id' => $this->member->id]);
    }

    public function test_cleared_roster_member_re_added_as_custom_sub_is_a_sub(): void
    {
        $player = User::find($this->member->user_id);
        $this->member->update(['payout_amount' => 25000, 'notes' => 'Bring the snare']);
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        // The same person comes back as a custom sub (name/email), not via
        // the roster member: the revived row must not keep the roster link.
        $this->assignSub(0, [
            'slot_id' => $this->slot->id,
            'name'    => 'Typed Name',
            'email'   => $player->email,
        ])->assertOk();

        $fresh = $this->member->fresh();
        $this->assertFalse($fresh->trashed());
        $this->assertEquals($player->id, $fresh->user_id);
        $this->assertNull($fresh->roster_member_id);
        $this->assertNull($fresh->payout_amount);
        $this->assertNull($fresh->notes);
        $this->assertSame('Typed Name', $fresh->name);

        // A linked custom sub displays under their account name, as any
        // linked sub does (EventMember::displayName).
        $row = collect($this->showMembers())->firstWhere('id', $this->member->id);
        $this->assertTrue($row['is_sub']);
        $this->assertSame($player->name, $row['name']);
    }
}

