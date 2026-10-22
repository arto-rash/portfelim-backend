<?php

namespace App\Support;

use App\Services\ExamRequestInterpreter;

/**
 * Whether a test is about things that are drawn, and how many of its
 * questions should show their figure: a geometry test like a textbook one
 * (most questions), graphs and physics a few, fractions in the early
 * grades a couple (never forced), algebra, history or language none at all. The share is a target with a ceiling: never
 * every question, never definitions or facts.
 *
 * Plain word stems in Azerbaijani, Russian and English, matched on folded
 * text (ə → e, ş → s…), so "Üçbucağın sahəsi" and "ucbucaq" both count.
 */
final class FigureIntent
{
    public const NONE = ['kind' => 'none', 'share' => 0.0];

    /** Folded stems per kind; matched at the start of a word unless noted. */
    private const TERMS = [
        'geometry' => '/(*UCP)bucaq|bucag|\bparaleloqram|\bromb|\btrapes|\bcevre|\bdaire(?!vi)|\bhundurluy|\bhundurluk|\bmedian(?=\w* (ucbucag|ucbucaq|cekil|uzunlug))|\btenbolen|\bpifaqor|\boxsarliq|\boxsar ucbucaq|\bvatar|\btoxunan|\bdiaqonal|\bperpendikulyar|\bmerkezi bucaq|\bkvadrat(in|i|a|da)? (sahe|perimetr|teref|diaqonal)|\bduzbucaqli'
            .'|треугольн|четырехугольн|четырёхугольн|окружност|\bкруг(?!ов)|\bугол|\bугл[аыу]|трапеци|параллелограм|\bромб|многоугольн|пифагор|биссектрис|медиан(?=\w* треуг)|высот[аы] треуг|хорд|касательн'
            .'|\btriangl|\bcircle|\bangle|\bpolygon|\bquadrilateral|\btrapezoid|\bparallelogram|\brhombus|\bpythagor|\bchord|\btangent|\bbisector|\bgeometr|\bhendese/u',
        'solids' => '/(*UCP)\bprizma|\bpiramida|\bkub(?!\s*kok|\s*koku|\s*tenlik)|\bsilindr|\bkonus|\bkure|\bparalelepiped|\bfirlanma cism|\bkesik konus|\bcoxuzlu'
            .'|призм|пирамид|\bкуб(?!ическ)|цилиндр|\bконус|\bшар(?!ик)|\bсфер|параллелепипед|многогранник'
            .'|\bprism|\bpyramid|\bcube\b|\bcuboid|\bcylind|\bcone\b|\bsphere|\bpolyhedr/u',
        'graphs' => '/(*UCP)qrafik|\bfunksiya|\bparabola|\bhiperbola|\bkvadratik funksiya|\bxetti funksiya|\btorem.*(qrafik|toxunan)|\binteqral.*sahe'
            .'|график|функци|парабол|гипербол'
            .'|\bgraph|\bfunction|\bparabola|\bhyperbola|\bslope|\bplot/u',
        'physics' => '/(*UCP)\bquvve|\bnyuton|\bmaili mustevi|\belektrik dovre|\bdovre|\bmuqavimet|\blinza|\bguzgu|\bsurtunme|\bmexaniki hereket|\bsuret qrafik|\bomks|\bkondensator|\bseri birles|\bparalel birles|\bisig|\bsinma|\btransformator|\blorens|\bkalorimetr|\bkonveksiya|\bvektor|\bevezleyici|\bolcu cihaz|\bbolgu qiymet|\bdinamometr|\btermometr|\brezerford|\btomson|\breqs|\breqqas|\bnuve|\bradioaktiv|\bimpuls|\btoqqusma|\bcevre uzre|\bmerkezegaci|\barximed|\bmenzurka|\bizotermik|\bizobarik|\bizoxorik|\bqaz qanun|\bkulon|\belektrik sahe|\btezyiq|\bhidravlik|\bbirlesmis qab|\benerji|\bkinetik|\bpotensial enerji|\bmaqnit|\bsargac|\bcereyan|\bom qanun|\bdalga|\breqs|\btezlik|\bamplitud|\berime|\bqaynama|\bqizma qrafik|\bsoyuma qrafik|\baqreqat hal|\bkristallas|\bkondensasiya|\bprizma|\btam daxili|\bkinemati|\batil(an|mis|ir|dig)|\bucus|\btecil|\byerdeyism|\bhereket qrafik|\bserbest dusme|\bling\b|\blingi|\bquvve qolu|\bqollar|\bmoment|\bblok|\bpolispast|\byay(in|i|a|da|lar)?\b|\bhuk\b|\bhuk qanun|\bsertlik|\belastiklik qanun|\btarazliq'
            .'|\bсил[аыу]\b|ньютон|наклонн|электрическ(ая|ой) цеп|\bцеп[иь]|сопротивлен|\bлинз|зеркал|рычаг|трени|конденсатор|\bволн|колебани|плавлени|кипени|кристаллизац|конденсац|агрегатн\w* состоян|призм|полное внутреннее|кинемат|брош|брос|пол[её]т|ускорен|перемещени|свободн\w* паден|\bблок|полиспаст|пружин|\bгук|жесткост|жёсткост|момент сил|\bплеч'
            .'|\bforce|\bnewton|\binclin|\bcircuit|\bresist|\blens|\bmirror|\blever|\bfriction|\bfree.body|\bwave|\boscillat|\bmelting|\bboiling|\bstates of matter|\bprism|\btotal internal|\bkinematic|\bprojectile|\bthrown|\bacceleration|\bvelocity|\bdisplacement|\bfree fall|\bpulley|\bspring|\bhooke|\bstiffness|\bmoment/u',
        // Data and its measures, data displays, distributions: the stats figures.
        // "Median" alone is statistics; a triangle's median is geometry by "bucaq".
        'statistics' => '/(*UCP)\bstatistik|\bededi orta|\borta qiymet|\bmedian|\bmoda(si|ni|sini)?\b|\bkvartil|\bhistoqram|\bqutu.?qulp|\byarpaq.?govde|\bdairevi diaqram|\bsepelenme|\bpaylanma|\bstandart meyl|\bdispersiya|\btezlik|\bvariasiya sira|\bbinom|\bpuasson|\bstyudent|\bxi.?kvadrat|\bkritik qiymet|\beksponensial|\behtimal paylanma|\briyazi gozlenti|\bhendesi paylanma'
            .'|статисти|среднее арифмет|медиан[аыу]? (и|ряда|набора)|\bмод[аыу]\b|квартил|гистограм|ящик с усами|распределени|стандартн\w* отклонен|дисперси|\bчастот|полигон|биномиал|пуассон|стьюдент|хи.?квадрат|критическ\w* значени|экспоненциал|математическ\w* ожидани'
            .'|\bstatistic|\bmean\b|\bmedian\b|\bmode\b|\bquartile|\bhistogram|\bbox.?plot|\bstem.and.leaf|\bpie chart|\bscatter|\bdistribution|\bstandard deviation|\bvariance|\bfrequenc|\bbinomial|\bpoisson|\bstudent|\bchi.?square|\bcritical value|\bexponential distribution|\bexpected value/u',
        'map' => '/(*UCP)\bmaterik|\bokean|\bolke|\bcay(lar|i)?\b|\brelyef|\biqlim qursag|\bxerite|\bdag silsile|\bovalig|\byayla|\biqtisadi rayon'
            .'|материк|океан|рельеф|климатическ|\bкарт[аеуы]|\bрек[аиу]\b|горн|равнин'
            .'|\bcontinent|\bocean|\brelief|\bclimate zone|\bmap\b|\bmountain|\briver/u',
        // Sets in maths: drawn as a Venn diagram with counts in its parts.
        'venn' => '/(*UCP)\bcoxluq|\bkesisme(si|sini)?\b|\bbirlesme(si|sini)?\b|\bvenn|\bмножеств|\bпересечени|\bобъединени|\bвенн|\bsets?\b|\bintersection|\bunion\b/u',
        // The sky and the solar system, the Moon, the Earth's motions: the astronomy drawings (ASTRO_TOPICS).
        'astronomy' => '/(*UCP)\bplanet|\bgunes sistem|\byupiter|\bneptun|\bfaza|\btutulma|\baypara|\bfesil|\bgece.?gunduz|\bsaat qursag|\bqursaq vaxt|\bgundonum|\bburc|\bulduz|\bqutb ulduz|\bsema sfer|\bkulminasiya|\bkepler|\borbit|\bperihel|\bafel'
            .'|планет|солнечн\w* систем|фаз[аы] луны|затмени|времена года|часов\w* пояс|поясн\w* врем|солнцестояни|равноденстви|созвезди|звёзд|звезд|небесн\w* сфер|кульминац|кеплер|орбит|перигел|афели'
            .'|\bsolar system|\bmoon.s phase|\beclipse|\bseasons?\b|\btime zone|\bsolstice|\bequinox|\bconstellation|\bpolaris|\bcelestial|\bculminat|\bperihelion|\baphelion/u',
        // Notes, the stave, keys, intervals, chords, the piano and the guitar. Only looked for in a music
        // test (area "music"), so "not", "key" or "rest" elsewhere never draw a stave.
        'music' => '/(*UCP)\bnot(\w{1,7})?\b|\bnota|\bnot yazis|\bnot xett|\bacar|\binterval|\bakkord|\btonalliq|\bolcu\b|\bxana olcu|\bpauza|\bdiyez|\bbemol|\bbekar|\bqamma|\bmajor|\bminor|\buscses|\bfortepiano|\bpiano|\bklavis|\bdiller(i|e)?\b|\bgitara|\blad(lar|i|da)?\b|\bsolfec|\btakt|\bmugam|\bsur\b|\bsegah|\bbayati|\bcahargah'
            .'|\bнот|\bключ|интервал|аккорд|тональност|\bразмер|\bпауз|\bдиез|\bбемол|\bбекар|\bгамм|мажор|минор|трезвучи|фортепиано|клавиш|гитар|\bлад|\bтакт|сольфедж'
            .'|\bnotes?\b|\bclef|\binterval|\bchord|\bkey signature|\btime signature|\brests?\b|\bsharps?\b|\bflats?\b|\bscales?\b|\bmajor\b|\bminor\b|\btriad|\bpiano|\bkeyboard|\bguitar|\bfrets?\b|\bstaff|\bstave|\bbars?\b|\bmeasures?\b/u',
    ];

