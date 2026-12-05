<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Athlete;
use App\Models\Race;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private function data(User $user, array $overrides = []): array
    {
        return array_merge(['name' => $user->name, 'email' => $user->email, 'role' => $user->role->value, 'is_active' => true, 'athlete_id' => $user->athlete_id, 'race_ids' => []], $overrides);
    }

    public function testAdminCanEditUserAndChangeAssignedRacePermissions(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $operator = User::factory()->create(['role' => UserRole::Official]);
        $first = Race::create(['name' => 'First', 'slug' => 'first', 'event_date' => '2026-09-21', 'created_by' => $admin->id]);
        $second = Race::create(['name' => 'Second', 'slug' => 'second', 'event_date' => '2026-09-21', 'created_by' => $admin->id]);
        $operator->races()->attach($first);
        $this->actingAs($admin)->get("/users/{$operator->id}/edit")->assertOk();
        $this->put("/users/{$operator->id}", $this->data($operator, ['name' => 'Updated Organizer', 'email' => 'UPDATED@example.com', 'race_ids' => [$second->id]]))->assertSessionHasNoErrors()->assertRedirect('/users');
        self::assertSame('Updated Organizer', $operator->fresh()->name);
        self::assertSame('updated@example.com', $operator->fresh()->email);
        $this->actingAs($operator->fresh())->get("/races/{$first->id}")->assertForbidden();
        $this->get("/races/{$second->id}")->assertRedirect("/races/{$second->id}/station");
        $this->get("/users/{$admin->id}/edit")->assertForbidden();
    }

    public function testLastActiveAdminCannotBeDemotedOrDisabled(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        User::factory()->create(['role' => UserRole::Admin, 'is_active' => false]);
        $this->actingAs($admin)->put("/users/{$admin->id}", $this->data($admin, ['role' => 'official']))->assertSessionHasErrors('role');
        $this->put("/users/{$admin->id}", $this->data($admin, ['is_active' => false]))->assertSessionHasErrors('role');
        self::assertTrue($admin->fresh()->isAdmin());
        self::assertTrue($admin->fresh()->is_active);
    }

    public function testRoleChangesRequireAnAthleteLinkAndRemoveOldRaceAccess(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $operator = User::factory()->create(['role' => UserRole::Official]);
        $athlete = Athlete::create(['first_name' => 'Test', 'last_name' => 'Athlete']);
        $race = Race::create(['name' => 'Race', 'slug' => 'race', 'event_date' => '2026-09-21', 'created_by' => $admin->id]);
        $operator->races()->attach($race);
        $this->actingAs($admin)->put("/users/{$operator->id}", $this->data($operator, ['role' => 'athlete']))->assertSessionHasErrors('athlete_id');
        $this->put("/users/{$operator->id}", $this->data($operator, ['role' => 'athlete', 'athlete_id' => $athlete->id]))->assertSessionHasNoErrors();
        self::assertSame(UserRole::Athlete, $operator->fresh()->role);
        self::assertSame(0, $operator->races()->count());
        $this->put("/users/{$operator->id}", $this->data($operator->fresh(), ['role' => 'official']))->assertSessionHasNoErrors();
        self::assertNull($operator->fresh()->athlete_id);
    }

    public function testDisabledAccountsLoseAccessFromExistingSessions(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $operator = User::factory()->create(['role' => UserRole::Official]);
        $this->actingAs($admin)->put("/users/{$operator->id}", $this->data($operator, ['is_active' => false]))->assertSessionHasNoErrors();
        $this->actingAs($operator->fresh())->get('/races')->assertRedirect('/login');
        $this->assertGuest();
    }
}
