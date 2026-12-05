<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Athlete;
use App\Models\Race;
use App\Models\TimingRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class RaceManagementTest extends TestCase
{
    use RefreshDatabase;

    public function testAdminCanCreateEditDeleteAndRestoreARaceWithoutLosingEntries(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)->post('/races', ['name' => 'Club triathlon', 'event_date' => '2026-09-21', 'timezone' => 'Europe/Brussels'])->assertSessionHasNoErrors();
        $race = Race::sole();
        self::assertSame(6, $race->checkpoints()->count());
        $entry = $race->entries()->create(['type' => 'solo', 'bib_number' => null]);
        $this->put("/races/{$race->id}", ['name' => 'Updated triathlon', 'event_date' => '2026-09-22', 'timezone' => 'Europe/Brussels', 'status' => 'ready', 'organizer_ids' => [$admin->id]])->assertSessionHasNoErrors();
        self::assertSame('Updated triathlon', $race->fresh()->name);
        $this->delete("/races/{$race->id}")->assertRedirect('/races');
        $this->assertSoftDeleted($race);
        $this->get("/races/{$race->id}/station")->assertNotFound();
        $this->get('/races')->assertInertia(static fn (Assert $page) => $page->has('races', 0)->missing('deletedRaces'));
        $this->get('/admin/deleted-races')->assertOk()->assertInertia(static fn (Assert $page) => $page
            ->component('Admin/DeletedRaces')->has('deletedRaces.data', 1)->where('deletedRaces.data.0.id', $race->id));
        $this->post("/races/{$race->id}/restore")->assertRedirect("/races/{$race->id}");
        self::assertNotNull(Race::find($race->id));
        $this->assertDatabaseHas('entries', ['id' => $entry->id, 'race_id' => $race->id]);
        self::assertSame(6, $race->fresh()->checkpoints()->count());
        self::assertTrue($race->fresh()->organizers->contains($admin));
    }

    public function testOrganizersCannotDeleteOrRestoreRaces(): void
    {
        $organizer = User::factory()->create(['role' => UserRole::Official]);
        $race = Race::create(['name' => 'Test', 'slug' => 'test', 'event_date' => '2026-09-21', 'created_by' => $organizer->id]);
        $race->organizers()->attach($organizer);
        $this->actingAs($organizer)->delete("/races/{$race->id}")->assertForbidden();
        $race->delete();
        $this->post("/races/{$race->id}/restore")->assertForbidden();
    }

    public function testDeletedRacesAreVisibleOnlyOnTheAdminPage(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $official = User::factory()->create(['role' => UserRole::Official]);
        $athlete = User::factory()->create(['role' => UserRole::Athlete]);
        $active = Race::create(['name' => 'Active race', 'slug' => 'active-race', 'event_date' => '2026-09-27', 'created_by' => $admin->id]);
        $active->staff()->attach($official);
        for ($i = 1; $i <= 26; ++$i) {
            $race = Race::create(['name' => "Deleted {$i}", 'slug' => "deleted-{$i}", 'event_date' => '2026-09-27', 'created_by' => $admin->id]);
            $race->delete();
        }

        $this->get('/admin/deleted-races')->assertRedirect('/login');
        foreach ([$official, $athlete] as $user) {
            $this->actingAs($user)->get('/admin/deleted-races')->assertForbidden();
        }
        foreach ([$admin, $official] as $user) {
            $this->actingAs($user)->get('/races')->assertInertia(static fn (Assert $page) => $page
                ->has('races', 1)->where('races.0.id', $active->id)->missing('deletedRaces'));
        }
        $this->actingAs($admin)->get('/admin/deleted-races')->assertOk()->assertInertia(static fn (Assert $page) => $page
            ->component('Admin/DeletedRaces')->has('deletedRaces.data', 25)->where('deletedRaces.total', 26)
            ->where('deletedRaces.data.0.id', $race->id)->missing('deletedRaces.data.0.public_results_token'));
        $this->get('/admin/deleted-races?page=2')->assertOk()->assertInertia(static fn (Assert $page) => $page
            ->has('deletedRaces.data', 1)->where('deletedRaces.current_page', 2));
    }

    public function testDeletingFinishedTestRacesPreservesAllTimingsAndTheOtherRace(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $races = collect(['Koko Loco Challenge', 'test 1', 'test 2'])->map(static function ($name) use ($admin) {
            $race = Race::create([
                'name' => $name, 'slug' => Str::slug($name), 'event_date' => '2026-09-27',
                'created_by' => $admin->id, 'status' => 'finished', 'started_at' => now()->subHour(), 'finished_at' => now(),
                'public_results_token' => Str::uuid(), 'results_published_at' => now(),
            ]);
            $entry = $race->entries()->create(['type' => 'solo']);
            $checkpoint = $race->checkpoints()->create(['name' => 'Finish', 'code' => 'FINISH', 'sequence' => 50, 'kind' => 'finish']);
            $race->timings()->create([
                'client_uuid' => Str::uuid(), 'entry_id' => $entry->id, 'checkpoint_id' => $checkpoint->id,
                'elapsed_ms' => 3600000, 'recorded_at' => now(), 'status' => 'recorded', 'source' => 'online',
            ]);

            return $race;
        });
        $protected = $races->first();
        $original = $protected->fresh()->getAttributes();
        $timings = TimingRecord::orderBy('id')->get()->toArray();

        $this->actingAs($admin);
        foreach ($races->skip(1) as $race) {
            $this->delete("/races/{$race->id}")->assertRedirect('/races');
            $this->assertSoftDeleted($race);
            self::assertSame(1, $race->entries()->count());
            self::assertSame(1, $race->checkpoints()->count());
            $this->get("/race/{$race->public_timing_token}")->assertNotFound();
            $this->get("/live/{$race->public_results_token}")->assertNotFound();
        }
        self::assertSame($original, $protected->fresh()->getAttributes());
        self::assertSame($timings, TimingRecord::orderBy('id')->get()->toArray());
        $this->get('/races')->assertInertia(static fn (Assert $page) => $page
            ->has('races', 1)->where('races.0.id', $protected->id)->missing('deletedRaces'));
        $this->get('/admin/deleted-races')->assertInertia(static fn (Assert $page) => $page->has('deletedRaces.data', 2));
    }

    public function testOnlyOfficialAccountsCanBeAssignedToCheckpoints(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $athlete = User::factory()->create(['role' => UserRole::Athlete]);
        $official = User::factory()->create(['role' => UserRole::Official]);
        $race = Race::create(['name' => 'Test', 'slug' => 'test', 'event_date' => '2026-09-21', 'created_by' => $admin->id]);
        $race->organizers()->attach($admin);
        $checkpoint = $race->checkpoints()->create(['name' => 'Finish', 'code' => 'FINISH', 'sequence' => 50, 'kind' => 'finish', 'is_active' => true, 'is_required' => true]);

        $this->actingAs($admin)->post("/races/{$race->id}/official-assignments", [
            'checkpoint_id' => $checkpoint->id,
            'user_id' => $athlete->id,
        ])->assertSessionHasErrors('user_id');

        $this->post("/races/{$race->id}/official-assignments", [
            'checkpoint_id' => $checkpoint->id,
            'user_id' => $official->id,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('checkpoint_assignments', [
            'race_id' => $race->id,
            'checkpoint_id' => $checkpoint->id,
            'user_id' => $official->id,
        ]);
        self::assertTrue($official->fresh()->races->contains($race));

        $this->post("/races/{$race->id}/official-assignments", [
            'checkpoint_id' => $checkpoint->id,
            'user_id' => $admin->id,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('checkpoint_assignments', [
            'race_id' => $race->id,
            'checkpoint_id' => $checkpoint->id,
            'user_id' => $admin->id,
        ]);

        $this->post("/races/{$race->id}/official-assignments", [
            'checkpoint_id' => $checkpoint->id,
            'name' => 'Typed Existing Name',
            'email' => $official->email,
        ])->assertSessionHasNoErrors();

        self::assertSame(1, User::where('email', $official->email)->count());

        $this->post("/races/{$race->id}/official-assignments", [
            'checkpoint_id' => $checkpoint->id,
            'name' => 'Brand New Official',
            'email' => 'brand-new-official@example.test',
            'delivery' => 'manual',
            'password' => 'temporary-pass-123',
        ])->assertSessionHasNoErrors();

        $newOfficial = User::where('email', 'brand-new-official@example.test')->firstOrFail();
        self::assertSame(UserRole::Official, $newOfficial->role);
        $this->assertDatabaseHas('checkpoint_assignments', [
            'race_id' => $race->id,
            'checkpoint_id' => $checkpoint->id,
            'user_id' => $newOfficial->id,
        ]);
    }

    public function testExistingAthleteCanBeReusedInDifferentRacesButNotTwiceInOneRace(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $athlete = Athlete::create([
            'first_name' => 'Repeat',
            'last_name' => 'Racer',
            'email' => 'repeat@example.test',
            'club' => 'Tri Club',
        ]);
        $raceOne = Race::create(['name' => 'Race One', 'slug' => 'race-one', 'event_date' => '2026-09-20', 'created_by' => $admin->id]);
        $raceTwo = Race::create(['name' => 'Race Two', 'slug' => 'race-two', 'event_date' => '2026-09-27', 'created_by' => $admin->id]);
        $raceOne->organizers()->attach($admin);
        $raceTwo->organizers()->attach($admin);

        $payload = [
            'bib_number' => '101',
            'type' => 'solo',
            'team_name' => null,
            'category' => 'Open',
            'members' => [[
                'discipline' => 'swim',
                'athlete_id' => $athlete->id,
                'first_name' => $athlete->first_name,
                'last_name' => $athlete->last_name,
                'email' => $athlete->email,
                'club' => $athlete->club,
            ]],
        ];

        $this->actingAs($admin)->post("/races/{$raceOne->id}/participants", $payload)->assertSessionHasNoErrors();
        $payload['bib_number'] = '202';
        $this->post("/races/{$raceTwo->id}/participants", $payload)->assertSessionHasNoErrors();

        self::assertSame(2, $athlete->fresh()->memberships()->whereHas('entry', static fn ($query) => $query->whereIn('race_id', [$raceOne->id, $raceTwo->id]))->distinct('entry_id')->count('entry_id'));

        $duplicate = $payload;
        $duplicate['bib_number'] = '203';
        $this->post("/races/{$raceTwo->id}/participants", $duplicate)->assertSessionHasErrors('members');

        $this->getJson("/races/{$raceTwo->id}/athletes/search")
            ->assertOk()
            ->assertJsonPath('athletes.0.id', $athlete->id)
        ;

        $this->getJson("/races/{$raceTwo->id}/athletes/search?bib=101")
            ->assertOk()
            ->assertJsonPath('athletes.0.id', $athlete->id)
            ->assertJsonPath('athletes.0.already_in_race', true)
            ->assertJsonPath('athletes.0.race_count', 2)
        ;

        $this->getJson("/races/{$raceTwo->id}/athletes/search?q=Repeat")
            ->assertOk()
            ->assertJsonPath('athletes.0.id', $athlete->id)
            ->assertJsonPath('athletes.0.recent_bibs.0', '202')
        ;

        $athleteUser = User::factory()->create([
            'role' => UserRole::Athlete,
            'athlete_id' => $athlete->id,
        ]);

        $this->actingAs($athleteUser)->get('/athlete')
            ->assertOk()
            ->assertInertia(static fn (Assert $page) => $page->has('entries', 2))
        ;

        $this->get("/races/{$raceOne->id}/results")->assertOk();
        $this->get("/races/{$raceTwo->id}/results")->assertOk();
    }
}
