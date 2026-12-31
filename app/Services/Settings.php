<?php

namespace App\Services;

use App\Models\TenantSetting;

/**
 * Key/value settings of the current restaurant with their defaults. Read once per request and memoised per tenant.
 */
final class Settings
{
    public const DEFAULTS = [
        // brand
        'brand_name' => '',
        'brand_name_en' => '',
        'tagline' => '',
        'tagline_en' => '',
        'logo' => '',
        'cover' => '',
        'currency' => 'ج.م',
        'currency_en' => 'EGP',
        // look
        'color_primary' => '#F26522',
        'color_secondary' => '#0A2540',
        'color_bg' => '#FFFFFF',
        'font' => 'Cairo',
        'menu_theme' => 'classic',
        'business_type' => 'cafe',          // cafe | restaurant | both | pastry | shop (App\Support\BusinessType)
        'default_locale' => 'ar',
        'english_enabled' => '1',
        // the guest menu shows the other language (ar <-> en) under each name, smaller (App\Support\MenuBilingual)
        'menu_bilingual' => '0',
        // contact
        'phone' => '',
        'whatsapp' => '',
        'show_platform_badge' => '0', // the EgHub team keeps «Powered by EgHub» on a plan that hides it (partners)
        'instagram' => '',
        'facebook' => '',
        'tiktok' => '',
        'google_review_url' => '',
        // showing up in search: profile page eghub.app/{slug}/about and the directory eghub.app/restaurants
        'city' => '',                       // App\Support\Cities slug
        'area' => '',                       // free text, e.g. المعادي
        'cuisine' => '',                    // App\Support\Cuisines keys, comma-separated
        'short_description' => '',
        'short_description_en' => '',
        'listed_in_directory' => '1',
        // what the table and storefront QR open: the menu, or the links page eghub.app/{slug}/links
        'qr_target' => 'menu',
        // printed table QR cards / stands (App\Support\StandStyles): material look, print layout, optional lines (JSON)
        'stand_style' => 'white',           // white | navy | wood | frosted
        'stand_layout' => 'classic',        // classic (9 small cards per A4) | a6 (one per page) | a4 (four A6 per A4)
        'stand_options' => '',              // json {accent, waiter, payment, wifi_name, wifi_password, url}
        // ad tracking pixels on the public menu pages (feature offers|full_branding, App\Services\Marketing\TrackingPixels)
        'meta_pixel_id' => '',
        'ga4_measurement_id' => '',
        'tiktok_pixel_id' => '',
        // Meta Conversions API (App\Services\Marketing\MetaConversions): the token is stored encrypted
        'meta_capi_token' => '',
        'meta_test_event_code' => '',
        'meta_capi_status' => '',
        // ordering
        'ordering_enabled' => '1',
        'group_orders_enabled' => '1',           // friends add their lines to one online order (App\Models\GroupOrder)
        'whatsapp_ordering' => '0',
        // the guest sends the placed order to the restaurant's WhatsApp themselves (App\Services\Orders\WhatsAppOrderLink)
        'order_whatsapp_handoff' => '0',
        // no "حسابي" on this restaurant's menu: orders only, handed to its WhatsApp (GuestAccount::hidden)
        'guest_account_hidden' => '0',
        // email (free) | whatsapp (from the EgHub number, one credit per code): the guest's sign-in code (PhoneCodeSignIn)
        'guest_code_channel' => 'email',
        // online ordering from the menu link (plan feature online_ordering)
        'online_takeaway' => '1',
        'online_delivery' => '0',
        'delivery_zone_mode' => 'manual',   // manual (main area → sub-areas/streets, fees typed) | map (areas drawn on the map)
        'online_prep_minutes' => '20',
        'online_auto_cancel_minutes' => '0',  // 0 = off; else online orders nobody accepted in N minutes are cancelled (eghub:auto-cancel)
        // off | delivery | all: online orders (no table) only from a guest signed in with a mobile they proved (a code)
        'online_verify_phone' => 'off',
        // how orders move with the screens in use (App\Services\Orders\OrderFlow): a paid counter sale is done at once
        // or goes through the kitchen (auto | counter | kitchen); paid "ready" orders close after N minutes (0 = never)
        'order_flow' => 'auto',
        'order_auto_serve_minutes' => '60',
        'kitchen_seen_at' => '',
        // the guest pager (plan feature pager, App\Services\Orders\Pager): call the guest's phone by itself when the order
        // turns ready, and close the pager station's tickets nobody closed after this many hours
        'pager_auto_call' => '1',
        'pager_expire_hours' => '4',
        // busy mode (orders board): until this moment online/takeaway/delivery ordering is paused; table orders go on
        'busy_until' => '',                   // ISO datetime or empty
        'busy_message' => '',
        // the hall (App\Support\DineIn): order (send from the table) | list (show the waiter) | off; empty = order with
        // table ordering in the plan and ordering on, else list
        'dine_in_mode' => '',
        'dine_in_show_prices' => '',          // '' = shown in an order, hidden on a list; '1' | '0' when the owner chose
        'dine_in_notice' => '',
        'dine_in_hide_total' => '0',          // '1' = inside the place the guest sees item prices but no bill total (takeaway/delivery keep it)               // text on the hall list; empty = the default sentence
        // general menu link: "how will you order?" screen when the hall and takeaway/delivery are both offered
        'order_type_prompt' => '1',
        // branded splash on the first open per session (App\Support\MenuIntro): off | logo | full
        'menu_intro' => 'logo',
        'menu_intro_repeat' => 'always',  // always (every time the menu is opened) | session (once per browser session)
        // colours of the intro screen: auto (light when the page is light and the logo bare) | brand | light
        'intro_background' => 'auto',
        // the guest menu header: auto (light when the logo has no white tile on a light page) | brand | light
        'header_background' => 'auto',
        // the place's name and tagline next to the logo in the menu header: auto (only when there is no logo, which
        // usually carries the name already) | always | never
        'header_show_name' => 'auto',
        // the "mascot" intro pieces (App\Services\BrandAssets): character, optional speed lines, slogan, pattern tile
        'intro_mascot' => '',
        'intro_mascot_speed' => '',
        'intro_slogan' => '',
        'intro_pattern' => '',
        // the guest menu header: the brand pattern and the character peeking at the start side ('1' on)
        'menu_header_brand' => '0',
        // behind the logo on the guest pages: auto (no tile on dark templates, white on light ones) | white | none
        'logo_background' => 'auto',
        // items without a photo show a themed placeholder tile (icon from the category) instead of nothing
        'item_placeholder' => '1',
        // the printed menu's last chosen template (text | photos | cards), opened again next time
        'print_template' => 'text',
        // the printed menu's last chosen paper: light (white) | dark (the brand's dark colour)
        'print_theme' => 'light',
        // item layout apart from the theme colors (App\Support\MenuLayouts): auto (the theme's own) | list | grid | cards | text
        'menu_layout' => 'auto',
        // tapping an item: simple (the bottom sheet) | pro (a full item page with its own link; plan feature menu_themes)
        'menu_display' => 'simple',
        // the category row of the menu: chips (rounded text buttons, the default for every restaurant) | circles
        // (a round photo or icon per category with its name under it)
        'menu_category_style' => 'chips',
        // "الأكثر طلباً" on top of the menu from real sales of the branch (App\Services\Menu\BestSellers); '0' = off
        'menu_best_sellers' => '1',
        // badges shown as quick filter chips on the menu (App\Support\ItemBadges): JSON list of keys, empty = off
        'menu_badge_filters' => '',
        // the banner strip plays as a slideshow (2+ banners); the ticker then stands still (App\Support\MenuTicker)
        'banner_autoplay' => '1',
        // the owner's own ticker lines under the menu header: JSON [{text, text_en, link: "item:12"|"category:3"|""}], up to 5
        'menu_ticker_lines' => '',
        // cart goal of the public menu (feature offers, App\Services\Orders\CartGoal): "add X more and get Y free"
        'cart_goal_enabled' => '0',
        'cart_goal_amount' => '0',            // threshold on the order's food, in the restaurant's currency
        'cart_goal_reward' => 'item',         // item (free item) | percent | amount (off the order)
        'cart_goal_item' => '',               // menu item id given free
        'cart_goal_value' => '0',             // percent or amount off
        'cart_goal_label' => '',              // empty = generated ("Order for 200 EGP and get a croissant free")
        'cart_goal_with_coupon' => '0',       // '1' = also given when the guest uses a coupon
        'service_percent' => '0',
        'tax_percent' => '0',
        // POS offline mode: hours a device may keep selling without internet before it must sync (App\Services\Orders\Terminals)
        'pos_offline_hours' => '12',
        // '1' = a waiter's POS order must be paid as it is sent, nothing reaches the kitchen unpaid (App\Services\Orders\WaiterCash)
        'pos_waiter_pay_first' => '0',
        // '1' = blind count: a cashier closes the shift without seeing the expected cash, only managers see it (App\Services\Orders\ShiftService::blindFor)
        'shift_blind_count' => '0',
        // '1' = no POS order without the customer's mobile (found or saved with the order; Dashboard\PosController)
        'pos_require_phone' => '0',
        // percent added to what is paid by mobile wallet at the POS, the call center and the door (App\Services\Orders\OrderService::walletFee)
        'wallet_fee_percent' => '1',
        // printing from the EgHub cashier app (App\Services\Printing\PrintJobs); the browser print stays as it is
        'pos_print_receipt_auto' => '1',      // '1' = the receipt prints by itself once an order is paid at the POS ('0' = off)
        'pos_print_kitchen_auto' => '1',      // '1' = a kitchen ticket per station prints as soon as an order arrives ('0' = off)
        'pos_print_kitchen_from' => '',       // comma list of PrintJobs::KITCHEN_FROM keys the kitchen auto-print takes; '' = every order
        'pos_print_kitchen_since' => '',      // ISO time the kitchen auto-print started (older orders never print); stamped by the first queue read
        'pos_print_copies' => '1',            // receipt copies
        'pos_print_kitchen_copies' => '1',    // copies of each kitchen ticket
        'pos_print_open_drawer' => '1',       // '1' = the cash drawer opens with the receipt of a cash payment
        'pos_print_logo' => '0',              // '1' = the logo on top of the receipt (as a picture)
        // AI menu import with the restaurant's own key (ai_key is encrypted, see AiProviders)
        'ai_provider' => '',
        'ai_model' => '',
        'ai_key' => '',
        // WhatsApp messages to guests (feature whatsapp_notifications; each message costs one credit)
        'wa_order_received' => '0',
        'wa_order_ready' => '0',
        'wa_order_on_way' => '0',
        'wa_reservation_confirmed' => '0',
        'wa_loyalty_reward' => '0',
        'wa_order_to_staff' => '0',         // new table/online/kiosk orders also go to the branch's own WhatsApp number
        'wa_driver_assigned' => '0',        // a delivery order given to a driver: a WhatsApp to the driver's own number
        // cash-on-delivery delivery orders from the menu link ask the guest to confirm (App\Services\Orders\OrderConfirmation);
        // a badge only, the kitchen never waits. After the minutes without an answer the order shows "no reply".
        'wa_order_confirm' => '0',
        'wa_order_confirm_minutes' => '10',
        'wa_sender_name' => '',
        // cashback (feature cashback): this share of every counted order goes back to the guest's wallet balance
        'cashback_percent' => '0',
        'cashback_min_order' => '0',
        'cashback_expire_days' => '0',      // 0 = cashback never expires; else unspent cashback is taken back after N days
        // «سجّل وخد …»: the gift on a guest's first online order (App\Services\Marketing\WelcomeReward)
        'welcome_reward_enabled' => '0',
        'welcome_reward_type' => 'percent', // percent | amount | points
        'welcome_reward_value' => '10',
        // «العب واكسب» (App\Services\Marketing\Games): the game on /play, how often a guest gets a prize round, how long
        // a won voucher is good for, and what the first of the week's board is promised (handed over by the restaurant)
        'game_enabled' => '0',
        'game_kind' => 'invade',      // invade | run | catch
        'game_items' => '',           // what is collected in the game: keys of Games::ITEMS joined by commas, '' = by the kind of business
        'game_item_id' => '',         // the menu item (menu_items.id) the game's page puts forward, '' = none
        'game_month_prize_id' => '',  // the prize (game_prizes.id) for the highest score of each month, '' = none
        'game_month_days' => '3',     // how many days the month's voucher is good for
        'game_week_prize_id' => '',   // the same for the first of each week (Saturday to Friday), given by itself
        'game_week_days' => '3',
        'game_day_prize_id' => '',    // the same for the highest score of each day
        'game_day_days' => '3',
        'game_every_days' => '7',     // 1 | 7 | 30
        'game_voucher_days' => '14',
        'game_top_prize' => '',
        // the prize of whoever completes every level of the game (a game with levels), and the shop's own website
        'game_finish_prize_id' => '',
        'game_site_url' => '',
        // «اعزم صاحبك»: the gift for a friend's first online order and for the guest who invited (App\Services\Marketing\Referrals)
        'referral_enabled' => '0',
        'referral_type' => 'percent', // percent | amount
        'referral_value' => '10',
        // extra menu languages (feature extra_languages): JSON list of App\Support\MenuLocales codes
        'menu_locales' => '[]',
        // progress of the AI translation of the whole menu (App\Jobs\TranslateMenu), JSON
        'menu_translation_status' => '',
        // owners get the week's numbers by email on Monday morning (feature advanced_reports)
        'weekly_report_email' => '0',
        // the manager's morning digest of yesterday (App\Services\Reports\DailyDigest): on unless turned off
        'daily_digest' => '1',
        'daily_digest_sent_for' => '',
        'weekly_report_sent_for' => '', // Monday of the last week emailed, so a second run the same day sends nothing
        // table reservations (plan feature reservations, App\Services\Reservations\ReservationService)
        'reservations_enabled' => '0',
        'waitlist_enabled' => '1',               // the waiting list at the door: guests put their own name down (Reservations\Waitlist)
        'reservation_auto_confirm' => '0',
        'reservation_slot_minutes' => '30',
        'reservation_duration_minutes' => '90',  // how long a table is held; overlapping bookings share the seats
        'reservation_max_party' => '12',
        'reservation_lead_hours' => '1',
        'reservation_horizon_days' => '30',
        'reservation_hours' => '',               // json {0..6 (Sunday = 0): {open, close}}; empty = the branch working hours
        'reservation_seats' => '',               // json {branch id: seats per slot}; missing = 20
        // security: the owner can require two-factor authentication of every staff member (App\Services\Auth\TwoFactor)
        'require_2fa' => '0',
        // onboarding checklist on the dashboard home (App\Services\Onboarding)
        'qr_printed_at' => '',                   // set when the QR cards print page is opened
        'ordering_decided' => '0',               // the settings form was saved at least once (ordering on/off chosen)
        'onboarding' => '',                      // json {skipped: [step keys], dismissed: bool}
        // "what will you use?" (App\Services\ModuleChoice): json list of App\Support\SiteModules slugs; '' = not picked
        'modules' => '',
        // sample rows EgWeb filled in for a prospect (App\Services\DemoContent): json {kind: [ids]}; '' = none
        'demo_content' => '',
        // the owner's welcome page (App\Services\WelcomeKit): json {user, nonce, expires_at}; a new kit changes the nonce
        'welcome_kit' => '',
        // inventory pack: menu items whose ingredient cost is above this % of their price are flagged (Recipes & cost)
        'food_cost_target' => '35',
        // inventory pack: a sale may take an ingredient below zero (the count sheet corrects it); '0' refuses the order
        'stock_allow_negative' => '1',
        // kitchen display: a ticket turns amber, then red, after these minutes (Dashboard\KitchenController)
        'kitchen_warn_minutes' => '10',
        'kitchen_late_minutes' => '20',
    ];

