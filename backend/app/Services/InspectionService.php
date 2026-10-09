<?php

namespace App\Services;

use App\Models\Inspection;
use Illuminate\Support\Str;

/** Builds rooms from config/inspections.php, cleans incoming data against it, and compares outgoing vs incoming. */
class InspectionService
{
    public static function itemKey(string $label): string
    {
        return Str::slug($label);
    }

    /** A fresh room of the given type; repeatable rooms get a number ("Bedroom 2"). */
    public function room(string $type, int $number = 1, ?string $name = null): array
    {
        $def = config("inspections.room_types.$type");
        abort_unless($def, 422, 'Unknown room type '.$type);

        return [
            'key' => $def['repeatable'] ? $type.'-'.$number : $type,
            'type' => $type,
            'name' => $name ?: ($def['repeatable'] ? $def['label'].' '.$number : $def['label']),
            'items' => array_map(fn ($label) => ['key' => self::itemKey($label), 'label' => $label, 'condition' => null, 'rating' => null, 'notes' => null, 'cost' => null], $def['items']),
        ];
    }

    public function defaultRooms(): array
    {
        $counts = [];

        return array_map(function ($type) use (&$counts) {
            $counts[$type] = ($counts[$type] ?? 0) + 1;

            return $this->room($type, $counts[$type]);
        }, config('inspections.default_rooms'));
    }

    /**
     * Rebuild rooms from the template, keeping only known fields and values sent by the client.
     * Rooms the client added (another bedroom) are accepted if their type is known; unknown keys are ignored.
     */
    public function clean(array $rooms): array
    {
        $conditions = array_keys(config('inspections.conditions'));
        $seen = [];
        $out = [];
        foreach ($rooms as $r) {
            $type = $r['type'] ?? null;
            $def = config("inspections.room_types.$type");
            if (! $def) {
                continue;
            }
            $key = preg_replace('/[^a-z0-9-]/', '', (string) ($r['key'] ?? $type));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $sent = collect($r['items'] ?? [])->keyBy('key');
            $out[] = [
                'key' => $key, 'type' => $type, 'name' => Str::limit(trim((string) ($r['name'] ?? $def['label'])), 60, ''),
                'items' => array_map(function ($label) use ($sent, $conditions) {
                    $k = self::itemKey($label);
                    $v = $sent->get($k, []);
                    $rating = isset($v['rating']) && $v['rating'] !== '' ? (int) $v['rating'] : null;

                    return [
                        'key' => $k, 'label' => $label,
                        'condition' => in_array($v['condition'] ?? null, $conditions, true) ? $v['condition'] : null,
                        'rating' => $rating !== null && $rating >= 1 && $rating <= 5 ? $rating : null,
                        'notes' => isset($v['notes']) && trim((string) $v['notes']) !== '' ? Str::limit(trim((string) $v['notes']), 1000, '') : null,
                        'cost' => isset($v['cost']) && is_numeric($v['cost']) && $v['cost'] >= 0 ? round((float) $v['cost'], 2) : null,
                    ];
                }, $def['items']),
            ];
        }

        return $out;
    }

    /** Outgoing inspection: start from the incoming rooms (same rooms, blank conditions). */
    public function roomsFrom(Inspection $incoming): array
    {
        return array_map(fn ($r) => ['key' => $r['key'], 'type' => $r['type'], 'name' => $r['name'],
            'items' => array_map(fn ($i) => ['key' => $i['key'], 'label' => $i['label'], 'condition' => null, 'rating' => null, 'notes' => null, 'cost' => null], $r['items'])],
            $incoming->rooms ?? []);
    }

    /**
     * For an outgoing inspection: each item's incoming condition, whether it got worse, and the repair
     * estimates the agent entered — the basis for the deposit discussion.
     */
    public function comparison(Inspection $outgoing): ?array
    {
        $incoming = $outgoing->incoming;
        if ($outgoing->type !== 'outgoing' || ! $incoming) {
            return null;
        }
        $sev = config('inspections.severity');
        $before = [];
        foreach ($incoming->rooms ?? [] as $r) {
            foreach ($r['items'] as $i) {
                $before[$r['key'].'|'.$i['key']] = $i;
            }
        }
        $items = [];
        $worse = [];
        $total = 0.0;
        foreach ($outgoing->rooms ?? [] as $r) {
            foreach ($r['items'] as $i) {
                $was = $before[$r['key'].'|'.$i['key']] ?? null;
                $a = $was ? ($sev[$was['condition'] ?? ''] ?? null) : null;
                $b = $sev[$i['condition'] ?? ''] ?? null;
                $ratingWorse = $was && $was['rating'] && $i['rating'] && $i['rating'] > $was['rating'];
                $isWorse = ($a !== null && $b !== null && $b > $a) || $ratingWorse;
                $items[$r['key'].'|'.$i['key']] = ['condition' => $was['condition'] ?? null, 'rating' => $was['rating'] ?? null, 'notes' => $was['notes'] ?? null, 'worse' => $isWorse];
                if ($isWorse) {
                    $worse[] = ['room' => $r['name'], 'item' => $i['label'], 'was' => $was['condition'] ?? ($was['rating'] ? 'rating '.$was['rating'] : null),
                        'now' => $i['condition'] ?? ($i['rating'] ? 'rating '.$i['rating'] : null), 'notes' => $i['notes'], 'cost' => $i['cost']];
                    $total += (float) ($i['cost'] ?? 0);
                }
            }
        }

        return ['incoming_id' => $incoming->id, 'incoming_reference' => $incoming->reference, 'incoming_date' => $incoming->inspection_date?->toDateString(),
            'items' => $items, 'worse' => $worse, 'estimated_total' => round($total, 2)];
    }

    /** What still blocks completing the report. */
    public function missing(Inspection $i): array
    {
        $m = [];
        foreach (['tenant_name' => 'Tenant name', 'property_address' => 'Property address', 'inspection_date' => 'Inspection date'] as $f => $label) {
            if (empty($i->{$f})) {
                $m[] = $label;
            }
        }
        $p = $i->progress();
        if ($p['done'] < $p['total']) {
            $m[] = ($p['total'] - $p['done']).' checklist item(s) not rated (use N/A where it doesn\'t apply)';
        }
        foreach (['agent' => 'Agent signature', 'tenant1' => 'Tenant signature'] as $role => $label) {
            if (empty($i->signatures[$role]['path'])) {
                $m[] = $label;
            }
        }

        return $m;
    }
}
