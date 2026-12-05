<?php

namespace Tests\Feature;

use App\Mail\GmailApiTransport;
use App\Models\User;
use App\Services\AccountInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class GmailApiMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mail.default' => 'gmail',
            'mail.from.address' => 'event@gmail.com',
            'services.gmail' => ['client_id' => 'test-client', 'client_secret' => 'test-secret', 'refresh_token' => 'test-refresh', 'sender' => 'event@gmail.com'],
        ]);
        Http::preventStrayRequests();
    }

    private function fakeDelivery(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'test-access', 'expires_in' => 3600]),
            'gmail.googleapis.com/*' => Http::response(['id' => 'message-123']),
        ]);
    }

    public function testMailTransportSendsMimeOverHttpsWithOauthAndBlindRecipients(): void
    {
        $this->fakeDelivery();
        Mail::html('<p>Hello race team</p>', static function ($mail) {
            $mail->to('recipient@example.test')->bcc('blind@example.test')->subject('Race invitation')->attachData('race data', 'race.txt');
        });
        Http::assertSent(static fn (Request $request) => 'https://oauth2.googleapis.com/token' === $request->url()
            && 'refresh_token' === $request['grant_type'] && 'test-refresh' === $request['refresh_token']);
        Http::assertSent(function (Request $request) {
            if (!str_contains($request->url(), '/messages/send')) {
                return false;
            }
            $this->assertSame('https://gmail.googleapis.com/gmail/v1/users/event%40gmail.com/messages/send', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-access'));
            $this->assertDoesNotMatchRegularExpression('/[+=\/]/', $request['raw']);
            $mime = base64_decode(strtr($request['raw'], '-_', '+/'), true);
            foreach (['recipient@example.test', 'Bcc: blind@example.test', 'Race invitation', 'Hello race team', 'race.txt'] as $text) {
                $this->assertStringContainsString($text, $mime);
            }

            return true;
        });
        Http::assertSentCount(2);
    }

    public function testActualInvitationAndForgotPasswordUseGmail(): void
    {
        $this->fakeDelivery();
        $user = User::factory()->create(['force_password_change' => true]);
        self::assertTrue(app(AccountInvitationService::class)->send($user));
        self::assertNotNull($user->fresh()->invitation_sent_at);
        // Use another user so the broker's reset throttle does not suppress delivery.
        $other = User::factory()->create();
        $this->post('/forgot-password', ['email' => $other->email])->assertSessionHas('success');
        Http::assertSentCount(4);
    }

    public function testMissingConfigurationAndSenderMismatchDisableInvites(): void
    {
        self::assertTrue(app(AccountInvitationService::class)->configured());
        config(['services.gmail.refresh_token' => '']);
        self::assertFalse(app(AccountInvitationService::class)->configured());
        config(['services.gmail.refresh_token' => 'test-refresh', 'mail.from.address' => 'other@gmail.com']);
        self::assertFalse(app(AccountInvitationService::class)->configured());
        $this->expectException(TransportException::class);
        Mail::raw('Test', static fn ($mail) => $mail->to('recipient@example.test')->subject('Test'));
    }

    public function testRevokedAuthorizationReportsSafeDiagnosticAndSendsNothing(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'SECRET MUST NOT APPEAR'], 400)]);
        $this->artisan('timing:check-mail')->expectsOutput('Google authorization expired or was revoked. Reconnect the sending account.')->assertFailed();
        Http::assertSentCount(1);
        $user = User::factory()->create(['force_password_change' => true]);
        self::assertFalse(app(AccountInvitationService::class)->send($user));
        self::assertNull($user->fresh()->invitation_sent_at);
    }

    public function testQuotaErrorIsSanitizedAndIsNotRetried(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'test-access']),
            'gmail.googleapis.com/*' => Http::response(['error' => ['message' => 'SECRET MUST NOT APPEAR']], 429),
        ]);
        try {
            Mail::raw('Test', static fn ($mail) => $mail->to('recipient@example.test')->subject('Test'));
            self::fail('Expected a transport error');
        } catch (TransportException $exception) {
            self::assertSame('Google sending quota was reached. Try again later.', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
        Http::assertSentCount(2);
    }

    public function testDiagnosticRefreshesTokenWithoutSendingEmail(): void
    {
        $this->fakeDelivery();
        $this->artisan('timing:check-mail')->expectsOutput('Google token refresh succeeded. No email was sent. Test an invitation to verify sender access and delivery.')->assertSuccessful();
        Http::assertSentCount(1);
        self::assertInstanceOf(GmailApiTransport::class, Mail::mailer()->getSymfonyTransport());
    }
}
