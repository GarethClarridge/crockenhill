<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class AccountEmailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.default' => 'array']);
    }

    #[Test]
    public function the_confirmation_email_is_in_the_churchs_words_and_its_link_works(): void
    {
        $user = User::factory()->create(['name' => 'Win a prize', 'email_verified_at' => null]);
        $user->sendEmailVerificationNotification();
        $email = $this->sentEmail();

        $this->assertSame('Confirm your email address', $email->getSubject());
        $this->assertLooksLikeTheChurch($email);
        $this->assertStringNotContainsString('Win a prize', $email->getHtmlBody().$email->getTextBody());

        $this->actingAs($user)->get($this->buttonLink($email, 'Confirm my address'))->assertRedirect();
        $this->assertTrue($user->refresh()->hasVerifiedEmail());
    }

    #[Test]
    public function the_password_email_is_in_the_churchs_words_and_its_link_works(): void
    {
        $user = User::factory()->create();
        $token = app('auth.password.broker')->createToken($user);
        $user->sendPasswordResetNotification($token);
        $email = $this->sentEmail();

        $this->assertSame('Choose a new password', $email->getSubject());
        $this->assertLooksLikeTheChurch($email);
        $this->assertStringContainsString('The link works for 60 minutes', (string) $email->getTextBody());

        $link = $this->buttonLink($email, 'Choose a new password');
        $this->assertSame(route('password.reset', ['token' => $token, 'email' => $user->email]), $link);
        $this->get($link)->assertOk();
    }

    private function sentEmail(): Email
    {
        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $message);

        return $message;
    }

    private function assertLooksLikeTheChurch(Email $email): void
    {
        $html = (string) $email->getHtmlBody();
        $this->assertStringContainsString('Crockenhill Baptist Church', $html);
        $this->assertStringContainsString('Eynsford Road', $html);
        $this->assertStringNotContainsString('Hello!', $html);

        // Gmail's dark mode recolours a button's borders but not its middle, so the button has none.
        $this->assertSame(1, preg_match('/class="button[^"]*"[^>]*style="([^"]*)"/', $html, $button));
        $this->assertStringContainsString('#1d686a', $button[1]);
        $this->assertDoesNotMatchRegularExpression('/border-(top|right|bottom|left):/', $button[1]);

        $text = (string) $email->getTextBody();
        $this->assertStringContainsString('Crockenhill Baptist Church', $text);
        $this->assertDoesNotMatchRegularExpression('/<[a-z\/]|\]\(/i', $text);
    }

    private function buttonLink(Email $email, string $label): string
    {
        $found = preg_match('/href="([^"]+)"[^>]*>\s*'.preg_quote($label, '/').'\s*<\/a>/', (string) $email->getHtmlBody(), $match);
        $this->assertSame(1, $found);

        return html_entity_decode($match[1]);
    }
}
