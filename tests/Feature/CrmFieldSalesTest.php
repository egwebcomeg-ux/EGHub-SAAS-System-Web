<?php

namespace Tests\Feature;

use App\Billing\Billing;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\PlatformSetting;
use App\Models\Prospect;
use App\Models\SalesTarget;
use App\Services\Crm\CallScript;
use App\Services\Crm\GooglePlacesSearch;
use App\Services\Crm\PlaceAutoImport;
use App\Services\Crm\PlaceImporter;
use App\Services\Crm\ProspectContacts;
use App\Services\Crm\TeamStats;
use App\Services\Crm\WhatsAppOffer;
use App\Services\DomainDns;
use App\Support\SalesPlan;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TenantTestCase;

/**
 * The field sales team: places without an account, the map and file imports, visits with a check-in and a report,
 * the link to the restaurant that signs up, the commission of its payments, the targets and who sees what.
 */
class CrmFieldSalesTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CallScript::installDefaults();
    }

    private function admin(string $role, string $name): PlatformAdmin
    {
        return PlatformAdmin::query()->create([
            'name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@egweb.test', 'password' => 'Secret-pass-123', 'role' => $role,
        ]);
    }

    private function place(array $attributes = []): Prospect
    {
        return Prospect::query()->create(['name' => 'مطعم الأصيل', 'category' => 'restaurant', 'city' => 'طنطا', 'governorate' => 'الغربية',
            'lat' => 30.7865, 'lng' => 31.0004, ...$attributes]);
    }

    public function test_a_sign_up_with_a_places_mobile_links_it_and_gives_the_lead_to_its_caller(): void
    {
        Notification::fake();
        $caller = $this->admin('sales', 'Mona Caller');
        $place = $this->place(['phone' => '01066666666', 'caller_id' => $caller->id, 'stage' => 'appointment']);

        $this->post($this->menuUrl('register'), [
            'name' => 'مطعم الأصيل', 'slug' => 'aseel', 'owner_name' => 'Hany', 'email' => 'hany@aseel.test', 'business_type' => 'restaurant',
            'phone' => '+20 106 666 6666', 'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123', 'terms' => '1',
        ])->assertRedirect();

        $place->refresh();
        $this->assertSame(['aseel', 'trial'], [$place->tenant_id, $place->stage]);
        $this->assertSame($caller->id, Lead::query()->where('tenant_id', 'aseel')->value('assigned_admin_id'));
        $this->assertTrue($place->events()->where('type', 'linked')->exists());
    }

    public function test_the_first_paid_invoice_wins_the_place_and_pays_the_closer_and_the_assist(): void
    {
        $caller = $this->admin('sales', 'Mona Caller');
        $field = $this->admin('field_sales', 'Omar Field');
        $tenant = $this->restaurant('aseel', 'free');
        $place = $this->place(['tenant_id' => $tenant->id, 'stage' => 'trial', 'caller_id' => $caller->id, 'field_id' => $field->id]);
        $place->appointments()->create(['set_by' => $caller->id, 'field_id' => $field->id, 'scheduled_at' => now()->subDay(),
            'status' => 'done', 'checked_in_at' => now()->subDay(), 'reported_at' => now()->subDay()]);

        $billing = app(Billing::class);
        $full = Plan::query()->where('code', 'full')->first();
        $first = $billing->invoiceForPlan($tenant, $full, 1);
        $billing->markPaid($first, 'manual', null, $first->total, 'k1');
        $second = $billing->invoiceForPlan($tenant->fresh(), $full, 1);
        $billing->markPaid($second, 'manual', null, $second->total, 'k2');

        $place->refresh();
        $this->assertSame(['won', $field->id, $caller->id], [$place->stage, $place->closer_id, $place->assist_id]);
        $stats = app(TeamStats::class);
        $month = local_at()->format('Y-m');
        $this->assertEqualsWithDelta(SalesPlan::closerCommission($first->total) + SalesPlan::retentionCommission($second->total), $stats->commission($field, $month), 0.01);
        $this->assertEqualsWithDelta(SalesPlan::assistCommission($first->total), $stats->commission($caller, $month), 0.01);
        // the floor and the ceiling of the closer's share
        $this->assertSame([75.0, 1500.0, 187.5], [SalesPlan::closerCommission(100), SalesPlan::closerCommission(50000), SalesPlan::closerCommission(1250)]);
    }

    public function test_a_field_rep_sees_only_his_own_places_and_never_the_sign_ups(): void
    {
        $omar = $this->admin('field_sales', 'Omar Field');
        $ali = $this->admin('field_sales', 'Ali Field');
        $mine = $this->place(['name' => 'Mine Grill', 'field_id' => $omar->id]);
        $his = $this->place(['name' => 'His Cafe', 'field_id' => $ali->id, 'phone' => '01011111111']);

        $this->actingAs($omar, 'admin');
        $this->get($this->adminUrl('/crm/prospects'))->assertOk()->assertSee('Mine Grill')->assertDontSee('His Cafe');
        $this->get($this->adminUrl("/crm/prospects/{$mine->id}"))->assertOk();
        $this->get($this->adminUrl("/crm/prospects/{$his->id}"))->assertNotFound();
        $this->post($this->adminUrl("/crm/prospects/{$his->id}"), ['name' => 'Taken', 'category' => 'cafe'])->assertNotFound();
        $this->post($this->adminUrl("/crm/prospects/{$mine->id}/calls"), ['channel' => 'call', 'outcome' => 'answered'])->assertForbidden();
        $this->get($this->adminUrl('/crm'))->assertRedirect(route('admin.crm.visits'));
        $this->get($this->adminUrl('/crm/team'))->assertForbidden();
        // a place he finds is his; a number another rep follows is not handed over
        $this->post($this->adminUrl('/crm/prospects'), ['name' => 'Street Bakery', 'category' => 'bakery', 'phone' => '01022222222'])->assertRedirect();
        $this->assertSame([$omar->id, 'field'], [Prospect::query()->where('name', 'Street Bakery')->value('field_id'), Prospect::query()->where('name', 'Street Bakery')->value('source')]);
        $this->post($this->adminUrl('/crm/prospects'), ['name' => 'Copy', 'category' => 'cafe', 'phone' => '01011111111'])->assertSessionHasErrors('phone');
    }

    public function test_the_map_import_reads_openstreetmap_scores_places_and_skips_known_ones(): void
    {
        $owner = $this->admin('owner', 'Owner');
        $this->place(['name' => 'Known', 'phone' => '01099999999']);
        Http::fake(['overpass-api.de/*' => Http::response(['elements' => [
            ['type' => 'node', 'id' => 1, 'lat' => 30.79, 'lon' => 31.0, 'tags' => ['amenity' => 'restaurant', 'name' => 'Kebab House', 'phone' => '+20 100 123 4567']],
            ['type' => 'way', 'id' => 2, 'center' => ['lat' => 30.791, 'lon' => 31.001], 'tags' => ['amenity' => 'cafe', 'name:ar' => 'كافيه النيل']],
            ['type' => 'node', 'id' => 3, 'lat' => 30.792, 'lon' => 31.002, 'tags' => ['shop' => 'pastry', 'name' => 'حلواني السلطان']],
            ['type' => 'node', 'id' => 4, 'lat' => 30.793, 'lon' => 31.003, 'tags' => ['amenity' => 'restaurant']],
            ['type' => 'node', 'id' => 5, 'lat' => 30.794, 'lon' => 31.004, 'tags' => ['amenity' => 'fast_food', 'name' => 'Same phone', 'phone' => '01099999999']],
        ]])]);

        $this->actingAs($owner, 'admin')->post($this->adminUrl('/crm/import/map'), ['preset' => 'tanta', 'categories' => ['restaurant', 'cafe', 'sweets', 'bakery']])
            ->assertRedirect()->assertSessionHas('ok');

        $kebab = Prospect::query()->where('external_ref', 'osm:node/1')->first();
        $this->assertSame(['restaurant', '01001234567', 'طنطا', 'map'], [$kebab->category, $kebab->phone, $kebab->city, $kebab->source]);
        $this->assertSame('cafe', Prospect::query()->where('external_ref', 'osm:way/2')->value('category'));
        $this->assertSame('sweets', Prospect::query()->where('external_ref', 'osm:node/3')->value('category'));
        $this->assertSame(4, Prospect::query()->count()); // Known + 3 new: nameless and duplicate phone skipped
        $this->assertGreaterThan(Prospect::query()->where('external_ref', 'osm:way/2')->value('score'), $kebab->score); // the phone counts
        Http::assertSent(fn ($request) => str_contains($request['data'], 'amenity') && str_contains($request->header('User-Agent')[0], 'EgHub'));

        $this->post($this->adminUrl('/crm/import/map'), ['preset' => 'tanta', 'categories' => ['restaurant', 'cafe', 'sweets']]);
        $this->assertSame(4, Prospect::query()->count());
    }

    public function test_the_google_import_keeps_food_places_cuts_a_full_box_and_skips_known_ones(): void
    {
        config(['services.google_places.key' => 'test-key']);
        $owner = $this->admin('owner', 'Owner');
        $this->place(['name' => 'Known', 'phone' => '01099999999']);
        $place = fn (string $id, array $types, array $extra = []) => ['id' => $id, 'displayName' => ['text' => "Place $id"], 'types' => $types,
            'location' => ['latitude' => 30.79, 'longitude' => 31.0], 'formattedAddress' => 'طنطا', ...$extra];
        $full = array_map(fn (int $i) => $place("full$i", ['restaurant']), range(1, 20));
        Http::fake(function ($request) use ($place, $full) {
            if ($request['textQuery'] === 'كافيهات') {
                return Http::response(['places' => [
                    $place('coffee', ['coffee_shop', 'food'], ['nationalPhoneNumber' => '0100 123 4567', 'websiteUri' => 'https://coffee.test/']),
                    $place('plain', ['point_of_interest', 'establishment']),
                    $place('pharmacy', ['pharmacy', 'establishment']),
                    $place('closed', ['cafe'], ['businessStatus' => 'CLOSED_PERMANENTLY']),
                    $place('same', ['cafe'], ['nationalPhoneNumber' => '01099999999']),
                ]]);
            }
            // the whole box fills Google's 60 places over three pages; each of its quarters is then small
            $rectangle = $request['locationRestriction']['rectangle'];
            $isWholeBox = $rectangle['low']['latitude'] === 30.755 && $rectangle['high']['latitude'] === 30.83 && $rectangle['low']['longitude'] === 30.955 && $rectangle['high']['longitude'] === 31.05;
            if (! $isWholeBox) {
                return Http::response(['places' => [$place('inner'.md5(json_encode($request['locationRestriction'])), ['restaurant'])]]);
            }

            return Http::response(['places' => $full, ...(($request['pageToken'] ?? '') === 'p2' ? [] : ['nextPageToken' => isset($request['pageToken']) ? 'p2' : 'p1'])]);
        });

        $this->actingAs($owner, 'admin')->post($this->adminUrl('/crm/import/google'), ['preset' => 'tanta', 'categories' => ['restaurant', 'cafe']])
            ->assertRedirect()->assertSessionHas('ok');

        $coffee = Prospect::query()->where('external_ref', 'google:coffee')->first();
        $this->assertSame(['cafe', '01001234567', 'طنطا', 'google'], [$coffee->category, $coffee->phone, $coffee->city, $coffee->source]);
        $this->assertSame('cafe', Prospect::query()->where('external_ref', 'google:plain')->value('category'));
        // the website comes with the search, so these places are not asked again one by one
        $this->assertSame(['https://coffee.test/', true], [$coffee->website, $coffee->website_checked_at !== null]);
        foreach (['pharmacy', 'closed', 'same'] as $skipped) {
            $this->assertFalse(Prospect::query()->where('external_ref', "google:$skipped")->exists());
        }
        $this->assertSame(4, Prospect::query()->where('external_ref', 'like', 'google:inner%')->count());
        Http::assertSent(fn ($request) => $request->hasHeader('X-Goog-Api-Key', 'test-key') && str_contains($request->header('X-Goog-FieldMask')[0], 'nationalPhoneNumber'));
        // 1 cafe page + 3 pages of the full box + 4 quarters
        $this->assertSame(8, GooglePlacesSearch::usedThisMonth());
    }

    public function test_the_daily_import_spends_an_even_share_a_day_and_goes_on_where_it_stopped(): void
    {
        $this->travelTo('2026-06-21 10:00:00');
        $place = fn (string $id) => ['id' => $id, 'displayName' => ['text' => "مكان $id"], 'types' => ['cafe'], 'nationalPhoneNumber' => ''];
        $calls = 0;
        Http::fake(['places.googleapis.com/*' => function () use (&$calls, $place) {
            $calls++;

            return Http::response(['places' => [$place("p$calls")]]);
        }]);
        $import = app(PlaceAutoImport::class);
        // no key: nothing is asked
        $this->assertNull($import->run());
        $this->assertSame(0, $calls);

        // 60 left of the month over its last 10 days: 6 requests a day. A search may need three, so one is not begun with
        // fewer left: four searches of one request each today
        config(['services.google_places.key' => 'test-key', 'services.google_places.monthly_limit' => 60, 'services.google_places.plain_monthly_limit' => 0]);
        $this->assertSame(6, PlaceAutoImport::today());
        $first = $import->run();
        $this->assertSame([4, 4], [$first['requests'], $first['added']]);
        $this->assertSame(4, GooglePlacesSearch::usedThisMonth());
        // three searches an area (restaurants, cafes, sweets): the first area done, the second begun, never Tanta first
        $status = PlaceAutoImport::status();
        $this->assertSame([1, 'زفتى'], [$status['done'], $status['area']]);
        $this->assertSame(0, Prospect::query()->where('city', 'طنطا')->count());
        $this->assertSame(['الغربية'], Prospect::query()->distinct()->pluck('governorate')->all());

        // the next day goes on from the search it stopped before, and no search is paid for twice
        $this->travelTo('2026-06-22 10:00:00');
        $this->assertSame(7, PlaceAutoImport::today());
        $this->assertSame(5, $import->run()['requests']);
        $this->assertSame(3, PlaceAutoImport::status()['done']);
        $this->assertSame(9, Prospect::query()->where('source', 'google')->count());

        // a month's limit already spent by hand leaves nothing for the day
        config(['services.google_places.monthly_limit' => 12]);
        $this->assertNull($import->run());
        $this->assertSame(9, $calls);
        // switched off
        config(['services.google_places.monthly_limit' => 600, 'services.google_places.auto_import' => false]);
        $this->assertNull($import->run());
    }

    public function test_the_daily_import_keeps_what_is_left_of_a_full_area_for_the_next_day(): void
    {
        $this->travelTo('2026-06-30 10:00:00');
        config(['services.google_places.key' => 'test-key', 'services.google_places.monthly_limit' => 4, 'services.google_places.plain_monthly_limit' => 0]);
        $n = 0;
        // every search fills Google's 60 places over three pages, so its box is cut in four
        Http::fake(['places.googleapis.com/*' => function () use (&$n) {
            $n++;
            $places = array_map(fn (int $i) => ['id' => "f$n-$i", 'displayName' => ['text' => "كافيه $n $i"], 'types' => ['cafe']], range(1, 20));

            return Http::response(['places' => $places] + ($n % 3 === 0 ? [] : ['nextPageToken' => 'more']));
        }]);
        $run = app(PlaceAutoImport::class)->run();
        // four requests left: one whole search of three pages, and not a fourth request for half a search
        $this->assertSame([3, 60], [$run['requests'], $run['added']]);
        $status = PlaceAutoImport::status();
        $this->assertSame([0, 'كفر الزيات'], [$status['done'], $status['area']]);
        $this->actingAs($this->admin('owner', 'Owner'), 'admin')->get($this->adminUrl('/crm/import'))->assertOk()->assertSee('data-auto-import', false);
    }

    public function test_the_daily_import_goes_on_with_the_cheaper_search_and_the_phone_is_asked_later(): void
    {
        $this->travelTo('2026-06-30 10:00:00');
        config(['services.google_places.key' => 'test-key', 'services.google_places.monthly_limit' => 5, 'services.google_places.plain_monthly_limit' => 5]);
        $masks = [];
        Http::fake([
            'places.googleapis.com/v1/places:searchText' => function ($request) use (&$masks) {
                $masks[] = $request->header('X-Goog-FieldMask')[0];
                $n = count($masks);
                $withPhone = str_contains(end($masks), 'nationalPhoneNumber');

                return Http::response(['places' => [['id' => "s$n", 'displayName' => ['text' => "كافيه $n"], 'types' => ['cafe']] + ($withPhone ? ['nationalPhoneNumber' => '0100123456'.$n] : [])]]);
            },
            'places.googleapis.com/v1/places/s4' => Http::response(['websiteUri' => 'https://cafe4.test/', 'nationalPhoneNumber' => '010 0999 8884']),
            'places.googleapis.com/v1/places/*' => Http::response([]),
        ]);

        $run = app(PlaceAutoImport::class)->run();

        // five requests of each kind, a search not begun with fewer than three left: one area of three searches each.
        // Three searches that bring the phone, then three that do not: Google bills the second kind as the cheaper search
        $this->assertSame([6, 6], [$run['requests'], $run['added']]);
        $this->assertSame([3, 3], [GooglePlacesSearch::usedThisMonth(), GooglePlacesSearch::plainUsedThisMonth()]);
        $this->assertSame([true, true, true, false, false, false], array_map(fn (string $mask) => str_contains($mask, 'nationalPhoneNumber') || str_contains($mask, 'websiteUri'), $masks));
        $this->assertSame(2, PlaceAutoImport::status()['done']);
        $plain = Prospect::query()->where('external_ref', 'google:s4')->firstOrFail();
        $this->assertSame([null, null], [$plain->phone, $plain->website_checked_at]);
        $this->assertNotNull(Prospect::query()->where('external_ref', 'google:s1')->value('website_checked_at'));

        // the daily contacts job asks for such a place's phone together with its website
        app(ProspectContacts::class)->run(10);
        $plain->refresh();
        $this->assertSame(['01009998884', 'https://cafe4.test/'], [$plain->phone, $plain->website]);
        $this->assertNotNull($plain->website_checked_at);
    }

    public function test_after_the_ready_made_areas_a_governorate_is_searched_whole_without_what_was_searched(): void
    {
        Sleep::fake();
        $this->travelTo('2026-06-30 10:00:00');
        config(['services.google_places.key' => 'test-key', 'services.google_places.monthly_limit' => 0, 'services.google_places.plain_monthly_limit' => 40]);
        // every ready-made area is done: the import is at the first governorate
        PlatformSetting::put('places_auto_import', json_encode(['area' => null, 'queue' => [], 'done' => array_keys(PlaceImporter::PRESETS), 'last' => null]));
        $boxes = [];
        $n = 0;
        Http::fake(['places.googleapis.com/*' => function ($request) use (&$boxes, &$n) {
            $box = $request->data()['locationRestriction']['rectangle'];
            $whole = $box['high']['latitude'] - $box['low']['latitude'] > 0.5;
            if (! isset($request->data()['pageToken'])) {
                $boxes[] = [$box['low']['latitude'], $box['low']['longitude'], $box['high']['latitude'], $box['high']['longitude']];
            }
            // the whole governorate fills a search (three pages of twenty); its quarters have one place each
            $places = array_map(fn () => ['id' => 'w'.(++$n), 'displayName' => ['text' => "مطعم $n"], 'types' => ['restaurant']], range(1, $whole ? 20 : 1));

            return Http::response(['places' => $places] + ($whole && $n % 60 !== 0 ? ['nextPageToken' => 'more'] : []));
        }]);

        app(PlaceAutoImport::class)->run();

        $this->assertSame('الغربية', Prospect::query()->where('external_ref', 'google:w1')->value('city'));
        $this->assertGreaterThan(count(PlaceImporter::PRESETS), PlaceAutoImport::status()['areas']);
        // the quarters of Gharbia were asked, but never a box that lies inside a ready-made area such as Tanta's
        $this->assertGreaterThan(3, count($boxes));
        [, , $s, $w, $north, $e] = PlaceImporter::PRESETS['tanta'];
        foreach ($boxes as [$lowLat, $lowLng, $highLat, $highLng]) {
            $this->assertFalse($lowLat >= $s && $lowLng >= $w && $highLat <= $north && $highLng <= $e);
        }
    }

    public function test_the_google_import_stops_at_the_monthly_limit_and_needs_a_key(): void
    {
        $owner = $this->admin('owner', 'Owner');
        Http::fake(['places.googleapis.com/*' => Http::response(['places' => [['id' => 'a', 'displayName' => ['text' => 'A'], 'types' => ['cafe']]], 'nextPageToken' => 'more'])]);
        $this->actingAs($owner, 'admin')->post($this->adminUrl('/crm/import/google'), ['preset' => 'tanta', 'categories' => ['cafe']])
            ->assertSessionHasErrors('map');
        Http::assertNothingSent();

        config(['services.google_places.key' => 'test-key', 'services.google_places.monthly_limit' => 2]);
        $this->post($this->adminUrl('/crm/import/google'), ['preset' => 'tanta', 'categories' => ['cafe']])->assertRedirect()->assertSessionHas('ok');

        Http::assertSentCount(2);
        $this->assertSame(2, GooglePlacesSearch::usedThisMonth());
        $this->assertTrue(Prospect::query()->where('external_ref', 'google:a')->exists()); // what it found is kept
    }

    public function test_the_import_page_and_google_import_stay_with_those_who_may_import(): void
    {
        config(['services.google_places.key' => 'test-key']);
        Http::fake();
        $this->actingAs($this->admin('field_sales', 'Omar Field'), 'admin')
            ->post($this->adminUrl('/crm/import/google'), ['preset' => 'tanta', 'categories' => ['cafe']])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_a_place_that_never_signed_up_is_not_told_it_did_and_one_that_signed_up_is(): void
    {
        $mona = $this->admin('sales', 'Mona Caller');
        $place = $this->place(['name' => 'كافيه الخريطة', 'phone' => '01066666666', 'source' => 'map', 'owner_name' => '']);

        $page = $this->actingAs($mona, 'admin')->get($this->adminUrl("/crm/prospects/{$place->id}"))->assertOk();
        $page->assertSee('كافيه الخريطة')->assertDontSee('حضرتك سجلت')->assertDontSee('لما سجلت')->assertDontSee('{full_price}', false)->assertDontSee('{trial_length}', false)->assertDontSee('{caller}', false);
        $page->assertDontSee('الأيام الباقية')->assertSee('نسخة تجريبية');
        $this->assertStringNotContainsString(rawurlencode('سجلت'), $page->viewData('whatsappUrl'));

        $tenant = $this->restaurant('aseel', 'free');
        $signedUp = $this->place(['name' => 'مطعم مسجل', 'phone' => '01055555555', 'tenant_id' => $tenant->id, 'stage' => 'trial']);
        $this->get($this->adminUrl("/crm/prospects/{$signedUp->id}"))->assertOk()->assertSee('حضرتك سجلت');
    }

    public function test_every_ready_area_is_a_box_one_import_accepts(): void
    {
        foreach (PlaceImporter::PRESETS as $key => [$name, $governorate, $s, $w, $n, $e]) {
            $this->assertTrue($n > $s && $e > $w && $n - $s <= PlaceImporter::MAX_SPAN && $e - $w <= PlaceImporter::MAX_SPAN, $key);
            $this->assertTrue($s > 22 && $n < 32 && $w > 24.5 && $e < 37, $key); // inside Egypt
        }
        $this->actingAs($this->admin('owner', 'Owner'), 'admin')->get($this->adminUrl('/crm/import'))->assertOk()->assertSee('ميت غمر')->assertSee('<optgroup', false);
    }

    public function test_the_whatsapp_offer_opens_on_the_senders_phone_is_logged_and_is_not_sent_twice(): void
    {
        config(['whatsapp.number' => '201289500020']);
        $mona = $this->admin('sales', 'Mona Caller');
        $place = $this->place(['name' => 'مطعم الأصيل', 'phone' => '01066666666']);

        $response = $this->actingAs($mona, 'admin')->post($this->adminUrl("/crm/prospects/{$place->id}/whatsapp-offer"));

        $url = $response->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://wa.me/201066666666?text=', $url);
        $text = rawurldecode($url);
        $this->assertStringContainsString('مطعم الأصيل', $text);
        $this->assertStringContainsString('Mona', $text);
        $this->assertStringContainsString('صورة المنيو', $text); // nobody saw its menu on the map: the offer asks for a photo
        $this->assertStringNotContainsString('http', substr($text, strlen('https://wa.me/'))); // a first message carries no link
        $place->refresh();
        $this->assertSame(['contacted', $mona->id], [$place->stage, $place->caller_id]);
        $this->assertTrue($place->next_follow_up_at->isFuture());
        $this->assertSame(1, $place->events()->where('type', 'whatsapp')->count());

        $this->post($this->adminUrl("/crm/prospects/{$place->id}/whatsapp-offer"))->assertSessionHasErrors('offer');
        $this->assertSame(1, $place->events()->where('type', 'whatsapp')->count());
    }

    public function test_a_place_with_menu_photos_on_the_map_is_asked_for_a_yes_and_the_others_for_a_photo(): void
    {
        $mona = $this->admin('sales', 'Mona Caller');
        $offer = app(WhatsAppOffer::class);
        $place = $this->place(['name' => 'مطعم الأصيل', 'phone' => '01066666666', 'external_ref' => 'google:abc123']);
        $next = $this->place(['name' => 'كافيه النيل', 'phone' => '01055555555']);

        $page = $this->actingAs($mona, 'admin')->get($this->adminUrl("/crm/prospects/{$place->id}"))->assertOk();
        $page->assertSee('query_place_id=abc123', false);
        $this->assertStringContainsString('ابعتلي صورة المنيو', $offer->text($place, $mona));
        $this->assertNotSame($offer->text($place, $mona), str_replace($next->name, $place->name, $offer->text($next, $mona))); // two wordings, not one text for all

        $this->post($this->adminUrl("/crm/prospects/{$place->id}/menu"), ['has_menu' => '1'])->assertRedirect();

        $text = $offer->text($place->refresh(), $mona);
        $this->assertTrue($place->has_menu);
        $this->assertStringContainsString('جوجل', $text);
        $this->assertStringNotContainsString('ابعتلي صورة المنيو', $text);
        $this->assertStringContainsString('مش هبعت تاني', $text);

        $this->actingAs($this->admin('field_sales', 'Omar Field'), 'admin')
            ->post($this->adminUrl("/crm/prospects/{$place->id}/menu"), ['has_menu' => '0'])->assertForbidden();
        $this->assertTrue($place->refresh()->has_menu);
    }

    public function test_old_google_places_get_their_website_and_an_email_is_read_only_from_a_site_of_their_own(): void
    {
        config(['services.google_places.key' => 'test-key', 'services.google_places.details_monthly_limit' => 2]);
        $this->mock(DomainDns::class, fn ($dns) => $dns->shouldReceive('resolve')->andReturnUsing(fn (string $host) => $host === 'inside.test' ? '10.0.0.5' : '93.184.216.34'));
        $noPhone = $this->place(['name' => 'No phone', 'external_ref' => 'google:nophone']);
        $withPhone = $this->place(['name' => 'With phone', 'phone' => '01066666666', 'external_ref' => 'google:withphone']);
        $third = $this->place(['name' => 'Third', 'phone' => '01055555555', 'external_ref' => 'google:third']);
        $page = $this->place(['name' => 'Page only', 'phone' => '01044444444', 'website' => 'https://www.facebook.com/pageonly']);
        $inside = $this->place(['name' => 'Inside', 'phone' => '01033333333', 'website' => 'http://inside.test/']);
        $lost = $this->place(['name' => 'Lost', 'stage' => 'lost', 'external_ref' => 'google:lost']);
        Http::fake([
            'places.googleapis.com/v1/places/nophone' => Http::response(['websiteUri' => 'http://grill.test/']),
            'places.googleapis.com/v1/places/withphone' => Http::response([]),
            'https://www.grill.test/contact-us' => Http::response('<a href="mailto:Info@Grill.test?subject=hi">mail us</a>'),
            'https://www.grill.test/' => Http::response('<img src="logo@2x.png"><a href="/contact-us">Contact</a>'),
            'http://grill.test/' => Http::response('', 301, ['Location' => 'https://www.grill.test/']),
        ]);

        $done = app(ProspectContacts::class)->run(10);

        $this->assertSame(['asked' => 2, 'websites' => 1, 'read' => 3, 'emails' => 1], $done); // the third waits: this month's limit is 2
        $this->assertSame(['http://grill.test/', 'info@grill.test'], [$noPhone->refresh()->website, $noPhone->email]);
        $this->assertSame([null, true], [$withPhone->refresh()->website, $withPhone->website_checked_at !== null]);
        $this->assertNull($third->refresh()->website_checked_at);
        $this->assertSame([null, null], [$page->refresh()->email, $inside->refresh()->email]);
        $this->assertNull($lost->refresh()->website_checked_at);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'facebook.com') || str_contains($request->url(), 'inside.test') || str_contains($request->url(), 'places/lost'));
        $this->assertSame(2, GooglePlacesSearch::detailsUsedThisMonth());

        $this->assertSame(['asked' => 0, 'websites' => 0, 'read' => 0, 'emails' => 0], app(ProspectContacts::class)->run(10)); // nothing is asked or read twice
    }

    public function test_the_whatsapp_offer_stops_at_the_daily_limit_and_stays_with_the_callers(): void
    {
        config(['whatsapp.number' => '201289500020']);
        $mona = $this->admin('sales', 'Mona Caller');
        $done = $this->place(['name' => 'Done', 'phone' => '01055555555']);
        foreach (range(1, WhatsAppOffer::DAILY_LIMIT) as $i) {
            $done->events()->create(['type' => 'whatsapp', 'admin_id' => $mona->id, 'outcome' => 'sent', 'meta' => ['offer' => true]]);
        }
        $place = $this->place(['name' => 'Next', 'phone' => '01066666666']);

        $this->actingAs($mona, 'admin')->post($this->adminUrl("/crm/prospects/{$place->id}/whatsapp-offer"))->assertSessionHasErrors('offer');
        $this->assertSame('new', $place->refresh()->stage);

        $this->actingAs($this->admin('field_sales', 'Omar Field'), 'admin')
            ->post($this->adminUrl("/crm/prospects/{$place->id}/whatsapp-offer"))->assertForbidden();

        $lost = $this->place(['name' => 'Lost', 'phone' => '01077777777', 'stage' => 'lost']);
        $this->actingAs($mona, 'admin')->post($this->adminUrl("/crm/prospects/{$lost->id}/whatsapp-offer"))->assertStatus(422);
    }

    public function test_a_csv_from_google_maps_is_imported_with_its_kinds(): void
    {
        $caller = $this->admin('sales', 'Mona Caller');
        $csv = "title,phoneNumber,latitude,longitude,category\nفرن الحاج,01033333333,30.78,31.0,مخبز\nSweet Corner,,30.77,31.01,Dessert shop\nفرن الحاج,01033333333,30.78,31.0,مخبز\n,0100,1,1,x\n";

        $this->actingAs($caller, 'admin')->post($this->adminUrl('/crm/import/csv'), ['file' => UploadedFile::fake()->createWithContent('places.csv', $csv), 'city' => 'طنطا'])
            ->assertRedirect()->assertSessionHas('ok');

        $this->assertSame(['bakery', 'sweets'], Prospect::query()->orderBy('id')->pluck('category')->all());
        $this->assertSame('01033333333', Prospect::query()->where('name', 'فرن الحاج')->value('phone'));
    }

    public function test_a_booked_visit_is_checked_in_and_reported_from_the_phone(): void
    {
        Storage::fake('local');
        $caller = $this->admin('sales', 'Mona Caller');
        $field = $this->admin('field_sales', 'Omar Field');
        $place = $this->place(['phone' => '01044444444']);

        $this->actingAs($caller, 'admin')->post($this->adminUrl("/crm/prospects/{$place->id}/book"), [
            'field_id' => $field->id, 'scheduled_at' => local_at()->addHours(2)->format('Y-m-d\TH:i'),
        ])->assertSessionHasNoErrors();
        $appointment = Appointment::query()->firstOrFail();
        $this->assertSame(['appointment', $field->id], [$place->fresh()->stage, $place->fresh()->field_id]);

        $this->actingAs($field, 'admin');
        $this->get($this->adminUrl('/crm/visits'))->assertOk()->assertSee($place->name);
        // about 550 m north of the pin
        $this->post($this->adminUrl("/crm/visits/{$appointment->id}/check-in"), ['lat' => 30.7915, 'lng' => 31.0004])->assertRedirect();
        $this->assertEqualsWithDelta(556, $appointment->fresh()->check_in_distance, 10);
        $this->assertFalse($appointment->fresh()->checkedInNear());

        $this->post($this->adminUrl("/crm/visits/{$appointment->id}/report"), [
            'outcome' => 'interested', 'answers' => ['branches' => '2', 'delivery' => 'yes', 'current_system' => 'ورق'], 'next_step' => 'نبعت العرض',
            'photos' => [UploadedFile::fake()->image('menu.jpg')],
        ])->assertRedirect(route('admin.crm.visits'));

        $appointment->refresh();
        $place->refresh();
        $this->assertSame(['done', 'interested'], [$appointment->status, $appointment->outcome]);
        Storage::disk('local')->assertExists($appointment->photos[0]);
        $this->assertSame(['visited', 2, true, 'ورق'], [$place->stage, $place->branches, $place->has_delivery, $place->current_system]);
        $this->get($this->adminUrl("/crm/appointments/{$appointment->id}/photos/0"))->assertOk();
        // another rep cannot report it or see its photo
        $this->actingAs($this->admin('field_sales', 'Ali Field'), 'admin')
            ->get($this->adminUrl("/crm/appointments/{$appointment->id}/photos/0"))->assertNotFound();
    }

    public function test_targets_progress_and_the_pay_estimate_follow_what_was_logged(): void
    {
        $owner = $this->admin('owner', 'Owner');
        $caller = $this->admin('sales', 'Mona Caller');
        $field = $this->admin('field_sales', 'Omar Field');
        $place = $this->place();
        foreach (['done', 'scheduled'] as $status) {
            $place->appointments()->create(['set_by' => $caller->id, 'field_id' => $field->id, 'scheduled_at' => now(), 'status' => $status,
                'reported_at' => $status === 'done' ? now() : null]);
        }
        $month = local_at()->format('Y-m');

        $card = app(TeamStats::class)->card($caller, $month);
        $this->assertSame(40, $card['targets']['appointments']); // the first month of the ramp
        $this->assertSame(5, $card['progress']['appointments']); // 2 of 40
        $this->assertContains(SalesPlan::number('per_visited_appointment'), array_column($card['pay']['lines'], 1));
        $this->assertSame(SalesPlan::number('base.caller') + SalesPlan::number('per_visited_appointment') + SalesPlan::number('phone.caller'), $card['pay']['total']);
        $fieldCard = app(TeamStats::class)->card($field, $month);
        $this->assertSame(1, $fieldCard['month']['visits']);
        $this->assertContains((float) SalesPlan::number('allowance.tanta'), array_column($fieldCard['pay']['lines'], 1));

        $this->actingAs($owner, 'admin')->post($this->adminUrl("/crm/team/{$caller->id}/targets"), [
            'month' => $month, 'calls_per_day' => 40, 'appointments' => 2, 'visits' => 0, 'places' => 0, 'trials' => 5, 'paid' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, SalesTarget::query()->count());
        $card = app(TeamStats::class)->card($caller, $month);
        $this->assertSame(100, $card['progress']['appointments']);
        $this->get($this->adminUrl('/crm/team'))->assertOk()->assertSee('Mona Caller')->assertSee('Omar Field');

        // the owner changes the pay plan; the playbook prints the new number
        $this->post($this->adminUrl('/crm/team/plan'), collect(SalesPlan::EDITABLE)->keys()
            ->mapWithKeys(fn ($path) => [str_replace('.', '__', $path) => data_get(SalesPlan::DEFAULTS, $path)])->put('base__caller', 2750)->all())
            ->assertSessionHasNoErrors();
        $this->assertSame(2750.0, SalesPlan::number('base.caller'));
        $this->get($this->adminUrl('/crm/playbook'))->assertOk()->assertSee('2,750')->assertSee('خطة فريق المبيعات');
    }

    public function test_many_places_are_given_out_only_by_who_runs_the_team_and_it_is_logged(): void
    {
        $caller = $this->admin('sales', 'Mona Caller');
        $places = [$this->place()->id, $this->place(['name' => 'كافيه النيل'])->id];

        $this->actingAs($caller, 'admin')->get($this->adminUrl('/crm/prospects'))->assertOk()->assertDontSee('data-bulk-assign', false);
        $this->post($this->adminUrl('/crm/prospects/assign'), ['ids' => $places, 'caller_id' => $caller->id])->assertForbidden();
        $this->assertSame(0, Prospect::query()->whereNotNull('caller_id')->count());

        $manager = $this->admin('manager', 'Hala Manager');
        $this->actingAs($manager, 'admin')->get($this->adminUrl('/crm/prospects'))->assertOk()->assertSee('data-bulk-assign', false);
        $this->post($this->adminUrl('/crm/prospects/assign'), ['ids' => $places, 'caller_id' => $caller->id])->assertSessionHasNoErrors();
        $this->assertSame(2, Prospect::query()->where('caller_id', $caller->id)->count());
        $this->assertDatabaseHas('platform_audit_logs', ['admin_id' => $manager->id, 'action' => 'crm.places_assigned', 'subject' => '2']);
    }
}