    private const SHARE = ['astronomy' => 0.35, 'geometry' => 0.7, 'solids' => 0.6, 'graphs' => 0.4, 'statistics' => 0.5, 'physics' => 0.4, 'map' => 0.3, 'fractions' => 0.2, 'music' => 0.6, 'venn' => 0.3, 'biology' => 0.3, 'chemistry' => 0.3];

    /**
     * Fractions as the early grades teach them: a part of a whole, shown as a
     * shaded strip or circle. A few questions, never forced (no safety net);
     * from grade 7 on fractions are algebra, and text.
     */
    private const FRACTIONS = '/(*UCP)\bkesr|\bдроб|\bfraction/u';

    /** A question about a shape cut into equal parts, some shaded: drawn as such, never as a chart. */
    private const SHADED = '/(*UCP)\brengl|\bboyan|\bboyad|\bqaralan|\bstrixlen|\bberaber hisse|\bзакраш|\bзаштрих|\bокраш|\bравных част|\bshaded|\bshade\b|\bequal parts/u';

    /** A question that reads values off data: a chart fits it. */
    private const DATA = '/(*UCP)\bdiaqram|\bcedvel|\bsorgu|\bstatistik|\bmelumat|\bgostericis|\bnetice|\bolcul|\bmusahid|\bдиаграм|\bтаблиц|\bопрос|\bданн|\bстатисти|\bрезультат|\bизмерен|\bнаблюден|\bchart|\bdata\b|\bsurvey|\btable|\bstatistic|\bresult|\bmeasure/u';

