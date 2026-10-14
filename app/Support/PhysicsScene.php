<?php

namespace App\Support;

/**
 * A school physics drawing described by what it shows — a body on a slope
 * with the forces on it, rays through a lens — built into a construction
 * (FigureSpec, kind "construction") with the geometry worked out here.
 * Models describe scenes well and place coordinates badly; this keeps the
 * drawing right, and the teacher can still move every part of it.
 */
final class PhysicsScene
{
    public const SCENES = ['incline', 'floor', 'hanging', 'lens', 'mirror'];

    public const DIRECTIONS = ['down', 'up', 'left', 'right', 'normal', 'along_up', 'along_down'];

    /** @return array<string, mixed>|null a construction, or null when the scene is not one we draw */
    public static function build(array $p, ?string $alt = null): ?array
    {
        $objects = match ($p['scene'] ?? null) {
            'incline' => self::body($p, true),
            'floor' => self::body($p, false),
            'hanging' => self::hanging($p),
            'lens' => self::lens($p),
            'mirror' => self::mirror($p),
            default => null,
        };

        return $objects === null ? null : FigureSpec::clean(['kind' => 'construction', 'objects' => $objects, 'scene' => $p, 'alt' => $alt]);
    }

    /**
     * A scene's settings, cleaned (kept on the figure for the physics editor):
     * known fields only, numbers in range, at most six forces.
     *
     * @return array<string, mixed>|null
     */
    public static function params(array $p): ?array
    {
        if (! in_array($p['scene'] ?? null, self::SCENES, true)) {
            return null;
        }
        $num = fn ($v, float $min, float $max) => is_numeric($v) && (float) $v > 0 ? round(max($min, min($max, (float) $v)), 3) : null;
        $forces = [];
        foreach (array_slice(is_array($p['forces'] ?? null) ? array_values($p['forces']) : [], 0, 6) as $f) {
            if (is_array($f) && in_array($f['direction'] ?? null, self::DIRECTIONS, true)) {
                $angle = is_numeric($f['angle'] ?? null) ? round(fmod(fmod((float) $f['angle'], 360) + 360, 360), 3) : null;
                $forces[] = array_filter(['label' => mb_substr(self::text($f['label'] ?? ''), 0, 20), 'direction' => $f['direction'], 'size' => $num($f['size'] ?? null, 0.6, 5), 'angle' => $angle,
                    'color' => in_array($f['color'] ?? null, FigureSpec::STATS_COLORS, true) ? $f['color'] : null], fn ($v) => $v !== null && $v !== '');
            }
        }

        return array_filter([
            'scene' => $p['scene'],
            'angle' => $num($p['angle'] ?? null, 5, 70),
            'angle_label' => mb_substr(self::text($p['angle_label'] ?? ''), 0, 20) ?: null,
            'body_label' => mb_substr(self::text($p['body_label'] ?? ''), 0, 20) ?: null,
            'body_fill' => in_array($p['body_fill'] ?? null, ['blue', 'green', 'yellow', 'red', 'purple', 'gray', 'none'], true) ? $p['body_fill'] : null,
            'position' => is_numeric($p['position'] ?? null) ? round(max(0.1, min(0.9, (float) $p['position'])), 3) : null,
            'forces' => $forces ?: null,
            'lens' => in_array($p['lens'] ?? null, ['converging', 'diverging'], true) ? $p['lens'] : null,
            'focal' => $num($p['focal'] ?? null, 0.5, 20),
            'distance' => $num($p['distance'] ?? null, 0.2, 60),
            'height' => $num($p['height'] ?? null, 0.1, 30),
            'rays' => is_bool($p['rays'] ?? null) ? $p['rays'] : null,
            'show_image' => is_bool($p['show_image'] ?? null) ? $p['show_image'] : null,
        ], fn ($v) => $v !== null);
    }

