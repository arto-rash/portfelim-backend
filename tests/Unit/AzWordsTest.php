<?php

namespace Tests\Unit;

use App\Support\AzWords;
use PHPUnit\Framework\TestCase;

class AzWordsTest extends TestCase
{
    public function test_a_spreadsheet_cell_is_xana_with_its_endings(): void
    {
        $this->assertSame('A1 xanasındakı dəyər', AzWords::fix('A1 hücrəsindəki dəyər'));
        $this->assertSame('Xanaları seçin, xanaya yazın, xanadan silin.', AzWords::fix('Hücrələri seçin, hücrəyə yazın, hücrədən silin.'));
        $this->assertSame('C1 xanasında', AzWords::fix('C1 hücrəsində'));
        $this->assertSame('Bitki hüceyrəsi', AzWords::fix('Bitki hüceyrəsi'));
    }
}
