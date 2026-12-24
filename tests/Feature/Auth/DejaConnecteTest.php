<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsMarketplace;
use Tests\TestCase;

/** Un membre déjà connecté qui ouvre /login ou /register ne doit pas tomber sur une erreur. */
class DejaConnecteTest extends TestCase
{
    use RefreshDatabase, BuildsMarketplace;

    public function test_a_member_is_sent_to_the_home_page(): void
    {
        $this->setUpMarketplace();
        $this->actingAs($this->seller());

        foreach (['/login', '/register', '/forgot-password'] as $page) {
            $this->followingRedirects()->get($page)->assertOk();
            $this->assertSame(route('articles.index'), url()->current());
        }
    }

    public function test_an_admin_is_sent_to_the_back_office(): void
    {
        $this->setUpMarketplace();
        $this->actingAs($this->admin());

        $this->followingRedirects()->get('/login')->assertOk();
        $this->assertSame(route('admin.dashboard'), url()->current());
    }

    public function test_a_visitor_still_sees_the_login_page(): void
    {
        $this->get('/login')->assertOk();
        $this->get('/dashboard')->assertRedirect(route('login'));
    }
}
