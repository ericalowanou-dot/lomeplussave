<?php

namespace Tests\Feature;

use App\Models\Publicite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsMarketplace;
use Tests\TestCase;

/** Affichage, suivi et administration des publicités (hors carrousel « À la une »). */
class PublicitesTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMarketplace();
        $this->makeArticle($this->seller());
    }

    private function pub(string $position, array $attrs = []): Publicite
    {
        return Publicite::create($attrs + [
            'titre' => "Pub-{$position}",
            'image' => 'media/spotlight/test.png',
            'lien_url' => 'https://exemple.tg',
            'position' => $position,
            'is_active' => true,
            'ordre' => 0,
        ]);
    }

    public function test_feed_is_shown_even_with_few_articles(): void
    {
        $this->pub('entre_articles');

        $html = $this->get(route('articles.index'))->assertOk()->getContent();

        foreach (['mobile', 'tablet', 'desktop'] as $format) {
            $this->assertSame(1, substr_count($html, "id=\"promo-feed-{$format}\""));
        }
    }

    public function test_feed_keeps_its_place_in_a_full_list(): void
    {
        $this->pub('entre_articles');
        $seller = $this->seller();
        for ($i = 0; $i < 13; $i++) {
            $this->makeArticle($seller);
        }

        $html = $this->get(route('articles.index'))->assertOk()->getContent();

        foreach (['mobile' => 6, 'tablet' => 9, 'desktop' => 12] as $format => $apres) {
            $avant = strstr($html, "id=\"promo-feed-{$format}\"", true);
            $this->assertNotFalse($avant);
            $this->assertSame($apres, substr_count($avant, 'article-hover'));
        }
    }

    public function test_popup_image_click_is_not_blocked_by_other_ads(): void
    {
        // SQLite garde la liste de positions d'origine, sans « popup » (ajoutée sous MySQL).
        DB::statement('PRAGMA ignore_check_constraints = ON');
        $this->pub('footer');
        $popup = $this->pub('popup');

        $html = $this->get(route('articles.index'))->assertOk()->getContent();
        $modal = strstr($html, 'id="promoModal"');

        $this->assertNotFalse($modal);
        $this->assertStringNotContainsString('handlePubliciteClick', $modal);
        $this->assertStringContainsString("trackPubliciteClick({$popup->id})", $modal);
    }

    public function test_inactive_and_out_of_period_ads_are_hidden(): void
    {
        $this->pub('footer', ['titre' => 'Pub-visible', 'date_debut' => today(), 'date_fin' => today()]);
        $this->pub('footer', ['titre' => 'Pub-inactive', 'is_active' => false]);
        $this->pub('footer', ['titre' => 'Pub-finie', 'date_fin' => today()->subDay()]);
        $this->pub('footer', ['titre' => 'Pub-future', 'date_debut' => today()->addDay()]);

        $this->get(route('articles.index'))->assertOk()
            ->assertSee('Pub-visible')
            ->assertDontSee('Pub-inactive')->assertDontSee('Pub-finie')->assertDontSee('Pub-future');
    }

    public function test_views_and_clicks_are_counted(): void
    {
        $pub = $this->pub('footer');

        $this->post(route('spotlight.view', $pub))->assertOk();
        $this->post(route('spotlight.click', $pub))->assertOk();

        $this->assertSame([1, 1], [$pub->fresh()->affichages, $pub->fresh()->clics]);
    }

    public function test_admin_can_create_edit_toggle_and_delete(): void
    {
        $this->actingAs($this->admin());

        $this->post(route('admin.publicites.store'), [
            'titre' => 'Nouvelle', 'position' => 'header', 'is_active' => '1',
            'image' => UploadedFile::fake()->image('pub.jpg', 800, 300),
        ])->assertRedirect(route('admin.publicites.index'));
        $pub = Publicite::firstOrFail();
        $this->assertTrue($pub->is_active);
        $ancienne = $pub->image;
        $this->assertTrue($this->uploadExists($ancienne));

        $this->put(route('admin.publicites.update', $pub), [
            'titre' => 'Modifiée', 'position' => 'footer', 'is_active' => '1',
            'image' => UploadedFile::fake()->image('pub2.png', 800, 300),
        ])->assertRedirect(route('admin.publicites.index'));
        $pub->refresh();
        $this->assertSame(['Modifiée', 'footer'], [$pub->titre, $pub->position]);
        $this->assertFalse($this->uploadExists($ancienne));
        $this->assertTrue($this->uploadExists($pub->image));

        $this->post(route('admin.publicites.toggle', $pub))->assertRedirect();
        $this->assertFalse($pub->fresh()->is_active);

        $this->delete(route('admin.publicites.delete', $pub))->assertRedirect();
        $this->assertDatabaseCount('publicites', 0);
        $this->assertFalse($this->uploadExists($pub->image));
    }
}
