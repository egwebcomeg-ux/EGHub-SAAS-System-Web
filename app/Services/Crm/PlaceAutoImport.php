<?php

namespace App\Services\Crm;

use App\Models\PlatformSetting;
use Illuminate\Support\Sleep;

/**
 * The daily import (eghub:import-places): restaurants, cafes and sweets shops from Google Maps, one ready-made area of
 * PlaceImporter::PRESETS after another, the governorate the team works first and the two cities it already has last.
 * Each day spends an even share of what is left of the month's limits of requests (config services.google_places), so
 * a month is never overspent whatever a person imports by hand, and what an area still has to be searched is kept
 * for the next day. There are two limits because Google has two prices: the search that brings a phone number, and a
 * cheaper one without it that Google gives five times as many of free; a place the cheaper one brought gets its
 * phone and website later, one place at a time (App\Services\Crm\ProspectContacts).
 *
 * After the ready-made areas come the governorates whole (WIDE), so the towns and villages between the cities are
 * found too: an empty stretch of a governorate costs a request or two, a full one is cut into quarters as always, and
 * a quarter that lies inside a ready-made area is left out, since that was searched already. A place found this way
 * has its governorate for a city. When every area is done it stops; a new area starts it again.
 */
final class PlaceAutoImport
{
    public const CATEGORIES = ['restaurant', 'cafe', 'sweets'];

    private const STATE_KEY = 'places_auto_import';

    /** Imported by hand before the daily import existed: searched again only when everything else is done. */
    private const LAST = ['tanta', 'mahalla'];

    /**
     * The governorates, the part of each where people live: key => [name, governorate, south, west, north, east].
     * Searched after every ready-made area, the Delta first.
     */
    public const WIDE = [
        'wide_gharbia' => ['الغربية', 'الغربية', 30.55, 30.75, 31.15, 31.30],
        'wide_menoufia' => ['المنوفية', 'المنوفية', 30.15, 30.45, 30.75, 31.25],
        'wide_kafr_sheikh' => ['كفر الشيخ', 'كفر الشيخ', 31.00, 30.30, 31.62, 31.30],
        'wide_dakahlia' => ['الدقهلية', 'الدقهلية', 30.60, 31.20, 31.55, 32.10],
        'wide_beheira' => ['البحيرة', 'البحيرة', 30.40, 29.90, 31.50, 30.85],
        'wide_qalyubia' => ['القليوبية', 'القليوبية', 30.10, 31.00, 30.62, 31.50],
        'wide_sharqia' => ['الشرقية', 'الشرقية', 30.20, 31.25, 31.05, 32.15],
        'wide_damietta' => ['دمياط', 'دمياط', 31.20, 31.55, 31.55, 32.00],
        'wide_cairo' => ['القاهرة', 'القاهرة', 29.75, 31.20, 30.20, 31.90],
        'wide_giza' => ['الجيزة', 'الجيزة', 29.20, 30.80, 30.20, 31.30],
        'wide_alexandria' => ['الإسكندرية', 'الإسكندرية', 30.80, 29.50, 31.35, 30.15],
        'wide_port_said' => ['بورسعيد', 'بورسعيد', 31.00, 32.10, 31.40, 32.60],
        'wide_ismailia' => ['الإسماعيلية', 'الإسماعيلية', 30.20, 31.90, 31.00, 32.50],
        'wide_suez' => ['السويس', 'السويس', 29.60, 32.20, 30.20, 32.70],
        'wide_fayoum' => ['الفيوم', 'الفيوم', 29.00, 30.30, 29.70, 31.10],
        'wide_beni_suef' => ['بني سويف', 'بني سويف', 28.70, 30.60, 29.45, 31.30],
        'wide_minya' => ['المنيا', 'المنيا', 27.60, 30.40, 28.80, 31.10],
        'wide_assiut' => ['أسيوط', 'أسيوط', 26.80, 30.70, 27.65, 31.60],
        'wide_sohag' => ['سوهاج', 'سوهاج', 26.10, 31.30, 26.95, 32.20],
        'wide_qena' => ['قنا', 'قنا', 25.60, 32.00, 26.35, 33.00],
        'wide_luxor' => ['الأقصر', 'الأقصر', 25.20, 32.30, 25.95, 32.90],
        'wide_aswan' => ['أسوان', 'أسوان', 22.00, 32.30, 25.30, 33.30],
        'wide_matrouh' => ['مطروح', 'مطروح', 30.80, 25.10, 31.60, 29.50],
        'wide_north_sinai' => ['شمال سيناء', 'شمال سيناء', 30.80, 32.60, 31.35, 34.30],
        'wide_south_sinai' => ['جنوب سيناء', 'جنوب سيناء', 27.70, 32.60, 29.70, 34.90],
        'wide_red_sea' => ['البحر الأحمر', 'البحر الأحمر', 23.90, 32.50, 29.00, 35.90],
        'wide_kharga' => ['الخارجة', 'الوادي الجديد', 25.30, 30.40, 25.60, 30.70],
        'wide_dakhla' => ['الداخلة', 'الوادي الجديد', 25.40, 28.80, 25.80, 29.30],
    ];

    /** Requests between two savings of where the import is: a run that dies loses at most these. */
    private const STEP = 60;

    /** Times in a row Google may stop answering (its limit of requests a minute) before the run gives up for the day. */
    private const PATIENCE = 6;

    public function __construct(private GooglePlacesSearch $google, private PlaceImporter $importer) {}

