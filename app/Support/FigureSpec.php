<?php

namespace App\Support;

use App\Services\FigurePictures;
use Illuminate\Support\Facades\Log;

/**
 * The figure under a question — a function graph, a 3D solid… — as data, not
 * an image: `{v: 1, kind: "graph" | "solid", …}`. The frontend renderer
 * (lib/figures) draws it; PDF and Word get a PNG of it (FigureImages).
 *
 * Everything that stores a figure passes it through clean(), whoever wrote
 * it: the teacher's editor or the model. Known kinds and fields only,
 * numbers finite and in range, strings short, lists bounded — anything else
 * is dropped, and a figure with nothing drawable left is null, never a broken
 * figure saved for the renderer to choke on.
 */
final class FigureSpec
{
    public const VERSION = 1;

    public const KINDS = ['graph', 'solid', 'shape', 'image', 'construction', 'chart', 'circuit', 'map', 'fraction', 'stats', 'music', 'venn', 'diagram', 'periodic', 'atom', 'molecule', 'solubility', 'activity', 'ph', 'projectile', 'motion', 'machine', 'wave', 'heating', 'optics', 'pressure', 'ohm', 'energy', 'magnet', 'buoyancy', 'gas', 'charges', 'oscillation', 'nucleus', 'collision', 'circular', 'instrument', 'atommodel', 'emforce', 'power', 'sound', 'heat', 'vectors', 'solar', 'moon', 'earth', 'sky', 'kepler'];

    /** What a statistics figure can draw (frontend lib/figures/stats.ts). */
    public const STATS_PLOTS = ['histogram', 'polygon', 'ogive', 'box', 'dot', 'stem', 'pie', 'scatter', 'dist'];

    /** Every distribution a statistics figure draws (frontend lib/figures/distMath.ts). */
    public const STATS_DISTS = [
        'normal', 'skew', 't', 'chi2', 'f', 'uniform', 'exponential', 'gamma', 'beta', 'lognormal',
        'binomial', 'poisson', 'geometric', 'hypergeometric', 'negbinomial', 'duniform', 'bernoulli',
    ];

    /** Parameters kept per distribution (DistMath::params clamps them the same way). */
    private const DIST_PARAMS = [
        't' => ['df'], 'chi2' => ['df'], 'f' => ['df', 'df2'], 'uniform' => ['a', 'b'], 'exponential' => ['lambda'],
        'gamma' => ['alpha', 'beta'], 'beta' => ['alpha', 'beta'], 'lognormal' => ['mu', 'sigma'],
        'binomial' => ['n', 'p'], 'poisson' => ['lambda'], 'geometric' => ['p'], 'hypergeometric' => ['N', 'K', 'n'],
        'negbinomial' => ['r', 'p'], 'duniform' => ['a', 'b'], 'bernoulli' => ['p'],
    ];

    public const STATS_STRENGTHS = ['weak', 'medium', 'strong'];

    /** An element's look (frontend lib/figures/look.ts): colour, marker, line, fill pattern. */
    public const STATS_COLORS = ['blue', 'red', 'green', 'purple', 'orange', 'teal', 'gray', 'yellow', 'black'];

    public const STATS_PATTERNS = ['solid', 'plain', 'diagonal', 'back', 'horizontal', 'vertical', 'cross', 'dots', 'dashed'];

    public const LOOK_MARKERS = ['none', 'circle', 'triangle', 'square', 'diamond', 'cross', 'star'];

    public const LOOK_LINES = ['none', 'solid', 'dashed', 'dotted', 'dashdot'];

    public const STATS_SHAPES = ['left', 'right', 'symmetric', 'bimodal', 'uniform'];

    public const STATS_SHADES = ['between', 'left', 'right', 'tails', 'points'];

    /** Numbers and marks a statistics figure may write on itself; each is off unless asked. */
    public const STATS_SHOW = ['mean', 'median', 'mode', 'quartiles', 'sigma', 'rule', 'percents', 'values', 'degrees', 'trend', 'outliers', 'polygon', 'area', 'relative', 'critical'];

    public const MAP_STYLES = ['political', 'blank', 'physical'];

    public const MAP_MARKERS = ['capital', 'city', 'point'];

    public const SHAPES = ['triangle', 'right_triangle', 'circle', 'rectangle', 'square', 'parallelogram', 'trapezoid', 'polygon'];

    public const SOLIDS = ['cube', 'cuboid', 'cylinder', 'cone', 'sphere', 'hemisphere', 'pyramid4', 'pyramid3', 'prism3', 'frustum'];

    /** Dimensions a solid can have, and the labels it can carry (d: diagonal, l: slant). */
    private const DIMS = ['a', 'b', 'c', 'r', 'h', 'r2'];

    private const LABELS = ['a', 'b', 'c', 'r', 'h', 'r2', 'd', 'l'];

    /**
     * A construction's object types, with how many earlier objects each is
     * built from (min, max). Marks draw on others and are counted apart.
     */
    public const CONSTRUCTION = [
        'point' => [0, 0], 'glider' => [1, 1], 'midpoint' => [1, 2], 'intersection' => [2, 2], 'foot' => [2, 2],
        'centroid' => [3, 3], 'circumcenter' => [3, 3], 'incenter' => [3, 3], 'orthocenter' => [3, 3],
        'reflection' => [2, 2], 'tangent_point' => [2, 2],
        'segment' => [2, 2], 'line' => [2, 2], 'ray' => [2, 2], 'perpendicular' => [2, 2], 'parallel' => [2, 2],
        'bisector' => [3, 3], 'perp_bisector' => [2, 2], 'tangent' => [2, 2],
        'circle' => [2, 2], 'circle_r' => [1, 1], 'circumcircle' => [3, 3], 'incircle' => [3, 3], 'polygon' => [3, 12],
        'ticks' => [1, 2], 'angle_mark' => [3, 3], 'right_mark' => [3, 3],
        'vector' => [1, 2], 'body' => [1, 2], 'ball' => [1, 2], 'incline' => [2, 2], 'ground' => [1, 1],
        'lens' => [1, 2], 'focus' => [1, 1], 'mirror' => [2, 2],
    ];

    private const MARKS = ['ticks', 'angle_mark', 'right_mark'];

    private const MAX_OBJECTS = 60;

    private const MAX_MARKS = 30;

    private const MAX_FUNCTIONS = 5;

    /** A curve's line and colour as the teacher chose them (lib/figures/svg.ts LINE_DASHES, CURVE_COLORS). */
    private const LINES = ['solid', 'dashed', 'dotted', 'dashdot'];

    private const CURVE_COLORS = ['blue', 'red', 'green', 'purple', 'orange', 'teal', 'gray', 'yellow', 'black'];

    private const MAX_SEGMENT_POINTS = 20;

    private const MAX_POINTS = 30;

    private const MAX_LINES = 6;

    /** Keeps the stored JSON small whatever a client sends. */
    private const MAX_BYTES = 8192;

    /** An expression: numbers, x, operators, brackets, function names and ' (a derivative) — nothing that could be code. */
    private const EXPR = "/^[0-9a-z+\\-*\\/^().,|'\\s]{1,120}$/";

    /**
     * Other curves an expression may use (lib/figures/curves.ts): y1, y2… and
     * a label's letter ("f" for f(x)). The renderer flags a missing one.
     */
    private const CURVE_NAMES = ['y', 'f', 'g', 'h', 'r', 's', 'u', 'v', 'w'];

    private const FUNCS = ['sin', 'cos', 'tan', 'cot', 'sqrt', 'cbrt', 'abs', 'ln', 'log', 'exp', 'pi', 'e', 'x'];

    /** Letters a teacher may make parameters (lib/figures/expr.ts PARAM_NAMES). */
    private const PARAM_NAMES = ['a', 'b', 'c', 'd', 'k', 'm', 'n', 'p', 'q'];

    /** @return array<string, mixed>|null */
    public static function clean(mixed $figure): ?array
    {
        if (! is_array($figure) || ! in_array($figure['kind'] ?? null, self::KINDS, true)) {
            return null;
        }

        $clean = match ($figure['kind']) {
            'graph' => self::graph($figure),
            'solid' => self::solid($figure),
            'shape' => self::shape($figure),
            'image' => self::image($figure),
            'construction' => self::construction($figure),
            'chart' => self::chart($figure),
            'circuit' => self::circuit($figure),
            'map' => self::map($figure),
            'fraction' => self::fraction($figure),
            'stats' => self::stats($figure),
            'music' => self::music($figure),
            'venn' => self::venn($figure),
            'diagram' => self::diagram($figure),
            'periodic' => self::periodic($figure),
            'atom' => self::atom($figure),
            'molecule' => self::molecule($figure),
            'solubility' => self::solubility($figure),
            'activity' => self::activity($figure),
            'ph' => self::ph($figure),
            'projectile' => self::projectile($figure),
            'motion' => self::motion($figure),
            'machine' => self::machine($figure),
            'wave' => self::wave($figure),
            'heating' => self::heating($figure),
            'optics' => self::optics($figure),
            'pressure' => self::pressure($figure),
            'ohm' => self::ohm($figure),
            'energy' => self::energy($figure),
            'magnet' => self::magnet($figure),
            'buoyancy' => self::buoyancy($figure),
            'gas' => self::gas($figure),
            'charges' => self::charges($figure),
            'oscillation' => self::oscillation($figure),
            'nucleus' => self::nucleus($figure),
            'collision' => self::collision($figure),
            'circular' => self::circular($figure),
            'instrument' => self::instrument($figure),
            'atommodel' => self::atommodel($figure),
            'emforce' => self::emforce($figure),
            'power' => self::power($figure),
            'sound' => self::sound($figure),
            'heat' => self::heat($figure),
            'vectors' => self::vectors($figure),
            'solar' => self::solar($figure),
            'moon' => self::moon($figure),
            'earth' => self::earth($figure),
            'sky' => self::sky($figure),
            'kepler' => self::kepler($figure),
        };
        if ($clean === null) {
            return null;
        }

        $alt = self::text($figure['alt'] ?? null, 200);
        $clean = ['v' => self::VERSION, 'kind' => $figure['kind']] + $clean + ($alt !== null ? ['alt' => $alt] : []);

        return strlen((string) json_encode($clean)) <= self::MAX_BYTES ? $clean : null;
    }

    /**
     * One figure per answer option, aligned with the options: null where an
     * option has none, null altogether when none has one.
     *
     * @return list<array<string, mixed>|null>|null
     */
    public static function cleanList(mixed $figures, int $count): ?array
    {
        if (! is_array($figures) || $count < 1) {
            return null;
        }
        $clean = array_map(fn (int $i) => self::clean($figures[$i] ?? null), range(0, $count - 1));

        return array_filter($clean) === [] ? null : $clean;
    }

