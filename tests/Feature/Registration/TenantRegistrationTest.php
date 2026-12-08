<?php

namespace Tests\Feature\Registration;

use App\Enums\AuditEvent;
use App\Enums\InvitationStatus;
use App\Enums\Plan;
use App\Enums\Role;
use App\Enums\SubscriptionStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Business;
use App\Models\TenantInvitation;
use App\Models\User;
use App\Tenancy\TenantDatabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private TenantInvitation $invitation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->invitation = TenantInvitation::factory()->create(['token' => 'OCT_RH']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function details(array $overrides = []): array
    {
        return [
            'business_name' => 'Kopi Kita Bersama',
            'plan' => Plan::Growth->value,
            'name' => 'Aisyah Owner',
            'email' => 'Owner@Example.com',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
            ...$overrides,
        ];
    }

    /**
     * Step one: enter the token.
     */
    private function enterToken(string $token = 'OCT_RH')
    {
        return $this->post('/register', ['token' => $token]);
    }

    /**
     * Both steps: the token, then the details.
     */
    private function register(array $overrides = [])
    {
        $this->enterToken();

        return $this->submitDetails($overrides);
    }

    private function submitDetails(array $overrides = [])
    {
        return $this->post('/register/details', $this->details($overrides));
    }

    public function test_the_first_page_is_public_and_asks_only_for_the_token(): void
    {
        $this->get('/register')
            ->assertOk()
            ->assertSee('Invitation token')
            ->assertDontSee('Business name');
    }

    public function test_a_valid_token_leads_to_the_registration_form(): void
    {
        $this->enterToken()->assertRedirect('/register/details');

        $this->get('/register/details')
            ->assertOk()
            ->assertSee('OCT_RH')
            ->assertSee('Business name')
            ->assertDontSee('name="acronym"', escape: false)
            ->assertSee('Your email address')
            ->assertSeeInOrder(['Starter', 'Growth', 'Enterprise']);
    }

    public function test_an_invalid_token_goes_no_further(): void
    {
        $this->enterToken('')->assertSessionHasErrors('token');
        $this->enterToken('NOV_RH')->assertSessionHasErrors('token');

        // Without step one there is no form, and nothing can be submitted.
        $this->get('/register/details')->assertRedirect('/register');
        $this->submitDetails()->assertRedirect('/register');

        $this->assertSame(0, Business::count());
        $this->assertSame(InvitationStatus::Pending, $this->invitation->refresh()->status());
    }

    public function test_registering_creates_the_tenant_its_database_its_owner_and_a_pending_subscription(): void
    {
        $this->register()->assertRedirect('/register/received');

        $business = Business::sole();
        $owner = User::acrossBusinesses()->where('email', 'owner@example.com')->sole();

        $this->assertSame('Kopi Kita Bersama', $business->name);
        // The acronym is the initials of the name, and names the database.
        $this->assertSame('KKB', $business->acronym);
        $this->assertStringEndsWith('_kkb', app(TenantDatabase::class)->nameFor($business));
        $this->assertSame('kopi-kita-bersama', $business->slug);

        $this->assertTrue(app(TenantDatabase::class)->exists($business));
        $this->assertSame(0, $business->run(fn (): int => Branch::count()));

        // The plan is the one they chose; the dates are for the platform.
        $this->assertSame(Plan::Growth, $business->subscription->plan);
        $this->assertNull($business->subscription->starts_at);
        $this->assertNull($business->subscription->ends_at);
        $this->assertSame(SubscriptionStatus::Pending, $business->subscription->status());

        $this->assertSame($business->id, $owner->business_id);
        $this->assertSame('Aisyah Owner', $owner->name);
        $this->assertTrue($owner->hasRole(Role::Owner));

        $this->invitation->refresh();
        $this->assertSame(InvitationStatus::Accepted, $this->invitation->status());
        $this->assertSame($business->id, $this->invitation->business_id);

        $audit = AuditLog::where('event', AuditEvent::TenantRegistered)->sole();
        $this->assertSame($business->id, $audit->business_id);
        $this->assertSame($owner->id, $audit->user_id);
        $this->assertSame('growth', $audit->properties['plan']);

        $this->assertGuest();
        $this->get('/register/received')
            ->assertOk()
            ->assertSee('Kopi Kita Bersama is registered')
            ->assertSee('KKB')
            ->assertSee('owner@example.com');
    }

    public function test_the_received_page_is_only_for_someone_who_has_just_registered(): void
    {
        $this->get('/register/received')->assertRedirect('/register');
    }

    public function test_the_owner_cannot_sign_in_until_the_platform_activates_the_subscription(): void
    {
        $this->register();

        $owner = User::acrossBusinesses()->where('email', 'owner@example.com')->sole();

        $this->actingAs($owner)->get('/admin')->assertRedirect();
        $this->assertGuest();

        Business::sole()->subscription->activate(today(), today()->addMonth());

        $this->actingAs($owner->fresh())->get('/admin')->assertOk();
    }

    public function test_the_token_can_be_typed_in_any_case(): void
    {
        $this->enterToken('  oct_rh ')->assertRedirect('/register/details');
    }

    public function test_a_token_works_only_once(): void
    {
        $this->register()->assertRedirect('/register/received');

        $this->enterToken()->assertSessionHasErrors('token');
        $this->submitDetails(['business_name' => 'Second Go', 'email' => 'second@example.com'])
            ->assertRedirect('/register');

        $this->assertSame(1, Business::count());
    }

    public function test_an_expired_or_revoked_token_cannot_be_used(): void
    {
        $this->invitation->update(['expires_at' => now()->subMinute()]);
        $this->enterToken()->assertSessionHasErrors('token');

        $this->invitation->update(['expires_at' => now()->addDay(), 'revoked_at' => now()]);
        $this->enterToken()->assertSessionHasErrors('token');

        $this->assertSame(0, Business::count());
    }

    public function test_token_attempts_are_limited(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->enterToken('GUESS'.$attempt)->assertSessionHasErrors('token');
        }

        $this->enterToken()->assertTooManyRequests();
    }

    public function test_a_token_revoked_between_the_two_steps_cannot_be_used(): void
    {
        $this->enterToken()->assertRedirect('/register/details');

        $this->invitation->update(['revoked_at' => now()]);

        $this->submitDetails()->assertRedirect('/register')->assertSessionHasErrors('token');

        $this->assertSame(0, Business::count());
    }

    public function test_the_details_are_validated(): void
    {
        Business::factory()->create();

        $this->enterToken();

        $this->submitDetails(['business_name' => ''])->assertSessionHasErrors('business_name');
        $this->submitDetails(['plan' => 'platinum'])->assertSessionHasErrors('plan');
        $this->submitDetails(['email' => 'not-an-email'])->assertSessionHasErrors('email');
        $this->submitDetails(['password_confirmation' => 'something-else'])->assertSessionHasErrors('password');
        $this->submitDetails(['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');

        $this->assertSame(1, Business::count());
        $this->assertSame(InvitationStatus::Pending, $this->invitation->refresh()->status());
    }

    public function test_an_email_address_can_own_only_one_tenant(): void
    {
        $this->register()->assertRedirect('/register/received');

        $second = TenantInvitation::factory()->create(['token' => 'NOV_RH']);

        $this->enterToken('NOV_RH')->assertRedirect('/register/details');
        $this->submitDetails(['business_name' => 'Second Go'])->assertSessionHasErrors('email');

        $this->assertSame(1, Business::count());
        $this->assertSame(InvitationStatus::Pending, $second->refresh()->status());
    }

    public function test_a_platform_users_email_address_cannot_register_a_tenant(): void
    {
        $platformUser = $this->platformUser();

        $this->register(['email' => $platformUser->email])->assertSessionHasErrors('email');

        $this->assertSame(0, Business::count());
    }

    public function test_two_businesses_with_the_same_name_get_different_slugs(): void
    {
        Business::factory()->create(['name' => 'Kopi Kita Bersama', 'slug' => 'kopi-kita-bersama', 'acronym' => 'KKB']);

        $this->register()->assertRedirect('/register/received');

        // The second one's acronym is numbered, so the two stay apart.
        $second = Business::where('slug', 'kopi-kita-bersama-2')->sole();

        $this->assertSame('KKB2', $second->acronym);
        $this->assertTrue(app(TenantDatabase::class)->exists($second));
    }

    public function test_the_acronym_is_made_from_the_business_name(): void
    {
        $this->assertSame('DC', Business::acronymFor(' Demo Cafe'));
        $this->assertSame('KKB', Business::acronymFor('kopi kita bersama'));
        $this->assertSame('N7C', Business::acronymFor('Nasi 7 & Co.'));
        // One word gives its first three letters.
        $this->assertSame('STA', Business::acronymFor('Starbucks'));
        // A name with nothing to take still gets one.
        $this->assertSame('RH', Business::acronymFor('!!!'));
        // The test suite's own database is never handed to a tenant.
        $this->assertSame('TESTING2', Business::acronymFor('T E S T I N G'));

        Business::factory()->create(['acronym' => 'DC']);
        Business::factory()->create(['acronym' => 'DC2'])->delete();

        // Taken acronyms are skipped, including a retired tenant's.
        $this->assertSame('DC3', Business::acronymFor('Demo Cafe'));
    }

    public function test_a_platform_user_registering_a_tenant_is_signed_out_and_owns_nothing(): void
    {
        $platformUser = $this->platformUser();
        $this->actingAs($platformUser);

        $this->register()->assertRedirect('/register/received');

        $this->assertGuest();
        $this->assertNull($platformUser->fresh()->business_id);
        $this->assertSame(Business::sole()->id, User::acrossBusinesses()->where('email', 'owner@example.com')->sole()->business_id);
    }
}
