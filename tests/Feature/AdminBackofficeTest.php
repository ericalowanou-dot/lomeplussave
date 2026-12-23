<?php

namespace Tests\Feature;

use App\Models\AdminNotification;
use App\Models\Article;
use App\Models\Message;
use App\Models\ProblemReport;
use App\Models\Publicite;
use App\Models\User;
use App\Models\UserReport;
use App\Services\StatisticsDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsMarketplace;
use Tests\TestCase;

/**
 * Toutes les pages et actions du backoffice, avec un administrateur dont
 * l'identifiant n'est pas 1 et sans aucun compte n° 1, comme en production.
 */
class AdminBackofficeTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplace;

    private User $admin;
    private User $vendeur;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() === 'sqlite') {
            // SQLite garde l'ancienne liste de statuts, sans « to_modify » (ajouté sous MySQL).
            DB::statement('PRAGMA ignore_check_constraints = ON');
        }
        $this->setUpMarketplace();
        User::whereKey(1)->delete();
        $this->admin = User::factory()->create(['id' => 900, 'role' => 'admin']);
        $this->vendeur = $this->seller(['id' => 901]);
        $this->actingAs($this->admin);
    }

    private function pending(): Article
    {
        return $this->makeArticle($this->vendeur, ['status' => 'pending']);
    }

    public function test_every_admin_page_opens(): void
    {
        $article = $this->pending();
        $message = Message::create(['sender_id' => $this->vendeur->id, 'subject' => 'Bonjour', 'body' => 'Question']);
        $message->recipients()->attach($this->admin->id);
        ProblemReport::create(['user_id' => $this->vendeur->id, 'message' => 'Un problème', 'status' => 'open']);
        UserReport::create(['reporter_id' => $this->admin->id, 'reported_user_id' => $this->vendeur->id, 'reason' => 'Arnaque', 'status' => 'open']);
        $pub = Publicite::create(['titre' => 'Pub', 'image' => 'media/spotlight/x.png', 'position' => 'header', 'is_active' => true]);

        $valeurs = [
            'user' => [$this->vendeur->id], 'article' => [$article->id], 'message' => [$message->id], 'publicite' => [$pub->id],
            'type' => array_keys(StatisticsDetails::TYPES),
            'section' => $this->sectionsExport(),
        ];

        $erreurs = [];
        $pages = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'admin.') || ! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $param = $route->parameterNames()[0] ?? null;
            foreach ($param ? $valeurs[$param] : [null] as $valeur) {
                $url = route($route->getName(), $param ? [$param => $valeur] : []);
                $reponse = $this->get($url);
                if ($reponse->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
                    $reponse->streamedContent();
                }
                $pages++;
                if ($reponse->getStatusCode() !== 200) {
                    $erreurs[] = "{$url} → {$reponse->getStatusCode()} " . $reponse->exception?->getMessage();
                }
            }
        }

        $this->assertGreaterThan(40, $pages);
        $this->assertSame([], $erreurs);
    }

    /** @return list<string> */
    private function sectionsExport(): array
    {
        $source = file_get_contents(app_path('Http/Controllers/AdminStatisticsController.php'));
        preg_match_all("/^ +'([a-z_]+)' => /m", strstr(strstr($source, 'match ($section)'), '};', true), $m);

        return $m[1];
    }

    public function test_article_filters_open(): void
    {
        $this->pending();
        foreach (['pending', 'to_modify', 'approved', 'blocked'] as $tab) {
            $this->get(route('admin.articles.index', ['tab' => $tab, 'search' => 'iPhone']))->assertOk();
        }
    }

    public function test_moderation_messages_are_sent_by_the_connected_admin(): void
    {
        $this->post(route('admin.articles.approve', $a = $this->pending()))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $a->fresh()->status);

        $this->post(route('admin.articles.block', $b = $this->pending()), ['reason' => 'Interdit'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('blocked', $b->fresh()->status);

        $this->post(route('admin.articles.request-modification', $c = $this->pending()), ['notes' => 'Photo floue'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('to_modify', $c->fresh()->status);

        $this->post(route('admin.articles.bulk-approve'), ['article_ids' => [$this->pending()->id, $this->pending()->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('admin.articles.bulk-block'), ['article_ids' => [$this->pending()->id], 'reason' => 'Doublon'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(6, Message::count());
        $this->assertSame([$this->admin->id], Message::distinct()->pluck('sender_id')->all());
        $this->assertSame(6, DB::table('message_recipients')->where('recipient_id', $this->vendeur->id)->count());

        $this->delete(route('admin.articles.delete', $a))->assertRedirect();
        $this->assertNull(Article::find($a->id));
    }

    public function test_user_actions(): void
    {
        $u = $this->vendeur;
        $this->post(route('admin.users.block', $u), ['reason' => 'Abus'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue((bool) $u->fresh()->is_blocked);
        $this->post(route('admin.users.unblock', $u))->assertRedirect();
        $this->assertFalse((bool) $u->fresh()->is_blocked);
        $this->post(route('admin.users.add-coins', $u), ['amount' => 50])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('admin.users.certify', $u), ['certifie_from' => today()->toDateString(), 'certifie_until' => today()->addMonth()->toDateString()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue((bool) $u->fresh()->certifie);
        $this->post(route('admin.users.uncertify', $u))->assertRedirect();
        $this->assertFalse((bool) $u->fresh()->certifie);

        $this->pending();
        $this->delete(route('admin.users.delete', $u))->assertRedirect();
        $this->assertNull(User::find($u->id));
    }

    public function test_reports_messages_and_notifications(): void
    {
        $signalement = UserReport::create(['reporter_id' => $this->admin->id, 'reported_user_id' => $this->vendeur->id, 'reason' => 'Arnaque', 'status' => 'open']);
        $this->post(route('admin.user-reports.update-status', $signalement), ['status' => 'closed'])->assertRedirect();
        $this->assertSame('closed', $signalement->fresh()->status);

        $probleme = ProblemReport::create(['user_id' => $this->vendeur->id, 'message' => 'Un problème', 'status' => 'open']);
        $this->post(route('admin.reports.update-status', $probleme), ['status' => 'closed'])->assertRedirect();
        $this->assertSame('closed', $probleme->fresh()->status);

        foreach (['all', 'active'] as $scope) {
            $this->post(route('admin.messages.send'), ['body' => 'Bonjour à tous', 'recipient_scope' => $scope])
                ->assertRedirect(route('admin.dashboard'));
        }
        $this->post(route('admin.messages.send'), ['body' => 'Bonjour', 'recipient_scope' => 'selected', 'recipients' => [$this->vendeur->id]])
            ->assertRedirect(route('admin.dashboard'));

        $notif = AdminNotification::create(['admin_id' => $this->admin->id, 'type' => 'test', 'title' => 'T', 'message' => 'M']);
        $this->postJson(route('admin.api.notifications.read', $notif))->assertOk();
        $this->assertTrue((bool) $notif->fresh()->is_read);
        $this->postJson(route('admin.api.notifications.read-all'))->assertOk();
    }

    public function test_categories_and_subcategories(): void
    {
        $image = fn () => UploadedFile::fake()->image('i.png', 100, 100);

        $this->post(route('admin.categories.store'), ['nom' => 'Mode', 'image' => $image()])->assertRedirect()->assertSessionHasNoErrors();
        $id = DB::table('categories')->where('nom', 'Mode')->value('id');
        $this->assertNotNull($id);
        $this->put(route('admin.categories.update', $id), ['nom' => 'Mode & Style', 'image' => $image()])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('categories', ['id' => $id, 'nom' => 'Mode & Style']);

        $this->post(route('admin.souscategories.store'), ['nom' => 'Bijoux', 'categorie_id' => $id, 'image' => $image()])->assertRedirect()->assertSessionHasNoErrors();
        $sous = DB::table('sous_categories')->where('nom', 'Bijoux')->value('id');
        $this->assertNotNull($sous);
        $this->put(route('admin.souscategories.update', $sous), ['nom' => 'Montres', 'categorie_id' => $id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sous_categories', ['id' => $sous, 'nom' => 'Montres']);

        $this->delete(route('admin.souscategories.destroy', $sous))->assertRedirect();
        $this->assertDatabaseMissing('sous_categories', ['id' => $sous]);
        $this->delete(route('admin.categories.destroy', $id))->assertRedirect();
        $this->assertDatabaseMissing('categories', ['id' => $id]);
    }
}