    /** @var array<string,array<string,string>> */
    private static array $memo = [];

    public static function get(string $key, ?string $default = null): string
    {
        return self::all()[$key] ?? $default ?? (self::DEFAULTS[$key] ?? '');
    }

    /** @return array<string,string> */
    public static function all(): array
    {
        // never without a restaurant: the rows of every restaurant would be read as one (the scope is silent then)
        $id = (string) (tenant() ?? throw new \LogicException('No tenant'))->getTenantKey();

        return self::$memo[$id] ??= array_merge(self::DEFAULTS,
            TenantSetting::query()->pluck('value', 'key')->map(fn ($v) => (string) $v)->all());
    }

    /**
     * Keys no public page reads: writing them never purges the restaurant's cached pages (the kitchen screen stamps
     * kitchen_seen_at every hour, the digests mark the day they went out, the print page remembers its template).
     */
    public const INTERNAL_KEYS = ['kitchen_seen_at', 'daily_digest_sent_for', 'weekly_report_sent_for', 'welcome_kit',
        'print_template', 'print_theme', 'menu_translation_status', 'onboarding', 'qr_printed_at', 'demo_content', 'ordering_decided'];

    /** @param array<string,string|null> $values */
    public static function put(array $values): void
    {
        $write = function () use ($values): void {
            foreach ($values as $key => $value) {
                TenantSetting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
            }
        };
        array_diff(array_keys($values), self::INTERNAL_KEYS) === [] ? app(PageCache::class)->muted($write) : $write();
        self::flush();
    }

    public static function flush(): void
    {
        self::$memo = [];
    }
}