    /** A body on a slope (or on a floor), and the forces on it from its centre. */
    private static function body(array $p, bool $incline): array
    {
        $angle = self::number($p['angle'] ?? null, 30, 5, 70);
        $o = [
            self::point('A', 0, 0, ! $incline),
            self::point('B', 8, 0, ! $incline),
        ];
        if ($incline) {
            $o[] = ['id' => 'slope', 'type' => 'incline', 'refs' => ['A', 'B'], 'value' => $angle, 'label' => self::text($p['angle_label'] ?? '') ?: null];
        } else {
            $o[] = ['id' => 'floor', 'type' => 'segment', 'refs' => ['A', 'B'], 'style' => ['hidden' => true]];
            $o[] = ['id' => 'gr', 'type' => 'ground', 'refs' => ['floor']];
        }
        $surface = $incline ? 'slope' : 'floor';
        $position = is_numeric($p['position'] ?? null) ? round(max(0.1, min(0.9, (float) $p['position'])), 3) : 0.5;
        $o[] = ['id' => 'P', 'type' => 'glider', 'refs' => [$surface], 'value' => $position, 'style' => ['hidden' => true]];
        $o[] = ['id' => 'body', 'type' => 'body', 'refs' => ['P', $surface], 'value' => 1.6, 'label' => self::text($p['body_label'] ?? 'm') ?: null];

        return [...$o, ...self::forces($p['forces'] ?? [], $incline ? $angle : 0)];
    }

    /** A body hanging on a thread from a ceiling. */
    private static function hanging(array $p): array
    {
        $o = [
            self::point('C', 2, 5, true),
            self::point('D', -2, 5, true),
            ['id' => 'ceil', 'type' => 'segment', 'refs' => ['C', 'D'], 'style' => ['hidden' => true]],
            ['id' => 'gr', 'type' => 'ground', 'refs' => ['ceil']],     // hatched above: C→D runs right to left
            self::point('T', 0, 5, true),
            self::point('P', 0, 1.6, true),
            ['id' => 'thread', 'type' => 'segment', 'refs' => ['T', 'P']],
            self::point('Q', 0, 1.6 - 0.56, true),
            ['id' => 'body', 'type' => 'body', 'refs' => ['Q'], 'value' => 1.6, 'label' => self::text($p['body_label'] ?? 'm') ?: null],
        ];

        return [...$o, ...self::forces($p['forces'] ?? [], 0)];
    }

    /**
     * @param  list<mixed>  $forces  {label, direction, size, angle?}
     * @return list<array<string, mixed>>
     */
    private static function forces(mixed $forces, float $angle): array
    {
        $a = deg2rad($angle);
        $dir = [
            'down' => [0, -1], 'up' => [0, 1], 'left' => [-1, 0], 'right' => [1, 0],
            'normal' => [-sin($a), cos($a)], 'along_up' => [cos($a), sin($a)], 'along_down' => [-cos($a), -sin($a)],
        ];
        $out = [];
        foreach (array_slice(is_array($forces) ? array_values($forces) : [], 0, 6) as $i => $f) {
            // A dragged force keeps its own angle (degrees from the right); else its named direction.
            $d = is_array($f) && is_numeric($f['angle'] ?? null)
                ? [cos(deg2rad((float) $f['angle'])), sin(deg2rad((float) $f['angle']))]
                : ($dir[$f['direction'] ?? ''] ?? null);
            if (! is_array($f) || $d === null) {
                continue;
            }
            $len = self::number($f['size'] ?? null, 2.4, 0.6, 5);
            $out[] = ['id' => 'f'.($i + 1), 'type' => 'vector', 'refs' => ['body'], 'x' => round($d[0] * $len, 3), 'y' => round($d[1] * $len, 3), 'label' => self::text($f['label'] ?? '') ?: null];
        }

        return $out;
    }

