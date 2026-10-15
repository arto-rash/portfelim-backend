<?php

namespace App\Support;

/**
 * The 118 elements as the backend needs them (generated from the frontend's
 * lib/figures/elements.ts, where they are drawn): symbols, standard atomic
 * weights (the longest-lived isotope's mass number when none is stable), the
 * period and group, and names — enough to read "Cl" as 17 and to work out
 * molar masses the way school books do.
 */
final class Elements
{
    public const SYMBOLS = ['H', 'He', 'Li', 'Be', 'B', 'C', 'N', 'O', 'F', 'Ne', 'Na', 'Mg', 'Al', 'Si', 'P', 'S', 'Cl', 'Ar', 'K', 'Ca', 'Sc', 'Ti', 'V', 'Cr', 'Mn', 'Fe', 'Co', 'Ni', 'Cu', 'Zn', 'Ga', 'Ge', 'As', 'Se', 'Br', 'Kr', 'Rb', 'Sr', 'Y', 'Zr', 'Nb', 'Mo', 'Tc', 'Ru', 'Rh', 'Pd', 'Ag', 'Cd', 'In', 'Sn', 'Sb', 'Te', 'I', 'Xe', 'Cs', 'Ba', 'La', 'Ce', 'Pr', 'Nd', 'Pm', 'Sm', 'Eu', 'Gd', 'Tb', 'Dy', 'Ho', 'Er', 'Tm', 'Yb', 'Lu', 'Hf', 'Ta', 'W', 'Re', 'Os', 'Ir', 'Pt', 'Au', 'Hg', 'Tl', 'Pb', 'Bi', 'Po', 'At', 'Rn', 'Fr', 'Ra', 'Ac', 'Th', 'Pa', 'U', 'Np', 'Pu', 'Am', 'Cm', 'Bk', 'Cf', 'Es', 'Fm', 'Md', 'No', 'Lr', 'Rf', 'Db', 'Sg', 'Bh', 'Hs', 'Mt', 'Ds', 'Rg', 'Cn', 'Nh', 'Fl', 'Mc', 'Lv', 'Ts', 'Og'];

    public const MASSES = [1.008, 4.003, 6.94, 9.012, 10.81, 12.011, 14.007, 15.999, 18.998, 20.18, 22.99, 24.305, 26.982, 28.085, 30.974, 32.06, 35.45, 39.95, 39.098, 40.078, 44.956, 47.867, 50.942, 51.996, 54.938, 55.845, 58.933, 58.693, 63.546, 65.38, 69.723, 72.63, 74.922, 78.971, 79.904, 83.798, 85.468, 87.62, 88.906, 91.224, 92.906, 95.95, 98, 101.07, 102.906, 106.42, 107.868, 112.414, 114.818, 118.71, 121.76, 127.6, 126.904, 131.293, 132.905, 137.327, 138.905, 140.116, 140.908, 144.242, 145, 150.36, 151.964, 157.25, 158.925, 162.5, 164.93, 167.259, 168.934, 173.045, 174.967, 178.49, 180.948, 183.84, 186.207, 190.23, 192.217, 195.084, 196.967, 200.592, 204.38, 207.2, 208.98, 209, 210, 222, 223, 226, 227, 232.038, 231.036, 238.029, 237, 244, 243, 247, 247, 251, 252, 257, 258, 259, 266, 267, 268, 269, 270, 269, 278, 281, 282, 285, 286, 289, 290, 293, 294, 294];

    private const STABLE = [true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, false, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, false, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, false, false, false, false, false, false, true, true, true, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false];

    private const PERIODS = [1, 1, 2, 2, 2, 2, 2, 2, 2, 2, 3, 3, 3, 3, 3, 3, 3, 3, 4, 4, 4, 4, 4, 4, 4, 4, 4, 4, 4, 4, 4, 4, 4, 4, 4, 4, 5, 5, 5, 5, 5, 5, 5, 5, 5, 5, 5, 5, 5, 5, 5, 5, 5, 5, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 6, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7];

    private const GROUPS = [1, 18, 1, 2, 13, 14, 15, 16, 17, 18, 1, 2, 13, 14, 15, 16, 17, 18, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 1, 2, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 1, 2, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18];