    /**
     * A programming test: "funksiya", "dövr", "massiv" are code there, not
     * graphs. Matched on the folded subject, topic and instructions.
     */
    private const PROGRAMMING = '/(*UCP)\bpython|\bjava\b|\bjavascript|\bc\+\+|\bc#|\bsql\b|\bphp\b|\bhtml|\bexcel|\bscratch\b|\bkod(lar|u|un|la)?\b|\bproqram|\balqoritm|\binformatik|\bdef\b|\bкод\b|\bкода\b|\bпрограмм|\bалгоритм|\bмассив|\bинформатик|\bcode\b|\bcoding|\bprogramm|\balgorithm|\binformatics|\bcomputer science/u';

    /** The teacher asks for drawings, or a plotting library, in so many words. */
    private const ASKED = '/(*UCP)\bqrafik|\bsekil|\bfiqur|\bcizgi|\bdiaqram|\bграфик|\bрисун|\bчертеж|\bдиаграм|\bgraph|\bfigure|\bdrawing|\bplot|\bchart|\bmatplotlib|\bseaborn|\bplotly|\bturtle/u';

    /** Kinds a teacher's topic never has to be pushed to: a few figures where they fit, no safety net. */
    private const UNFORCED = ['fractions', 'venn', 'chemistry'];

    /**
     * Comparing two or three things — characters, cells, countries, eras: in
     * any subject, one or two open questions written into a Venn diagram.
     */
    private const COMPARE = '/(*UCP)\boxsar(liq|liqlar|liqlari|liglar)?\b|\boxsar ve ferql|\bortaq (ve ferql|cehet|xususiyyet)|\bferqli (ve oxsar|cehet)|\bferql(er|eri)?\b|\bmuqayise|\bvenn|сходств|различи|общее и различ|сравни|\bвенн|\bsimilarit|\bdifferences|\bcompare|\bin common/u';

    /** The teacher asked for none: "şəkilsiz", "без рисунков", "no figures". */
    private const REFUSED = '/(*UCP)\b(sekil|qrafik|fiqur|cizgi)siz|\b(sekil|qrafik|fiqur)\w* (olmasin|vermeyin|lazim deyil|istemirem)|без (рисун|чертеж|чертёж|график)|\bno (figure|drawing|picture|graph)s?\b|without (figure|drawing|picture|graph)s/u';

    /** A question that is a definition, a fact or a term — never drawn. */
    private const DEFINITION = '/(*UCP)\badlanir|\bnedir\b|\bnece adlan|\btarif|\bteorem(i|in)? (nece|hansi) (ifade|soylenir)|\bhansi fikir|\bhansi ifade (dogru|sehv)|\bdusturu (hansidir|nedir)|называется|\bчто такое|\bопределени|\bформулировк|\bwhat is (a|an|the) \w+\?|\bis called|\bdefin|\bwhich statement/u';

    /**
     * What kind of figures the test is about and the share of its questions
     * that should show one.
     *
     * @return array{kind: string, share: float}
     */
    public static function for(?string $subject, ?string $topic, ?string $instructions = null, mixed $grade = null, ?string $exam = null): array
    {
        $intent = self::topical($subject, $topic, $instructions, $grade, $exam);
        if ($intent['kind'] === 'physics') {
            $intent['kinds'] = self::physicsKinds(self::fold(trim(($topic ?? '').' '.($instructions ?? ''))));
        }
        if ($intent['kind'] === 'astronomy') {
            $intent['kinds'] = self::astronomyKinds(self::fold(trim(($topic ?? '').' '.($instructions ?? ''))));
        }

        return $intent;
    }

    /**
     * The physics drawings that fit a topic: a kinematics test gets the throw
     * and the motion graphs, a machines test the lever and pulleys, and so
     * on — the provider takes only so much schema at once. A topic naming
     * none gets the everyday ones.
     *
     * @return list<string>
     */
    public static function physicsKinds(string $about): array
    {
        // The drawings of the topic the words name most come first: the writer is told to prefer them.
        $hits = [];
        // A force named for its topic ("Arximed qüvvəsi", "Amper qüvvəsi", "Lorens qüvvəsi", "Kulon qüvvəsi") is that
        // topic's, not a forces-and-motion one: the generic force diagram is not preferred for it.
        $plain = preg_replace(self::NAMED_FORCES, ' ', $about);
        foreach (self::PHYSICS_TOPICS as $re => $add) {
            if (($n = preg_match_all($re, $add === ['physics'] ? $plain : $about)) > 0) {
                $hits[] = [$n, $add];
            }
        }
        usort($hits, fn ($a, $b) => $b[0] <=> $a[0]);
        $kinds = array_merge(...array_column($hits, 1) ?: [[]]);

        return array_values(array_unique($kinds ?: self::PHYSICS_EVERYDAY));
    }

