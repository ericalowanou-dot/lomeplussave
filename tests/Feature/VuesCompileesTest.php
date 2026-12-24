<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\BuildsMarketplace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Compile les vues sans passer par storage/framework/views : après une mise à jour de
 * Laravel, ce cache gardait l'ancienne compilation et cachait une page cassée.
 */
class VuesCompileesTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplace;

    public function test_every_view_compiles_to_valid_php(): void
    {
        foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $view) {
            try {
                token_get_all(Blade::compileString($view->getContents()), TOKEN_PARSE);
            } catch (\ParseError $e) {
                $this->fail($view->getRelativePathname() . ' : ' . $e->getMessage());
            }
        }

        $this->assertTrue(true);
    }

    public function test_article_page_keeps_its_structured_data_for_google(): void
    {
        $this->setUpMarketplace();
        $article = $this->makeArticle($this->seller());

        $html = $this->get($article->url())->assertOk()->getContent();

        $this->assertStringContainsString('"@context"', $html);
        $this->assertStringNotContainsString('@@', $html);
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $blocks);
        $this->assertNotEmpty($blocks[1]);
        foreach ($blocks[1] as $json) {
            $this->assertIsArray(json_decode($json, true), $json);
        }
    }
}
