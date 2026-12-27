<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\WaitlistEntry;
use App\Services\Settings;
use Tests\TenantTestCase;

/** The waiting list at the door: guests put their name down, follow their place, and are called, seated or removed. */
class WaitlistTest extends TenantTestCase
{
    private function branchId(Tenant $t): int
    {
        return $this->as($t, fn () => Branch::query()->value('id'));
    }

    private function join(Tenant $t, string $name, string $phone, int $party = 2): WaitlistEntry
    {
        $this->post($this->pathUrl($t->getTenantKey(), 'wait'), ['branch_id' => $this->branchId($t), 'name' => $name, 'phone' => $phone, 'party_size' => $party])
            ->assertSessionHasNoErrors()->assertRedirect();

        return $this->as($t, fn () => WaitlistEntry::query()->where('phone', $phone)->latest('id')->firstOrFail());
    }

    public function test_guests_join_once_and_follow_their_place_in_line(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $this->get($this->pathUrl('cafe-a', 'wait'))->assertOk()->assertSee('data-wait-form', false);

        $mona = $this->join($a, 'Mona', '01000000001');
        $omar = $this->join($a, 'Omar', '01000000002', 4);
        // the same mobile again keeps its place
        $this->assertSame($mona->id, $this->join($a, 'Mona again', '01000000001')->id);
        $this->assertSame(2, $this->as($a, fn () => WaitlistEntry::query()->count()));

        $this->getJson($this->pathUrl('cafe-a', "wait/{$mona->token}/state"))->assertOk()->assertJson(['status' => 'waiting', 'ahead' => 0]);
        $this->getJson($this->pathUrl('cafe-a', "wait/{$omar->token}/state"))->assertOk()->assertJson(['status' => 'waiting', 'ahead' => 1]);
        $this->get($this->pathUrl('cafe-a', "wait/{$omar->token}"))->assertOk()->assertSee('Omar');

        // a bad mobile is refused; another restaurant never sees this party
        $this->post($this->pathUrl('cafe-a', 'wait'), ['branch_id' => $this->branchId($a), 'name' => 'X', 'phone' => '123', 'party_size' => 2])->assertSessionHasErrors('phone');
        $this->restaurant('cafe-b', 'business');
        $this->get($this->pathUrl('cafe-b', "wait/{$mona->token}"))->assertNotFound();

        // the guest leaves: the next one moves up
        $this->post($this->pathUrl('cafe-a', "wait/{$mona->token}/leave"))->assertRedirect();
        $this->getJson($this->pathUrl('cafe-a', "wait/{$mona->token}/state"))->assertJson(['status' => 'left']);
        $this->getJson($this->pathUrl('cafe-a', "wait/{$omar->token}/state"))->assertJson(['status' => 'waiting', 'ahead' => 0]);
    }

    public function test_the_host_calls_seats_and_removes_parties_and_a_seated_known_guest_counts_a_visit(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $owner = $this->owner($a);
        $guest = $this->as($a, fn () => Customer::query()->create(['phone' => '01000000001', 'name' => 'Mona']));
        $mona = $this->join($a, 'Mona', '01000000001');

        $this->actingAs($owner)->get($this->dashUrl('/waitlist'))->assertOk()->assertSee('Mona')->assertSee('wait', false);
        $this->actingAs($owner)->post($this->dashUrl("/waitlist/{$mona->id}/status"), ['status' => 'called'])->assertRedirect();
        $this->getJson($this->pathUrl('cafe-a', "wait/{$mona->token}/state"))->assertJson(['status' => 'called']);

        $this->actingAs($owner)->post($this->dashUrl("/waitlist/{$mona->id}/status"), ['status' => 'seated'])->assertRedirect();
        $this->getJson($this->pathUrl('cafe-a', "wait/{$mona->token}/state"))->assertJson(['status' => 'seated']);
        $this->assertSame(1, $this->as($a, fn () => $guest->fresh()->visits_count));

        // added by hand at the door, then removed
        $this->actingAs($owner)->post($this->dashUrl('/waitlist'), ['branch_id' => $this->branchId($a), 'name' => 'Walk in', 'phone' => '01000000009', 'party_size' => 3])
            ->assertSessionHasNoErrors()->assertRedirect();
        $walkIn = $this->as($a, fn () => WaitlistEntry::query()->where('phone', '01000000009')->sole());
        $this->assertSame($owner->id, $walkIn->created_by);
        $this->actingAs($owner)->post($this->dashUrl("/waitlist/{$walkIn->id}/status"), ['status' => 'left'])->assertRedirect();
        $this->assertSame('left', $walkIn->fresh()->status);

        // another restaurant's host cannot touch it
        $b = $this->restaurant('cafe-b', 'business');
        $this->actingAs($this->owner($b))->post($this->dashUrl("/waitlist/{$mona->id}/status"), ['status' => 'left'])->assertNotFound();
    }

    public function test_the_guest_page_closes_when_the_list_is_off_or_not_in_the_plan_and_old_parties_stop_counting(): void
    {
        $a = $this->restaurant('cafe-a', 'business');
        $old = $this->join($a, 'Old', '01000000001');
        $this->travel(7)->hours();
        $this->getJson($this->pathUrl('cafe-a', "wait/{$old->token}/state"))->assertJson(['status' => 'left']);
        $this->assertSame(0, $this->getJson($this->pathUrl('cafe-a', 'wait/'.$this->join($a, 'New', '01000000002')->token.'/state'))->json('ahead'));

        $this->as($a, fn () => Settings::put(['waitlist_enabled' => '0']));
        $this->get($this->pathUrl('cafe-a', 'wait'))->assertNotFound();

        $free = $this->restaurant('cafe-free', 'free');
        $this->get($this->pathUrl('cafe-free', 'wait'))->assertNotFound();
    }
}