    /**
     * The astronomy drawings that fit a topic, the one it names most first; a
     * topic naming none gets them all.
     *
     * @return list<string>
     */
    public static function astronomyKinds(string $about): array
    {
        $hits = [];
        foreach (self::ASTRO_TOPICS as $re => $kind) {
            if (($n = preg_match_all($re, $about)) > 0) {
                $hits[] = [$n, $kind];
            }
        }
        usort($hits, fn ($a, $b) => $b[0] <=> $a[0]);

        return $hits === [] ? Astro::KINDS : array_values(array_unique(array_column($hits, 1)));
    }

    /** Folded stems of each astronomy topic, and its drawing. */
    private const ASTRO_TOPICS = [
        '/(*UCP)\bplanet|\bgunes sistem|\bmerkuri|\bvenera|\bmars\b|\byupiter|\bsaturn|\buran\b|\bneptun|планет|солнечн\w* систем|меркури|венер|юпитер|сатурн|нептун|\bsolar system|\bjupiter|\bneptune/u' => 'solar',
        '/(*UCP)\bay(in)? faza|\bfaza|\btutulma|\baypara|\btam ay|\byeni ay|фаз[аы] луны|\bлун[аыеу]|затмени|полнолуни|новолуни|\bmoon|\beclipse|\blunar|\bphases?\b/u' => 'moon',
        '/(*UCP)\bfesil|\bgece.?gunduz|\bgunduzun uzunlug|\bsaat qursag|\bqursaq vaxt|\byerli vaxt|\bcografi uzunluq|\bmeridian|\byerin (oz oxu|firlanma|gunes etraf)|\bgundonum|времена года|смен\w* дня|день и ночь|продолжительност\w* дня|часов\w* пояс|поясн\w* врем|местн\w* врем|долгот|меридиан|солнцестояни|равноденстви|вращени\w* земл|\bseasons?\b|\bday and night|\bday length|\btime zone|\blongitude|\bsolstice|\bequinox|\bearth.s rotation/u' => 'earth',
        '/(*UCP)\bburc|\bulduz|\bqutb ulduz|\bboyuk ayi|\bkicik ayi|\bsema sfer|\bgoy sfer|\bkulminasiya|\bzenit|\bmeyl(i)?\b|созвезди|звезд|звёзд|медведиц|небесн\w* сфер|кульминац|склонени|зенит|\bconstellation|\bstars?\b|\bpolaris|\bcelestial|\bculminat|\bdeclination|\bbig dipper|\bzenith/u' => 'sky',
        '/(*UCP)\bkepler|\borbit|\bellips|\bperihel|\bafel|\bekssentrisitet|\bfirlanma dovr|кеплер|орбит|эллипс|перигел|афели|эксцентриситет|период обращени|\bellipse|\bperihelion|\baphelion|\beccentric|\borbital period/u' => 'kepler',
    ];

    /** Forces named for another topic, in az/ru/en (folded). */
    private const NAMED_FORCES = '/(*UCP)\b(arximed|amper|lorens|kulon|itel[eə]yici|italeyici)\w* quvve\w*|сил\w* (архимеда|ампера|лоренца|кулона)|выталкивающ\w* сил\w*|\b(archimedes|buoyant|ampere|lorentz|coulomb)\w* force/u';

    /** What a physics test with no named topic is offered. */
    private const PHYSICS_EVERYDAY = ['physics', 'circuit', 'projectile', 'motion', 'machine'];

