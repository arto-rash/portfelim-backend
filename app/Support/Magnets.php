<?php

namespace App\Support;

/**
 * A magnetic-field figure (lib/figures/magnet.ts) put into words for the
 * answer reviewer: which end is N, which way the field and current turn.
 * Its questions ask directions, so nothing is computed but these.
 */
final class Magnets
{
    public const UNKNOWNS = ['pole', 'field', 'current'];

    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'magnet') {
            return null;
        }
        $flip = ! empty($figure['flip']);
        $asked = ! empty($figure['unknown']) ? ' Left for the student: '.$figure['unknown'].'.' : '';

        return match ($figure['setup'] ?? 'bar') {
            'wire' => 'A straight wire seen end-on, current '.($flip ? 'into' : 'out of').' the page; its field lines circle it '.($flip ? 'clockwise' : 'counter-clockwise').' (right-hand rule).'.$asked,
            'coil' => 'A coil whose current goes '.($flip ? 'down' : 'up').' its near turns; its '.($flip ? 'right' : 'left').' end is the N pole (right-hand grip).'.$asked,
            default => 'A bar magnet, N pole on the '.($flip ? 'left' : 'right').', S on the '.($flip ? 'right' : 'left').'; its field lines leave N and enter S.'.$asked,
        };
    }
}
