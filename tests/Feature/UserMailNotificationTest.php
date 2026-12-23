<?php

namespace Tests\Feature;

use App\Mail\UserNotificationMail;
use App\Models\Article;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UserMailNotificationTest extends TestCase
{
    use RefreshDatabase;

    private int $sousCategorieId;
    private User $admin;
    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $categorieId = DB::table('categories')->insertGetId(['nom' => 'Électronique', 'created_at' => now(), 'updated_at' => now()]);
        $this->sousCategorieId = DB::table('sous_categories')->insertGetId([
            'nom' => 'Téléphones', 'categorie_id' => $categorieId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->seller = User::factory()->create(['role' => 'user', 'name' => 'Koffi', 'email' => 'koffi@example.com']);
    }

    private function makeArticle(User $owner, array $attributes = []): Article
    {
        $article = new Article();
        $article->forceFill($attributes + [
            'user_id' => $owner->id,
            'titre' => 'iPhone 13 Pro',
            'description' => 'Très bon état, vendu avec chargeur et boîte.',
            'prix_ht' => 350000,
            'lieu' => 'Lomé',
            'sous_categorie_id' => $this->sousCategorieId,
            'neuf' => false,
            'livraison' => false,
            'photo' => 'articles/test.jpg',
            'status' => 'pending',
        ])->save();

        return $article;
    }

    public function test_approving_an_article_emails_the_seller_with_a_link_to_it(): void
    {
        Mail::fake();
        $article = $this->makeArticle($this->seller);

        $this->actingAs($this->admin)->post(route('admin.articles.approve', $article))->assertRedirect();

        Mail::assertSent(UserNotificationMail::class, function (UserNotificationMail $mail) use ($article) {
            return $mail->hasTo('koffi@example.com')
                && str_contains($mail->subjectLine, 'en ligne')
                && str_contains($mail->bodyText, 'iPhone 13 Pro')
                && $mail->actionUrl === $article->fresh()->url();
        });
        Mail::assertSentCount(1);
    }

    public function test_blocking_an_article_emails_the_seller_with_the_reason(): void
    {
        Mail::fake();
        $article = $this->makeArticle($this->seller);

        $this->actingAs($this->admin)
            ->post(route('admin.articles.block', $article), ['reason' => 'Prix incohérent', 'notes' => 'Le prix est trop bas'])
            ->assertRedirect();

        Mail::assertSent(UserNotificationMail::class, function (UserNotificationMail $mail) {
            return $mail->hasTo('koffi@example.com')
                && str_contains($mail->subjectLine, 'bloquée')
                && $mail->reason === 'Prix incohérent : Le prix est trop bas';
        });
    }

    public function test_requesting_a_modification_emails_the_seller_with_instructions(): void
    {
        Mail::fake();
        $article = $this->makeArticle($this->seller);

        // Le statut « to_modify » n'existe que dans l'ENUM MySQL (la contrainte SQLite des tests
        // ne le connaît pas) : on appelle directement le notifieur utilisé par le contrôleur.
        \App\Services\UserMailNotifier::articleModerated($article, 'to_modify', "À corriger : Photos\n\nPhotos trop floues");
        app()->terminate();

        Mail::assertSent(UserNotificationMail::class, function (UserNotificationMail $mail) {
            return str_contains($mail->subjectLine, 'corrigée')
                && str_contains($mail->reason, 'À corriger : Photos')
                && $mail->actionUrl === route('mes_annonces');
        });
    }

    public function test_bulk_approval_sends_one_email_per_seller(): void
    {
        Mail::fake();
        $other = User::factory()->create(['role' => 'user', 'email' => 'ama@example.com']);
        $ids = [
            $this->makeArticle($this->seller, ['titre' => 'Annonce A'])->id,
            $this->makeArticle($this->seller, ['titre' => 'Annonce B'])->id,
            $this->makeArticle($this->seller, ['titre' => 'Annonce C'])->id,
            $this->makeArticle($other, ['titre' => 'Annonce D'])->id,
        ];

        $this->actingAs($this->admin)
            ->post(route('admin.articles.bulk-approve'), ['article_ids' => $ids])
            ->assertRedirect();

        Mail::assertSentCount(2);
        Mail::assertSent(UserNotificationMail::class, function (UserNotificationMail $mail) {
            return $mail->hasTo('koffi@example.com')
                && str_starts_with($mail->subjectLine, '3 de vos annonces')
                && $mail->items === ['Annonce A', 'Annonce B', 'Annonce C'];
        });
        Mail::assertSent(UserNotificationMail::class, function (UserNotificationMail $mail) {
            return $mail->hasTo('ama@example.com') && str_contains($mail->bodyText, 'Annonce D');
        });
    }

    public function test_bulk_block_sends_one_email_per_seller_with_reason(): void
    {
        Mail::fake();
        $ids = [
            $this->makeArticle($this->seller, ['titre' => 'Annonce A'])->id,
            $this->makeArticle($this->seller, ['titre' => 'Annonce B'])->id,
        ];

        $this->actingAs($this->admin)
            ->post(route('admin.articles.bulk-block'), ['article_ids' => $ids, 'reason' => 'Annonce en double'])
            ->assertRedirect();

        Mail::assertSentCount(1);
        Mail::assertSent(UserNotificationMail::class, fn ($mail) => str_contains($mail->subjectLine, 'bloquées')
            && $mail->reason === 'Annonce en double'
            && count($mail->items) === 2);
    }

    public function test_blocking_and_unblocking_an_account_emails_the_user(): void
    {
        Mail::fake();

        $this->actingAs($this->admin)
            ->post(route('admin.users.block', $this->seller), ['reason' => 'Arnaques signalées'])
            ->assertRedirect();
        $this->actingAs($this->admin)
            ->post(route('admin.users.unblock', $this->seller))
            ->assertRedirect();

        Mail::assertSent(UserNotificationMail::class, fn ($mail) => $mail->hasTo('koffi@example.com')
            && str_contains($mail->subjectLine, 'suspendu')
            && $mail->reason === 'Arnaques signalées');
        Mail::assertSent(UserNotificationMail::class, fn ($mail) => str_contains($mail->subjectLine, 'réactivé')
            && $mail->actionUrl === route('login'));
    }

    public function test_certifying_a_shop_emails_the_user(): void
    {
        Mail::fake();

        $this->actingAs($this->admin)
            ->post(route('admin.users.certify', $this->seller), ['certifie_from' => '2027-01-01', 'certifie_until' => '2027-03-31'])
            ->assertRedirect();

        Mail::assertSent(UserNotificationMail::class, fn ($mail) => str_contains($mail->subjectLine, 'certifiée')
            && str_contains($mail->bodyText, 'du 01/01/2027 au 31/03/2027'));
    }

    public function test_admin_owned_articles_and_users_without_email_get_no_email(): void
    {
        Mail::fake();
        $adminArticle = $this->makeArticle($this->admin);
        $noEmail = User::factory()->create(['role' => 'user']);
        $noEmail->forceFill(['email' => ''])->save();
        $noEmailArticle = $this->makeArticle($noEmail);

        $this->actingAs($this->admin)->post(route('admin.articles.approve', $adminArticle));
        $this->actingAs($this->admin)->post(route('admin.articles.approve', $noEmailArticle));

        Mail::assertNothingSent();
    }

    public function test_mail_failure_does_not_prevent_the_moderation(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));
        $article = $this->makeArticle($this->seller);

        $this->actingAs($this->admin)->post(route('admin.articles.approve', $article))->assertRedirect();

        $this->assertSame('approved', $article->fresh()->status);
        $this->assertDatabaseHas('message_recipients', ['recipient_id' => $this->seller->id]);
    }

    public function test_email_renders_and_escapes_user_content(): void
    {
        $html = (new UserNotificationMail(
            subjectLine: 'Test',
            heading: 'Titre',
            recipientName: '<b>Koffi</b>',
            bodyText: "Ligne 1\nLigne 2",
            items: ['<script>x</script>'],
            reason: 'Motif <i>x</i>',
            reasonLabel: 'Motif :',
            actionUrl: 'https://www.lomeplus.com/mes-annonces',
            actionLabel: 'Ouvrir',
        ))->render();

        $this->assertStringContainsString('Bonjour &lt;b&gt;Koffi&lt;/b&gt;', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('Motif &lt;i&gt;x&lt;/i&gt;', $html);
        $this->assertStringContainsString('Ligne 1<br', $html);
    }
}
