<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Question;
use App\Support\Astro;
use App\Support\AzWords;
use App\Support\BareMath;
use App\Support\Buoyancy;
use App\Support\Charges;
use App\Support\CodeMarkup;
use App\Support\Diagrams;
use App\Support\Elements;
use App\Support\EmForce;
use App\Support\ExamMarkup;
use App\Support\FigureIntent;
use App\Support\FigureSpec;
use App\Support\Gas;
use App\Support\InlinePictures;
use App\Support\Instruments;
use App\Support\Machines;
use App\Support\Magnets;
use App\Support\MapUnits;
use App\Support\MusicMath;
use App\Support\Ohm;
use App\Support\Optics;
use App\Support\PhysicsScene;
use App\Support\Pressure;
use App\Support\VennMath;
use App\Support\Waves;
use Illuminate\Http\Client\Batch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class OpenRouterService
{
    /**
     * How code is written, for exams on programming (or SQL, HTML, a shell).
     * The renderers highlight fenced blocks by their language and set inline
     * code in monospace, and keep both out of the maths handling.
     */
    /**
     * How matrices are written, so they render, print and are checked by
     * computing (AnswerChecker::checkMatrix reads exactly these forms).
     * Single-quoted: \\\\ in PHP is the \\ that ends a matrix row.
     */
    private const MATRIX_RULE = ' MATRICES: write a matrix as $\begin{pmatrix}1&2\\\\3&4\end{pmatrix}$ (cells apart by &, rows by \\\\), '
        .'a determinant as $\begin{vmatrix}1&2\\\\3&4\end{vmatrix}$, and a system\'s augmented matrix as '
        .'$\left[\begin{array}{cc|c}1&2&5\\\\3&4&6\end{array}\right]$. The whole matrix goes on one line inside one $...$. '
        .'Name matrices with capital letters and write each one in the question (A = $\begin{pmatrix}…\end{pmatrix}$); '
        .'never ask about a matrix the question does not write out. Use small integers (or simple fractions) so the work '
        .'fits by hand: 2×2 or 3×3 at school, 4×4 only for a determinant with zeros in it. Each question asks ONE thing – '
        .'a determinant, A+B, A−B, A·B, a transpose, an inverse, a rank, or a system solved by Cramer or Gauss – and an '
        .'option or answer that is a matrix is written as a matrix in LaTeX, never as words.';

    /** A test about matrices or determinants (az, ru, en). */
    public static function isMatrixTopic(array $spec): bool
    {
        $t = ExamRequestInterpreter::fold(implode(' ', array_map('strval', array_filter([$spec['subject'] ?? null, $spec['topic'] ?? null, $spec['instructions'] ?? null]))));

        return preg_match('/matris|matrix|matrices|матриц|determinant|определител|xetti cebr|linear algebra|линейн\w* алгебр/u', $t) === 1;
    }

    private const CHEM_RULE = ' CHEMISTRY: write every formula and equation as $\\ce{...}$ – plain text inside, it is drawn upright with '
        .'subscripts: $\\ce{H2SO4}$, $\\ce{Ca(OH)2}$, ions $\\ce{Fe^3+}$, $\\ce{SO4^2-}$, an equation $\\ce{2H2 + O2 -> 2H2O}$, '
        .'reversible $\\ce{N2 + 3H2 <=> 2NH3}$, a condition over the arrow $\\ce{CaCO3 ->[t°] CaO + CO2 ^}$ (" ^" a gas, '
        .'" v" a precipitate), states $\\ce{NaCl(aq)}$, a hydrate $\\ce{CuSO4 * 5H2O}$. Never write a formula as plain text '
        .'("H2SO4") or as maths ($H_2SO_4$); options, answers, matching pairs and ordering items that are formulas use '
        .'$\\ce{...}$ too. A question about "this reaction" writes the reaction in its own text. Every equation is '
        .'balanced. A fill-in whose answer is a formula has that formula as its answer, written the same way.';

    /** A chemistry test (az, ru, en). */
    public static function isChemistryTopic(array $spec): bool
    {
        $t = ExamRequestInterpreter::fold(implode(' ', array_map('strval', array_filter([$spec['subject'] ?? null, $spec['topic'] ?? null, $spec['instructions'] ?? null]))));

        return preg_match('/kimya|chemi|хими|subj chemistry|\\bmol(ekul)?\\b|reaksiya|реакци|valent/u', $t) === 1;
    }

    /** A biology test (az, ru, en): anatomy, botany, zoology, cells. */
    public static function isBiologyTopic(array $spec): bool
    {
        $t = ExamRequestInterpreter::fold(implode(' ', array_map('strval', array_filter([$spec['subject'] ?? null, $spec['topic'] ?? null, $spec['instructions'] ?? null]))));

        return preg_match('/biolog|биолог|anatom|анатом|botanik|ботаник|zoolog|зоолог|\\bhuceyre|клетк|\\bcell\\b|insan ve onun sagliq|человек и его здоров/u', $t) === 1;
    }

    /**
     * The library figures a biology or chemistry test may use (FigureSpec
     * diagram / periodic / atom / molecule), with the catalogue the model
     * picks from: diagram ids and their part ids, molecule ids. Empty for
     * other subjects, so no other test pays for the list.
     */
    public static function scienceRule(array $spec): string
    {
        $bio = self::isBiologyTopic($spec);
        $chem = self::isChemistryTopic($spec);
        if (! $bio && ! $chem) {
            return '';
        }
        $list = function (bool $lab): string {
            $out = [];
            foreach (Diagrams::all() as $id => $d) {
                if (($d['subject'] === 'lab') === $lab) {
                    $out[] = $id.' ('.$d['title']['en'].'): '.implode(', ', array_keys($d['parts']));
                }
            }

            return implode('; ', $out);
        };
        $rule = ' LIBRARY FIGURES (accurate textbook drawings; prefer them to any web picture): a question about a structure '
            .'one of them shows uses it, with the figure\'s "science" filled and its other kinds\' fields empty. '
            .'Kind "diagram": science.id is the diagram, science.parts the part ids to number, in the order they get the '
            .'numbers 1, 2, 3… (only ids from the list), science.view "numbers" whenever the student must name, find or match '
            .'parts ("names" only when the names are givens and the question asks something else; never show a name the '
            .'question asks for). The prompt refers to the numbers ("Şəkildə 3 rəqəmi ilə göstərilən hissə…"). A matching '
            .'question on a diagram has the numbers ("1", "2"…) on the left and the parts\' names on the right: the student '
            .'places the names on the numbers; a biology test with a diagram has one such question.';
        if ($bio) {
            $rule .= ' Biology diagrams – '.$list(false).'.';
        }
        if ($chem) {
            $rule .= ' Lab apparatus (kind "diagram") – '.$list(true).'. Kind "periodic": the periodic table, science.view '
                .'"full", "main" (periods 1–4 with names) or "cell" (one element, science.z); science.parts are element '
                .'symbols numbered 1, 2… to ask "which element is at 2?", science.hide symbols shown as "?". Kind "atom": an '
                .'atom or ion (science.z, science.charge −3…3), science.view "shells", "config" (electron formula), "orbitals" '
                .'or "lewis" – the question names the element only when it is not what is asked. Kind "molecule": science.id '
                .'a library molecule ('.implode(', ', array_keys(FigureSpec::MOLECULES)).'), science.view "structural", '
                .'"ballstick" or "lewis".';
        }

        return $rule;
    }

    private const CODE_RULE = 'Code (only when a question is about programming, SQL, HTML/CSS, a shell or similar): a question '
        .'that asks about code ("what does this code print?", "find the error", "what is x after…") MUST contain that '
        .'code in its own "prompt" – the student sees nothing else. Write code '
        .'exactly as it would be typed, never as LaTeX and never inside $...$. Code the student must read – more than '
        .'one line, or any program, function or query – goes in a fenced block inside the string, on its own lines, '
        .'with the language right after the opening fence: "Nə çap olunacaq?\n```python\nfor i in range(3):\n    '
        .'print(i)\n```". Use the real language name (python, javascript, java, cpp, csharp, sql, html, css, bash, '
        .'php) and real indentation (4 spaces), with line breaks as \n in the JSON string. Short code inside a '
        .'sentence or an option – a name, call or expression like `len(xs)` or `x // 2` – goes in single backticks. '
        .'An option that is a whole line of code is in backticks too, and the "answer" copies it verbatim, backticks '
        .'included. Never use backticks for anything that is not code, and never in a fill-in-the-blank "answer". '
        .'Write code the way programmers do: names of variables, functions, parameters and classes use only English '
        .'letters a-z, digits and _ – English words (total, numbers, greet) or the exam language without its special '
        .'letters (cem, eded, siyahi – never cəm, ədəd, siyahı). Text inside string literals and comments may be in '
        .'any language and alphabet (Azerbaijani, Cyrillic…), e.g. print("Salam, " + ad).';

    /**
     * How an explanation reads: the settled reasoning, never the working. A
     * model that thinks aloud in this field ("Wait…", "Let me re-check…")
     * leaves students a page that argues with its own answer key.
     */
    private const EXPLANATION_RULE = 'Each "explanation" is 1-3 short sentences giving only the final reasoning for the '
        .'correct answer (and, for multiple choice, the key misconception behind a tempting wrong option). Work the '
        .'question out fully BEFORE you write the answer and options, so the explanation agrees with the answer key. '
        .'Never think aloud there: no self-corrections, no "wait", "let me re-check", "hmm", "I miscalculated" or '
        .'"actually" - if the working changes your mind, fix the answer and write the explanation for the corrected one.';

    /**
     * A question's figure, as the model writes it: always present (strict
     * schemas have no optional fields), kind "none" when there is none.
     * FigureSpec turns it into the stored shape.
     */
    private const CIRCUIT_PART = [
        'type' => 'object', 'additionalProperties' => false,
        'properties' => [
            'type' => ['type' => 'string', 'enum' => ['battery', 'resistor', 'rheostat', 'lamp', 'switch', 'ammeter', 'capacitor']],
            'label' => ['type' => 'string'],
            'open' => ['type' => 'boolean'],
        ],
        'required' => ['type', 'label', 'open'],
    ];

    private const FIGURE_SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'properties' => [
            // Where it goes: under the prompt, as an answer choice, or in the answer key only.
            'slot' => ['type' => 'string', 'enum' => ['question', 'option_1', 'option_2', 'option_3', 'option_4', 'option_5', 'option_6', 'answer']],
            'kind' => ['type' => 'string', 'enum' => ['none', 'graph', 'solid', 'shape', 'image', 'construction', 'chart', 'physics', 'circuit', 'map', 'fraction', 'stats', 'music', 'venn', 'diagram', 'periodic', 'atom', 'molecule', 'projectile', 'motion', 'machine', 'wave', 'heating', 'optics', 'pressure', 'ohm', 'energy', 'magnet', 'buoyancy', 'gas', 'charges', 'oscillation', 'nucleus', 'collision', 'circular', 'instrument', 'atommodel', 'emforce', 'power', 'sound', 'heat', 'vectors', 'solar', 'moon', 'earth', 'sky', 'kepler']],
            'image_query' => ['type' => 'string'],
            // A construction, object by object (FigureSpec::CONSTRUCTION).
            'objects' => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'id' => ['type' => 'string'],
                    'type' => ['type' => 'string', 'enum' => ['point', 'glider', 'midpoint', 'intersection', 'foot', 'centroid', 'circumcenter', 'incenter', 'orthocenter', 'reflection', 'tangent_point', 'segment', 'line', 'ray', 'perpendicular', 'parallel', 'bisector', 'perp_bisector', 'tangent', 'circle', 'circle_r', 'circumcircle', 'incircle', 'polygon', 'ticks', 'angle_mark', 'right_mark', 'vector', 'body', 'ball', 'incline', 'ground', 'lens', 'focus', 'mirror']],
                    'refs' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'x' => ['type' => 'number'], 'y' => ['type' => 'number'], 'value' => ['type' => 'number'],
                    'label' => ['type' => 'string'],
                    'dashed' => ['type' => 'boolean'], 'hidden' => ['type' => 'boolean'], 'arrow' => ['type' => 'boolean'],
                ],
                'required' => ['id', 'type', 'refs', 'x', 'y', 'value', 'label', 'dashed', 'hidden', 'arrow'],
            ]],
            'functions' => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => ['expr' => ['type' => 'string'], 'label' => ['type' => 'string']],
                'required' => ['expr', 'label'],
            ]],
            'points' => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => ['x' => ['type' => 'number'], 'y' => ['type' => 'number'], 'label' => ['type' => 'string']],
                'required' => ['x', 'y', 'label'],
            ]],
            // Shaded regions: an integral's area under a curve, or the area between two.
            'areas' => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => ['function' => ['type' => 'integer'], 'other' => ['type' => 'integer'], 'from' => ['type' => 'number'], 'to' => ['type' => 'number']],
                'required' => ['function', 'other', 'from', 'to'],
            ]],
            // Broken lines through given points: v–t and s–t graphs, data.
            'segments' => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'points' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['x' => ['type' => 'number'], 'y' => ['type' => 'number']],
                        'required' => ['x', 'y'],
                    ]],
                    'label' => ['type' => 'string'],
                ],
                'required' => ['points', 'label'],
            ]],
            'lines' => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => ['axis' => ['type' => 'string', 'enum' => ['x', 'y']], 'at' => ['type' => 'number'], 'label' => ['type' => 'string']],
                'required' => ['axis', 'at', 'label'],
            ]],
            'solid' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'shape' => ['type' => 'string', 'enum' => ['none', 'cube', 'cuboid', 'cylinder', 'cone', 'sphere', 'hemisphere', 'pyramid4', 'pyramid3', 'prism3', 'frustum']],
                    'dims' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['a' => ['type' => 'number'], 'b' => ['type' => 'number'], 'c' => ['type' => 'number'], 'r' => ['type' => 'number'], 'r2' => ['type' => 'number'], 'h' => ['type' => 'number']],
                        'required' => ['a', 'b', 'c', 'r', 'r2', 'h'],
                    ],
                    'labels' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string'], 'c' => ['type' => 'string'], 'r' => ['type' => 'string'], 'r2' => ['type' => 'string'], 'h' => ['type' => 'string'], 'd' => ['type' => 'string'], 'l' => ['type' => 'string']],
                        'required' => ['a', 'b', 'c', 'r', 'r2', 'h', 'd', 'l'],
                    ],
                ],
                'required' => ['shape', 'dims', 'labels'],
            ],
            'shape' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'shape' => ['type' => 'string', 'enum' => ['none', 'triangle', 'right_triangle', 'circle', 'rectangle', 'square', 'parallelogram', 'trapezoid', 'polygon']],
                    'dims' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['a' => ['type' => 'number'], 'b' => ['type' => 'number'], 'c' => ['type' => 'number'], 'r' => ['type' => 'number'], 'h' => ['type' => 'number'], 'n' => ['type' => 'number'], 'angle' => ['type' => 'number']],
                        'required' => ['a', 'b', 'c', 'r', 'h', 'n', 'angle'],
                    ],
                    'vertices' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'sides' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'angles' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'show' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['height' => ['type' => 'boolean'], 'diagonal' => ['type' => 'boolean'], 'radius' => ['type' => 'boolean'], 'chord' => ['type' => 'boolean']],
                        'required' => ['height', 'diagonal', 'radius', 'chord'],
                    ],
                ],
                'required' => ['shape', 'dims', 'vertices', 'sides', 'angles', 'show'],
            ],
            'chart' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['none', 'bar', 'line']],
                    'categories' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'series' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['label' => ['type' => 'string'], 'values' => ['type' => 'array', 'items' => ['type' => 'number']]],
                        'required' => ['label', 'values'],
                    ]],
                ],
                'required' => ['type', 'categories', 'series'],
            ],
            // An electric circuit by its parts; the renderer lays it out.
            'circuit' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'main' => ['type' => 'array', 'items' => self::CIRCUIT_PART],
                    'branches' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['parts' => ['type' => 'array', 'items' => self::CIRCUIT_PART]],
                        'required' => ['parts'],
                    ]],
                    'meters' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['across' => ['type' => 'string'], 'label' => ['type' => 'string']],
                        'required' => ['across', 'label'],
                    ]],
                ],
                'required' => ['main', 'branches', 'meters'],
            ],
            // A physics scene by what it shows; PhysicsScene draws it.
            'physics' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'scene' => ['type' => 'string', 'enum' => ['none', 'incline', 'floor', 'hanging', 'lens', 'mirror']],
                    'angle' => ['type' => 'number'],
                    'angle_label' => ['type' => 'string'],
                    'body_label' => ['type' => 'string'],
                    'forces' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => [
                            'label' => ['type' => 'string'],
                            'direction' => ['type' => 'string', 'enum' => ['down', 'up', 'left', 'right', 'normal', 'along_up', 'along_down']],
                            'size' => ['type' => 'number'],
                        ],
                        'required' => ['label', 'direction', 'size'],
                    ]],
                    'lens' => ['type' => 'string', 'enum' => ['none', 'converging', 'diverging']],
                    'focal' => ['type' => 'number'],
                    'distance' => ['type' => 'number'],
                    'height' => ['type' => 'number'],
                    'rays' => ['type' => 'boolean'],
                    'show_image' => ['type' => 'boolean'],
                ],
                'required' => ['scene', 'angle', 'angle_label', 'body_label', 'forces', 'lens', 'focal', 'distance', 'height', 'rays', 'show_image'],
            ],
            // A map by its places' names; MapUnits matches them to the map data.
            'map' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'area' => ['type' => 'string'],
                    'detail' => ['type' => 'string', 'enum' => ['countries', 'regions', 'economic']],
                    'style' => ['type' => 'string', 'enum' => ['political', 'blank', 'physical']],
                    'names' => ['type' => 'boolean'],
                    'highlight' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['place' => ['type' => 'string'], 'color' => ['type' => 'string', 'enum' => ['red', 'blue', 'green', 'yellow', 'purple', 'gray']]],
                        'required' => ['place', 'color'],
                    ]],
                    'numbered' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['place' => ['type' => 'string'], 'n' => ['type' => 'integer']],
                        'required' => ['place', 'n'],
                    ]],
                    'markers' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => [
                            'label' => ['type' => 'string'],
                            'lon' => ['type' => 'number'],
                            'lat' => ['type' => 'number'],
                            'kind' => ['type' => 'string', 'enum' => ['capital', 'city', 'point']],
                        ],
                        'required' => ['label', 'lon', 'lat', 'kind'],
                    ]],
                    'capitals' => ['type' => 'string', 'enum' => ['none', 'dots', 'names']],
                    'rivers' => ['type' => 'boolean'],
                    'lakes' => ['type' => 'boolean'],
                    'borders' => ['type' => 'boolean'],
                    'lang' => ['type' => 'string', 'enum' => ['az', 'ru', 'en']],
                ],
                'required' => ['area', 'detail', 'style', 'names', 'highlight', 'numbered', 'markers', 'capitals', 'rivers', 'lakes', 'borders', 'lang'],
            ],
            // A fraction: a strip or circle cut into equal parts, some shaded (lib/figures/fraction.ts).
            'fraction' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'shape' => ['type' => 'string', 'enum' => ['none', 'bar', 'circle']],
                    'parts' => ['type' => 'integer'],
                    'shaded' => ['type' => 'integer'],
                    'wholes' => ['type' => 'integer'],
                ],
                'required' => ['shape', 'parts', 'shaded', 'wholes'],
            ],
            // A throw (lib/figures/projectile.ts) as the problem gives it; "at" > 0 draws the velocity at that second.
            'projectile' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'v0' => ['type' => 'number'], 'angle' => ['type' => 'number'], 'h0' => ['type' => 'number'],
                    'g' => ['type' => 'number', 'enum' => [10, 9.8]], 'at' => ['type' => 'number'], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['v0', 'angle', 'h0', 'g', 'at', 'values'],
            ],
            // A motion graph (lib/figures/motion.ts): s, v or a against t through corner points; a v–t stretch shaded.
            'motion' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'graph' => ['type' => 'string', 'enum' => ['none', 's', 'v', 'a']],
                    'points' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['t' => ['type' => 'number'], 'y' => ['type' => 'number']],
                        'required' => ['t', 'y'],
                    ]],
                    'shade_from' => ['type' => 'number'], 'shade_to' => ['type' => 'number'],
                ],
                'required' => ['graph', 'points', 'shade_from', 'shade_to'],
            ],
            // A simple machine (lib/figures/machine.ts): a lever, pulleys or an inclined plane – or a spring – and what the student finds.
            'machine' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['none', 'lever', 'pulley', 'incline', 'wheel', 'spring']],
                    'length' => ['type' => 'number'], 'pivot' => ['type' => 'number'], 'height' => ['type' => 'number'],
                    'radius' => ['type' => 'number'], 'axle' => ['type' => 'number'], 'efficiency' => ['type' => 'number'], 'mass' => ['type' => 'boolean'], 'g' => ['type' => 'number', 'enum' => [10, 9.8]],
                    'forces' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['at' => ['type' => 'number'], 'size' => ['type' => 'number'], 'up' => ['type' => 'boolean'], 'box' => ['type' => 'boolean']],
                        'required' => ['at', 'size', 'up', 'box'],
                    ]],
                    'setup' => ['type' => 'string', 'enum' => ['fixed', 'movable', 'tackle']],
                    'ropes' => ['type' => 'integer'], 'load' => ['type' => 'number'], 'effort' => ['type' => 'number'],
                    'k' => ['type' => 'number'], 'force' => ['type' => 'number'], 'x' => ['type' => 'number'],
                    'view' => ['type' => 'string', 'enum' => ['hang', 'graph']],
                    'unknown' => ['type' => 'string', 'enum' => ['none', ...Machines::UNKNOWNS]],
                    'values' => ['type' => 'boolean'],
                ],
                'required' => ['type', 'length', 'pivot', 'height', 'radius', 'axle', 'efficiency', 'mass', 'g', 'forces', 'setup', 'ropes', 'load', 'effort', 'k', 'force', 'x', 'view', 'unknown', 'values'],
            ],
            // A wave (lib/figures/wave.ts): λ, A in m, T in s; "unknown" what the student finds.
            'wave' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['none', 'transverse', 'longitudinal']],
                    'axis' => ['type' => 'string', 'enum' => ['x', 't']],
                    'length' => ['type' => 'number'], 'period' => ['type' => 'number'], 'amplitude' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', ...Waves::UNKNOWNS]],
                    'values' => ['type' => 'boolean'],
                ],
                'required' => ['type', 'axis', 'length', 'period', 'amplitude', 'unknown', 'values'],
            ],
            // A heating or cooling curve (lib/figures/heating.ts): time in min, temperature in °C.
            'heating' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'points' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['t' => ['type' => 'number'], 'temp' => ['type' => 'number']],
                        'required' => ['t', 'temp'],
                    ]],
                    'letters' => ['type' => 'boolean'],
                ],
                'required' => ['points', 'letters'],
            ],
            // Light bending (lib/figures/optics.ts): two media, a prism, or one or two thin lenses (cm).
            'optics' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'refraction', 'prism', 'lenses']],
                    'n1' => ['type' => 'number'], 'n2' => ['type' => 'number'], 'angle' => ['type' => 'number'],
                    'apex' => ['type' => 'number'], 'n' => ['type' => 'number'],
                    'lenses' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['x' => ['type' => 'number'], 'f' => ['type' => 'number']],
                        'required' => ['x', 'f'],
                    ]],
                    'object_x' => ['type' => 'number'], 'object_h' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', ...Optics::UNKNOWNS]],
                    'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'n1', 'n2', 'angle', 'apex', 'n', 'lenses', 'object_x', 'object_h', 'unknown', 'values'],
            ],
            // Pressure in liquids (lib/figures/pressure.ts): vessels and a depth, a U-tube, a press (areas in cm²).
            'pressure' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'vessels', 'utube', 'press']],
                    'rho' => ['type' => 'number'], 'depth' => ['type' => 'number'],
                    'rho1' => ['type' => 'number'], 'rho2' => ['type' => 'number'], 'h1' => ['type' => 'number'], 'h2' => ['type' => 'number'],
                    'f1' => ['type' => 'number'], 'f2' => ['type' => 'number'], 's1' => ['type' => 'number'], 's2' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', ...Pressure::UNKNOWNS]],
                    'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'rho', 'depth', 'rho1', 'rho2', 'h1', 'h2', 'f1', 'f2', 's1', 's2', 'unknown', 'values'],
            ],
            // A circuit with its numbers (lib/figures/ohm.ts).
            'ohm' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'wiring' => ['type' => 'string', 'enum' => ['none', 'series', 'parallel']],
                    'resistors' => ['type' => 'array', 'items' => ['type' => 'number']],
                    'voltage' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', ...Ohm::UNKNOWNS]],
                    'values' => ['type' => 'boolean'],
                ],
                'required' => ['wiring', 'resistors', 'voltage', 'unknown', 'values'],
            ],
            // A body sliding along a track (lib/figures/energy.ts): heights of A, B, C, D in m.
            'energy' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'mass' => ['type' => 'number'], 'heights' => ['type' => 'array', 'items' => ['type' => 'number']], 'speed' => ['type' => 'number'],
                    'unknown' => ['type' => 'string'], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['mass', 'heights', 'speed', 'unknown', 'values'],
            ],
            // A magnetic field (lib/figures/magnet.ts).
            'magnet' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'bar', 'wire', 'coil']],
                    'flip' => ['type' => 'boolean'], 'compass' => ['type' => 'boolean'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', ...Magnets::UNKNOWNS]],
                ],
                'required' => ['setup', 'flip', 'compass', 'unknown'],
            ],
            // Archimedes' force (lib/figures/buoyancy.ts): densities kg/m³, volumes cm³, forces N.
            'buoyancy' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'float', 'hang', 'cylinder']],
                    'rho' => ['type' => 'number'], 'liquid' => ['type' => 'number'], 'volume' => ['type' => 'number'],
                    'p1' => ['type' => 'number'], 'p2' => ['type' => 'number'], 'v1' => ['type' => 'number'], 'v2' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', ...Buoyancy::UNKNOWNS]], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'rho', 'liquid', 'volume', 'p1', 'p2', 'v1', 'v2', 'unknown', 'values'],
            ],
            // A gas changing state (lib/figures/gas.ts): kPa, L, K.
            'gas' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'axes' => ['type' => 'string', 'enum' => ['pV', 'VT', 'pT']],
                    'p' => ['type' => 'number'], 'V' => ['type' => 'number'], 'T' => ['type' => 'number'],
                    'steps' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['process' => ['type' => 'string', 'enum' => ['isothermal', 'isobaric', 'isochoric']], 'p' => ['type' => 'number'], 'V' => ['type' => 'number'], 'T' => ['type' => 'number']],
                        'required' => ['process', 'p', 'V', 'T'],
                    ]],
                    'unknown' => ['type' => 'string'],
                ],
                'required' => ['axes', 'p', 'V', 'T', 'steps', 'unknown'],
            ],
            // Electric charges (lib/figures/charges.ts): nC, cm; plates in V and cm.
            'charges' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'points', 'plates']],
                    'charges' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['x' => ['type' => 'number'], 'y' => ['type' => 'number'], 'q' => ['type' => 'number']],
                        'required' => ['x', 'y', 'q'],
                    ]],
                    'voltage' => ['type' => 'number'], 'gap' => ['type' => 'number'], 'charge' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', ...Charges::UNKNOWNS]], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'charges', 'voltage', 'gap', 'charge', 'unknown', 'values'],
            ],
            // An oscillator (lib/figures/oscillation.ts): m, kg, N/m; a period given instead of what is asked.
            'oscillation' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'pendulum', 'spring']],
                    'length' => ['type' => 'number'], 'mass' => ['type' => 'number'], 'k' => ['type' => 'number'], 'amplitude' => ['type' => 'number'], 'period' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', 'T', 'f', 'l', 'm', 'k', 'A']], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'length', 'mass', 'k', 'amplitude', 'period', 'unknown', 'values'],
            ],
            // The atom and its nucleus (lib/figures/nucleus.ts).
            'nucleus' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'levels', 'decay', 'chain']],
                    'from' => ['type' => 'integer'], 'to' => ['type' => 'integer'],
                    'n0' => ['type' => 'number'], 'half' => ['type' => 'number'], 'at' => ['type' => 'number'], 'unit' => ['type' => 'string', 'enum' => ['s', 'min', 'h', 'd', 'y']],
                    'z' => ['type' => 'integer'], 'a' => ['type' => 'integer'], 'steps' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['alpha', 'beta']]],
                    'unknown' => ['type' => 'string', 'enum' => ['none', 'E', 'N', 'T', 'Z', 'A']], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'from', 'to', 'n0', 'half', 'at', 'unit', 'z', 'a', 'steps', 'unknown', 'values'],
            ],
            // A collision (lib/figures/collision.ts): kg, m/s (+ to the right).
            'collision' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'm1' => ['type' => 'number'], 'm2' => ['type' => 'number'], 'v1' => ['type' => 'number'], 'v2' => ['type' => 'number'],
                    'stick' => ['type' => 'boolean'], 'unknown' => ['type' => 'string', 'enum' => ['none', 'u', 'u1', 'u2', 'p']], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['m1', 'm2', 'v1', 'v2', 'stick', 'unknown', 'values'],
            ],
            // Circular motion (lib/figures/circular.ts): m, m/s, s.
            'circular' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'radius' => ['type' => 'number'], 'speed' => ['type' => 'number'], 'period' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', 'v', 'a', 'T', 'f', 'omega', 'R']], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['radius', 'speed', 'period', 'unknown', 'values'],
            ],
            // A measuring instrument (lib/figures/instrument.ts): its scale and what it shows.
            'instrument' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'instrument' => ['type' => 'string', 'enum' => ['none', ...Instruments::KINDS]],
                    'min' => ['type' => 'number'], 'max' => ['type' => 'number'], 'step' => ['type' => 'number'], 'minor' => ['type' => 'integer'],
                    'value' => ['type' => 'number'], 'start' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', 'reading', 'division']],
                ],
                'required' => ['instrument', 'min', 'max', 'step', 'minor', 'value', 'start', 'unknown'],
            ],
            // A model of the atom (lib/figures/atommodel.ts).
            'atommodel' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'model' => ['type' => 'string', 'enum' => ['none', 'thomson', 'rutherford', 'bohr']],
                    'from' => ['type' => 'integer'], 'to' => ['type' => 'integer'],
                ],
                'required' => ['model', 'from', 'to'],
            ],
            // Magnetic forces and induction (lib/figures/emforce.ts).
            'emforce' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'current', 'charge', 'induction', 'transformer']],
                    'field' => ['type' => 'string', 'enum' => ['in', 'out']], 'dir' => ['type' => 'string', 'enum' => ['left', 'right', 'up', 'down']],
                    'b' => ['type' => 'number'], 'i' => ['type' => 'number'], 'l' => ['type' => 'number'], 'q' => ['type' => 'number'], 'speed' => ['type' => 'number'],
                    'pole' => ['type' => 'string', 'enum' => ['N', 'S']], 'motion' => ['type' => 'string', 'enum' => ['in', 'out']],
                    'n1' => ['type' => 'number'], 'n2' => ['type' => 'number'], 'u1' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', ...EmForce::UNKNOWNS]], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'field', 'dir', 'b', 'i', 'l', 'q', 'speed', 'pole', 'motion', 'n1', 'n2', 'u1', 'unknown', 'values'],
            ],
            // Electric power (lib/figures/power.ts).
            'power' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'lamp', 'meter']],
                    'u' => ['type' => 'number'], 'i' => ['type' => 'number'], 't' => ['type' => 'number'],
                    'before' => ['type' => 'number'], 'after' => ['type' => 'number'], 'price' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', 'P', 'I', 'U', 'R', 'W', 'used', 'cost']], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'u', 'i', 't', 'before', 'after', 'price', 'unknown', 'values'],
            ],
            // Sound (lib/figures/sound.ts).
            'sound' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'echo', 'compare']],
                    'distance' => ['type' => 'number'], 'time' => ['type' => 'number'], 'speed' => ['type' => 'number'],
                    'waves' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'properties' => ['amplitude' => ['type' => 'number'], 'frequency' => ['type' => 'number']], 'required' => ['amplitude', 'frequency']]],
                    'unknown' => ['type' => 'string', 'enum' => ['none', 's', 't', 'v']], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'distance', 'time', 'speed', 'waves', 'unknown', 'values'],
            ],
            // Heat transfer (lib/figures/heat.ts).
            'heat' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'conduction', 'convection', 'radiation', 'calorimeter']],
                    'bodies' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'properties' => ['m' => ['type' => 'number'], 'c' => ['type' => 'number'], 't' => ['type' => 'number']], 'required' => ['m', 'c', 't']]],
                    'unknown' => ['type' => 'string', 'enum' => ['none', 't', 'Q']], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'bodies', 'unknown', 'values'],
            ],
            // Vectors (lib/figures/vectors.ts).
            'vectors' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'add', 'components', 'river']],
                    'vectors' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'properties' => ['size' => ['type' => 'number'], 'angle' => ['type' => 'number']], 'required' => ['size', 'angle']]],
                    'rule' => ['type' => 'string', 'enum' => ['parallelogram', 'triangle']], 'quantity' => ['type' => 'string', 'enum' => ['F', 'v']],
                    'unknown' => ['type' => 'string', 'enum' => ['none', 'R', 'angle', 'x', 'y']], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'vectors', 'rule', 'quantity', 'unknown', 'values'],
            ],
            // Astronomy (lib/figures/solar.ts, moon.ts, earth.ts, sky.ts, kepler.ts).
            'solar' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'view' => ['type' => 'string', 'enum' => ['none', 'orbits', 'sizes']], 'labels' => ['type' => 'string', 'enum' => ['names', 'numbers']], 'mark' => ['type' => 'integer'],
                ],
                'required' => ['view', 'labels', 'mark'],
            ],
            'moon' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'phases', 'eclipse']], 'eclipse' => ['type' => 'string', 'enum' => ['solar', 'lunar']],
                    'mark' => ['type' => 'integer'], 'seen' => ['type' => 'boolean'], 'ask' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'eclipse', 'mark', 'seen', 'ask'],
            ],
            'earth' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'seasons', 'daynight', 'zones']], 'mark' => ['type' => 'integer'],
                    'date' => ['type' => 'string', 'enum' => ['june', 'december', 'equinox']], 'lat' => ['type' => 'number'],
                    'lonA' => ['type' => 'number'], 'lonB' => ['type' => 'number'], 'nameA' => ['type' => 'string'], 'nameB' => ['type' => 'string'], 'time' => ['type' => 'number'],
                    'rule' => ['type' => 'string', 'enum' => ['local', 'zone']], 'unknown' => ['type' => 'string', 'enum' => ['none', ...Astro::UNKNOWNS['earth']]], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'mark', 'date', 'lat', 'lonA', 'lonB', 'nameA', 'nameB', 'time', 'rule', 'unknown', 'values'],
            ],
            'sky' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'dipper', 'trails', 'sphere']], 'turn' => ['type' => 'number'], 'ask' => ['type' => 'boolean'],
                    'hours' => ['type' => 'number'], 'lat' => ['type' => 'number'], 'dec' => ['type' => 'number'],
                    'unknown' => ['type' => 'string', 'enum' => ['none', ...Astro::UNKNOWNS['sky']]], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'turn', 'ask', 'hours', 'lat', 'dec', 'unknown', 'values'],
            ],
            'kepler' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'setup' => ['type' => 'string', 'enum' => ['none', 'orbit', 'areas', 'third']], 'rp' => ['type' => 'number'], 'ra' => ['type' => 'number'],
                    'unit' => ['type' => 'string', 'enum' => ['au', 'mkm']], 'e' => ['type' => 'number'],
                    'a1' => ['type' => 'number'], 't1' => ['type' => 'number'], 'a2' => ['type' => 'number'], 't2' => ['type' => 'number'], 'names' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'unknown' => ['type' => 'string', 'enum' => ['none', ...Astro::UNKNOWNS['kepler']]], 'values' => ['type' => 'boolean'],
                ],
                'required' => ['setup', 'rp', 'ra', 'unit', 'e', 'a1', 't1', 'a2', 't2', 'names', 'unknown', 'values'],
            ],
            // Music (lib/figures/music.ts): a stave as a short note list, a piano's marked keys, a guitar's pressed frets.
            'music' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'view' => ['type' => 'string', 'enum' => ['none', 'stave', 'piano', 'guitar']],
                    'names' => ['type' => 'string', 'enum' => ['solfege', 'letters']],
                    'clef' => ['type' => 'string', 'enum' => ['treble', 'bass']],
                    'key' => ['type' => 'integer'],
                    'time' => ['type' => 'string', 'enum' => ['none', '2/4', '3/4', '4/4', '6/8', 'C']],
                    'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'names_under' => ['type' => 'boolean'],
                    'piano_from' => ['type' => 'string'],
                    'piano_octaves' => ['type' => 'integer'],
                    'piano_marked' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'piano_labels' => ['type' => 'string', 'enum' => ['none', 'marked', 'all']],
                    'guitar_view' => ['type' => 'string', 'enum' => ['box', 'neck']],
                    'guitar_start' => ['type' => 'integer'],
                    'guitar_frets' => ['type' => 'integer'],
                    'guitar_marks' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'guitar_open' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'guitar_muted' => ['type' => 'array', 'items' => ['type' => 'integer']],
                ],
                'required' => ['view', 'names', 'clef', 'key', 'time', 'notes', 'names_under', 'piano_from', 'piano_octaves', 'piano_marked', 'piano_labels', 'guitar_view', 'guitar_start', 'guitar_frets', 'guitar_marks', 'guitar_open', 'guitar_muted'],
            ],
            // A Venn diagram (lib/figures/venn.ts): 2–3 named sets; words or numbers in its parts.
            'venn' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'sets' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'shape' => ['type' => 'string', 'enum' => ['oval', 'circle']],
                    'regions' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['part' => ['type' => 'string', 'enum' => ['a', 'b', 'c', 'ab', 'ac', 'bc', 'abc', 'none']], 'items' => ['type' => 'array', 'items' => ['type' => 'string']]],
                        'required' => ['part', 'items'],
                    ]],
                    'shade' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', 'b', 'c', 'ab', 'ac', 'bc', 'abc', 'none']]],
                    'universe' => ['type' => 'string'],
                ],
                'required' => ['sets', 'shape', 'regions', 'shade', 'universe'],
            ],
            // Statistics: only the data or parameters; the drawing computes the rest (FigureSpec::stats).
            'stats' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'plot' => ['type' => 'string', 'enum' => ['none', 'histogram', 'polygon', 'ogive', 'box', 'dot', 'stem', 'pie', 'scatter', 'dist']],
                    'data' => ['type' => 'array', 'items' => ['type' => 'number']],
                    'groups' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['label' => ['type' => 'string'], 'data' => ['type' => 'array', 'items' => ['type' => 'number']]],
                        'required' => ['label', 'data'],
                    ]],
                    'class_from' => ['type' => 'number'],
                    'class_width' => ['type' => 'number'],
                    'class_counts' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'cats' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['label' => ['type' => 'string'], 'value' => ['type' => 'number']],
                        'required' => ['label', 'value'],
                    ]],
                    'points' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['x' => ['type' => 'number'], 'y' => ['type' => 'number']],
                        'required' => ['x', 'y'],
                    ]],
                    'dist' => ['type' => 'string', 'enum' => ['none', 'normal', 'skew', 't', 'chi2', 'f', 'uniform', 'exponential', 'gamma', 'beta', 'lognormal', 'binomial', 'poisson', 'geometric', 'hypergeometric', 'negbinomial', 'duniform', 'bernoulli']],
                    // The other distributions' parameters; 0 for those a distribution does not use.
                    'dist_params' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => [
                            'n' => ['type' => 'number'], 'p' => ['type' => 'number'], 'lambda' => ['type' => 'number'], 'df' => ['type' => 'number'],
                            'df2' => ['type' => 'number'], 'a' => ['type' => 'number'], 'b' => ['type' => 'number'], 'N' => ['type' => 'number'],
                            'K' => ['type' => 'number'], 'r' => ['type' => 'number'], 'alpha' => ['type' => 'number'], 'beta' => ['type' => 'number'],
                            'level' => ['type' => 'number'],
                        ],
                        'required' => ['n', 'p', 'lambda', 'df', 'df2', 'a', 'b', 'N', 'K', 'r', 'alpha', 'beta', 'level'],
                    ],
                    'cumulative' => ['type' => 'boolean'],
                    'normal_overlay' => ['type' => 'boolean'],
                    'shade_k' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'mu' => ['type' => 'number'],
                    'sigma' => ['type' => 'number'],
                    'z_axis' => ['type' => 'boolean'],
                    'shape' => ['type' => 'string', 'enum' => ['none', 'left', 'right', 'symmetric', 'bimodal', 'uniform']],
                    'skew_strength' => ['type' => 'string', 'enum' => ['none', 'weak', 'medium', 'strong']],
                    'marks_at' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => ['mark' => ['type' => 'string', 'enum' => ['mode', 'median', 'mean']], 'value' => ['type' => 'number']],
                        'required' => ['mark', 'value'],
                    ]],
                    'shade' => ['type' => 'string', 'enum' => ['none', 'between', 'left', 'right', 'tails', 'points']],
                    'shade_a' => ['type' => 'number'],
                    'shade_b' => ['type' => 'number'],
                    'show' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => FigureSpec::STATS_SHOW]],
                ],
                'required' => ['plot', 'data', 'groups', 'class_from', 'class_width', 'class_counts', 'cats', 'points', 'dist', 'dist_params', 'cumulative', 'normal_overlay', 'mu', 'sigma', 'z_axis', 'shape', 'skew_strength', 'marks_at', 'shade', 'shade_a', 'shade_b', 'shade_k', 'show'],
            ],
            // Biology and chemistry (FigureSpec diagram / periodic / atom / molecule), kept small (the provider
            // limits a schema's size): a library diagram or molecule by id, the parts or element symbols to
            // number, element symbols to hide, a view, an atom's Z and charge.
            'science' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'id' => ['type' => 'string'],
                    'parts' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'hide' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'view' => ['type' => 'string'],
                    'z' => ['type' => 'integer'],
                    'charge' => ['type' => 'integer'],
                ],
                'required' => ['id', 'parts', 'hide', 'view', 'z', 'charge'],
            ],
            'xlabel' => ['type' => 'string'],
            'ylabel' => ['type' => 'string'],
            'alt' => ['type' => 'string'],
        ],
        'required' => ['slot', 'kind', 'image_query', 'objects', 'functions', 'areas', 'segments', 'points', 'lines', 'xlabel', 'ylabel', 'solid', 'shape', 'chart', 'physics', 'circuit', 'map', 'fraction', 'projectile', 'motion', 'machine', 'wave', 'heating', 'optics', 'pressure', 'ohm', 'energy', 'magnet', 'buoyancy', 'gas', 'charges', 'oscillation', 'nucleus', 'collision', 'circular', 'instrument', 'atommodel', 'emforce', 'power', 'sound', 'heat', 'vectors', 'solar', 'moon', 'earth', 'sky', 'kepler', 'stats', 'music', 'venn', 'science', 'alt'],
    ];

    /** How to draw, and when — only sent while features.figures is on. */
    private const FIGURE_RULE = 'Figures: draw one whenever a question is about a specific shape, solid, graph, '
        .'circuit, force set-up or map – in geometry a figure that only shows the givens already in the text is expected, '
        .'as in any textbook. Questions on definitions, facts, formulas or terms have none, and in topics that are not '
        .'drawn (algebra, arithmetic, language, history, chemical formulas…) give no figure unless the teacher asks – '
        .'never as decoration. A figure shows the givens, never the answer, and it is the kind of drawing the question '
        .'describes: a question about a shaded part of a strip or circle is kind "fraction", never a chart of the '
        .'shaded and unshaded counts. Follow the teacher\'s instructions about '
        .'figures exactly. "figures" lists '
        .'a question\'s figures ([] when it has none). Each has a '
        .'"slot": "question" for the one figure under the prompt, "option_1"… for the figure that is that answer choice, '
        .'"answer" for one shown only in the answer key. Use kind "graph" when the teacher asks for graphs (qrafik, график) or when the question is about '
        .'reading a function\'s graph; when graphs are asked for, give one to the questions where a graph makes sense, '
        .'not to every question – and questions "about graphs" (qrafiklər üzrə, по графикам) are mostly ones where the '
        .'student reads values off a drawn graph, not ones that only describe a graph in words. A graph lists its functions as plain expressions in x – ^ for powers, sin cos tan sqrt '
        .'abs ln log exp, pi – e.g. "x^2-4x+3", "-(x-2)^2+3", "2sin(x)", "1/(x-1)+2", each with a short label: its '
        .'equation ("y=x^2-4x+3") when the student is given it, "y=f(x)" when the student must find it, never a '
        .'description like "parabola"; named points with their exact coordinates; asymptotes as lines (axis "x" with '
        .'"at" the x value of a vertical one, axis "y" for a horizontal one); name the axes in "xlabel" and "ylabel" '
        .'("t, s", "v, m/s"; "" for plain x and y) – never draw an axis as a line. A graph of motion (v–t, s–t, a–t) or '
        .'of other data made of straight pieces is "segments" instead of functions: each a broken line through its '
        .'corner points in order ({x, y}: e.g. speed 0 → 12 m/s in 4 s, constant until 10 s, stopping at 14 s is '
        .'(0, 0), (4, 12), (10, 12), (14, 0)), labelled "I", "II" when there are several bodies, "" for one. An '
        .'area the question is about – an integral, the region between two curves – is shaded with "areas": each its '
        .'"function" (1 for the first in "functions"), "other" (0 for the x-axis, or the number of the second curve) and '
        .'"from", "to" (the x bounds); [] otherwise. A small table of values the student reads (a few rows and '
        .'columns, not data better drawn as a chart) goes in the prompt itself as plain HTML: <table><tr><th>x</th>'
        .'<th>1</th></tr><tr><td>y</td><td>3</td></tr></table>, nothing else in it but text and $…$. The figure must be exactly right for the '
        .'question, and it must never give the answer away: do not mark or label the point, root, value or '
        .'intersection the student is asked to find. When a question has a figure, its prompt refers to it ("Şəkildə '
        .'... qrafiki verilib"); a prompt that refers to a figure, graph, diagram or chart ("qrafikə əsasən", "verilən '
        .'diaqram", "Hansı qrafik…") always has it in "figures" – as the question\'s figure, or one per option – and a '
        .'question whose figure you cannot give is not asked. For a question about a solid – cube, cuboid (rectangular box), cylinder, cone, sphere, '
        .'hemisphere, square or triangular pyramid, triangular prism, frustum – use kind "solid": the shape, its real '
        .'dimensions as numbers in "dims" (a, b, c: edges/length, width, height of a box; r: radius; r2: the top radius '
        .'of a frustum; h: height; 0 for the ones the shape does not have), and in "labels" what is written on the '
        .'figure: the given values with units ("5 sm", "r = 3"), a plain letter ("h", "r") for what the student must '
        .'find, "" for nothing (d: a box\'s diagonal, l: a cone\'s slant height). For plane geometry – a triangle '
        .'(by three sides a = BC, b = CA, c = AB; or by b, c and the angle at A in degrees), a right triangle (put '
        .'"90°" in "angles" at the right-angle corner; a is the leg ending at that corner, b the leg leaving it), circle '
        .'(r), rectangle (a, b), square (a), parallelogram (a, b and an angle, or a, h and an angle), '
        .'trapezoid (bases a and b, height h), regular polygon (n sides of length a) – use kind "shape" with those real '
        .'measurements in "dims" (0 for unused), corner names in "vertices" ("A", "B", "C"…), labels by index in "sides" '
        .'(side i runs from vertex i to the next; one extra last entry names a drawn height or diagonal) and "angles" '
        .'(at vertex i; a number there, like "60°", builds the figure with that angle), "" where nothing is written; "show" turns on a height, a diagonal, a circle\'s radius or a '
        .'chord – nothing more: "shape" cannot draw a point or line built from the figure. A triangle\'s height is drawn '
        .'from C to side AB (side 0): AB is the side the question calls the base (oturacaq, основание) and carries its '
        .'value, the height\'s label is the extra last "sides" entry; an obtuse triangle whose height falls outside has C '
        .'beyond B (the base is drawn extended to the foot); in a right triangle the height to a leg is the other leg – '
        .'label that leg, draw no extra height. Whenever the figure needs one '
        .'– a midpoint, the foot of an altitude, a median, bisector or altitude, a centre (O, I, H, G), a circumscribed '
        .'or inscribed circle, a tangent, an intersection, as in olympiad problems like "the tangents to the '
        .'circumcircle at B and C meet at T" – use kind "construction": "objects" in order, each built '
        .'only from earlier ones by their "id" in "refs" – a point\'s id is its name as the problem writes it (A, H, M1, '
        .'D\'), other objects any short id; only the starting points are placed by coordinates, every '
        .'point the problem defines (a centre O, I or H, a foot, a midpoint, a touch point) is built with its type: point (x, y: coordinates you choose so the figure looks '
        .'typical, not special – a scalene acute triangle like A(1.3, 5), B(-3, 0), C(5, 0) unless the problem makes '
        .'it isosceles, right or obtuse (kor/kütbucaqlı: an angle really over 90°, like A(0.8, 2), B(-3, 0), C(5, 0), '
        .'its heights from B and C meeting the extended sides outside); never a vertex straight above the middle of the opposite side – these coordinates only '
        .'place the drawing: never mention or use them in the prompt, answer or explanation), glider (a point on '
        .'refs[0] at "value": 0…1 along a segment, a turn fraction on a circle), midpoint (two points, or a segment), '
        .'intersection (two lines/circles; "value" 0 or 1 picks which of two points), foot (from a point to a line), '
        .'centroid, circumcenter, incenter, orthocenter (three points), reflection (a point in a point or a line), '
        .'tangent_point (from a point to a circle; value 0 or 1); segment, line, ray (two points), perpendicular and '
        .'parallel (through a point to a line), bisector (angle refs[0]-refs[1]-refs[2]), perp_bisector (two points), '
        .'tangent (from a point to a circle); circle (centre and a point on it), circle_r (centre; radius in "value"), '
        .'circumcircle, incircle (three points), polygon (its corners, lightly shaded); marks: ticks (on a segment, '
        .'"value" 1–3 strokes, equal on equal segments), angle_mark (refs[0]-refs[1]-refs[2], "value" arcs, equal '
        .'angles the same count, optional label), right_mark. Points are named by their id (A, B, O, T, M1, H\') unless '
        .'"label" says otherwise; a helper line that should not be drawn is "hidden"; "dashed" for auxiliary lines. '
        .'A triangle\'s bisector, median or altitude is a segment from the vertex to the point where it meets the '
        .'opposite side (that point an intersection of a hidden bisector with the side, a midpoint, or a foot), not an '
        .'endless line, unless the problem extends it. '
        .'Sides of a triangle or polygon are segments (a foot or perpendicular can use a segment); a line or ray only '
        .'when the problem extends one. Unused fields are 0, "" or false. Every point, segment, line and circle the '
        .'problem names is drawn and named – the foot H, the midpoint M, a secant PBC (a glider B on the circle, the '
        .'line through P and B, C its other intersection with the circle), the incircle\'s touch point on a side (the '
        .'foot from the incentre I to that side), a right angle at C (C a glider on the circle with diameter AB, or '
        .'coordinates whose legs are perpendicular, like C(0, 0), A(0, 4), B(5, 0)), the sides of every named triangle '
        .'or polygon – but never what the student must find '
        .'or prove: no right_mark, ticks or angle_mark for a perpendicularity, equality or angle that is the answer, '
        .'no label with a sought length. An electric circuit is kind "circuit": "main" the parts in series with the '
        .'source, in order, the source (a battery) among them; "branches" the parallel branches, each its parts in '
        .'series ([] when nothing is in parallel); "meters" the voltmeters, each "across" the label of the part it is '
        .'connected across ("" for the source). Parts: battery, resistor, rheostat, lamp, switch ("open" true when '
        .'open), ammeter, capacitor; labelled as in the problem (R_1, L, K, ε), with no value the student must find. '
        .'A map (geography: where a place is, borders, regions, relief, rivers) is kind "map": "area" "world", '
        .'"europe", "asia", "africa", "north_america", "south_america", "oceania", "caucasus", "central_asia", '
        .'"middle_east" or a country\'s two-letter code ("AZ"); "detail" "regions" to divide a country into its regions '
        .'(rayons of Azerbaijan; provinces, states, oblasts – for AZ, TR, GE, AM, IR, RU, KZ, UA, UZ, TM, US, CN, DE, FR, '
        .'IT, ES, JP, IN, BR, CA, AU, EG, PK), "economic" for Azerbaijan\'s 14 economic regions (iqtisadi rayonlar), else '
        .'"countries"; "style" "political" (coloured units), "blank" (outlines '
        .'to read or fill in) or "physical" (relief, for mountains, plains, rivers); "highlight" places coloured (their '
        .'names as on a map: "Şəki rayonu", "Almaniya"); "numbered" countries or regions marked 1, 2, 3… for "which '
        .'number is…"; "markers" cities or points by "lon", "lat" ("capital", "city" or "point") – anything that is not '
        .'a country or region (a mountain range, a lowland, a sea, a lake, a river, a city) is pointed at by a marker of '
        .'kind "point" at its place, labelled with its number or letter, which is drawn as a numbered circle; "names" '
        .'true to print the units\' names; "capitals" "names" to show every capital on the map with its name, "dots" '
        .'its mark only, else "none" – for a question about capitals; to ask which capital a number or letter is, mark '
        .'that city with a numbered "point" marker instead; "rivers", "lakes"; "borders" true, false only to show the land without '
        .'borders between countries or regions; "lang" the language of the test. Number each map from 1. '
        .'Every number or letter the question points at is drawn in its figure: a question about "1 rəqəmi ilə qeyd '
        .'olunmuş ərazi" has the region numbered 1 or a marker labelled 1 at the place meant, a point the question names '
        .'is on the drawing with that name; a question whose mark you cannot draw is not asked. Never print, highlight with a name or mark by '
        .'its label what the student must name: ask about a numbered place or a marker labelled with a letter on a '
        .'map without names, and keep the answer to the answer. '
        .'A usual physics drawing is kind "physics", described, not '
        .'placed: "scene" "incline" (a body on a slope of "angle" degrees, "angle_label" "30°" or "α" or ""), "floor" '
        .'(a body on a horizontal surface) or "hanging" (a body on a thread), with "forces" on the body – each a '
        .'"label" ("mg", "N", "F_tr", "T", "F"), a "direction" (down, up, left, right; on a slope also normal – '
        .'perpendicular out of the surface –, along_up, along_down) and a relative "size" (0 for the usual) – and '
        .'"body_label" ("m"); "lens" (a "converging" or "diverging" lens of focal length "focal", an object arrow at '
        .'"distance" with "height", the usual "rays" or not, and "show_image" only when the image is not what the '
        .'student must find); "mirror" (a plane mirror, an object at "distance" with "height", "rays", "show_image"). '
        .'Unused fields are 0, "" or false, scene "none" for other kinds. Only a physics drawing none of these scenes '
        .'can show is a construction, with these objects: vector (a force or velocity from a point: refs [from] with its '
        .'components in x, y, or refs [from, to]; label "F", "mg", "N", "F_tr", "v"), body (a box, refs [point] or '
        .'[point, surface] to rest on a line or slope; "value" its size, label "m"), ball (the same, round), incline '
        .'(refs [foot, base end], "value" the angle in degrees, label "30°" or "α"; it is a line bodies can rest on), '
        .'ground (refs [a segment]: a hatched surface), lens (refs [centre, principal axis], "value" the focal length, '
        .'negative for a diverging lens), focus (refs [lens], value 0 or 1: its two focal points, named F), mirror '
        .'(refs [two points]: a plane mirror, hatched behind); rays of light are segments or rays with "arrow" true. '
        .'Forces start at the body\'s centre (a hidden point) and point the way they act, longer for larger forces. A plain triangle with given sides and angles stays kind "shape". A question about a table of data – values by group, '
        .'month, place or condition, as in biology, geography or physics experiments – shows it as kind "chart": '
        .'"chart.type" "bar" for groups or categories, "line" for change over time; "categories" the group names in '
        .'order, one series per measured set with its "label" ("" when only one) and one value per category; name '
        .'the value axis in "ylabel" with its unit ("Ağciyər həcmi, l") and the categories in "xlabel" when useful. '
        .'A part of a whole as early grades draw it – "which fraction is shaded?", "shade 3/8 of the strip" – is kind '
        .'"fraction": "fraction.shape" "bar" (a strip) or "circle", "parts" the number of equal parts, "shaded" how many '
        .'are shaded, "wholes" 1 (2–4 strips or circles side by side for a fraction above one, like 7/4); shape "none" for '
        .'other kinds. Ask only what the drawing shows; nothing is written on it. '
        .'A comparison – what two (or three) things have in common and how they differ: two characters of a novel, '
        .'plant and animal cells, two historical figures, two countries – is an open question on kind "venn": "sets" '
        .'the things compared ("Qaraca qız", "Hacı Kərim"), "shape" "oval", "regions" empty (the student fills them), '
        .'and the question\'s "venn_key" the model answer part by part – "a" only the first, "b" only the second, '
        .'"ab" both (with three: "c", "ac", "bc", "abc") – a few short points each. Sets in maths (A ∩ B, A ∪ B, how '
        .'many in only one, in both, in neither) use "shape" "circle", the counts as one number in each part\'s '
        .'"items", "universe" the whole ("Sinif (30 şagird)", "U"; "" for no box), "shade" the parts a question about '
        .'a shaded part shows; never write in a part the number the question asks. Otherwise "venn_key" is empty. '
        .'Music – notes, the stave, clefs, keys, intervals, chords, rhythm, the piano or the guitar – uses kind "music". '
        .'"music.view" "stave": "clef" treble or bass, "key" the number of sharps (negative for flats, 0 none), "time" '
        .'"2/4", "3/4", "4/4", "6/8", "C" or "none", and "notes" in order as short tokens: a pitch with its octave (middle C '
        .'is C4; "F#4", "Bb3") then "/" and the value – w whole, h half, q quarter, e eighth, s sixteenth – with a trailing '
        .'"." for dotted: "G4/q", "D5/h."; notes sounded together joined by "+": "C4+E4+G4/h"; a rest "r/q"; a bar line '
        .'"|"; ":" and a short label puts it under the note ("A4/q:?", "C5/q:1"); "?" alone is an empty place for the '
        .'student\'s note. Bars add up to the time signature. "names_under" true writes every note\'s name under it – '
        .'never when the question asks a name. "view" "piano": "piano_from" a C or F ("C4"), "piano_octaves" 1–3, '
        .'"piano_marked" the keys to mark ("C4", "E4", "G4"; drawn as dots – the question says "işarələnmiş", never a colour), "piano_labels" none, marked or all. "view" "guitar": '
        .'"guitar_view" "box" (a chord diagram, strings 6 to 1 left to right) or "neck", "guitar_start" 0 from the nut '
        .'(else the fret before the first shown), "guitar_frets" 4 or 5 (12 for a neck), "guitar_marks" "string:fret" '
        .'("5:3"; "5:3:1" adds a finger number), "guitar_open" and "guitar_muted" the strings played open or not at all. '
        .'The notes a question is about are on the figure, in "notes" – never only in its words ("these notes (Do-Mi-Sol)" '
        .'with an empty stave is wrong); and the words do not list them again when the student must read them off. '
        .'Notes are named do, re, mi, fa, sol, lya, si in Azerbaijani – in the question, the options and the answer as '
        .'well: "Sol major", "Lya minor", never "C major" or "La" (до, ре, ми… соль, ля, си in Russian); "names" '
        .'"letters" only when the teacher writes C, D, E. A student can answer a fill-in by writing notes: set '
        .'"music_input" to the figure\'s view ("stave", "piano", "guitar") and write the key as notes – "G4", or "C4 E4 '
        .'G4" in order, "C4+E4+G4" sounded together, "5:3 4:2" string:fret – e.g. "Write the note a fifth above" with a '
        .'stave ending in "?", "Mark the Do major chord on the keyboard" with an unmarked piano; the figure must not '
        .'already show the answer. Otherwise "music_input" is "none". The figure never names what is asked: when the '
        .'question asks for a note, an interval, a chord or a key, nothing on the figure says it. Unused fields: view '
        .'"none", empty lists, 0, false. '
        .'Statistics and probability of data – mean, median, mode, quartiles, range, σ, frequencies, shares, '
        .'correlation, the normal curve, the shape of a distribution – use kind "stats" (not "chart"): "stats.plot" '
        .'"histogram" (bars over classes; "polygon" for a frequency polygon, "ogive" for cumulative frequency), "box" '
        .'(the book\'s "qutu-qulp diaqramı"; several "groups" with a "label" each to compare classes), "dot", "stem" '
        .'(stem-and-leaf, "yarpaq-gövdə"), "pie" ("cats": a "label" and a "value" each), "scatter" ("points" x, y) or '
        .'"dist" (a curve: "dist" "normal" with "mu" and "sigma", or "skew" with "shape" left, right, symmetric, '
        .'bimodal or uniform; "skew_strength" weak, medium or strong for left and right; "marks_at" may put numbers '
        .'under the mode, median and mean marks, e.g. a mode of 40 and a mean of 50 when the question asks where the '
        .'median lies – a number the question asks is never among them; they decide the lean, so the mean lies toward the '
        .'tail: right-skewed mode < median < mean, left-skewed mean < median < mode). A shape figure draws ONE shape: use it only '
        .'on a question about that one shape, never on a matching or ordering question about several. A stats figure draws ONE data set '
        .'or ONE curve (only a box plot can show several "groups"): never ask to compare two histograms or two curves '
        .'("A və B") – compare groups with a box plot, or give the second set in the text. Give only the raw numbers in "data" (or a class table: "class_from", "class_width", '
        .'"class_counts") – never computed results: the drawing works out quartiles, classes, percents and areas '
        .'itself, exactly. Write data that gives the intended answer with tidy numbers (a whole-number median and '
        .'mean when asked, one clear mode when the mode is asked, 7–20 values). Quartiles are the book\'s: Q1 and Q3 are '
        .'the medians of the lower and upper halves, the median itself left out when the count is odd (for 5, 7, 9, 10, '
        .'11, 13, 14, 15, 16, 17, 18, 18, 20, 21, 37: Q1 = 10, Q2 = 15, Q3 = 18; for 10, 20, 30, 40, 50: Q1 = 15, Q3 = 45); '
        .'variance is Σ(x − x̄)²/n and σ its square root – the book\'s formula, also for numbers written in the '
        .'question text (σ of 10, 12, 14, 16, 18 is √8 ≈ 2,83, not 3,16) unless the question says "seçmə" (sample). '
        .'In "which statement is true / not true?" questions every true statement agrees with the data exactly and '
        .'every false one is clearly false – never "təxminən" (about), never a lean the data barely shows; exactly one '
        .'option is the answer. Ask a median, mean, mode or quartile only of raw data (box, dot, stem, or a '
        .'histogram from "data"), never of a class table, which has no exact one. For a normal curve shade the region '
        .'asked about ("shade" between, left, right or tails with "shade_a", "shade_b"; "z_axis" true for a standard '
        .'normal on z). Other distributions are "dist" with their numbers in "dist_params" (0 for the ones they do not use): '
        .'"binomial" (n, p), "poisson" (lambda), "geometric" (p; X counts trials to the first success), "hypergeometric" '
        .'(N, K, n), "negbinomial" (r, p; trials to the r-th success), "duniform" (a, b), "bernoulli" (p), "t" (df), '
        .'"chi2" (df) – in the text written as the symbol χ² alone, never spelled out ("xi-kvadrat", "khi-kvadrat", "chi-square"), "f" (df, df2), "uniform" (a, b), "exponential" (lambda), "gamma" (alpha = shape, beta = scale), '
        .'"beta" (alpha, beta), "lognormal" (mu, sigma). For a discrete one shade the k asked: "points" with "shade_k" '
        .'[3] for P(X = 3), "left" with "shade_a" 3 for P(X ≤ 3), "right" for P(X ≥ a), "between" for a ≤ X ≤ b; '
        .'"cumulative" true draws F(x) as steps. For a continuous one shade like the normal curve. A critical-value '
        .'question gives α in "dist_params.level" (0.05, 0.01) and draws no shading: t and z are two-sided, χ² and F '
        .'the right tail – ask exactly that. "normal_overlay" true draws the normal approximation over a binomial, or '
        .'the normal curve over a t curve. Keep n ≤ 30 for bars. "show" lists what the drawing may write on itself – "values" (bar counts, a pie\'s degrees, '
        .'r, each bar\'s probability, a pie slice\'s own number), "degrees" (a pie slice\'s angle), "percents", "quartiles", "mean" (also E(X)), "median", "mode", "sigma" (μ±kσ marks), "rule" (the 68–95–99.7 bands), '
        .'"area" (the shaded probability), "critical" (the critical values), "trend", "outliers", "polygon", "relative" – and NEVER contains what the question asks the student '
        .'to find. A question that asks the student to choose or build the right display ("which histogram shows this '
        .'table?") gives the data as a table in its text and draws no display: drawing it would be the answer. Name '
        .'what is measured in "xlabel" ("Bal", "Boy, sm"). Unused stats fields are 0, [], false or '
        .'"none", plot "none" for other kinds. '
        .'For a question that needs a real picture – an organ, a plant or animal, a landform, an instrument, a '
        .'map, a historical object – and only when the teacher asks for pictures (şəkil, картинка) or the question '
        .'cannot be asked without one, use kind "image" with "image_query": a short search phrase for a web image search, '
        .'the subject itself, written in the EXAM language, then " | " and the same phrase in English (a Russian test: '
        .'"строение сердца человека схема | human heart diagram", an Azerbaijani one: "insan ürəyinin quruluşu | human '
        .'heart diagram", an English one just "human heart diagram"); the picture is found for you, preferring diagrams '
        .'whose labels are in the exam language, or with no text, so write the question so that any typical picture of '
        .'that subject fits it. Never ask for a picture of the '
        .'answer itself: "which organ is this?" can show a heart, "which organ pumps the blood?" cannot. Leave the '
        .'unused parts of '
        .'each figure empty: no functions for a solid or shape, shape "none" where not used, "" for image_query. "alt" '
        .'describes the figure in one sentence in the exam language; labels too. When the answer choices themselves '
        .'are figures – "which graph shows y = x^2?", "which of these is a cone?" – give each option a short distinct '
        .'caption in "options" ("I", "II", "III", "IV") with "answer" copying the right caption, and one figure per '
        .'option in slots "option_1", "option_2"… in the options\' order. An "answer" figure is for the answer key '
        .'only – never shown to students before they answer – e.g. the graph with the roots the student had to find '
        .'marked; leave it out when it adds nothing.';

    /**
     * Generate exam questions from uploaded documents + an assessment spec.
     *
     * Spec keys (all optional except language + counts):
     *   language: string ("auto" allowed)
     *   counts: array<type, int> — EXACT number per question type
     *   bloom: array<level, int> — target % distribution (soft guidance)
     *   subject, grade, curriculum, assessment_type, difficulty, topic: string
     *   use_passage: bool — attach a shared reading passage to some questions
     *   instructions: string — teacher's free-text extras
     *   curriculum_context: array{toc, chapters} — official-curriculum grounding
     *   exemplars: array — real exam questions to imitate in style (never copy)
     *   reference: array — the teacher's own earlier tests to model this one on (never copy)
     *
     * @param  Collection<int, Document>  $documents
     * @return array{model: string, language: string, questions: array<int, array<string, mixed>>}
     */
    public function generateQuestions(Collection $documents, array $spec): array
    {
        $apiKey = config('services.openrouter.key');

        if (empty($apiKey)) {
            throw new RuntimeException('OPENROUTER_API_KEY is not set. Add it to your .env file.');
        }

        $model = config('services.openrouter.model');
        $payload = $this->generationPayload($documents, $spec);

        // A reply cut off mid-way (the provider drops it now and then) is asked for once more.
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer '.$apiKey,
                    'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                    'X-Title' => (string) config('services.openrouter.app_name'),
                ])
                    ->connectTimeout(15) // fail fast on DNS/connection problems
                    ->timeout((int) config('services.openrouter.timeout', 240))
                    ->acceptJson()
                    ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
            } catch (ConnectionException $e) {
                throw new RuntimeException(
                    'The AI service took too long to respond. Large PDFs are slow to read – try a smaller or '
                    .'lower-resolution file, fewer questions, or fewer variants.',
                );
            }

            if ($response->failed()) {
                $message = $response->json('error.message') ?? $response->body();
                throw new RuntimeException('OpenRouter request failed: '.$message);
            }

            $content = $response->json('choices.0.message.content');

            if (! is_string($content) || $content === '') {
                throw new RuntimeException('OpenRouter returned an empty response.');
            }

            try {
                $parsed = $this->decodeJson($content);
                break;
            } catch (RuntimeException $e) {
                Log::warning('generation: unparseable reply', ['attempt' => $attempt, 'finish' => $response->json('choices.0.finish_reason'), 'native_finish' => $response->json('choices.0.native_finish_reason')]);
                if ($attempt >= 2 || $response->json('choices.0.finish_reason') === 'length') {
                    throw $e;
                }
            }
        }

        return $this->generatedQuestions($parsed, $response->json('model') ?? $model);
    }

    /**
     * The generation request for a spec: the system brief, the teacher's
     * request with the materials, the schema and an output cap.
     *
     * @param  Collection<int, Document>  $documents
     * @return array<string, mixed>
     */
    private function generationPayload(Collection $documents, array $spec): array
    {
        $payload = [
            'model' => config('services.openrouter.model'),
            'messages' => [
                ['role' => 'system', 'content' => $this->systemPrompt($spec)],
                ['role' => 'user', 'content' => $this->buildUserContent($documents, $spec)],
            ],
            'response_format' => $this->responseFormat(self::figureKinds($spec)),
            // Cap output size: an exam never needs the model's 64k default, and an
            // uncapped request makes OpenRouter reserve credit for the full max.
            'max_tokens' => $this->maxTokens(array_sum($spec['counts'] ?? []), $this->passageReserve($spec)),
        ];
        $payload = $this->withExamReasoning($payload);

        // Only attach the PDF parser plugin if a PDF was uploaded.
        if ($documents->contains(fn (Document $d) => $d->isPdf())) {
            $payload['plugins'] = [[
                'id' => 'file-parser',
                'pdf' => ['engine' => config('services.openrouter.pdf_engine', 'native')],
            ]];
        }

        return $payload;
    }

    /**
     * @return array{model: string, language: string, questions: array<int, array<string, mixed>>}
     */
    private function generatedQuestions(array $parsed, string $model): array
    {
        $questions = $parsed['questions'] ?? null;

        if (! is_array($questions) || $questions === []) {
            throw new RuntimeException('The AI did not return any questions. Try again or adjust your inputs.');
        }

        return [
            'model' => $model,
            'language' => is_string($parsed['language'] ?? null) ? trim($parsed['language']) : '',
            'questions' => $this->normalizeQuestions($questions),
        ];
    }

    /**
     * Rewrite an existing exam according to the teacher's instruction.
     *
     * The model is given the finished questions and one sentence about what to
     * change ("make question 3 harder", "translate to Russian", "swap the open
     * questions for multiple choice"). It returns the whole set again, because
     * a question the teacher did not mention still has to come back unchanged
     * and in order — asking for a diff and merging it is a second place for the
     * shapes to go wrong.
     *
     * Reuses the generation schema, decoder and normaliser, so a refined
     * question is validated exactly as hard as a generated one.
     *
     * @param  array<int, array<string, mixed>>  $questions  current questions, in order
     * @return array{model: string, language: string, questions: array<int, array<string, mixed>>}
     */
    public function refineQuestions(array $questions, string $instruction, array $spec = []): array
    {
        $apiKey = config('services.openrouter.key');

        if (empty($apiKey)) {
            throw new RuntimeException('OPENROUTER_API_KEY is not set. Add it to your .env file.');
        }

        $model = config('services.openrouter.model');

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $this->refineSystemPrompt($spec)],
                ['role' => 'user', 'content' => $this->refineUserContent($questions, $instruction, $spec)],
            ],
            'response_format' => $this->responseFormat(self::figureKinds($spec, $questions)),
            // The set comes back whole, so budget for what is already there plus
            // room to grow if the teacher asked for more questions. Shared
            // reading texts are echoed per question, so they get their own room.
            'max_tokens' => $this->maxTokens(
                count($questions) + 5,
                (int) ceil(array_sum(array_map(
                    fn ($q) => mb_strlen((string) ($q['passage'] ?? '')) / 3,
                    $questions,
                ))),
            ),
        ];
        $payload = $this->withExamReasoning($payload);

        // A reply cut off mid-way (the provider drops one now and then) is asked for once more.
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer '.$apiKey,
                    'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                    'X-Title' => (string) config('services.openrouter.app_name'),
                ])
                    ->connectTimeout(15)
                    ->timeout((int) config('services.openrouter.timeout', 240))
                    ->acceptJson()
                    ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
            } catch (ConnectionException $e) {
                throw new RuntimeException('The AI service took too long to respond. Try a shorter instruction.');
            }

            if ($response->failed()) {
                $message = $response->json('error.message') ?? $response->body();
                throw new RuntimeException('OpenRouter request failed: '.$message);
            }

            $content = $response->json('choices.0.message.content');

            if (! is_string($content) || $content === '') {
                throw new RuntimeException('OpenRouter returned an empty response.');
            }

            try {
                $parsed = $this->decodeJson($content);
                break;
            } catch (RuntimeException $e) {
                Log::warning('refine: unparseable reply', ['attempt' => $attempt, 'finish' => $response->json('choices.0.finish_reason')]);
                if ($attempt >= 2 || $response->json('choices.0.finish_reason') === 'length') {
                    throw $e;
                }
            }
        }
        $refined = $parsed['questions'] ?? null;

        if (! is_array($refined) || $refined === []) {
            throw new RuntimeException('The AI did not return any questions. Try rewording your instruction.');
        }

        return [
            'model' => $response->json('model') ?? $model,
            'language' => is_string($parsed['language'] ?? null) ? trim($parsed['language']) : '',
            'questions' => $this->normalizeQuestions($refined),
        ];
    }

    private function refineSystemPrompt(array $spec): string
    {
        $language = (string) ($spec['language'] ?? '');
        $langRule = $language !== '' && ! $this->isAuto($language)
            ? "The exam is written in {$language}. Keep it in {$language} unless the teacher asks for another language, in which case translate every question."
            : 'Keep the exam in the language it is already written in, unless the teacher asks for another language.';

        $context = [];
        foreach (['subject' => 'Subject', 'grade' => 'Grade', 'curriculum' => 'Curriculum', 'difficulty' => 'Difficulty'] as $key => $label) {
            if (! empty($spec[$key])) {
                $context[] = "{$label}: {$spec[$key]}";
            }
        }
        // A test written for a standardized exam stays in that exam's format
        // through every revision, including the questions the teacher adds.
        if ($exam = self::exam($spec)) {
            $context[] = 'Exam: practice for the '.$exam['name'].'. Keep every question, new or revised, in that exam\'s format: '
                .implode(' ', $exam['format'])
                .(isset($exam['mcq']) ? ' Multiple choice: '.$exam['mcq'].'.'
                    : (isset($exam['options']) ? " Multiple-choice questions have exactly {$exam['options']} options." : ''));
        }
        $contextRule = $context === [] ? '' : "\n\nThe exam's context, unchanged by this request:\n- ".implode("\n- ", $context);

        $mathRule = <<<'MATH'

Mathematics and formulas: write them the way the exam already does — inline LaTeX between single dollar signs, e.g. $x^2 + 3x - 4 = 0$. Never invent a different notation for a question you are leaving alone.
MATH;
        $mathRule .= "\n\n".self::CODE_RULE;
        $explanationRule = self::EXPLANATION_RULE;
        $mathRule .= "\n\nA question's text may hold markers like [[picture 1]]: a picture the teacher put there. Keep each "
            .'marker exactly as written, once, in the same place in the sentence – move it only if the instruction asks – '
            .'and never add markers of your own. A translation leaves the markers as they are.';
        if (config('features.figures')) {
            $mathRule .= "\n\n".self::FIGURE_RULE
                ."\n\nThe instruction may ask to add, change or remove figures, graphs or pictures: do it in that "
                .'question\'s "figures". Every figure the instruction does not touch comes back exactly as given – a '
                .'picture shown with image_query "keep …" stays by returning it unchanged. A translation translates the '
                .'figures\' words too – labels, axis names, alt, units ("5 sm" → "5 см") – and keeps their numbers; a kept '
                .'picture whose alt shows it carries words or labels is searched again instead, with a new image_query in '
                .'the new language. Every new image_query is written in the language the exam is in after this instruction.';
        }

        return <<<PROMPT
You are an expert exam author revising an assessment a teacher has already generated.

You will be given the current questions as JSON and one instruction from the teacher. Apply that instruction and return the COMPLETE set of questions.

Rules:
- Change only what the instruction asks for. Every other question must come back byte-for-byte as it arrived, in the same order and with the same points, options, answer, explanation and metadata.
- If the instruction names a question by number, that number is its position in the list you were given, counting from 1.
- Keep the same number of questions unless the instruction asks you to add or remove some.
- A non-empty "passage" is a shared reading text, often the teacher's own words. Return it byte-for-byte on every question that already carries it, even when you rewrite the question itself, and never move it onto a question that has an empty passage.
- Every question you do rewrite must still obey its type's shape: multiple choice needs 2-6 options with the answer copied verbatim from them; true/false needs exactly two options; a fill-in-the-blank prompt contains ____ and a non-empty answer; matching needs 3-6 pairs with distinct right-hand sides; ordering lists its items already in the correct order; an open question carries model-answer guidance in its answer field.
- For any question you write or rewrite: {$explanationRule}
- {$langRule}{$contextRule}{$mathRule}

Return ONLY the JSON object described by the schema. No prose, and no fences around the JSON itself (code fences inside a string, as described for code, are expected).
PROMPT;
    }

    /**
     * @param  array<int, array<string, mixed>>  $questions
     */
    private function refineUserContent(array $questions, string $instruction, array $spec): string
    {
        $topic = (string) ($spec['topic'] ?? '');
        $header = $topic !== '' ? "Exam title: {$topic}\n\n" : '';

        $current = json_encode(
            ['questions' => $questions],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
        );

        return $header
            ."The teacher's instruction:\n".trim($instruction)
            ."\n\nThe exam as it stands now:\n".$current;
    }

    /**
     * Generate a class material (lesson plan / worksheet / study notes) from
     * documents + instructions. Returns markdown content.
     *
     * @param  Collection<int, Document>  $documents
     * @return array{model: string, language: string, content: string}
     */
    public function generateMaterial(
        Collection $documents,
        string $language,
        string $kind,
        ?string $instructions = null,
        ?string $title = null,
    ): array {
        $apiKey = config('services.openrouter.key');

        if (empty($apiKey)) {
            throw new RuntimeException('OPENROUTER_API_KEY is not set. Add it to your .env file.');
        }

        $model = config('services.openrouter.model');

        $kindBrief = match ($kind) {
            'lesson_plan' => 'a complete LESSON PLAN: learning objectives, required materials, a timed sequence '
                .'of activities (warm-up, presentation, practice, wrap-up), differentiation tips and a homework idea',
            'worksheet' => 'a student WORKSHEET: a short recap of the key ideas, then varied practice exercises '
                .'grouped from easier to harder (fill-in, matching, short problems), WITHOUT answers inline; put '
                .'a compact answer key at the very end under a heading',
            default => 'clear STUDY NOTES: a well-structured summary of the material with headings, bullet '
                .'points, key terms with short definitions, worked examples and common pitfalls',
        };

        $langRule = $this->isAuto($language)
            ? 'Detect the primary language of the teaching materials and write EVERYTHING in it. Report that '
                .'language (in English, e.g. "Azerbaijani") in the `language` field.'
            : "Write EVERYTHING in {$language}. Set the `language` field to \"{$language}\".";

        $mathRule = 'For real math (fractions, roots, powers, sums, Greek letters), write inline LaTeX between '
            .'single dollar signs. Simple superscripts/subscripts in prose may use ^{...} and _{...}. Never write a '
            .'LaTeX command (\\times, \\div, \\leq…) outside dollar signs: in prose use the plain symbol (×, ÷, ≤).';

        $system = "You are an experienced teacher and instructional designer creating {$kindBrief}.\n"
            ."- {$langRule}\n"
            ."- {$mathRule}\n"
            .'- Return well-formatted MARKDOWN in the `content` field: use ## headings, bullet lists, numbered '
            ."steps and tables where they help. No preamble – start directly with the material.\n"
            .'- Ground everything in the attached material; do not invent facts beyond it.';

        $intro = 'Create the material based on the attached teaching material.';
        // The title is what the teacher typed as the topic; without files it is often the only thing said.
        if (! empty($title)) {
            $intro .= "\n\nTopic (the material's title, keep to it exactly – subject, grade and theme): ".$title;
        }
        if (! empty($instructions)) {
            $intro .= "\n\nTeacher's additional instructions:\n".$instructions;
        }
        if ($documents->isEmpty()) {
            $intro .= "\n\n(No files were attached – base the material on the instructions above.)";
        }

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => array_merge(
                    [['type' => 'text', 'text' => $intro]],
                    $this->documentParts($documents),
                )],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'material',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'language' => ['type' => 'string'],
                            'content' => ['type' => 'string'],
                        ],
                        'required' => ['language', 'content'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'max_tokens' => (int) config('services.openrouter.max_tokens') ?: 16000,
        ];

        if ($documents->contains(fn (Document $d) => $d->isPdf())) {
            $payload['plugins'] = [[
                'id' => 'file-parser',
                'pdf' => ['engine' => config('services.openrouter.pdf_engine', 'native')],
            ]];
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])
                ->connectTimeout(15)
                ->timeout((int) config('services.openrouter.timeout', 240))
                ->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException) {
            throw new RuntimeException(
                'The AI service took too long to respond. Large PDFs are slow to read – try a smaller file.',
            );
        }

        if ($response->failed()) {
            $message = $response->json('error.message') ?? $response->body();
            throw new RuntimeException('OpenRouter request failed: '.$message);
        }

        $raw = $response->json('choices.0.message.content');

        if (! is_string($raw) || $raw === '') {
            throw new RuntimeException('OpenRouter returned an empty response.');
        }

        $parsed = $this->decodeJson($raw);
        $content = trim((string) ($parsed['content'] ?? ''));

        if ($content === '') {
            throw new RuntimeException('The AI did not return any content. Try again or adjust your inputs.');
        }

        return [
            'model' => $response->json('model') ?? $model,
            'language' => is_string($parsed['language'] ?? null) ? trim($parsed['language']) : '',
            'content' => $content,
        ];
    }

    /**
     * Grade a student's open answers against the model answers. Items:
     * [{id, prompt, model_answer, points, student_answer}]. Returns
     * ['grades' => [id => score], 'feedback' => [id => text], 'model' => ...].
     * Scores are clamped server-side — the model is never trusted on bounds.
     */
    public function gradeOpenAnswers(array $items, string $language): array
    {
        $apiKey = config('services.openrouter.key');

        if (empty($apiKey)) {
            throw new RuntimeException('OPENROUTER_API_KEY is not set. Add it to your .env file.');
        }

        $model = config('services.openrouter.model');

        $system = <<<PROMPT
You are a fair, encouraging teacher grading a student's answers to open questions.
For EVERY item you receive, compare the student's answer to the model answer and award a score.

Rules:
- Score between 0 and the item's max points (fractions like 1.5 are allowed).
- Judge MEANING, not wording. Partial understanding earns partial credit.
- An empty, irrelevant or "I don't know" answer earns 0.
- Write 1-2 sentences of feedback for the student: what was right, what was missing.
- Write ALL feedback in this language: {$language}.
- Return one result per item, with the item's exact id.
PROMPT;

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => json_encode(['items' => $items], JSON_UNESCAPED_UNICODE)],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'grading',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'grades' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'id' => ['type' => 'integer'],
                                        'score' => ['type' => 'number'],
                                        'feedback' => ['type' => 'string'],
                                    ],
                                    'required' => ['id', 'score', 'feedback'],
                                    'additionalProperties' => false,
                                ],
                            ],
                        ],
                        'required' => ['grades'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'max_tokens' => min(16000, 500 + count($items) * 300),
        ];

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])
                ->connectTimeout(15)
                ->timeout((int) config('services.openrouter.timeout', 240))
                ->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException) {
            throw new RuntimeException('The AI grading service took too long to respond.');
        }

        if ($response->failed()) {
            $message = $response->json('error.message') ?? $response->body();
            throw new RuntimeException('OpenRouter request failed: '.$message);
        }

        $content = $response->json('choices.0.message.content');

        if (! is_string($content) || $content === '') {
            throw new RuntimeException('OpenRouter returned an empty response.');
        }

        $parsed = $this->decodeJson($content);
        $rows = $parsed['grades'] ?? null;

        if (! is_array($rows)) {
            throw new RuntimeException('The AI did not return grades.');
        }

        // Clamp to each item's max points and keep only known ids.
        $maxByid = collect($items)->keyBy('id')->map(fn ($i) => (float) $i['points']);
        $grades = [];
        $feedback = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if (! $maxByid->has($id)) {
                continue;
            }
            $grades[$id] = round(min(max((float) ($row['score'] ?? 0), 0.0), $maxByid[$id]), 2);
            $feedback[$id] = mb_substr(trim((string) ($row['feedback'] ?? '')), 0, 1000);
        }

        if ($grades === []) {
            throw new RuntimeException('The AI did not grade any answers.');
        }

        return [
            'model' => $response->json('model') ?? $model,
            'grades' => $grades,
            'feedback' => $feedback,
        ];
    }

    /**
     * OCR a batch of scanned textbook page images (Gemini reads images natively).
     * Returns the transcribed text per page, aligned to the input order — math is
     * transcribed as LaTeX $...$. Used one-time during curriculum ingestion for
     * image-based (scanned) textbooks.
     *
     * @param  array<int, string>  $images  raw JPEG/PNG binaries, in reading order
     * @return array<int, string> transcribed text per page (same order)
     */
    /** Usage of the last ocrPages() call (OpenRouter's usage block: tokens, cost in USD). */
    public array $lastOcrUsage = [];

    public function ocrPages(array $images, string $language = 'Azerbaijani'): array
    {
        $apiKey = config('services.openrouter.key');
        if (empty($apiKey)) {
            throw new RuntimeException('OPENROUTER_API_KEY is not set.');
        }
        if ($images === []) {
            return [];
        }

        $model = config('services.openrouter.model');
        $count = count($images);

        $content = [[
            'type' => 'text',
            'text' => "Transcribe the text from these {$count} scanned textbook page(s), written in {$language}, in "
                .'reading order. Return exactly one entry per page in the SAME order. Copy the body text verbatim; '
                .'write EVERY mathematical formula as LaTeX inside single dollar signs $...$ (e.g. $x^2 = 49$, '
                .'$\frac{a}{b}$). Skip page numbers, running headers/footers and figure captions. If a page has no '
                .'readable text, return an empty string for it. Output ONLY the JSON described by the schema.',
        ]];
        foreach ($images as $bin) {
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode($bin)]];
        }

        $payload = [
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => $content]],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'ocr',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'pages' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'additionalProperties' => false,
                                    'properties' => ['text' => ['type' => 'string']],
                                    'required' => ['text'],
                                ],
                            ],
                        ],
                        'required' => ['pages'],
                    ],
                ],
            ],
            'max_tokens' => min(48000, 1000 + $count * 1200),
            'usage' => ['include' => true],
        ];

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])->connectTimeout(15)->timeout(240)->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException) {
            throw new RuntimeException('The OCR service timed out.');
        }

        if ($response->failed()) {
            throw new RuntimeException('OCR request failed: '.($response->json('error.message') ?? $response->body()));
        }

        $this->lastOcrUsage = (array) ($response->json('usage') ?? []);
        $parsed = $this->decodeJson((string) $response->json('choices.0.message.content'));
        $rows = is_array($parsed['pages'] ?? null) ? $parsed['pages'] : [];

        $out = [];
        foreach (array_keys($images) as $i) {
            $out[$i] = isset($rows[$i]['text']) ? trim((string) $rows[$i]['text']) : '';
        }

        return $out;
    }

    /**
     * The answer-key check after generation (AnswerChecker), in one call per
     * exam: the model solves the "solve" items itself, never shown the key,
     * and writes a clean explanation for each "explain" item, whose correct
     * answer it is given. A solve item marked "explain" gets an explanation
     * of the model's own answer, used only when that answer agrees with the key.
     *
     * @param  list<array<string, mixed>>  $solve  each with an integer "id"
     * @param  list<array<string, mixed>>  $explain  each with an integer "id" and its "answer"
     * @return array{solved: array<int, array{answer: string, also_correct: list<string>, confidence: string, explanation: string}>, explained: array<int, string>}
     */
    public function reviewAnswers(array $solve, array $explain, string $language): array
    {
        $apiKey = config('services.openrouter.key');
        if (empty($apiKey)) {
            throw new RuntimeException('OPENROUTER_API_KEY is not set.');
        }

        $payload = $this->reviewPayload($solve, $explain, $language);

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])->connectTimeout(15)->timeout((int) config('services.openrouter.timeout', 240))->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException) {
            throw new RuntimeException('The key check timed out.');
        }
        if ($response->failed()) {
            throw new RuntimeException('Key check failed: '.($response->json('error.message') ?? $response->status()));
        }

        return $this->reviewReply($response);
    }

    /**
     * reviewAnswers for several batches at once, sent in parallel: a long
     * exam's check takes as long as its slowest batch instead of the sum.
     * $onBatch(items) runs as each batch lands. A batch that fails is left
     * out of the result (its questions stay as they were); only when every
     * batch fails does this throw.
     *
     * @param  list<array{solve: list<array<string, mixed>>, explain: list<array<string, mixed>>}>  $batches
     * @param  (callable(int): void)|null  $onBatch
     * @return array{solved: array<int, array{answer: string, also_correct: list<string>, confidence: string, explanation: string}>, explained: array<int, string>}
     */
    public function reviewAnswersBatched(array $batches, string $language, ?callable $onBatch = null): array
    {
        $apiKey = config('services.openrouter.key');
        if (empty($apiKey)) {
            throw new RuntimeException('OPENROUTER_API_KEY is not set.');
        }
        if (count($batches) === 1) {
            $reply = $this->reviewAnswers($batches[0]['solve'], $batches[0]['explain'], $language);
            $onBatch && $onBatch(count($batches[0]['solve']) + count($batches[0]['explain']));

            return $reply;
        }

        $out = ['solved' => [], 'explained' => []];
        $landed = 0;
        $this->openRouterBatch(
            array_map(fn ($b) => $this->reviewPayload($b['solve'], $b['explain'], $language), $batches),
            function (int $key, $response) use (&$out, &$landed, $batches, $onBatch) {
                try {
                    $reply = $this->reviewReply($response);
                } catch (Throwable $e) {
                    Log::warning('answer check: batch unreadable', ['batch' => $key, 'error' => $e->getMessage()]);

                    return;
                }
                $out['solved'] += $reply['solved'];
                $out['explained'] += $reply['explained'];
                $landed++;
                $onBatch && $onBatch(count($batches[$key]['solve']) + count($batches[$key]['explain']));
            },
        );
        if ($landed === 0) {
            throw new RuntimeException('Key check failed for every batch.');
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function reviewPayload(array $solve, array $explain, string $language): array
    {
        $system = "You are checking the answer key of a school exam written in {$language}.\n\n"
            .'SOLVE: answer each item yourself, carefully, as an expert would. Work it out step by step in "work" '
            .'(short notes, at most about 60 words), then give "answer": for "choice" the letter of the one correct '
            .'option; for "fill_blank" the word, number or phrase that goes in the blank; for "matching" the letters '
            .'of the right-hand items in the order of the left-hand items, comma-separated (e.g. "B,A,C"); for '
            .'"ordering" the item letters in the correct order, comma-separated. For "choice" also list in "also_correct" the letter '
            .'of every OTHER option that is just as correct – the same value written another way (30%, 0.3 and 3/10 are '
            .'one value), or an equally true statement – and [] when only one option is right. An option that covers the '
            .'others ("all of the above") is the one answer, not a second one. "confidence" is "high" only when you '
            .'are certain – a question that is ambiguous, opinion-based or depends on a source you cannot see is '
            ."\"low\". Copy the item's \"id\". An item may carry \"figure\" (what its statistics drawing shows) and "
            .'"figure_facts" (numbers computed exactly from that drawing\'s data): trust the facts over your own arithmetic.'."\n\n"
            .'EXPLAIN: the correct answer is given; write only the explanation of it.'."\n\n"
            ."Every explanation you write (EXPLAIN items, and SOLVE items marked \"explain\": true – for your own answer) is 1-3 short sentences in {$language}, "
            .'giving only the final reasoning – never thinking aloud, self-corrections, "wait", "let me re-check" or '
            .'"actually". It must agree with the answer. Write maths as inline LaTeX between single dollar signs and '
            .'code in backticks. For SOLVE items not marked "explain", set "explanation" to "".';

        $user = json_encode(['solve' => $solve, 'explain' => $explain], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $payload = [
            'model' => config('services.openrouter.check_model') ?: config('services.openrouter.model'),
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'key_check',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'solved' => ['type' => 'array', 'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'properties' => [
                                    'id' => ['type' => 'integer'],
                                    'work' => ['type' => 'string'],
                                    'answer' => ['type' => 'string'],
                                    'also_correct' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                                    'explanation' => ['type' => 'string'],
                                ],
                                'required' => ['id', 'work', 'answer', 'also_correct', 'confidence', 'explanation'],
                            ]],
                            'explained' => ['type' => 'array', 'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'properties' => [
                                    'id' => ['type' => 'integer'],
                                    'explanation' => ['type' => 'string'],
                                ],
                                'required' => ['id', 'explanation'],
                            ]],
                        ],
                        'required' => ['solved', 'explained'],
                    ],
                ],
            ],
            // Solving is reasoning: the model thinks first (billed, not returned).
            'reasoning' => ['effort' => 'medium', 'exclude' => true],
            'max_tokens' => min(32000, 6000 + 300 * count($solve) + 200 * count($explain)),
        ];

        return $payload;
    }

    /**
     * @return array{solved: array<int, array{answer: string, also_correct: list<string>, confidence: string, explanation: string}>, explained: array<int, string>}
     */
    private function reviewReply(Response $response): array
    {
        $parsed = $this->decodeJson((string) $response->json('choices.0.message.content'));
        $solved = [];
        foreach ((array) ($parsed['solved'] ?? []) as $row) {
            if (is_array($row) && is_int($row['id'] ?? null)) {
                $solved[$row['id']] = [
                    'answer' => trim((string) ($row['answer'] ?? '')),
                    'also_correct' => array_values(array_filter(array_map(fn ($l) => strtoupper(trim((string) $l, " \t.)")), (array) ($row['also_correct'] ?? [])))),
                    'confidence' => (string) ($row['confidence'] ?? 'low'),
                    'explanation' => trim((string) ($row['explanation'] ?? '')),
                ];
            }
        }
        $explained = [];
        foreach ((array) ($parsed['explained'] ?? []) as $row) {
            if (is_array($row) && is_int($row['id'] ?? null)) {
                $explained[$row['id']] = trim((string) ($row['explanation'] ?? ''));
            }
        }

        return ['solved' => $solved, 'explained' => $explained];
    }

    /**
     * Several chat completions sent at once. $onReply(key, response) runs as
     * each successful reply lands; the keys of those that failed (an error
     * status or no answer in time) are returned.
     *
     * @param  array<int, array<string, mixed>>  $payloads
     * @param  callable(int, Response): void  $onReply
     * @return list<int>
     */
    private function openRouterBatch(array $payloads, callable $onReply, ?int $timeout = null): array
    {
        $failed = [];
        $headers = [
            'Authorization' => 'Bearer '.config('services.openrouter.key'),
            'HTTP-Referer' => (string) config('services.openrouter.site_url'),
            'X-Title' => (string) config('services.openrouter.app_name'),
        ];
        $url = rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions';
        $timeout ??= (int) config('services.openrouter.timeout', 240);

        Http::batch(function (Batch $batch) use ($payloads, $headers, $url, $timeout) {
            foreach ($payloads as $key => $payload) {
                $batch->as((string) $key)->withHeaders($headers)->connectTimeout(15)->timeout($timeout)
                    ->acceptJson()->post($url, $payload);
            }
        })
            ->progress(function (Batch $batch, int|string $key, $response) use ($onReply) {
                $onReply((int) $key, $response);
            })
            ->catch(function (Batch $batch, int|string $key, $reason) use (&$failed) {
                $failed[] = (int) $key;
                Log::warning('openrouter batch: request failed', [
                    'key' => $key,
                    'error' => $reason instanceof Response
                        ? ($reason->json('error.message') ?? $reason->status())
                        : $reason->getMessage(),
                    // The provider's own words ("schema too complex", "context too long"…), when it gave them.
                ] + ($reason instanceof Response && is_string($reason->json('error.metadata.raw')) ? ['provider' => mb_substr($reason->json('error.metadata.raw'), 0, 300)] : []));
            })
            ->send();

        return $failed;
    }

    /**
     * A plan for the exam, one line per question: its type, sub-topic and
     * idea. The small fast model writes it in a few seconds, so the questions
     * themselves can be written in parallel parts that do not overlap. For
     * one variant of several, it is told which one it plans and what the
     * others' plans hold, so the variants come out different. Null when no
     * usable plan comes back: the exam is then written in one call as before.
     *
     * @param  Collection<int, Document>  $documents
     * @param  array<int, list<array{type: string, subtopic: string, idea: string}>>  $siblings  other variants' plans, by variant number
     * @return list<array{type: string, subtopic: string, idea: string}>|null in the order of $spec['counts']
     */
    public function outlineQuestions(Collection $documents, array $spec, int $variant = 1, int $variants = 1, array $siblings = []): ?array
    {
        $apiKey = config('services.openrouter.key');
        $counts = array_filter(array_map('intval', $spec['counts'] ?? []), fn ($n) => $n > 0);
        if (empty($apiKey) || $counts === []) {
            return null;
        }
        $total = array_sum($counts);
        $language = $this->isAuto((string) ($spec['language'] ?? 'auto')) ? 'the language of the material' : (string) $spec['language'];

        $mix = implode(', ', array_map(fn ($type, $n) => "{$n} \"{$type}\"", array_keys($counts), $counts));
        $context = array_filter([
            ! empty($spec['subject']) ? 'Subject: '.$spec['subject'] : null,
            ! empty($spec['grade']) ? 'Grade/level: '.$spec['grade'] : null,
            ! empty($spec['topic']) ? 'Topic: '.$spec['topic'] : null,
            ($exam = self::exam($spec)) !== null ? 'Exam: practice for the '.$exam['name'] : null,
            ! empty($spec['difficulty']) ? 'Difficulty: '.$spec['difficulty'] : null,
            ltrim(self::stateLanguageRule($spec), '- ') ?: null,
        ]);

        $system = "You plan a school exam before it is written. Do NOT write the questions. Return exactly {$total} items, "
            ."one per question, with exactly this mix of types: {$mix}. For each item give \"type\", \"subtopic\" (a few words) "
            .'and "idea" (one short sentence: what exactly the question asks or makes the student do – the skill, the '
            .'case, the numbers or example to use). Cover the whole topic and the teaching material evenly, from easier to '
            .'harder within the requested difficulty; no two items may ask the same thing. Follow the teacher\'s '
            ."instructions. Write subtopic and idea in {$language}, briefly."
            .($context !== [] ? "\n\n".implode("\n", $context) : '');
        $figures = (bool) config('features.figures');
        if ($figures) {
            $system .= "\n\n".self::outlineFigureRule($spec, $total);
        }
        if ($variants > 1) {
            $system .= "\n\nThis is VARIANT {$variant} of {$variants} of the same test. All variants test the same skills, "
                .'kinds of question and difficulty, but each has its own questions: different numbers, examples, '
                .'contexts and wording. Never repeat an idea of another variant.';
            foreach ($siblings as $n => $items) {
                $system .= "\n\nVariant {$n} already has:".self::outlineLines($items);
            }
        }

        $payload = [
            'model' => (string) (config('services.openrouter.interpret_model') ?: config('services.openrouter.model')),
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $this->buildUserContent($documents, $spec)],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'exam_outline',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'items' => ['type' => 'array', 'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'properties' => [
                                    'type' => ['type' => 'string', 'enum' => array_keys($counts)],
                                    'subtopic' => ['type' => 'string'],
                                    'idea' => ['type' => 'string'],
                                ] + ($figures ? ['figure' => ['type' => 'string', 'enum' => ['none', ...array_keys(self::FIGURE_KINDS), 'picture']]] : []),
                                'required' => ['type', 'subtopic', 'idea', ...($figures ? ['figure'] : [])],
                            ]],
                        ],
                        'required' => ['items'],
                    ],
                ],
            ],
            'max_tokens' => 800 + 150 * $total,
        ];
        if ($documents->contains(fn (Document $d) => $d->isPdf())) {
            $payload['plugins'] = [[
                'id' => 'file-parser',
                'pdf' => ['engine' => config('services.openrouter.pdf_engine', 'native')],
            ]];
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])->connectTimeout(10)->timeout(60)->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
            if ($response->failed()) {
                Log::warning('exam outline: request failed', ['status' => $response->status()]);

                return null;
            }
            $items = (array) ($this->decodeJson((string) $response->json('choices.0.message.content'))['items'] ?? []);
        } catch (Throwable $e) {
            Log::warning('exam outline: no plan', ['error' => $e->getMessage()]);

            return null;
        }

        // Held to the mix: extras dropped, a short type filled with open items
        // ("any further question of this type") — the writer still knows the counts.
        $byType = array_fill_keys(array_keys($counts), []);
        foreach ($items as $item) {
            $type = is_array($item) ? (string) ($item['type'] ?? '') : '';
            if (isset($byType[$type]) && count($byType[$type]) < $counts[$type]) {
                $byType[$type][] = [
                    'type' => $type,
                    'subtopic' => mb_substr(trim((string) ($item['subtopic'] ?? '')), 0, 120),
                    'idea' => mb_substr(trim((string) ($item['idea'] ?? '')), 0, 300),
                    'figure' => isset(self::FIGURE_KINDS[$item['figure'] ?? '']) || ($item['figure'] ?? '') === 'picture' ? $item['figure'] : 'none',
                ];
            }
        }
        $planned = array_sum(array_map('count', $byType));
        if ($planned * 2 < $total) {
            Log::warning('exam outline: too short', ['planned' => $planned, 'total' => $total]);

            return null;
        }
        $outline = [];
        foreach ($counts as $type => $n) {
            for ($i = count($byType[$type]); $i < $n; $i++) {
                $byType[$type][] = ['type' => $type, 'subtopic' => '', 'idea' => '', 'figure' => 'none'];
            }
            array_push($outline, ...$byType[$type]);
        }

        return $outline;
    }

    /**
     * The exam written in parallel parts, each told exactly which planned
     * items to write and what the other parts cover. $onChunk(questions)
     * runs as each part lands. A part that fails is asked once more on its
     * own; one that fails twice is left out (the caller tops the mix up).
     * Throws only when no part comes back at all.
     *
     * @param  Collection<int, Document>  $documents
     * @param  list<list<array{type: string, subtopic: string, idea: string}>>  $chunks
     * @param  (callable(int): void)|null  $onChunk
     * @return array{model: string, language: string, questions: array<int, array<string, mixed>>}
     */
    public function generateChunks(Collection $documents, array $spec, array $chunks, ?callable $onChunk = null): array
    {
        if (empty(config('services.openrouter.key'))) {
            throw new RuntimeException('OPENROUTER_API_KEY is not set. Add it to your .env file.');
        }

        $payloads = [];
        foreach ($chunks as $i => $items) {
            $others = [];
            foreach ($chunks as $j => $other) {
                if ($j !== $i) {
                    array_push($others, ...$other);
                }
            }
            $payloads[$i] = $this->generationPayload($documents, array_merge($spec, [
                'counts' => array_count_values(array_column($items, 'type')),
                'write_items' => $items,
                'other_items' => array_slice($others, 0, 60),
                // A reading block belongs to one call; such specs are not split.
                'use_passage' => false,
                'passage_text' => null,
                'passage_count' => null,
            ]));
        }

        $results = [];
        $pending = $payloads;
        for ($attempt = 1; $attempt <= 2 && $pending !== []; $attempt++) {
            $this->openRouterBatch($pending, function (int $key, $response) use (&$results, $onChunk) {
                try {
                    $results[$key] = $this->generatedQuestions($this->decodeJson((string) $response->json('choices.0.message.content')), (string) ($response->json('model') ?? ''));
                } catch (Throwable $e) {
                    Log::warning('generation: part unreadable', ['part' => $key, 'finish' => $response->json('choices.0.finish_reason'), 'error' => $e->getMessage()]);

                    return;
                }
                $onChunk && $onChunk(count($results[$key]['questions']));
            });
            $pending = array_diff_key($pending, $results);
            if ($pending !== []) {
                Log::warning('generation: parts to ask again', ['parts' => array_keys($pending), 'attempt' => $attempt]);
            }
        }

        if ($results === []) {
            throw new RuntimeException('No part of the exam came back from the AI.');
        }
        ksort($results);

        $questions = array_merge(...array_column($results, 'questions'));
        $first = reset($results);

        return [
            'model' => $first['model'] ?: (string) config('services.openrouter.model'),
            'language' => (string) (array_values(array_filter(array_column($results, 'language')))[0] ?? ''),
            // Answer letters dealt over the whole exam, not per part.
            'questions' => self::dealAnswerPositions($questions),
        ];
    }

    /**
     * The planner's brief on figures: which items are questions about a
     * drawn thing, about as many as the topic calls for and never more;
     * none at all for a topic that is not drawn, unless the teacher asks.
     */
    private static function outlineFigureRule(array $spec, int $total): string
    {
        $intent = $spec['figure_intent'] ?? FigureIntent::NONE;
        $target = FigureIntent::target($intent, $total);
        $asked = self::mentionsFigures((string) ($spec['instructions'] ?? ''));
        // "picture": a real photo or diagram found on the web (kind "image"), when the teacher asks for pictures.
        $kinds = implode(', ', [...array_keys(self::FIGURE_KINDS), 'picture (a real photo or diagram: an organ, a plant, a landform…)']);
        if ($target > 0 && isset(self::FIGURE_KINDS[$intent['kind']])) {
            return "Figures: give each item \"figure\" – \"{$intent['kind']}\" (or another of {$kinds}) for a question about a concrete "
                .'drawn thing the student looks at, "none" otherwise. This is '.self::FIGURE_KINDS[$intent['kind']][0]
                .(FigureIntent::forced($intent) ? ": about {$target} of the {$total} items carry a figure, not more" : ": at most {$target} of the {$total} items, only where the question is about the drawing")
                .' – items on definitions, facts, formulas or terms are "none".';
        }

        return 'Figures: give each item "figure" – '.($asked
            ? "the kind ({$kinds}) for each question the teacher's request for figures applies to, \"none\" otherwise."
            : '"none" for every item: this topic is not drawn.');
    }

    /** @param  list<array{type?: string, subtopic?: string, idea?: string, figure?: string}>  $items */
    private static function outlineLines(array $items): string
    {
        return implode('', array_map(
            fn ($item, $n) => "\n".($n + 1).'. ['.($item['type'] ?? '').'] '
                .(trim(($item['subtopic'] ?? '').' – '.($item['idea'] ?? ''), ' –') ?: 'any further question of this type on the topic')
                .(($item['figure'] ?? 'none') !== 'none' ? ' [figure: '.$item['figure'].']' : ''),
            $items,
            array_keys($items),
        ));
    }

    /**
     * Answer one multiple-choice question — used by the model-quality eval
     * (eval:model) to score the backbone model against a gold benchmark. Returns
     * the 0-based index of the chosen option, or null on failure/refusal.
     *
     * @param  array<int, string>  $choices
     */
    public function answerChoice(string $question, array $choices, string $language = 'Azerbaijani'): ?int
    {
        $apiKey = config('services.openrouter.key');
        if (empty($apiKey) || $choices === []) {
            return null;
        }

        $letters = array_slice(['A', 'B', 'C', 'D', 'E', 'F'], 0, count($choices));
        $lines = [];
        foreach ($choices as $i => $c) {
            $lines[] = ($letters[$i] ?? '?').') '.$c;
        }

        $system = "You are answering a {$language} multiple-choice exam question. Pick the single best option. "
            .'Reply with ONLY its letter.';
        $user = $question."\n\n".implode("\n", $lines);

        $payload = [
            'model' => config('services.openrouter.model'),
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'choice',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => ['answer' => ['type' => 'string', 'enum' => $letters]],
                        'required' => ['answer'],
                    ],
                ],
            ],
            'max_tokens' => 2000,
        ];

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])->connectTimeout(15)->timeout((int) config('services.openrouter.timeout', 240))->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException) {
            return null;
        }

        if ($response->failed()) {
            return null;
        }

        $parsed = $this->decodeJson((string) $response->json('choices.0.message.content'));
        $letter = strtoupper(trim((string) ($parsed['answer'] ?? '')));
        $index = array_search($letter, $letters, true);

        return $index === false ? null : (int) $index;
    }

    /**
     * One small structured call: a system brief, a user message and a strict
     * JSON schema in; the decoded object out, or null on any failure (no key,
     * timeout, refusal, malformed JSON). For quick helper reads, not for
     * generation: short timeouts, low token cap, temperature 0.
     *
     * @param  array<string, mixed>  $schema
     * @return array{data: array<string, mixed>, usage: array<string, mixed>}|null
     */
    public function structured(string $model, string $system, string $user, string $name, array $schema, int $maxTokens = 600, int $timeout = 12): ?array
    {
        $apiKey = config('services.openrouter.key');
        if (empty($apiKey)) {
            return null;
        }

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => ['name' => $name, 'strict' => true, 'schema' => $schema],
            ],
            'temperature' => 0,
            'max_tokens' => $maxTokens,
        ];

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])->connectTimeout(4)->timeout($timeout)->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException $e) {
            Log::warning("{$name}: no answer", ['error' => $e->getMessage()]);

            return null;
        }

        if ($response->failed()) {
            Log::warning("{$name}: request failed", ['status' => $response->status()]);

            return null;
        }

        try {
            $data = $this->decodeJson((string) $response->json('choices.0.message.content'));
        } catch (Throwable) {
            return null;
        }

        return ['data' => $data, 'usage' => (array) ($response->json('usage') ?? [])];
    }

    /**
     * Which of these pictures (thumbnail URLs) best shows the subject for a
     * school test — clearly, without clutter, watermarks or unrelated text —
     * or null for none of them. One small vision call.
     *
     * @param  list<string>  $thumbnails
     */
    public function pickPicture(string $subject, array $thumbnails, string $answer = '', ?string $language = null): ?int
    {
        $apiKey = config('services.openrouter.key');
        if (empty($apiKey) || $thumbnails === []) {
            return null;
        }

        $content = [['type' => 'text', 'text' => "A school test question needs a picture of: {$subject}.\n"
            .'Below are '.count($thumbnails).' candidates, numbered from 0 in order. Pick the one that shows the subject '
            .'most clearly and accurately, suitable for students: a clean photo or diagram, no watermark, no unrelated '
            .'text, nothing inappropriate.'
            .($language !== null && $language !== '' && ! $this->isAuto($language)
                ? " The test is in {$language}: rank first pictures whose visible words and labels are in {$language}, then "
                    .'pictures with no text at all, and only last pictures labelled in another language.'
                : '')
            .($answer !== '' ? " The picture must not give away the answer (\"{$answer}\"): reject any picture that shows or names it, unless the question is precisely to identify what the picture shows." : '')
            .' If none of them is suitable, answer -1.']];
        foreach (array_values($thumbnails) as $i => $url) {
            $content[] = ['type' => 'text', 'text' => "Candidate {$i}:"];
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
        }

        $payload = [
            'model' => config('services.openrouter.model'),
            'messages' => [['role' => 'user', 'content' => $content]],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'pick',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => ['index' => ['type' => 'integer']],
                        'required' => ['index'],
                    ],
                ],
            ],
            'temperature' => 0,
            'max_tokens' => 200,
        ];

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])->connectTimeout(10)->timeout(60)->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException) {
            return null;
        }
        if ($response->failed()) {
            return null;
        }

        $index = $this->decodeJson((string) $response->json('choices.0.message.content'))['index'] ?? -1;

        return is_int($index) && $index >= 0 && $index < count($thumbnails) ? $index : null;
    }

    /**
     * The point names a problem uses: every capital in its maths — $ABC$,
     * $H$, $D, E, F$, $A_1$, $H'$ — less TeX commands and the letters that
     * usually stand for quantities (R a radius, S an area, V a volume).
     *
     * @return list<string>
     */
    public static function pointNames(string $text): array
    {
        preg_match_all('/\$([^$]+)\$/u', $text, $m);
        $names = [];
        foreach ($m[1] as $math) {
            $math = (string) preg_replace('/\\\\(text|mathrm|operatorname)\{[^}]*\}|\\\\[A-Za-z]+/', ' ', $math);
            preg_match_all("/[A-Z](?:_\\{?\\d+\\}?|\\d|')?/", $math, $p);
            foreach ($p[0] as $n) {
                $names[str_replace(['_', '{', '}'], '', $n)] = true;
            }
        }
        // Outside the maths too: "oturacağı H", "ABC üçbucağı" — capitals standing alone,
        // never a word; Roman numerals (I, II, IV) are statements' numbers, not points.
        $plain = (string) preg_replace('/\$[^$]*\$/u', ' ', $text);
        preg_match_all("/(?<![\\p{L}\\d])([A-Z](?:\\d+|')?){1,4}(?![\\p{L}])/u", $plain, $t);
        foreach ($t[0] as $token) {
            if (preg_match('/^[IVX]+$/', $token)) {
                continue;
            }
            preg_match_all("/[A-Z](?:\\d+|')?/", $token, $p);
            foreach ($p[0] as $n) {
                $names[$n] = true;
            }
        }

        return array_values(array_diff(array_keys($names), ['R', 'S', 'V']));
    }

    /**
     * Point names the problem uses that its construction does not draw.
     *
     * @return list<string>
     */
    public static function missingPoints(string $prompt, array $figure): array
    {
        $missing = self::missingNames($prompt, $figure);

        // The sides of a triangle or polygon the problem names ($ABC$, ABCD), unless it is drawn as a polygon.
        $math = implode(' ', array_map(fn ($m) => (string) preg_replace('/\\\\angle\s*\{?[A-Z]+\}?|\\\\[A-Za-z]+/', ' ', $m), preg_match_all('/\$([^$]+)\$/u', $prompt, $mm) ? $mm[1] : []));
        $plain = (string) preg_replace('/\$[^$]*\$/u', ' ', $prompt);
        preg_match_all('/(?<![\p{L}\\\\])([A-Z]{3,6})(?![\p{L}])/u', $math.' '.$plain, $polys);
        $sides = [];
        foreach ($figure['objects'] ?? [] as $o) {
            if (empty($o['style']['hidden']) && in_array($o['type'], ['segment', 'line', 'ray'], true)) {
                $sides[implode('', array_map(fn ($r) => $r, $o['refs'] ?? []))] = true;
            }
            if (empty($o['style']['hidden']) && $o['type'] === 'polygon') {
                $sides['polygon:'.implode('', $o['refs'] ?? [])] = true;
            }
        }
        foreach (array_unique($polys[1]) as $poly) {
            if (isset($sides['polygon:'.$poly])) {
                continue;
            }
            $v = str_split($poly);
            foreach ($v as $k => $a) {
                $b = $v[($k + 1) % count($v)];
                if (! isset($sides[$a.$b]) && ! isset($sides[$b.$a])) {
                    $missing[] = $a.$b;
                }
            }
        }

        return array_values(array_unique($missing));
    }

    /**
     * Point names the problem uses that its construction does not draw.
     *
     * @return list<string>
     */
    private static function missingNames(string $prompt, array $figure): array
    {
        $drawn = [];
        foreach ($figure['objects'] ?? [] as $o) {
            if (! empty($o['style']['hidden'])) {
                continue;
            }
            $drawn[str_replace('_', '', $o['id'])] = true;
            if (isset($o['label'])) {
                $drawn[str_replace(['_', '{', '}', '$'], '', $o['label'])] = true;
            }
        }

        return array_values(array_filter(self::pointNames($prompt), fn ($n) => ! isset($drawn[$n])));
    }

    /**
     * Whether a teacher's words are about figures: graphs, drawings,
     * pictures, charts. Stems, not words — Azerbaijani drops a vowel (şəkil,
     * şəkli) and endings vary.
     */
    public static function mentionsFigures(string $text): bool
    {
        return preg_match('/qrafik|şəkil|şəkl|fiqur|çertyo|təsvir|rəsm|diaqram|xəritə|xerite|график|рисун|картин|карт[аоуеы]|изображ|чертёж|чертеж|диаграм|graph|figure|picture|image|diagram|drawing|chart|\bmaps?\b/iu', $text) === 1;
    }

    /** A construction drawing physics — forces, bodies, slopes, lenses — rather than geometry. */
    private static function isPhysics(array $figure): bool
    {
        return array_intersect(array_column($figure['objects'] ?? [], 'type'), ['vector', 'body', 'ball', 'incline', 'ground', 'lens', 'focus', 'mirror']) !== [];
    }

    /**
     * A construction's starting triangle moved out of the symmetric position
     * models favour — A straight above the middle of BC — where an altitude
     * is also a median and a bisector, and a problem about the general case
     * shows a special one. Kept when the problem makes it isosceles,
     * equilateral or right.
     *
     * @return array<string, mixed>
     */
    public static function scaleneConstruction(string $prompt, array $figure): array
    {
        if (self::isPhysics($figure) || preg_match('/bərabəryanl|bərabərtərəfli|düzbucaqlı|равнобедр|равносторон|прямоуг|isosceles|equilateral|right[- ]angled|right triangle|90\s*°|90\^/iu', $prompt)) {
            return $figure;
        }
        $free = array_keys(array_filter($figure['objects'] ?? [], fn ($o) => $o['type'] === 'point'));
        if (count($free) !== 3) {
            return $figure;
        }
        $p = array_map(fn ($k) => [(float) $figure['objects'][$k]['x'], (float) $figure['objects'][$k]['y']], $free);
        $len = fn ($a, $b) => hypot($p[$a][0] - $p[$b][0], $p[$a][1] - $p[$b][1]);
        // An obtuse triangle the problem names drawn acute (models copy the example's
        // coordinates): its widest corner – or the one the problem names – is moved
        // inside the circle on the opposite side, so the angle there is over 90°,
        // off the middle. Feet, centres and heights follow by themselves.
        if (preg_match('/kor ?bucaqlı|küt ?bucaqlı|тупоугольн|obtuse/iu', $prompt)) {
            $angle = function (int $at, int $u, int $v) use ($p) {
                [$ax, $ay] = [$p[$u][0] - $p[$at][0], $p[$u][1] - $p[$at][1]];
                [$bx, $by] = [$p[$v][0] - $p[$at][0], $p[$v][1] - $p[$at][1]];
                $l = hypot($ax, $ay) * hypot($bx, $by);

                return $l > 0 ? rad2deg(acos(max(-1, min(1, ($ax * $bx + $ay * $by) / $l)))) : 0;
            };
            $corners = [[0, 1, 2], [1, 2, 0], [2, 0, 1]];
            $named = preg_match('/([A-Z])\s*(?:bucağı|təpəsindəki bucaq)[^.]{0,20}(?:kor|küt)|∠\s*([A-Z])\s*>\s*90|угол\s*([A-Z])\s*тупой|angle\s*([A-Z])\s*is\s*obtuse/u', $prompt, $m)
                ? array_search(implode('', array_slice($m, 1)), array_map(fn ($k) => $figure['objects'][$k]['id'], $free), true) : false;
            // A height drawn from a corner is what the problem is about: in an obtuse
            // triangle it falls outside, so the obtuse angle is at one of the other two.
            $ids = array_map(fn ($k) => $figure['objects'][$k]['id'], $free);
            $from = [];
            foreach ($figure['objects'] as $o) {
                if ($o['type'] === 'foot' && ($i = array_search($o['refs'][0] ?? null, $ids, true)) !== false) {
                    $from[$i] = true;
                }
            }
            $w = array_map(fn ($c) => count($from) < 3 && isset($from[$c[0]]) ? -1 : $angle(...$c), $corners);
            $widest = $named !== false ? $named : array_search(max($w), $w, true);
            [$o, $u, $v] = $corners[$widest];
            if ($angle($o, $u, $v) < 95) {
                $mid = [($p[$u][0] + $p[$v][0]) / 2, ($p[$u][1] + $p[$v][1]) / 2];
                $r = $len($u, $v) / 2;
                [$dx, $dy] = [$p[$o][0] - $mid[0], $p[$o][1] - $mid[1]];
                $d = hypot($dx, $dy) ?: 1;
                // 0.6 of the radius out from the middle, a quarter of it along the side.
                $k = $free[$o];
                $figure['objects'][$k]['x'] = round($mid[0] + $dx / $d * 0.6 * $r + ($p[$v][0] - $p[$u][0]) / (2 * $r) * 0.25 * $r, 2);
                $figure['objects'][$k]['y'] = round($mid[1] + $dy / $d * 0.6 * $r + ($p[$v][1] - $p[$u][1]) / (2 * $r) * 0.25 * $r, 2);

                return $figure;
            }
        }
        foreach ([[0, 1, 2], [1, 2, 0], [2, 0, 1]] as [$apex, $b, $c]) {
            $base = $len($b, $c);
            if ($base > 0 && abs($len($apex, $b) - $len($apex, $c)) < 0.04 * $base) {
                // Slide the apex along the base by a fifth of it.
                $k = $free[$apex];
                $figure['objects'][$k]['x'] = round($p[$apex][0] + 0.2 * ($p[$c][0] - $p[$b][0]), 2);
                $figure['objects'][$k]['y'] = round($p[$apex][1] + 0.2 * ($p[$c][1] - $p[$b][1]), 2);

                return $figure;
            }
        }

        return $figure;
    }

    /**
     * A construction that leaves out points its problem names, completed by
     * a second, narrow request about that figure alone — models drawing a
     * whole exam at once tend to skip the foot or the touch point. Returned
     * as it was when nothing is missing or the completion is no better.
     *
     * @return array<string, mixed>
     */
    public function completedConstruction(string $prompt, array $figure): array
    {
        // Geometry only: in physics "10 N" is a unit and F a force, not points to draw.
        $missing = self::isPhysics($figure) ? [] : self::missingPoints($prompt, $figure);
        $apiKey = config('services.openrouter.key');
        if ($missing === [] || empty($apiKey)) {
            return $figure;
        }

        $payload = [
            'model' => config('services.openrouter.model'),
            'messages' => [
                ['role' => 'system', 'content' => self::FIGURE_RULE],
                ['role' => 'user', 'content' => "A geometry problem and the construction drawn for it.\n\nProblem: {$prompt}\n\n"
                    .'Construction: '.json_encode(self::figureForModel($figure)['objects'], JSON_UNESCAPED_UNICODE)."\n\n"
                    .'It does not draw '.implode(', ', $missing).'. Return the whole construction with every point, segment, '
                    .'line and circle the problem names: points the problem defines (a centre, a foot, a midpoint, a touch '
                    .'point, an intersection) are built with their type from earlier objects, never placed by coordinates; '
                    .'keep what is already right. Draw nothing that gives the answer away.'],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'construction',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => ['objects' => self::FIGURE_SCHEMA['properties']['objects']],
                        'required' => ['objects'],
                    ],
                ],
            ],
            'temperature' => 0.2,
            'max_tokens' => 8000,
        ];

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])->connectTimeout(10)->timeout(90)->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
            $objects = $response->successful() ? ($this->decodeJson((string) $response->json('choices.0.message.content'))['objects'] ?? null) : null;
        } catch (Throwable) {
            return $figure;
        }

        $better = is_array($objects) ? self::figureFrom(['kind' => 'construction', 'objects' => $objects, 'alt' => $figure['alt'] ?? '']) : null;

        return $better !== null && count(self::missingPoints($prompt, $better)) < count($missing) ? $better : $figure;
    }

    /** What a figure of each kind shows, for the figure focus line. */
    private const FIGURE_KINDS = [
        'geometry' => ['a geometry topic', 'the shape with its given sides, angles and named points (kind "shape", or "construction" for heights, medians, circles and other built points)'],
        'solids' => ['a topic about solids', 'the solid with its given dimensions (kind "solid")'],
        'graphs' => ['a topic about functions and graphs', 'the function\'s graph (kind "graph") where the student reads or interprets it'],
        'physics' => ['a physics topic', 'the force diagram, circuit or ray diagram (kind "physics" or "circuit"), the throw (kind "projectile"), the motion graph – s–t, v–t, a–t (kind "motion"), the lever, pulleys, inclined plane or wheel and axle – the simple machines – or a spring, Hooke\'s law (kind "machine")'],
        'map' => ['a geography topic', 'the map (kind "map")'],
        'statistics' => ['a statistics topic', 'the data drawn as the question names it – histogram, box plot, dot plot, stem-and-leaf, pie, scatter – or the normal curve (kind "stats"), from raw data the drawing computes itself'],
        'fractions' => ['a topic about fractions', 'a strip or circle cut into equal parts with some shaded (kind "fraction"), for questions about a shaded part of a whole'],
        'music' => ['a music test', 'the notes on a stave, the marked piano keys or the guitar chord the question is about (kind "music")'],
        'venn' => ['a comparison or a sets topic', 'a Venn diagram (kind "venn"): an open question comparing two or three things written into its parts, or sets with counts in maths'],
        'biology' => ['a biology topic', 'a library diagram (kind "diagram") of the structure the question is about, its parts numbered for the student to name'],
        'chemistry' => ['a chemistry topic', 'the periodic table, an atom, a molecule or lab apparatus (kinds "periodic", "atom", "molecule", "diagram") where the question is about it'],
        // Astronomy is switched off until it is ready (2026-10-22): no plan marks an item with its drawings.
        // 'astronomy' => ['an astronomy topic', 'the drawing the question is about: the planets in order or their sizes (kind "solar"), the Moon\'s phases or an eclipse (kind "moon"), the seasons, day and night or time zones (kind "earth"), the constellations round Polaris, star trails or the celestial sphere (kind "sky"), an orbit, equal areas or T² ∝ a³ (kind "kepler")'],
    ];

    /**
     * The fields of FIGURE_SCHEMA each figure kind is written with. The whole
     * schema is more than the model's provider accepts ("too many states"),
     * so a request carries only the kinds its exam can use (figureKinds).
     */
    private const FIGURE_FIELDS = [
        'graph' => ['functions', 'points', 'areas', 'segments', 'lines'],
        'construction' => ['objects'],
        'solid' => ['solid'],
        'shape' => ['shape'],
        'chart' => ['chart'],
        'physics' => ['physics', 'objects'],
        'circuit' => ['circuit'],
        'map' => ['map'],
        'fraction' => ['fraction'],
        'stats' => ['stats'],
        'music' => ['music'],
        'venn' => ['venn'],
        'diagram' => ['science'],
        'periodic' => ['science'],
        'atom' => ['science'],
        'molecule' => ['science'],
        'projectile' => ['projectile'],
        'motion' => ['motion'],
        'machine' => ['machine'],
        'wave' => ['wave'],
        'heating' => ['heating'],
        'optics' => ['optics'],
        'pressure' => ['pressure'],
        'ohm' => ['ohm'],
        'energy' => ['energy'],
        'magnet' => ['magnet'],
        'buoyancy' => ['buoyancy'],
        'gas' => ['gas'],
        'charges' => ['charges'],
        'oscillation' => ['oscillation'],
        'nucleus' => ['nucleus'],
        'collision' => ['collision'],
        'circular' => ['circular'],
        'instrument' => ['instrument'],
        'atommodel' => ['atommodel'],
        'emforce' => ['emforce'],
        'power' => ['power'],
        'sound' => ['sound'],
        'heat' => ['heat'],
        'vectors' => ['vectors'],
        'solar' => ['solar'],
        'moon' => ['moon'],
        'earth' => ['earth'],
        'sky' => ['sky'],
        'kepler' => ['kepler'],
        'image' => [],
    ];

    /** The figure kinds a topic (FIGURE_KINDS, or a planned "picture") is drawn with. */
    private const TOPIC_KINDS = [
        'geometry' => ['shape', 'construction'],
        'solids' => ['solid'],
        'graphs' => ['graph', 'chart'],
        'physics' => ['physics', 'circuit', 'projectile', 'motion', 'machine'],
        'map' => ['map'],
        'statistics' => ['stats', 'chart'],
        'fractions' => ['fraction'],
        'music' => ['music'],
        'venn' => ['venn'],
        'biology' => ['diagram'],
        'chemistry' => ['periodic', 'atom', 'molecule', 'diagram'],
        'astronomy' => Astro::KINDS,
        'picture' => ['image'],
    ];

    /** Offered to every exam: small, and useful in any subject (a chart of data, a photo, a Venn diagram). */
    private const ANY_KINDS = ['chart', 'image', 'venn'];

    /** Fields every figure has, whatever its kind. */
    private const FIGURE_BASE = ['slot', 'kind', 'image_query', 'xlabel', 'ylabel', 'alt'];

    /** Above this many bytes of figure schema the provider refuses the request (measured: ~10 KB of exam schema passes, ~11.7 KB fails). */
    private const FIGURE_SCHEMA_BUDGET = 7000;

    /**
     * The figure kinds an exam may use: its topic's (FigureIntent), the ones
     * its plan placed, those its questions already have (a refine, a redraw),
     * and the small ones any subject can use.
     *
     * @param  array<int, array<string, mixed>>  $questions
     * @return list<string>
     */
    private static function figureKinds(array $spec, array $questions = []): array
    {
        // A physics topic is offered only its own drawings (kinematics a throw and graphs, machines a lever…).
        $topical = $spec['figure_intent']['kinds'] ?? self::TOPIC_KINDS[$spec['figure_intent']['kind'] ?? ''] ?? [];
        $kinds = $topical;
        foreach (array_merge($spec['write_items'] ?? [], $spec['other_items'] ?? []) as $item) {
            $planned = is_array($item) ? ($item['figure'] ?? '') : '';
            // An item planned with the topic's own figure — or, in physics, a graph — gets the topic's drawings,
            // not every one of that subject (nor a plain function graph for a gas's p–V).
            $own = $planned === ($spec['figure_intent']['kind'] ?? null) || (($spec['figure_intent']['kind'] ?? null) === 'physics' && $planned === 'graphs');
            array_push($kinds, ...($own && isset($spec['figure_intent']['kinds']) ? $topical : (self::TOPIC_KINDS[$planned] ?? [])));
        }
        foreach ($questions as $q) {
            foreach ([$q['figure'] ?? null, $q['figure_before'] ?? null, $q['answer_figure'] ?? null, ...(array) ($q['option_figures'] ?? []), ...(array) ($q['figures'] ?? [])] as $f) {
                $kind = is_array($f) ? ($f['kind'] ?? '') : '';
                $kind = $kind === 'image_query' ? 'image' : $kind;
                if (isset(self::FIGURE_FIELDS[$kind])) {
                    $kinds[] = $kind;
                }
            }
        }
        $kinds = array_values(array_unique([...$kinds, ...self::ANY_KINDS]));

        // Too many kinds at once: the topic's own and the small ones, so the request still goes through.
        if (strlen((string) json_encode(self::figureSchema($kinds))) > self::FIGURE_SCHEMA_BUDGET) {
            $kinds = array_values(array_unique([...$topical, ...self::ANY_KINDS]));
        }
        // A topic that touches everything (a year's review in physics): its last-named drawings go until it fits.
        while (count($topical) > 1 && strlen((string) json_encode(self::figureSchema($kinds))) > self::FIGURE_SCHEMA_BUDGET) {
            array_pop($topical);
            $kinds = array_values(array_unique([...$topical, ...self::ANY_KINDS]));
        }

        return $kinds;
    }

    /**
     * FIGURE_SCHEMA with only the fields of the given kinds (null: all of it).
     *
     * @param  list<string>|null  $kinds
     * @return array<string, mixed>
     */
    private static function figureSchema(?array $kinds): array
    {
        if ($kinds === null) {
            return self::FIGURE_SCHEMA;
        }
        $kinds = array_values(array_filter($kinds, fn ($k) => isset(self::FIGURE_FIELDS[$k])));
        $fields = array_unique([...self::FIGURE_BASE, ...array_merge(...array_map(fn ($k) => self::FIGURE_FIELDS[$k], $kinds ?: ['image']))]);
        $schema = self::FIGURE_SCHEMA;
        $schema['properties'] = array_intersect_key($schema['properties'], array_flip($fields));
        $schema['properties']['kind']['enum'] = ['none', ...array_values(array_filter($schema['properties']['kind']['enum'], fn ($k) => in_array($k, $kinds, true)))];
        $schema['required'] = array_values(array_filter($schema['required'], fn ($k) => isset($schema['properties'][$k])));

        return $schema;
    }

    /**
     * A physics drawing, in full: the cheap model skips a kind whose schema it
     * has to work out, and draws one it has seen.
     */
    /**
     * The physics drawings, each in full: the cheap model skips a kind whose
     * schema it has to work out, and draws one it has seen. A test is told
     * only of the kinds its topic is offered (FigureIntent "kinds").
     */
    private const PHYSICS_EXAMPLES = [
        'physics' => 'A body pulled along a floor, as the writer gives it: {"kind": "physics", "physics": {"scene": "floor", '
            .'"angle": 0, "angle_label": "", "body_label": "m", "forces": [{"label": "F", "direction": "right", "size": 3}, '
            .'{"label": "F_tr", "direction": "left", "size": 1.5}, {"label": "mg", "direction": "down", "size": 0}, '
            .'{"label": "N", "direction": "up", "size": 0}], "lens": "none", "focal": 0, "distance": 0, "height": 0, "rays": false, '
            .'"show_image": false}, "alt": "…"} with the other kinds\' fields empty. Scenes: "floor" (a body pushed or pulled, '
            .'friction), "incline" (a body on a slope of "angle" degrees; forces "normal", "along_up", "along_down"), "hanging" '
            .'(a body on a thread: T up, mg down), "lens", "mirror". Write the force questions about these set-ups – a cart '
            .'pulled with 20 N against 5 N of friction, a block on a 30° slope, a load on a rope – so each can be drawn; never '
            .'write on the drawing the value of a force the student must find.',
        'circuit' => 'An electric circuit is kind "circuit".',
        'projectile' => 'A throw – at an angle, horizontally from a height, straight up – is kind "projectile": {"v0": 20, '
            .'"angle": 30, "h0": 0, "g": 10, "at": 0, "values": false}, the problem\'s exact numbers (angle 0 for a horizontal '
            .'throw; "at" a second to draw the velocity at, else 0; "values" writes v₀, α, h₀ on it, never what is asked); '
            .'for the highest point, the range, the flight time. One figure is one throw: a question comparing two has none.',
        'motion' => 'A graph of coordinate, speed or acceleration against time is kind "motion": {"graph": "v", "points": '
            .'[{"t": 0, "y": 0}, {"t": 4, "y": 8}, {"t": 10, "y": 8}], "shade_from": 0, "shade_to": 0} – only its corner '
            .'points, time rising; shade a stretch when the question asks the distance over it; for a speed or acceleration '
            .'read off the graph, a distance as the area under it.',
        'machine' => 'A simple machine – a lever, pulleys, an inclined plane, a wheel and axle – or a spring is kind '
            .'"machine": a lever {"type": "lever", "length": 1, "pivot": 0.4, "forces": [{"at": 0, "size": 30, "up": false, '
            .'"box": false}, {"at": 1, "size": 20, "up": false, "box": false}], "unknown": "F2"} (metres from the left end, '
            .'forces numbered F1… from the left, arms l1…; "box" for a load hanging on it); pulleys {"type": "pulley", '
            .'"setup": "fixed" | "movable" | "tackle", "ropes": ropes holding the load (tackle), "load": the weight mg in N, '
            .'"effort": the pull F in N}; an inclined plane {"type": "incline", "length": l in m, "height": h in m, "load": '
            .'mg, "effort": F along it}; a wheel and axle {"type": "wheel", "radius": R of the wheel in m, "axle": r in m, '
            .'"load": mg on the axle, "effort": F on the wheel} (the gain in force; forces on a body on a slope are kind '
            .'"physics", scene "incline"; a pulley is always kind "machine", never scene "hanging"); a spring {"type": '
            .'"spring", "k": N/m, "force": N, "x": metres, "view": "hang" | "graph"}. "unknown" is what the student finds '
            .'("eta" the efficiency): the drawing writes "?" for it and works it out, so give the other numbers exactly as '
            .'the problem does; "none" when nothing is found. Loads are in N; "mass": true when the problem gives the load '
            .'as a mass: then "load" and each "box" size are that mass in kg, with its "g"; "efficiency" in % (100 ideal).',
        'wave' => 'A wave is kind "wave": {"type": "transverse" | "longitudinal", "axis": "x" (against distance) | "t" '
            .'(against time), "length": λ in m, "period": T in s (0 when not given), "amplitude": A in m, "unknown": what '
            .'the student finds – "lambda", "A", "T", "f" (frequency), "v" (speed) – or "none"}; the drawing writes "?" for '
            .'it, so give the other numbers exactly as the problem does.',
        'heating' => 'A heating or cooling curve is kind "heating": {"points": [{"t": 0, "temp": -20}, {"t": 4, "temp": 0}, '
            .'{"t": 10, "temp": 0}, {"t": 16, "temp": 100}], "letters": true} – time in minutes, temperature in °C, only '
            .'its corners; a flat piece is a change of state (melting, boiling; condensing, freezing while cooling) at '
            .'the substance\'s real temperature; "letters" names the corners A, B, C… for "which part is the melting".',
        'optics' => 'Light bending is kind "optics": a ray between two media {"setup": "refraction", "n1": 1, "n2": 1.5, '
            .'"angle": 30} (the angle of incidence; "unknown": "beta" the refraction angle, or "critical" when going into '
            .'the less dense medium); a ray through a prism {"setup": "prism", "apex": 60, "n": 1.5, "angle": 40, '
            .'"unknown": "deviation"}; an object before one or two thin lenses {"setup": "lenses", "lenses": [{"x": 0, '
            .'"f": 10}], "object_x": -30, "object_h": 4, "unknown": "image"} (cm along the axis, f negative for a '
            .'diverging lens; "image" is the last image\'s distance from the last lens, the answer). A plane mirror or '
            .'one lens\'s rays alone are kind "physics", scene "lens" or "mirror". White light split into colours by a prism '
            .'(dispersion) is not drawn: such a question has no figure.',
        'pressure' => 'Pressure in liquids is kind "pressure": connected vessels and a point at a depth {"setup": "vessels", '
            .'"rho": 1000, "depth": 0.3, "unknown": "p"}; a U-tube, a lighter liquid ρ1 standing h1 over its boundary with a '
            .'heavier ρ2, which stands h2 over it on the other side {"setup": "utube", "rho1": 800, "rho2": 1000, "h1": 0.1, '
            .'"h2": 0, "unknown": "h2"} (kg/m³, m); a hydraulic press {"setup": "press", "f1": 100, "s1": 5, "s2": 100, '
            .'"unknown": "f2"} (N, cm²). The one asked is worked out from the rest: give the others exactly, 0 for unused.',
        'ohm' => 'A circuit with its numbers – a source and 1–3 resistors in series or parallel, an ammeter in the main line, a '
            .'voltmeter across R1 (series) or the source (parallel) – is kind "ohm": {"wiring": "series", "resistors": [4, 6], '
            .'"voltage": 12, "unknown": "I"} ("I", "U", "U1" the voltmeter\'s reading in series, "R" the total, "R1"…, '
            .'"I1"…); use it for Ohm\'s law and series/parallel questions, kind "circuit" for a circuit\'s parts alone.',
        'energy' => 'A body sliding without friction along a track through points A, B, C, D is kind "energy": {"mass": 2, '
            .'"heights": [5, 2, 0], "speed": 0, "unknown": "vC"} (kg, m, m/s at A; "unknown" is "Ep", "Ek", "v" or "h" with '
            .'the point\'s letter); its bars of potential and kinetic energy show the total kept.',
        'magnet' => 'A magnetic field is kind "magnet": a bar magnet {"setup": "bar", "flip": false} (N on the right; flip puts '
            .'it on the left), a straight current end-on {"setup": "wire", "flip": false} (out of the page; flip: into it), '
            .'a coil {"setup": "coil", "flip": false} (current up its near turns: its left end is N); "compass" adds needles; '
            .'"unknown" leaves out "pole", "field" (the lines\' arrows) or "current" for the student. The wire is seen end-on: '
            .'its question says the current flows out of or into the page; one about a wire lying along the page has no figure.',
        'buoyancy' => 'Archimedes\' force is kind "buoyancy": a body floating {"setup": "float", "rho": 600, "liquid": 1000, '
            .'"volume": 200, "unknown": "FA"} (kg/m³, cm³; it floats with ρ/ρ_liquid of it under the surface); a body on a '
            .'dynamometer in air and in a liquid {"setup": "hang", "p1": 5.4, "volume": 200, "liquid": 1000, "unknown": "P2"} '
            .'(p1 the weight in air, p2 in the liquid, N – the volume follows from them); a body lowered into a measuring '
            .'cylinder {"setup": "cylinder", "v1": 100, "v2": 140, "unknown": "V"} (the levels before and after, cm³); '
            .'"unknown" is "FA", "rho", "V", "P1", "P2" or "part"; 0 for unused numbers.',
        'gas' => 'A gas changing state is kind "gas": {"axes": "pV" | "VT" | "pT", "p": 100, "V": 2, "T": 300, "steps": '
            .'[{"process": "isobaric", "p": 0, "V": 6, "T": 0}], "unknown": "work"} – kPa, L, K; each step gives the one '
            .'number the problem states for the next state (its p, V or T), 0 for the others; "unknown" is "p2", "V3", '
            .'"T2"… (a state\'s number) or "work" (J).',
        'charges' => 'Electric charges are kind "charges": point charges {"setup": "points", "charges": [{"x": 0, "y": 0, "q": '
            .'2}, {"x": 3, "y": 0, "q": -2}], "unknown": "F"} (q in nC, places in cm; the field lines are drawn; "F" the '
            .'Coulomb force between the first two, "r" their distance); a uniform field between plates {"setup": "plates", '
            .'"voltage": 200, "gap": 2, "charge": 4, "unknown": "E"} (V, cm, nC; "E" or "F").',
        'oscillation' => 'An oscillator is kind "oscillation": a pendulum {"setup": "pendulum", "length": 1, "amplitude": 0.05, '
            .'"unknown": "T"} or a mass on a spring {"setup": "spring", "mass": 0.4, "k": 40, "unknown": "T"} (m, kg, N/m), '
            .'drawn with its x–t graph; "unknown" is "T", "f", "l", "m", "k" or "A"; when the problem gives the period and '
            .'asks the length (mass, k), give it as "period" (s) with the asked one 0.',
        'nucleus' => 'The atom and its nucleus are kind "nucleus": hydrogen\'s energy levels and a transition {"setup": "levels", '
            .'"from": 3, "to": 2, "unknown": "E"}; a half-life curve {"setup": "decay", "n0": 1000, "half": 2, "unit": "d", '
            .'"at": 6, "unknown": "N"}; a decay chain {"setup": "chain", "z": 92, "a": 238, "steps": ["alpha", "beta"], '
            .'"unknown": "Z"} (the last nucleus\'s Z or A).',
        'collision' => 'Two bodies colliding along a line are kind "collision": {"m1": 2, "v1": 3, "m2": 1, "v2": 0, "stick": true, '
            .'"unknown": "u"} (kg, m/s, + to the right; "stick" when they move on together, else elastic; "unknown" "u", '
            .'"u1", "u2" or "p").',
        'circular' => 'A body going round a circle is kind "circular": {"radius": 2, "speed": 4, "period": 0, "unknown": "a"} '
            .'(m, m/s, s; the speed or the period, the other 0; "unknown" "v", "a", "T", "f", "omega" or "R").',
        'instrument' => 'A measuring instrument is kind "instrument": {"instrument": "cylinder" | "dynamometer" | "thermometer" | '
            .'"ammeter" | "voltmeter" | "ruler" | "stopwatch", "value": 65, "unknown": "reading"} – "value" what it shows '
            .'(a ruler: where the object ends, "start" where it begins); "unknown" "reading" (what it shows) or "division" '
            .'(the scale division); min, max, step (numbered every) and minor (divisions between) for its own scale, all 0 '
            .'for the usual one. Questions like "Cihaz nə göstərir?", "Bölgü qiyməti nədir?".',
        'atommodel' => 'A model of the atom is kind "atommodel": {"model": "thomson" | "rutherford" | "bohr", "from": 3, "to": 2} '
            .'(Bohr\'s: an electron jumping from orbit n = from to n = to, 0 for none); for questions on the models\' story. '
            .'An atom\'s shells with its electrons, or its nucleus\'s protons and neutrons, is kind "atom".',
        'emforce' => 'Magnetic forces and induction are kind "emforce": a current in a field {"setup": "current", "field": "out" '
            .'| "in" (⊙ out of the page, × into it), "dir": "right", "b": 0.5, "i": 2, "l": 0.4, "unknown": "F"} (T, A, m); a '
            .'charge {"setup": "charge", "field": "in", "dir": "right", "q": 2, "speed": 1000000, "b": 0.5, "unknown": "dir"} '
            .'(q in μC, − for a negative one); a magnet and a coil {"setup": "induction", "pole": "N", "motion": "in", '
            .'"unknown": "dir"} (the pole facing the coil, pushed in or pulled out); a transformer {"setup": "transformer", '
            .'"n1": 100, "n2": 500, "u1": 220, "unknown": "U2"}; "dir" asks the force\'s (or the coil\'s pole\'s) direction.',
        'power' => 'Electric power is kind "power": a lamp {"setup": "lamp", "u": 220, "i": 0.5, "t": 0, "unknown": "P"} (V, A, s; '
            .'"unknown" "P", "I", "U", "R", "W" – W needs t); an energy meter {"setup": "meter", "before": 1250.4, "after": '
            .'1310.9, "price": 0.08, "unknown": "cost"} (kW·h, AZN per kW·h; "used" or "cost").',
        'sound' => 'Sound is kind "sound": an echo {"setup": "echo", "distance": 0, "time": 2, "speed": 340, "unknown": "s"} (m, s, '
            .'m/s; the one asked 0); sound waves compared {"setup": "compare", "waves": [{"amplitude": 1, "frequency": 2}, '
            .'{"amplitude": 0.5, "frequency": 2}]} for "which is louder / higher".',
        'heat' => 'Heat transfer is kind "heat": a picture {"setup": "conduction" | "convection" | "radiation"}, or a calorimeter '
            .'{"setup": "calorimeter", "bodies": [{"m": 0.2, "c": 4200, "t": 80}, {"m": 0.3, "c": 4200, "t": 20}], "unknown": '
            .'"t"} (kg, J/(kg·°C), °C; "t" the final temperature, "Q" the heat passed).',
        'vectors' => 'Vectors are kind "vectors": two added {"setup": "add", "vectors": [{"size": 3, "angle": 0}, {"size": 4, '
            .'"angle": 90}], "rule": "parallelogram" | "triangle", "quantity": "F" | "v", "unknown": "R"} (angles in ° from '
            .'the x axis); one split {"setup": "components", "vectors": [{"size": 10, "angle": 30}], "unknown": "x"}; a boat '
            .'crossing a river {"setup": "river", "vectors": [{"size": 4, "angle": 90}, {"size": 3, "angle": 0}], "unknown": '
            .'"R"} (its own velocity across, the current\'s along).',
    ];

    /**
     * The astronomy drawings, each in full, as the physics ones are: an
     * astronomy test (or a physics one on Kepler's laws) is told of those its
     * topic is offered.
     */
    private const ASTRO_EXAMPLES = [
        'solar' => 'The solar system is kind "solar": {"view": "orbits" | "sizes", "labels": "names" | "numbers", "mark": 4} '
            .'(the planets in order on their orbits, or their sizes to scale; "mark" the planet 1–8 from the Sun drawn "?" for '
            .'"Şəkildə ? ilə göstərilən planet hansıdır?", 0 for none – never name the planet asked).',
        'moon' => 'The Moon is kind "moon": its phases {"setup": "phases", "mark": 3, "seen": true} (the Moon at 8 numbered places '
            .'round the Earth, 1 between the Earth and the Sun, counterclockwise; "mark" the place whose phase is asked, drawn "?"); '
            .'an eclipse {"setup": "eclipse", "eclipse": "solar" | "lunar", "ask": false} (umbra A, penumbra B; "ask" true hides '
            .'its name for "which eclipse is it?").',
        'earth' => 'The Earth and the Sun are kind "earth": the seasons {"setup": "seasons", "mark": 3} (the Earth at 1 22 June, '
            .'2 23 September, 3 22 December, 4 21 March; "mark" drawn "?"); day and night {"setup": "daynight", "date": "june" | '
            .'"december" | "equinox", "lat": 40, "unknown": "day" | "night"} (the latitude\'s day and night parts); time zones '
            .'{"setup": "zones", "lonA": 50, "lonB": 0, "nameA": "Bakı", "nameB": "London", "time": 15, "rule": "local" | "zone", '
            .'"unknown": "time" | "dt"} (longitudes + east, A\'s time in hours, 13.5 = 13:30; 15° an hour, or whole zones).',
        'sky' => 'The sky is kind "sky": the Big and Little Dippers and Cassiopeia round Polaris {"setup": "dipper", "turn": 0, '
            .'"ask": false} ("ask" true draws Polaris "?"); star trails {"setup": "trails", "hours": 4, "unknown": "angle" | '
            .'"hours"} (15° an hour); the celestial sphere {"setup": "sphere", "lat": 40, "dec": 20, "unknown": "h" | "phi" | '
            .'"delta" | "pole"} (a star\'s culmination h = 90° − φ + δ; the pole\'s height is the latitude).',
        'kepler' => 'Kepler\'s laws are kind "kepler": an orbit {"setup": "orbit", "rp": 1, "ra": 3, "unit": "au" | "mkm", '
            .'"unknown": "a" | "e" | "rp" | "ra"} (perihelion and aphelion distances; a = (r_p + r_a)/2, e = (r_a − r_p)/(r_a + r_p)); '
            .'equal areas {"setup": "areas", "e": 0.6, "unknown": "ratio"} (v_perihelion / v_aphelion = (1 + e)/(1 − e)); the third '
            .'law {"setup": "third", "a1": 1, "t1": 1, "a2": 4, "t2": 0, "names": ["Yer", "Mars"], "unknown": "T2" | "a2"} '
            .'(AU and years, T²/a³ the same; the one asked 0).',
    ];

    /** Said with any physics drawing. */
    private const PHYSICS_RULE = 'Each question gives its own numbers in full, never "the body from the previous question" – '
        .'variants and shuffling reorder them.';

    /** The physics drawings a test is offered, in full, and the rule for all of them. */
    private static function physicsExample(array $kinds): string
    {
        $examples = self::PHYSICS_EXAMPLES + self::ASTRO_EXAMPLES;
        // In the topic's own order (the drawings it names most first), and the first ones preferred.
        $parts = array_values(array_filter(array_map(fn ($k) => $examples[$k] ?? null, $kinds)));
        $first = array_values(array_filter($kinds, fn ($k) => isset($examples[$k])))[0] ?? null;
        $prefer = $first !== null ? "For this topic draw with kind \"{$first}\" first, where a question is about it; a photo only where no drawing fits." : '';

        return implode(' ', array_filter([$prefer, ...$parts, self::PHYSICS_RULE]));
    }

    /**
     * How many questions should show their figure, said plainly: a cheap
     * model reads "where it helps" as optional and draws nothing. A target
     * with a ceiling — about N of M, never all, never definitions. Empty
     * for topics that are not drawn. A part of an exam written in parallel
     * names its own items instead (outlineLines marks them).
     */
    private static function figureFocus(array $spec): string
    {
        $intent = $spec['figure_intent'] ?? null;
        if (! is_array($intent) || ($intent['share'] ?? 0) <= 0 || ! isset(self::FIGURE_KINDS[$intent['kind'] ?? ''])) {
            return '';
        }
        [$topic, $shows] = self::FIGURE_KINDS[$intent['kind']];
        $total = array_sum(array_map('intval', $spec['counts'] ?? []));
        $items = $spec['write_items'] ?? [];
        $isMarked = fn ($i) => ($i['figure'] ?? 'none') !== 'none';
        $marked = count(array_filter($items, $isMarked));
        // A plan that placed the figures decides, also when this part has none of them.
        $planned = $items !== [] && ($marked > 0 || array_filter($spec['other_items'] ?? [], $isMarked) !== []);
        $target = $planned ? $marked : FigureIntent::target($intent, $total);
        if ($target <= 0) {
            return '';
        }
        $example = $intent['kind'] === 'geometry' ? ' (prompts like "Şəkildə verilmiş ABC üçbucağında…")' : '';
        $which = $planned ? ' – the items marked [figure: …] below' : '';
        if (! FigureIntent::forced($intent)) {
            return "A FEW FIGURES FIT: this is {$topic}. Up to {$target} of the {$total} questions{$which} may show {$shows}; "
                .'the rest are plain text. Never a chart or graph for a shaded part of a whole. The figure shows the givens, never the answer.';
        }
        $after = in_array($intent['kind'], ['physics', 'astronomy'], true) ? ' '.self::physicsExample($intent['kinds'] ?? self::TOPIC_KINDS[$intent['kind']]) : '';

        return "FIGURES ARE EXPECTED: this is {$topic}. Like a real textbook test, about {$target} of the {$total} questions{$which} "
            ."show their figure: {$shows}, and the prompt refers to it{$example}. Not more than that: questions on definitions, facts, "
            .'formulas or terms have no figure. The figure shows the givens, never the answer.'.$after;
    }

    /**
     * The figure for each of these finished questions, asked for one question
     * at a time and all at once: the safety net for a drawable topic that
     * came back with too few figures. Only the figure is asked for — the
     * question's text and answer are never changed — and it is read like a
     * generated one (figureFrom). Index => figure; a question the model
     * cannot draw, or whose reply fails, is left out.
     *
     * @param  array<int, array<string, mixed>>  $questions  index => normalised question
     * @param  array{kind: string, share: float}  $intent
     * @return array<int, array<string, mixed>>
     */
    public function figuresFor(array $questions, array $intent, string $language): array
    {
        if ($questions === [] || empty(config('services.openrouter.key'))) {
            return [];
        }
        $shows = self::FIGURE_KINDS[$intent['kind'] ?? ''][1] ?? 'the figure the question is about';
        $payloads = [];
        foreach ($questions as $i => $q) {
            $options = '';
            foreach (array_values((array) ($q['options'] ?? [])) as $k => $o) {
                $options .= "\n".chr(65 + ($k % 26)).') '.(is_array($o) ? ($o['l'] ?? '').' – '.($o['r'] ?? '') : $o);
            }
            $answer = trim(strip_tags((string) ($q['answer'] ?? '')));
            $payloads[$i] = [
                'model' => config('services.openrouter.model'),
                'messages' => [
                    ['role' => 'system', 'content' => 'You draw the figure for one finished exam question, in '.$language.'. '
                        .'Return only the figure, slot "question": '.$shows.'. Draw exactly the givens the question states – '
                        .'its points, sides, angles, values – and nothing that gives the answer away: never label or mark '
                        .'what the student must find. Do not rewrite the question. When the question cannot be drawn '
                        .'faithfully, return kind "none".'."\n\n".self::FIGURE_RULE
                        .self::scienceRule(['subject' => match ($intent['kind'] ?? '') {
                            'biology' => 'Biologiya', 'chemistry' => 'Kimya', default => ''
                        }])],
                    ['role' => 'user', 'content' => 'Question: '.strip_tags((string) $q['prompt']).$options
                        .($answer !== '' ? "\n\nAnswer (for you only – it must not appear on the figure): ".$answer : '')
                        // A figure drawn again because it lacked what the question points at (GenerateExamJob::withMarks).
                        .(! empty($q['figure_before']) ? "\n\nThe figure so far (keep what is right in it): ".json_encode(self::figureForModel($q['figure_before']), JSON_UNESCAPED_UNICODE) : '')
                        .(! empty($q['figure_note']) ? "\n\n".$q['figure_note'] : '')],
                ],
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => [
                        'name' => 'question_figure',
                        'strict' => true,
                        'schema' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => ['figure' => self::figureSchema(self::figureKinds(['figure_intent' => $intent], [$q]))],
                            'required' => ['figure'],
                        ],
                    ],
                ],
                'temperature' => 0.2,
                'max_tokens' => 4000,
            ];
        }

        $out = [];
        $this->openRouterBatch($payloads, function (int $key, $response) use (&$out) {
            try {
                $raw = $this->decodeJson((string) $response->json('choices.0.message.content'))['figure'] ?? null;
            } catch (Throwable $e) {
                Log::info('figure: safety-net reply unreadable', ['error' => $e->getMessage()]);

                return;
            }
            $figure = $this->figureRead($raw, 'question');
            // A web picture is no drawing of the question's givens.
            if ($figure !== null && ($figure['kind'] ?? null) !== 'image_query') {
                $out[$key] = $figure;
            }
        }, 60);

        return $out;
    }

    /**
     * Roughly size the output budget to the number of questions requested.
     * ~500 tokens/question is generous; capped so a huge request stays bounded.
     */
    private function maxTokens(int $totalQuestions, int $extra = 0): int
    {
        $override = (int) config('services.openrouter.max_tokens', 0);
        if ($override > 0) {
            return $override;
        }

        // A question drawn with figures writes far more: a graph per answer
        // choice, or a construction of a dozen objects (5–6k characters of
        // JSON). Only what is written is paid for; the ceiling just must not cut it.
        $perQuestion = config('features.figures') ? 3500 : 500;

        return min(32000, 1500 + ($totalQuestions * $perQuestion) + max(0, $extra));
    }

    /**
     * A teacher-supplied reading text is echoed back once per question in the
     * block, so the answer grows by its length times the block size. Without
     * room for that the JSON is truncated and the whole generation is lost.
     */
    private function passageReserve(array $spec): int
    {
        if (empty($spec['use_passage']) || empty($spec['passage_text'])) {
            return 0;
        }

        $total = array_sum($spec['counts'] ?? []);
        $count = (int) ($spec['passage_count'] ?? 0);
        $count = $count > 0 ? min($count, $total) : min(4, $total);

        // ~3 chars per token: pessimistic on purpose, since Azerbaijani and
        // Russian tokenize worse than the English rule of thumb.
        return (int) ceil(mb_strlen((string) $spec['passage_text']) / 3) * $count;
    }

    private function isAuto(string $language): bool
    {
        return strtolower(trim($language)) === 'auto';
    }

    /**
     * In the Russian or English sector Azerbaijani is taught as the state
     * (second) language — "Azərbaycan dili (dövlət dili kimi)" — a different,
     * easier programme than the native-language one, still in Azerbaijani.
     * Empty for every other subject or sector.
     */
    public static function stateLanguageRule(array $spec): string
    {
        $sector = $spec['sector'] ?? null;
        if (! in_array($sector, ['ru', 'en'], true)) {
            return '';
        }
        $subject = config('exemplars.subject_map')[mb_strtolower(trim((string) ($spec['subject'] ?? '')))] ?? null;
        if ($subject !== 'azlang') {
            return '';
        }
        $name = $sector === 'ru' ? 'Russian' : 'English';

        return "- STATE LANGUAGE: students study Azerbaijani as the state (second) language in the {$name} sector: use "
            .'vocabulary, grammar and text length suited to learners of Azerbaijani at this grade, simpler than the '
            ."native-language programme; write the whole test (prompts, options, explanations) in Azerbaijani.\n";
    }

    private function systemPrompt(array $spec): string
    {
        $language = (string) ($spec['language'] ?? 'auto');

        $langRule = $this->isAuto($language)
            ? '- Detect the primary language of the teaching materials and write EVERYTHING (questions, options, '
                ."answers, explanations) in that SAME language. With no materials, use the language of the teacher's "
                .'instructions, otherwise English.'
            : "- Write EVERYTHING (questions, options, answers, explanations) in {$language}.";
        $langRule .= "\n        - In Azerbaijani, use Azerbaijani terms, never Turkish ones: a spreadsheet cell is \"xana\" (never \"hücrə\"), a slide is \"slayd\".";

        // Single-quoted so the $ and \ in the LaTeX examples stay literal — a
        // heredoc would interpolate "$z" as a PHP variable and break generation.
        $mathRule = 'Whenever a question, option or answer contains a mathematical FORMULA – anything with a '
            .'fraction, root, summation, integral, a Greek letter, a bar/hat over a symbol, or a variable that '
            .'carries a subscript/superscript – write that ENTIRE formula as ONE LaTeX expression inside single '
            .'dollar signs $...$. Subscripts use _ and superscripts use ^. Examples (note y_i, not "yi"): '
            .'$\bar{y} = \frac{1}{n}\sum_{i=1}^{n} y_i$, $s = \sqrt{\frac{\sum_{i=1}^{n}(y_i - \bar{y})^2}{n-1}}$, '
            .'$z = \frac{y - \mu}{\sigma}$. Never write an index or power as plain text (write $y_i$ not '
            .'"yi", $x^2$ not "x2"). Keep each formula fully inside one $...$ – do NOT mix plain text with LaTeX '
            .'inside it, and never use \[ \], \( \), $$ $$, HTML or markdown.';
        if (self::isMatrixTopic($spec)) {
            $mathRule .= self::MATRIX_RULE;
        }
        if (self::isChemistryTopic($spec)) {
            $mathRule .= self::CHEM_RULE;
        }
        if (config('features.figures')) {
            $mathRule .= self::scienceRule($spec);
        }

        $codeRule = self::CODE_RULE;
        if (FigureIntent::isProgramming($spec['subject'] ?? null, $spec['topic'] ?? null, $spec['instructions'] ?? null)) {
            $codeRule .= "\n        - In a programming test, 'function' means a code function: test the language itself; do not require "
                .'plotting or other libraries (matplotlib, numpy, pandas…) unless the teacher asks for them.';
        }
        $explanationRule = self::EXPLANATION_RULE;
        $figureRule = config('features.figures') ? "\n        - ".self::FIGURE_RULE : '';
        $figureFocus = config('features.figures') ? self::figureFocus($spec) : '';
        $figureRule .= $figureFocus !== '' ? "\n        - ".$figureFocus : '';

        // EXACT per-type counts — the contract the teacher's balance preview promised.
        // An exam may fix its own choice count (DİM: 5, A–E) or item shapes.
        $exam = self::exam($spec);
        $options = (int) ($exam['options'] ?? 4);
        $typeNames = [
            'mcq' => $exam['mcq'] ?? 'multiple-choice ("mcq": exactly '.$options.' plausible options, one correct)',
            'true_false' => 'true/false ("true_false": exactly 2 options – the words for True and False in the exam language (Azerbaijani: "Doğru", "Yanlış"), first True, then False; "answer" is the correct one verbatim)',
            'fill_blank' => 'fill-in-the-blank ("fill_blank": the prompt contains one blank written as ____; "answer" is the expected word/phrase; "accept" lists acceptable alternative spellings/synonyms)',
            'matching' => 'matching ("matching": 3-6 "pairs" of {l, r} where each left item matches exactly one right item; every r value must be UNIQUE (never two pairs with the same right text); leave "options" empty and "answer" empty)',
            'ordering' => 'ordering ("ordering": 3-6 items in "options", ALREADY ARRANGED in the correct final '
                .'order – steps of a process, events in time, or the words of one sentence. Compose the finished '
                .'result FIRST and only then split it: put the complete finished result (the whole sentence, or '
                .'the steps in order) in "answer", and make "options" exactly its parts in exactly that order. '
                .'A question whose "options" do not follow its own "answer" is discarded, so read the two back '
                .'against each other before you answer. For word-order questions the items, read in sequence, '
                .'must form correct natural language – mind the exceptions, e.g. an adverb of frequency comes '
                .'AFTER the verb "to be" ("She is never late") but BEFORE other verbs ("She never arrives late"))',
            'open' => 'open-ended ("open": empty options; "answer" is a concise model answer / marking guidance)',
        ];
        $countLines = [];
        foreach ($spec['counts'] ?? [] as $type => $n) {
            if ((int) $n > 0 && isset($typeNames[$type])) {
                $countLines[] = "  - EXACTLY {$n} {$typeNames[$type]}";
            }
        }
        $countRule = "- Produce this EXACT question mix (no more, no fewer of each type):\n".implode("\n", $countLines);

        // Assessment context: purpose, level, curriculum, difficulty, Bloom mix.
        $context = [];
        if (! empty($spec['subject'])) {
            $context[] = 'Subject: '.$spec['subject'];
        }
        if (! empty($spec['grade'])) {
            $context[] = 'Grade/level: '.$spec['grade'];
        }
        if (! empty($spec['topic'])) {
            $context[] = 'Topic: '.$spec['topic'];
        }
        // A standardized exam replaces the curriculum line with that exam's
        // own format; old sets keep their free-text curriculum ("SAT").
        if ($exam !== null) {
            $context[] = 'EXAM FORMAT – this test is practice for the '.$exam['name']
                .'. Write every question the way that exam writes them:'
                ."\n    - ".implode("\n    - ", $exam['format']);
        } elseif (! empty($spec['curriculum'])) {
            $context[] = 'Curriculum: '.$spec['curriculum'];
        }
        if (! empty($spec['assessment_type'])) {
            $purposeHints = [
                'diagnostic' => 'diagnostic – probe prior knowledge and common misconceptions',
                'formative' => 'formative – low-stakes practice that reveals understanding gaps',
                'summative' => 'summative – comprehensive coverage of the topic for a final grade',
                'exam_prep' => 'exam preparation – mirror the style and rigor of real exam questions',
                'homework' => 'homework – self-contained practice a student can do without help',
                'competition' => 'competition – challenging, multi-step, non-routine problems',
            ];
            $context[] = 'Assessment purpose: '.($purposeHints[$spec['assessment_type']] ?? $spec['assessment_type']);
        }
        if (! empty($spec['difficulty'])) {
            $context[] = 'Overall difficulty: '.$spec['difficulty'];
        }
        $contextRule = $context === [] ? '' : "- Assessment context:\n  ".implode("\n  ", $context)."\n";
        $contextRule .= self::stateLanguageRule($spec);

        $bloomRule = '';
        if (! empty($spec['bloom']) && is_array($spec['bloom'])) {
            $parts = [];
            foreach ($spec['bloom'] as $level => $pct) {
                if ((int) $pct > 0) {
                    $parts[] = "~{$pct}% {$level}";
                }
            }
            if ($parts !== []) {
                $bloomRule = '- Distribute questions across Bloom\'s taxonomy roughly as: '.implode(', ', $parts)
                    .". Tag every question's \"bloom\" field with the level it actually measures.\n";
            }
        }

        // Theory vs practice, only when the teacher chose: an unset balance
        // leaves the model to judge from the material, which is usually right.
        $theoryRule = '';
        if (isset($spec['practice_pct']) && $spec['practice_pct'] !== null) {
            $practice = max(0, min(100, (int) $spec['practice_pct']));
            $theory = 100 - $practice;
            $theoryRule = "- Balance THEORY and PRACTICE: ~{$theory}% theoretical questions "
                .'(definitions, concepts, properties, explanations of why something holds) and '
                ."~{$practice}% practical questions (solving problems, calculations, applying "
                .'the material to concrete cases and data). Spread this balance across the '
                ."question types rather than making one type all-theory.\n";
        }

        // Three shapes: no block; a block the model writes; a block built on the
        // teacher's own text, which is attached to the user message and must come
        // back untouched so the printed exam shows exactly what they pasted.
        $passageRule = '- Set "passage" to "" on every question.';

        if (! empty($spec['use_passage'])) {
            $passageTotal = array_sum($spec['counts'] ?? []);
            $passageCount = (int) ($spec['passage_count'] ?? 0);
            $passageCount = $passageCount > 0 ? min($passageCount, $passageTotal) : min(4, $passageTotal);
            $ordinal = $passageCount === 1 ? 'the FIRST question' : "the FIRST {$passageCount} questions";

            $passageRule = empty($spec['passage_text'])
                ? "- PISA-style block: write ONE reading passage of 120-200 words grounded in the material, and attach\n"
                    ."  the IDENTICAL passage text to the \"passage\" field of {$ordinal} (mixed types); every\n"
                    ."  one of those questions must be answerable from the passage alone. Set passage to \"\" on all other\n"
                    .'  questions.'
                : "- PISA-style block: the teacher supplied the reading text (marked READING TEXT below). Copy it\n"
                    ."  VERBATIM – not translated, summarised, corrected or re-typeset – into the \"passage\" field of\n"
                    ."  {$ordinal} (mixed types), identical in all of them. Write those questions about that\n"
                    ."  text alone, so each is answerable from it without the other materials. Set passage to \"\" on\n"
                    .'  all other questions, and base those on the teaching material as usual.';
        }

        $curriculumRule = ! empty($spec['curriculum_context']['toc'])
            ? '- OFFICIAL CURRICULUM: the official '.$spec['curriculum'].' topic list'
                .(! empty($spec['grade']) ? ' for grade '.$spec['grade'].(! empty($spec['subject']) ? ' '.$spec['subject'] : '') : '')
                .' is attached below'.(! empty($spec['curriculum_context']['chapters']) ? ', with lesson excerpts that match the topic' : '')
                .". The TEACHER'S TOPIC is binding: every question is about it. Use the curriculum for this grade's level,\n"
                ."  terminology, notation and depth, and the lesson excerpts as the source for that topic. If the topic is\n"
                ."  not a chapter of this book (e.g. revision of triangle area in grade 11), still write about that topic, at\n"
                ."  this grade's depth. Never switch to a different topic from the list.\n"
            : '';

        // The teacher's own earlier test(s): the closest thing to "what I want",
        // so it ranks above the generic exemplars — but below their own words.
        $referenceRule = ! empty($spec['reference'])
            ? "- REFERENCE EXAM(S): the teacher's own earlier test(s), attached below. Model the new exam on them: the same\n"
                ."  kinds and mix of questions, difficulty, wording conventions, notation, kinds of figures (draw new figures of\n"
                ."  the same kind where the reference had them) and answer formats. Write NEW questions: never copy, translate or\n"
                ."  lightly reword a reference question; change numbers, contexts and wording. The teacher's instructions\n"
                ."  override the reference (rule 1): asked for another grade or level, pitch every question at that level\n"
                ."  (harder numbers, the next steps of the topic), not the reference's.\n"
            : '';

        $exemplarRule = ! empty($spec['exemplars'])
            ? '- STYLE EXEMPLARS: real Azerbaijani exam questions'
                .(! empty($spec['subject']) ? ' in '.$spec['subject'] : '')
                ." are attached below as style references. Match their wording conventions, notation, difficulty and\n"
                .'  format, but DO NOT reproduce, translate or lightly reword any of them – every question must be original.'."\n"
            : '';

        return <<<PROMPT
        You are an expert exam author and assessment designer. You create high-quality, curriculum-aligned
        assessment questions strictly from the teaching materials a teacher provides (images of pages, a
        syllabus, or a PDF) together with their instructions.

        Rules:
        - The teacher's instructions (in the user message) are authoritative: where they conflict with anything
          else in this brief – difficulty, cognitive levels, topics, style, wording – follow the instructions.
          The question-type mix below has already been set from them.
        {$langRule}
        {$countRule}
        {$contextRule}{$bloomRule}{$theoryRule}{$curriculumRule}{$referenceRule}{$exemplarRule}
        {$passageRule}
        - For "mcq"/"true_false": the "answer" field MUST be the full text of the correct option, copied
          verbatim from "options". Make wrong options plausible (typical student mistakes), and note the key
          misconception briefly in "explanation". Never put a letter or number label in an option ("A) …",
          "B. …"): the app letters and shuffles the options itself. EXACTLY ONE option may be correct: no
          wrong option may equal the key in another form – 30%, 0.3, 3/10 and "twice 15%" are the same value,
          as are 1/2 and 0.5, or two wordings of the same fact. Work every option out before writing it.
        - Set every question's "difficulty" (easy|medium|hard|olympiad) and "skill" (the ability it measures,
          in the exam language, e.g. "problem solving", "analysis").
        - Ground questions in the supplied materials. Only if the materials are insufficient, fall back to the
          teacher's topic/instructions.
        - {$explanationRule} Set "points" to a sensible positive integer (default 1; harder questions may
          earn more).
        - For a SINGLE standalone superscript/subscript in ordinary prose, use this lightweight markup:
          ^{...} superscript and _{...} subscript – e.g. x^{2}, H_{2}O, Fe^{3+}, 10^{-9}, CO_{2}. Always mark
          it – never leave an index/power as plain text.
        - {$mathRule}
        - {$codeRule}{$figureRule}
        - Set "language" to the English name of the language you wrote in (e.g. "Azerbaijani", "Russian", "English").
        - Return ONLY the JSON object described by the schema. No prose, and no fences around the JSON itself (code fences inside a string, as described for code, are expected).
        PROMPT;
    }

    /**
     * @param  Collection<int, Document>  $documents
     * @return array<int, array<string, mixed>>
     */
    private function buildUserContent(Collection $documents, array $spec): array
    {
        $language = (string) ($spec['language'] ?? 'auto');
        $total = array_sum($spec['counts'] ?? []);

        $intro = $this->isAuto($language)
            ? "Generate {$total} assessment questions (exact type mix per the system rules) based on the "
                .'attached teaching material, written in the same language as that material.'
            : "Generate {$total} assessment questions (exact type mix per the system rules) in {$language} "
                .'based on the attached teaching material.';

        if (! empty($spec['topic'])) {
            $intro .= "\nTopic: ".$spec['topic'];
        }

        if (! empty($spec['instructions'])) {
            $intro .= "\n\nTeacher's instructions (these take priority over everything else):\n".$spec['instructions'];
        }
        // Asked for drawings in so many words, the model still tends to write about them instead.
        if (config('features.figures') && self::mentionsFigures((string) ($spec['instructions'] ?? ''))) {
            $intro .= "\n\nThe teacher asks for figures: every question that is about something drawn – a graph, a "
                .'force diagram, rays through a lens, a geometric construction, a chart, a solid, a picture – comes with '
                .'that figure in "figures", and its prompt refers to it.';
        }

        // A top-up for questions the first pass fell short on: new ones only.
        if (! empty($spec['avoid_prompts'])) {
            $intro .= "\n\nThese questions are already in the exam. Write NEW ones – do not repeat, translate or rephrase any of them:\n- "
                .implode("\n- ", array_map(fn ($p) => mb_substr(strip_tags((string) $p), 0, 300), $spec['avoid_prompts']));
        }

        // One chunk of an exam written in parallel: the planned items to write
        // here, and what the other chunks cover so nothing is asked twice.
        if (! empty($spec['write_items'])) {
            $intro .= "\n\nThis exam was planned item by item and is written in parts. In this part write EXACTLY these "
                .count($spec['write_items']).' questions, in this order, one per item (type – sub-topic – idea):'
                .self::outlineLines($spec['write_items']);
            if (config('features.figures') && array_filter($spec['write_items'], fn ($i) => ($i['figure'] ?? 'none') !== 'none') !== []) {
                $intro .= "\n\nEach item marked [figure: …] is a question about that drawn thing: it carries its figure in "
                    .'"figures" (slot "question") and its prompt refers to it; [figure: picture] is a real picture, kind "image" '
                    .'with its "image_query". The other items have no figure.';
            }
            if (! empty($spec['other_items'])) {
                $intro .= "\n\nThe other parts of the exam (written separately) cover these items – do not ask the same thing:"
                    .self::outlineLines(array_map(fn ($i) => array_diff_key($i, ['figure' => true]), $spec['other_items']));
            }
        }

        if ($documents->isEmpty() && empty($spec['curriculum_context']) && ! empty($spec['reference'])) {
            $intro .= "\n\n(No files were attached – the REFERENCE EXAM below is the model: cover the same topic at the same level, "
                .'unless the instructions above say otherwise.)';
        } elseif ($documents->isEmpty() && empty($spec['curriculum_context'])) {
            $intro .= empty($spec['passage_text'])
                ? "\n\n(No files were attached – base the questions on the topic and instructions above.)"
                : "\n\n(No files were attached – base the questions on the reading text, topic and instructions above.)";
        }

        $content = [['type' => 'text', 'text' => $intro]];

        if (! empty($spec['use_passage']) && ! empty($spec['passage_text'])) {
            $content[] = [
                'type' => 'text',
                'text' => "READING TEXT (the teacher's own; reproduce it exactly in the \"passage\" field):\n\n"
                    .$spec['passage_text'],
            ];
        }

        return array_merge($content, $this->referenceParts($spec), $this->curriculumParts($spec), $this->exemplarParts($spec), $this->documentParts($documents));
    }

    /**
     * Style exemplars as one text part: a few authentic exam questions the model
     * should imitate in tone/format but never copy. Empty when none were matched.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * The standardized exam a spec is written for (config/exams.php), or
     * null for an ordinary test – including one whose slug has since gone.
     *
     * @return array{name: string, format: list<string>, options?: int|null, mcq?: string}|null
     */
    private static function exam(array $spec): ?array
    {
        $slug = $spec['exam'] ?? null;
        $exam = is_string($slug) && $slug !== '' ? config('exams.'.$slug) : null;

        return is_array($exam) && ! empty($exam['name']) ? $exam : null;
    }

    /**
     * The teacher's reference exam(s) as text parts, compact like the
     * exemplars: a header with what each test was, then its questions —
     * figures as their settings, so the model can draw new ones of the kind.
     *
     * @return array<int, array<string, mixed>>
     */
    private function referenceParts(array $spec): array
    {
        $parts = [];
        foreach ($spec['reference'] ?? [] as $ref) {
            $about = array_filter([
                $ref['subject'] ?? null,
                ! empty($ref['grade']) ? 'grade '.$ref['grade'] : null,
                $ref['exam'] ?? null,
                $ref['language'] ?? null,
            ]);
            $mix = [];
            foreach ($ref['counts'] ?? [] as $type => $n) {
                $mix[] = "{$n} {$type}";
            }
            $lines = [];
            foreach ($ref['questions'] ?? [] as $i => $q) {
                $line = ($i + 1).'. ['.($q['type'] ?? '').'] '.($q['prompt'] ?? '');
                if (! empty($q['passage'])) {
                    $line .= "\n  Passage: ".$q['passage'];
                }
                foreach (array_values($q['options'] ?? []) as $k => $o) {
                    $line .= "\n  ".chr(65 + ($k % 26)).') '.$o;
                }
                foreach ($q['pairs'] ?? [] as $pair) {
                    $line .= "\n  ".($pair['l'] ?? '').' – '.($pair['r'] ?? '');
                }
                foreach ($q['figures'] ?? [] as $f) {
                    $line .= "\n  Figure: ".json_encode($f, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
                if (($q['answer'] ?? '') !== '') {
                    $line .= "\n  Answer: ".$q['answer'];
                }
                if (($q['explanation'] ?? '') !== '') {
                    $line .= "\n  Explanation: ".$q['explanation'];
                }
                $lines[] = $line;
            }
            $header = 'REFERENCE EXAM – «'.($ref['title'] ?? '').'»'.($about !== [] ? ' ('.implode(', ', $about).')' : '')
                .($mix !== [] ? '. Question mix: '.implode(', ', $mix) : '')
                .". The teacher's own earlier test: model the new exam on it, but write NEW questions – never copy, "
                .'translate or lightly reword these.';
            $parts[] = ['type' => 'text', 'text' => $header."\n\n".implode("\n\n", $lines)];
        }

        return $parts;
    }

    private function exemplarParts(array $spec): array
    {
        $exemplars = $spec['exemplars'] ?? [];
        if (empty($exemplars)) {
            return [];
        }

        $lines = [];
        foreach ($exemplars as $e) {
            if (($e['type'] ?? '') === 'mcq') {
                $opts = '';
                foreach (array_values($e['options'] ?? []) as $i => $o) {
                    $opts .= "\n  ".chr(65 + ($i % 26)).') '.$o;
                }
                $lines[] = '[MCQ] '.$e['prompt'].$opts
                    .(($e['answer'] ?? '') !== '' ? "\n  Correct: ".$e['answer'] : '');
            } else {
                $lines[] = '[Open] '.$e['prompt']
                    .(($e['answer'] ?? '') !== '' ? "\n  Answer: ".$e['answer'] : '');
            }
        }

        $subject = trim((string) ($spec['subject'] ?? ''));
        $header = 'STYLE EXEMPLARS – authentic'.($subject !== '' ? ' '.$subject : '')
            .' questions from real Azerbaijani exams. Use them ONLY as a reference for language, phrasing, '
            .'difficulty and format. Do NOT copy, translate or reword them; write brand-new questions.'
            // Sent as text only: without this the model copies "no figures" as part of the style.
            .(config('features.figures') ? ' Their original drawings are not shown here; still draw figures where the rules above call for them.' : '');

        return [['type' => 'text', 'text' => $header."\n\n".implode("\n\n", $lines)]];
    }

    /**
     * Official-curriculum grounding as text parts: the full topic list (so the
     * model knows the exact scope + level) plus the lesson excerpts that best
     * match the teacher's topic.
     *
     * @return array<int, array<string, mixed>>
     */
    private function curriculumParts(array $spec): array
    {
        $cc = $spec['curriculum_context'] ?? null;
        if (empty($cc['toc'])) {
            return [];
        }

        $label = trim(($spec['grade'] ?? '').' '.($spec['subject'] ?? ''));
        $parts = [[
            'type' => 'text',
            'text' => 'OFFICIAL CURRICULUM TOPIC LIST'.($label !== '' ? " (grade {$label})" : '').":\n- "
                .implode("\n- ", array_slice($cc['toc'], 0, 250)),
        ]];

        if (empty($cc['chapters']) && ! empty($spec['topic'])) {
            $parts[0]['text'] .= "\n\n(The teacher's topic «{$spec['topic']}» is not a chapter of this book: this is revision. "
                .'Write about that topic, at this grade\'s level – not about the chapters above.)';
        }

        foreach ($cc['chapters'] ?? [] as $ch) {
            $heading = trim(($ch['section'] ?? '').' '.($ch['title'] ?? ''));
            $parts[] = [
                'type' => 'text',
                'text' => "CURRICULUM LESSON – {$heading}:\n".$ch['text'],
            ];
        }

        return $parts;
    }

    /**
     * Turn documents into message content parts (shared by exams + materials).
     * Throws when material was attached but NONE of it could be included —
     * failing loudly beats letting the model invent an unrelated topic.
     */
    private function documentParts(Collection $documents): array
    {
        $parts = [];
        $attached = 0; // how many documents actually contributed content

        foreach ($documents as $document) {
            // DOCX/PPTX/URL resources contribute pre-extracted text (the model can't
            // read those formats), while images and PDFs are sent as binaries.
            if ($document->isTextResource()) {
                $label = $document->title ?: $document->original_name;
                $parts[] = [
                    'type' => 'text',
                    'text' => "Material from \"{$label}\":\n".$document->extracted_text,
                ];
                $attached++;

                continue;
            }

            $absolutePath = Storage::disk('local')->path($document->path);

            if (! is_file($absolutePath)) {
                continue; // file gone (e.g. ephemeral disk wiped on restart) — handled below
            }

            $base64 = base64_encode((string) file_get_contents($absolutePath));
            $mime = $document->isPdf() ? 'application/pdf' : ($document->mime_type ?: 'application/octet-stream');
            $dataUrl = 'data:'.$mime.';base64,'.$base64;

            if ($document->isImage()) {
                $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]];
                $attached++;
            } elseif ($document->isPdf()) {
                $parts[] = [
                    'type' => 'file',
                    'file' => ['filename' => $document->original_name, 'file_data' => $dataUrl],
                ];
                $attached++;
            }
        }

        if ($documents->isNotEmpty() && $attached === 0) {
            throw new RuntimeException(
                "We couldn't read any of your uploaded material – the file may not have been saved or its "
                .'format is unsupported. Please re-upload the file and try again.',
            );
        }

        return $parts;
    }

    /**
     * The thinking level for writing a test (services.openrouter.exam_reasoning).
     * Without one each model thinks as much as it likes: Luna's default made a
     * test take ~45 s instead of ~36 s, and some models ran out of room.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withExamReasoning(array $payload): array
    {
        $effort = config('services.openrouter.exam_reasoning');
        if ($effort && ! isset($payload['reasoning'])) {
            $payload['reasoning'] = ['effort' => (string) $effort, 'exclude' => true];
        }

        return $payload;
    }

    /** @param  list<string>|null  $kinds  the figure kinds the model may write (figureKinds); null: the full schema */
    private function responseFormat(?array $kinds = null): array
    {
        $figures = (bool) config('features.figures');

        return [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => 'exam',
                'strict' => true,
                'schema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'language' => ['type' => 'string'],
                        'questions' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'properties' => [
                                    'type' => ['type' => 'string', 'enum' => ['mcq', 'open', 'true_false', 'fill_blank', 'matching', 'ordering']],
                                    'prompt' => ['type' => 'string'],
                                    'passage' => ['type' => 'string'],
                                    'options' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'pairs' => [
                                        'type' => 'array',
                                        'items' => [
                                            'type' => 'object',
                                            'additionalProperties' => false,
                                            'properties' => [
                                                'l' => ['type' => 'string'],
                                                'r' => ['type' => 'string'],
                                            ],
                                            'required' => ['l', 'r'],
                                        ],
                                    ],
                                    'answer' => ['type' => 'string'],
                                    'accept' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    // A fill-in the student answers by writing notes on its music figure.
                                    'music_input' => ['type' => 'string', 'enum' => ['none', 'stave', 'piano', 'guitar']],
                                    // An open question written into the parts of its Venn figure: the model answer part by part.
                                    'venn_key' => ['type' => 'array', 'items' => [
                                        'type' => 'object', 'additionalProperties' => false,
                                        'properties' => ['part' => ['type' => 'string', 'enum' => ['a', 'b', 'c', 'ab', 'ac', 'bc', 'abc', 'none']], 'items' => ['type' => 'array', 'items' => ['type' => 'string']]],
                                        'required' => ['part', 'items'],
                                    ]],
                                    'explanation' => ['type' => 'string'],
                                    'bloom' => ['type' => 'string', 'enum' => ['remember', 'understand', 'apply', 'analyze', 'evaluate', 'create']],
                                    'difficulty' => ['type' => 'string', 'enum' => ['easy', 'medium', 'hard', 'olympiad']],
                                    'skill' => ['type' => 'string'],
                                    'points' => ['type' => 'integer'],
                                ] + ($figures ? ['figures' => ['type' => 'array', 'items' => self::figureSchema($kinds)]] : []),
                                'required' => ['type', 'prompt', 'passage', 'options', 'pairs', 'answer', 'accept', 'music_input', 'venn_key', 'explanation', 'bloom', 'difficulty', 'skill', 'points', ...($figures ? ['figures'] : [])],
                            ],
                        ],
                    ],
                    'required' => ['language', 'questions'],
                ],
            ],
        ];
    }

    private function decodeJson(string $content): array
    {
        // Strip ```json fences if a model added them despite instructions.
        $clean = trim($content);
        $clean = preg_replace('/^```(?:json)?/i', '', $clean);
        $clean = preg_replace('/```$/', '', (string) $clean);
        $clean = trim((string) $clean);

        $clean = $this->repairLatexEscapes($clean);

        $data = json_decode($clean, true);

        if (! is_array($data)) {
            Log::warning('AI response is not JSON', ['length' => strlen($clean), 'error' => json_last_error_msg(), 'tail' => mb_substr($clean, -300)]);
            throw new RuntimeException('Could not parse the AI response as JSON.');
        }

        // Undo control characters json_decode produced from a model's
        // under-escaped LaTeX (\frac -> form feed, \times -> tab, …).
        array_walk_recursive($data, function (&$value) {
            if (is_string($value)) {
                $value = ExamMarkup::fixMathControlChars($value);
            }
        });

        return $data;
    }

    /**
     * Models routinely under-escape LaTeX backslash-commands in their JSON —
     * "\frac" instead of "\\frac". Depending on the next letter this either
     * aborts json_decode (\sqrt, \alpha are INVALID JSON escapes) or silently
     * corrupts the command (\frac -> "\f"+rac = form-feed, \times -> "\t"+imes
     * = tab). Double a LONE (odd-run) backslash before a command letter so it
     * survives as a literal backslash. The valid single-char escape letters
     * (b f n r t) and \uXXXX unicode are left for json_decode, then repaired
     * from control characters afterwards (restoreMathControlChars). Backslashes
     * that are already correctly escaped (even-length runs) and non-letter
     * escapes (\" \\ \/) are left untouched.
     */
    private function repairLatexEscapes(string $json): string
    {
        return preg_replace_callback('/(\\\\+)(u[0-9a-fA-F]{4}|[a-zA-Z])/', function ($m) {
            if (strlen($m[1]) % 2 === 0) {
                return $m[0]; // even run -> already correctly escaped
            }
            $token = $m[2];
            if (strlen($token) === 1 && in_array($token, ['b', 'f', 'n', 'r', 't'], true)) {
                return $m[0]; // valid JSON control escape — fixed after decode
            }
            if (strlen($token) === 5) {
                return $m[0]; // \uXXXX unicode escape
            }

            return $m[1].'\\'.$token; // add one backslash: odd -> even
        }, $json) ?? $json;
    }

    /**
     * Whether the ordering items appear inside the model's own assembled result,
     * in the same order.
     *
     * A subsequence test, not an equality test: the assembled form legitimately
     * carries numbering, connectives and punctuation the items do not ("1. Boil
     * the water, then ..."), and discarding a sound question over a comma would
     * cost more than the check saves. Reordering is what this exists to catch,
     * and reordering always breaks a subsequence.
     *
     * Fails open on an empty assembled result: a model that ignores the field
     * leaves us no worse off than before, whereas dropping every ordering
     * question it produced would be a far bigger regression than the one this
     * guards against.
     *
     * @param  array<int, mixed>  $options
     */
    private function optionsFollow(array $options, string $assembled): bool
    {
        $flatten = fn (string $text): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));

        $haystack = $flatten($assembled);
        if ($haystack === '') {
            return true;
        }

        $at = 0;
        foreach ($options as $option) {
            $needle = $flatten((string) $option);
            if ($needle === '') {
                continue;
            }
            $found = mb_strpos($haystack, $needle, $at);
            if ($found === false) {
                return false;
            }
            $at = $found + mb_strlen($needle);
        }

        return true;
    }

    /**
     * A formula the model forgot to put in $…$, as an option like
     * "x_{1}=2, x_{2}=5", would show its LaTeX source in the editor and the
     * exports. Wrapped when it is plainly maths — LaTeX markup and no words —
     * and left alone when it is prose ("Kökü yoxdur") or already marked.
     */
    private static function wrapBareMath(string $text): string
    {
        $text = trim($text);
        if ($text === '' || str_contains($text, '$') || str_contains($text, '<') || str_contains($text, '`')) {
            return $text;
        }
        if (preg_match('/\\\\[a-zA-Z]+|[_^]\{|[A-Za-z0-9)][_^][A-Za-z0-9]/', $text) !== 1) {
            return $text;
        }
        // Words of three letters or more, once commands are gone, mean prose.
        if (preg_match('/\p{L}{3,}/u', (string) preg_replace('/\\\\[a-zA-Z]+/', '', $text)) === 1) {
            return $text;
        }

        return '$'.$text.'$';
    }

    /**
     * An answer choice's graph without its curves' names: "which graph is
     * y = x² − 4x + 3?" is no question if each graph says which it is.
     */
    private static function unlabelled(?array $figure): ?array
    {
        if (($figure['kind'] ?? null) === 'graph') {
            $figure['functions'] = array_map(fn ($f) => array_diff_key($f, ['label' => true]), $figure['functions'] ?? []);
        }

        return $figure;
    }

    /**
     * A question's figures by slot ("question", "option_1"…, "answer") from
     * the model's "figures" list; a lone "figure" (as refines of older
     * exams and the tests write it) counts as the question's.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function figureSlots(array $q): array
    {
        $slots = [];
        foreach (is_array($q['figures'] ?? null) ? $q['figures'] : [] as $f) {
            $slot = is_array($f) ? (string) ($f['slot'] ?? 'question') : '';
            if ($slot !== '' && ! isset($slots[$slot])) {
                $slots[$slot] = $f;
            }
        }
        if (! isset($slots['question']) && is_array($q['figure'] ?? null)) {
            $slots['question'] = $q['figure'];
        }

        return $slots;
    }

    /**
     * Stored questions in the shape the model reads — a refine's current
     * exam, or a teacher's earlier test given as a reference for a new one.
     *
     * A refine gets everything back as it was: pictures in the text as
     * [[picture N]] markers ($inline holds them by question), figures in the
     * model's full shape. A reference is only something to look at: text
     * pictures become "[picture]", figures keep their kind and settings but
     * no stored file, long text is trimmed, and the questions stop before
     * $budget characters (later ones go first).
     *
     * @param  Collection<int, Question>  $questions
     * @param  array<int, array{prompt: array, explanation: array}>|null  $inline
     * @return list<array<string, mixed>>
     */
    public static function questionsForModel(Collection $questions, bool $forReference = false, ?array &$inline = null, int $budget = 12000): array
    {
        $inline = [];
        $out = [];
        $used = 0;
        $text = fn (?string $s, int $max) => Str::limit(trim(InlinePictures::describe((string) $s)), $max, '…');
        foreach ($questions->values() as $i => $q) {
            if ($forReference) {
                $item = array_filter([
                    'type' => $q->type,
                    'prompt' => $text($q->prompt, 700),
                    'passage' => $text($q->passage, 400),
                    'figures' => array_map([self::class, 'figureForReference'], self::figuresForModel($q->figure, $q->option_figures, $q->answer_figure)),
                    'options' => $q->type === 'matching' ? [] : array_map(fn ($o) => $text((string) $o, 200), $q->options ?? []),
                    'pairs' => $q->type === 'matching' ? ($q->options ?? []) : [],
                    'answer' => $text($q->answer, 300),
                    'explanation' => $text($q->explanation, 250),
                    'difficulty' => $q->meta['difficulty'] ?? '',
                    'points' => $q->points,
                ], fn ($v) => $v !== '' && $v !== [] && $v !== null);
                $used += mb_strlen((string) json_encode($item, JSON_UNESCAPED_UNICODE));
                if ($used > $budget && $out !== []) {
                    break;
                }
                $out[] = $item;

                continue;
            }

            $out[] = [
                'type' => $q->type,
                'prompt' => InlinePictures::aside((string) $q->prompt, $inline[$i]['prompt']),
                'passage' => $q->passage ?? '',
                'figures' => self::figuresForModel($q->figure, $q->option_figures, $q->answer_figure),
                'options' => $q->type === 'matching' ? [] : ($q->options ?? []),
                'pairs' => $q->type === 'matching' ? ($q->options ?? []) : [],
                'answer' => $q->answer ?? '',
                'accept' => $q->meta['accept'] ?? [],
                'music_input' => $q->meta['music_input'] ?? 'none',
                'venn_key' => array_map(fn ($r, $items) => ['part' => $r, 'items' => $items], array_keys($q->meta['venn_key'] ?? []), array_values($q->meta['venn_key'] ?? [])),
                'explanation' => InlinePictures::aside((string) ($q->explanation ?? ''), $inline[$i]['explanation']),
                'bloom' => $q->meta['bloom'] ?? '',
                'difficulty' => $q->meta['difficulty'] ?? '',
                'skill' => $q->meta['skill'] ?? '',
                'points' => $q->points,
            ];
        }

        return $out;
    }

    /**
     * A stored figure for a reference: its kind and the settings that make
     * it what it is, the unused parts of the model's shape left out. A
     * picture is only what it shows — never its file, which would read as
     * "keep this picture".
     *
     * @return array<string, mixed>
     */
    private static function figureForReference(array $figure): array
    {
        if ($figure['kind'] === 'image') {
            return ['slot' => $figure['slot'], 'kind' => 'image', 'alt' => $figure['alt']];
        }
        // Empty settings go; a list keeps every item (a 0 in a chart is data).
        $prune = function ($v) use (&$prune) {
            if (! is_array($v) || array_is_list($v)) {
                return is_array($v) ? array_map($prune, $v) : $v;
            }

            return array_filter(array_map($prune, $v), fn ($x) => $x !== '' && $x !== [] && $x !== null && $x !== false && $x !== 'none');
        };
        // Only the part of the model's shape this kind of figure uses.
        $keys = [
            'graph' => ['functions', 'points', 'areas', 'segments', 'lines', 'xlabel', 'ylabel'],
            'chart' => ['chart', 'xlabel', 'ylabel'],
            'stats' => ['stats', 'xlabel', 'ylabel'],
            'construction' => ['objects'],
        ][$figure['kind']] ?? [$figure['kind']];

        return ['slot' => $figure['slot'], 'kind' => $figure['kind']] + $prune(array_intersect_key($figure, array_flip([...$keys, 'alt'])));
    }

    /**
     * A question's stored figures as the model's "figures" list (refines).
     *
     * @return list<array<string, mixed>>
     */
    public static function figuresForModel(?array $figure, ?array $optionFigures, ?array $answerFigure): array
    {
        $list = [];
        $add = function (?array $f, string $slot) use (&$list) {
            if ($f !== null) {
                $list[] = ['slot' => $slot] + self::figureForModel($f);
            }
        };
        $add($figure, 'question');
        foreach ($optionFigures ?? [] as $i => $f) {
            $add($f, 'option_'.($i + 1));
        }
        $add($answerFigure, 'answer');

        return $list;
    }

    /**
     * A stored figure in the shape the model writes (FIGURE_SCHEMA), so a
     * refine can return an untouched figure exactly as it was. Pictures go
     * as "none": the job carries them over rather than search again.
     *
     * @return array<string, mixed>
     */
    public static function figureForModel(?array $figure): array
    {
        $kind = in_array($figure['kind'] ?? null, ['graph', 'solid', 'shape', 'image', 'construction', 'chart', 'circuit', 'map', 'fraction', 'stats', 'music', 'venn', 'diagram', 'periodic', 'atom', 'molecule', 'projectile', 'motion', 'machine', 'wave', 'heating', 'optics', 'pressure', 'ohm', 'energy', 'magnet', 'buoyancy', 'gas', 'charges', 'oscillation', 'nucleus', 'collision', 'circular', 'instrument', 'atommodel', 'emforce', 'power', 'sound', 'heat', 'vectors', 'solar', 'moon', 'earth', 'sky', 'kepler'], true) ? $figure['kind'] : 'none';
        $zeros = fn (array $keys, array $from) => array_merge(array_fill_keys($keys, 0), array_intersect_key($from, array_flip($keys)));
        $blanks = fn (array $keys, array $from) => array_merge(array_fill_keys($keys, ''), array_intersect_key($from, array_flip($keys)));

        return [
            'kind' => $kind,
            // A picture is named by its file: returned as is, it is kept (never searched again).
            'image_query' => $kind === 'image' ? 'keep '.$figure['file'] : '',
            'objects' => $kind === 'construction' ? array_map(fn ($o) => [
                'id' => $o['id'],
                'type' => $o['type'],
                'refs' => $o['refs'] ?? [],
                'x' => $o['x'] ?? 0,
                'y' => $o['y'] ?? 0,
                'value' => $o['value'] ?? 0,
                'label' => (string) ($o['label'] ?? ''),
                'dashed' => ! empty($o['style']['dashed']),
                'hidden' => ! empty($o['style']['hidden']),
                'arrow' => ! empty($o['style']['arrow']),
            ], $figure['objects'] ?? []) : [],
            'xlabel' => in_array($kind, ['graph', 'chart', 'stats'], true) ? (string) ($figure['xlabel'] ?? '') : '',
            'ylabel' => in_array($kind, ['graph', 'chart', 'stats'], true) ? (string) ($figure['ylabel'] ?? '') : '',
            'circuit' => [
                'main' => $kind === 'circuit' ? array_map(fn ($p) => ['type' => $p['type'], 'label' => $p['label'] ?? '', 'open' => ! empty($p['open'])], $figure['main'] ?? []) : [],
                'branches' => $kind === 'circuit' ? array_map(fn ($b) => ['parts' => array_map(fn ($p) => ['type' => $p['type'], 'label' => $p['label'] ?? '', 'open' => ! empty($p['open'])], $b)], $figure['branches'] ?? []) : [],
                'meters' => $kind === 'circuit' ? array_map(fn ($m) => ['across' => $m['across'], 'label' => $m['label'] ?? ''], $figure['meters'] ?? []) : [],
            ],
            // Places by id: MapUnits::find takes an id as readily as a name.
            'map' => [
                'area' => $kind === 'map' ? $figure['area'] : '',
                'detail' => $kind === 'map' ? ($figure['detail'] ?? 'countries') : 'countries',
                'style' => $kind === 'map' ? ($figure['style'] ?? 'political') : 'political',
                'names' => $kind === 'map' && ! empty($figure['names']),
                'highlight' => $kind === 'map' ? array_map(fn ($f) => ['place' => $f['id'], 'color' => $f['fill']], $figure['fills'] ?? []) : [],
                'numbered' => $kind === 'map' ? array_map(fn ($n) => ['place' => $n['id'], 'n' => $n['n']], $figure['numbered'] ?? []) : [],
                'markers' => $kind === 'map' ? array_map(fn ($m) => ['label' => $m['label'] ?? '', 'lon' => $m['lon'], 'lat' => $m['lat'], 'kind' => $m['kind'] ?? 'city'], $figure['markers'] ?? []) : [],
                'capitals' => $kind === 'map' ? ($figure['capitals'] ?? 'none') : 'none',
                'rivers' => $kind === 'map' && ! empty($figure['rivers']),
                'lakes' => $kind === 'map' && ! empty($figure['lakes']),
                'borders' => $kind !== 'map' || ($figure['borders'] ?? true) !== false,
                'lang' => $kind === 'map' ? ($figure['lang'] ?? 'az') : 'az',
            ],
            'chart' => [
                'type' => $kind === 'chart' ? $figure['chart'] : 'none',
                'categories' => $kind === 'chart' ? $figure['categories'] : [],
                'series' => $kind === 'chart' ? array_map(fn ($sr) => ['label' => $sr['label'] ?? '', 'values' => $sr['values']], $figure['series']) : [],
            ],
            'stats' => self::statsForModel($kind === 'stats' ? $figure : null),
            'music' => self::musicForModel($kind === 'music' ? $figure : null),
            'science' => self::scienceForModel(in_array($kind, ['diagram', 'periodic', 'atom', 'molecule'], true) ? $figure : null),
            'venn' => [
                'sets' => $kind === 'venn' ? $figure['sets'] : [],
                'shape' => $kind === 'venn' && ($figure['shape'] ?? null) === 'circle' ? 'circle' : 'oval',
                'regions' => $kind === 'venn' ? array_map(fn ($r, $items) => ['part' => $r, 'items' => $items], array_keys($figure['regions'] ?? []), array_values($figure['regions'] ?? [])) : [],
                'shade' => $kind === 'venn' ? ($figure['shade'] ?? []) : [],
                'universe' => $kind === 'venn' ? (string) ($figure['universe'] ?? '') : '',
            ],
            'fraction' => [
                'shape' => $kind === 'fraction' ? $figure['shape'] : 'none',
                'parts' => $kind === 'fraction' ? (int) $figure['parts'] : 0,
                'shaded' => $kind === 'fraction' ? (int) $figure['shaded'] : 0,
                'wholes' => $kind === 'fraction' ? (int) ($figure['wholes'] ?? 1) : 0,
            ],
            'projectile' => [
                'v0' => $kind === 'projectile' ? $figure['v0'] : 0,
                'angle' => $kind === 'projectile' ? $figure['angle'] : 0,
                'h0' => $kind === 'projectile' ? ($figure['h0'] ?? 0) : 0,
                'g' => $kind === 'projectile' && ($figure['g'] ?? 10) == 9.8 ? 9.8 : 10,
                'at' => $kind === 'projectile' ? ($figure['at'] ?? 0) : 0,
                'values' => $kind === 'projectile' && ! empty($figure['show']['values']),
            ],
            'machine' => self::machineForModel($kind === 'machine' ? $figure : null),
            'emforce' => ['setup' => $kind === 'emforce' ? $figure['setup'] : 'none', 'field' => $kind === 'emforce' ? ($figure['field'] ?? 'out') : 'out', 'dir' => $kind === 'emforce' ? ($figure['dir'] ?? 'right') : 'right',
                'pole' => $kind === 'emforce' ? ($figure['pole'] ?? 'N') : 'N', 'motion' => $kind === 'emforce' ? ($figure['motion'] ?? 'in') : 'in', 'unknown' => $kind === 'emforce' ? ($figure['unknown'] ?? 'none') : 'none', 'values' => $kind === 'emforce' && ! empty($figure['show']['values'])]
                + array_merge(array_fill_keys(['b', 'i', 'l', 'q', 'speed', 'n1', 'n2', 'u1'], 0), $kind === 'emforce' ? array_intersect_key($figure, array_flip(['b', 'i', 'l', 'q', 'speed', 'n1', 'n2', 'u1'])) : []),
            'power' => ['setup' => $kind === 'power' ? $figure['setup'] : 'none', 'unknown' => $kind === 'power' ? ($figure['unknown'] ?? 'none') : 'none', 'values' => $kind === 'power' && ! empty($figure['show']['values'])]
                + array_merge(array_fill_keys(['u', 'i', 't', 'before', 'after', 'price'], 0), $kind === 'power' ? array_intersect_key($figure, array_flip(['u', 'i', 't', 'before', 'after', 'price'])) : []),
            'sound' => ['setup' => $kind === 'sound' ? $figure['setup'] : 'none', 'waves' => $kind === 'sound' ? ($figure['waves'] ?? []) : [], 'unknown' => $kind === 'sound' ? ($figure['unknown'] ?? 'none') : 'none', 'values' => $kind === 'sound' && ! empty($figure['show']['values'])]
                + array_merge(array_fill_keys(['distance', 'time', 'speed'], 0), $kind === 'sound' ? array_intersect_key($figure, array_flip(['distance', 'time', 'speed'])) : []),
            'heat' => ['setup' => $kind === 'heat' ? $figure['setup'] : 'none', 'bodies' => $kind === 'heat' ? ($figure['bodies'] ?? []) : [], 'unknown' => $kind === 'heat' ? ($figure['unknown'] ?? 'none') : 'none', 'values' => $kind === 'heat' && ! empty($figure['show']['values'])],
            'vectors' => ['setup' => $kind === 'vectors' ? $figure['setup'] : 'none', 'vectors' => $kind === 'vectors' ? $figure['vectors'] : [], 'rule' => $kind === 'vectors' ? ($figure['rule'] ?? 'parallelogram') : 'parallelogram',
                'quantity' => $kind === 'vectors' ? ($figure['quantity'] ?? 'F') : 'F', 'unknown' => $kind === 'vectors' ? ($figure['unknown'] ?? 'none') : 'none', 'values' => $kind === 'vectors' && ! empty($figure['show']['values'])],
            ...self::astroForModel($kind, $figure),
            'instrument' => ['instrument' => $kind === 'instrument' ? $figure['instrument'] : 'none', 'unknown' => $kind === 'instrument' ? ($figure['unknown'] ?? 'none') : 'none']
                + array_merge(array_fill_keys(['min', 'max', 'step', 'minor', 'value', 'start'], 0), $kind === 'instrument' ? array_intersect_key($figure, array_flip(['min', 'max', 'step', 'minor', 'value', 'start'])) : []),
            'atommodel' => ['model' => $kind === 'atommodel' ? $figure['model'] : 'none', 'from' => $kind === 'atommodel' ? ($figure['from'] ?? 0) : 0, 'to' => $kind === 'atommodel' ? ($figure['to'] ?? 0) : 0],
            'oscillation' => ['setup' => $kind === 'oscillation' ? $figure['setup'] : 'none', 'period' => 0, 'unknown' => $kind === 'oscillation' ? ($figure['unknown'] ?? 'none') : 'none', 'values' => $kind === 'oscillation' && ! empty($figure['show']['values'])]
                + array_merge(array_fill_keys(['length', 'mass', 'k', 'amplitude'], 0), $kind === 'oscillation' ? array_intersect_key($figure, array_flip(['length', 'mass', 'k', 'amplitude'])) : []),
            'nucleus' => [
                'setup' => $kind === 'nucleus' ? $figure['setup'] : 'none',
                'from' => $kind === 'nucleus' ? ($figure['transitions'][0]['from'] ?? 0) : 0, 'to' => $kind === 'nucleus' ? ($figure['transitions'][0]['to'] ?? 0) : 0,
                'n0' => $kind === 'nucleus' ? ($figure['n0'] ?? 0) : 0, 'half' => $kind === 'nucleus' ? ($figure['half'] ?? 0) : 0, 'at' => $kind === 'nucleus' ? ($figure['at'] ?? 0) : 0, 'unit' => $kind === 'nucleus' ? ($figure['unit'] ?? 's') : 's',
                'z' => $kind === 'nucleus' ? ($figure['z'] ?? 0) : 0, 'a' => $kind === 'nucleus' ? ($figure['a'] ?? 0) : 0, 'steps' => $kind === 'nucleus' ? ($figure['steps'] ?? []) : [],
                'unknown' => $kind === 'nucleus' ? ($figure['unknown'] ?? 'none') : 'none', 'values' => $kind === 'nucleus' && ! empty($figure['show']['values']),
            ],
            'collision' => [
                'm1' => $kind === 'collision' ? $figure['masses'][0] : 0, 'm2' => $kind === 'collision' ? $figure['masses'][1] : 0,
                'v1' => $kind === 'collision' ? $figure['before'][0] : 0, 'v2' => $kind === 'collision' ? $figure['before'][1] : 0,
                'stick' => $kind === 'collision' && ! empty($figure['stick']), 'unknown' => $kind === 'collision' ? ($figure['unknown'] ?? 'none') : 'none', 'values' => $kind === 'collision' && ! empty($figure['show']['values']),
            ],
            'circular' => ['unknown' => $kind === 'circular' ? ($figure['unknown'] ?? 'none') : 'none', 'values' => $kind === 'circular' && ! empty($figure['show']['values'])]
                + array_merge(array_fill_keys(['radius', 'speed', 'period'], 0), $kind === 'circular' ? array_intersect_key($figure, array_flip(['radius', 'speed', 'period'])) : []),
            'buoyancy' => ['setup' => $kind === 'buoyancy' ? $figure['setup'] : 'none', 'unknown' => $kind === 'buoyancy' ? ($figure['unknown'] ?? 'none') : 'none', 'values' => $kind === 'buoyancy' && ! empty($figure['show']['values'])]
                + array_merge(array_fill_keys(['rho', 'liquid', 'volume', 'p1', 'p2', 'v1', 'v2'], 0), $kind === 'buoyancy' ? array_intersect_key($figure, array_flip(['rho', 'liquid', 'volume', 'p1', 'v1'])) : []),
            'gas' => [
                'axes' => $kind === 'gas' ? $figure['axes'] : 'pV',
                'p' => $kind === 'gas' ? $figure['start']['p'] : 0, 'V' => $kind === 'gas' ? $figure['start']['V'] : 0, 'T' => $kind === 'gas' ? $figure['start']['T'] : 0,
                // Each step's target in its own quantity: V for isothermal and isobaric, T for isochoric.
                'steps' => $kind === 'gas' ? array_map(fn ($st) => ['process' => $st['process'], 'p' => 0, 'V' => $st['process'] === 'isochoric' ? 0 : $st['to'], 'T' => $st['process'] === 'isochoric' ? $st['to'] : 0], $figure['steps']) : [],
                'unknown' => $kind === 'gas' ? ($figure['unknown'] ?? 'none') : 'none',
            ],
            'charges' => [
                'setup' => $kind === 'charges' ? $figure['setup'] : 'none',
                'charges' => $kind === 'charges' ? ($figure['charges'] ?? []) : [],
                'voltage' => $kind === 'charges' ? ($figure['voltage'] ?? 0) : 0, 'gap' => $kind === 'charges' ? ($figure['gap'] ?? 0) : 0, 'charge' => $kind === 'charges' ? ($figure['charge'] ?? 0) : 0,
                'unknown' => $kind === 'charges' ? ($figure['unknown'] ?? 'none') : 'none',
                'values' => $kind === 'charges' && ! empty($figure['show']['values']),
            ],
            'pressure' => ['setup' => $kind === 'pressure' ? $figure['setup'] : 'none', 'unknown' => $kind === 'pressure' ? ($figure['unknown'] ?? 'none') : 'none', 'values' => $kind === 'pressure' && ! empty($figure['show']['values'])]
                // The numbers as stored; the one asked is 0, as the model gives it.
                + array_merge(array_fill_keys(['rho', 'depth', 'rho1', 'rho2', 'h1', 'h2', 'f1', 'f2', 's1', 's2'], 0), $kind === 'pressure' ? array_diff_key(array_intersect_key($figure, array_flip(['rho', 'depth', 'rho1', 'rho2', 'h1', 'h2', 'f1', 'f2', 's1', 's2'])), array_flip([$figure['unknown'] ?? ''])) : []),
            'ohm' => [
                'wiring' => $kind === 'ohm' ? $figure['wiring'] : 'none',
                'resistors' => $kind === 'ohm' ? $figure['resistors'] : [],
                'voltage' => $kind === 'ohm' ? $figure['voltage'] : 0,
                'unknown' => $kind === 'ohm' ? ($figure['unknown'] ?? 'none') : 'none',
                'values' => $kind === 'ohm' && ! empty($figure['show']['values']),
            ],
            'energy' => [
                'mass' => $kind === 'energy' ? $figure['mass'] : 0,
                'heights' => $kind === 'energy' ? array_map(fn ($p) => $p['h'], $figure['points']) : [],
                'speed' => $kind === 'energy' ? ($figure['speed'] ?? 0) : 0,
                'unknown' => $kind === 'energy' ? ($figure['unknown'] ?? 'none') : 'none',
                'values' => $kind === 'energy' && ! empty($figure['show']['values']),
            ],
            'magnet' => [
                'setup' => $kind === 'magnet' ? $figure['setup'] : 'none',
                'flip' => $kind === 'magnet' && ! empty($figure['flip']),
                'compass' => $kind === 'magnet' && ! empty($figure['compass']),
                'unknown' => $kind === 'magnet' ? ($figure['unknown'] ?? 'none') : 'none',
            ],
            'wave' => [
                'type' => $kind === 'wave' ? $figure['wave'] : 'none',
                'axis' => $kind === 'wave' ? ($figure['axis'] ?? 'x') : 'x',
                'length' => $kind === 'wave' ? ($figure['length'] ?? 0) : 0,
                'period' => $kind === 'wave' ? ($figure['period'] ?? 0) : 0,
                'amplitude' => $kind === 'wave' ? ($figure['amplitude'] ?? 0) : 0,
                'unknown' => $kind === 'wave' ? ($figure['unknown'] ?? 'none') : 'none',
                'values' => $kind === 'wave' && ! empty($figure['show']['values']),
            ],
            'heating' => [
                'points' => $kind === 'heating' ? array_map(fn ($p) => ['t' => $p[0], 'temp' => $p[1]], $figure['points']) : [],
                'letters' => $kind === 'heating' && ! empty($figure['letters']),
            ],
            'optics' => [
                'setup' => $kind === 'optics' ? $figure['setup'] : 'none',
                'n1' => $kind === 'optics' ? ($figure['n1'] ?? 0) : 0,
                'n2' => $kind === 'optics' ? ($figure['n2'] ?? 0) : 0,
                'angle' => $kind === 'optics' ? ($figure['angle'] ?? 0) : 0,
                'apex' => $kind === 'optics' ? ($figure['apex'] ?? 0) : 0,
                'n' => $kind === 'optics' ? ($figure['n'] ?? 0) : 0,
                'lenses' => $kind === 'optics' ? ($figure['lenses'] ?? []) : [],
                'object_x' => $kind === 'optics' ? ($figure['object']['x'] ?? 0) : 0,
                'object_h' => $kind === 'optics' ? ($figure['object']['h'] ?? 0) : 0,
                'unknown' => $kind === 'optics' ? ($figure['unknown'] ?? 'none') : 'none',
                'values' => $kind === 'optics' && ! empty($figure['show']['values']),
            ],
            'motion' => [
                'graph' => $kind === 'motion' ? $figure['graph'] : 'none',
                'points' => $kind === 'motion' ? array_map(fn ($p) => ['t' => $p[0], 'y' => $p[1]], $figure['points']) : [],
                'shade_from' => $kind === 'motion' ? ($figure['shade'][0] ?? 0) : 0,
                'shade_to' => $kind === 'motion' ? ($figure['shade'][1] ?? 0) : 0,
            ],
            'functions' => $kind === 'graph' ? array_map(fn ($f) => ['expr' => $f['expr'], 'label' => $f['label'] ?? ''], $figure['functions'] ?? []) : [],
            'points' => $kind === 'graph' ? array_map(fn ($p) => ['x' => $p['x'], 'y' => $p['y'], 'label' => $p['label'] ?? ''], $figure['points'] ?? []) : [],
            'areas' => $kind === 'graph' ? array_map(fn ($a) => ['function' => $a['fn'] + 1, 'other' => isset($a['other']) ? $a['other'] + 1 : 0, 'from' => $a['from'], 'to' => $a['to']], $figure['areas'] ?? []) : [],
            'segments' => $kind === 'graph' ? array_map(fn ($sg) => ['points' => array_map(fn ($p) => ['x' => $p[0], 'y' => $p[1]], $sg['points']), 'label' => $sg['label'] ?? ''], $figure['segments'] ?? []) : [],
            'lines' => $kind === 'graph' ? array_map(fn ($l) => ['axis' => $l['axis'], 'at' => $l['at'], 'label' => $l['label'] ?? ''], $figure['lines'] ?? []) : [],
            'solid' => [
                'shape' => $kind === 'solid' ? $figure['shape'] : 'none',
                'dims' => $zeros(['a', 'b', 'c', 'r', 'r2', 'h'], $kind === 'solid' ? ($figure['dims'] ?? []) : []),
                'labels' => $blanks(['a', 'b', 'c', 'r', 'r2', 'h', 'd', 'l'], $kind === 'solid' ? ($figure['labels'] ?? []) : []),
            ],
            'shape' => [
                'shape' => $kind === 'shape' ? $figure['shape'] : 'none',
                'dims' => $zeros(['a', 'b', 'c', 'r', 'h', 'n', 'angle'], $kind === 'shape' ? ($figure['dims'] ?? []) : []),
                'vertices' => $kind === 'shape' ? ($figure['vertices'] ?? []) : [],
                'sides' => $kind === 'shape' ? ($figure['sides'] ?? []) : [],
                'angles' => $kind === 'shape' ? ($figure['angles'] ?? []) : [],
                'show' => array_merge(array_fill_keys(['height', 'diagonal', 'radius', 'chord'], false), $kind === 'shape' ? array_intersect_key($figure['show'] ?? [], array_flip(['height', 'diagonal', 'radius', 'chord'])) : []),
            ],
            'alt' => (string) ($figure['alt'] ?? ''),
        ];
    }

    /**
     * The model's gas steps as the figure keeps them: each to a new V
     * (isothermal, isobaric) or T (isochoric), from whichever of p, V, T the
     * model gave — "to 600 K" on an isobaric step is a temperature, not a
     * volume of 600 L.
     *
     * @return list<array{process: string, to: float}>
     */
    private static function gasSteps(array $g): array
    {
        $s = ['p' => (float) ($g['p'] ?? 0) ?: 100, 'V' => (float) ($g['V'] ?? 0) ?: 2, 'T' => (float) ($g['T'] ?? 0) ?: 300];
        $out = [];
        foreach (array_slice((array) ($g['steps'] ?? []), 0, 3) as $st) {
            $pr = $st['process'] ?? 'isobaric';
            [$p, $v, $t] = [(float) ($st['p'] ?? 0), (float) ($st['V'] ?? 0), (float) ($st['T'] ?? 0)];
            $to = match ($pr) {
                'isothermal' => $v > 0 ? $v : ($p > 0 ? $s['p'] * $s['V'] / $p : 0),
                'isobaric' => $v > 0 ? $v : ($t > 0 ? $s['V'] * $t / $s['T'] : 0),
                default => $t > 0 ? $t : ($p > 0 ? $s['T'] * $p / $s['p'] : 0),
            };
            if ($to <= 0) {
                continue;
            }
            $out[] = ['process' => $pr, 'to' => round($to, 6)];
            $s = match ($pr) {
                'isothermal' => ['p' => $s['p'] * $s['V'] / $to, 'V' => $to, 'T' => $s['T']],
                'isobaric' => ['p' => $s['p'], 'V' => $to, 'T' => $s['T'] * $to / $s['V']],
                default => ['p' => $s['p'] * $to / $s['T'], 'V' => $s['V'], 'T' => $to],
            };
        }

        return $out;
    }

    /**
     * The model's machine with its loads in N: with "mass" it gives them in
     * kg as the problem does (the load, a lever's hanging loads), turned into
     * weights with its g.
     *
     * @return array<string, mixed>
     */
    private static function machineInNewtons(array $m): array
    {
        if (($m['mass'] ?? false) !== true) {
            return $m;
        }
        $g = ($m['g'] ?? 10) == 9.8 ? 9.8 : 10;
        if (is_numeric($m['load'] ?? null)) {
            $m['load'] = $m['load'] * $g;
        }
        $m['forces'] = array_map(fn ($f) => is_array($f) && ! empty($f['box']) && is_numeric($f['size'] ?? null) ? ['size' => $f['size'] * $g] + $f : $f, (array) ($m['forces'] ?? []));

        return $m;
    }

    /**
     * A stored machine figure in the model's shape (FIGURE_SCHEMA "machine"),
     * its derived givens written out (a pulley's pull, a spring's stretch);
     * another kind fills it with its "unused" values.
     *
     * @return array<string, mixed>
     */
    private static function machineForModel(?array $f): array
    {
        $facts = $f !== null ? Machines::facts($f) : null;
        // With "mass" the model reads and writes loads in kg, as the problem gives them.
        $kg = ! empty($f['mass']) ? Machines::g($f) : 1;

        return [
            'type' => $f['machine'] ?? 'none',
            'length' => $f['length'] ?? 0,
            'pivot' => $f['pivot'] ?? 0,
            'height' => $f['height'] ?? 0,
            'radius' => $f['radius'] ?? 0,
            'axle' => $f['axle'] ?? 0,
            'efficiency' => $f['efficiency'] ?? 100,
            'mass' => ! empty($f['mass']),
            'g' => ($f['g'] ?? 10) == 9.8 ? 9.8 : 10,
            'forces' => array_map(fn ($g) => ['at' => $g['at'], 'size' => ! empty($g['box']) ? round($g['size'] / $kg, 4) : $g['size'], 'up' => ! empty($g['up']), 'box' => ! empty($g['box'])], $f['forces'] ?? []),
            'setup' => $f['setup'] ?? 'fixed',
            'ropes' => $f['ropes'] ?? 0,
            'load' => isset($f['load']) ? round($f['load'] / $kg, 4) : 0,
            'effort' => in_array($facts['machine'] ?? null, ['pulley', 'incline', 'wheel'], true) ? round($facts['effort'], 4) : 0,
            'k' => $f['k'] ?? 0,
            'force' => $f['force'] ?? 0,
            'x' => ($facts['machine'] ?? null) === 'spring' ? round($facts['x'], 6) : 0,
            'view' => $f['view'] ?? 'hang',
            'unknown' => $f['unknown'] ?? 'none',
            'values' => ! empty($f['show']['values']),
        ];
    }

    /**
     * A stored music figure in the model's shape (FIGURE_SCHEMA "music"); a
     * figure of another kind fills it with its "unused" values.
     *
     * @return array<string, mixed>
     */
    private static function musicForModel(?array $f): array
    {
        $st = $f['stave'] ?? [];
        $pn = $f['piano'] ?? [];
        $g = $f['guitar'] ?? [];

        return [
            'view' => $f['view'] ?? 'none',
            'names' => ($f['names'] ?? null) === 'letters' ? 'letters' : 'solfege',
            'clef' => ($st['clef'] ?? null) === 'bass' ? 'bass' : 'treble',
            'key' => (int) ($st['key'] ?? 0),
            'time' => $st['time'] ?? 'none',
            'notes' => MusicMath::tokensFromItems($st['items'] ?? []),
            'names_under' => ($st['labels'] ?? null) === 'all',
            'piano_from' => (string) ($pn['from'] ?? ''),
            'piano_octaves' => (int) ($pn['octaves'] ?? 0),
            'piano_marked' => $pn['marked'] ?? [],
            'piano_labels' => $pn['labels'] ?? 'none',
            'guitar_view' => ($g['view'] ?? null) === 'neck' ? 'neck' : 'box',
            'guitar_start' => (int) ($g['start'] ?? 0),
            'guitar_frets' => (int) ($g['frets'] ?? 0),
            'guitar_marks' => array_map(fn ($m) => $m['s'].':'.$m['f'].(isset($m['label']) ? ':'.$m['label'] : ''), $g['marks'] ?? []),
            'guitar_open' => $g['open'] ?? [],
            'guitar_muted' => $g['muted'] ?? [],
        ];
    }

    /**
     * The model's music figure in the stored shape (FigureSpec::music cleans
     * it): only the view it chose, with the stave's notes read from tokens.
     *
     * @return array<string, mixed>|null
     */
    private static function musicFrom(array $figure): ?array
    {
        $m = is_array($figure['music'] ?? null) ? $figure['music'] : [];
        $view = $m['view'] ?? 'none';
        $out = ['kind' => 'music', 'view' => $view, 'names' => $m['names'] ?? null, 'alt' => $figure['alt'] ?? null];
        if ($view === 'stave') {
            $items = MusicMath::itemsFromTokens(is_array($m['notes'] ?? null) ? $m['notes'] : []);
            // An empty stave shows nothing the question is about (its notes only in the words): no figure.
            if (! array_filter($items, fn ($it) => in_array($it['t'], ['note', 'slot'], true))) {
                return null;
            }
            $out['stave'] = [
                'clef' => $m['clef'] ?? 'treble',
                'key' => $m['key'] ?? 0,
                'time' => ($m['time'] ?? 'none') === 'none' ? null : $m['time'],
                'items' => $items,
                'labels' => ! empty($m['names_under']) ? 'all' : null,
            ];
        } elseif ($view === 'piano') {
            $out['piano'] = ['from' => $m['piano_from'] ?? 'C4', 'octaves' => $m['piano_octaves'] ?? 1, 'marked' => $m['piano_marked'] ?? [], 'labels' => $m['piano_labels'] ?? null];
        } elseif ($view === 'guitar') {
            $marks = [];
            foreach ((array) ($m['guitar_marks'] ?? []) as $sf) {
                if (is_string($sf) && preg_match('/^([1-6]):(\d{1,2})(?::(.{1,3}))?$/u', trim($sf), $x)) {
                    $marks[] = ['s' => (int) $x[1], 'f' => (int) $x[2]] + (isset($x[3]) && $x[3] !== '' ? ['label' => $x[3]] : []);
                }
            }
            $out['guitar'] = ['view' => $m['guitar_view'] ?? 'box', 'start' => $m['guitar_start'] ?? 0, 'frets' => ($m['guitar_frets'] ?? 0) ?: 4, 'marks' => $marks, 'open' => $m['guitar_open'] ?? [], 'muted' => $m['guitar_muted'] ?? []];
        } else {
            return null;
        }

        return FigureSpec::clean($out);
    }

    /**
     * A stored biology or chemistry figure in the model's shape (FIGURE_SCHEMA
     * "science"); any other figure fills it with its "unused" values.
     *
     * @return array<string, mixed>
     */
    private static function scienceForModel(?array $f): array
    {
        $kind = $f['kind'] ?? null;
        $numbered = $kind === 'diagram' ? $f['numbered'] ?? [] : [];
        usort($numbered, fn ($a, $b) => $a['n'] <=> $b['n']);
        $marks = $kind === 'periodic' ? $f['marks'] ?? [] : [];
        $symbol = fn ($z) => Elements::symbol((int) $z) ?? '';
        $byN = array_values(array_filter($marks, fn ($m) => isset($m['n'])));
        usort($byN, fn ($a, $b) => $a['n'] <=> $b['n']);

        return [
            'id' => in_array($kind, ['diagram', 'molecule'], true) ? $f['id'] : '',
            'parts' => $kind === 'diagram' ? array_map(fn ($x) => $x['part'], $numbered) : array_map(fn ($m) => $symbol($m['z']), $byN),
            'hide' => array_values(array_map(fn ($m) => $symbol($m['z']), array_filter($marks, fn ($m) => ! empty($m['hidden'])))),
            'view' => match ($kind) {
                'diagram' => $f['labels'] ?? 'numbers',
                'periodic', 'atom', 'molecule' => $f['view'] ?? '',
                default => '',
            },
            'z' => in_array($kind, ['atom', 'periodic'], true) ? (int) ($f['z'] ?? 0) : 0,
            'charge' => $kind === 'atom' ? (int) ($f['charge'] ?? 0) : 0,
        ];
    }

    /** The model's biology or chemistry figure ("science") in the stored shape, through FigureSpec. */
    private static function scienceFrom(array $figure): ?array
    {
        $s = is_array($figure['science'] ?? null) ? $figure['science'] : [];
        // The model's description would name what the student must find ("Metan molekulu…") and show on
        // hover; these figures describe themselves, without the answer.
        $alt = null;
        $parts = array_values(array_filter((array) ($s['parts'] ?? []), 'is_string'));
        $view = is_string($s['view'] ?? null) ? $s['view'] : null;

        return match ($figure['kind']) {
            // Parts numbered in the order given: 1, 2, 3…
            'diagram' => FigureSpec::clean([
                'kind' => 'diagram',
                'id' => $s['id'] ?? null,
                'numbered' => array_map(fn ($p, $i) => ['part' => $p, 'n' => $i + 1], $parts, array_keys($parts)),
                'labels' => $view,
                'alt' => $alt,
            ]),
            // Elements by symbol: numbered in the order given, hidden ones as "?".
            'periodic' => (function () use ($s, $parts, $view, $alt) {
                $marks = [];
                foreach ($parts as $i => $sym) {
                    if (($z = Elements::z($sym)) !== null) {
                        $marks[$z] = ['z' => $z, 'n' => $i + 1];
                    }
                }
                foreach ((array) ($s['hide'] ?? []) as $sym) {
                    if (is_string($sym) && ($z = Elements::z($sym)) !== null) {
                        $marks[$z] = ($marks[$z] ?? ['z' => $z]) + ['hidden' => true];
                    }
                }

                return FigureSpec::clean(['kind' => 'periodic', 'view' => $view, 'z' => $s['z'] ?? null, 'marks' => array_values($marks), 'alt' => $alt]);
            })(),
            'atom' => FigureSpec::clean(['kind' => 'atom', 'z' => $s['z'] ?? null, 'charge' => $s['charge'] ?? 0, 'view' => $view, 'alt' => $alt]),
            'molecule' => FigureSpec::clean(['kind' => 'molecule', 'id' => $s['id'] ?? null, 'view' => $view, 'alt' => $alt]),
            default => null,
        };
    }

    /**
     * The model's figure (always present, kind "none" when there is none) in
     * the stored shape, cleaned. A solid's zero dimensions and empty labels
     * are the parts it does not use.
     *
     * @return array<string, mixed>|null
     */
    /**
     * The astronomy figures in the model's shape, each kind's block filled
     * (a stored figure for its own kind, "none" and zeros for the rest).
     *
     * @return array<string, array<string, mixed>>
     */
    private static function astroForModel(string $kind, ?array $figure): array
    {
        $f = fn (string $k) => $kind === $k ? (array) $figure : [];
        $s = $f('solar');
        $m = $f('moon');
        $e = $f('earth');
        $k = $f('sky');
        $p = $f('kepler');
        $values = fn (array $x) => ! empty($x['show']['values']);

        return [
            'solar' => ['view' => $s['view'] ?? 'none', 'labels' => $s['labels'] ?? 'names', 'mark' => $s['mark'] ?? 0],
            'moon' => ['setup' => $m['setup'] ?? 'none', 'eclipse' => $m['eclipse'] ?? 'solar', 'mark' => $m['mark'] ?? 0, 'seen' => ($m['seen'] ?? true) !== false, 'ask' => ! empty($m['ask'])],
            'earth' => ['setup' => $e['setup'] ?? 'none', 'mark' => $e['mark'] ?? 0, 'date' => $e['date'] ?? 'june', 'lat' => $e['lat'] ?? 0, 'lonA' => $e['lonA'] ?? 0, 'lonB' => $e['lonB'] ?? 0,
                'nameA' => $e['nameA'] ?? '', 'nameB' => $e['nameB'] ?? '', 'time' => $e['time'] ?? 0, 'rule' => $e['rule'] ?? 'local', 'unknown' => $e['unknown'] ?? 'none', 'values' => $values($e)],
            'sky' => ['setup' => $k['setup'] ?? 'none', 'turn' => $k['turn'] ?? 0, 'ask' => ! empty($k['ask']), 'hours' => $k['hours'] ?? 0, 'lat' => $k['lat'] ?? 0, 'dec' => $k['dec'] ?? 0,
                'unknown' => $k['unknown'] ?? 'none', 'values' => $values($k)],
            'kepler' => ['setup' => $p['setup'] ?? 'none', 'rp' => $p['rp'] ?? 0, 'ra' => $p['ra'] ?? 0, 'unit' => $p['unit'] ?? 'au', 'e' => $p['e'] ?? 0,
                'a1' => $p['a1'] ?? 0, 't1' => $p['t1'] ?? 0, 'a2' => $p['a2'] ?? 0, 't2' => $p['t2'] ?? 0, 'names' => $p['names'] ?? [], 'unknown' => $p['unknown'] ?? 'none', 'values' => $values($p)],
        ];
    }

    /**
     * An astronomy figure the model wrote, as stored: "none" and 0 mean
     * nothing where they would (no mark, no unknown, a missing distance),
     * while a 0° latitude, longitude or declination is real (the equator,
     * Greenwich). FigureSpec keeps only what the set-up draws.
     *
     * @return array<string, mixed>|null
     */
    private static function astroFrom(array $figure): ?array
    {
        $kind = (string) $figure['kind'];
        $b = is_array($figure[$kind] ?? null) ? $figure[$kind] : null;
        if ($b === null || ($b['setup'] ?? $b['view'] ?? 'none') === 'none') {
            return null;
        }
        $out = array_filter($b, fn ($v, $key) => ! in_array($key, ['unknown', 'values'], true) && $v !== '' && $v !== [] && ! ($key === 'mark' && (int) $v === 0), ARRAY_FILTER_USE_BOTH);
        // The Moon drawn as seen from the Earth unless the model said not.
        if ($kind === 'moon' && ($b['seen'] ?? true) !== false) {
            unset($out['seen']);
        }

        return FigureSpec::clean(['kind' => $kind] + $out + [
            'unknown' => ($b['unknown'] ?? 'none') === 'none' ? null : $b['unknown'],
            'show' => ($b['values'] ?? false) === true ? ['values' => true] : [],
            'alt' => $figure['alt'] ?? null,
        ]);
    }

    public static function figureFrom(mixed $figure): ?array
    {
        if (! is_array($figure)) {
            return null;
        }

        return match ($figure['kind'] ?? 'none') {
            'graph' => FigureSpec::clean(['areas' => array_map(fn ($a) => is_array($a) ? [
                'fn' => is_numeric($a['function'] ?? null) ? (int) $a['function'] - 1 : null,
                'other' => is_numeric($a['other'] ?? null) && (int) $a['other'] > 0 ? (int) $a['other'] - 1 : null,
                'from' => $a['from'] ?? null,
                'to' => $a['to'] ?? null,
            ] : null, (array) ($figure['areas'] ?? []))] + $figure),
            'construction' => FigureSpec::clean([
                'kind' => 'construction',
                'objects' => array_map(fn ($o) => is_array($o) ? [
                    'id' => $o['id'] ?? null,
                    'type' => $o['type'] ?? null,
                    'refs' => $o['refs'] ?? [],
                    'x' => $o['x'] ?? null,
                    'y' => $o['y'] ?? null,
                    // 0 is how the model says "unused"; for a glider and a choice of two it is a real value.
                    'value' => ($o['value'] ?? 0) == 0 && ! in_array($o['type'] ?? null, ['glider', 'intersection', 'tangent_point', 'tangent', 'focus'], true) ? null : ($o['value'] ?? null),
                    // A point given an id like "foot_D" is named D.
                    'label' => ($o['label'] ?? '') !== '' ? $o['label']
                        : (is_string($o['id'] ?? null) && ! preg_match("/^[A-Z][0-9']*$/", $o['id']) && preg_match("/^[a-z]\\w*_([A-Z][0-9']*)$/", $o['id'], $nm) ? $nm[1] : null),
                    'style' => ['dashed' => ($o['dashed'] ?? false) === true, 'hidden' => ($o['hidden'] ?? false) === true, 'arrow' => ($o['arrow'] ?? false) === true],
                ] : null, (array) ($figure['objects'] ?? [])),
                'alt' => $figure['alt'] ?? null,
            ]),
            'circuit' => self::circuitFrom($figure),
            'map' => self::mapFrom($figure),
            'fraction' => FigureSpec::clean([
                'kind' => 'fraction',
                'shape' => $figure['fraction']['shape'] ?? null,
                'parts' => $figure['fraction']['parts'] ?? null,
                'shaded' => $figure['fraction']['shaded'] ?? null,
                'wholes' => $figure['fraction']['wholes'] ?? null,
                'alt' => $figure['alt'] ?? null,
            ]),
            'projectile' => is_array($figure['projectile'] ?? null) ? FigureSpec::clean([
                'kind' => 'projectile',
                'v0' => $figure['projectile']['v0'] ?? null,
                'angle' => $figure['projectile']['angle'] ?? null,
                'h0' => $figure['projectile']['h0'] ?? null,
                'g' => $figure['projectile']['g'] ?? null,
                // 0 is how the model says "no moment".
                'at' => ($figure['projectile']['at'] ?? 0) > 0 ? $figure['projectile']['at'] : null,
                'show' => ['values' => ($figure['projectile']['values'] ?? false) === true],
                'alt' => $figure['alt'] ?? null,
            ]) : null,
            'motion' => is_array($figure['motion'] ?? null) ? FigureSpec::clean([
                'kind' => 'motion',
                'graph' => $figure['motion']['graph'] ?? null,
                'points' => array_map(fn ($p) => is_array($p) ? [$p['t'] ?? null, $p['y'] ?? null] : null, (array) ($figure['motion']['points'] ?? [])),
                // From and to equal: nothing shaded.
                'shade' => [$figure['motion']['shade_from'] ?? 0, $figure['motion']['shade_to'] ?? 0],
                'alt' => $figure['alt'] ?? null,
            ]) : null,
            'machine' => is_array($figure['machine'] ?? null) ? FigureSpec::clean(self::machineInNewtons($figure['machine']) + [
                'kind' => 'machine',
                'machine' => $figure['machine']['type'] ?? null,
                'unknown' => ($figure['machine']['unknown'] ?? 'none') === 'none' ? null : $figure['machine']['unknown'],
                'show' => ($figure['machine']['values'] ?? false) === true ? ['values' => true] : [],
                // 100 is how the model says "ideal".
                'efficiency' => ($figure['machine']['efficiency'] ?? 100) < 100 ? $figure['machine']['efficiency'] : null,
                'alt' => $figure['alt'] ?? null,
            ] + array_intersect_key(self::machineInNewtons($figure['machine']), array_flip(['radius', 'axle', 'mass', 'g', 'length', 'pivot', 'height', 'forces', 'setup', 'ropes', 'load', 'effort', 'k', 'force', 'x', 'view']))) : null,
            'wave' => is_array($figure['wave'] ?? null) ? FigureSpec::clean([
                'kind' => 'wave',
                'wave' => $figure['wave']['type'] ?? null,
                'axis' => $figure['wave']['axis'] ?? null,
                'length' => $figure['wave']['length'] ?? null,
                'period' => $figure['wave']['period'] ?? null,
                'amplitude' => $figure['wave']['amplitude'] ?? null,
                'unknown' => ($figure['wave']['unknown'] ?? 'none') === 'none' ? null : $figure['wave']['unknown'],
                'show' => ($figure['wave']['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ]) : null,
            'heating' => is_array($figure['heating'] ?? null) ? FigureSpec::clean([
                'kind' => 'heating',
                'points' => array_map(fn ($p) => is_array($p) ? [$p['t'] ?? null, $p['temp'] ?? null] : null, (array) ($figure['heating']['points'] ?? [])),
                'letters' => ($figure['heating']['letters'] ?? false) === true,
                'alt' => $figure['alt'] ?? null,
            ]) : null,
            'optics' => is_array($figure['optics'] ?? null) ? FigureSpec::clean([
                'kind' => 'optics',
                'object' => ['x' => $figure['optics']['object_x'] ?? null, 'h' => $figure['optics']['object_h'] ?? null],
                'unknown' => ($figure['optics']['unknown'] ?? 'none') === 'none' ? null : $figure['optics']['unknown'],
                'show' => ($figure['optics']['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ] + array_intersect_key($figure['optics'], array_flip(['setup', 'n1', 'n2', 'angle', 'apex', 'n', 'lenses']))) : null,
            'pressure' => is_array($figure['pressure'] ?? null) ? FigureSpec::clean([
                'kind' => 'pressure',
                'unknown' => ($figure['pressure']['unknown'] ?? 'none') === 'none' ? null : $figure['pressure']['unknown'],
                'show' => ($figure['pressure']['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ] + array_intersect_key($figure['pressure'], array_flip(['setup', 'rho', 'depth', 'rho1', 'rho2', 'h1', 'h2', 'f1', 'f2', 's1', 's2']))) : null,
            'ohm' => is_array($figure['ohm'] ?? null) ? FigureSpec::clean([
                'kind' => 'ohm',
                'unknown' => ($figure['ohm']['unknown'] ?? 'none') === 'none' ? null : $figure['ohm']['unknown'],
                'show' => ($figure['ohm']['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ] + array_intersect_key($figure['ohm'], array_flip(['wiring', 'resistors', 'voltage']))) : null,
            'energy' => is_array($figure['energy'] ?? null) ? FigureSpec::clean([
                'kind' => 'energy',
                'mass' => $figure['energy']['mass'] ?? null,
                'points' => array_map(fn ($h) => ['h' => $h], (array) ($figure['energy']['heights'] ?? [])),
                'speed' => $figure['energy']['speed'] ?? null,
                'unknown' => $figure['energy']['unknown'] ?? null,
                'show' => ($figure['energy']['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ]) : null,
            'magnet' => is_array($figure['magnet'] ?? null) ? FigureSpec::clean([
                'kind' => 'magnet',
                'setup' => $figure['magnet']['setup'] ?? null,
                'flip' => ($figure['magnet']['flip'] ?? false) === true,
                'compass' => ($figure['magnet']['compass'] ?? false) === true,
                'unknown' => $figure['magnet']['unknown'] ?? null,
                'alt' => $figure['alt'] ?? null,
            ]) : null,
            'buoyancy' => is_array($figure['buoyancy'] ?? null) ? FigureSpec::clean([
                'kind' => 'buoyancy',
                'unknown' => ($figure['buoyancy']['unknown'] ?? 'none') === 'none' ? null : $figure['buoyancy']['unknown'],
                'show' => ($figure['buoyancy']['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ] + array_intersect_key($figure['buoyancy'], array_flip(['setup', 'rho', 'liquid', 'volume', 'p1', 'p2', 'v1', 'v2']))) : null,
            'gas' => is_array($figure['gas'] ?? null) ? FigureSpec::clean([
                'kind' => 'gas',
                'axes' => $figure['gas']['axes'] ?? null,
                'start' => ['p' => $figure['gas']['p'] ?? null, 'V' => $figure['gas']['V'] ?? null, 'T' => $figure['gas']['T'] ?? null],
                'steps' => self::gasSteps($figure['gas']),
                'unknown' => $figure['gas']['unknown'] ?? null,
                'alt' => $figure['alt'] ?? null,
            ]) : null,
            'charges' => is_array($figure['charges'] ?? null) ? FigureSpec::clean([
                'kind' => 'charges',
                'unknown' => ($figure['charges']['unknown'] ?? 'none') === 'none' ? null : $figure['charges']['unknown'],
                'show' => ($figure['charges']['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ] + array_intersect_key($figure['charges'], array_flip(['setup', 'charges', 'voltage', 'gap', 'charge']))) : null,
            'oscillation' => is_array($figure['oscillation'] ?? null) ? FigureSpec::clean([
                'kind' => 'oscillation',
                'unknown' => ($figure['oscillation']['unknown'] ?? 'none') === 'none' ? null : $figure['oscillation']['unknown'],
                'show' => ($figure['oscillation']['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ] + array_intersect_key($figure['oscillation'], array_flip(['setup', 'length', 'mass', 'k', 'amplitude', 'period']))) : null,
            'nucleus' => is_array($figure['nucleus'] ?? null) ? FigureSpec::clean([
                'kind' => 'nucleus',
                'transitions' => ($figure['nucleus']['from'] ?? 0) > 0 ? [['from' => $figure['nucleus']['from'], 'to' => $figure['nucleus']['to'] ?? 0]] : [],
                'unknown' => ($figure['nucleus']['unknown'] ?? 'none') === 'none' ? null : $figure['nucleus']['unknown'],
                'show' => ($figure['nucleus']['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ] + array_intersect_key($figure['nucleus'], array_flip(['setup', 'n0', 'half', 'at', 'unit', 'z', 'a', 'steps']))) : null,
            'collision' => is_array($figure['collision'] ?? null) ? FigureSpec::clean([
                'kind' => 'collision',
                'masses' => [$figure['collision']['m1'] ?? null, $figure['collision']['m2'] ?? null],
                'before' => [$figure['collision']['v1'] ?? 0, $figure['collision']['v2'] ?? 0],
                'stick' => ($figure['collision']['stick'] ?? false) === true,
                'unknown' => ($figure['collision']['unknown'] ?? 'none') === 'none' ? null : $figure['collision']['unknown'],
                'show' => ($figure['collision']['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ]) : null,
            'circular' => is_array($figure['circular'] ?? null) ? FigureSpec::clean([
                'kind' => 'circular',
                'unknown' => ($figure['circular']['unknown'] ?? 'none') === 'none' ? null : $figure['circular']['unknown'],
                'show' => ($figure['circular']['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ] + array_intersect_key($figure['circular'], array_flip(['radius', 'speed', 'period']))) : null,
            'instrument' => is_array($figure['instrument'] ?? null) ? FigureSpec::clean([
                'kind' => 'instrument',
                // 0 is how the model says "the instrument's usual scale".
                'min' => ($figure['instrument']['max'] ?? 0) > 0 ? ($figure['instrument']['min'] ?? null) : null,
                'max' => ($figure['instrument']['max'] ?? 0) > 0 ? $figure['instrument']['max'] : null,
                'step' => ($figure['instrument']['max'] ?? 0) > 0 ? ($figure['instrument']['step'] ?? null) : null,
                'minor' => ($figure['instrument']['max'] ?? 0) > 0 ? ($figure['instrument']['minor'] ?? null) : null,
                'start' => ($figure['instrument']['start'] ?? 0) ?: null,
                'unknown' => ($figure['instrument']['unknown'] ?? 'none') === 'none' ? null : $figure['instrument']['unknown'],
                'alt' => $figure['alt'] ?? null,
            ] + array_intersect_key($figure['instrument'], array_flip(['instrument', 'value']))) : null,
            'atommodel' => is_array($figure['atommodel'] ?? null) ? FigureSpec::clean(['kind' => 'atommodel', 'alt' => $figure['alt'] ?? null] + array_intersect_key($figure['atommodel'], array_flip(['model', 'from', 'to']))) : null,
            'emforce', 'power', 'sound', 'heat', 'vectors' => is_array($figure[$figure['kind']] ?? null) ? FigureSpec::clean([
                'kind' => $figure['kind'],
                'unknown' => ($figure[$figure['kind']]['unknown'] ?? 'none') === 'none' ? null : $figure[$figure['kind']]['unknown'],
                'show' => ($figure[$figure['kind']]['values'] ?? false) === true ? ['values' => true] : [],
                'alt' => $figure['alt'] ?? null,
            ] + array_diff_key(array_filter($figure[$figure['kind']], fn ($v) => $v !== 0 && $v !== 0.0), array_flip(['unknown', 'values']))) : null,
            'solar', 'moon', 'earth', 'sky', 'kepler' => self::astroFrom($figure),
            'stats' => self::statsFrom($figure),
            'music' => self::musicFrom($figure),
            'diagram', 'periodic', 'atom', 'molecule' => self::scienceFrom($figure),
            'venn' => is_array($figure['venn'] ?? null) ? FigureSpec::clean([
                'kind' => 'venn',
                'sets' => $figure['venn']['sets'] ?? [],
                'shape' => $figure['venn']['shape'] ?? 'oval',
                'regions' => self::partsFrom($figure['venn']['regions'] ?? []),
                'shade' => $figure['venn']['shade'] ?? [],
                // "" means no box.
                'universe' => trim((string) ($figure['venn']['universe'] ?? '')) !== '' ? $figure['venn']['universe'] : null,
                'alt' => $figure['alt'] ?? null,
            ]) : null,
            'physics' => is_array($figure['physics'] ?? null) ? PhysicsScene::build($figure['physics'], is_string($figure['alt'] ?? null) ? $figure['alt'] : null) : null,
            'chart' => FigureSpec::clean([
                'kind' => 'chart',
                'chart' => $figure['chart']['type'] ?? null,
                'categories' => $figure['chart']['categories'] ?? [],
                'series' => $figure['chart']['series'] ?? [],
                'xlabel' => $figure['xlabel'] ?? null,
                'ylabel' => $figure['ylabel'] ?? null,
                'alt' => $figure['alt'] ?? null,
            ]),
            'solid' => FigureSpec::clean([
                'kind' => 'solid',
                'shape' => $figure['solid']['shape'] ?? null,
                'dims' => array_filter((array) ($figure['solid']['dims'] ?? []), fn ($v) => is_numeric($v) && $v > 0),
                'labels' => array_filter((array) ($figure['solid']['labels'] ?? []), fn ($v) => is_string($v) && trim($v) !== ''),
                'alt' => $figure['alt'] ?? null,
            ]),
            'shape' => FigureSpec::reconcileSideLabels(FigureSpec::clean([
                'kind' => 'shape',
                'shape' => $figure['shape']['shape'] ?? null,
                'dims' => array_filter((array) ($figure['shape']['dims'] ?? []), fn ($v) => is_numeric($v) && $v > 0),
                'vertices' => $figure['shape']['vertices'] ?? [],
                'sides' => $figure['shape']['sides'] ?? [],
                'angles' => $figure['shape']['angles'] ?? [],
                'show' => array_filter((array) ($figure['shape']['show'] ?? []), fn ($v) => $v === true),
                'alt' => $figure['alt'] ?? null,
            ])),
            // Found later, by the generation job (FigurePictures::find).
            'image' => trim((string) ($figure['image_query'] ?? '')) !== ''
                ? ['kind' => 'image_query', 'query' => mb_substr(trim((string) $figure['image_query']), 0, 240), 'alt' => mb_substr((string) ($figure['alt'] ?? ''), 0, 200)]
                : null,
            default => null,
        };
    }

    /**
     * A stored stats figure in the model's flat shape (FIGURE_SCHEMA "stats");
     * every field present, unused ones empty.
     *
     * @return array<string, mixed>
     */
    private static function statsForModel(?array $f): array
    {
        $f ??= [];

        return [
            'plot' => $f['plot'] ?? 'none',
            'data' => $f['data'] ?? [],
            'groups' => array_map(fn ($g) => ['label' => $g['label'] ?? '', 'data' => $g['data']], $f['groups'] ?? []),
            'class_from' => $f['freq']['from'] ?? 0,
            'class_width' => $f['freq']['width'] ?? 0,
            'class_counts' => $f['freq']['counts'] ?? [],
            'cats' => $f['cats'] ?? [],
            'points' => array_map(fn ($p) => ['x' => $p[0], 'y' => $p[1]], $f['xy'] ?? []),
            'dist' => $f['dist'] ?? 'none',
            'mu' => $f['params']['mu'] ?? 0,
            'sigma' => $f['params']['sigma'] ?? 0,
            'z_axis' => ($f['axis'] ?? null) === 'z',
            'shape' => $f['params']['shape'] ?? 'none',
            'skew_strength' => $f['params']['strength'] ?? 'none',
            'marks_at' => array_map(fn ($k, $v) => ['mark' => $k, 'value' => $v], array_keys($f['params']['at'] ?? []), array_values($f['params']['at'] ?? [])),
            'shade' => $f['shade']['mode'] ?? 'none',
            'shade_a' => $f['shade']['a'] ?? 0,
            'shade_b' => $f['shade']['b'] ?? 0,
            'shade_k' => $f['shade']['k'] ?? [],
            'dist_params' => array_map(fn ($k) => $f['params'][$k] ?? 0, array_combine(
                ['n', 'p', 'lambda', 'df', 'df2', 'a', 'b', 'N', 'K', 'r', 'alpha', 'beta', 'level'],
                ['n', 'p', 'lambda', 'df', 'df2', 'a', 'b', 'N', 'K', 'r', 'alpha', 'beta', 'level'],
            )),
            'cumulative' => ! empty($f['cumulative']),
            'normal_overlay' => in_array('normal', array_column($f['overlay'] ?? [], 'dist'), true),
            'show' => array_keys($f['show'] ?? []),
        ];
    }

    /** The model's flat "stats" as the stored figure, cleaned (FigureSpec::stats). */
    private static function statsFrom(array $figure): ?array
    {
        $s = is_array($figure['stats'] ?? null) ? $figure['stats'] : [];
        $shade = ($s['shade'] ?? 'none') !== 'none' ? ['mode' => $s['shade'], 'a' => $s['shade_a'] ?? null, 'b' => $s['shade_b'] ?? null, 'k' => $s['shade_k'] ?? []] : null;
        // Unused parameters come as 0: only the ones a distribution has, and never a 0 level.
        $dp = array_filter((array) ($s['dist_params'] ?? []), fn ($v) => is_numeric($v) && $v != 0);

        return FigureSpec::clean([
            'kind' => 'stats',
            'plot' => $s['plot'] ?? null,
            'data' => $s['data'] ?? [],
            'groups' => $s['groups'] ?? [],
            'freq' => ($s['class_width'] ?? 0) > 0 && ! empty($s['class_counts']) ? ['from' => $s['class_from'] ?? 0, 'width' => $s['class_width'], 'counts' => $s['class_counts']] : null,
            'cats' => $s['cats'] ?? [],
            'xy' => array_map(fn ($p) => is_array($p) ? [$p['x'] ?? null, $p['y'] ?? null] : null, (array) ($s['points'] ?? [])),
            'dist' => ($s['dist'] ?? 'none') === 'none' ? null : $s['dist'],
            'params' => [
                'mu' => $s['mu'] ?? null, 'sigma' => $s['sigma'] ?? null, 'shape' => ($s['shape'] ?? 'none') === 'none' ? null : $s['shape'],
                'strength' => ($s['skew_strength'] ?? 'none') === 'none' ? null : $s['skew_strength'],
                'at' => array_column(array_filter((array) ($s['marks_at'] ?? []), 'is_array'), 'value', 'mark'),
            ] + $dp,
            'cumulative' => ! empty($s['cumulative']),
            'overlay' => ! empty($s['normal_overlay']) ? [['dist' => 'normal']] : [],
            'axis' => ! empty($s['z_axis']) ? 'z' : null,
            'shade' => $shade,
            'show' => array_values(array_filter((array) ($s['show'] ?? []), 'is_string')),
            'xlabel' => $figure['xlabel'] ?? null,
            'ylabel' => $figure['ylabel'] ?? null,
            // The model's own words for a data plot may name numbers the data does
            // not give ("Q3 is 20" over data whose Q3 is 22); the drawing says them.
            'alt' => ($s['plot'] ?? null) !== 'dist' && preg_match('/\d/', (string) ($figure['alt'] ?? '')) ? null : ($figure['alt'] ?? null),
        ]);
    }

    /**
     * The model's map, stored: its area and places by name, matched to the
     * map data's ids (MapUnits); a place it cannot match is left out.
     *
     * @return array<string, mixed>|null
     */
    private static function mapFrom(array $figure): ?array
    {
        $m = is_array($figure['map'] ?? null) ? $figure['map'] : [];
        $area = is_string($m['area'] ?? null) ? MapUnits::findArea(trim($m['area'])) : null;
        if ($area === null) {
            return null;
        }
        $detail = MapUnits::detail($area, $m['detail'] ?? null);
        $place = fn ($name) => is_string($name) ? MapUnits::find(trim($name), $area, $detail) : null;

        return FigureSpec::clean([
            'kind' => 'map',
            'area' => $area,
            'detail' => $detail,
            'style' => $m['style'] ?? null,
            'names' => ($m['names'] ?? false) === true,
            'fills' => array_map(fn ($h) => is_array($h) ? ['id' => $place($h['place'] ?? null), 'fill' => $h['color'] ?? null] : null, (array) ($m['highlight'] ?? [])),
            'numbered' => array_map(fn ($n) => is_array($n) ? ['id' => $place($n['place'] ?? null), 'n' => $n['n'] ?? null] : null, (array) ($m['numbered'] ?? [])),
            'markers' => array_map(fn ($k) => is_array($k) ? ['lon' => $k['lon'] ?? null, 'lat' => $k['lat'] ?? null, 'label' => $k['label'] ?? null, 'kind' => $k['kind'] ?? null] : null, (array) ($m['markers'] ?? [])),
            'capitals' => $m['capitals'] ?? null,
            'rivers' => ($m['rivers'] ?? false) === true,
            'lakes' => ($m['lakes'] ?? false) === true,
            'borders' => ($m['borders'] ?? true) === false ? false : null,
            'lang' => $m['lang'] ?? null,
            'alt' => $figure['alt'] ?? null,
        ]);
    }

    /**
     * The model's circuit, stored. A "meter" it labels A is an ammeter it
     * meant in series; a voltmeter labelled V needs no label.
     *
     * @return array<string, mixed>|null
     */
    private static function circuitFrom(array $figure): ?array
    {
        $main = (array) ($figure['circuit']['main'] ?? []);
        $meters = [];
        foreach ((array) ($figure['circuit']['meters'] ?? []) as $m) {
            $label = is_array($m) ? trim((string) ($m['label'] ?? '')) : '';
            if ($label === 'A') {
                $main[] = ['type' => 'ammeter', 'label' => ''];
            } elseif (is_array($m)) {
                $meters[] = ['across' => $m['across'] ?? '', 'label' => $label === 'V' ? '' : $label];
            }
        }

        return FigureSpec::clean([
            'kind' => 'circuit',
            'main' => $main,
            'branches' => array_map(fn ($b) => is_array($b) ? ($b['parts'] ?? []) : [], (array) ($figure['circuit']['branches'] ?? [])),
            'meters' => $meters,
            'alt' => $figure['alt'] ?? null,
        ]);
    }

    /**
     * The new order of a question's options — and, when it has them, its
     * option figures moved the same way, matched by the option they belong
     * to. Returns the options; the figures are updated in place.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     * @return list<string>
     */
    private static function carryFigures(array &$question, array $before, array $after): array
    {
        if (! empty($question['option_figures'])) {
            $taken = [];
            $question['option_figures'] = array_map(function (string $o) use ($before, $question, &$taken) {
                foreach ($before as $bi => $b) {
                    if ($b === $o && ! isset($taken[$bi])) {
                        $taken[$bi] = true;

                        return $question['option_figures'][$bi] ?? null;
                    }
                }

                return null;
            }, $after);
        }

        return $after;
    }

    /**
     * The options in their printed order when they are one of the fixed
     * choice sets standardized exams use, else null. Matched loosely (case,
     * a trailing full stop), returned as the model wrote them.
     *
     * @param  list<mixed>  $options
     * @return list<string>|null
     */
    private static function fixedOrder(array $options): ?array
    {
        $sets = [
            ['true', 'false', 'not given'],
            ['yes', 'no', 'not given'],
            ['quantity a is greater', 'quantity b is greater', 'the two quantities are equal', 'the relationship cannot be determined from the information given'],
        ];
        $norm = fn ($o) => is_string($o) ? rtrim(mb_strtolower(trim(strip_tags($o))), '.') : '';
        $byKey = [];
        foreach ($options as $o) {
            $byKey[$norm($o)] = $o;
        }

        foreach ($sets as $set) {
            if (count($options) === count($set) && count($byKey) === count($set) && array_diff($set, array_keys($byKey)) === []) {
                return array_map(fn ($key) => $byKey[$key], $set);
            }
        }

        return null;
    }

    /**
     * Where each multiple-choice answer goes: dealt evenly over the letters
     * within the exam, in random order, the way a careful teacher lays out a
     * test. Models put the right option first far more often than not — one
     * exam had it as A in all 36 questions, which a teacher spotted at once —
     * and a coin toss per question still bunches (five A's out of nine).
     * "All/none of the above" stays last, where it reads.
     *
     * @param  list<array<string, mixed>>  $questions  each with type, options, answer
     * @return list<array<string, mixed>>
     */
    public static function dealAnswerPositions(array $questions): array
    {
        $isCatchAll = fn ($o) => is_string($o) && preg_match(
            '/^\s*(hamısı|heç biri|yuxarıdakıların hamısı|all of the above|none of the above|все (перечисленные|ответы)|ни один)/iu',
            strip_tags($o),
        ) === 1;

        $mcq = array_keys(array_filter(
            $questions,
            fn ($q) => ($q['type'] ?? '') === 'mcq' && is_array($q['options'] ?? null) && count($q['options']) >= 2,
        ));

        // Choices an exam always prints in one order (IELTS True / False /
        // Not Given, GRE Quantity A / B / equal / cannot be determined) are
        // put in that order and left out of the dealing.
        $mcq = array_values(array_filter($mcq, function ($k) use (&$questions) {
            $fixed = self::fixedOrder($questions[$k]['options']);
            if ($fixed !== null) {
                $questions[$k]['options'] = self::carryFigures($questions[$k], $questions[$k]['options'], $fixed);
            }

            return $fixed === null;
        }));

        // Whole rounds of A–D (A–E when the exam's questions have five
        // choices, as DİM's do), plus a random few for the remainder: no
        // letter is the answer more than once more often than any other.
        $sizes = array_count_values(array_map(fn ($k) => count($questions[$k]['options']), $mcq));
        arsort($sizes);
        $width = max(4, min(5, (int) (array_key_first($sizes) ?? 4)));
        $slots = [];
        for ($r = 0; $r < intdiv(count($mcq), $width); $r++) {
            array_push($slots, ...range(0, $width - 1));
        }
        $extra = range(0, $width - 1);
        shuffle($extra);
        $slots = [...$slots, ...array_slice($extra, 0, count($mcq) % $width)];
        shuffle($slots);

        foreach ($mcq as $i => $k) {
            $options = $questions[$k]['options'];
            $answer = $questions[$k]['answer'] ?? null;
            $last = array_values(array_filter($options, $isCatchAll));
            $free = array_values(array_filter($options, fn ($o) => ! $isCatchAll($o)));

            if (! in_array($answer, $free, true)) {
                shuffle($free);
                $questions[$k]['options'] = self::carryFigures($questions[$k], $options, [...$free, ...$last]);

                continue;
            }

            $others = array_values(array_filter($free, fn ($o) => $o !== $answer));
            shuffle($others);
            array_splice($others, $slots[$i] % count($free), 0, [$answer]);
            $questions[$k]['options'] = self::carryFigures($questions[$k], $options, [...$others, ...$last]);
        }

        return $questions;
    }

    /**
     * @param  array<int, mixed>  $questions
     * @return array<int, array<string, mixed>>
     */
    /**
     * Options the model labelled itself ("B) Uşaqlar", "D) Həsən"): the app adds
     * its own letters and shuffles, so the page showed "A. B) Uşaqlar". Only when
     * EVERY option carries a label, each a different letter, are they removed —
     * one option that happens to begin "A) …" is content and stays. An answer
     * given as the label alone ("B") or labelled like its option follows along.
     *
     * @param  array<int, string>  $options
     * @return array{0: array<int, string>, 1: string}
     */
    public static function withoutOptionLetters(array $options, string $answer): array
    {
        $label = '/^\s*(<p>\s*)?\(?([A-FА-Е])\s*[).:]\s+/u';
        $letters = [];
        foreach ($options as $o) {
            if (! preg_match($label, $o, $m)) {
                return [$options, $answer];
            }
            $letters[] = mb_strtoupper($m[2]);
        }
        if (count(array_unique($letters)) !== count($letters)) {
            return [$options, $answer];
        }

        $stripped = array_map(fn (string $o) => preg_replace($label, '$1', $o, 1) ?? $o, $options);
        $byLetter = array_combine($letters, $stripped);

        $key = trim($answer);
        if (preg_match('/^\(?([A-FА-Е])\)?\.?$/u', $key, $m) && isset($byLetter[mb_strtoupper($m[1])])) {
            $answer = $byLetter[mb_strtoupper($m[1])];
        } elseif (($at = array_search($answer, $options, true)) !== false) {
            $answer = $stripped[$at];
        } else {
            $answer = preg_replace($label, '$1', $answer, 1) ?? $answer;
        }

        return [$stripped, $answer];
    }

    private function normalizeQuestions(array $questions): array
    {
        $validTypes = ['mcq', 'open', 'true_false', 'fill_blank', 'matching', 'ordering'];
        $normalized = [];

        foreach ($questions as $q) {
            if (! is_array($q) || empty($q['prompt'])) {
                continue;
            }

            $type = in_array($q['type'] ?? '', $validTypes, true) ? $q['type'] : 'open';

            // Maths the model left outside $…$ is put in it (BareMath), so no LaTeX source shows.
            $clean = fn ($v) => AzWords::fix(BareMath::wrap(CodeMarkup::asciiNames(CodeMarkup::unwrap((string) $v))));
            $cleanList = fn ($arr) => array_values(array_filter(
                array_map(fn ($o) => $clean(is_string($o) ? $o : ''), is_array($arr) ? $arr : []),
                fn ($o) => $o !== '',
            ));

            $options = $cleanList($q['options'] ?? []);
            // The figures, by slot; each option's kept in step with the options that survive cleaning.
            $slots = self::figureSlots($q);
            $optionFigures = [];
            foreach (is_array($q['options'] ?? null) ? array_values($q['options']) : [] as $oi => $o) {
                if ($clean(is_string($o) ? $o : '') !== '') {
                    $optionFigures[] = self::unlabelled($this->figureRead($slots['option_'.($oi + 1)] ?? null, 'option'));
                }
            }
            $answer = isset($q['answer']) ? $clean($q['answer']) : '';

            // Per-type shape validation — a malformed question is downgraded or
            // dropped rather than stored broken.
            switch ($type) {
                case 'mcq':
                    if (count($options) < 2) {
                        continue 2;
                    }
                    [$options, $answer] = self::withoutOptionLetters($options, $answer);
                    $options = array_map(self::wrapBareMath(...), $options);
                    $answer = self::wrapBareMath($answer);
                    if (! in_array($answer, $options, true)) {
                        $answer = $options[0];
                    }
                    break;
                case 'true_false':
                    if (count($options) !== 2) {
                        continue 2;
                    }
                    // "Yalan" is "a lie"; a test's False is "Yanlış".
                    $yanlis = fn (string $v) => mb_strtolower(trim($v)) === 'yalan' ? 'Yanlış' : $v;
                    $options = array_map($yanlis, $options);
                    $answer = $yanlis($answer);
                    if (! in_array($answer, $options, true)) {
                        $answer = $options[0];
                    }
                    break;
                case 'fill_blank':
                    // Typed by a student and compared as text: no code marks.
                    $answer = trim(str_replace('`', '', $answer));
                    if ($answer === '') {
                        continue 2;
                    }
                    $options = [];
                    break;
                case 'matching':
                    $pairs = [];
                    foreach ((array) ($q['pairs'] ?? []) as $p) {
                        $l = is_array($p) ? $clean($p['l'] ?? '') : '';
                        $r = is_array($p) ? $clean($p['r'] ?? '') : '';
                        if ($l !== '' && $r !== '') {
                            $pairs[] = ['l' => $l, 'r' => $r];
                        }
                    }
                    if (count($pairs) < 2) {
                        continue 2;
                    }
                    $options = $pairs;
                    $answer = '';
                    break;
                case 'ordering':
                    if (count($options) < 2) {
                        continue 2;
                    }
                    // The model writes the finished sequence into "answer" as well as
                    // splitting it into "options" — two renderings of one thing, so they
                    // can be read against each other. That check is the only handle there
                    // is on an ordering key: "the correct order" is a semantic property
                    // with nothing structural to test, unlike an mcq answer that must
                    // appear among its options. A model that reorders the parts while
                    // assembling them contradicts itself here, and the question is dropped
                    // rather than saved with a key that grades a right answer wrong.
                    if (! $this->optionsFollow($options, $answer)) {
                        continue 2;
                    }
                    $answer = '';
                    break;
                default: // open
                    $options = [];
            }

            $explanation = isset($q['explanation']) ? $clean($q['explanation']) : '';
            $passage = isset($q['passage']) ? trim($clean($q['passage'])) : '';

            $meta = array_filter([
                'bloom' => in_array($q['bloom'] ?? '', ['remember', 'understand', 'apply', 'analyze', 'evaluate', 'create'], true) ? $q['bloom'] : null,
                'difficulty' => in_array($q['difficulty'] ?? '', ['easy', 'medium', 'hard', 'olympiad'], true) ? $q['difficulty'] : null,
                'skill' => isset($q['skill']) && trim((string) $q['skill']) !== '' ? mb_substr(trim($clean($q['skill'])), 0, 100) : null,
                // A fraction not in lowest terms ("6/9") takes its simplest form ("2/3") as well.
                'accept' => $type === 'fill_blank' ? (array_values(array_unique([
                    ...array_map(fn ($a) => trim(str_replace('`', '', $a)), $cleanList($q['accept'] ?? [])),
                    ...BareMath::equivalentFractions($answer),
                ])) ?: null) : null,
            ], fn ($v) => $v !== null);

            $normalized[] = [
                'type' => $type,
                'prompt' => $clean($q['prompt']),
                'passage' => $passage !== '' ? $passage : null,
                'options' => $options,
                'answer' => $answer,
                'explanation' => $explanation !== '' ? $explanation : null,
                'meta' => $meta !== [] ? $meta : null,
                'points' => max(1, (int) ($q['points'] ?? 1)),
                'figure' => $this->figureRead($slots['question'] ?? null, 'question'),
                // Figures as choices are all or none: a model giving two of four drew something else.
                'option_figures' => in_array($type, ['mcq', 'true_false'], true) && $options !== [] && count(array_filter($optionFigures)) === count($options)
                    ? $optionFigures
                    : null,
                'answer_figure' => $this->figureRead($slots['answer'] ?? null, 'answer'),
            ];
            $normalized[array_key_last($normalized)] = self::withMusicInput($normalized[array_key_last($normalized)], $q['music_input'] ?? null);
            $normalized[array_key_last($normalized)] = self::withVennInput($normalized[array_key_last($normalized)], $q['venn_key'] ?? []);
            $normalized[array_key_last($normalized)] = self::withDiagramMatch($normalized[array_key_last($normalized)]);
        }

        return array_map(self::renumberFigureChoices(...), self::dealAnswerPositions(array_map($this->withoutLoneShape(...), $normalized)));
    }

    /**
     * A question on a library diagram. A matching question becomes naming its
     * numbered parts (the pairs come from the figure, as when a teacher sets
     * it). And a diagram never names a part the question asks for: when its
     * names would show an answer, an option or a pair, it shows numbers.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private static function withDiagramMatch(array $q): array
    {
        $figure = $q['figure'] ?? null;
        if (($figure['kind'] ?? null) !== 'diagram') {
            return $q;
        }
        $lang = preg_match('/\p{Cyrillic}/u', (string) $q['prompt']) ? 'ru' : 'az';
        if (($figure['labels'] ?? 'numbers') === 'names') {
            $names = array_map(fn ($p) => mb_strtolower($p['r']), Diagrams::pairs($figure, $lang));
            $said = mb_strtolower(json_encode([$q['answer'] ?? '', $q['options'] ?? []], JSON_UNESCAPED_UNICODE));
            if (array_filter($names, fn ($n) => str_contains($said, $n)) !== []) {
                unset($figure['labels']);
                $q['figure'] = $figure;
            }
        }
        // "Which number shows the left atrium?": the model numbers the asked part first, so the answer
        // would always be 1. When neither the text nor the explanation names a number, the numbers are dealt again.
        $numbers = array_map(fn ($x) => $x['n'], $figure['numbered'] ?? []);
        // An ordering question ("the layers from top to bottom") would read its answer off numbers given in that
        // order: they are dealt again too.
        $asksNumber = $q['type'] === 'mcq' && preg_match('/^\d+$/', (string) $q['answer'])
            && array_filter((array) $q['options'], fn ($o) => ! preg_match('/^\d+$/', (string) $o)) === [];
        if (($asksNumber || $q['type'] === 'ordering') && count($numbers) >= 3 && ! preg_match('/\d/', strip_tags((string) $q['prompt'].' '.($q['explanation'] ?? '')))) {
            $dealt = $numbers;
            shuffle($dealt);
            $to = array_combine($numbers, $dealt);
            $figure['numbered'] = array_map(fn ($x) => ['part' => $x['part'], 'n' => $to[$x['n']]], $figure['numbered']);
            $q['figure'] = $figure;
            if ($asksNumber) {
                $q['answer'] = (string) ($to[(int) $q['answer']] ?? $q['answer']);
            }
        }
        // Only a matching that pairs the numbers with names ("1" – "Aorta") is that; parts with their functions stay as written.
        $left = array_map(fn ($p) => is_array($p) ? trim(strip_tags((string) ($p['l'] ?? ''))) : '', (array) ($q['options'] ?? []));
        if ($q['type'] === 'matching' && array_filter($left, fn ($l) => ! preg_match('/^\d+$/', $l)) === []) {
            $pairs = Diagrams::pairs($figure, $lang);
            if ($pairs !== []) {
                $q['options'] = $pairs;
                $q['meta'] = ['diagram_match' => true] + ($q['meta'] ?? []);
            }
        }

        return $q;
    }

    /** The model's parts ([{part, items}]) as a map part => items. @return array<string, list<string>> */
    private static function partsFrom(mixed $parts): array
    {
        $out = [];
        foreach ((array) $parts as $p) {
            if (is_array($p) && is_string($p['part'] ?? null) && is_array($p['items'] ?? null)) {
                $out[$p['part']] = array_values(array_filter(array_map(fn ($i) => is_scalar($i) ? trim((string) $i) : '', $p['items'])));
            }
        }

        return array_filter($out);
    }

    /**
     * An open question on a Venn figure with a model answer part by part:
     * the student writes into the parts, and the model answer is worded from them.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private static function withVennInput(array $q, mixed $key): array
    {
        $figure = $q['figure'] ?? null;
        $parts = self::partsFrom($key);
        if ($q['type'] !== 'open' || ($figure['kind'] ?? null) !== 'venn' || $parts === []) {
            return $q;
        }
        $parts = VennMath::parse($parts, $figure);
        if ($parts === []) {
            return $q;
        }
        $q['meta'] = ['venn_input' => true, 'venn_key' => $parts] + ($q['meta'] ?? []);
        $q['answer'] = VennMath::text($figure, $parts, preg_match('/\p{Cyrillic}/u', (string) $q['prompt']) ? 'ru' : 'az', true);

        return $q;
    }

    /**
     * A fill-in the student answers in notes: kept only on a music figure of
     * that view and with a key that reads as notes, written the standard way.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private static function withMusicInput(array $q, mixed $input): array
    {
        $figure = $q['figure'] ?? null;
        if ($q['type'] !== 'fill_blank' || ! in_array($input, MusicMath::INPUTS, true) || ($figure['kind'] ?? null) !== 'music' || ($figure['view'] ?? null) !== $input) {
            return $q;
        }
        $key = MusicMath::canonicalAnswer($input, (string) $q['answer']);
        if ($key === null) {
            return $q;
        }
        $q['answer'] = $key;
        $meta = $q['meta'] ?? [];
        unset($meta['accept']);
        $q['meta'] = ['music_input' => $input] + $meta;

        return $q;
    }

    /**
     * A distribution-shape figure draws one shape; on a matching or ordering
     * question about several shapes it would picture only one of them, so it
     * is left off.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private function withoutLoneShape(array $q): array
    {
        $f = $q['figure'] ?? null;
        if (in_array($q['type'], ['matching', 'ordering'], true) && ($f['kind'] ?? null) === 'stats' && ($f['dist'] ?? null) === 'skew') {
            $this->droppedFigures++;
            Log::info('figure: dropped while reading', ['slot' => 'question', 'kind' => 'stats', 'reason' => 'one shape on a '.$q['type'].' question']);
            $q['figure'] = null;
        }

        return $q;
    }

    /** Figures the model drew that could not be read or kept (logged with their kind), for the job's tally. */
    public int $droppedFigures = 0;

    /** figureFrom, saying so when a figure the model gave is thrown away. */
    private function figureRead(mixed $raw, string $slot): ?array
    {
        $figure = self::figureFrom($raw);
        $kind = is_array($raw) ? (string) ($raw['kind'] ?? 'none') : 'none';
        if ($figure === null && $kind !== 'none' && $kind !== '') {
            $this->droppedFigures++;
            Log::info('figure: dropped while reading', ['slot' => $slot, 'kind' => $kind, 'reason' => $kind === 'shape' ? 'unreadable, or side labels contradict the drawing' : 'unreadable']
                + (is_array($raw[$kind] ?? null) ? ['given' => mb_substr((string) json_encode($raw[$kind], JSON_UNESCAPED_UNICODE), 0, 400)] : []));
        }

        return $figure;
    }

    /**
     * Choices that are figures carry neutral captions ("I", "II"…); after the
     * shuffle they would read "A. IV, B. I". Numbered again in their new
     * order, with the answer following its choice.
     */
    private static function renumberFigureChoices(array $q): array
    {
        $roman = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII'];
        $options = $q['options'] ?? [];
        if (empty($q['option_figures']) || $options === [] || array_diff($options, $roman) !== []) {
            return $q;
        }
        $at = array_search($q['answer'], $options, true);
        $q['options'] = array_slice($roman, 0, count($options));
        if ($at !== false) {
            $q['answer'] = $q['options'][$at];
        }

        return $q;
    }
}
