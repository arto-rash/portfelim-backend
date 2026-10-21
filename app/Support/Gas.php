<?php

namespace App\Support;

/**
 * A gas changing state, as the frontend graphs it (lib/figures/gas.ts):
 * isothermal (pV kept), isobaric (V/T kept), isochoric (p/T kept) steps
 * from a first state (p in kPa, V in L, T in K), and the work (kPa·L = J).
 */
final class Gas
{
    /** @return array{states: list<array{p: float, V: float, T: float}>, processes: list<string>, work: float, value: ?float} */
    public static function facts(array $f): array
    {
        $s = ['p' => (float) ($f['start']['p'] ?? 100), 'V' => (float) ($f['start']['V'] ?? 2), 'T' => (float) ($f['start']['T'] ?? 300)];
        $states = [$s];
        $processes = [];
        $work = 0.0;
        foreach (array_slice((array) ($f['steps'] ?? []), 0, 3) as $step) {
            $pr = in_array($step['process'] ?? null, ['isothermal', 'isochoric'], true) ? $step['process'] : 'isobaric';
            $to = (float) ($step['to'] ?? 1);
            $n = match ($pr) {
                'isothermal' => ['p' => $s['p'] * $s['V'] / $to, 'V' => $to, 'T' => $s['T']],
                'isobaric' => ['p' => $s['p'], 'V' => $to, 'T' => $s['T'] * $to / $s['V']],
                default => ['p' => $s['p'] * $to / $s['T'], 'V' => $s['V'], 'T' => $to],
            };
            $work += match ($pr) {
                'isobaric' => $s['p'] * ($n['V'] - $s['V']),
                'isothermal' => $s['p'] * $s['V'] * log($n['V'] / $s['V']),
                default => 0.0,
            };
            $states[] = $s = $n;
            $processes[] = $pr;
        }
        $u = (string) ($f['unknown'] ?? '');
        $value = $u === 'work' ? $work : (preg_match('/^([pVT])([1-4])$/', $u, $m) && isset($states[(int) $m[2] - 1]) ? $states[(int) $m[2] - 1][$m[1]] : null);

        return compact('states', 'processes', 'work', 'value');
    }

    public static function value(array $figure): ?float
    {
        return ($figure['kind'] ?? null) === 'gas' ? self::facts($figure)['value'] : null;
    }

    /** The first state's numbers and each step's target, but the one asked. @return list<array{0: float, 1: string}> */
    public static function givens(array $figure): array
    {
        $u = (string) ($figure['unknown'] ?? '');
        $out = [];
        foreach (['p', 'V', 'T'] as $k) {
            if ($u !== $k.'1') {
                $out[] = [(float) ($figure['start'][$k] ?? 0), 'n'];
            }
        }
        foreach ((array) ($figure['steps'] ?? []) as $i => $step) {
            $key = (($step['process'] ?? '') === 'isochoric' ? 'T' : 'V').($i + 2);
            if ($u !== $key) {
                $out[] = [(float) ($step['to'] ?? 0), 'n'];
            }
        }

        return $out;
    }

    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'gas') {
            return null;
        }
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        $f = self::facts($figure);
        $states = implode('; ', array_map(fn ($s, $i) => 'state '.($i + 1).": p = {$n($s['p'])} kPa, V = {$n($s['V'])} L, T = {$n($s['T'])} K", $f['states'], array_keys($f['states'])));

        return 'A gas going through '.implode(', ', $f['processes']).' steps: '.$states.'; its work '.$n($f['work']).' J (kPa·L).'
            .(! empty($figure['unknown']) ? ' The student finds '.$figure['unknown'].' = '.$n((float) $f['value']).'.' : '');
    }
}