    /** @return array<string, mixed>|null */
    private static function graph(array $f): ?array
    {
        // Letters standing for numbers ("a(x-b)^2+c"), each with a value and a range to slide in.
        $params = [];
        foreach (array_slice(self::list($f['params'] ?? []), 0, 4) as $p) {
            $name = is_array($p) ? ($p['name'] ?? null) : null;
            $min = is_array($p) ? self::number($p['min'] ?? null) : null;
            $max = is_array($p) ? self::number($p['max'] ?? null) : null;
            $value = is_array($p) ? self::number($p['value'] ?? null) : null;
            if (in_array($name, self::PARAM_NAMES, true) && ! isset($params[$name]) && $min !== null && $max !== null && $min < $max && $value !== null) {
                $params[$name] = ['name' => $name, 'value' => max($min, min($max, $value)), 'min' => $min, 'max' => $max];
            }
        }

        $functions = [];
        foreach (self::list($f['functions'] ?? []) as $fn) {
            $expr = is_array($fn) ? self::expression($fn['expr'] ?? null, array_keys($params)) : null;
            if ($expr === null) {
                continue;
            }
            // Capped after dropping the bad ones, so a bad entry never costs a good one its place.
            if (count($functions) === self::MAX_FUNCTIONS) {
                break;
            }
            $functions[] = array_filter([
                'expr' => $expr,
                'label' => self::text($fn['label'] ?? null, 40),
                'dashed' => ($fn['dashed'] ?? false) === true ? true : null,
                'line' => in_array($fn['line'] ?? null, self::LINES, true) ? $fn['line'] : null,
                'color' => in_array($fn['color'] ?? null, self::CURVE_COLORS, true) ? $fn['color'] : null,
                'domain' => self::range($fn['domain'] ?? null),
                'integral' => self::integral($fn['integral'] ?? null),
            ], fn ($v) => $v !== null);
        }

        $points = [];
        foreach (self::list($f['points'] ?? []) as $p) {
            $x = is_array($p) ? self::number($p['x'] ?? null) : null;
            $y = is_array($p) ? self::number($p['y'] ?? null) : null;
            if ($x === null || $y === null) {
                continue;
            }
            if (count($points) === self::MAX_POINTS) {
                break;
            }
            $points[] = array_filter(['x' => $x, 'y' => $y, 'label' => self::text($p['label'] ?? null, 20),
                'color' => in_array($p['color'] ?? null, self::CURVE_COLORS, true) ? $p['color'] : null,
                'marker' => in_array($p['marker'] ?? null, self::LOOK_MARKERS, true) && $p['marker'] !== 'none' ? $p['marker'] : null], fn ($v) => $v !== null);
        }

        // Asymptotes and other straight guides: x = a (vertical) or y = b.
        $lines = [];
        foreach (self::list($f['lines'] ?? []) as $l) {
            $axis = is_array($l) ? ($l['axis'] ?? null) : null;
            $at = is_array($l) ? self::number($l['at'] ?? null) : null;
            if (! in_array($axis, ['x', 'y'], true) || $at === null) {
                continue;
            }
            if (count($lines) === self::MAX_LINES) {
                break;
            }
            $lines[] = array_filter(['axis' => $axis, 'at' => $at, 'label' => self::text($l['label'] ?? null, 20)], fn ($v) => $v !== null);
        }

        // Broken lines through given points: motion graphs, data. Points as [x, y] or {x, y}.
        $segments = [];
        foreach (self::list($f['segments'] ?? []) as $seg) {
            $pts = [];
            foreach (self::list(is_array($seg) ? ($seg['points'] ?? []) : []) as $p) {
                $x = is_array($p) ? self::number($p['x'] ?? $p[0] ?? null) : null;
                $y = is_array($p) ? self::number($p['y'] ?? $p[1] ?? null) : null;
                if ($x !== null && $y !== null && count($pts) < self::MAX_SEGMENT_POINTS) {
                    $pts[] = [$x, $y];
                }
            }
            if (count($pts) < 2) {
                continue;
            }
            // A broken line given piece by piece — (0,0)→(2,4), then (2,4)→(5,4) — is one line, one colour.
            $last = count($segments) - 1;
            if ($last >= 0 && end($segments[$last]['points']) == $pts[0]
                && ($segments[$last]['label'] ?? null) === self::text($seg['label'] ?? null, 40)
                && count($segments[$last]['points']) + count($pts) - 1 <= self::MAX_SEGMENT_POINTS) {
                array_push($segments[$last]['points'], ...array_slice($pts, 1));

                continue;
            }
            if (count($segments) === self::MAX_FUNCTIONS) {
                break;
            }
            $segments[] = array_filter([
                'points' => $pts,
                'label' => self::text($seg['label'] ?? null, 40),
                'dashed' => ($seg['dashed'] ?? false) === true ? true : null,
                'line' => in_array($seg['line'] ?? null, self::LINES, true) ? $seg['line'] : null,
                'color' => in_array($seg['color'] ?? null, self::CURVE_COLORS, true) ? $seg['color'] : null,
            ], fn ($v) => $v !== null);
        }

        if ($functions === [] && $points === [] && $segments === []) {
            return null;
        }

        $view = null;
        if (is_array($f['view'] ?? null)) {
            $x = self::range([$f['view']['xmin'] ?? null, $f['view']['xmax'] ?? null]);
            $y = self::range([$f['view']['ymin'] ?? null, $f['view']['ymax'] ?? null]);
            $view = $x && $y ? ['xmin' => $x[0], 'xmax' => $x[1], 'ymin' => $y[0], 'ymax' => $y[1]] : null;
        }

        return array_filter([
            'functions' => $functions,
            'segments' => $segments,
            'points' => $points,
            'lines' => $lines,
            'view' => $view,
            'grid' => is_bool($f['grid'] ?? null) ? $f['grid'] : null,
            'params' => $params !== [] ? array_values($params) : null,
            'explore' => $params !== [] && ($f['explore'] ?? false) === true ? true : null,
            'areas' => self::areas($f['areas'] ?? [], count($functions)),
            'xlabel' => self::text($f['xlabel'] ?? null, 30),
            'ylabel' => self::text($f['ylabel'] ?? null, 30),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * Objects in order, each built only from earlier ones: an object naming
     * one that is not there (or comes later) is dropped, and so, in turn, is
     * everything built on it.
     *
     * @return array<string, mixed>|null
     */
    private static function construction(array $f): ?array
    {
        $objects = [];
        $ids = [];
        $marks = 0;
        foreach (self::list($f['objects'] ?? []) as $o) {
            if (count($objects) === self::MAX_OBJECTS) {
                break;
            }
            $type = is_array($o) ? ($o['type'] ?? null) : null;
            $id = is_array($o) ? ($o['id'] ?? null) : null;
            if (! is_string($type) || ! isset(self::CONSTRUCTION[$type]) || ! is_string($id) || ! preg_match("/^[A-Za-z][A-Za-z0-9_']{0,11}$/", $id) || isset($ids[$id])) {
                continue;
            }
            $refs = array_values(array_filter(self::list($o['refs'] ?? []), 'is_string'));
            [$min, $max] = self::CONSTRUCTION[$type];
            if (count($refs) < $min || count($refs) > $max || array_diff($refs, array_keys($ids)) !== []) {
                continue;
            }
            $mark = in_array($type, self::MARKS, true);
            if ($mark && $marks === self::MAX_MARKS) {
                continue;
            }

            $x = self::number($o['x'] ?? null);
            $y = self::number($o['y'] ?? null);
            if ($type === 'point' && ($x === null || $y === null)) {
                continue;
            }
            // A vector from one point is given by its components.
            if ($type === 'vector' && count($refs) === 1 && ($x === null || $y === null || ($x == 0 && $y == 0))) {
                continue;
            }
            $value = self::number($o['value'] ?? null);
            if ($type === 'circle_r' && ($value === null || $value <= 0)) {
                continue;
            }
            $style = is_array($o['style'] ?? null) ? array_filter([
                'dashed' => ($o['style']['dashed'] ?? false) === true ? true : null,
                'bold' => ($o['style']['bold'] ?? false) === true ? true : null,
                'hidden' => ($o['style']['hidden'] ?? false) === true ? true : null,
                'arrow' => ($o['style']['arrow'] ?? false) === true ? true : null,
                'fill' => self::fill($o['style']['fill'] ?? null),
                'measure' => ($o['style']['measure'] ?? false) === true ? true : null,
                'color' => in_array($o['style']['color'] ?? null, self::STATS_COLORS, true) ? $o['style']['color'] : null,
            ]) : [];

            $ids[$id] = true;
            $marks += $mark ? 1 : 0;
            $objects[] = array_filter([
                'id' => $id,
                'type' => $type,
                'refs' => $refs,
                'x' => $type === 'point' || ($type === 'vector' && count($refs) === 1) ? $x : null,
                'y' => $type === 'point' || ($type === 'vector' && count($refs) === 1) ? $y : null,
                'value' => $value,
                'label' => array_key_exists('label', $o) && $o['label'] === '' ? '' : self::text($o['label'] ?? null, 20),
                'style' => $style,
            ], fn ($v) => $v !== null && $v !== []);
        }

        $drawn = array_filter($objects, fn ($o) => empty($o['style']['hidden']) && ! in_array($o['type'], self::MARKS, true));
        if ($drawn === []) {
            return null;
        }

        $view = null;
        if (is_array($f['view'] ?? null)) {
            $x = self::range([$f['view']['xmin'] ?? null, $f['view']['xmax'] ?? null]);
            $y = self::range([$f['view']['ymin'] ?? null, $f['view']['ymax'] ?? null]);
            $view = $x && $y ? ['xmin' => $x[0], 'xmax' => $x[1], 'ymin' => $y[0], 'ymax' => $y[1]] : null;
        }

        // A physics scene's settings, so the physics editor can open the drawing again.
        $scene = is_array($f['scene'] ?? null) ? PhysicsScene::params($f['scene']) : null;

        return array_filter(['objects' => $objects, 'view' => $view, 'scene' => $scene], fn ($v) => $v !== null);
    }

    /**
     * A data table as bars or lines: up to 12 categories, up to 4 series of
     * one value per category (a missing value stays a gap).
     *
     * @return array<string, mixed>|null
     */
    private static function chart(array $f): ?array
    {
        $categories = array_slice(array_values(array_filter(array_map(fn ($c) => self::text($c, 30), self::list($f['categories'] ?? [])), fn ($c) => $c !== null)), 0, 12);
        if ($categories === []) {
            return null;
        }
        $series = [];
        foreach (array_slice(self::list($f['series'] ?? []), 0, 4) as $sr) {
            $values = array_map(fn ($i) => self::number(is_array($sr) ? ($sr['values'][$i] ?? null) : null), array_keys($categories));
            if (array_filter($values, fn ($v) => $v !== null) === []) {
                continue;
            }
            $series[] = array_filter(['label' => self::text($sr['label'] ?? null, 30), 'values' => $values, 'look' => self::look($sr['look'] ?? null)], fn ($v) => $v !== null);
        }
        if ($series === []) {
            return null;
        }

        return array_filter([
            'chart' => ($f['chart'] ?? null) === 'line' ? 'line' : 'bar',
            'categories' => $categories,
            'series' => $series,
            'xlabel' => self::text($f['xlabel'] ?? null, 30),
            'ylabel' => self::text($f['ylabel'] ?? null, 30),
            'show' => (($f['show']['values'] ?? false) === true) ? ['values' => true] : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * A statistics figure (frontend lib/figures/stats.ts): only what the
     * question gives — raw values (≤ 200), up to 4 groups, a class table, up
     * to 12 categories, up to 60 points, or a distribution's parameters. The
     * drawing works out the rest. Null when there is nothing to draw.
     *
     * @return array<string, mixed>|null
     */
    private static function stats(array $f): ?array
    {
        $plot = in_array($f['plot'] ?? null, self::STATS_PLOTS, true) ? $f['plot'] : null;
        if ($plot === null) {
            return null;
        }
        // Data can be large (populations, prices): a wider range than drawings' coordinates.
        $num = fn ($v) => (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) && is_finite((float) $v) && abs((float) $v) <= 1e9
            ? (round((float) $v, 4) == (int) round((float) $v, 4) ? (int) round((float) $v) : round((float) $v, 4)) : null;
        $nums = fn ($list, int $max) => array_slice(array_values(array_filter(array_map($num, self::list($list)), fn ($v) => $v !== null)), 0, $max);

        $out = ['plot' => $plot];
        if ($plot === 'dist') {
            $dist = in_array($f['dist'] ?? null, self::STATS_DISTS, true) ? $f['dist'] : 'normal';
            $out['dist'] = $dist;
            $p = is_array($f['params'] ?? null) ? $f['params'] : [];
            $out['params'] = $dist === 'skew'
                ? self::skewParams($p, $num)
                : ($dist === 'normal'
                    ? array_filter(['mu' => $num($p['mu'] ?? null) ?? 0, 'sigma' => ($s = $num($p['sigma'] ?? null)) !== null && $s > 0 ? $s : 1], fn ($v) => $v !== null)
                    : self::distParams($dist, $p, $num));
            if ($dist !== 'skew' && ($level = $num($p['level'] ?? null)) !== null && $level > 0 && $level < 0.5) {
                $out['params']['level'] = $level;
            }
            if (($f['axis'] ?? null) === 'z') {
                $out['axis'] = 'z';
            }
            $shade = is_array($f['shade'] ?? null) ? $f['shade'] : null;
            if ($dist !== 'skew' && $shade !== null && in_array($shade['mode'] ?? null, self::STATS_SHADES, true)) {
                if ($shade['mode'] === 'points') {
                    // "X = 2 or 3" — discrete distributions only.
                    $k = array_values(array_unique(array_map('intval', array_filter(self::list($shade['k'] ?? []), 'is_numeric'))));
                    if (DistMath::isDiscrete($dist) && $k !== []) {
                        $out['shade'] = ['mode' => 'points', 'k' => array_slice($k, 0, 20)];
                    }
                } else {
                    $a = $num($shade['a'] ?? null);
                    $b = $num($shade['b'] ?? null);
                    $two = in_array($shade['mode'], ['between', 'tails'], true);
                    if ($a !== null && (! $two || $b !== null)) {
                        $out['shade'] = ['mode' => $shade['mode'], 'a' => $a] + ($two ? ['b' => $b] : []);
                    }
                }
            }
            if ($dist !== 'skew' && ($f['cumulative'] ?? false) === true) {
                $out['cumulative'] = true;
            }
            // Up to two more curves over it: another distribution or other parameters.
            if ($dist !== 'skew') {
                $overlay = [];
                foreach (array_slice(self::list($f['overlay'] ?? []), 0, 2) as $o) {
                    if (! is_array($o)) {
                        continue;
                    }
                    $od = in_array($o['dist'] ?? null, self::STATS_DISTS, true) && ($o['dist'] ?? null) !== 'skew' ? $o['dist'] : $dist;
                    $op = $od === 'normal'
                        ? array_filter(['mu' => $num($o['mu'] ?? null), 'sigma' => ($s = $num($o['sigma'] ?? null)) !== null && $s > 0 ? $s : null], fn ($v) => $v !== null)
                        : array_filter(self::distParams($od, $o, $num, false), fn ($v) => $v !== null);
                    $overlay[] = ['dist' => $od] + $op + array_filter(['look' => self::look($o['look'] ?? null)]);
                }
                if ($overlay !== []) {
                    $out['overlay'] = $overlay;
                }
            }
        } else {
            $data = $nums($f['data'] ?? [], 200);
            $groups = [];
            foreach (array_slice(self::list($f['groups'] ?? []), 0, 4) as $g) {
                $values = is_array($g) ? $nums($g['data'] ?? [], 200) : [];
                if ($values !== []) {
                    $groups[] = array_filter(['label' => self::text($g['label'] ?? null, 30), 'data' => $values, 'look' => self::look($g['look'] ?? null)], fn ($v) => $v !== null);
                }
            }
            $freq = is_array($f['freq'] ?? null) ? $f['freq'] : null;
            $counts = $freq !== null ? array_map(fn ($c) => max(0, (int) round((float) $c)), $nums($freq['counts'] ?? [], 12)) : [];
            $width = $freq !== null ? $num($freq['width'] ?? null) : null;
            $cats = [];
            foreach (array_slice(self::list($f['cats'] ?? []), 0, 12) as $c) {
                $value = is_array($c) ? $num($c['value'] ?? null) : null;
                if ($value !== null && $value >= 0) {
                    // A pie slice's own colour and pattern (lib/figures/stats.ts PIE_COLORS, PIE_PATTERNS).
                    $cats[] = ['label' => self::text($c['label'] ?? null, 30) ?? '', 'value' => $value]
                        + (in_array($c['color'] ?? null, self::STATS_COLORS, true) ? ['color' => $c['color']] : [])
                        + (in_array($c['pattern'] ?? null, self::STATS_PATTERNS, true) ? ['pattern' => $c['pattern']] : []);
                }
            }
            $xy = [];
            foreach (array_slice(self::list($f['xy'] ?? []), 0, 60) as $pt) {
                [$x, $y] = is_array($pt) ? [$num($pt[0] ?? $pt['x'] ?? null), $num($pt[1] ?? $pt['y'] ?? null)] : [null, null];
                if ($x !== null && $y !== null) {
                    $xy[] = [$x, $y];
                }
            }

            // Scatter groups: each its own points and look.
            $series = [];
            foreach (array_slice(self::list($f['series'] ?? []), 0, 4) as $sr) {
                $points = [];
                foreach (array_slice(self::list(is_array($sr) ? ($sr['points'] ?? []) : []), 0, 60) as $pt) {
                    [$x, $y] = is_array($pt) ? [$num($pt[0] ?? $pt['x'] ?? null), $num($pt[1] ?? $pt['y'] ?? null)] : [null, null];
                    if ($x !== null && $y !== null) {
                        $points[] = [$x, $y];
                    }
                }
                if ($points !== []) {
                    $series[] = array_filter(['label' => self::text($sr['label'] ?? null, 30), 'points' => $points, 'look' => self::look($sr['look'] ?? null)], fn ($v) => $v !== null);
                }
            }

            $has = match ($plot) {
                'histogram', 'polygon', 'ogive' => ($counts !== [] && $width !== null && $width > 0) || $data !== [],
                'box' => $groups !== [] || $data !== [],
                'dot' => $data !== [] || $cats !== [],
                'stem' => $data !== [],
                'pie' => array_sum(array_column($cats, 'value')) > 0,
                'scatter' => count($xy) >= 2 || count(array_merge(...array_column($series, 'points') ?: [[]])) >= 2,
            };
            if (! $has) {
                return null;
            }
            if (in_array($plot, ['histogram', 'polygon', 'ogive'], true) && $counts !== [] && $width > 0) {
                $out['freq'] = ['from' => $num($freq['from'] ?? null) ?? 0, 'width' => $width, 'counts' => $counts];
            } elseif ($plot === 'box' && $groups !== []) {
                $out['groups'] = $groups;
            } elseif (in_array($plot, ['pie', 'dot'], true) && $cats !== [] && ($plot === 'pie' || $data === [])) {
                $out['cats'] = $cats;
            } elseif ($plot === 'scatter') {
                if ($series !== []) {
                    $out['series'] = $series;
                } else {
                    $out['xy'] = $xy;
                }
            } else {
                $out['data'] = $data;
            }
        }

        $show = [];
        foreach (self::STATS_SHOW as $k) {
            if (is_array($f['show'] ?? null) && (($f['show'][$k] ?? false) === true || in_array($k, $f['show'], true))) {
                $show[$k] = true;
            }
        }

        return $out + array_filter([
            'look' => self::look($f['look'] ?? null),
            'trendLook' => $plot === 'scatter' ? self::look($f['trendLook'] ?? null) : null,
            'show' => $show === [] ? null : $show,
            'xlabel' => self::text($f['xlabel'] ?? null, 30),
            // A curve has no y axis to name.
            'ylabel' => $plot === 'dist' ? null : self::text($f['ylabel'] ?? null, 30),
        ], fn ($v) => $v !== null);
    }

    /** A look with only known values, or null when nothing in it is known. */
    public static function look(mixed $l): ?array
    {
        if (! is_array($l)) {
            return null;
        }
        $out = array_filter([
            'color' => in_array($l['color'] ?? null, self::STATS_COLORS, true) ? $l['color'] : null,
            'marker' => in_array($l['marker'] ?? null, self::LOOK_MARKERS, true) ? $l['marker'] : null,
            'line' => in_array($l['line'] ?? null, self::LOOK_LINES, true) ? $l['line'] : null,
            'pattern' => in_array($l['pattern'] ?? null, self::STATS_PATTERNS, true) ? $l['pattern'] : null,
        ], fn ($v) => $v !== null);

        return $out === [] ? null : $out;
    }

    /**
     * A distribution's own parameters, each clamped like DistMath::params.
     * With $defaults false only the given ones are kept (an overlay changes
     * just what it names).
     *
     * @return array<string, int|float>
     */
    private static function distParams(string $dist, array $p, callable $num, bool $defaults = true): array
    {
        $clamped = DistMath::params($dist, $p);
        $out = [];
        foreach (self::DIST_PARAMS[$dist] ?? [] as $key) {
            if (! $defaults && $num($p[$key] ?? null) === null) {
                continue;
            }
            $v = $clamped[$key];
            $out[$key] = is_float($v) && $v == (int) $v ? (int) $v : (is_float($v) ? round($v, 4) : $v);
        }

        return $out;
    }

    /**
     * A shape's parameters: which shape, how strongly it leans (skewed shapes
     * only), and the numbers written under its mode, median and mean marks.
     *
     * @return array<string, mixed>
     */
    private static function skewParams(array $p, callable $num): array
    {
        $shape = in_array($p['shape'] ?? null, self::STATS_SHAPES, true) ? $p['shape'] : 'symmetric';
        $out = ['shape' => $shape];
        if (in_array($shape, ['left', 'right'], true) && in_array($p['strength'] ?? null, self::STATS_STRENGTHS, true)) {
            $out['strength'] = $p['strength'];
        }
        $at = [];
        foreach (['mode', 'median', 'mean'] as $k) {
            if (is_array($p['at'] ?? null) && ($v = $num($p['at'][$k] ?? null)) !== null) {
                $at[$k] = $v;
            }
        }
        if ($at !== []) {
            $out['at'] = $at;
        }

        return $out;
    }

    /**
     * A fraction drawn (frontend lib/figures/fraction.ts): a strip or a circle
     * cut into 1–24 equal parts, the first `shaded` shaded, 1–4 wholes side by
     * side for a fraction above one. Null when nothing would be shaded or
     * left to compare (no parts).
     *
     * @return array<string, mixed>|null
     */
    private static function fraction(array $f): ?array
    {
        $int = fn ($v) => is_numeric($v) ? (int) round((float) $v) : null;
        $parts = $int($f['parts'] ?? null);
        $wholes = max(1, min(4, $int($f['wholes'] ?? null) ?? 1));
        $shaded = $int($f['shaded'] ?? null);
        if ($parts === null || $parts < 1 || $parts > 24 || $shaded === null || $shaded < 0 || $shaded > $parts * $wholes) {
            return null;
        }

        return ['shape' => ($f['shape'] ?? null) === 'circle' ? 'circle' : 'bar', 'parts' => $parts, 'shaded' => $shaded] + ($wholes > 1 ? ['wholes' => $wholes] : []);
    }

    /**
     * A throw (frontend lib/figures/projectile.ts): speed, angle and height as
     * the problem gives them, g 10 or 9.8, an optional moment to show the
     * velocity at, what is drawn, and names that replace a written value.
     *
     * @return array<string, mixed>|null
     */
    private static function projectile(array $f): ?array
    {
        $v0 = self::number($f['v0'] ?? null);
        $angle = self::number($f['angle'] ?? null);
        if ($v0 === null || $angle === null || $v0 < Kinematics::V0[0] || $v0 > Kinematics::V0[1] || $angle < Kinematics::ANGLE[0] || $angle > Kinematics::ANGLE[1]) {
            return null;
        }
        $h0 = self::number($f['h0'] ?? null);
        $at = self::number($f['at'] ?? null);
        $show = [];
        foreach (['path', 'apex', 'range', 'grid', 'values', 'components'] as $k) {
            if (is_bool($f['show'][$k] ?? null)) {
                $show[$k] = $f['show'][$k];
            }
        }
        $labels = [];
        foreach (['v0', 'angle', 'h0', 'H', 'L', 'v'] as $k) {
            if (($t = self::text($f['labels'][$k] ?? null, 12)) !== null) {
                $labels[$k] = $t;
            }
        }

        return ['v0' => $v0, 'angle' => $angle]
            + ($h0 !== null && $h0 > 0 ? ['h0' => min(Kinematics::H0[1], $h0)] : [])
            + ((float) ($f['g'] ?? 10) === 9.8 ? ['g' => 9.8] : [])
            + ($at !== null && $at >= 0 ? ['at' => $at] : [])
            + ($show !== [] ? ['show' => $show] : [])
            + ($labels !== [] ? ['labels' => $labels] : [])
            + self::unitLang($f);
    }

    /** Names a teacher gave the drawn quantities, by their keys. */
    private static function names(array $f, array $keys): array
    {
        $out = [];
        foreach ((array) ($f['labels'] ?? []) as $k => $v) {
            if (in_array($k, $keys, true) && ($t = self::text($v, 12)) !== null) {
                $out[$k] = $t;
            }
        }

        return $out !== [] ? ['labels' => $out] : [];
    }

    /** The show flags a figure keeps, of those it knows. */
    private static function flags(array $f, array $keys): array
    {
        $show = [];
        foreach ($keys as $k) {
            if (is_bool($f['show'][$k] ?? null)) {
                $show[$k] = $f['show'][$k];
            }
        }

        return $show !== [] ? ['show' => $show] : [];
    }

    /**
     * A wave (frontend lib/figures/wave.ts): transverse against distance or
     * time, or longitudinal; λ and A in m, T in s, and what the student finds.
     *
     * @return array<string, mixed>|null
     */
    private static function wave(array $f): ?array
    {
        $pos = fn ($v) => ($n = self::number($v)) !== null && $n > 0 ? $n : null;
        $length = $pos($f['length'] ?? null);
        $period = $pos($f['period'] ?? null);
        $amplitude = $pos($f['amplitude'] ?? null);
        $wave = ($f['wave'] ?? null) === 'longitudinal' ? 'longitudinal' : 'transverse';
        $axis = $wave === 'transverse' && ($f['axis'] ?? null) === 't' ? 't' : null;
        if (($axis === 't' ? $period : $length) === null) {
            return null;
        }
        $cycles = is_numeric($f['cycles'] ?? null) ? (int) max(1, min(4, round((float) $f['cycles']))) : null;
        $unknown = in_array($f['unknown'] ?? null, Waves::UNKNOWNS, true) ? $f['unknown'] : null;

        return ['wave' => $wave] + ($axis ? ['axis' => $axis] : []) + ($length ? ['length' => $length] : []) + ($period ? ['period' => $period] : [])
            + ($amplitude ? ['amplitude' => $amplitude] : []) + ($cycles ? ['cycles' => $cycles] : []) + ($unknown ? ['unknown' => $unknown] : [])
            + (is_bool($f['cm'] ?? null) ? ['cm' => $f['cm']] : []) + self::names($f, Waves::UNKNOWNS) + self::flags($f, ['values', 'grid', 'dims']) + self::unitLang($f);
    }

    /**
     * A heating or cooling curve (frontend lib/figures/heating.ts): 2–8
     * points (time in min, temperature in °C), time rising.
     *
     * @return array<string, mixed>|null
     */
    private static function heating(array $f): ?array
    {
        $points = [];
        foreach (self::list($f['points'] ?? []) as $p) {
            $t = self::number(is_array($p) ? ($p[0] ?? null) : null);
            $y = self::number(is_array($p) ? ($p[1] ?? null) : null);
            if ($t === null || $y === null || $t < 0 || $y < -273 || ($points !== [] && $t <= end($points)[0])) {
                continue;
            }
            $points[] = [$t, $y];
            if (count($points) === 8) {
                break;
            }
        }
        if (count($points) < 2) {
            return null;
        }

        return ['points' => $points] + (($f['letters'] ?? false) === true ? ['letters' => true] : []) + self::flags($f, ['values', 'grid']) + self::unitLang($f);
    }

    /**
     * Light bending (frontend lib/figures/optics.ts): a ray between two
     * media, through a prism, or an object before one or two thin lenses.
     *
     * @return array<string, mixed>|null
     */
    private static function optics(array $f): ?array
    {
        $index = fn ($v) => ($n = self::number($v)) !== null && $n >= 1 && $n <= 3 ? $n : null;
        $angle = fn ($v) => ($n = self::number($v)) !== null && $n >= 0 && $n < 90 ? $n : null;
        $setup = in_array($f['setup'] ?? null, ['refraction', 'prism', 'lenses'], true) ? $f['setup'] : null;
        $unknown = in_array($f['unknown'] ?? null, Optics::UNKNOWNS, true) ? $f['unknown'] : null;
        $style = self::names($f, ['alpha', 'beta', 'gamma', 'critical', 'n1', 'n2', 'i', 'deviation', 'apex', 'f1', 'f2']) + self::flags($f, ['values', 'reflected']) + self::unitLang($f);
        if ($setup === 'refraction') {
            [$n1, $n2] = [$index($f['n1'] ?? 1) ?? 1, $index($f['n2'] ?? null)];
            if ($n2 === null) {
                return null;
            }
            $unknown = in_array($unknown, ['beta', 'critical'], true) && ($unknown !== 'critical' || $n1 > $n2) ? $unknown : null;

            return ['setup' => 'refraction', 'n1' => $n1, 'n2' => $n2, 'angle' => $angle($f['angle'] ?? null) ?? 40] + ($unknown ? ['unknown' => $unknown] : []) + $style;
        }
        if ($setup === 'prism') {
            $apex = self::number($f['apex'] ?? null);
            $n = $index($f['n'] ?? null);
            if ($apex === null || $apex < 10 || $apex > 90 || $n === null) {
                return null;
            }

            return ['setup' => 'prism', 'apex' => $apex, 'n' => $n, 'angle' => $angle($f['angle'] ?? null) ?? 40] + ($unknown === 'deviation' ? ['unknown' => 'deviation'] : []) + $style;
        }
        if ($setup !== 'lenses') {
            return null;
        }
        $lenses = [];
        foreach (array_slice(self::list($f['lenses'] ?? []), 0, 2) as $l) {
            $x = self::number(is_array($l) ? ($l['x'] ?? null) : null);
            $focal = self::number(is_array($l) ? ($l['f'] ?? null) : null);
            if ($x !== null && $focal !== null && abs($focal) >= 0.1) {
                $lenses[] = ['x' => $x, 'f' => $focal];
            }
        }
        usort($lenses, fn ($a, $b) => $a['x'] <=> $b['x']);
        $ox = self::number($f['object']['x'] ?? null);
        $oh = self::number($f['object']['h'] ?? null);
        if ($lenses === [] || $ox === null || $ox >= $lenses[0]['x']) {
            return null;
        }

        return ['setup' => 'lenses', 'lenses' => $lenses, 'object' => ['x' => $ox, 'h' => $oh !== null && $oh > 0 ? $oh : 4]]
            + ($unknown === 'image' ? ['unknown' => 'image'] : []) + $style;
    }

    /**
     * Pressure in liquids (frontend lib/figures/pressure.ts): connected
     * vessels and a point's depth, a U-tube, a hydraulic press.
     *
     * @return array<string, mixed>|null
     */
    private static function pressure(array $f): ?array
    {
        $setup = in_array($f['setup'] ?? null, ['vessels', 'utube', 'press'], true) ? $f['setup'] : null;
        if ($setup === null) {
            return null;
        }
        $keys = ['vessels' => ['rho', 'depth'], 'utube' => ['rho1', 'rho2', 'h1', 'h2'], 'press' => ['f1', 'f2', 's1', 's2']][$setup];
        $out = ['setup' => $setup];
        foreach ($keys as $k) {
            if (($n = self::number($f[$k] ?? null)) !== null && $n > 0) {
                $out[$k] = $n;
            }
        }
        $unknown = in_array($f['unknown'] ?? null, $setup === 'vessels' ? ['p'] : $keys, true) ? $f['unknown'] : null;
        // All but the one asked (that one is worked out); vessels need their liquid and depth.
        if (count(array_diff($keys, array_keys($out), $unknown ? [$unknown] : [])) > ($setup === 'vessels' ? 0 : 1)) {
            return null;
        }

        return $out + ((float) ($f['g'] ?? 10) === 9.8 ? ['g' => 9.8] : []) + ($unknown ? ['unknown' => $unknown] : [])
            + (is_bool($f['cm'] ?? null) ? ['cm' => $f['cm']] : []) + self::names($f, [...Pressure::UNKNOWNS, 'rho', 'depth']) + self::flags($f, ['values']) + self::unitLang($f);
    }

    /**
     * A circuit with its numbers (frontend lib/figures/ohm.ts): a source and
     * 1–3 resistors in series or parallel.
     *
     * @return array<string, mixed>|null
     */
    private static function ohm(array $f): ?array
    {
        $rs = array_values(array_filter(array_map(fn ($r) => self::number($r), array_slice(self::list($f['resistors'] ?? []), 0, 3)), fn ($r) => $r !== null && $r > 0));
        $u = self::number($f['voltage'] ?? null);
        if ($rs === [] || $u === null || $u <= 0) {
            return null;
        }
        $unknown = in_array($f['unknown'] ?? null, Ohm::UNKNOWNS, true) ? $f['unknown'] : null;
        $unknown = $unknown !== null && preg_match('/^[RI]([1-3])$/', $unknown, $m) && (int) $m[1] > count($rs) ? null : $unknown;

        return ['wiring' => ($f['wiring'] ?? null) === 'parallel' ? 'parallel' : 'series', 'resistors' => $rs, 'voltage' => $u]
            + ($unknown ? ['unknown' => $unknown] : []) + self::names($f, Ohm::UNKNOWNS) + self::flags($f, ['values', 'ammeter', 'voltmeter']) + self::unitLang($f);
    }

    /**
     * A body sliding along a track (frontend lib/figures/energy.ts): its
     * mass, 2–4 points' heights, its speed at the first.
     *
     * @return array<string, mixed>|null
     */
    private static function energy(array $f): ?array
    {
        $m = self::number($f['mass'] ?? null);
        $points = [];
        foreach (array_slice(self::list($f['points'] ?? []), 0, 4) as $p) {
            $h = self::number(is_array($p) ? ($p['h'] ?? null) : null);
            if ($h !== null && $h >= 0) {
                $points[] = ['h' => $h];
            }
        }
        if ($m === null || $m <= 0 || count($points) < 2) {
            return null;
        }
        $speed = self::number($f['speed'] ?? null);
        $unknown = is_string($f['unknown'] ?? null) && preg_match('/^(Ep|Ek|v|h)([A-D])$/', $f['unknown'], $mm) && strpos('ABCD', $mm[2]) < count($points) ? $f['unknown'] : null;

        return ['mass' => $m, 'points' => $points] + ($speed !== null && $speed > 0 ? ['speed' => $speed] : []) + ((float) ($f['g'] ?? 10) === 9.8 ? ['g' => 9.8] : [])
            + ($unknown ? ['unknown' => $unknown] : []) + self::flags($f, ['values', 'bars', 'track']) + self::unitLang($f);
    }

    /**
     * A magnetic field (frontend lib/figures/magnet.ts): a bar magnet, a
     * straight current, a coil; turned round or not; what is left out.
     *
     * @return array<string, mixed>|null
     */
    private static function magnet(array $f): ?array
    {
        $setup = in_array($f['setup'] ?? null, ['bar', 'wire', 'coil'], true) ? $f['setup'] : null;
        if ($setup === null) {
            return null;
        }
        $allowed = ['bar' => ['pole', 'field'], 'wire' => ['field', 'current'], 'coil' => ['pole', 'current']][$setup];

        return ['setup' => $setup] + (($f['flip'] ?? false) === true ? ['flip' => true] : []) + (($f['compass'] ?? false) === true ? ['compass' => true] : [])
            + (in_array($f['unknown'] ?? null, $allowed, true) ? ['unknown' => $f['unknown']] : []) + self::unitLang($f);
    }

    /**
     * Archimedes' force (frontend lib/figures/buoyancy.ts): floating, on a
     * dynamometer, in a measuring cylinder; densities kg/m³, volumes cm³.
     *
     * @return array<string, mixed>|null
     */
    private static function buoyancy(array $f): ?array
    {
        $setup = in_array($f['setup'] ?? null, ['float', 'hang', 'cylinder'], true) ? $f['setup'] : null;
        $out = [];
        foreach (['rho', 'liquid', 'volume', 'p1', 'v1'] as $k) {
            if (($n = self::number($f[$k] ?? null)) !== null && $n > 0) {
                $out[$k] = $n;
            }
        }
        // The body's volume as a problem may give it instead: a cylinder's two levels, a dynamometer's two readings.
        $v2 = self::number($f['v2'] ?? null);
        $p2 = self::number($f['p2'] ?? null);
        if (! isset($out['volume']) && $setup === 'cylinder' && $v2 !== null && isset($out['v1']) && $v2 > $out['v1']) {
            $out['volume'] = $v2 - $out['v1'];
        }
        if (! isset($out['volume']) && $setup === 'hang' && $p2 !== null && isset($out['p1']) && $p2 < $out['p1']) {
            $g = (float) ($f['g'] ?? 10) === 9.8 ? 9.8 : 10.0;
            $out['volume'] = round(($out['p1'] - $p2) / (($out['liquid'] ?? 1000) * $g) * 1e6, 4);
        }
        if ($setup === null || (! isset($out['volume']) && $setup === 'cylinder')) {
            return null;
        }
        $unknown = in_array($f['unknown'] ?? null, Buoyancy::UNKNOWNS, true) ? $f['unknown'] : null;
        // A body in a liquid asked about in words alone ("tamamilə batmış cisim…"): drawn with names, no numbers.
        if (! isset($out['volume'])) {
            return ['setup' => $setup] + array_intersect_key($out, ['rho' => 1, 'liquid' => 1]) + ($unknown ? ['unknown' => $unknown] : [])
                + self::names($f, Buoyancy::UNKNOWNS) + ['show' => ['values' => false]] + self::unitLang($f);
        }

        return ['setup' => $setup] + $out + ((float) ($f['g'] ?? 10) === 9.8 ? ['g' => 9.8] : []) + ($unknown ? ['unknown' => $unknown] : [])
            + self::names($f, Buoyancy::UNKNOWNS) + self::flags($f, ['values']) + self::unitLang($f);
    }

    /**
     * A gas changing state (frontend lib/figures/gas.ts): a first state and
     * up to three isothermal, isobaric or isochoric steps.
     *
     * @return array<string, mixed>|null
     */
    private static function gas(array $f): ?array
    {
        // A number the graph does not need (p on V–T, T on an isotherm) may be left out: the book's 100 kPa, 300 K, 2 L.
        $start = [];
        foreach (['p' => 100, 'V' => 2, 'T' => 300] as $k => $book) {
            $n = self::number($f['start'][$k] ?? null);
            $start[$k] = $n !== null && $n > 0 ? $n : $book;
        }
        $steps = [];
        foreach (array_slice(self::list($f['steps'] ?? []), 0, 3) as $s) {
            $to = self::number(is_array($s) ? ($s['to'] ?? null) : null);
            if ($to !== null && $to > 0 && in_array($s['process'] ?? null, ['isothermal', 'isobaric', 'isochoric'], true)) {
                $steps[] = ['process' => $s['process'], 'to' => $to];
            }
        }
        if ($steps === []) {
            return null;
        }
        // A bare "T" (or p, V) is the last state's.
        $u = is_string($f['unknown'] ?? null) && preg_match('/^[pVT]$/', $f['unknown']) ? $f['unknown'].(count($steps) + 1) : ($f['unknown'] ?? null);
        $unknown = is_string($u) && ($u === 'work' || (preg_match('/^[pVT]([1-4])$/', $u, $m) && (int) $m[1] <= count($steps) + 1)) ? $u : null;

        return ['axes' => in_array($f['axes'] ?? null, ['VT', 'pT'], true) ? $f['axes'] : 'pV', 'start' => $start, 'steps' => $steps]
            + ($unknown ? ['unknown' => $unknown] : []) + self::flags($f, ['values', 'grid']) + self::unitLang($f);
    }

    /**
     * Electric charges (frontend lib/figures/charges.ts): 1–3 point charges
     * (nC, cm), or a uniform field between plates (V, cm, nC).
     *
     * @return array<string, mixed>|null
     */
    private static function charges(array $f): ?array
    {
        // Charges are in nC; one written in coulombs (2.0e-6, as models write a 2 μC charge) is turned into them.
        $nc = fn ($v) => is_numeric($v) && $v != 0 && abs((float) $v) < 1e-3 ? (float) $v * 1e9 : $v;
        $f['charge'] = $nc($f['charge'] ?? null);
        $f['charges'] = array_map(fn ($c) => is_array($c) ? ['q' => $nc($c['q'] ?? null)] + $c : $c, self::list($f['charges'] ?? []));
        $unknown = in_array($f['unknown'] ?? null, Charges::UNKNOWNS, true) ? $f['unknown'] : null;
        $style = self::flags($f, ['values', 'lines']) + self::unitLang($f);
        if (($f['setup'] ?? null) === 'plates') {
            [$u, $d, $q] = [self::number($f['voltage'] ?? null), self::number($f['gap'] ?? null), self::number($f['charge'] ?? null)];
            // A question about the field alone gives no numbers: drawn with names only.
            if ($u === null || $u <= 0 || $d === null || $d <= 0) {
                [$u, $d, $unknown] = [100, 2, null];
                $style = ['show' => ['values' => false]] + $style;
            }

            return ['setup' => 'plates', 'voltage' => $u, 'gap' => $d, 'charge' => $q ?: 2] + (in_array($unknown, ['E', 'F'], true) ? ['unknown' => $unknown] : []) + $style;
        }
        $charges = [];
        foreach (array_slice(self::list($f['charges'] ?? []), 0, 3) as $c) {
            [$x, $y, $q] = [self::number($c['x'] ?? null), self::number($c['y'] ?? null), self::number($c['q'] ?? null)];
            if ($x !== null && $y !== null && $q !== null && $q != 0) {
                $charges[] = ['x' => $x, 'y' => $y, 'q' => $q];
            }
        }
        if ($charges === []) {
            return null;
        }

        return ['setup' => 'points', 'charges' => $charges] + (in_array($unknown, ['F', 'r'], true) && count($charges) > 1 ? ['unknown' => $unknown] : []) + $style;
    }

    /** Positive numbers kept by key, the rest left out. @return array<string, float> */
    private static function positives(array $f, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            if (($n = self::number($f[$k] ?? null)) !== null && $n > 0) {
                $out[$k] = $n;
            }
        }

        return $out;
    }

    /**
     * An oscillator (frontend lib/figures/oscillation.ts): a pendulum or a
     * mass on a spring, with its x–t graph.
     *
     * @return array<string, mixed>|null
     */
    private static function oscillation(array $f): ?array
    {
        $setup = ($f['setup'] ?? null) === 'spring' ? 'spring' : 'pendulum';
        $out = self::positives($f, ['length', 'mass', 'k', 'amplitude']);
        // A period the problem gives in place of the length (or the mass) asked for: worked back.
        $period = self::number($f['period'] ?? null);
        $g = (float) ($f['g'] ?? 10) === 9.8 ? 9.8 : 10.0;
        if ($period !== null && $period > 0) {
            if ($setup === 'pendulum' && ! isset($out['length'])) {
                $out['length'] = round($g * ($period / (2 * M_PI)) ** 2, 6);
            } elseif ($setup === 'spring' && ! isset($out['mass']) && isset($out['k'])) {
                $out['mass'] = round($out['k'] * ($period / (2 * M_PI)) ** 2, 6);
            } elseif ($setup === 'spring' && ! isset($out['k']) && isset($out['mass'])) {
                $out['k'] = round($out['mass'] / ($period / (2 * M_PI)) ** 2, 6);
            }
        }
        $unknown = in_array($f['unknown'] ?? null, ['T', 'f', 'l', 'm', 'k', 'A'], true) ? $f['unknown'] : null;

        return ['setup' => $setup] + $out + ($g === 9.8 ? ['g' => 9.8] : []) + ($unknown ? ['unknown' => $unknown] : []) + self::flags($f, ['values', 'graph']) + self::unitLang($f);
    }

    /**
     * The atom and its nucleus (frontend lib/figures/nucleus.ts): energy
     * levels and transitions, a half-life curve, an α/β decay chain.
     *
     * @return array<string, mixed>|null
     */
    private static function nucleus(array $f): ?array
    {
        $setup = in_array($f['setup'] ?? null, ['levels', 'decay', 'chain'], true) ? $f['setup'] : null;
        $unknown = is_string($f['unknown'] ?? null) && in_array($f['unknown'], ['E', 'N', 'T', 'Z', 'A'], true) ? $f['unknown'] : null;
        $style = ($unknown ? ['unknown' => $unknown] : []) + self::flags($f, ['values']) + self::unitLang($f);
        if ($setup === 'levels') {
            $levels = array_values(array_filter(array_map(fn ($v) => self::number($v), array_slice(self::list($f['levels'] ?? []), 0, 6)), fn ($v) => $v !== null && $v < 0));
            $tr = [];
            foreach (array_slice(self::list($f['transitions'] ?? []), 0, 4) as $t) {
                if (is_array($t) && is_numeric($t['from'] ?? null) && is_numeric($t['to'] ?? null) && (int) $t['from'] !== (int) $t['to']) {
                    $tr[] = ['from' => (int) $t['from'], 'to' => (int) $t['to']];
                }
            }

            return ['setup' => 'levels'] + (count($levels) >= 2 ? ['levels' => $levels] : []) + ($tr !== [] ? ['transitions' => $tr] : []) + $style;
        }
        if ($setup === 'decay') {
            $out = self::positives($f, ['n0', 'half', 'at']);

            return isset($out['half']) ? ['setup' => 'decay'] + $out + (in_array($f['unit'] ?? null, ['s', 'min', 'h', 'd', 'y'], true) ? ['unit' => $f['unit']] : []) + $style : null;
        }
        if ($setup !== 'chain') {
            return null;
        }
        $steps = array_values(array_filter(array_slice(self::list($f['steps'] ?? []), 0, 5), fn ($s) => in_array($s, ['alpha', 'beta'], true)));
        [$z, $a] = [self::number($f['z'] ?? null), self::number($f['a'] ?? null)];

        return $z && $a && $steps !== [] ? ['setup' => 'chain', 'z' => (int) $z, 'a' => (int) $a, 'steps' => $steps] + $style : null;
    }

    /**
     * Two bodies colliding along a line (frontend lib/figures/collision.ts).
     *
     * @return array<string, mixed>|null
     */
    private static function collision(array $f): ?array
    {
        $m = array_map(fn ($v) => self::number($v), array_slice(self::list($f['masses'] ?? []), 0, 2));
        $v = array_map(fn ($x) => self::number($x) ?? 0, array_slice(self::list($f['before'] ?? []), 0, 2));
        if (count($m) < 2 || in_array(null, $m, true) || min($m) <= 0 || count($v) < 2) {
            return null;
        }
        $unknown = in_array($f['unknown'] ?? null, ['u', 'u1', 'u2', 'p'], true) ? $f['unknown'] : null;

        return ['masses' => $m, 'before' => $v] + (($f['stick'] ?? false) === true ? ['stick' => true] : []) + ($unknown ? ['unknown' => $unknown] : []) + self::flags($f, ['values']) + self::unitLang($f);
    }

    /**
     * A body going round a circle (frontend lib/figures/circular.ts).
     *
     * @return array<string, mixed>|null
     */
    private static function circular(array $f): ?array
    {
        $out = self::positives($f, ['radius', 'speed', 'period']);
        $unknown = in_array($f['unknown'] ?? null, ['v', 'a', 'T', 'f', 'omega', 'R'], true) ? $f['unknown'] : null;
        // A question about the period or frequency alone states no radius: the circle is drawn with names only.
        $flags = self::flags($f, ['values']);
        if (! isset($out['radius'])) {
            if (! isset($out['period']) && ! isset($out['speed'])) {
                return null;
            }
            $out = ['radius' => 1.0] + $out;
            $flags = ['show' => ['values' => false]];
        }

        return $out + ($unknown ? ['unknown' => $unknown] : []) + $flags + self::unitLang($f);
    }

    /**
     * A measuring instrument (frontend lib/figures/instrument.ts): its scale
     * and what it shows.
     *
     * @return array<string, mixed>|null
     */
    private static function instrument(array $f): ?array
    {
        $kind = in_array($f['instrument'] ?? null, Instruments::KINDS, true) ? $f['instrument'] : null;
        $value = self::number($f['value'] ?? null);
        if ($kind === null || $value === null) {
            return null;
        }
        $out = ['instrument' => $kind, 'value' => $value];
        foreach (['min', 'max', 'step', 'minor', 'start'] as $k) {
            if (($n = self::number($f[$k] ?? null)) !== null && ($k === 'min' || $k === 'start' || $n > 0)) {
                $out[$k] = $n;
            }
        }
        // A scale that does not hold the reading is the default one.
        if (isset($out['min'], $out['max']) && ($out['max'] <= $out['min'] || $value < $out['min'] || $value > $out['max'])) {
            unset($out['min'], $out['max'], $out['step'], $out['minor']);
        }

        return $out + (in_array($f['unknown'] ?? null, ['reading', 'division'], true) ? ['unknown' => $f['unknown']] : []) + self::unitLang($f);
    }

    /**
     * A model of the atom (frontend lib/figures/atommodel.ts): Thomson's,
     * Rutherford's, Bohr's with an electron's jump.
     *
     * @return array<string, mixed>|null
     */
    private static function atommodel(array $f): ?array
    {
        $model = in_array($f['model'] ?? null, ['thomson', 'rutherford', 'bohr'], true) ? $f['model'] : null;
        if ($model === null) {
            return null;
        }
        $out = ['model' => $model];
        if ($model === 'bohr') {
            foreach (['from', 'to', 'orbits'] as $k) {
                if (is_numeric($f[$k] ?? null) && (int) $f[$k] >= 1 && (int) $f[$k] <= 5) {
                    $out[$k] = (int) $f[$k];
                }
            }
        }

        return $out + self::unitLang($f);
    }

    /** Magnetic forces and induction (frontend lib/figures/emforce.ts). @return array<string, mixed>|null */
    private static function emforce(array $f): ?array
    {
        $setup = in_array($f['setup'] ?? null, ['current', 'charge', 'induction', 'transformer'], true) ? $f['setup'] : null;
        if ($setup === null) {
            return null;
        }
        // Only what each set-up draws: a field and a direction, a magnet's pole and motion, a transformer's turns.
        $out = ['setup' => $setup] + self::positives($f, match ($setup) {
            'current' => ['b', 'i', 'l'], 'charge' => ['b', 'speed'], 'transformer' => ['n1', 'n2', 'u1'], default => [],
        });
        if ($setup === 'charge' && ($q = self::number($f['q'] ?? null)) !== null && $q != 0) {
            $out['q'] = $q;
        }
        $keys = match ($setup) {
            'induction' => ['pole' => ['N', 'S'], 'motion' => ['in', 'out']], 'transformer' => [], default => ['field' => ['in', 'out'], 'dir' => ['left', 'right', 'up', 'down']],
        };
        foreach ($keys as $k => $allowed) {
            if (in_array($f[$k] ?? null, $allowed, true)) {
                $out[$k] = $f[$k];
            }
        }

        return $out + (in_array($f['unknown'] ?? null, EmForce::UNKNOWNS, true) ? ['unknown' => $f['unknown']] : []) + self::flags($f, ['values']) + self::unitLang($f);
    }

    /** Electric power (frontend lib/figures/power.ts). @return array<string, mixed>|null */
    private static function power(array $f): ?array
    {
        $setup = ($f['setup'] ?? null) === 'meter' ? 'meter' : 'lamp';
        $out = ['setup' => $setup] + self::positives($f, $setup === 'meter' ? ['before', 'after', 'price'] : ['u', 'i', 't']);
        if ($setup === 'meter' && (! isset($out['before'], $out['after']) || $out['after'] < $out['before'])) {
            return null;
        }

        return $out + (in_array($f['unknown'] ?? null, ['P', 'I', 'U', 'R', 'W', 'used', 'cost'], true) ? ['unknown' => $f['unknown']] : []) + self::flags($f, ['values']) + self::unitLang($f);
    }

    /** Sound (frontend lib/figures/sound.ts). @return array<string, mixed>|null */
    private static function sound(array $f): ?array
    {
        if (($f['setup'] ?? null) === 'compare') {
            $waves = [];
            foreach (array_slice(self::list($f['waves'] ?? []), 0, 3) as $w) {
                if (($a = self::number($w['amplitude'] ?? null)) > 0 && ($fr = self::number($w['frequency'] ?? null)) > 0) {
                    $waves[] = ['amplitude' => $a, 'frequency' => $fr];
                }
            }

            return count($waves) >= 2 ? ['setup' => 'compare', 'waves' => $waves] + self::unitLang($f) : null;
        }
        $out = self::positives($f, ['distance', 'time', 'speed']);
        if (! isset($out['distance']) && ! isset($out['time'])) {
            return null;
        }

        return ['setup' => 'echo'] + $out + (in_array($f['unknown'] ?? null, ['s', 't', 'v'], true) ? ['unknown' => $f['unknown']] : []) + self::flags($f, ['values']) + self::unitLang($f);
    }

    /** Heat transfer (frontend lib/figures/heat.ts). @return array<string, mixed>|null */
    private static function heat(array $f): ?array
    {
        $setup = in_array($f['setup'] ?? null, ['conduction', 'convection', 'radiation', 'calorimeter'], true) ? $f['setup'] : null;
        if ($setup !== 'calorimeter') {
            return $setup ? ['setup' => $setup] + self::unitLang($f) : null;
        }
        $bodies = [];
        foreach (array_slice(self::list($f['bodies'] ?? []), 0, 2) as $b) {
            [$m, $c, $t] = [self::number($b['m'] ?? null), self::number($b['c'] ?? null), self::number($b['t'] ?? null)];
            if ($m > 0 && $c > 0 && $t !== null) {
                $bodies[] = ['m' => $m, 'c' => $c, 't' => $t];
            }
        }

        // A calorimeter asked about in words alone: drawn with names, no numbers.
        if (count($bodies) !== 2) {
            return ['setup' => 'calorimeter', 'show' => ['values' => false]] + self::unitLang($f);
        }

        return ['setup' => 'calorimeter', 'bodies' => $bodies] + (in_array($f['unknown'] ?? null, ['t', 'Q'], true) ? ['unknown' => $f['unknown']] : []) + self::flags($f, ['values']) + self::unitLang($f);
    }

    /** Vectors (frontend lib/figures/vectors.ts). @return array<string, mixed>|null */
    private static function vectors(array $f): ?array
    {
        $setup = in_array($f['setup'] ?? null, ['add', 'components', 'river'], true) ? $f['setup'] : 'add';
        $vs = [];
        foreach (array_slice(self::list($f['vectors'] ?? []), 0, $setup === 'components' ? 1 : 2) as $v) {
            if (($s = self::number($v['size'] ?? null)) > 0) {
                $vs[] = ['size' => $s, 'angle' => self::number($v['angle'] ?? null) ?? 0];
            }
        }
        if (count($vs) < ($setup === 'components' ? 1 : 2)) {
            return null;
        }

        return ['setup' => $setup, 'vectors' => $vs] + (($f['rule'] ?? null) === 'triangle' ? ['rule' => 'triangle'] : []) + (($f['quantity'] ?? null) === 'v' ? ['quantity' => 'v'] : [])
            + (in_array($f['unknown'] ?? null, ['R', 'angle', 'x', 'y'], true) ? ['unknown' => $f['unknown']] : []) + self::flags($f, ['values', 'grid']) + self::unitLang($f);
    }

    /** A whole number in a range, or null. */
    private static function within(mixed $v, int $lo, int $hi): ?int
    {
        return is_int($n = self::number($v)) && $n >= $lo && $n <= $hi ? $n : null;
    }

    /** A number in a range, or null. */
    private static function between(mixed $v, float $lo, float $hi): int|float|null
    {
        return ($n = self::number($v)) !== null && $n >= $lo && $n <= $hi ? $n : null;
    }

    /** The planets, one perhaps marked "?" (frontend lib/figures/solar.ts). @return array<string, mixed> */
    private static function solar(array $f): array
    {
        return ['view' => ($f['view'] ?? null) === 'sizes' ? 'sizes' : 'orbits'] + (($f['labels'] ?? null) === 'numbers' ? ['labels' => 'numbers'] : [])
            + (($m = self::within($f['mark'] ?? null, 1, 8)) !== null ? ['mark' => $m] : []) + self::unitLang($f);
    }

    /** The Moon's phases or an eclipse (frontend lib/figures/moon.ts). @return array<string, mixed> */
    private static function moon(array $f): array
    {
        if (($f['setup'] ?? null) === 'eclipse') {
            return ['setup' => 'eclipse', 'eclipse' => ($f['eclipse'] ?? null) === 'lunar' ? 'lunar' : 'solar'] + (($f['ask'] ?? null) === true ? ['ask' => true] : []) + self::unitLang($f);
        }

        return ['setup' => 'phases'] + (($m = self::within($f['mark'] ?? null, 1, 8)) !== null ? ['mark' => $m] : []) + (($f['seen'] ?? null) === false ? ['seen' => false] : []) + self::unitLang($f);
    }

    /** The seasons, day and night, time zones (frontend lib/figures/earth.ts). @return array<string, mixed> */
    private static function earth(array $f): array
    {
        $setup = in_array($f['setup'] ?? null, ['daynight', 'zones'], true) ? $f['setup'] : 'seasons';
        $out = ['setup' => $setup];
        if ($setup === 'seasons') {
            return $out + (($m = self::within($f['mark'] ?? null, 1, 4)) !== null ? ['mark' => $m] : []) + self::unitLang($f);
        }
        if ($setup === 'daynight') {
            $out += ['date' => in_array($f['date'] ?? null, ['december', 'equinox'], true) ? $f['date'] : 'june'] + (($lat = self::between($f['lat'] ?? null, -90, 90)) !== null ? ['lat' => $lat] : []);
        } else {
            foreach (['lonA', 'lonB'] as $k) {
                if (($lon = self::between($f[$k] ?? null, -180, 180)) !== null) {
                    $out[$k] = $lon;
                }
            }
            foreach (['nameA', 'nameB'] as $k) {
                if (($name = self::text($f[$k] ?? null, 40)) !== null) {
                    $out[$k] = $name;
                }
            }
            $out += (($t = self::between($f['time'] ?? null, 0, 24)) !== null ? ['time' => $t] : []) + (($f['rule'] ?? null) === 'zone' ? ['rule' => 'zone'] : []);
        }
        $unknowns = $setup === 'daynight' ? ['day', 'night'] : ['time', 'dt'];

        return $out + (in_array($f['unknown'] ?? null, $unknowns, true) ? ['unknown' => $f['unknown']] : []) + self::flags($f, ['values']) + self::unitLang($f);
    }

    /** The Dippers, star trails, the celestial sphere (frontend lib/figures/sky.ts). @return array<string, mixed> */
    private static function sky(array $f): array
    {
        $setup = in_array($f['setup'] ?? null, ['trails', 'sphere'], true) ? $f['setup'] : 'dipper';
        if ($setup === 'dipper') {
            return ['setup' => 'dipper'] + (($t = self::between($f['turn'] ?? null, -3600, 3600)) ? ['turn' => fmod(fmod($t, 360) + 360, 360)] : []) + (($f['ask'] ?? null) === true ? ['ask' => true] : []) + self::flags($f, ['names']) + self::unitLang($f);
        }
        $out = ['setup' => $setup] + ($setup === 'trails'
            ? (($h = self::between($f['hours'] ?? null, 0.01, 48)) !== null ? ['hours' => $h] : [])
            : (($lat = self::between($f['lat'] ?? null, 0, 90)) !== null ? ['lat' => $lat] : []) + (($dec = self::between($f['dec'] ?? null, -90, 90)) !== null ? ['dec' => $dec] : []));
        $unknowns = $setup === 'trails' ? ['angle', 'hours'] : ['h', 'phi', 'delta', 'pole'];

        return $out + (in_array($f['unknown'] ?? null, $unknowns, true) ? ['unknown' => $f['unknown']] : []) + self::flags($f, ['values']) + self::unitLang($f);
    }

    /** Kepler's laws (frontend lib/figures/kepler.ts). @return array<string, mixed> */
    private static function kepler(array $f): array
    {
        $setup = in_array($f['setup'] ?? null, ['areas', 'third'], true) ? $f['setup'] : 'orbit';
        $out = ['setup' => $setup] + match ($setup) {
            'orbit' => self::positives($f, ['rp', 'ra']) + (($f['unit'] ?? null) === 'mkm' ? ['unit' => 'mkm'] : []),
            'areas' => ($e = self::between($f['e'] ?? null, 0, 0.9)) !== null ? ['e' => $e] : [],
            default => self::positives($f, ['a1', 't1', 'a2', 't2']),
        };
        if ($setup === 'third') {
            $names = array_map(fn ($n) => self::text($n, 30) ?? '', array_slice(array_values(self::list($f['names'] ?? [])), 0, 2));
            if (array_filter($names) !== []) {
                $out['names'] = $names;
            }
        }
        $unknowns = ['orbit' => ['a', 'e', 'rp', 'ra'], 'areas' => ['ratio'], 'third' => ['T2', 'a2']][$setup];

        return $out + (in_array($f['unknown'] ?? null, $unknowns, true) ? ['unknown' => $f['unknown']] : []) + self::flags($f, ['values']) + self::unitLang($f);
    }

    /** The language a physics figure spells its units in (lib/figures/units.ts), when it has one. */
    private static function unitLang(array $f): array
    {
        return in_array($f['lang'] ?? null, ['az', 'ru', 'en'], true) ? ['lang' => $f['lang']] : [];
    }

    /** The physics figures that write units themselves. */
    public const UNIT_KINDS = ['machine', 'projectile', 'motion', 'wave', 'heating', 'optics', 'pressure', 'ohm', 'energy', 'magnet', 'buoyancy', 'gas', 'charges', 'oscillation', 'nucleus', 'collision', 'circular', 'instrument', 'emforce', 'power', 'sound', 'heat', 'vectors', 'solar', 'moon', 'earth', 'sky', 'kepler'];

    /**
     * A physics figure with its units spelt in a test's language
     * ("Azerbaijani", "ru"…), unless it already has one; other figures as
     * they are.
     *
     * @param  array<string, mixed>  $figure
     * @return array<string, mixed>
     */
    public static function withUnitsIn(array $figure, string $language): array
    {
        $lang = match (true) {
            (bool) preg_match('/^(az|azerbaijani|azərbaycan)/i', $language) => 'az',
            (bool) preg_match('/^(ru|russian|рус)/iu', $language) => 'ru',
            (bool) preg_match('/^(en|english)/i', $language) => 'en',
            default => null,
        };

        return $lang !== null && empty($figure['lang']) && in_array($figure['kind'] ?? null, self::UNIT_KINDS, true) ? $figure + ['lang' => $lang] : $figure;
    }

    /**
     * A simple machine (frontend lib/figures/machine.ts): a lever with up to
     * four forces, pulleys, an inclined plane — or a spring — and what the
     * student finds. A given
     * the drawing does not keep is turned into one it does: a pulley's pull
     * into its load, a spring's stretch into its k or force.
     *
     * @return array<string, mixed>|null
     */
    private static function machine(array $f): ?array
    {
        $pos = fn ($v) => ($n = self::number($v)) !== null && $n > 0 ? $n : null;
        $unknown = in_array($f['unknown'] ?? null, Machines::UNKNOWNS, true) ? $f['unknown'] : null;
        $machine = $f['machine'] ?? null;
        // How it is written, whatever the machine: values and measuring lines shown, masses or weights, cm or m,
        // the teacher's own names, the language of the units.
        $show = [];
        foreach (['values', 'dims'] as $k) {
            if (is_bool($f['show'][$k] ?? null)) {
                $show[$k] = $f['show'][$k];
            }
        }
        $labels = [];
        foreach ((array) ($f['labels'] ?? []) as $k => $v) {
            if ((in_array($k, Machines::UNKNOWNS, true) || $k === 'weight') && ($t = self::text($v, 12)) !== null) {
                $labels[$k] = $t;
            }
        }
        $style = ($show !== [] ? ['show' => $show] : [])
            + (($f['mass'] ?? false) === true && $machine !== 'spring' ? ['mass' => true] : [])
            + ((float) ($f['g'] ?? 10) === 9.8 ? ['g' => 9.8] : [])
            + (is_bool($f['cm'] ?? null) ? ['cm' => $f['cm']] : [])
            + ($labels !== [] ? ['labels' => $labels] : [])
            + self::unitLang($f);
        $eta = $pos($f['efficiency'] ?? null);
        $eta = $eta !== null && $eta < 100 ? max(Machines::EFFICIENCY[0], $eta) : null;
        $effort = $pos($f['effort'] ?? null);
        $ask = fn (array $allowed) => in_array($unknown, $allowed, true) ? ['unknown' => $unknown] : [];

        if ($machine === 'pulley') {
            $setup = in_array($f['setup'] ?? null, ['fixed', 'movable', 'tackle'], true) ? $f['setup'] : 'fixed';
            $ropes = $setup === 'tackle' ? (int) max(Machines::ROPES[0], min(Machines::ROPES[1], round((float) ($f['ropes'] ?? 4)))) : null;
            $n = $ropes ?? ($setup === 'movable' ? 2 : 1);
            $load = $pos($f['load'] ?? null);
            // What is found comes from the pull the problem gives: F·n·η = mg.
            if ($unknown === 'load' && $effort !== null) {
                $load = $effort * $n * ($eta ?? 100) / 100;
            } elseif ($unknown === 'eta' && $effort !== null && $load !== null) {
                $eta = min(100, $load / $n / $effort * 100);
            }
            if ($load === null) {
                return null;
            }

            return ['machine' => 'pulley', 'setup' => $setup] + ($ropes !== null ? ['ropes' => $ropes] : []) + ['load' => round($load, 4)]
                + ($eta !== null && $eta < 100 ? ['efficiency' => round($eta, 4)] : []) + $ask(['effort', 'load', 'eta']) + $style;
        }

        if ($machine === 'incline' || $machine === 'wheel') {
            // A slope is l long and h high; a wheel and axle has radii R and r: the pull is mg·(h/l or r/R) / η.
            [$long, $short] = $machine === 'incline' ? ['length', 'height'] : ['radius', 'axle'];
            [$kl, $ks] = $machine === 'incline' ? ['l', 'h'] : ['R', 'r'];
            [$l, $h, $load] = [$pos($f[$long] ?? null), $pos($f[$short] ?? null), $pos($f['load'] ?? null)];
            $e = ($eta ?? 100) / 100;
            if ($effort !== null) {
                if ($unknown === 'load' && $l && $h) {
                    $load = $effort * $l * $e / $h;
                } elseif ($unknown === $ks && $l && $load) {
                    $h = $effort * $l * $e / $load;
                } elseif ($unknown === $kl && $h && $load) {
                    $l = $load * $h / ($effort * $e);
                } elseif ($unknown === 'eta' && $l && $h && $load) {
                    $eta = min(100, $load * $h / $l / $effort * 100);
                }
            }
            if (! $l || ! $h || ! $load || $h >= $l || $l > 100) {
                return null;
            }

            return ['machine' => $machine, $long => round($l, 4), $short => round($h, 4), 'load' => round($load, 4)]
                + ($eta !== null && $eta < 100 ? ['efficiency' => round($eta, 4)] : []) + $ask(['effort', 'load', $kl, $ks, 'eta']) + $style;
        }

        if ($machine === 'spring') {
            [$k, $force, $x] = [$pos($f['k'] ?? null), $pos($f['force'] ?? null), $pos($f['x'] ?? null)];
            if ($unknown === 'k' && $force !== null && $x !== null) {
                $k = $force / $x;
            } elseif ($unknown === 'force' && $k !== null && $x !== null) {
                $force = $k * $x;
            } elseif ($force === null && $k !== null && $x !== null) {
                $force = $k * $x;
            } elseif ($k === null && $force !== null && $x !== null) {
                $k = $force / $x;
            }
            if ($k === null || $force === null) {
                return null;
            }

            return ['machine' => 'spring', 'view' => ($f['view'] ?? null) === 'graph' ? 'graph' : 'hang', 'k' => round($k, 4), 'force' => round($force, 4)]
                + $ask(['k', 'x', 'force']) + $style;
        }

        if ($machine !== 'lever') {
            return null;
        }
        $length = $pos($f['length'] ?? null);
        if ($length === null || $length > 100) {
            return null;
        }
        $pivot = self::number($f['pivot'] ?? null);
        $pivot = $pivot === null ? $length / 2 : max(0, min($length, $pivot));
        $forces = [];
        foreach (array_slice(self::list($f['forces'] ?? []), 0, Machines::MAX_FORCES) as $g) {
            $at = self::number(is_array($g) ? ($g['at'] ?? null) : null);
            // The unknown force's own size is worked out; any placeholder will do.
            $size = $pos(is_array($g) ? ($g['size'] ?? null) : null) ?? 1;
            if ($at === null || $at < 0 || $at > $length) {
                continue;
            }
            $forces[] = ['at' => $at, 'size' => $size] + (! empty($g['box']) ? ['box' => true] : (! empty($g['up']) ? ['up' => true] : []));
        }
        if (count($forces) < 2) {
            return null;
        }
        usort($forces, fn ($a, $b) => $a['at'] <=> $b['at']);
        $unknown = $unknown !== null && preg_match('/^[Fl]([1-4])$/', $unknown, $m) && (int) $m[1] <= count($forces) ? $unknown : null;
        $lever = ['machine' => 'lever', 'length' => $length, 'pivot' => $pivot, 'forces' => $forces]
            + ($unknown !== null ? ['unknown' => $unknown] : []) + $style;
        // A force to find pointing the way that cannot balance the lever (the model's slip) is turned round.
        if ($unknown !== null && $unknown[0] === 'F' && Machines::facts($lever)['value'] === null) {
            $i = (int) substr($unknown, 1) - 1;
            if (empty($forces[$i]['box'])) {
                $turned = $lever;
                $turned['forces'][$i] = ['at' => $forces[$i]['at'], 'size' => $forces[$i]['size']] + (empty($forces[$i]['up']) ? ['up' => true] : []);
                if (Machines::facts($turned)['value'] !== null) {
                    return $turned;
                }
            }
        }

        return $lever;
    }

    /**
     * A motion graph (frontend lib/figures/motion.ts): s, v or a against time
     * through 2–8 points with time rising, and on a v–t graph a stretch whose
     * area (the distance) is shaded.
     *
     * @return array<string, mixed>|null
     */
    private static function motion(array $f): ?array
    {
        $points = [];
        foreach (self::list($f['points'] ?? []) as $p) {
            $t = self::number(is_array($p) ? ($p[0] ?? null) : null);
            $y = self::number(is_array($p) ? ($p[1] ?? null) : null);
            if ($t === null || $y === null || $t < 0 || $t > 1000 || abs($y) > 1000 || ($points !== [] && $t <= end($points)[0])) {
                continue;
            }
            $points[] = [$t, $y];
            if (count($points) === Kinematics::MAX_POINTS) {
                break;
            }
        }
        if (count($points) < 2) {
            return null;
        }
        $graph = in_array($f['graph'] ?? null, ['s', 'v', 'a'], true) ? $f['graph'] : 'v';
        $shade = null;
        if ($graph === 'v' && is_array($f['shade'] ?? null)) {
            $a = self::number($f['shade'][0] ?? null);
            $b = self::number($f['shade'][1] ?? null);
            $shade = $a !== null && $b !== null && $b > $a ? [$a, $b] : null;
        }
        $show = [];
        foreach (['grid', 'values'] as $k) {
            if (is_bool($f['show'][$k] ?? null)) {
                $show[$k] = $f['show'][$k];
            }
        }

        return ['graph' => $graph, 'points' => $points] + ($shade !== null ? ['shade' => $shade] : []) + ($show !== [] ? ['show' => $show] : []) + self::unitLang($f);
    }

    /**
     * A Venn diagram (frontend lib/figures/venn.ts): two or three named sets,
     * long ovals or circles; words or numbers in the parts, shaded parts, an
     * optional named box around everything.
     *
     * @return array<string, mixed>|null
     */
    private static function venn(array $f): ?array
    {
        $sets = array_map(fn ($s) => self::text($s, 40) ?? '', array_slice(self::list($f['sets'] ?? []), 0, 3));
        if (count($sets) < 2) {
            return null;
        }
        $known = count($sets) === 3 ? VennMath::REGIONS3 : VennMath::REGIONS2;
        $regions = [];
        foreach ((array) ($f['regions'] ?? []) as $r => $items) {
            if (! in_array($r, $known, true)) {
                continue;
            }
            $lines = array_values(array_filter(array_map(fn ($t) => self::text(is_numeric($t) ? (string) $t : $t, 120), array_slice(self::list($items), 0, 12))));
            if ($lines !== []) {
                $regions[$r] = $lines;
            }
        }
        $shade = array_values(array_unique(array_filter(self::list($f['shade'] ?? []), fn ($r) => in_array($r, $known, true))));
        $universe = array_key_exists('universe', $f) && $f['universe'] !== null && $f['universe'] !== false ? (self::text($f['universe'], 40) ?? '') : null;

        return ['sets' => $sets]
            + (($f['shape'] ?? null) === 'circle' ? ['shape' => 'circle'] : [])
            + ($regions !== [] ? ['regions' => $regions] : [])
            + ($shade !== [] ? ['shade' => $shade] : [])
            + ($universe !== null ? ['universe' => $universe] : []);
    }

    /**
     * A diagram from the library (frontend lib/figures/diagram.ts): a known
     * drawing and its numbered parts (each once, numbers 1–40 each once),
     * checked against the catalogue (Diagrams); answers
     * are short names keyed by a numbered part.
     *
     * @return array<string, mixed>|null
     */
    private static function diagram(array $f): ?array
    {
        $def = Diagrams::get($f['id'] ?? null);
        if ($def === null) {
            return null;
        }
        $numbered = [];
        $seenN = [];
        foreach (array_slice(self::list($f['numbered'] ?? []), 0, 40) as $x) {
            $part = is_array($x) ? ($x['part'] ?? null) : null;
            $n = is_array($x) && is_numeric($x['n'] ?? null) ? (int) $x['n'] : 0;
            if (! is_string($part) || ! isset($def['parts'][$part]) || isset($numbered[$part]) || $n < 1 || $n > 40 || isset($seenN[$n])) {
                continue;
            }
            $numbered[$part] = ['part' => $part, 'n' => $n];
            $seenN[$n] = true;
        }
        $answers = [];
        foreach ((array) ($f['answers'] ?? []) as $part => $name) {
            if (isset($numbered[$part]) && ($name = self::text($name, 60)) !== null) {
                $answers[$part] = $name;
            }
        }

        return ['id' => $f['id'], 'numbered' => array_values($numbered)]
            + (in_array($f['labels'] ?? null, ['names', 'blanks'], true) ? ['labels' => $f['labels']] : [])
            + (in_array($f['lang'] ?? null, ['ru', 'en'], true) ? ['lang' => $f['lang']] : [])
            + ($answers !== [] ? ['answers' => $answers] : []);
    }

    /**
     * The periodic table (frontend lib/figures/periodic.ts): a view, the
     * element of the one-element view, marks on elements 1–118 (a tint, a
     * number 1–40 each once, hidden) and what to show.
     *
     * @return array<string, mixed>|null
     */
    private static function periodic(array $f): ?array
    {
        $view = in_array($f['view'] ?? null, ['main', 'cell'], true) ? $f['view'] : null;
        $marks = [];
        $numbers = [];
        foreach (array_slice(self::list($f['marks'] ?? []), 0, 118) as $m) {
            $z = is_array($m) && is_numeric($m['z'] ?? null) ? (int) $m['z'] : 0;
            if ($z < 1 || $z > 118 || isset($marks[$z])) {
                continue;
            }
            $mark = ['z' => $z];
            if (in_array($m['color'] ?? null, ['yellow', 'blue', 'green', 'red'], true)) {
                $mark['color'] = $m['color'];
            }
            $n = is_numeric($m['n'] ?? null) ? (int) $m['n'] : 0;
            if ($n >= 1 && $n <= 40 && ! isset($numbers[$n])) {
                $mark['n'] = $numbers[$n] = $n;
            }
            if (! empty($m['hidden'])) {
                $mark['hidden'] = true;
            }
            if (count($mark) > 1) {
                $marks[$z] = $mark;
            }
        }
        $show = array_filter([
            'mass' => isset($f['show']['mass']) ? (bool) $f['show']['mass'] : null,
            'names' => isset($f['show']['names']) && $f['show']['names'] === false ? false : null,
            'colors' => ! empty($f['show']['colors']) ? true : null,
        ], fn ($v) => $v !== null);
        $z = is_numeric($f['z'] ?? null) && (int) $f['z'] >= 1 && (int) $f['z'] <= 118 ? (int) $f['z'] : null;

        return ($view !== null ? ['view' => $view] : [])
            + ($view === 'cell' ? ['z' => $z ?? 6] : [])
            + ($marks !== [] ? ['marks' => array_values($marks)] : [])
            + ($show !== [] ? ['show' => $show] : [])
            + (($f['groups'] ?? null) === 'roman' ? ['groups' => 'roman'] : [])
            + (in_array($f['lang'] ?? null, ['ru', 'en'], true) ? ['lang' => $f['lang']] : []);
    }

    /**
     * One atom or ion (frontend lib/figures/atom.ts): Z, a charge of −3…+3
     * (never more than Z), a mass number from Z to 300, the view (shells
     * by default) and what to show.
     *
     * @return array<string, mixed>|null
     */
    private static function atom(array $f): ?array
    {
        $z = is_numeric($f['z'] ?? null) ? (int) $f['z'] : 0;
        if ($z < 1 || $z > 118) {
            return null;
        }
        $charge = is_numeric($f['charge'] ?? null) ? max(-3, min(3, $z, (int) round((float) $f['charge']))) : 0;
        $mass = is_numeric($f['massNumber'] ?? null) && (int) $f['massNumber'] == $f['massNumber'] ? (int) $f['massNumber'] : 0;
        $view = in_array($f['view'] ?? null, ['config', 'orbitals', 'lewis'], true) ? $f['view'] : null;
        $show = array_filter([
            'nucleus' => isset($f['show']['nucleus']) && $f['show']['nucleus'] === false ? false : null,
            'symbol' => isset($f['show']['symbol']) && $f['show']['symbol'] === false ? false : null,
            'hideCounts' => ! empty($f['show']['hideCounts']) ? true : null,
        ], fn ($v) => $v !== null);

        return ['z' => $z]
            + ($charge !== 0 ? ['charge' => $charge] : [])
            + ($mass >= $z && $mass <= 300 ? ['massNumber' => $mass] : [])
            + ($view !== null ? ['view' => $view] : [])
            + ($show !== [] ? ['show' => $show] : [])
            + (in_array($f['lang'] ?? null, ['ru', 'en'], true) ? ['lang' => $f['lang']] : [])
            // Drawn from the Fizika section: it opens there again.
            + (($f['physics'] ?? false) === true ? ['physics' => true] : []);
    }

    /**
     * The molecule library (frontend lib/figures/molecule.ts MOLECULES): id =>
     * [atoms, bonds], so a mark can only point at an atom or bond that exists.
     * Keep in step with the frontend (molecule.test.ts checks the library).
     */
    public const MOLECULES = [
        'h2' => [2, 1],
        'o2' => [2, 1],
        'n2' => [2, 1],
        'cl2' => [2, 1],
        'hcl' => [2, 1],
        'h2o' => [3, 2],
        'h2o2' => [4, 3],
        'co2' => [3, 2],
        'so2' => [3, 2],
        'nh3' => [4, 3],
        'h2so4' => [7, 6],
        'hno3' => [5, 4],
        'h3po4' => [8, 7],
        'ch4' => [5, 4],
        'c2h6' => [8, 7],
        'c3h8' => [11, 10],
        'c4h10' => [14, 13],
        'isobutane' => [14, 13],
        'c2h4' => [6, 5],
        'c2h2' => [4, 3],
        'benzene' => [12, 12],
        'ch3cl' => [5, 4],
        'ccl4' => [5, 4],
        'ch3oh' => [6, 5],
        'c2h5oh' => [9, 8],
        'glycerol' => [14, 13],
        'hcho' => [4, 3],
        'ch3cho' => [7, 6],
        'ch3cooh' => [8, 7],
        'glycine' => [10, 9],
        'glucose' => [24, 23],
    ];

    /** The molecules that also have an electron-dot (Lewis) formula. */
    public const MOLECULES_LEWIS = ['h2', 'o2', 'n2', 'cl2', 'hcl', 'h2o', 'co2', 'nh3', 'ch4'];

    /**
     * A molecule (frontend lib/figures/molecule.ts): a library id, a view
     * (structural by default, a ball-and-stick model, or electron dots where
     * the molecule has them), marks on atoms or bonds — a number 1–40 or
     * hidden ("?") — and whether the name and formula are written under it.
     * An id outside the library is no figure at all.
     */
    private static function molecule(array $f): ?array
    {
        $id = is_string($f['id'] ?? null) ? $f['id'] : '';
        if (! isset(self::MOLECULES[$id])) {
            return null;
        }
        [$atoms, $bonds] = self::MOLECULES[$id];
        $view = match ($f['view'] ?? null) {
            'ballstick' => 'ballstick',
            'lewis' => in_array($id, self::MOLECULES_LEWIS, true) ? 'lewis' : null,
            default => null,
        };

        $marks = [];
        $numbers = [];
        foreach (array_slice(self::list($f['marks'] ?? []), 0, 80) as $m) {
            if (! is_array($m)) {
                continue;
            }
            $atom = is_numeric($m['atom'] ?? null) ? (int) $m['atom'] : -1;
            $bond = is_numeric($m['bond'] ?? null) ? (int) $m['bond'] : -1;
            if ($atom >= 0 && $atom < $atoms) {
                $key = "a$atom";
                $mark = ['atom' => $atom];
            } elseif ($bond >= 0 && $bond < $bonds) {
                $key = "b$bond";
                $mark = ['bond' => $bond];
            } else {
                continue;
            }
            if (isset($marks[$key])) {
                continue;
            }
            $n = is_numeric($m['n'] ?? null) ? (int) $m['n'] : 0;
            if ($n >= 1 && $n <= 40 && ! isset($numbers[$n])) {
                $mark['n'] = $numbers[$n] = $n;
            }
            if (! empty($m['hidden'])) {
                $mark['hidden'] = true;
            }
            if (count($mark) > 1) {
                $marks[$key] = $mark;
            }
        }
        $show = array_filter([
            'name' => ! empty($f['show']['name']) ? true : null,
            'formula' => ! empty($f['show']['formula']) ? true : null,
        ], fn ($v) => $v !== null);

        return ['id' => $id]
            + ($view !== null ? ['view' => $view] : [])
            + ($marks !== [] ? ['marks' => array_values($marks)] : [])
            + ($show !== [] ? ['show' => $show] : [])
            + (in_array($f['lang'] ?? null, ['ru', 'en'], true) ? ['lang' => $f['lang']] : []);
    }

    /** Solubility table ions (frontend lib/figures/solubility.ts CATIONS / ANIONS), in the books' order. */
    private const SOL_CATIONS = ['H+', 'Li+', 'K+', 'Na+', 'NH4+', 'Ba2+', 'Ca2+', 'Mg2+', 'Sr2+', 'Al3+', 'Cr3+', 'Fe2+', 'Fe3+', 'Ni2+', 'Co2+', 'Mn2+', 'Zn2+', 'Ag+', 'Hg2+', 'Pb2+', 'Sn2+', 'Cu2+'];

    private const SOL_ANIONS = ['OH-', 'F-', 'Cl-', 'Br-', 'I-', 'S2-', 'SO32-', 'SO42-', 'NO3-', 'PO43-', 'CO32-', 'SiO32-', 'CH3COO-'];

    /** The metal activity series (frontend lib/figures/activity.ts SERIES); "H2" is hydrogen. */
    private const ACTIVITY_SERIES = ['Li', 'K', 'Ba', 'Ca', 'Na', 'Mg', 'Al', 'Mn', 'Zn', 'Cr', 'Fe', 'Ni', 'Sn', 'Pb', 'H2', 'Cu', 'Hg', 'Ag', 'Pt', 'Au'];

    private const TABLE_MARK_COLORS = ['yellow', 'blue', 'green', 'red'];

    /**
     * A cell mark's colour, number and "?" (shared by the chemistry tables):
     * numbers 1–40, each used once; null when nothing is left.
     *
     * @param  array<string, mixed>  $m
     * @param  array<int, int>  $numbers  numbers already taken, updated
     * @return array<string, mixed>
     */
    private static function tableMark(array $m, array &$numbers): array
    {
        $mark = [];
        $n = is_numeric($m['n'] ?? null) ? (int) $m['n'] : 0;
        if ($n >= 1 && $n <= 40 && ! isset($numbers[$n])) {
            $mark['n'] = $numbers[$n] = $n;
        }
        if (! empty($m['hidden'])) {
            $mark['hidden'] = true;
        }
        if (in_array($m['color'] ?? null, self::TABLE_MARK_COLORS, true)) {
            $mark['color'] = $m['color'];
        }

        return $mark;
    }

    /**
     * Solubility table (frontend lib/figures/solubility.ts): the whole table,
     * or the picked rows and columns ("part"); cells marked by their ions.
     *
     * @return array<string, mixed>
     */
    private static function solubility(array $f): ?array
    {
        $part = ($f['view'] ?? null) === 'part';
        $pick = fn (array $all, mixed $chosen) => array_values(array_filter($all, fn ($id) => in_array($id, self::list($chosen), true)));
        $cations = $part ? $pick(self::SOL_CATIONS, $f['cations'] ?? []) : [];
        $anions = $part ? $pick(self::SOL_ANIONS, $f['anions'] ?? []) : [];

        $marks = [];
        $numbers = [];
        foreach (array_slice(self::list($f['marks'] ?? []), 0, 300) as $m) {
            if (! is_array($m) || ! in_array($m['cation'] ?? null, self::SOL_CATIONS, true) || ! in_array($m['anion'] ?? null, self::SOL_ANIONS, true)) {
                continue;
            }
            $key = $m['cation'].'|'.$m['anion'];
            if (isset($marks[$key])) {
                continue;
            }
            $mark = self::tableMark($m, $numbers);
            if ($mark !== []) {
                $marks[$key] = ['cation' => $m['cation'], 'anion' => $m['anion']] + $mark;
            }
        }

        return ($part ? ['view' => 'part'] : [])
            + ($cations !== [] ? ['cations' => $cations] : [])
            + ($anions !== [] ? ['anions' => $anions] : [])
            + ($marks !== [] ? ['marks' => array_values($marks)] : [])
            + (isset($f['show']['colors']) && $f['show']['colors'] === false ? ['show' => ['colors' => false]] : [])
            + (in_array($f['lang'] ?? null, ['ru', 'en'], true) ? ['lang' => $f['lang']] : []);
    }

    /**
     * Metal activity series (frontend lib/figures/activity.ts): one line or
     * two, all metals or a subset (two at least), marks by symbol.
     *
     * @return array<string, mixed>
     */
    private static function activity(array $f): ?array
    {
        $symbols = array_values(array_filter(self::ACTIVITY_SERIES, fn ($s) => in_array($s, self::list($f['symbols'] ?? []), true)));
        if (count($symbols) < 2 || count($symbols) === count(self::ACTIVITY_SERIES)) {
            $symbols = [];
        }

        $marks = [];
        $numbers = [];
        foreach (array_slice(self::list($f['marks'] ?? []), 0, 40) as $m) {
            $s = is_array($m) ? ($m['symbol'] ?? null) : null;
            if (! in_array($s, self::ACTIVITY_SERIES, true) || isset($marks[$s]) || ($symbols !== [] && ! in_array($s, $symbols, true))) {
                continue;
            }
            $mark = self::tableMark($m, $numbers);
            if ($mark !== []) {
                $marks[$s] = ['symbol' => $s] + $mark;
            }
        }

        return (($f['view'] ?? null) === 'wrap' ? ['view' => 'wrap'] : [])
            + ($symbols !== [] ? ['symbols' => $symbols] : [])
            + ($marks !== [] ? ['marks' => array_values($marks)] : [])
            + (! empty($f['show']['bands']) ? ['show' => ['bands' => true]] : [])
            + (in_array($f['lang'] ?? null, ['ru', 'en'], true) ? ['lang' => $f['lang']] : []);
    }

    /**
     * pH scale (frontend lib/figures/ph.ts): up to 12 pointers at a pH 0–14
     * (to a tenth), each with a short name and/or a number.
     *
     * @return array<string, mixed>
     */
    private static function ph(array $f): ?array
    {
        $markers = [];
        $numbers = [];
        foreach (array_slice(self::list($f['markers'] ?? []), 0, 12) as $m) {
            $ph = is_array($m) ? self::number($m['ph'] ?? null) : null;
            if ($ph === null || $ph < 0 || $ph > 14) {
                continue;
            }
            $ph = round((float) $ph, 1);
            $marker = ['ph' => $ph == (int) $ph ? (int) $ph : $ph];
            $label = self::text($m['label'] ?? null, 30);
            if ($label !== null) {
                $marker['label'] = $label;
            }
            $n = is_numeric($m['n'] ?? null) ? (int) $m['n'] : 0;
            if ($n >= 1 && $n <= 40 && ! isset($numbers[$n])) {
                $marker['n'] = $numbers[$n] = $n;
            }
            $markers[] = $marker;
        }
        $show = array_filter([
            'indicators' => ! empty($f['show']['indicators']) ? true : null,
            'words' => isset($f['show']['words']) && $f['show']['words'] === false ? false : null,
        ], fn ($v) => $v !== null);

        return ($markers !== [] ? ['markers' => $markers] : [])
            + ($show !== [] ? ['show' => $show] : [])
            + (in_array($f['lang'] ?? null, ['ru', 'en'], true) ? ['lang' => $f['lang']] : []);
    }

    /**
     * Music (frontend lib/figures/music.ts): a stave, a piano or a guitar,
     * whichever `view` shows; the other views' work is kept for when the
     * teacher switches back. Pitches are respelled the standard way ("f#4" →
     * "F#4"); anything that is not a pitch, a value or a place is dropped.
     *
     * @return array<string, mixed>|null
     */
    private static function music(array $f): ?array
    {
        $view = in_array($f['view'] ?? null, ['stave', 'piano', 'guitar'], true) ? $f['view'] : null;
        if ($view === null) {
            return null;
        }
        $out = ['view' => $view];
        if (($f['names'] ?? null) === 'letters') {
            $out['names'] = 'letters';
        }
        if (in_array($f['lang'] ?? null, ['ru', 'en'], true)) {
            $out['lang'] = $f['lang'];
        }
        $int = fn ($v, int $lo, int $hi) => is_numeric($v) ? max($lo, min($hi, (int) round((float) $v))) : null;
        $pitch = function ($p) {
            $n = MusicMath::normalize($p);

            // Within a piano's reach.
            return $n !== null && MusicMath::midi(MusicMath::parse($n)) >= 21 && MusicMath::midi(MusicMath::parse($n)) <= 108 ? $n : null;
        };

        if (is_array($f['stave'] ?? null)) {
            $st = $f['stave'];
            $items = [];
            foreach (array_slice(self::list($st['items'] ?? []), 0, 32) as $it) {
                $t = is_array($it) ? ($it['t'] ?? null) : null;
                $d = in_array($it['d'] ?? null, MusicMath::DURATIONS, true) ? $it['d'] : null;
                if ($t === 'note') {
                    $p = array_values(array_unique(array_filter(array_map($pitch, array_slice(self::list($it['p'] ?? []), 0, 4)))));
                    if ($p === [] || $d === null) {
                        continue;
                    }
                    $label = self::text($it['label'] ?? null, 6);
                    $items[] = ['t' => 'note', 'p' => $p, 'd' => $d] + (! empty($it['dot']) ? ['dot' => true] : []) + ($label !== null ? ['label' => $label] : []);
                } elseif ($t === 'rest' && $d !== null) {
                    $items[] = ['t' => 'rest', 'd' => $d] + (! empty($it['dot']) ? ['dot' => true] : []);
                } elseif ($t === 'bar' || $t === 'slot') {
                    $items[] = ['t' => $t];
                }
            }
            $time = in_array($st['time'] ?? null, MusicMath::TIMES, true) ? $st['time'] : null;
            $out['stave'] = ['clef' => ($st['clef'] ?? null) === 'bass' ? 'bass' : 'treble', 'key' => $int($st['key'] ?? 0, -7, 7) ?? 0]
                + ($time !== null ? ['time' => $time] : [])
                + ['items' => $items]
                + (($st['labels'] ?? null) === 'all' ? ['labels' => 'all'] : []);
        }
        if (is_array($f['piano'] ?? null)) {
            $pn = $f['piano'];
            $from = MusicMath::parse($pitch($pn['from'] ?? null) ?? 'C4');
            $marked = array_values(array_unique(array_filter(array_map($pitch, array_slice(self::list($pn['marked'] ?? []), 0, 24)))));
            $out['piano'] = ['from' => MusicMath::format(['step' => $from['step'], 'alter' => 0, 'octave' => $from['octave']]), 'octaves' => $int($pn['octaves'] ?? 1, 1, 3) ?? 1, 'marked' => $marked]
                + (in_array($pn['labels'] ?? null, ['marked', 'all'], true) ? ['labels' => $pn['labels']] : []);
        }
        if (is_array($f['guitar'] ?? null)) {
            $g = $f['guitar'];
            $neck = ($g['view'] ?? null) === 'neck';
            $marks = [];
            foreach (array_slice(self::list($g['marks'] ?? []), 0, 12) as $m) {
                $sNo = is_array($m) ? $int($m['s'] ?? null, 0, 7) : null;
                $fNo = is_array($m) ? $int($m['f'] ?? null, -1, 25) : null;
                if ($sNo === null || $sNo < 1 || $sNo > 6 || $fNo === null || $fNo < 1 || $fNo > 24) {
                    continue;
                }
                $label = self::text($m['label'] ?? null, 3);
                $marks[] = ['s' => $sNo, 'f' => $fNo] + ($label !== null ? ['label' => $label] : []);
            }
            $strings = fn ($v) => array_values(array_unique(array_filter(array_map(fn ($x) => $int($x, 0, 7), self::list($v)), fn ($x) => $x !== null && $x >= 1 && $x <= 6)));
            $out['guitar'] = ['view' => $neck ? 'neck' : 'box', 'start' => $int($g['start'] ?? 0, 0, 15) ?? 0, 'frets' => $int($g['frets'] ?? ($neck ? 12 : 4), 3, 12) ?? 4, 'marks' => $marks]
                + (($open = $strings($g['open'] ?? [])) !== [] ? ['open' => $open] : [])
                + (($muted = $strings($g['muted'] ?? [])) !== [] ? ['muted' => $muted] : []);
            $b = $g['barre'] ?? null;
            if (is_array($b) && ($bf = $int($b['f'] ?? null, 1, 24)) !== null) {
                $out['guitar']['barre'] = ['f' => $bf, 'from' => $int($b['from'] ?? 6, 1, 6) ?? 6, 'to' => $int($b['to'] ?? 1, 1, 6) ?? 1];
            }
        }

        // Notes drawn over it in violet: a key on the answer sheet, a student's answer in their results.
        if (is_array($f['extra'] ?? null)) {
            $extra = [];
            foreach (array_slice(self::list($f['extra']), 0, 12) as $chord) {
                $c = array_values(array_filter(array_map(fn ($p) => is_string($p) && preg_match('/^[1-6]:\d{1,2}$/', $p) ? $p : $pitch($p), array_slice(self::list($chord), 0, 6))));
                if ($c !== []) {
                    $extra[] = $c;
                }
            }
            if ($extra !== []) {
                $out['extra'] = $extra;
            }
        }

        // The view shown must have something to draw on.
        return isset($out[$view]) ? $out : null;
    }

    /**
     * A map (frontend lib/figures/map.ts): an area — "world", a named area or
     * a country's code — known to MapUnits, by countries, its regions or
     * Azerbaijan's economic regions;
     * units coloured or numbered by id; markers by longitude and latitude.
     *
     * @return array<string, mixed>|null
     */
    private static function map(array $f): ?array
    {
        $area = is_string($f['area'] ?? null) ? $f['area'] : null;
        if ($area === null || ! MapUnits::isArea($area)) {
            return null;
        }
        $detail = MapUnits::detail($area, $f['detail'] ?? null);
        $units = MapUnits::units($area, $detail);

        $fills = [];
        foreach (array_slice(self::list($f['fills'] ?? []), 0, 60) as $x) {
            $id = is_array($x) && is_string($x['id'] ?? null) ? $x['id'] : null;
            $fill = is_array($x) ? self::fill($x['fill'] ?? null) : null;
            if ($id !== null && isset($units[$id]) && $fill !== null) {
                $fills[$id] = ['id' => $id, 'fill' => $fill];
            }
        }
        $numbered = [];
        foreach (array_slice(self::list($f['numbered'] ?? []), 0, 30) as $x) {
            $id = is_array($x) && is_string($x['id'] ?? null) ? $x['id'] : null;
            $n = is_array($x) && is_int($x['n'] ?? null) ? $x['n'] : null;
            if ($id !== null && isset($units[$id]) && $n !== null && $n >= 1 && $n <= 99) {
                $numbered[$id] = ['id' => $id, 'n' => $n];
            }
        }
        $markers = [];
        foreach (array_slice(self::list($f['markers'] ?? []), 0, 20) as $m) {
            $lon = is_array($m) ? self::number($m['lon'] ?? null) : null;
            $lat = is_array($m) ? self::number($m['lat'] ?? null) : null;
            if ($lon === null || $lat === null || abs($lon) > 180 || abs($lat) > 90) {
                continue;
            }
            $markers[] = array_filter([
                'lon' => $lon,
                'lat' => $lat,
                'label' => self::text($m['label'] ?? null, 40),
                'kind' => in_array($m['kind'] ?? null, self::MAP_MARKERS, true) ? $m['kind'] : null,
            ], fn ($v) => $v !== null);
        }

        return array_filter([
            'area' => $area,
            'detail' => $detail !== 'countries' ? $detail : null,
            'style' => in_array($f['style'] ?? null, self::MAP_STYLES, true) ? $f['style'] : null,
            'names' => ($f['names'] ?? null) === true ? true : null,
            'fills' => $fills ? array_values($fills) : null,
            'numbered' => $numbered ? array_values($numbered) : null,
            'markers' => $markers ?: null,
            // Every capital in view: with names, or only their marks.
            'capitals' => in_array($f['capitals'] ?? null, ['dots', 'names'], true) ? $f['capitals'] : null,
            'rivers' => ($f['rivers'] ?? null) === true ? true : null,
            'lakes' => ($f['lakes'] ?? null) === true ? true : null,
            // Borders are drawn unless turned off.
            'borders' => ($f['borders'] ?? null) === false ? false : null,
            'view' => self::mapView($f['view'] ?? null),
            'lang' => in_array($f['lang'] ?? null, ['az', 'ru', 'en'], true) ? $f['lang'] : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * Where a map is looked at, as the teacher left it: its middle (longitude,
     * latitude) and how close (1/8 to 16 times), rounded. Without one, or with
     * one that is just the whole map, nothing is kept.
     *
     * @return array{lon: float, lat: float, k: float}|null
     */
    private static function mapView(mixed $v): ?array
    {
        if (! is_array($v)) {
            return null;
        }
        $lon = self::number($v['lon'] ?? null);
        $lat = self::number($v['lat'] ?? null);
        $k = self::number($v['k'] ?? null);
        if ($lon === null || $lat === null || $k === null || abs($lon) > 180 || abs($lat) > 90 || $k < 0.125 || $k > 16) {
            return null;
        }

        return ['lon' => round((float) $lon, 3), 'lat' => round((float) $lat, 3), 'k' => round((float) $k, 2)];
    }

    public const CIRCUIT_PARTS = ['battery', 'resistor', 'rheostat', 'lamp', 'switch', 'ammeter', 'voltmeter', 'capacitor'];

    /**
     * A circuit by its parts: in series with the source, a group of
     * parallel branches, voltmeters across labelled parts ("" the source).
     *
     * @return array<string, mixed>|null
     */
    private static function circuit(array $f): ?array
    {
        $parts = fn (mixed $list, int $max) => array_slice(array_values(array_filter(array_map(
            fn ($p) => is_array($p) && in_array($p['type'] ?? null, self::CIRCUIT_PARTS, true) ? array_filter([
                'type' => $p['type'],
                'label' => self::text($p['label'] ?? null, 20),
                'open' => $p['type'] === 'switch' && ($p['open'] ?? false) === true ? true : null,
            ], fn ($v) => $v !== null) : null,
            self::list($list),
        ))), 0, $max);

        $main = $parts($f['main'] ?? [], 8);
        $branches = array_slice(array_values(array_filter(array_map(fn ($b) => $parts($b, 4), self::list($f['branches'] ?? [])))), 0, 4);
        if ($main === [] && $branches === []) {
            return null;
        }
        $meters = [];
        foreach (array_slice(self::list($f['meters'] ?? []), 0, 3) as $m) {
            if (is_array($m) && is_string($m['across'] ?? null)) {
                $meters[] = array_filter(['across' => self::text($m['across'], 12) ?? '', 'label' => self::text($m['label'] ?? null, 12)], fn ($v) => $v !== null);
            }
        }

        return array_filter(['main' => $main, 'branches' => $branches, 'meters' => $meters], fn ($v) => $v !== []);
    }

    /** @return array<string, mixed>|null */
    private static function solid(array $f): ?array
    {
        $shape = $f['shape'] ?? null;
        if (! in_array($shape, self::SOLIDS, true)) {
            return null;
        }

        $dims = [];
        foreach (self::DIMS as $key) {
            $n = self::number($f['dims'][$key] ?? null);
            if ($n !== null && $n > 0 && $n <= 1000) {
                $dims[$key] = $n;
            }
        }

        $labels = [];
        foreach (self::LABELS as $key) {
            $text = self::text($f['labels'][$key] ?? null, 20);
            if ($text !== null) {
                $labels[$key] = $text;
            }
        }

        $show = [];
        foreach (['hidden', 'radius', 'height', 'diagonal'] as $key) {
            if (is_bool($f['show'][$key] ?? null)) {
                $show[$key] = $f['show'][$key];
            }
        }

        $view = null;
        $azimuth = self::number($f['view']['azimuth'] ?? null);
        $elevation = self::number($f['view']['elevation'] ?? null);
        if ($azimuth !== null && $elevation !== null) {
            $view = ['azimuth' => max(-180, min(180, $azimuth)), 'elevation' => max(-89, min(89, $elevation))];
        }

        return array_filter([
            'shape' => $shape,
            'dims' => $dims,
            'labels' => $labels,
            'show' => $show,
            'view' => $view,
            'explore' => ($f['explore'] ?? false) === true ? true : null,
            'fill' => self::fill($f['fill'] ?? null),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * A stored picture (FigurePictures): only a name that class made, its
     * size, and the credit a found picture's license requires.
     *
     * @return array<string, mixed>|null
     */
    private static function image(array $f): ?array
    {
        $file = $f['file'] ?? null;
        if (! is_string($file) || ! FigurePictures::validName($file)) {
            return null;
        }
        $w = self::number($f['width'] ?? null);
        $h = self::number($f['height'] ?? null);
        $credit = is_array($f['credit'] ?? null) ? array_filter([
            'author' => self::text($f['credit']['author'] ?? null, 80),
            'license' => self::text($f['credit']['license'] ?? null, 40),
            'source_url' => is_string($f['credit']['source_url'] ?? null) && preg_match('#^https://[^\s"<>]{1,300}$#', $f['credit']['source_url']) ? $f['credit']['source_url'] : null,
        ], fn ($v) => $v !== null) : [];

        return array_filter([
            'file' => $file,
            'width' => $w !== null && $w > 0 ? (int) $w : null,
            'height' => $h !== null && $h > 0 ? (int) $h : null,
            'credit' => $credit,
            'query' => self::text($f['query'] ?? null, 120),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** @return array<string, mixed>|null */
    private static function shape(array $f): ?array
    {
        $shape = $f['shape'] ?? null;
        if (! in_array($shape, self::SHAPES, true)) {
            return null;
        }

        $dims = [];
        foreach (['a', 'b', 'c', 'r', 'h'] as $key) {
            $n = self::number($f['dims'][$key] ?? null);
            if ($n !== null && $n > 0 && $n <= 1000) {
                $dims[$key] = $n;
            }
        }
        $n = self::number($f['dims']['n'] ?? null);
        if ($n !== null && $n >= 3 && $n <= 12) {
            $dims['n'] = (int) round($n);
        }
        $angle = self::number($f['dims']['angle'] ?? null);
        if ($angle !== null && $angle > 0 && $angle < 180) {
            $dims['angle'] = $angle;
        }

        // Corners a teacher dragged: 3 to 12 points, each a finite pair.
        $points = [];
        foreach (array_slice(self::list($f['points'] ?? []), 0, 12) as $p) {
            $x = is_array($p) ? self::number($p[0] ?? null) : null;
            $y = is_array($p) ? self::number($p[1] ?? null) : null;
            if ($x === null || $y === null) {
                $points = [];
                break;
            }
            $points[] = [$x, $y];
        }
        if (count($points) < 3 || $shape === 'circle') {
            $points = [];
        }

        $texts = fn (string $key, int $max) => array_map(
            fn ($t) => self::text($t, 20) ?? '',
            array_slice(self::list($f[$key] ?? []), 0, $max),
        );
        $trim = fn (array $list) => array_reverse(array_values(array_reduce(
            array_reverse($list),
            fn (array $carry, string $t) => $carry === [] && $t === '' ? [] : [...$carry, $t],
            [],
        )));

        $show = [];
        foreach (['diagonal', 'radius', 'diameter', 'height', 'chord'] as $key) {
            if (is_bool($f['show'][$key] ?? null)) {
                $show[$key] = $f['show'][$key];
            }
        }

        return array_filter([
            'shape' => $shape,
            'dims' => $dims,
            'points' => $points,
            'vertices' => $trim($texts('vertices', 12)),
            'sides' => $trim($texts('sides', 13)),
            'angles' => $trim($texts('angles', 12)),
            'show' => $show,
            'fill' => self::fill($f['fill'] ?? null),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * Side labels that agree with the drawing. A model sometimes writes the
     * right numbers on the wrong sides ("8 sm" on a hypotenuse of 10). When
     * every number on the figure fits exactly the side of that length, the
     * labels are moved there (the unnumbered ones, like "?", fill the sides
     * left, in order); when the numbers cannot be placed, the figure is
     * dropped: a figure that contradicts its question is worse than none.
     *
     * For generated figures only — a teacher may draw one not to scale.
     *
     * @param  array<string, mixed>|null  $figure  a cleaned figure
     * @return array<string, mixed>|null
     */
    public static function reconcileSideLabels(?array $figure): ?array
    {
        if (($figure['kind'] ?? null) !== 'shape' || empty($figure['sides']) || ! empty($figure['points'])) {
            return $figure;
        }
        // A triangle's sides named a, b, c go opposite A, B, C, as textbooks name
        // them (AB = c, BC = a, CA = b) – a model sometimes writes b on AB, or on
        // a right triangle's hypotenuse when the legs are a and b.
        $three = array_slice(array_pad($figure['sides'], 3, ''), 0, 3);
        $vertices = $figure['vertices'] ?? ['A', 'B', 'C'];
        $letters = array_values(array_filter($three, fn ($l) => $l !== ''));
        if (in_array($figure['shape'], ['triangle', 'right_triangle'], true) && array_slice($vertices, 0, 3) === ['A', 'B', 'C']
            && count($letters) >= 2 && array_diff($letters, ['a', 'b', 'c']) === [] && count(array_unique($letters)) === count($letters)) {
            $place = ['c' => 0, 'a' => 1, 'b' => 2];
            $moved = ['', '', ''];
            foreach ($letters as $l) {
                $moved[$place[$l]] = $l;
            }
            if ($moved !== $three) {
                Log::info('figure: repaired, side letters moved opposite their corners', ['from' => $three, 'to' => $moved]);
                $figure['sides'] = [...$moved, ...array_slice($figure['sides'], 3)];

                return $figure;
            }
        }
        // Written angles shape the figure (the renderer builds it from them);
        // the lengths below do not model that, so such figures are left as they are.
        // (A right triangle's "90°" only says where the right angle is.)
        foreach ($figure['angles'] ?? [] as $angle) {
            $marksRightAngle = $figure['shape'] === 'right_triangle' && str_contains((string) $angle, '90');
            if (preg_match('/\d/', (string) $angle) && ! $marksRightAngle) {
                return $figure;
            }
        }
        $lengths = self::sideLengths($figure);
        if ($lengths === null) {
            return $figure;
        }
        $n = count($lengths);
        $labels = array_pad(array_slice($figure['sides'], 0, $n), $n, '');
        $extra = array_slice($figure['sides'], $n);
        $number = function (string $label): ?float {
            return preg_match('/\d+(?:[.,]\d+)?/', $label, $m) ? (float) str_replace(',', '.', $m[0]) : null;
        };
        $fits = fn (?float $v, float $len) => $v !== null && abs($v - $len) <= max(0.02 * $len, 0.01);

        $numbered = array_filter($labels, fn ($l) => $number($l) !== null);
        $ok = true;
        foreach ($numbered as $i => $l) {
            $ok = $ok && $fits($number($l), $lengths[$i]);
        }
        if ($ok) {
            return $figure;
        }

        // Place each number on a free side of its length; then the rest, in order.
        $placed = array_fill(0, $n, null);
        foreach ($numbered as $l) {
            $slot = null;
            foreach ($lengths as $i => $len) {
                if ($placed[$i] === null && $fits($number($l), $len)) {
                    $slot = $i;
                    break;
                }
            }
            if ($slot === null) {
                Log::info('figure: dropped, side labels contradict the drawing', ['shape' => $figure['shape'], 'sides' => $labels, 'lengths' => array_map(fn ($x) => round($x, 2), $lengths)]);

                return null;
            }
            $placed[$slot] = $l;
        }
        $rest = array_values(array_diff_key($labels, $numbered));
        foreach ($placed as $i => $l) {
            if ($l === null) {
                $placed[$i] = array_shift($rest) ?? '';
            }
        }
        $figure['sides'] = [...$placed, ...$extra];
        Log::info('figure: repaired, side labels moved to the sides they measure', ['shape' => $figure['shape'], 'from' => $labels, 'to' => $placed]);

        return $figure;
    }

    /**
     * A triangle with a height drawn, made to say what its question says.
     * The renderer drops the height from C to AB, so the side the question
     * calls the base ("oturacağı 12 sm", "основание 8 см", "base of 10 m")
     * must be AB and carry that value, the height its label ("h", or its
     * given value). When the model wrote the base elsewhere (on a hypotenuse,
     * on a side of another length), the triangle is rebuilt on AB with C
     * placed as the question describes: above the base for an ordinary one,
     * beyond B for an obtuse one (the base is then drawn extended to the
     * foot), straight above B for a right one (the side BC is the height).
     * Figures the text does not pin down this way are returned as they are.
     *
     * @param  array<string, mixed>|null  $figure  a cleaned figure
     * @return array<string, mixed>|null
     */
    public static function triangleToText(string $prompt, ?array $figure): ?array
    {
        if (! in_array($figure['shape'] ?? null, ['triangle', 'right_triangle'], true) || ($figure['kind'] ?? null) !== 'shape'
            || ! empty($figure['points']) || empty($figure['show']['height'])) {
            return $figure;
        }
        $text = preg_replace('/\s+/u', ' ', strip_tags(str_replace(['$', '\\(', '\\)', '{', '}', '\\text', '\\,'], ' ', $prompt))) ?? $prompt;
        $unit = '(sm|santimetr|m|metr|dm|mm|km|см|м|дм|мм|км|cm|in|ft|vahid|units?)';
        $num = '(\d+(?:[.,]\d+)?)';
        $value = function (string $words) use ($text, $num, $unit): ?array {
            return preg_match('/(?:'.$words.')[^\d.;?!]{0,30}?'.$num.'\s*'.$unit.'(?:-?(?:dir|dır|dur|dür|dən|dan|ə|a))?(?![\p{L}])/iu', $text, $m)
                ? ['v' => (float) str_replace(',', '.', $m[1]), 'text' => $m[1].' '.$m[2]]
                : null;
        };
        // The height comes from C: when the text draws it from another corner ("BD
        // hündürlüyü", "B təpəsindən"), that corner's name goes to the top (names only:
        // the drawing and what is written on its sides stay).
        $names = $figure['vertices'] ?? ['A', 'B', 'C'];
        if ($figure['shape'] === 'triangle' && count($names) === 3 && preg_match('/(?<![\p{L}])([A-Z])[A-Z]?\s*hündürlüy|(?<![\p{L}])([A-Z])\s*təpəsindən|высот\p{L}*\s+([A-Z])[A-Z]?(?![\p{L}])|из\s+вершины\s+([A-Z])|altitude\s+([A-Z])[A-Z]?(?![\p{L}])|from\s+(?:vertex\s+)?([A-Z])(?![\p{L}])/u', $text, $m)) {
            $from = implode('', array_slice($m, 1));
            $at = array_search($from, $names, true);
            if ($at !== false && $at !== 2) {
                [$names[$at], $names[2]] = [$names[2], $names[$at]];
                $figure['vertices'] = $names;
                Log::info('figure: repaired, the height drawn from the corner its question names', ['from' => $from]);
            }
        }

        $sides = array_values($figure['sides'] ?? []);
        // A height's name ("h", "h_c") written on a side belongs to the height.
        if (trim((string) ($sides[3] ?? '')) === '') {
            foreach (array_slice($sides, 0, 3) as $i => $l) {
                if (preg_match('/^h(?:_?\{?[a-zA-Z]\}?)?$/', trim((string) $l))) {
                    $sides = array_pad($sides, 4, '');
                    [$sides[3], $sides[$i]] = [trim((string) $l), ''];
                    $figure['sides'] = $sides;
                    Log::info('figure: repaired, the height\'s name moved off a side onto the height', ['label' => $l]);
                    break;
                }
            }
        }
        $labels = array_pad(array_slice($sides, 0, 3), 3, '');
        $extra = $sides[3] ?? '';
        $number = fn (string $l): ?float => preg_match('/\d+(?:[.,]\d+)?/', $l, $m) ? (float) str_replace(',', '.', $m[0]) : null;
        $same = fn (?float $a, float $b) => $a !== null && abs($a - $b) <= max(0.02 * $b, 0.01);

        // The base and height as the text gives them; else as written on the drawing:
        // a number on AB (side 0) is the base the height stands on, the height's own label its value.
        // On the drawing: the one number on a side (of a plain triangle) is the base the height stands on.
        $written = array_filter($labels, fn ($l) => $number($l) !== null && ! $same($number($l), (float) $number((string) $extra)));
        $base = $value('oturacaq(?![\p{L}])|oturacağ(?:ı|ının)(?![\p{L}])|основани(?:е|я)(?![\p{L}])|\bbase(?: is| of| =)?')
            ?? ($figure['shape'] === 'triangle' && count($written) === 1 ? ['v' => $number(reset($written)), 'text' => trim(reset($written))] : null);
        if ($base === null || $base['v'] <= 0) {
            return $figure;
        }
        $height = $value('hündürlük(?![\p{L}])|hündürlüy(?:ü|ünün)(?![\p{L}])|высот(?:а|ы)(?![\p{L}])|\bheight(?: is| of| =)?')
            ?? (($v = $number((string) $extra)) !== null && ! $same($v, $base['v']) ? ['v' => $v, 'text' => trim((string) $extra)] : null);
        // Written angles (other than a right angle's 90°) shape the triangle: left alone.
        foreach ($figure['angles'] ?? [] as $angle) {
            if (preg_match('/\d/', (string) $angle) && ! str_contains((string) $angle, '90')) {
                return $figure;
            }
        }
        // Another side's length given too: the text pins down more than base and height.
        foreach ($labels as $l) {
            $v = $number($l);
            if ($v !== null && ! $same($v, $base['v']) && ! ($height && $same($v, $height['v']))) {
                return $figure;
            }
        }
        $c = $figure['dims']['c'] ?? null;
        $right = $figure['shape'] === 'right_triangle' || preg_match('/düzbucaqlı|прямоугольн|right(?:-angled)? triangle/iu', $text) === 1;
        $obtuse = preg_match('/kor ?bucaqlı|küt ?bucaqlı|тупоугольн|obtuse/iu', $text) === 1;
        if ($figure['shape'] === 'triangle' && $same($number($labels[0]), $base['v']) && $c !== null && $same((float) $c, $base['v'])) {
            // Where C stands over the base, as a share of it: 0…1 above it, 1 above B, past 1 beyond it.
            $a = (float) ($figure['dims']['a'] ?? 0);
            $b = (float) ($figure['dims']['b'] ?? 0);
            $t = $a > 0 && $b > 0 ? ($b * $b + $c * $c - $a * $a) / (2 * $c * $c) : null;
            if ($t !== null && ($right ? abs($t - 1) < 0.02 || abs($t) < 0.02 : (! $obtuse || $t > 1.02 || $t < -0.02))) {
                return $figure;
            }
        }

        // Rebuilt: A(0, 0), B(base, 0), C over the base as the text describes it.
        $b0 = $base['v'];
        $area = preg_match('/sahəsi[^\d.;?!]{0,20}?'.$num.'|площадь[^\d.;?!]{0,20}?'.$num.'|area[^\d.;?!]{0,20}?'.$num.'/iu', $text, $m)
            ? (float) str_replace(',', '.', $m[1] ?: ($m[2] ?? '') ?: ($m[3] ?? '')) : null;
        $h = $height['v'] ?? ($area ? 2 * $area / $b0 : 0.62 * $b0);
        // Kept readable: neither a needle nor a sliver.
        $h = max(0.25 * $b0, min(1.6 * $b0, $h));
        $isosceles = preg_match('/bərabəryanlı|bərabərtərəfli|равнобедренн|равносторонн|isosceles|equilateral/iu', $text) === 1;
        if ($height === null && preg_match('/bərabərtərəfli|равносторонн|equilateral/iu', $text) === 1) {
            $h = $b0 * sqrt(3) / 2;
        }
        $t = $right ? 1.0 : ($obtuse ? 1.35 : ($isosceles ? 0.5 : 0.3));
        $C = [$t * $b0, $h];
        $round = fn (float $x) => round($x, 3);
        $heightLabel = $height['text'] ?? (trim((string) $extra) !== '' && ! $same($number((string) $extra), $base['v']) ? (string) $extra : 'h');
        // The model's own writing of the given height ("10 m") over the text's ("10 metr").
        foreach ([$extra, ...$labels] as $l) {
            if ($height !== null && $same($number((string) $l), $height['v'])) {
                $heightLabel = (string) $l;
                break;
            }
        }
        $baseLabel = '';
        foreach ($labels as $l) {
            if ($same($number($l), $base['v'])) {
                $baseLabel = $l;
            }
        }
        $baseLabel = $baseLabel !== '' ? $baseLabel : $base['text'];
        $letters = fn (string $l) => $number($l) === null && trim($l) !== '' && $l !== $heightLabel ? $l : '';

        Log::info('figure: repaired, triangle rebuilt on the base its question names', ['base' => $baseLabel, 'height' => $heightLabel, 'from' => $sides, 'kind' => $right ? 'right' : ($obtuse ? 'obtuse' : 'plain')]);
        $figure['shape'] = 'triangle';
        $figure['dims'] = ['a' => $round(hypot($b0 - $C[0], $C[1])), 'b' => $round(hypot($C[0], $C[1])), 'c' => $round($b0)];
        // A right triangle's height to its base is the side BC itself: it carries the height's label.
        $figure['sides'] = [$baseLabel, $right ? '' : $letters($labels[1]), $letters($labels[2]), $heightLabel];
        unset($figure['angles']);

        return $figure;
    }

    /** @return list<float>|null each side's length, side i from vertex i to i+1 */
    private static function sideLengths(array $f): ?array
    {
        $d = $f['dims'] ?? [];
        $a = $d['a'] ?? null;
        $b = $d['b'] ?? null;
        $c = $d['c'] ?? null;

        switch ($f['shape']) {
            case 'triangle':
                if ($b && $c && ! $a && ! empty($d['angle'])) {
                    $a = sqrt($b * $b + $c * $c - 2 * $b * $c * cos(deg2rad($d['angle'])));
                }

                return $a && $b && $c ? [$c, $a, $b] : null;
            case 'right_triangle':
                if (! $a || ! $b) {
                    return null;
                }
                $k = 2;
                foreach ($f['angles'] ?? [] as $i => $t) {
                    if ($i < 3 && str_contains((string) $t, '90')) {
                        $k = $i;
                        break;
                    }
                }
                $lengths = [];
                $lengths[($k + 2) % 3] = $a;
                $lengths[$k] = $b;
                $lengths[($k + 1) % 3] = sqrt($a * $a + $b * $b);
                ksort($lengths);

                return array_values($lengths);
            case 'rectangle':
            case 'parallelogram':
                return $a && $b ? [$a, $b, $a, $b] : null;
            case 'square':
                return $a ? [$a, $a, $a, $a] : null;
            case 'trapezoid':
                $h = $d['h'] ?? null;
                if (! $a || ! $b || ! $h) {
                    return null;
                }
                $leg = sqrt($h * $h + (($a - $b) / 2) ** 2);

                return [$a, $leg, $b, $leg];
            default:
                return null;
        }
    }

    /** An expression in x the parser understands, lowercased, or null. */
    /** @param  list<string>  $params  letters declared as parameters */
    private static function expression(mixed $value, array $params = []): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $expr = strtolower(trim(str_replace(['−', '·', '×', '⋅', 'π'], ['-', '*', '*', '*', 'pi'], $value)));
        if (preg_match(self::EXPR, $expr) !== 1) {
            return null;
        }
        // Every word must read as known names — functions, constants, x, the parameters —
        // longest first, as the renderer reads "sinx" or "ax": sin x, a x.
        // "d/dx" is the derivative, whatever d means elsewhere.
        $names = [...self::FUNCS, ...$params, ...self::CURVE_NAMES];
        usort($names, fn ($a, $b) => strlen($b) <=> strlen($a));
        preg_match_all('/[a-z]+/', (string) preg_replace('~d\s*/\s*d\s*x~', ' ', $expr), $words);
        foreach ($words[0] as $word) {
            while ($word !== '') {
                $name = null;
                foreach ($names as $n) {
                    if (str_starts_with($word, $n)) {
                        $name = $n;
                        break;
                    }
                }
                if ($name === null) {
                    return null;
                }
                $word = substr($word, strlen($name));
            }
        }

        return $expr;
    }

    /** @return array{0: float, 1: float}|null */
    private static function range(mixed $value): ?array
    {
        if (! is_array($value) || count($value) !== 2) {
            return null;
        }
        $a = self::number($value[0] ?? null);
        $b = self::number($value[1] ?? null);

        return $a !== null && $b !== null && $b > $a && $b - $a <= 20000 ? [$a, $b] : null;
    }

    private static function number(mixed $value): int|float|null
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            return null;
        }
        $n = (float) $value;
        if (! is_finite($n) || abs($n) > 10000) {
            return null;
        }
        $n = round($n, 4);

        return $n == (int) $n ? (int) $n : $n;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        // Labels are drawn as text, not typeset: "$x_1=1$" is written x_1=1
        // (the renderer subscripts it), never with its dollar signs.
        $text = trim(preg_replace('/\s+/u', ' ', str_replace('$', '', strip_tags(self::untex($value)))) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /**
     * The TeX models put in labels, as the characters it stands for — before
     * a length limit can cut "\Omega" in half: "R_1 = 2\ \Omega" → "R_1 = 2 Ω".
     */
    private static function untex(string $text): string
    {
        $text = (string) preg_replace('/\\\\(?:text|mathrm)\{([^}]*)\}/', '$1', $text);
        $text = (string) preg_replace('/\^\{?\\\\circ\}?/', '°', $text);

        return strtr($text, [
            '\\ ' => ' ', '\\,' => ' ', '\\;' => ' ', '\\Omega' => 'Ω', '\\omega' => 'ω', '\\varepsilon' => 'ε', '\\epsilon' => 'ε',
            '\\alpha' => 'α', '\\beta' => 'β', '\\gamma' => 'γ', '\\Delta' => 'Δ', '\\pi' => 'π', '\\varphi' => 'φ', '\\phi' => 'φ',
            '\\lambda' => 'λ', '\\mu' => 'μ', '\\rho' => 'ρ', '\\cdot' => '·', '\\angle' => '∠', '\\circ' => '°',
        ]);
    }

    /** The fill colours the renderer knows (lib/figures/svg.ts FILLS), or "none". */
    public const FILLS = ['none', 'blue', 'green', 'yellow', 'red', 'purple', 'gray'];

    private static function fill(mixed $value): ?string
    {
        return in_array($value, self::FILLS, true) ? $value : null;
    }

    /**
     * A curve typed as an integral (lib/figures/integral.ts): its limits. With
     * "to", the curve is expr and its area is one of the areas; without, the
     * curve is the running integral from "from" to x.
     *
     * @return array{from: int|float, to?: int|float}|null
     */
    private static function integral(mixed $value): ?array
    {
        $from = is_array($value) ? self::number($value['from'] ?? null) : null;
        if ($from === null) {
            return null;
        }
        $to = array_key_exists('to', $value) ? self::number($value['to']) : null;

        return $to === null ? ['from' => $from] : ['from' => $from, 'to' => $to];
    }

    /**
     * Shaded regions of a graph: under curve fn (down to the x-axis, or to
     * curve "other") between x = from and x = to. At most 3.
     *
     * @return list<array<string, mixed>>
     */
    private static function areas(mixed $areas, int $functions): array
    {
        $out = [];
        foreach (array_slice(self::list($areas), 0, 3) as $a) {
            $fn = is_array($a) && is_int($a['fn'] ?? null) ? $a['fn'] : null;
            $other = is_array($a) && is_int($a['other'] ?? null) ? $a['other'] : null;
            $range = is_array($a) ? self::range([$a['from'] ?? null, $a['to'] ?? null]) : null;
            if ($fn === null || $fn < 0 || $fn >= $functions || $range === null || ($other !== null && ($other < 0 || $other >= $functions || $other === $fn))) {
                continue;
            }
            $out[] = array_filter(['fn' => $fn, 'other' => $other, 'from' => $range[0], 'to' => $range[1], 'fill' => self::fill($a['fill'] ?? null)], fn ($v) => $v !== null);
        }

        return $out;
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }
}
