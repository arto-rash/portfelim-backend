<?php

namespace Tests\Feature;

use App\Models\CurriculumBook;
use App\Services\Textbooks\PdfTextbook;
use App\Services\Textbooks\PdfTextCleaner;
use App\Services\Textbooks\ReaderSource;
use App\Services\Textbooks\ScannedPageOcr;
use App\Services\Textbooks\TesseractOcr;
use App\Services\Textbooks\TextbookClassifier;
use App\Services\Textbooks\TrimsCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use ZipArchive;

/**
 * curriculum:ingest – catalog titles → subject keys (incl. the İ lowercase
 * trap and the sector variants), the e-derslik reader and trims.edu.az
 * sources, hybrid Tesseract/AI OCR routing and the dry run.
 */
class TextbookImportTest extends TestCase
{
    use RefreshDatabase;

    private array $tmp = [];

    protected function setUp(): void
    {
        parent::setUp();
        $fake = base_path('tests/fixtures/curriculum/fake-tesseract.sh');
        @chmod($fake, 0755);
        config([
            'curriculum.ocr_tools.tesseract' => $fake,
            'curriculum.request_delay_ms' => 0,
            'curriculum.base_url' => 'https://e-derslik.test',
            'curriculum.trims_url' => 'https://trims.test',
            'services.openrouter.key' => 'test-key',
            'services.openrouter.base_url' => 'https://openrouter.test/api/v1',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------- titles

    public function test_dotted_capital_i_titles_map_to_their_subject(): void
    {
        // mb_strtolower('İ') is "i" + U+0307 – these never matched before.
        $this->assertSame('informatics', TextbookClassifier::classify('İnformatika - 8')['subject_key']);
        $this->assertSame(8, TextbookClassifier::classify('İnformatika - 8')['grade']);
        $this->assertSame('informatics', TextbookClassifier::classify('İNFORMATİKA 9')['subject_key']);
        $this->assertSame('english', TextbookClassifier::classify('İngilis dili 9 (əsas xarici dil)')['subject_key']);
        $this->assertSame('informatika', TextbookClassifier::fold('İNFORMATİKA'));
        $this->assertSame('math', TextbookClassifier::classify('RİYAZİYYAT - 7')['subject_key']);
    }

    public function test_sector_picks_the_state_language_and_native_russian_keys(): void
    {
        $key = fn (string $t) => TextbookClassifier::classify($t)['subject_key'];

        $this->assertSame('azlang_state', $key('Azərbaycan dili 6 (dövlət dili)'));
        $this->assertSame('azlang', $key('Azərbaycan dili 6 (tədris dili 1-ci hissə)'));
        $this->assertSame('azlang_state', $key('Азербайджанский язык - 8'));
        $this->assertSame('azlang_state', $key('Dövlət dili "Azərbaycan dili" fənni üzrə 6-cı sinif üçün dərslik'));
        $this->assertSame('azlang', $key('"Azərbaycan dili" - tədris dili fənni üzrə 6-cı sinif üçün dərslik (1-ci hissə)'));

        $this->assertSame('russian', $key('Rus dili 9 (əsas xarici dil)'));
        $this->assertSame('russian', $key('"Русский язык" (Rus dili - əsas xarici dil) fənni üzrə 7-ci sinif üçün dərslik'));
        $this->assertSame('russian_native', $key('Русский язык - 7'));
        $this->assertSame('russian_native', $key('Русский язык 9 (язык обучения)'));
        $this->assertSame('russian_native', $key('"Русский язык" (Rus dili - tədris dili) fənni üzrə 6-cı sinif üçün dərslik'));

        $this->assertSame('history_world', $key('Ümumi tarix - 7'));
        $this->assertSame('history_az', $key('История Азербайджана - 8'));
        $this->assertSame('history_world', $key('Всеобщая история 9'));
        $this->assertSame('science', $key('Познание мира - 6'));
        $this->assertSame('science', $key('Təbiət - 5 I hissə'));
        $this->assertSame('geography', $key('Coğrafiya 7 (2-ci hissə)'));
        $this->assertSame('azlit', $key('Ədəbiyyat 6'));
        $this->assertNull($key('Ortaq türk tarixi - 8'));
        $this->assertNull($key('Fransız dili 9 (əsas xarici dil)'));
    }

    public function test_tesseract_text_with_the_cyrillic_kha_stays_whole(): void
    {
        // "х" is D1 85; 0x85 alone is a line break to a byte-mode \R.
        $tsv = "level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n"
            ."5\t1\t1\t1\t1\t1\t0\t0\t10\t10\t91\tИнформация\n"
            ."5\t1\t1\t1\t1\t2\t0\t0\t10\t10\t88\tтехнике\n";
        $r = TesseractOcr::parseTsv($tsv);

        $this->assertSame('Информация технике', $r['text']);
        $this->assertTrue(mb_check_encoding($r['text'], 'UTF-8'));
        $this->assertSame(2, $r['words']);
    }

    public function test_a_scanned_contents_page_is_read_through_the_leader_junk(): void
    {
        $toc = "СОДЕРЖАНИЕ\n\n"
            ."1. ИНФОРМАЦИЯ В ТЕХНИКЕ ‚ а же вт Бао наз 6\n"
            ."4. СРЕДСТВА ПЕРЕДАЧИ ИНФОРМАЦИИ. аа в ре 3 Аа м бЬ 15\n"
            ."ЧО ОА С с сы аль реше виа же 20\n"
            ."9. ПРЕДСТАВЛЕНИЕ ВЫСКАЗЫВАНИЙ С ПОМОЩЬЮ СХЕМ зона: © чевиы 1\n"
            ."11. ЛОГИЧЕСКИЕ СУЖДЕНИЯ ....... в мах а вании и жлелаа 37\n"
            ."19, МОЗАИКАИ УЗОРЫ `, .,.. - +... сен кое еж ва 63\n"
            ."20. ПЕЧАТЬ РИСУНКА. ....... очен я виза ее $ ее 98\n"
            ."23. РАБОТА С ТЕКСТОМ. .......... а а ‚ ..х 75\n"
            ."1.2. Adi kəsrlər ............ 14\n";

        $this->assertSame([
            ['title' => '1. ИНФОРМАЦИЯ В ТЕХНИКЕ', 'page' => 6],
            ['title' => '4. СРЕДСТВА ПЕРЕДАЧИ ИНФОРМАЦИИ', 'page' => 15],
            ['title' => '11. ЛОГИЧЕСКИЕ СУЖДЕНИЯ', 'page' => 37],
            ['title' => '19. МОЗАИКАИ УЗОРЫ', 'page' => 63],
            ['title' => '23. РАБОТА С ТЕКСТОМ', 'page' => 75],
        ], PdfTextbook::parseOcrTocText($toc, 92));

        $pages = array_fill(0, 92, '');
        $pages[3] = $toc;
        $found = PdfTextbook::structureFromOcr($pages);
        $this->assertSame('ИНФОРМАЦИЯ В ТЕХНИКЕ', $found['sections'][0]['title']);
        $this->assertNull(PdfTextbook::structureFromOcr(array_fill(0, 40, 'Mətn')));
    }

    public function test_russian_sector_literature_gets_its_own_key(): void
    {
        $key = fn (string $t) => TextbookClassifier::classify($t)['subject_key'];
        $this->assertSame('rulit', $key('Литература - 7'));
        $this->assertSame('rulit', $key('"Литература" - Ədəbiyyat fənni üzrə 9-cu sinif üçün dərslik'));
        $this->assertSame('azlit', $key('Ədəbiyyat - 7'));
    }

    public function test_grade_part_language_and_skips(): void
    {
        $c = TextbookClassifier::classify('Azərbaycan dili 6 (tədris dili 1-ci hissə)');
        $this->assertSame(6, $c['grade']); // not the "1" of "1-ci hissə"
        $this->assertSame(1, TextbookClassifier::classify('Riyaziyyat - 1 ii hissə')['grade']);
        $this->assertSame(10, TextbookClassifier::classify('"Математика" - Riyaziyyat fənni üzrə 10-cu sinif üçün dərslik')['grade']);
        $this->assertSame('ru', TextbookClassifier::classify('"Математика" - Riyaziyyat fənni üzrə 10-cu sinif üçün dərslik')['lang']);
        $this->assertSame('Georgian-sector book', TextbookClassifier::classify('"მათემატიკა" - Riyaziyyat fənni üzrə 7-ci sinif üçün dərslik')['skip']);
        $this->assertSame('special-needs edition', TextbookClassifier::classify('"Riyaziyyat" fənni üzrə 1-ci sinif üçün dərslik (intellekt məhdudiyyəti olanlar üçün). 1-ci hissə')['skip']);

        $this->assertSame('aze', TextbookClassifier::tesseractLang('informatics', 'az'));
        $this->assertSame('rus', TextbookClassifier::tesseractLang('math', 'ru'));
        $this->assertSame('rus+aze', TextbookClassifier::tesseractLang('russian', 'az'));
        $this->assertSame('eng+aze', TextbookClassifier::tesseractLang('english', 'en'));
        $this->assertSame('Russian', TextbookClassifier::aiLanguage('russian_native', 'ru'));
    }

    // ---------------------------------------------------------------- reader

    public function test_reader_toc_and_pages_parse_into_numbered_sections(): void
    {
        $r = ReaderSource::parseReader($this->readerHtml('714'), '714');
        $this->assertSame(['books/714/units/unit-1/page1.xhtml', 'books/714/units/unit-1/page2.xhtml', 'books/714/units/unit-1/page3.xhtml', 'books/714/units/unit-1/page4.xhtml'], $r['pages']);
        $this->assertCount(2, $r['units']);
        $this->assertSame('BÖLMƏ 1. STATİSTİKA', $r['units'][0]['title']);

        $pages = [
            'https://e-derslik.test/books/714/units/unit-1/page1.xhtml' => '<html><body><p>Məlumatın toplanması üçün sorğu keçirilir.</p></body></html>',
            'https://e-derslik.test/books/714/units/unit-1/page2.xhtml' => '<html><body><p>Davamı: cədvəl qurulur.</p></body></html>',
            'https://e-derslik.test/books/714/units/unit-1/page3.xhtml' => '<html><body><img src="../../assets/img/page3/scan.jpg"/></body></html>',
            'https://e-derslik.test/books/714/units/unit-1/page4.xhtml' => '<html><body>Rasional ədədlər</body></html>',
        ];
        $get = fn (string $u) => $u === 'https://e-derslik.test/player/index3.php?book_id=714' ? $this->readerHtml('714') : ($pages[$u] ?? null);
        $book = ReaderSource::fetch('https://e-derslik.test', '714', $get, 0);

        $this->assertSame('Riyaziyyat - 7', $book['title']);
        $this->assertContains('1. Məlumatın toplanması', $book['topics']);
        $this->assertStringContainsString('sorğu', $book['pages'][0]['text']);
        // A text-less page exposes its scan as an absolute URL for OCR.
        $this->assertSame('', $book['pages'][2]['text']);
        $this->assertSame('https://e-derslik.test/books/714/assets/img/page3/scan.jpg', $book['pages'][2]['image']);
        $this->assertSame(['1.1', '1.2', '2.1'], array_column($book['sections'], 'section'));
        $this->assertSame(['start' => 0, 'end' => 1], ['start' => $book['sections'][0]['start'], 'end' => $book['sections'][0]['end']]);
        $this->assertSame(3, $book['sections'][2]['start']);
    }

    // ----------------------------------------------------------------- trims

    public function test_trims_listing_and_resource_page_parse(): void
    {
        $list = TrimsCatalog::parseListing($this->trimsListing());
        $this->assertSame([
            ['id' => '1502', 'title' => '"Riyaziyyat" fənni üzrə 10-cu sinif üçün dərslik'],
            ['id' => '1988', 'title' => 'Dövlət dili "Azərbaycan dili" fənni üzrə 6-cı sinif üçün dərslik'],
            ['id' => '546', 'title' => '"მათემატიკა" - Riyaziyyat fənni üzrə 7-ci sinif üçün dərslik'],
        ], $list);

        $r = TrimsCatalog::parseResource($this->trimsResource(), 'https://trims.test/site/resource.php?id=1502');
        $this->assertSame('https://trims.test/noduploads/book/quot-riyaziyyat-quot-10-1669800491-337.pdf', $r['pdf']);
        $this->assertSame('"Riyaziyyat" fənni üzrə 10-cu sinif üçün dərslik', $r['title']);
        $this->assertSame('Azərbaycan dili', $r['language']);
        $this->assertSame('Riyaziyyat', $r['subject']);
        $this->assertSame('İlham Hüseynov,Nayma Qəhrəmanova', $r['authors']);
    }

    public function test_pdf_text_repairs_symbols_and_ligatures_and_reads_the_contents_page(): void
    {
        $pages = PdfTextCleaner::cleanBook([
            'Bu kitabdan istifadə edin. Düz xətt çəkin. Sinifdə istifadə olunur.',
            "Nəşrdən is\x04fadə qadağandır. Düz xə\x05 və \u{F061} = 30\u{F0B0}, m\u{F0D0}ABC. Qәrәmanova",
        ]);
        $this->assertStringContainsString('istifadə qadağandır', $pages[1]);
        $this->assertStringContainsString('Düz xətt', $pages[1]);
        $this->assertStringContainsString('α = 30°', $pages[1]);
        $this->assertStringContainsString('∠ABC', $pages[1]);
        $this->assertStringContainsString('Qərəmanova', $pages[1]); // Cyrillic schwa → Latin

        $toc = PdfTextbook::parseTocText("Mündəricat\n1. Funksiyalar\nFunksiya və onun verilmə üsulları .......7\nBəzi funksiyaların təyin oblastı və\nqiymətlər çoxluğu................................39\n2. Fəzada nöqtə, düz xətt\nPerpendikulyar və maillər....................53");
        $this->assertSame([
            ['title' => 'Funksiya və onun verilmə üsulları', 'page' => 7],
            ['title' => 'Bəzi funksiyaların təyin oblastı və qiymətlər çoxluğu', 'page' => 39],
            ['title' => 'Perpendikulyar və maillər', 'page' => 53],
        ], $toc);

        // Printed page N sits on PDF page N+2.
        $texts = ['', '', "1\nFunksiya", "2\nMətn", "Mətn\n3", "4 Başlıq\nmətn"];
        $this->assertSame(2, PdfTextbook::pageOffset($texts));
    }

    // ------------------------------------------------------------------- OCR

    public function test_tesseract_tsv_gives_text_and_mean_confidence(): void
    {
        $r = TesseractOcr::parseTsv("level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n"
            ."5\t1\t1\t1\t1\t1\t0\t0\t1\t1\t90\tSalam\n5\t1\t1\t1\t1\t2\t0\t0\t1\t1\t70\tdünya\n"
            ."5\t1\t1\t2\t1\t1\t0\t0\t1\t1\t80\tYeni\n");
        $this->assertSame("Salam dünya\n\nYeni", $r['text']);
        $this->assertSame(80.0, $r['conf']);
        $this->assertSame(3, $r['words']);
    }

    public function test_hybrid_routing_sends_only_poor_or_formula_pages_to_the_ai(): void
    {
        $prose = str_repeat('Natural ədədlər sayma zamanı istifadə olunur. ', 3);
        $this->assertNull(ScannedPageOcr::aiReason($prose, 92, 'math'));
        $this->assertNotNull(ScannedPageOcr::aiReason($prose, 45, 'azlang'));
        $this->assertNull(ScannedPageOcr::aiReason('Şəkil 3', 20, 'math')); // a picture: never worth the AI
        $formula = 'Tənlikləri həll edin: x + 2 = 5, 3x − 7 = 11, 2(x + 1) = 8, x/4 + 3 = 9, 5x = 25 və x² − 9 = 0, sonra cavabları yoxlayın.';
        $this->assertSame('formula-heavy', ScannedPageOcr::aiReason($formula, 85, 'math'));
        $this->assertNull(ScannedPageOcr::aiReason($formula, 85, 'azlit')); // formula rule is for math/physics/chemistry
        $this->assertStringStartsWith('formula page', (string) ScannedPageOcr::aiReason($prose, 70, 'physics'));

        $this->fakeAi();
        $pages = [
            ['href' => 'p1', 'text' => '', 'image' => 'clear'],
            ['href' => 'p2', 'text' => '', 'image' => 'formula'],
            ['href' => 'p3', 'text' => '', 'image' => 'blurry'],
        ];
        $images = ['clear' => 'JPEG clear page', 'formula' => 'JPEG FORMULA page', 'blurry' => 'JPEG BLURRY page'];
        $opts = ['mode' => 'hybrid', 'subject' => 'math', 'tess_lang' => 'aze', 'ai_lang' => 'Azerbaijani', 'batch' => 6];

        $res = app(ScannedPageOcr::class)->run($pages, [0, 1, 2], fn ($ref) => $images[$ref], $opts, fn () => null);

        $this->assertStringContainsString('Natural ədədlər', $res['pages'][0]['text']); // Tesseract kept
        $this->assertSame('AI text 1', $res['pages'][1]['text']);
        $this->assertSame('AI text 2', $res['pages'][2]['text']);
        $this->assertSame(['scanned' => 3, 'tesseract' => 3, 'ai' => 2, 'ai_cost' => 0.004, 'estimated' => false], $res['stats']);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) {
            $content = $r->data()['messages'][0]['content'];

            return count($content) === 3 // the prompt + the 2 routed pages
                && str_contains($content[0]['text'], 'written in Azerbaijani');
        });

        // Tesseract-only mode never calls the AI.
        Http::fake();
        $res = app(ScannedPageOcr::class)->run($pages, [0, 1, 2], fn ($ref) => $images[$ref], ['mode' => 'tesseract'] + $opts, fn () => null);
        $this->assertSame(0, $res['stats']['ai']);
        Http::assertNothingSent();
    }

    // --------------------------------------------------------------- command

    public function test_dry_run_reports_sources_pages_and_estimated_ai_cost_without_writing(): void
    {
        $epub = $this->epub([
            'page1' => '<p>Natural ədədlər sayma zamanı istifadə olunur və çox vacibdir.</p>',
            'page2' => '<img src="../../assets/img/2.jpg"/>',
            'page3' => '<img src="../../assets/img/3.jpg"/>',
        ], ['OEBPS/assets/img/2.jpg' => 'JPEG FORMULA', 'OEBPS/assets/img/3.jpg' => 'JPEG clear']);

        Http::fake(function (Request $r) use ($epub) {
            return match (true) {
                str_ends_with($r->url(), '/portal/index.php') => Http::response($this->portal(['393' => 'Riyaziyyat - 8', '797' => 'İnformatika - 8', '565' => 'Təsviri İncəsənət - 1'])),
                str_ends_with($r->url(), '/books/393/393.epub') => Http::response(file_get_contents($epub)),
                default => Http::response('', 404),
            };
        });

        $this->artisan('curriculum:ingest', ['--subjects' => 'math', '--dry-run' => true])
            ->expectsOutputToContain('dry run')
            ->expectsTable(
                ['id', 'source', 'subject', 'gr', 'title', 'pages', 'text', 'scanned', 'AI pages (est)', 'AI $ (est)', 'topics', 'sections', 'stored'],
                [['393', 'epub', 'math', 8, 'Riyaziyyat - 8', 3, 1, 2, 1, '0.00', 2, 2, '']],
            )
            ->expectsOutputToContain('est. 1 AI page(s)')
            ->assertSuccessful();

        $this->assertSame(0, CurriculumBook::count());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'chat/completions'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '797')); // informatics not selected
    }

    public function test_book_without_epub_is_read_from_the_reader_and_stored_as_state_language(): void
    {
        Http::fake(function (Request $r) {
            $u = $r->url();

            return match (true) {
                str_contains($u, 'chat/completions') => $this->aiResponse(['Səhifənin AI mətni: isim, sifət və fel haqqında qaydalar.']),
                str_ends_with($u, '/portal/index.php') => Http::response($this->portal(['905' => 'Azərbaycan dili 6 (dövlət dili)'])),
                str_ends_with($u, '/player/index3.php?book_id=905') => Http::response($this->readerHtml('905', 'Azərbaycan dili 6 (dövlət dili)')),
                str_ends_with($u, 'page1.xhtml') => Http::response('<html><body><p>İsim əşyanı bildirir. Məsələn: kitab, dəftər, məktəb, ana dili dərsi.</p></body></html>'),
                str_ends_with($u, 'page2.xhtml') => Http::response('<html><body><p>İsmin hallanması altı haldan ibarətdir və sual verilir.</p></body></html>'),
                str_ends_with($u, 'page3.xhtml') => Http::response('<html><body><img src="../../assets/img/page3/scan.jpg"/></body></html>'),
                str_ends_with($u, 'scan.jpg') => Http::response('JPEG BLURRY scan'),
                str_ends_with($u, 'page4.xhtml') => Http::response('<html><body><p>Sifət əşyanın əlamətini bildirir: gözəl, böyük, yaşıl ev, uca dağ, təmiz su.</p></body></html>'),
                default => Http::response('', 404), // no EPUB
            };
        });

        $this->artisan('curriculum:ingest', ['--book' => '905', '--subjects' => 'all'])
            ->expectsOutputToContain('using the online reader')
            ->assertSuccessful();

        $book = CurriculumBook::where('source_id', '905')->firstOrFail();
        $this->assertSame('azlang_state', $book->subject_key);
        $this->assertSame(6, $book->grade);
        $this->assertSame('Azərbaycan dili 6 (dövlət dili)', $book->title);
        $this->assertContains('1. Məlumatın toplanması', $book->topics);
        $chapters = $book->chapters()->get();
        $this->assertSame(['1.1', '1.2', '2.1'], $chapters->pluck('section')->all());
        // The blurry scan went Tesseract → AI, in Azerbaijani.
        $this->assertStringContainsString('AI mətni', $chapters[1]->text);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'chat/completions')
            && str_contains($r->data()['messages'][0]['content'][0]['text'], 'written in Azerbaijani'));
    }

    public function test_trims_pdf_is_listed_downloaded_and_split_by_its_contents_page(): void
    {
        if (! app(PdfTextbook::class)->available()) {
            $this->markTestSkipped('poppler (pdftotext) is not installed');
        }
        $pdf = $this->pdf([
            ['Contents', 'Numbers ............ 1', 'Equations ............ 3'],
            ['1', 'Numbers', 'Natural numbers are used for counting objects in everyday life.'],
            ['2', 'Numbers are written with ten digits from zero to nine in our system.'],
            ['3', 'Equations', 'An equation is an equality with an unknown number x in it.'],
            ['4', 'To solve an equation we find every value of x that makes it true.'],
        ]);

        Http::fake(function (Request $r) use ($pdf) {
            $u = $r->url();

            return match (true) {
                str_contains($u, 'search.php') => Http::response($this->trimsListing()),
                str_contains($u, 'resource.php?id=1502') => Http::response($this->trimsResource()),
                str_ends_with($u, '.pdf') => Http::response(file_get_contents($pdf)),
                default => Http::response('', 404),
            };
        });

        $this->artisan('curriculum:ingest', ['--source' => 'trims', '--subjects' => 'math', '--grades' => '10'])->assertSuccessful();

        $book = CurriculumBook::where('source_id', 'trims:1502')->firstOrFail();
        $this->assertSame('math', $book->subject_key);
        $this->assertSame(10, $book->grade);
        $this->assertSame(['Numbers', 'Equations'], $book->topics);
        $chapters = $book->chapters()->get();
        $this->assertSame(['Numbers', 'Equations'], $chapters->pluck('title')->all());
        $this->assertStringContainsString('ten digits', $chapters[0]->text);
        $this->assertStringNotContainsString('unknown number', $chapters[0]->text);
        $this->assertStringContainsString('every value of x', $chapters[1]->text);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '546')); // Georgian sector skipped
    }

    public function test_real_run_refuses_without_tesseract(): void
    {
        config(['curriculum.ocr_tools.tesseract' => '/nonexistent/tesseract']);
        $this->artisan('curriculum:ingest', ['--book' => '1'])
            ->expectsOutputToContain('Tesseract is not available')
            ->assertFailed();
    }

    // --------------------------------------------------------------- helpers

    private function fakeAi(): void
    {
        Http::fake(['*chat/completions*' => $this->aiResponse(['AI text 1', 'AI text 2'])]);
    }

    private function aiResponse(array $texts)
    {
        return Http::response([
            'choices' => [['message' => ['content' => json_encode(['pages' => array_map(fn ($t) => ['text' => $t], $texts)])]]],
            'usage' => ['prompt_tokens' => 3000, 'completion_tokens' => 1000, 'cost' => 0.004],
        ]);
    }

    private function portal(array $books): string
    {
        $html = '<html><body>';
        foreach ($books as $id => $title) {
            $html .= '<div><a href="book.php?id='.$id.'" class="we"><img src="https://x/c.jpg" alt="'.htmlspecialchars($title).'"></a></div>';
        }

        return $html.'</body></html>';
    }

    private function readerHtml(string $id, string $title = 'Riyaziyyat - 7'): string
    {
        $p = fn ($n) => "books/{$id}/units/unit-1/page{$n}.xhtml";

        return <<<HTML
        <html><head><title>{$title}</title></head><body>
        <div class="inner-item"><div class="i-title">Mövzular</div>
          <div class="topics-box">
            <div class="box"><h6>BÖLMƏ 1. STATİSTİKA</h6><ul>
              <li><a href="#{$p(1)}">1. Məlumatın toplanması</a></li>
              <li><a href="#{$p(2)}">2. Məlumatın təqdimatı</a></li>
            </ul></div>
            <div class="box"><h6>BÖLMƏ 2. RASİONAL ƏDƏDLƏR</h6><ul>
              <li><a href="#{$p(4)}">1. Rasional ədədlər</a></li>
            </ul></div>
          </div>
        </div>
        <div class="inner-item"><div class="i-title">Səhifələr</div><ul>
          <li><a href="#{$p(1)}"><span class="p-number">1. səhifə</span></a></li>
          <li><a href="#{$p(2)}"><span class="p-number">2. səhifə</span></a></li>
        </ul></div>
        <select><option value="{$p(1)}">1</option><option value="{$p(2)}">2</option><option value="{$p(3)}">3</option><option value="{$p(4)}">4</option></select>
        </body></html>
        HTML;
    }

    private function trimsListing(): string
    {
        $item = fn ($id, $title) => '<li><div class="hover"><a href="resource.php?id='.$id.'" target="_blank"><span>DETAL</span></a></div>'
            .'<div class="image"><img src="c.jpg" alt="'.htmlspecialchars($title).'" /></div>'
            .'<div class="content"><div class="valign"><h2></h2><h1>'.htmlspecialchars($title).'</h1><p>Dərslik</p></div></div></li>';

        return '<html><head><link rel="stylesheet" href="a.css"></head><body><ul class="list">'
            .$item(1502, '"Riyaziyyat" fənni üzrə 10-cu sinif üçün dərslik')
            .$item(1988, 'Dövlət dili "Azərbaycan dili" fənni üzrə 6-cı sinif üçün dərslik')
            .$item(546, '"მათემატიკა" - Riyaziyyat fənni üzrə 7-ci sinif üçün dərslik')
            .'</ul></body></html>';
    }

    private function trimsResource(): string
    {
        return '<html><body><h1 class="logo"><a href="#">logo</a></h1><div><h1>&quot;Riyaziyyat&quot; fənni üzrə 10-cu sinif üçün dərslik</h1></div>'
            .'<a href="../noduploads/book/quot-riyaziyyat-quot-10-1669800491-337.pdf" class="btn-pdf">PDF yüklə</a>'
            .'<h2>Tədris dili</h2><p>Azərbaycan dili</p><h2>Fənn</h2><p>Riyaziyyat</p>'
            .'<h2>Təhsil dövrü</h2><p>10-cu sinif</p><h2>Müəlliflər</h2><p>İlham Hüseynov,Nayma Qəhrəmanova</p></body></html>';
    }

    /** A small EPUB: pages page1..N under units/unit-1, a two-topic toc. */
    private function epub(array $pages, array $extra = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'epub').'.epub';
        $this->tmp[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $manifest = '';
        $spine = '';
        foreach (array_keys($pages) as $name) {
            $manifest .= '<item id="'.$name.'" href="units/unit-1/'.$name.'.xhtml" media-type="application/xhtml+xml"/>';
            $spine .= '<itemref idref="'.$name.'"/>';
        }
        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf">'
            .'<metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Riyaziyyat - 8</dc:title><dc:creator>Test</dc:creator></metadata>'
            .'<manifest>'.$manifest.'</manifest><spine>'.$spine.'</spine></package>');
        $names = array_keys($pages);
        $zip->addFromString('OEBPS/toc.xhtml', '<html><body><nav><ol>'
            .'<li><a href="units/unit-1/'.$names[0].'.xhtml">1.1 Natural ədədlər</a></li>'
            .'<li><a href="units/unit-1/'.$names[1].'.xhtml">1.2 Tənliklər</a></li></ol></nav></body></html>');
        foreach ($pages as $name => $body) {
            $zip->addFromString('OEBPS/units/unit-1/'.$name.'.xhtml', '<html><body>'.$body.'</body></html>');
        }
        foreach ($extra as $name => $bin) {
            $zip->addFromString($name, $bin);
        }
        $zip->close();

        return $path;
    }

    /** A minimal text PDF (Helvetica, ASCII), one array of lines per page. */
    private function pdf(array $pages): string
    {
        $objects = [];
        $kids = [];
        $n = count($pages);
        // 1: catalog, 2: pages, 3: font, then page + content per page.
        foreach ($pages as $i => $lines) {
            $pageObj = 4 + $i * 2;
            $kids[] = "{$pageObj} 0 R";
            $stream = "BT /F1 12 Tf 14 TL 50 780 Td\n";
            foreach ($lines as $line) {
                $stream .= '('.addcslashes($line, '()\\').") Tj T*\n";
            }
            $stream .= 'ET';
            $objects[$pageObj] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.($pageObj + 1).' 0 R >>';
            $objects[$pageObj + 1] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
        }
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids)."] /Count {$n} >>";
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        ksort($objects);

        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($out);
            $out .= "{$num} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($out);
        $out .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $out .= sprintf("%010d 00000 n \n", $off);
        }
        $out .= 'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        $path = tempnam(sys_get_temp_dir(), 'pdf').'.pdf';
        $this->tmp[] = $path;
        file_put_contents($path, $out);

        return $path;
    }
}
