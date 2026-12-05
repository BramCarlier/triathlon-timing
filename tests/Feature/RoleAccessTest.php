<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function testAthleteCannotOpenAdminUserManagement(): void
    {
        $athlete = User::factory()->create(['role' => UserRole::Athlete]);
        $this->actingAs($athlete)->get('/users')->assertForbidden();
    }

    public function testAdminCanOpenUserManagement(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)->get('/users')->assertOk();
    }
}