    /** Folded stems of each physics topic, and the drawings it is offered. */
    private const PHYSICS_TOPICS = [
        '/(*UCP)\bquvve|\bnyuton|\bmaili mustevi|\bsurtunme|\bagirliq|\bdinamika|\bсил[аыу]\b|ньютон|наклонн|трени|динамик|\bforce|\bnewton|\bfriction|\bdynamics/u' => ['physics'],
        '/(*UCP)\bkinemati|\batil(an|mis|ir|dig)|\bucus|\btecil|\byerdeyism|\bduzxetli|\bberabersuretli|\bberabertecilli|\bhereket qrafik|\bhereket tenlik|\bserbest dusme|кинемат|брош|брос|пол[её]т|ускорен|перемещени|равноускоренн|равномерн\w* движени|свободн\w* паден|\bkinematic|\bprojectile|\bthrown|\bacceleration|\bvelocity|\buniform motion|\baccelerated motion|\bfree fall/u' => ['projectile', 'motion'],
        '/(*UCP)\bling\b|\blingi|\bquvve qolu|\bblok|\bpolispast|\bmexanizm|\bcarx|\bmoment|\byay(in|i|a|da|lar)?\b|\bhuk\b|\belastik|рычаг|\bблок|полиспаст|механизм|ворот|пружин|\bгук|упруг|\blever|\bpulley|\bmachine|\bwheel and axle|\bspring|\bhooke|\belastic/u' => ['machine'],
        '/(*UCP)\belektrik(?! sahe| yuk)|\bdovre|\bcereyan|\bgerginlik|\bmuqavimet|\bom qanun|\bampermetr|\bvoltmetr|\bэлектр|\bцеп[иь]|\bток|напряжени|сопротивлен|\bом[аеу]?\b|\belectric(?! field| charge)|\bcircuit|\bcurrent|\bvoltage|\bresist/u' => ['circuit', 'ohm'],
        '/(*UCP)\btezyiq|\bhidravlik|\bbirlesmis qab|\bhidrostatik|\bmaye suturu|\bdavlen|\bгидравлич|сообщающ|гидростатич|\bpressure|\bhydraulic|\bcommunicating vessel|\bu-tube/u' => ['pressure'],
        '/(*UCP)\benerji|\bkinetik|\bpotensial|\bmexaniki enerji|\bsaxlanma qanun|\bэнерги|кинетическ|потенциальн|сохранени\w* энерг|\benergy|\bkinetic|\bpotential|\bconservation of energy/u' => ['energy'],
        '/(*UCP)\bmaqnit|\binduksiya xett|\bsag el|\bsolenoid|\bsargac|\bkompas|\bмагнит|соленоид|катушк|компас|правой руки|\bmagnet|\bsolenoid|\bcoil|\bcompass|\bright.hand/u' => ['magnet'],
        '/(*UCP)\barximed|\bitələyici|\bitəleyici|\bitaleyici|\buzme sert|\buzen cism|\bmenzurka|\bархимед|выталкивающ|плавани\w* тел|мензурк|\barchimedes|\bbuoyan|\bfloating|\bmeasuring cylinder/u' => ['buoyancy'],
        '/(*UCP)\bqaz qanun|\bideal qaz|\bizotermik|\bizobarik|\bizoxorik|\bizoproses|\bboyl|\bgey-lussak|\bsarl|\bklapeyron|\bgazov\w* закон|идеальн\w* газ|изотерм|изобар|изохор|бойл|гей-люссак|шарл|клапейрон|\bgas law|\bideal gas|\bisotherm|\bisobar|\bisochor|\bboyle/u' => ['gas'],
        '/(*UCP)\belektrik yuk|\bkulon|\belektrik sahe|\bsahe intensiv|\bqüvvə xett|\bquvve xett|\bnöqtəvi yük|\bnoqtevi yuk|\bэлектрическ\w* заряд|\bкулон|напряжённост|напряженност|силовые линии|\belectric charge|\bcoulomb|\belectric field|\bfield lines/u' => ['charges'],
        '/(*UCP)\brəqs|\breqs|\breqqas|\bmayatnik|\bharmonik|\bkolebani|\bколебани|маятник|гармоническ|\boscillat|\bpendulum|\bharmonic/u' => ['oscillation'],
        '/(*UCP)\batom\b|\batomun|\bnuve|\bradioaktiv|\byarimparcalanma|\bizotop|\bfoton|\benerji seviyy|\bатом|\bядр|радиоактивн|полураспад|изотоп|фотон|энергетическ\w* уровн|\bnucle|\bradioactiv|\bhalf-life|\bisotope|\bphoton|\benergy level/u' => ['nucleus', 'atommodel', 'atom'],
        '/(*UCP)\bolcu cihaz|\bolcme|\bbolgu qiymet|\bdinamometr|\btermometr|\bampermetr|\bvoltmetr|\bxetkes|\bsaniyeolcen|\bизмерительн\w* прибор|цена делени|\bдинамометр|\bтермометр|\bлинейк|\bсекундомер|\bmeasuring instrument|\bscale division|\bthermometer|\bstopwatch|\bruler\b/u' => ['instrument'],
        '/(*UCP)\bamper quvve|\blorens|\bsol el|\belektromaqnit induks|\binduksiya cereyan|\blens qayda|\btransformator|\bсила ампера|\bлоренц|левой руки|электромагнитн\w* индукц|правило ленца|трансформатор|\bampere force|\blorentz|\bleft.hand|\binduction|\blenz|\btransformer/u' => ['emforce'],
        '/(*UCP)\belektrik gucu|\bcereyanin gucu|\bcereyanin isi|\bsayğac|\bsaygac|\bkvt|\bмощност\w* ток|работа ток|счётчик|счетчик|\bквт|\belectric power|\belectricity meter|\bkwh/u' => ['power'],
        '/(*UCP)\bses\b|\bsesin|\bseslər|\bexo|\beks.seda|\bзвук|\bэхо|\bsound|\becho/u' => ['sound'],
        '/(*UCP)\bistilikkecirme|\bistilik kecir|\bistilikotur|\bistilik otur|\bkonveksiya|\bsualanma|\bistilik miqdar|\bistilik balans|\bkalorimetr|\bxususi istilik|\bтеплопроводн|конвекци|излучени|количеств\w* теплот|теплов\w* баланс|калориметр|удельн\w* теплоёмк|\bconduction|\bconvection|\bradiation|\bheat capacity|\bcalorimeter/u' => ['heat'],
        '/(*UCP)\bvektor|\bevezleyici|\bproyeksiya|\bparaleloqram qayda|\bвектор|равнодействующ|проекци|\bvector|\bresultant|\bcomponent/u' => ['vectors'],
        '/(*UCP)\btomson|\brezerford|\bbor model|\bplanetar model|\bтомсон|\bрезерфорд|модель бора|планетарн|\bthomson|\brutherford|\bbohr/u' => ['atommodel'],
        // Astronomy is switched off until it is ready (2026-10-22):
        // '/(*UCP)\bkepler|\bplanetlerin hereket|\bperihel|\bafel|кеплер|движени\w* планет|перигел|\bplanetary motion/u' => ['kepler'],
        '/(*UCP)\bimpuls|\btoqqusma|\bhereket miqdar|\bимпульс|столкновени|удар\b|\bmomentum|\bcollision/u' => ['collision'],
        '/(*UCP)\bcevre uzre|\bmerkezegaci|\bfirlanma|\bbucaq surət|\bbucaq suret|\bпо окружности|центростремительн|угловая скорост|\bcircular motion|\bcentripetal|\bangular velocity/u' => ['circular'],
        '/(*UCP)\blinza|\bguzgu|\bisig|\bsinma|\bprizma|\boptik|\btam daxili|\bлинз|зеркал|\bсвет|преломлени|призм|оптик|полное внутреннее|\blens|\bmirror|\blight\b|\brefract|\bprism|\boptic|\btotal internal/u' => ['physics', 'optics'],
        '/(*UCP)\bdalga|\breqs|\btezlik|\bamplitud|\bperiod|\bses\b|\bволн|колебани|частот|амплитуд|\bпериод|\bзвук|\bwave|\boscillat|\bfrequenc|\bamplitude|\bsound/u' => ['wave'],
        '/(*UCP)\bistilik|\bqizma|\bsoyuma|\berime|\bqaynama|\bbuxarlanma|\bkondensasiya|\bkristallas|\bberkime|\baqreqat|\btemperatur|нагреван|охлажден|плавлени|кипени|кристаллизац|конденсац|агрегатн|температур|\bheating|\bcooling|\bmelting|\bboiling|\bfreezing|\bcondensation|\bstates of matter|\btemperature/u' => ['heating'],
    ];

