<?php

namespace App\Services\Crm;

use App\Models\PlatformSetting;

/**
 * The daily import (eghub:import-places): restaurants, cafes and sweets shops from Google Maps, one ready-made area of
 * PlaceImporter::PRESETS after another, the governorate the team works first and the two cities it already has last.
 * Each day spends an even share of what is left of the month's limit of requests (config services.google_places), so
 * the month is never overspent whatever a person imports by hand, and what an area still has to be searched is kept
 * for the next day. When every area is done it stops; a new area in PRESETS starts it again.
 */
final class PlaceAutoImport
{
    public const CATEGORIES = ['restaurant', 'cafe', 'sweets'];

    private const STATE_KEY = 'places_auto_import';

    /** Imported by hand before the daily import existed: searched again only when everything else is done. */
    private const LAST = ['tanta', 'mahalla'];

    public function __construct(private GooglePlacesSearch $google, private PlaceImporter $importer) {}

    /**
     * Today's share. Null when there is nothing to do (off, no key, no requests left today, every area done).
     *
     * @return array{area: string, requests: int, found: int, added: int}|null
     */
    public function run(): ?array
    {
        $budget = self::today();
        if (! config('services.google_places.auto_import') || ! GooglePlacesSearch::isConfigured() || $budget < 3) {
            return null;
        }
        $state = self::state();
        $run = ['area' => '', 'requests' => 0, 'found' => 0, 'added' => 0];
        while ($budget - $run['requests'] >= 3) {
            if ($state['queue'] === []) {
                $state['area'] = self::next($state['done']);
                if ($state['area'] === null) {
                    break;
                }
                [, , $s, $w, $n, $e] = PlaceImporter::PRESETS[$state['area']];
                $state['queue'] = GooglePlacesSearch::searchesFor([$s, $w, $n, $e], self::CATEGORIES);
            }
            [$city, $governorate] = PlaceImporter::PRESETS[$state['area']];
            $step = $this->google->walk($state['queue'], $budget - $run['requests'], self::CATEGORIES);
            $kept = $this->importer->keepGoogle($step['places'], $city, $governorate);
            $state['queue'] = $step['queue'];
            $run = ['area' => $city, 'requests' => $run['requests'] + $step['requests'], 'found' => $run['found'] + $kept['found'], 'added' => $run['added'] + $kept['added']];
            if ($state['queue'] === []) {
                $state['done'][] = $state['area'];
                $state['area'] = null;
            }
            self::save($state);
            if ($step['stopped'] || $step['requests'] === 0) {
                break;
            }
        }
        if ($run['requests'] === 0) {
            return null;
        }
        self::save([...$state, 'last' => [...$run, 'at' => now()->toIso8601String()]]);

        return $run;
    }

    /** The requests today may spend: what is left of the month, spread evenly over the days left in it. */
    public static function today(): int
    {
        $left = (int) config('services.google_places.monthly_limit') - GooglePlacesSearch::usedThisMonth();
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
            'area' => $state['area'] !== null ? PlaceImporter::PRESETS[$state['area']][0] : null,
            'done' => count($state['done']), 'areas' => count(PlaceImporter::PRESETS),
            'today' => self::today(), 'last' => $state['last'],
        ];
    }

    /**
     * @param  list<string>  $done
     */
    private static function next(array $done): ?string
    {
        $keys = array_keys(PlaceImporter::PRESETS);
        $order = [...array_values(array_diff($keys, self::LAST)), ...self::LAST];

        return array_values(array_diff($order, $done))[0] ?? null;
    }

    /**
     * @return array{area: ?string, queue: list<array{0: string, 1: array{0: float, 1: float, 2: float, 3: float}}>, done: list<string>, last: ?array<string, mixed>}
     */
    private static function state(): array
    {
        $state = (array) json_decode((string) PlatformSetting::get(self::STATE_KEY, ''), true);
        $area = isset(PlaceImporter::PRESETS[$state['area'] ?? '']) ? $state['area'] : null;

        return [
            'area' => $area,
            'queue' => $area !== null ? array_values((array) ($state['queue'] ?? [])) : [],
            'done' => array_values(array_intersect((array) ($state['done'] ?? []), array_keys(PlaceImporter::PRESETS))),
            'last' => isset($state['last']['at']) ? $state['last'] : null,
        ];
    }

    /** @param array<string, mixed> $state */
    private static function save(array $state): void
    {
        PlatformSetting::put(self::STATE_KEY, (string) json_encode($state));
    }
}