    /**
     * Today's share: first the searches that bring the phone number, then, from where those stopped, the cheaper
     * ones that do not. Null when there is nothing to do (off, no key, no requests left today, every area done).
     *
     * @return array{area: string, requests: int, found: int, added: int}|null
     */
    public function run(): ?array
    {
        if (! config('services.google_places.auto_import') || ! GooglePlacesSearch::isConfigured()) {
            return null;
        }
        $state = self::state();
        $areas = self::areas();
        $run = ['area' => '', 'requests' => 0, 'found' => 0, 'added' => 0];
        foreach ([true, false] as $withContacts) {
            $budget = self::today($withContacts);
            $spent = 0;
            $stops = 0;
            while ($budget - $spent >= 3) {
                if ($state['queue'] === []) {
                    $state['area'] = self::next($state['done']);
                    if ($state['area'] === null) {
                        break 2;
                    }
                    [, , $s, $w, $n, $e] = $areas[$state['area']];
                    $state['queue'] = GooglePlacesSearch::searchesFor([$s, $w, $n, $e], self::CATEGORIES);
                }
                [$city, $governorate] = $areas[$state['area']];
                $step = $this->google->walk($state['queue'], min(self::STEP, $budget - $spent), self::CATEGORIES, $withContacts);
                $kept = $this->importer->keepGoogle($step['places'], $city, $governorate, $withContacts);
                $state['queue'] = isset(self::WIDE[$state['area']]) ? self::withoutSearched($step['queue']) : $step['queue'];
                $spent += $step['requests'];
                $run = ['area' => $city, 'requests' => $run['requests'] + $step['requests'], 'found' => $run['found'] + $kept['found'], 'added' => $run['added'] + $kept['added']];
                if ($state['queue'] === []) {
                    $state['done'][] = $state['area'];
                    $state['area'] = null;
                }
                self::save($state);
                if ($step['stopped']) {
                    // most often Google's limit of requests a minute: wait and go on, a few times
                    if (++$stops >= self::PATIENCE) {
                        break;
                    }
                    Sleep::for(20)->seconds();
                } else {
                    $stops = 0;
                }
            }
        }
        if ($run['requests'] === 0) {
            return null;
        }
        if ($run['added'] > 0) {
            $this->importer->rescore();
        }
        self::save([...$state, 'last' => [...$run, 'at' => now()->toIso8601String()]]);

        return $run;
    }

    /**
     * The requests today may spend, of the searches with the phone number or of the cheaper ones: what is left of
     * the month, spread evenly over the days left in it.
     */
    public static function today(bool $withContacts = true): int
    {
        $left = $withContacts
            ? (int) config('services.google_places.monthly_limit') - GooglePlacesSearch::usedThisMonth()
            : (int) config('services.google_places.plain_monthly_limit') - GooglePlacesSearch::plainUsedThisMonth();
        $days = local_at()->daysInMonth - local_at()->day + 1;

        return max(0, (int) ceil($left / $days));
    }

    /**
     * Where the daily import is, for the import page.
     *
     * @return array{on: bool, area: ?string, done: int, areas: int, today: int, last: ?array{area: string, requests: int, found: int, added: int, at: string}}
     */
    public static function status(): array
    {
        $state = self::state();

        return [
            'on' => (bool) config('services.google_places.auto_import') && GooglePlacesSearch::isConfigured(),
            'area' => $state['area'] !== null ? self::areas()[$state['area']][0] : null,
            'done' => count($state['done']), 'areas' => count(self::areas()),
            'today' => self::today() + self::today(false), 'last' => $state['last'],
        ];
    }

    /**
     * Every area the import goes over, in its order.
     *
     * @return array<string, array{0: string, 1: string, 2: float, 3: float, 4: float, 5: float}>
     */
    public static function areas(): array
    {
        $ready = PlaceImporter::PRESETS;
        $last = array_intersect_key($ready, array_flip(self::LAST));

        return [...array_diff_key($ready, $last), ...$last, ...self::WIDE];
    }

    /**
     * @param  list<string>  $done
     */
    private static function next(array $done): ?string
    {
        return array_values(array_diff(array_keys(self::areas()), $done))[0] ?? null;
    }

    /**
     * The searches of a governorate without those whose box lies inside a ready-made area: that was searched.
     *
     * @param  list<array{0: string, 1: array{0: float, 1: float, 2: float, 3: float}}>  $queue
     * @return list<array{0: string, 1: array{0: float, 1: float, 2: float, 3: float}}>
     */
    private static function withoutSearched(array $queue): array
    {
        return array_values(array_filter($queue, function (array $search) {
            [$s, $w, $n, $e] = $search[1];
            foreach (PlaceImporter::PRESETS as [, , $areaS, $areaW, $areaN, $areaE]) {
                if ($s >= $areaS && $w >= $areaW && $n <= $areaN && $e <= $areaE) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @return array{area: ?string, queue: list<array{0: string, 1: array{0: float, 1: float, 2: float, 3: float}}>, done: list<string>, last: ?array<string, mixed>}
     */
    private static function state(): array
    {
        $state = (array) json_decode((string) PlatformSetting::get(self::STATE_KEY, ''), true);
        $area = isset(self::areas()[$state['area'] ?? '']) ? $state['area'] : null;

        return [
            'area' => $area,
            'queue' => $area !== null ? array_values((array) ($state['queue'] ?? [])) : [],
            'done' => array_values(array_intersect((array) ($state['done'] ?? []), array_keys(self::areas()))),
            'last' => isset($state['last']['at']) ? $state['last'] : null,
        ];
    }

    /** @param array<string, mixed> $state */
    private static function save(array $state): void
    {
        PlatformSetting::put(self::STATE_KEY, (string) json_encode($state));
    }
}
