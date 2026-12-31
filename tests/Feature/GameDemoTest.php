<?php

namespace Tests\Feature;

use Tests\TenantTestCase;

/** «جرّب لعبة مطعمك»: a public page where an owner plays the game with the name of their place on it, no account. */
class GameDemoTest extends TenantTestCase
{
    private function url(array $query = []): string
    {
        return route('tools.game', $query);
    }

    public function test_the_page_asks_for_a_name_first_and_loads_no_game(): void
    {
        $this->get($this->url())->assertOk()
            ->assertSee('data-demo-form', false)->assertDontSee('data-play-stage', false)->assertDontSee('noindex', false);
    }

    public function test_a_name_in_the_link_gives_that_places_game_in_try_mode(): void
    {
        $page = $this->get($this->url(['name' => 'كشري العمدة', 'colour' => '#2e7d32', 'kind' => 'cafe', 'game' => 'catch']))->assertOk();

        $page->assertSee('data-play-stage', false)->assertSee('كشري العمدة')->assertSee('--menu-accent: #2E7D32', false)
            ->assertSee('noindex', false)->assertSee('data-demo-register', false);
        $config = $page->viewData('config');
        $this->assertSame(['catch', true, true, 'كشري العمدة'], [$config['game'], $config['try'], $config['cafe'], $config['brand']]);
        // a try sends nothing: the page has nowhere to send a round to
        $this->assertArrayNotHasKey('startUrl', $config);
    }

    public function test_anything_odd_in_the_link_falls_back_and_markup_in_a_name_is_shown_as_text(): void
    {
        $page = $this->get($this->url(['name' => '<script>alert(1)</script> '.str_repeat('ط', 60), 'colour' => 'red;}body{display:none', 'kind' => 'bank', 'game' => 'chess']))->assertOk();

        $page->assertDontSee('<script>alert(1)</script>', false)->assertSee('--menu-accent: #E8642C', false)->assertDontSee('display:none', false);
        $this->assertSame(['restaurant', 'run'], [$page->viewData('kind'), $page->viewData('game')]);
        $this->assertSame(30, mb_strlen($page->viewData('name')));
    }
}
