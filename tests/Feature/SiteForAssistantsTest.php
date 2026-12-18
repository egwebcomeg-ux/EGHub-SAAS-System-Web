<?php

namespace Tests\Feature;

use App\Models\Post;
use Tests\TenantTestCase;

/** What search engines and AI assistants read of the marketing site: llms.txt, the sitemap, structured data, languages. */
class SiteForAssistantsTest extends TenantTestCase
{
    public function test_llms_txt_sums_the_site_up_from_its_own_pages(): void
    {
        Post::query()->create(['slug' => 'qr-menu-guide', 'title' => 'دليل المنيو', 'title_en' => 'QR menu guide', 'body' => 'نص', 'is_published' => true, 'published_at' => now()->subDay()]);

        $this->get($this->menuUrl('llms.txt'))->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('# EgHub', false)
            ->assertSee('](http://egmenu.test/features/qr-menu)', false)
            ->assertSee('](http://egmenu.test/pricing)', false)
            ->assertSee('](http://egmenu.test/services#menu_setup)', false)
            ->assertSee('[QR menu guide](http://egmenu.test/blog/qr-menu-guide)', false);
        $this->get($this->menuUrl('sitemap.xml'))->assertOk()->assertSee('http://egmenu.test/services</loc>', false);
    }

    public function test_a_module_page_and_the_services_page_carry_structured_data(): void
    {
        $this->get($this->menuUrl('features/qr-menu'))->assertOk()->assertSee('"@type":"BreadcrumbList"', false)
            ->assertSee('"item":"http://egmenu.test/features/qr-menu"', false);
        $this->get($this->menuUrl('services'))->assertOk()->assertSee('"@type":"Service"', false)->assertSee('"priceCurrency":"EGP"', false);
    }

    public function test_an_article_written_in_english_too_is_its_own_page(): void
    {
        Post::query()->create(['slug' => 'both', 'title' => 'مقال', 'title_en' => 'Article', 'body' => 'نص عربي', 'body_en' => 'English text', 'is_published' => true, 'published_at' => now()->subDay()]);
        Post::query()->create(['slug' => 'arabic-only', 'title' => 'مقال', 'body' => 'نص عربي', 'is_published' => true, 'published_at' => now()->subDay()]);

        $this->get($this->menuUrl('blog/both'))->assertOk()
            ->assertSee('<link rel="canonical" href="http://egmenu.test/blog/both">', false)
            ->assertSee('hreflang="en" href="http://egmenu.test/blog/both?lang=en"', false);
        $this->get($this->menuUrl('blog/both?lang=en'))->assertOk()->assertSee('English text')
            ->assertSee('<link rel="canonical" href="http://egmenu.test/blog/both?lang=en">', false);
        // Arabic only: one page, whatever the language of the site
        $this->get($this->menuUrl('blog/arabic-only?lang=en'))->assertOk()
            ->assertSee('<link rel="canonical" href="http://egmenu.test/blog/arabic-only">', false)->assertDontSee('hreflang="en"', false);
    }
}