    /**
     * What kind of figures the test is about and the share of its questions
     * that should show one, before a physics topic's own drawings are named.
     *
     * @return array{kind: string, share: float}
     */
    private static function topical(?string $subject, ?string $topic, ?string $instructions = null, mixed $grade = null, ?string $exam = null): array
    {
        $about = self::fold(trim(($topic ?? '').' '.($instructions ?? '')));
        if (preg_match(self::REFUSED, $about)) {
            return self::NONE;
        }
        $area = self::area($subject);
        // Code, not graphs: "Python funksiyaları" is about def, not y = f(x), and nothing is pushed.
        // Not a ban: asked for ("matplotlib ilə qrafiklər", "qrafikli"), graphs are drawn where they fit.
        if (self::isProgramming($subject, $topic, $instructions)) {
            return preg_match(self::ASKED, $about) ? ['kind' => 'graphs', 'share' => self::SHARE['graphs']] : self::NONE;
        }
        // A comparison is drawn as a Venn diagram in any subject, literature and history too.
        if (preg_match(self::COMPARE, $about) && ! preg_match(self::TERMS['venn'], $about)) {
            return ['kind' => 'venn', 'share' => 0.2];
        }
        // Biology and chemistry draw from the library (OpenRouterService::scienceRule): biology like a textbook
        // (about a third of the questions show their structure), chemistry a few, where they fit.
        if ($area === 'biology' || $area === 'chemistry') {
            return ['kind' => $area, 'share' => self::SHARE[$area]];
        }
        // Astronomy draws its own: the solar system, the Moon, the Earth and the Sun, the sky, Kepler's laws.
        if ($area === 'astronomy') {
            return ['kind' => 'astronomy', 'share' => self::SHARE['astronomy']];
        }
        if ($area === 'other') {
            return self::NONE;
        }

        $g = is_numeric($grade) ? (int) $grade : null;
        if ($area !== 'physics' && $area !== 'geography' && $g !== null && $g <= 6 && preg_match(self::FRACTIONS, $about)
            && ! preg_match(self::TERMS['geometry'], $about)) {
            return ['kind' => 'fractions', 'share' => self::SHARE['fractions']];
        }

        $order = match ($area) {
            'math' => ['geometry', 'solids', 'graphs', 'statistics', 'venn'],
            'physics' => ['physics', 'graphs', 'solids'],
            // The Earth's motions in geography (the seasons, day and night, time zones) are astronomy's drawings.
            // Astronomy is switched off until it is ready (2026-10-22): 'geography' => ['map', 'astronomy'],
            'geography' => ['map'],
            'music' => ['music'],
            default => ['geometry', 'solids', 'graphs', 'statistics', 'physics', 'map'],
        };
        $best = null;
        $hits = 0;
        foreach ($order as $kind) {
            $n = preg_match_all(self::TERMS[$kind], $about);
            if ($n > $hits) {
                [$best, $hits] = [$kind, $n];
            }
        }
        // Graphs in physics are motion graphs, drawn with the physics figures (kind "motion").
        if ($area === 'physics' && $best === 'graphs') {
            $best = 'physics';
        }
        if ($best !== null) {
            return ['kind' => $best, 'share' => self::SHARE[$best]];
        }

        return match ($area) {
            'physics' => ['kind' => 'physics', 'share' => 0.25],
            'geography' => ['kind' => 'map', 'share' => 0.2],
            // A music test is about what is written on the stave or played: most questions show it.
            'music' => ['kind' => 'music', 'share' => self::SHARE['music']],
            default => self::NONE, // algebra, arithmetic: text
        };
    }

    /**
     * How many of $total questions should show a figure: the share, rounded,
     * and never all of them (at most 80%, at least one without).
     *
     * @param  array{kind: string, share: float}  $intent
     */
    public static function target(array $intent, int $total): int
    {
        if ($total <= 0 || ($intent['share'] ?? 0) <= 0) {
            return 0;
        }
        if ($total === 1) {
            return $intent['share'] >= 0.5 ? 1 : 0;
        }

        return max(1, min((int) round($intent['share'] * $total), (int) floor(0.8 * $total)));
    }

