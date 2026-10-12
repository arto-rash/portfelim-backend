<?php

namespace Tests\Unit;

use App\Services\OpenRouterService;
use Tests\TestCase;

/**
 * Options the model labelled itself lose the labels; real content that only
 * looks like a label stays.
 */
class OptionLettersTest extends TestCase
{
    public function test_labels_on_every_option_are_removed_in_any_order(): void
    {
        [$options, $answer] = OpenRouterService::withoutOptionLetters(
            ['B) Uşaqlar oynayır', 'D) Həsən', 'A) Kitab', 'C) Gözəl'],
            'D) Həsən',
        );

        $this->assertSame(['Uşaqlar oynayır', 'Həsən', 'Kitab', 'Gözəl'], $options);
        $this->assertSame('Həsən', $answer);
    }

    public function test_an_answer_given_as_the_letter_alone_becomes_its_option(): void
    {
        [$options, $answer] = OpenRouterService::withoutOptionLetters(['A. 12', 'B. 15', 'C. 18'], 'B');

        $this->assertSame(['12', '15', '18'], $options);
        $this->assertSame('15', $answer);
    }

    public function test_cyrillic_and_bracketed_labels_and_html(): void
    {
        [$options] = OpenRouterService::withoutOptionLetters(['(А) один', '(Б) два'], '(А) один');
        $this->assertSame(['один', 'два'], $options);

        [$options] = OpenRouterService::withoutOptionLetters(['<p>A) $x^2$</p>', '<p>B) $2x$</p>'], '<p>A) $x^2$</p>');
        $this->assertSame(['<p>$x^2$</p>', '<p>$2x$</p>'], $options);
    }

    public function test_content_that_only_looks_like_a_label_stays(): void
    {
        // Only one option begins with a letter label.
        $kept = ['A) və B) hər ikisi doğrudur', 'Yalnız C', 'Heç biri'];
        $this->assertSame([$kept, 'Heç biri'], OpenRouterService::withoutOptionLetters($kept, 'Heç biri'));

        // The same letter twice is not a set of labels.
        $kept = ['A) bir', 'A) iki'];
        $this->assertSame([$kept, 'A) bir'], OpenRouterService::withoutOptionLetters($kept, 'A) bir'));

        // A capital word, not a label.
        $kept = ['Asia', 'Europe'];
        $this->assertSame([$kept, 'Asia'], OpenRouterService::withoutOptionLetters($kept, 'Asia'));
    }
}
