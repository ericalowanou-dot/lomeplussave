<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MediaStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\BuildsMarketplace;
use Tests\TestCase;

/** Failles corrigées après l'audit de décembre 2026 : elles ne doivent pas revenir. */
class SecuriteTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMarketplace();
    }

    public function test_a_fake_image_is_never_stored_with_a_dangerous_extension(): void
    {
        $user = $this->seller();

        foreach (['html', 'xhtml', 'shtml', 'pht', 'php6', 'svg'] as $extension) {
            $path = tempnam(sys_get_temp_dir(), 'img');
            file_put_contents($path, 'GIF89a<script>1</script>');

            $this->actingAs($user)->post(route('user.update.ajax'), [
                'name' => 'Vendeur',
                'photo' => new UploadedFile($path, "photo.{$extension}", 'image/gif', null, true),
            ], ['Accept' => 'application/json'])->assertOk();

            $this->assertStringEndsWith('.gif', $user->refresh()->photo_profil);
            @unlink($path);
        }
    }

    public function test_real_images_keep_their_extension(): void
    {
        foreach (['jpg', 'png', 'webp'] as $extension) {
            $stored = MediaStorage::storeImage(UploadedFile::fake()->image("photo.{$extension}", 20, 20), 'articles', 'article');
            $this->assertStringEndsWith(".{$extension}", $stored);
        }
    }

    public function test_member_names_cannot_break_out_of_admin_buttons(): void
    {
        $user = $this->seller(['name' => "x');alert(1);//"]);
        $article = $this->makeArticle($user, ['titre' => "y');alert(2);//", 'status' => 'pending']);
        $this->actingAs($this->admin());

        foreach ([route('admin.users.index'), route('admin.users.show', $user), route('admin.articles.show', $article)] as $url) {
            $html = html_entity_decode($this->get($url)->assertOk()->getContent(), ENT_QUOTES);
            preg_match_all('/onclick="([^"]*)"/', $html, $clicks);
            $this->assertStringNotContainsString("');alert(", implode("\n", $clicks[1]));
        }
    }

    public function test_dashboard_refresh_escapes_member_data(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()->getContent();

        foreach (['${user.name}', '${user.email}', '${article.user_name}', ': article.titre}'] as $raw) {
            $this->assertStringNotContainsString($raw, $html);
        }
    }

    public function test_description_links_are_not_built_from_html_text(): void
    {
        $article = $this->makeArticle($this->seller());
        $html = $this->get($article->url())->assertOk()->getContent();

        $this->assertStringContainsString('convertUrlsToLinks(descriptionText);', $html);
        $this->assertStringNotContainsString('innerHTML = convertUrlsToLinks', $html);
    }

    public function test_transfer_page_does_not_list_members(): void
    {
        $seller = $this->seller();
        $other = $this->seller(['email' => 'autre.membre@example.com']);

        $this->actingAs($seller)->get(route('articles.transfer', $this->makeArticle($seller)))
            ->assertOk()
            ->assertDontSee('autre.membre@example.com');
    }

    public function test_password_reset_cuts_existing_access(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->seller();
        $user->createToken('telephone');
        $this->sessionRow('volee', $user);
        $token = Password::createToken($user);

        $this->post('/reset-password', [
            'token' => $token, 'email' => $user->email,
            'password' => 'NouveauMdp1', 'password_confirmation' => 'NouveauMdp1',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('NouveauMdp1', $user->refresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['id' => 'volee']);
    }

    public function test_password_change_cuts_other_access_only(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->seller();
        $other = $this->seller();
        $user->createToken('telephone');
        $this->sessionRow('ailleurs', $user);
        $this->sessionRow('autre-membre', $other);

        $this->actingAs($user)->put('/password', [
            'current_password' => 'password', 'password' => 'NouveauMdp1', 'password_confirmation' => 'NouveauMdp1',
        ])->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($user);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['id' => 'ailleurs']);
        $this->assertDatabaseHas('sessions', ['id' => 'autre-membre']);
    }

    public function test_email_change_requires_the_password(): void
    {
        $user = $this->seller();
        $data = ['name' => 'Nom', 'email' => 'nouveau@example.com', 'telephone' => '+22890000000'];

        $this->actingAs($user)->patch('/profile', $data)->assertSessionHasErrors('email_password');
        $this->patch('/profile', $data + ['email_password' => 'mauvais'])->assertSessionHasErrors('email_password');
        $this->assertNotSame('nouveau@example.com', $user->refresh()->email);

        $this->patch('/profile', $data + ['email_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('nouveau@example.com', $user->refresh()->email);
    }

    public function test_forgot_password_does_not_reveal_accounts(): void
    {
        $known = $this->seller();
        $blocked = $this->seller(['is_blocked' => true]);

        $answers = array_map(function (string $email) {
            $this->post('/forgot-password', ['email' => $email])->assertSessionHasNoErrors();

            return session('status');
        }, [$known->email, $blocked->email, 'personne@example.com']);

        $this->assertNotEmpty($answers[0]);
        $this->assertCount(1, array_unique($answers));
    }

    public function test_registration_is_limited_and_needs_eight_characters(): void
    {
        $data = ['name' => 'N', 'phone_full' => '+22890000000', 'whatsapp_full' => '+22890000000'];
        $this->post('/register', $data + ['email' => 'court@example.com', 'password' => '123456'])->assertSessionHasErrors('password');

        for ($i = 0; $i < 19; $i++) {
            $this->post('/register', $data)->assertRedirect();
        }
        $this->post('/register', $data)->assertStatus(429);
    }

    public function test_blocked_admin_loses_the_back_office(): void
    {
        $admin = $this->admin();
        $admin->forceFill(['is_blocked' => true])->save();

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_mail_test_page_is_gone(): void
    {
        $this->assertFileDoesNotExist(public_path('test-email.php'));
    }

    private function sessionRow(string $id, User $user): void
    {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    }
}
