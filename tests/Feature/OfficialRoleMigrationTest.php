<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class OfficialRoleMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function testLegacyOrganizerValuesBecomeOfficial(): void
    {
        $official = User::factory()->create(['role' => UserRole::Official]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        DB::table('users')->where('id', $official->id)->update(['role' => 'organizer']);

        $migration = require database_path('migrations/2026_11_12_000100_rename_official_role_value.php');
        $migration->up();

        self::assertSame(UserRole::Official, $official->fresh()->role);
        self::assertSame(UserRole::Admin, $admin->fresh()->role);
    }
}
