<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Models\CurriculumBook;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\CurriculumGrounding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CurriculumGroundingTest extends TestCase
{
    use RefreshDatabase;

    private function seedBook(): CurriculumBook
    {
        $book = CurriculumBook::create([
            'source_id' => '393',
            'curriculum' => 'Azerbaijani national curriculum',
            'subject_key' => 'math',
            'grade' => 8,
            'title' => 'Riyaziyyat - 8',
            'topics' => ['1.1. Kvadrat kök', '1.2. Tənliklər', '1.3. Pifaqor teoremi'],
            'ingested_at' => now(),
        ]);
        $book->chapters()->createMany([
            ['section' => '1.1', 'title' => 'Kvadrat kök', 'position' => 1, 'text' => 'Kvadrat kök haqqında dərs. Hesabi kvadrat kök və onun xassələri.'],
            ['section' => '1.2', 'title' => 'Tənliklər', 'position' => 2, 'text' => 'Xətti tənliklərin həlli. Tənlik qurma və köklərin tapılması.'],
            ['section' => '1.3', 'title' => 'Pifaqor teoremi', 'position' => 3, 'text' => 'Düzbucaqlı üçbucaqda Pifaqor teoremi və tətbiqləri.'],
        ]);

        return $book;
    }

    public function test_lookup_reports_available_book_with_topics(): void
    {
        $this->seedBook();
        $g = app(CurriculumGrounding::class);

        $res = $g->lookup('Azerbaijani national curriculum', 'Riyaziyyat', 8);
        $this->assertTrue($res['available']);
        $this->assertSame('Mathematics', $res['subject']);
        $this->assertSame(3, $res['topic_count']);
        $this->assertContains('1.2. Tənliklər', $res['sample_topics']);

        // Wrong grade / unknown subject → not available.
        $this->assertFalse($g->lookup('Azerbaijani national curriculum', 'Riyaziyyat', 9)['available']);
        $this->assertFalse($g->lookup('Azerbaijani national curriculum', 'Astronomiya', 8)['available']);
    }

    public function test_context_always_returns_toc_and_matches_the_topic(): void
    {
        $book = $this->seedBook();
        $g = app(CurriculumGrounding::class);

        $ctx = $g->contextFor($book, 'Tənliklər', null);
        $this->assertCount(3, $ctx['toc']); // full topic list always
        $this->assertNotEmpty($ctx['chapters']);
        $this->assertSame('1.2', $ctx['chapters'][0]['section']); // matched the right chapter

        // No topic → ToC only, no chapters.
        $empty = $g->contextFor($book, '', null);
        $this->assertCount(3, $empty['toc']);
        $this->assertSame([], $empty['chapters']);
    }

    public function test_generation_injects_curriculum_context_when_book_exists(): void
    {
        $this->seedBook();
        $this->fakeOpenRouter();
        $set = $this->makeProcessingSet(['use_curriculum' => true]);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            return str_contains($body, 'OFFICIAL CURRICULUM TOPIC LIST')
                && str_contains($body, 'CURRICULUM LESSON')
                && str_contains($body, 'Xətti tənlik'); // the matched chapter's lesson text
        });
    }

    public function test_generation_omits_curriculum_when_toggled_off(): void
    {
        $this->seedBook();
        $this->fakeOpenRouter();
        $set = $this->makeProcessingSet(['use_curriculum' => false]);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        Http::assertSent(fn ($request) => ! str_contains(json_encode($request->data()), 'OFFICIAL CURRICULUM TOPIC LIST'));
    }

    public function test_lookup_endpoint(): void
    {
        $this->seedBook();
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->getJson('/api/curriculum/lookup?subject=Riyaziyyat&grade=8&curriculum='.urlencode('Azerbaijani national curriculum'))
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('subject', 'Mathematics');

        $this->actingAs($teacher, 'sanctum')
            ->getJson('/api/curriculum/lookup?subject=Riyaziyyat&grade=12')
            ->assertOk()
            ->assertJsonPath('available', false);
    }

    public function test_book_selection_matches_requested_language(): void
    {
        CurriculumBook::create([
            'source_id' => '393', 'curriculum' => 'Azerbaijani national curriculum',
            'subject_key' => 'math', 'grade' => 8, 'title' => 'Riyaziyyat - 8',
            'topics' => ['1.1. Kvadrat kök'], 'ingested_at' => now()->subDay(),
        ]);
        CurriculumBook::create([
            'source_id' => '394', 'curriculum' => 'Azerbaijani national curriculum',
            'subject_key' => 'math', 'grade' => 8, 'title' => 'Математика - 8',
            'topics' => ['1.1. Действительные числа'], 'ingested_at' => now(),
        ]);
        $g = app(CurriculumGrounding::class);
        $c = 'Azerbaijani national curriculum';

        $this->assertSame('Математика - 8', $g->bookFor($c, 'math', 8, 'Russian')->title);
        $this->assertSame('Riyaziyyat - 8', $g->bookFor($c, 'math', 8, 'Azerbaijani')->title);
        // auto / unknown → Azerbaijani edition, even though the Russian one was ingested later.
        $this->assertSame('Riyaziyyat - 8', $g->bookFor($c, 'math', 8, 'auto')->title);
        $this->assertSame('Riyaziyyat - 8', $g->bookFor($c, 'math', 8, null)->title);
    }

    public function test_part_number_is_read_from_the_title(): void
    {
        $this->assertSame(1, CurriculumGrounding::partOf('Riyaziyyat 6 (1-ci hissə)'));
        $this->assertSame(2, CurriculumGrounding::partOf('Riyaziyyat 6 (2-ci hissə)'));
        $this->assertSame(2, CurriculumGrounding::partOf('Fizika 7. II hissə'));
        $this->assertSame(1, CurriculumGrounding::partOf('Биология - 7. (часть I)'));
        $this->assertSame(2, CurriculumGrounding::partOf('Биология - 7. (часть II)'));
        $this->assertSame(2, CurriculumGrounding::partOf('Математика 6 (2-я часть)'));
        $this->assertSame(3, CurriculumGrounding::partOf('Математика 6, часть 3'));
        $this->assertSame(0, CurriculumGrounding::partOf('Riyaziyyat - 8'));
        $this->assertSame(0, CurriculumGrounding::partOf('Математика - 11'));
    }

    public function test_all_parts_of_the_edition_ground_the_test(): void
    {
        $c = 'Azerbaijani national curriculum';
        // Part 2 ingested first, the Russian edition last: order comes from the titles.
        $p2 = CurriculumBook::create([
            'source_id' => '907', 'curriculum' => $c, 'subject_key' => 'math', 'grade' => 6,
            'title' => 'Riyaziyyat 6 (2-ci hissə)', 'topics' => ['4.1. Faiz', '4.2. Nisbət', '1.1. Natural ədədlər'],
            'ingested_at' => now()->subHour(),
        ]);
        $p1 = CurriculumBook::create([
            'source_id' => '906', 'curriculum' => $c, 'subject_key' => 'math', 'grade' => 6,
            'title' => 'Riyaziyyat 6 (1-ci hissə)', 'topics' => ['1.1. Natural ədədlər', '1.2. Kəsrlər'],
            'ingested_at' => now()->subHours(2),
        ]);
        CurriculumBook::create([
            'source_id' => '908', 'curriculum' => $c, 'subject_key' => 'math', 'grade' => 6,
            'title' => 'Математика 6 (часть I)', 'topics' => ['1.1. Натуральные числа'], 'ingested_at' => now(),
        ]);
        $p1->chapters()->create(['section' => '1.2', 'title' => 'Kəsrlər', 'position' => 1, 'text' => 'Adi kəsrlər.']);
        $p2->chapters()->create(['section' => '4.1', 'title' => 'Faiz', 'position' => 1, 'text' => 'Ədədin faizinin tapılması.']);
        $g = app(CurriculumGrounding::class);

        $books = $g->booksFor($c, 'math', 6, 'Azerbaijani');
        $this->assertSame(['Riyaziyyat 6 (1-ci hissə)', 'Riyaziyyat 6 (2-ci hissə)'], $books->pluck('title')->all());
        $this->assertSame('Riyaziyyat 6 (1-ci hissə)', $g->bookFor($c, 'math', 6)->title);
        $this->assertSame(['Математика 6 (часть I)'], $g->booksFor($c, 'math', 6, 'Russian')->pluck('title')->all());

        $ctx = $g->contextFor($books, 'Faiz');
        // Both parts' topics, in part order, each once.
        $this->assertSame(['1.1. Natural ədədlər', '1.2. Kəsrlər', '4.1. Faiz', '4.2. Nisbət'], $ctx['toc']);
        // A chapter from part 2 is found.
        $this->assertSame('4.1', $ctx['chapters'][0]['section']);
        $this->assertSame('1.2', $g->contextFor($books, 'Kəsrlər')['chapters'][0]['section']);

        $lookup = $g->lookup($c, 'Riyaziyyat', 6);
        $this->assertSame(4, $lookup['topic_count']);
    }

    public function test_generation_grounds_in_the_second_part_too(): void
    {
        $c = 'Azerbaijani national curriculum';
        foreach ([1 => 'Kvadrat kök', 2 => 'Tənliklər'] as $part => $title) {
            $book = CurriculumBook::create([
                'source_id' => (string) (900 + $part), 'curriculum' => $c, 'subject_key' => 'math', 'grade' => 8,
                'title' => "Riyaziyyat 8 ({$part}-ci hissə)", 'topics' => ["{$part}.1. {$title}"], 'ingested_at' => now(),
            ]);
            $book->chapters()->create(['section' => "{$part}.1", 'title' => $title, 'position' => 1, 'text' => $part === 2 ? 'Xətti tənliklərin həlli.' : 'Kvadrat kök.']);
        }
        $this->fakeOpenRouter();
        $set = $this->makeProcessingSet(['use_curriculum' => true]);

        GenerateExamJob::dispatchSync($set->id, 'Azerbaijani');

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            return str_contains($body, '1.1. Kvadrat kök') && str_contains($body, '2.1. Tənliklər')
                && str_contains($body, 'Xətti tənliklərin həlli');
        });
    }

    public function test_the_sector_picks_the_state_language_book_and_falls_back(): void
    {
        $c = 'Azerbaijani national curriculum';
        CurriculumBook::create(['source_id' => '1', 'curriculum' => $c, 'subject_key' => 'azlang', 'grade' => 5,
            'title' => 'Azərbaycan dili 5', 'topics' => ['İsim'], 'ingested_at' => now()]);
        CurriculumBook::create(['source_id' => '2', 'curriculum' => $c, 'subject_key' => 'azlang_state', 'grade' => 5,
            'title' => 'Azərbaycan dili 5 (dövlət dili kimi)', 'topics' => ['Salamlaşma'], 'ingested_at' => now()->subDay()]);
        $g = app(CurriculumGrounding::class);

        $this->assertSame('Azərbaycan dili 5 (dövlət dili kimi)', $g->bookFor($c, 'azlang', 5, 'Azerbaijani', 'ru')->title);
        $this->assertSame('Azərbaycan dili 5 (dövlət dili kimi)', $g->bookFor($c, 'azlang', 5, 'Azerbaijani', 'en')->title);
        $this->assertSame('Azərbaycan dili 5', $g->bookFor($c, 'azlang', 5, 'Azerbaijani', 'az')->title);
        $this->assertSame('Azərbaycan dili 5', $g->bookFor($c, 'azlang', 5, 'Azerbaijani')->title);
        // No state-language book for grade 6: the native one.
        CurriculumBook::create(['source_id' => '3', 'curriculum' => $c, 'subject_key' => 'azlang', 'grade' => 6,
            'title' => 'Azərbaycan dili 6', 'topics' => ['Feil'], 'ingested_at' => now()]);
        $this->assertSame('Azərbaycan dili 6', $g->bookFor($c, 'azlang', 6, 'Azerbaijani', 'ru')->title);

        $this->assertSame(['russian_native', 'russian'], CurriculumGrounding::subjectKeysFor('russian', 'ru'));
        $this->assertSame(['math'], CurriculumGrounding::subjectKeysFor('math', 'ru'));
    }

    public function test_russian_sector_literature_is_its_own_course(): void
    {
        $c = 'Azerbaijani national curriculum';
        CurriculumBook::create(['source_id' => '10', 'curriculum' => $c, 'subject_key' => 'azlit', 'grade' => 7,
            'title' => 'Ədəbiyyat 7', 'topics' => ['Dədə Qorqud'], 'ingested_at' => now()]);
        CurriculumBook::create(['source_id' => '11', 'curriculum' => $c, 'subject_key' => 'rulit', 'grade' => 7,
            'title' => 'Литература 7', 'topics' => ['Пушкин'], 'ingested_at' => now()]);
        $g = app(CurriculumGrounding::class);

        $this->assertSame('Ədəbiyyat 7', $g->bookFor($c, 'azlit', 7, 'Azerbaijani')->title);
        $this->assertSame('Литература 7', $g->bookFor($c, 'azlit', 7, 'Azerbaijani', 'ru')->title);
        // Asked in Russian, sector unsaid: the Russian sector's course.
        $this->assertSame('Литература 7', $g->bookFor($c, 'azlit', 7, 'Russian')->title);
        // In English: Ədəbiyyat, the teacher's language request stands.
        $this->assertSame('Ədəbiyyat 7', $g->bookFor($c, 'azlit', 7, 'English')->title);
    }

    public function test_the_newest_edition_wins_and_sources_never_mix(): void
    {
        $c = 'Azerbaijani national curriculum';
        foreach ([['501', 1], ['502', 2], ['trims:1502', 1], ['trims:1503', 2], ['640', 1]] as [$id, $part]) {
            CurriculumBook::create(['source_id' => $id, 'curriculum' => $c, 'subject_key' => 'math', 'grade' => 10,
                'title' => "Riyaziyyat 10 ({$part}-ci hissə)", 'topics' => [$id], 'ingested_at' => now()]);
        }
        $g = app(CurriculumGrounding::class);

        $this->assertSame(['trims:1502', 'trims:1503'], $g->booksFor($c, 'math', 10, 'Azerbaijani')->pluck('source_id')->all());

        // Two e-derslik copies of one book: the later upload.
        CurriculumBook::create(['source_id' => '700', 'curriculum' => $c, 'subject_key' => 'azlang', 'grade' => 7,
            'title' => 'Azərbaycan dili - 7', 'topics' => ['köhnə'], 'ingested_at' => now()]);
        CurriculumBook::create(['source_id' => '812', 'curriculum' => $c, 'subject_key' => 'azlang', 'grade' => 7,
            'title' => 'Azərbaycan dili - 7', 'topics' => ['yeni'], 'ingested_at' => now()->subDay()]);
        $this->assertSame('812', $g->bookFor($c, 'azlang', 7)->source_id);
    }

    public function test_the_forms_subject_labels_map_to_book_keys(): void
    {
        $g = app(CurriculumGrounding::class);
        foreach ([
            'Azərbaycan dili' => 'azlang', 'Ədəbiyyat' => 'azlit', 'Tarix' => 'history_az', 'Azərbaycan tarixi' => 'history_az',
            'Ümumi tarix' => 'history_world', 'Coğrafiya' => 'geography', 'İngilis dili' => 'english', 'Rus dili' => 'russian',
            'Həyat bilgisi' => 'science', 'İnformatika' => 'informatics', 'Азербайджанский язык' => 'azlang', 'Geography' => 'geography',
        ] as $label => $key) {
            $this->assertSame($key, $g->subjectKeyFor($label), $label);
        }
    }

    private function makeProcessingSet(array $blueprintExtra): QuestionSet
    {
        config(['services.openrouter.key' => 'test', 'services.openrouter.model' => 'test-model', 'services.openrouter.base_url' => 'https://or.example/api']);
        $teacher = User::factory()->create();

        return QuestionSet::create([
            'user_id' => $teacher->id,
            'group_id' => (string) Str::uuid(),
            'variant_number' => 1,
            'title' => 'Tənliklər',
            'subject' => 'Riyaziyyat',
            'grade' => 8,
            'curriculum' => 'Azerbaijani national curriculum',
            'blueprint' => ['counts' => ['mcq' => 1]] + $blueprintExtra,
            'language' => 'Azerbaijani',
            'num_mcq' => 1,
            'num_open' => 0,
            'status' => 'processing',
            'credits_spent' => 1,
        ]);
    }

    private function fakeOpenRouter(): void
    {
        $inner = json_encode([
            'language' => 'Azerbaijani',
            'questions' => [[
                'type' => 'mcq', 'prompt' => '2+2?', 'passage' => '', 'options' => ['3', '4'],
                'pairs' => [], 'answer' => '4', 'accept' => [], 'explanation' => '', 'bloom' => 'apply',
                'difficulty' => 'easy', 'standard' => '8.1.1', 'skill' => 'hesablama', 'minutes' => 1, 'points' => 1,
            ]],
        ]);
        Http::fake(['*' => Http::response(['model' => 'test-model', 'choices' => [['message' => ['content' => $inner]]]], 200)]);
    }
}
