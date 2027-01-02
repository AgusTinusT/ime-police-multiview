<?php

namespace Tests\Feature;

use App\Models\ActiveStream;
use App\Models\Officer;
use App\Models\OfficerBioProfile;
use App\Models\OfficerClaim;
use App\Models\TacClip;
use App\Models\User;
use App\Services\BioProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\BioLink\Concerns\CreatesBioLinkFixtures;
use Tests\TestCase;

class OfficerProfilePageTest extends TestCase
{
    use CreatesBioLinkFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function pendingClaim(Officer $officer, User $user): OfficerClaim
    {
        return OfficerClaim::create([
            'user_id' => $user->id,
            'officer_id' => $officer->id,
            'verification_method' => 'manual_admin',
            'proof_discord_tag' => 'rahasia#1234',
            'status' => 'pending',
        ]);
    }

    private function assertClaimState(Officer $officer, ?User $user, string $state): void
    {
        $this->app['auth']->forgetGuards();
        if ($user) {
            $this->actingAs($user->fresh());
        }
        $this->get($officer->fresh()->profile_path)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('claimState', $state));
    }

    public function test_guest_sees_duty_data_stream_moments_and_colleagues(): void
    {
        $officer = $this->createOfficer(['officer_name' => 'Raka Pradipta', 'monthly_duty_minutes' => 125]);
        $mate = $this->createOfficer(['officer_name' => 'Dimas Arga']);
        $this->createOfficer(['officer_name' => 'Beda Kesatuan', 'department' => 'SASP']);
        ActiveStream::create(['officer_id' => $officer->id, 'channel_id' => $officer->channel_id, 'video_id' => 'live1234567', 'title' => 'Patroli malam', 'status' => 'LIVE', 'viewers_count' => 7]);
        $clip = ['officer_id' => $officer->id, 'officer_name' => 'Raka Pradipta', 'video_id' => 'clip1234567', 'start_seconds' => 5, 'end_seconds' => 20];
        TacClip::create($clip + ['title' => 'Kejar-kejaran', 'is_approved' => true]);
        TacClip::create($clip + ['title' => 'Belum disetujui', 'is_approved' => false]);

        $this->assertSame("/officers/{$officer->id}-raka-pradipta", $officer->profile_path);
        $this->get($officer->profile_path)->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('OfficerProfile')
                ->where('officer.officer_name', 'Raka Pradipta')
                ->where('officer.monthly_duty_minutes', 125)
                ->where('officer.bio_slug', null)
                ->where('liveStream.video_id', 'live1234567')
                ->has('moments', 1)
                ->where('moments.0.title', 'Kejar-kejaran')
                ->has('colleagues', 1)
                ->where('colleagues.0.id', $mate->id)
                ->where('claimState', 'sign_in'));
    }

    public function test_old_names_redirect_and_hidden_officers_are_not_found(): void
    {
        $officer = $this->createOfficer(['officer_name' => 'Raka Pradipta']);

        $this->get("/officers/{$officer->id}-nama-lama?claim=1")
            ->assertStatus(301)->assertRedirect($officer->profile_path . '?claim=1');
        $this->get("/officers/{$officer->id}")->assertRedirect($officer->profile_path);
        $this->get('/officers/999999')->assertNotFound();

        $unlisted = $this->createOfficer(['is_listed' => false]);
        $inactive = $this->createOfficer(['is_active' => false]);
        $this->get($unlisted->profile_path)->assertNotFound();
        $this->get($inactive->profile_path)->assertNotFound();
    }

    public function test_claim_state_follows_the_visitor(): void
    {
        $officer = $this->createOfficer();
        $visitor = $this->createVerifiedUser();
        $claimant = $this->createVerifiedUser();

        $this->assertClaimState($officer, $visitor, 'available');
        $this->assertClaimState($officer, $this->createVerifiedUser(['email_verified_at' => null]), 'sign_in');
        $this->assertClaimState($officer, $this->createAdminUser(), 'none');

        $claim = $this->pendingClaim($officer, $claimant);
        $this->assertClaimState($officer, $claimant, 'pending_mine');
        $this->assertClaimState($officer, $visitor, 'pending_other');
        $this->assertClaimState($officer, null, 'pending_other');
        $this->assertClaimState($this->createOfficer(), $claimant, 'pending_elsewhere');

        $claim->delete();
        $this->bindOfficer($officer, $claimant);
        $this->assertClaimState($officer, $claimant, 'owner');
        $this->assertClaimState($officer, $visitor, 'claimed');
        $this->assertClaimState($this->createOfficer(), $claimant, 'none');
    }

    public function test_pending_claim_never_exposes_the_claimant(): void
    {
        $officer = $this->createOfficer();
        $claimant = $this->createVerifiedUser(['name' => 'Nama Pengaju', 'email' => 'pengaju@example.com']);
        $this->pendingClaim($officer, $claimant);

        $this->get($officer->profile_path)->assertOk()
            ->assertDontSee('Nama Pengaju')->assertDontSee('pengaju@example.com')->assertDontSee('rahasia#1234');
    }

    public function test_guest_returns_to_the_claimed_officer_after_login(): void
    {
        $officer = $this->createOfficer();
        $user = $this->createVerifiedUser();

        $this->get("/officers/{$officer->id}/klaim")->assertRedirect('/login');
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect("/officers/{$officer->id}/klaim");
        $this->get("/officers/{$officer->id}/klaim")->assertRedirect($officer->profile_path . '?claim=1');
        $this->get($officer->profile_path . '?claim=1')
            ->assertInertia(fn (Assert $page) => $page->where('openClaim', true)->where('claimState', 'available'));
    }

    public function test_unverified_user_must_verify_before_claiming(): void
    {
        $officer = $this->createOfficer();

        $this->actingAs($this->createVerifiedUser(['email_verified_at' => null]))
            ->get("/officers/{$officer->id}/klaim")
            ->assertRedirect(route('verification.notice'));
    }

    public function test_bio_link_and_duty_profile_point_at_each_other(): void
    {
        $officer = $this->createOfficer();
        $profile = BioProfileService::ensureBioProfile($officer);

        // Unclaimed: one page only, and never a permanent redirect.
        $this->get("/@{$profile->slug}")->assertStatus(302)->assertRedirect($officer->profile_path);

        $this->bindOfficer($officer, $this->createVerifiedUser());
        $slug = OfficerBioProfile::where('officer_id', $officer->id)->value('slug');
        $this->get("/@{$slug}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('officer.duty_profile_url', $officer->profile_path));
        $this->get($officer->profile_path)
            ->assertInertia(fn (Assert $page) => $page->where('officer.bio_slug', $slug));
    }

    public function test_unlisted_unclaimed_officer_keeps_the_basic_bio_page(): void
    {
        $officer = $this->createOfficer(['is_listed' => false]);
        $profile = BioProfileService::ensureBioProfile($officer);

        $this->get("/@{$profile->slug}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('isUnclaimed', true)
                ->where('officer.duty_profile_url', null));
    }

    public function test_directory_and_sitemap_link_to_the_profile(): void
    {
        $officer = $this->createOfficer();
        $unlisted = $this->createOfficer(['is_listed' => false]);

        $this->get('/officers')->assertInertia(fn (Assert $page) => $page
            ->where('initialOfficers.0.profile_url', $officer->profile_path));
        $xml = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString("{$officer->profile_path}</loc>", $xml);
        $this->assertStringNotContainsString("{$unlisted->profile_path}</loc>", $xml);
    }
}