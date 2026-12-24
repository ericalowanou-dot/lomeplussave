<?php

namespace Tests\Feature;

use App\Models\Categorie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\BuildsMarketplace;
use Tests\TestCase;

/** Formats de photos : conversion HEIC dans le navigateur, SVG des catégories. */
class PhotosIphoneTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMarketplace();
    }

    public function test_upload_pages_load_the_heic_converter(): void
    {
        $seller = $this->seller();
        $article = $this->makeArticle($seller);
        $this->actingAs($seller);

        foreach ([route('articles.create'), route('articles.edit', $article), route('profile.edit')] as $url) {
            $this->get($url)->assertOk()->assertSee('assets/heic/heic-upload.js', false);
        }

        $this->assertFileExists(public_path('assets/heic/heic-upload.js'));
        $this->assertFileExists(public_path('assets/heic/heic-to.js'));
    }

    /** Laravel 12 refuse le SVG dans la règle « image » sauf demande explicite. */
    public function test_admin_can_still_use_an_svg_for_a_category(): void
    {
        $svg = UploadedFile::fake()->createWithContent(
            'icone.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>'
        );

        $this->actingAs($this->admin())
            ->post(route('categories.store'), ['nom' => 'Maison', 'image' => $svg])
            ->assertSessionHasNoErrors();

        $this->assertStringEndsWith('.svg', Categorie::where('nom', 'Maison')->sole()->image);
    }
}
