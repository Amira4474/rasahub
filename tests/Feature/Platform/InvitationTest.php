<?php

namespace Tests\Feature\Platform;

use App\Enums\AuditEvent;
use App\Enums\InvitationStatus;
use App\Enums\Role;
use App\Filament\Platform\Resources\Invitations\Pages\CreateInvitation;
use App\Filament\Platform\Resources\Invitations\Pages\ViewInvitation;
use App\Models\AuditLog;
use App\Models\TenantInvitation;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        Filament::setCurrentPanel(Filament::getPanel('platform'));
    }

    public function test_only_some_platform_roles_may_manage_invitations(): void
    {
        $this->actingAs($this->platformUser(Role::PlatformSupport));
        $this->get('/platform/invitations')->assertForbidden();
        $this->get('/platform/invitations/create')->assertForbidden();

        $this->actingAs($this->platformUser(Role::PlatformAdmin));
        $this->get('/platform/invitations')->assertOk();
        $this->get('/platform/invitations/create')->assertOk();
    }

    public function test_an_invitation_is_made_with_a_token_chosen_by_the_platform_user(): void
    {
        $platformUser = $this->platformUser(Role::PlatformAdmin);
        $this->actingAs($platformUser);

        Livewire::test(CreateInvitation::class)
            ->fillForm(['token' => 'oct_rh', 'note' => 'Kopi Kita Bersama'])
            ->call('create')
            ->assertHasNoFormErrors();

        $invitation = TenantInvitation::sole();

        $this->assertSame('OCT_RH', $invitation->token);
        $this->assertSame('Kopi Kita Bersama', $invitation->note);
        $this->assertSame($platformUser->id, $invitation->created_by);
        $this->assertSame(InvitationStatus::Pending, $invitation->status());
        $this->assertTrue($invitation->expires_at->isSameDay(now()->addDays(7)));
        $this->assertSame('OCT_RH', AuditLog::where('event', AuditEvent::InvitationCreated)->sole()->properties['token']);

        $this->assertTrue(TenantInvitation::findByToken('Oct_Rh')->is($invitation));

        Livewire::test(ViewInvitation::class, ['record' => $invitation->id])
            ->assertSee('OCT_RH')
            ->assertSee(route('register.show'));

        $this->get('/platform/invitations')->assertOk()->assertSee('OCT_RH');
    }

    public function test_a_token_is_suggested_and_can_be_kept(): void
    {
        $this->actingAs($this->platformUser());

        Livewire::test(CreateInvitation::class)->call('create')->assertHasNoFormErrors();

        $this->assertMatchesRegularExpression('/^RH-[A-Z2-9]{4}-[A-Z2-9]{4}$/', TenantInvitation::sole()->token);
    }

    public function test_a_token_must_be_well_formed_and_never_used_before(): void
    {
        TenantInvitation::factory()->create(['token' => 'OCT_RH', 'accepted_at' => now()]);
        $this->actingAs($this->platformUser());

        foreach (['oct_rh', 'OCT RH', 'ABC', 'OCT/RH', ''] as $token) {
            Livewire::test(CreateInvitation::class)
                ->fillForm(['token' => $token])
                ->call('create')
                ->assertHasFormErrors(['token']);
        }

        $this->assertSame(1, TenantInvitation::count());
    }

    public function test_an_invitation_can_be_revoked(): void
    {
        $invitation = TenantInvitation::factory()->create(['token' => 'OCT_RH']);

        $this->actingAs($this->platformUser(Role::PlatformAdmin));

        Livewire::test(ViewInvitation::class, ['record' => $invitation->id])->callAction('revoke');

        $this->assertSame(InvitationStatus::Revoked, $invitation->refresh()->status());
        $this->assertSame(1, AuditLog::where('event', AuditEvent::InvitationRevoked)->count());
        $this->post('/register', ['token' => 'OCT_RH'])->assertSessionHasErrors('token');

        // Nothing more can be done with it.
        Livewire::test(ViewInvitation::class, ['record' => $invitation->id])->assertActionHidden('revoke');
    }
}