    /**
     * Whether a written question is about a concrete thing of this kind that
     * can be drawn: its words name one, it gives values or named points, and
     * it is not a definition or a fact to recall.
     */
    public static function wantsFigure(string $prompt, string $kind): bool
    {
        $plain = strip_tags($prompt);
        $folded = self::fold($plain);
        if (preg_match(self::DEFINITION, $folded)) {
            return false;
        }
        // Biology: a question about a structure the diagram library shows (the heart's chambers, a flower's parts…).
        if ($kind === 'biology') {
            return Diagrams::mentionedIn($folded);
        }
        if (! isset(self::TERMS[$kind])) {
            return false;
        }
        $concrete = preg_match('/\d/', $plain) === 1
            || preg_match('/\b[A-Z]{2,4}\b|\b[A-Z]\s*[A-Z]\s*=/u', $plain) === 1;

        return preg_match(self::TERMS[$kind], $folded) === 1 && ($concrete || $kind === 'map' || $kind === 'music' || $kind === 'astronomy');
    }

    /** Whether the test is about programming (a language, code, algorithms) rather than school maths. */
    public static function isProgramming(?string $subject, ?string $topic, ?string $instructions = null): bool
    {
        return preg_match(self::PROGRAMMING, ' '.self::fold(implode(' ', [(string) $subject, (string) $topic, (string) $instructions])).' ') === 1;
    }

    /** Whether a topic's figures are made sure of after writing (the safety net); fractions are not. */
    public static function forced(array $intent): bool
    {
        return ($intent['share'] ?? 0) > 0 && ! in_array($intent['kind'] ?? 'none', self::UNFORCED, true);
    }

    /**
     * Why a written question's figure does not fit it, or null when it does.
     * Always: a question about a shaded part of a shape is never drawn as a
     * chart (a chart of "3 shaded, 5 not" is the wrong drawing and gives the
     * answer away) – it is a fraction, a shape or a construction. For a topic
     * that is not drawn (no target), the figure's kind must also be one the
     * question itself talks about: a chart needs data, a map a place, a
     * circuit or force a physics set-up. Pictures are always kept.
     *
     * @param  array<string, mixed>  $figure  a stored figure
     * @param  array{kind: string, share: float}  $intent
     */
    public static function misfit(array $figure, string $prompt, array $intent): ?string
    {
        $kind = (string) ($figure['kind'] ?? '');
        if ($kind === 'image' || $kind === 'image_query' || $kind === '') {
            return null;
        }
        $text = self::fold(strip_tags($prompt));
        // A graph's shaded area (an integral) and a solid's shaded section are drawn shading; a chart's bars are not.
        if ($kind === 'chart' && preg_match(self::SHADED, $text)) {
            return "a shaded shape drawn as a {$kind}";
        }
        if (($intent['share'] ?? 0) > 0) {
            return null;
        }
        $physics = $kind === 'circuit' || ($kind === 'construction' && (! empty($figure['scene'])
            || array_intersect(array_column($figure['objects'] ?? [], 'type'), ['vector', 'body', 'ball', 'incline', 'ground', 'lens', 'focus', 'mirror']) !== []));
        $fits = match (true) {
            // A plotted line in a programming test is the "function" word misread.
            $kind === 'graph' => preg_match(self::PROGRAMMING, ' '.$text.' ') !== 1,
            $physics => preg_match(self::TERMS['physics'], $text) === 1,
            $kind === 'chart' => preg_match(self::DATA, $text) === 1,
            $kind === 'stats' => preg_match(self::TERMS['statistics'], $text) === 1 || preg_match(self::DATA, $text) === 1,
            $kind === 'map' => preg_match(self::TERMS['map'], $text) === 1,
            $kind === 'music' => preg_match(self::TERMS['music'], $text) === 1,
            $kind === 'solid' => preg_match(self::TERMS['solids'], $text) === 1,
            $kind === 'fraction' => preg_match(self::FRACTIONS, $text) === 1 || preg_match(self::SHADED, $text) === 1 || preg_match('/(*UCP)\bhisse|\bчаст|\bpart/u', $text) === 1,
            default => true, // graphs, shapes and constructions: the writer's call
        };

        return $fits ? null : "a {$kind} the question does not talk about";
    }

    /** Living things and the body: a topic a real picture explains (an organ, a cell, a plant). */
    private const LIVING = '/(*UCP)\bhezm|\bhuceyre|\borqan|\bbitki|\bheyvan|\bskelet|\burek|\bqan dovran|\btenefus|\bsinir sistem|\bgoz\b|\bqulaq|\bcicek|\byarpaq|\bfotosintez|\banatomi|\binsan beden|\bmikrob|\bbakteriya|\bgobelek|\bqus(lar|lari)?\b|\bhesarat|\bcanli'
        .'|пищеварен|\bклетк|\bорган(?!из)|растени|животн|скелет|сердц|дыхани|нервн|анатоми|фотосинтез|бактери|гриб|насеком|\bптиц'
        .'|\bdigest|\bcell\b|\bcells\b|\borgan\b|\borgans\b|\bplant|\banimal|\bskeleton|\bheart\b|\bbreath|\bnervous|\banatom|\bphotosynth|\bbacteri|\bfung|\binsect|\bbirds?\b/u';

    /** Data read off a drawing: statistics and charts. */
    private const STATISTICS = '/(*UCP)\bstatistik|\bdiaqram|\bhistoqram|\bчастот|\bстатисти|\bдиаграм|\bгистограм|\bstatistic|\bhistogram|\bchart|\bdata\b/u';