    /** Names in lower case, "az|ru|en". */
    private const NAMES = ['hidrogen|водород|hydrogen', 'helium|гелий|helium', 'litium|литий|lithium', 'berillium|бериллий|beryllium', 'bor|бор|boron', 'karbon|углерод|carbon', 'azot|азот|nitrogen', 'oksigen|кислород|oxygen', 'flüor|фтор|fluorine', 'neon|неон|neon', 'natrium|натрий|sodium', 'maqnezium|магний|magnesium', 'alüminium|алюминий|aluminium', 'silisium|кремний|silicon', 'fosfor|фосфор|phosphorus', 'kükürd|сера|sulfur', 'xlor|хлор|chlorine', 'arqon|аргон|argon', 'kalium|калий|potassium', 'kalsium|кальций|calcium', 'skandium|скандий|scandium', 'titan|титан|titanium', 'vanadium|ванадий|vanadium', 'xrom|хром|chromium', 'manqan|марганец|manganese', 'dəmir|железо|iron', 'kobalt|кобальт|cobalt', 'nikel|никель|nickel', 'mis|медь|copper', 'sink|цинк|zinc', 'qallium|галлий|gallium', 'germanium|германий|germanium', 'arsen|мышьяк|arsenic', 'selen|селен|selenium', 'brom|бром|bromine', 'kripton|криптон|krypton', 'rubidium|рубидий|rubidium', 'stronsium|стронций|strontium', 'i̇ttrium|иттрий|yttrium', 'sirkonium|цирконий|zirconium', 'niobium|ниобий|niobium', 'molibden|молибден|molybdenum', 'texnesium|технеций|technetium', 'rutenium|рутений|ruthenium', 'rodium|родий|rhodium', 'palladium|палладий|palladium', 'gümüş|серебро|silver', 'kadmium|кадмий|cadmium', 'i̇ndium|индий|indium', 'qalay|олово|tin', 'sürmə|сурьма|antimony', 'tellur|теллур|tellurium', 'yod|иод|iodine', 'ksenon|ксенон|xenon', 'sezium|цезий|caesium', 'barium|барий|barium', 'lantan|лантан|lanthanum', 'serium|церий|cerium', 'prazeodim|празеодим|praseodymium', 'neodim|неодим|neodymium', 'prometium|прометий|promethium', 'samarium|самарий|samarium', 'avropium|европий|europium', 'qadolinium|гадолиний|gadolinium', 'terbium|тербий|terbium', 'disprozium|диспрозий|dysprosium', 'holmium|гольмий|holmium', 'erbium|эрбий|erbium', 'tulium|тулий|thulium', 'i̇tterbium|иттербий|ytterbium', 'lütesium|лютеций|lutetium', 'hafnium|гафний|hafnium', 'tantal|тантал|tantalum', 'volfram|вольфрам|tungsten', 'renium|рений|rhenium', 'osmium|осмий|osmium', 'i̇ridium|иридий|iridium', 'platin|платина|platinum', 'qızıl|золото|gold', 'civə|ртуть|mercury', 'tallium|таллий|thallium', 'qurğuşun|свинец|lead', 'bismut|висмут|bismuth', 'polonium|полоний|polonium', 'astat|астат|astatine', 'radon|радон|radon', 'fransium|франций|francium', 'radium|радий|radium', 'aktinium|актиний|actinium', 'torium|торий|thorium', 'protaktinium|протактиний|protactinium', 'uran|уран|uranium', 'neptunium|нептуний|neptunium', 'plutonium|плутоний|plutonium', 'amerisium|америций|americium', 'kürium|кюрий|curium', 'berklium|берклий|berkelium', 'kalifornium|калифорний|californium', 'eynşteynium|эйнштейний|einsteinium', 'fermium|фермий|fermium', 'mendelevium|менделевий|mendelevium', 'nobelium|нобелий|nobelium', 'lourensium|лоуренсий|lawrencium', 'rezerfordium|резерфордий|rutherfordium', 'dubnium|дубний|dubnium', 'seaborqium|сиборгий|seaborgium', 'borium|борий|bohrium', 'hassium|хассий|hassium', 'meytnerium|мейтнерий|meitnerium', 'darmştadtium|дармштадтий|darmstadtium', 'rentgenium|рентгений|roentgenium', 'kopernisium|коперниций|copernicium', 'nihonium|нихоний|nihonium', 'flerovium|флеровий|flerovium', 'moskovium|московий|moscovium', 'livermorium|ливерморий|livermorium', 'tennessin|теннессин|tennessine', 'oqanesson|оганесон|oganesson'];

    /** The symbol of an element (1–118), or null. */
    public static function symbol(int $z): ?string
    {
        return self::SYMBOLS[$z - 1] ?? null;
    }

    /** The atomic number of a symbol ("Cl" → 17; case as written in the table), or null. */
    public static function z(string $symbol): ?int
    {
        $i = array_search(trim($symbol), self::SYMBOLS, true);

        return $i === false ? null : $i + 1;
    }

    /** The atomic number of an element named in az, ru or en ("xlor", "хлор", "chlorine"; case endings allowed), or null. */
    public static function byName(string $word): ?int
    {
        $w = mb_strtolower(trim($word));
        foreach (self::NAMES as $i => $names) {
            foreach (explode('|', $names) as $name) {
                // Longer names by their stem ("железо" → "желез…": железа, железом); short ones whole ("bor" is not "boru").
                $stem = mb_strlen($name) >= 6 ? mb_substr($name, 0, -1) : $name;
                if ($w === $name || (mb_strlen($stem) >= 4 && str_starts_with($w, $stem))) {
                    return $i + 1;
                }
            }
        }

        return null;
    }

    /**
     * The relative atomic mass as school books use it: whole numbers, chlorine
     * 35.5 (frontend schoolMass); null for an element with no stable isotope.
     */
    public static function schoolMass(int $z): ?float
    {
        if (! (self::STABLE[$z - 1] ?? false)) {
            return null;
        }

        return $z === 17 ? 35.5 : (float) round(self::MASSES[$z - 1]);
    }

    /** @return array{period: int, group: int}|null where an element stands in the table (lanthanides and actinides: group 3) */
    public static function place(int $z): ?array
    {
        return isset(self::PERIODS[$z - 1]) ? ['period' => self::PERIODS[$z - 1], 'group' => self::GROUPS[$z - 1]] : null;
    }
}