    /**
     * A thin lens on its principal axis, an object arrow AB before it, the
     * usual rays and — only when it is not what the student must find — the
     * image A'B' (dashed when virtual).
     */
    private static function lens(array $p): array
    {
        $f = self::number($p['focal'] ?? null, 2, 0.5, 20) * (($p['lens'] ?? 'converging') === 'diverging' ? -1 : 1);
        $d = self::number($p['distance'] ?? null, abs($f) * 2.5, 0.2, 60);
        $h = self::number($p['height'] ?? null, abs($f) * 0.7, 0.1, 30);
        $o = [
            self::point('O', 0, 0, false, ''),
            self::point('X', -$d - abs($f), 0, true),
            ['id' => 'axis', 'type' => 'line', 'refs' => ['X', 'O']],
            ['id' => 'lens', 'type' => 'lens', 'refs' => ['O', 'axis'], 'value' => round($f, 3)],
            ['id' => 'F1', 'type' => 'focus', 'refs' => ['lens'], 'value' => 0, 'label' => 'F'],
            ['id' => 'F2', 'type' => 'focus', 'refs' => ['lens'], 'value' => 1, 'label' => 'F'],
            self::point('A', -$d, 0),
            self::point('B', -$d, $h),
            ['id' => 'AB', 'type' => 'vector', 'refs' => ['A', 'B']],
        ];

        // The image by the lens formula; none when the object sits at the focus.
        $image = abs($d - $f) > 1e-6 ? 1 / (1 / $f - 1 / $d) : null;
        $show = ($p['show_image'] ?? false) === true && $image !== null && abs($image) < 60;
        $real = $image !== null && $image > 0;

        if (($p['rays'] ?? true) !== false) {
            $o[] = self::point('K', 0, $h, true);
            $o[] = ['id' => 'r1', 'type' => 'segment', 'refs' => ['B', 'K'], 'style' => ['arrow' => true]];
            if ($f > 0) {
                // Parallel in, through the far focus out; through the centre undeviated.
                $o[] = ['id' => 'r2', 'type' => 'ray', 'refs' => ['K', 'F1'], 'style' => ['arrow' => true]];
            } else {
                // Diverging: out as if from the near focus, which the dashed line joins.
                $o[] = self::point('K2', abs($f), 2 * $h, true);
                $o[] = ['id' => 'r2', 'type' => 'ray', 'refs' => ['K', 'K2'], 'style' => ['arrow' => true]];
                $o[] = ['id' => 'r2b', 'type' => 'segment', 'refs' => ['F2', 'K'], 'style' => ['dashed' => true]];
            }
            $o[] = ['id' => 'r3', 'type' => 'ray', 'refs' => ['B', 'O'], 'style' => ['arrow' => true]];
        }
        if ($show) {
            $hi = -$h * $image / $d;
            $o[] = self::point("A'", round($image, 3), 0);
            $o[] = self::point("B'", round($image, 3), round($hi, 3));
            $o[] = ['id' => 'img', 'type' => 'vector', 'refs' => ["A'", "B'"], 'style' => $real ? [] : ['dashed' => true]];
        }

        return $o;
    }

    /** A plane mirror, an object arrow before it, rays reflected, and the image behind when shown. */
    private static function mirror(array $p): array
    {
        $d = self::number($p['distance'] ?? null, 3, 0.5, 30);
        $h = self::number($p['height'] ?? null, 1.5, 0.3, 20);
        $o = [
            self::point('M1', 0, $h * 2 + 0.5, true),
            self::point('M2', 0, -0.8, true),
            ['id' => 'mirror', 'type' => 'mirror', 'refs' => ['M2', 'M1']],      // bottom to top: hatched on its right, behind it
            self::point('A', -$d, 0),
            self::point('B', -$d, $h),
            ['id' => 'AB', 'type' => 'vector', 'refs' => ['A', 'B']],
        ];
        if (($p['rays'] ?? true) !== false) {
            foreach ([[0.4, 'K1'], [1.6, 'K2']] as $i => [$k, $id]) {
                $o[] = self::point($id, 0, round($h * $k, 3), true);
                $o[] = ['id' => 'in'.$i, 'type' => 'segment', 'refs' => ['B', $id], 'style' => ['arrow' => true]];
                // Reflected: the incoming direction with its x turned back.
                $o[] = self::point('E'.$i, round(-$d, 3), round($h * $k + ($h * $k - $h), 3), true);
                $o[] = ['id' => 'out'.$i, 'type' => 'ray', 'refs' => [$id, 'E'.$i], 'style' => ['arrow' => true]];
            }
        }
        if (($p['show_image'] ?? false) === true) {
            $o[] = self::point("A'", $d, 0);
            $o[] = self::point("B'", $d, $h);
            $o[] = ['id' => 'img', 'type' => 'vector', 'refs' => ["A'", "B'"], 'style' => ['dashed' => true]];
            // The reflected rays, traced back behind the mirror to where they seem to come from.
            if (($p['rays'] ?? true) !== false) {
                $o[] = ['id' => 'back0', 'type' => 'segment', 'refs' => ['K1', "B'"], 'style' => ['dashed' => true]];
                $o[] = ['id' => 'back1', 'type' => 'segment', 'refs' => ['K2', "B'"], 'style' => ['dashed' => true]];
            }
        }

        return $o;
    }

    private static function point(string $id, float $x, float $y, bool $hidden = false, ?string $label = null): array
    {
        return array_filter(['id' => $id, 'type' => 'point', 'x' => round($x, 3), 'y' => round($y, 3), 'label' => $label, 'style' => $hidden ? ['hidden' => true] : null], fn ($v) => $v !== null);
    }

    private static function number(mixed $v, float $default, float $min, float $max): float
    {
        return is_numeric($v) && (float) $v > 0 ? max($min, min($max, (float) $v)) : $default;
    }

    private static function text(mixed $v): string
    {
        return is_string($v) ? trim($v) : '';
    }
}