    /**
     * What a teacher can ask for in so many words, by the kind it names:
     * "şəkilli", "xəritə ilə", "qrafiklərlə", "fiqurlarla", "с картинками",
     * "with pictures". Matched on folded text.
     */
    private const ASK_WORDS = [
        'map' => '\bxerite|\bкарт(а|ой|у|е|ы|ами|ам)?\b|\bmaps?\b',
        'graphs' => '\bqrafik|\bdiaqram|\bграфик|\bдиаграм|\bgraphs?\b|\bcharts?\b|\bdiagrams?\b',
        'figures' => '\bfiqur|\bcizgi|\bcertyo|\bфигур|\bчертеж|\bчертёж|\bfigures?\b|\bdrawings?\b',
        'picture' => '\bsekil|\bsekl|\bkartinka|\bкартин|\bрисун|\bизображен|\bpictures?\b|\bimages?\b|\billustrat|\bphotos?\b',
    ];

    /**
     * The one figure item the new-exam page's hint card offers for what the
     * sentence is about: "picture" (biology, the body, nature), "map"
     * (geography), "figures" (geometry, solids, physics set-ups), "graphs"
     * (functions, statistics), or null where a drawing does not help
     * (programming, a course, languages, history, fractions as algebra).
     */
    public static function hint(?string $subject, ?string $topic, ?string $course = null, mixed $grade = null): ?string
    {
        if (($course !== null && trim($course) !== '') || self::isProgramming($subject, $topic)) {
            return null;
        }
        $s = self::fold((string) $subject);
        $about = self::fold((string) $topic);
        if (preg_match('/biolog|биолог|subj science|heyat bilgisi|tebiet|окружающ|\bscience\b/u', $s)) {
            return 'picture';
        }
        if (preg_match('/edebiyyat|literat|литерат|\bdil\b|dili|language|язык|english|ingilis|\brus\b|azlang|azlit|russian|tarix|histor|истор|kimya|chemi|хими|informat|информат/u', $s)) {
            return null;
        }
        // Music: the stave, the piano, the guitar — drawn.
        if (self::area($subject) === 'music') {
            return 'figures';
        }
        $area = self::area($subject);
        if ($area === 'open' && $about !== '' && preg_match(self::LIVING, $about)) {
            return 'picture';
        }
        if ($area !== 'geography' && $about !== '' && (preg_match(self::STATISTICS, $about) || preg_match(self::TERMS['statistics'], $about))
            && ! in_array(self::for($subject, $topic, null, $grade)['kind'], ['geometry', 'solids'], true)) {
            return 'graphs';
        }
        if ($area === 'open' && $about === '') {
            return null;
        }
        $kind = self::for($subject, $topic, null, $grade)['kind'];

        return match ($kind) {
            'geometry', 'solids', 'physics', 'astronomy' => 'figures',
            'graphs', 'statistics' => 'graphs',
            'map' => 'map',
            'fractions' => null,
            // Maths with no topic yet may well be geometry; algebra and fractions are text.
            default => $area === 'math' && $about === '' ? 'figures' : null,
        };
    }

    /**
     * The kind of figures the teacher's sentence asks for ("şəkillərlə",
     * "xəritə ilə", "с графиками"), or null when it asks for none or refuses
     * them. Words the topic itself holds ("Funksiyanın qrafiki") are not a
     * request.
     */
    public static function asked(string $sentence, ?string $topic = null): ?string
    {
        $said = self::fold($sentence);
        if ($said === '' || preg_match(self::REFUSED, $said)) {
            return null;
        }
        $title = self::fold((string) $topic);
        foreach (self::ASK_WORDS as $kind => $words) {
            $re = '/(*UCP)'.$words.'/u';
            if (preg_match_all($re, $said) > ($title === '' ? 0 : preg_match_all($re, $title))) {
                return $kind;
            }
        }

        return null;
    }

    /** "math", "physics", "astronomy", "geography", "music", "open" (no or an unknown subject) or "other" (nothing drawn). */
    private static function area(?string $subject): string
    {
        $s = self::fold((string) $subject);
        if ($s === '') {
            return 'open';
        }
        if (preg_match('/riyaz|hendese|math|матем|геометр|алгебр|subj math/u', $s)) {
            return 'math';
        }
        // Astronomy is switched off until it is ready (2026-10-22): an astronomy subject is read as any other until then.
        // Before physics: "Fizika və astronomiya" is an astronomy test when its subject says so.
        // if (preg_match('/astronom|астроном|subj astronomy/u', $s)) {
        //     return 'astronomy';
        // }
        if (preg_match('/fizik|physic|физик|subj physics/u', $s)) {
            return 'physics';
        }
        if (preg_match('/cograf|geogra|географ/u', $s)) {
            return 'geography';
        }
        if (preg_match('/musiqi|\bmusic|музык|subj music/u', $s)) {
            return 'music';
        }
        if (preg_match('/biolog|биолог|anatom|анатом|botanik|ботаник|zoolog|зоолог/u', $s)) {
            return 'biology';
        }
        if (preg_match('/kimya|chemi|хими/u', $s)) {
            return 'chemistry';
        }
        if (preg_match('/tarix|histor|истор|edebiyyat|literat|литерат|\bdil\b|dili|language|язык|english|ingilis|rus|kimya|chemi|хими|biolog|биолог|informatik|informat|информат|musiqi|music|муз|incesenet|\bart\b/u', $s)) {
            return 'other';
        }

        return 'open';
    }

    private static function fold(string $s): string
    {
        // The interpreter's folding, keeping the Cyrillic it leaves untouched.
        return ExamRequestInterpreter::fold($s);
    }
}
