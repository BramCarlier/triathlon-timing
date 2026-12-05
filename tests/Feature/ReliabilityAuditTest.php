<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Race;
use App\Models\User;
use App\Services\ParticipantImportService;
use App\Services\RaceClockService;
use App\Support\SpreadsheetText;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class ReliabilityAuditTest extends TestCase
{
    use RefreshDatabase;

    public function testBroadcastOutageDoesNotTurnASavedRaceStartIntoAnError(): void
    {
        $user = User::factory()->create(['role' => UserRole::Admin]);
        $race = Race::create(['name' => 'Outage', 'slug' => 'outage', 'event_date' => '2026-09-22', 'created_by' => $user->id]);
        $race->entries()->create(['type' => 'solo']);
        $race->checkpoints()->create(['name' => 'Finish', 'code' => 'FINISH', 'sequence' => 50, 'kind' => 'finish', 'is_active' => true, 'is_required' => true]);
        Broadcast::shouldReceive('queue')->once()->andThrow(new BroadcastException('Simulated connection failure'));
        $started = app(RaceClockService::class)->start($race);
        self::assertNotNull($started->started_at);
        self::assertNotNull($race->fresh()->started_at);
    }

    public function testMalformedJsonRowsProduceValidationErrorsInsteadOfServerErrors(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'import-');
        try {
            file_put_contents($path, '["not a participant object"]');
            $this->expectException(ValidationException::class);
            app(ParticipantImportService::class)->parse($path, 'bad.json');
        } finally {
            unlink($path);
        }
    }

    public function testCsvTextCannotBeInterpretedAsASpreadsheetFormula(): void
    {
        foreach (['=1+1', '+cmd', '@SUM(A1)', '-1+2', '  =1+1', "\t=1+1"] as $text) {
            self::assertSame("'".$text, SpreadsheetText::csv($text));
        }
        self::assertSame('001', SpreadsheetText::csv('001'));
        self::assertSame(123, SpreadsheetText::csv(123));
    }

    public function testEditingAnAdministratorPreservesRaceAssignments(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $race = Race::create(['name' => 'Race', 'slug' => 'race', 'event_date' => '2026-09-22', 'created_by' => $admin->id]);
        $admin->races()->attach($race);
        $this->actingAs($admin)->put('/users/'.$admin->id, ['name' => 'Updated Admin', 'email' => $admin->email, 'role' => 'admin', 'is_active' => true])->assertSessionHasNoErrors();
        self::assertTrue($admin->races()->whereKey($race->id)->exists());
    }
}
