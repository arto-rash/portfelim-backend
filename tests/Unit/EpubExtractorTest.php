<?php

namespace Tests\Unit;

use App\Services\EpubExtractor;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class EpubExtractorTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'epub').'.epub';
        $this->buildFixtureEpub($this->path);
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    public function test_parses_metadata_toc_pages_and_href_bounded_chapters(): void
    {
        $extractor = new EpubExtractor();
        $r = $extractor->parse($this->path);

        $this->assertSame('Riyaziyyat', $r['subject']);
        $this->assertSame(8, $r['grade']);
        $this->assertSame('Test Müəllif', $r['authors']);
        $this->assertContains('1.1. Ədədlər', $r['topics']);
        $this->assertContains('1.2. Tənliklər', $r['topics']);

        // Text-based pages carry their extracted text (no scan image needed).
        $this->assertNotEmpty($r['pages']);
        $this->assertStringContainsString('Natural ədədlər', $r['pages'][0]['text']);
        $this->assertNull($r['pages'][0]['image']);

        $chapters = $extractor->assembleChapters($r['pages'], $r['sections']);
        $this->assertCount(2, $chapters);

        [$c1, $c2] = $chapters;
        $this->assertSame('1.1', $c1['section']);
        $this->assertSame('Ədədlər', $c1['title']);
        $this->assertStringContainsString('Natural ədədlər', $c1['text']);
        $this->assertStringNotContainsString('Xətti tənlik', $c1['text']); // no leak into 1.1

        $this->assertSame('1.2', $c2['section']);
        // 1.2 spans page2 AND page3 (up to the next ToC boundary / end).
        $this->assertStringContainsString('Tənlik nədir', $c2['text']);
        $this->assertStringContainsString('Xətti tənlik', $c2['text']);
    }

    public function test_scanned_page_exposes_its_image_for_ocr(): void
    {
        // A page with no text but an <img> yields a resolved scan entry + null text.
        $path = tempnam(sys_get_temp_dir(), 'epub').'.epub';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf">'
            .'<metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Riyaziyyat - 8</dc:title></metadata>'
            .'<manifest><item id="p1" href="units/unit-1/page1.xhtml" media-type="application/xhtml+xml"/>'
            .'<item id="nav" href="toc.xhtml" properties="nav" media-type="application/xhtml+xml"/></manifest>'
            .'<spine><itemref idref="p1"/></spine></package>');
        $zip->addFromString('OEBPS/toc.xhtml', '<html><body><nav><ol><li><a href="units/unit-1/page1.xhtml">1 Kvadrat kök</a></li></ol></nav></body></html>');
        $zip->addFromString('OEBPS/units/unit-1/page1.xhtml', '<html><body><img src="../../assets/img/1.jpg"/></body></html>');
        $zip->addFromString('OEBPS/assets/img/1.jpg', 'JPEGDATA');
        $zip->close();

        $r = (new EpubExtractor())->parse($path);
        $this->assertSame('', $r['pages'][0]['text']);
        $this->assertSame('OEBPS/assets/img/1.jpg', $r['pages'][0]['image']);
        @unlink($path);
    }

    private function buildFixtureEpub(string $path): void
    {
        $opf = <<<'XML'
        <?xml version="1.0" encoding="utf-8"?>
        <package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="bookid">
          <metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf">
            <dc:title>Riyaziyyat - 8</dc:title>
            <dc:creator opf:role="aut">Test Müəllif</dc:creator>
            <dc:publisher>Test Nəşr</dc:publisher>
            <dc:identifier id="bookid">978-TEST-8</dc:identifier>
            <dc:description>&lt;p&gt;Ümumtəhsil məktəblərinin 8-ci sinfi üçün dərslik&lt;/p&gt;</dc:description>
          </metadata>
          <manifest>
            <item id="p1" href="units/unit-1/page1.xhtml" media-type="application/xhtml+xml"/>
            <item id="p2" href="units/unit-1/page2.xhtml" media-type="application/xhtml+xml"/>
            <item id="p3" href="units/unit-1/page3.xhtml" media-type="application/xhtml+xml"/>
            <item id="nav" href="toc.xhtml" properties="nav" media-type="application/xhtml+xml"/>
          </manifest>
          <spine>
            <itemref idref="p1"/>
            <itemref idref="p2"/>
            <itemref idref="p3"/>
          </spine>
        </package>
        XML;

        $toc = <<<'XML'
        <?xml version="1.0" encoding="utf-8"?>
        <html xmlns="http://www.w3.org/1999/xhtml"><body><nav epub:type="toc"><ol>
          <li><a href="units/unit-1/page1.xhtml">1.1. Ədədlər</a></li>
          <li><a href="units/unit-1/page2.xhtml">1.2. Tənliklər</a></li>
        </ol></nav></body></html>
        XML;

        $page = fn (string $body) => '<?xml version="1.0" encoding="utf-8"?><html xmlns="http://www.w3.org/1999/xhtml"><body>'.$body.'</body></html>';

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->addFromString('OEBPS/content.opf', $opf);
        $zip->addFromString('OEBPS/toc.xhtml', $toc);
        $zip->addFromString('OEBPS/units/unit-1/page1.xhtml', $page('<h1>1.1. ƏDƏDLƏR</h1><p>Natural ədədlər haqqında dərs. Ədədlərin xassələri burada ətraflı izah olunur.</p>'));
        $zip->addFromString('OEBPS/units/unit-1/page2.xhtml', $page('<h1>1.2. TƏNLİKLƏR</h1><p>Tənlik nədir və necə həll olunur, bu bölmədə öyrənəcəyik.</p>'));
        $zip->addFromString('OEBPS/units/unit-1/page3.xhtml', $page('<p>Tənliklərin davamı. Xətti tənlik bir dəyişənli olur və s.</p>'));
        $zip->close();
    }
}
