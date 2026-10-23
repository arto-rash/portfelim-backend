<?php

namespace Tests\Unit;

use App\Support\CodeMarkup;
use App\Support\ExamMarkup;
use PHPUnit\Framework\TestCase;

class CodeMarkupWordTest extends TestCase
{
    /** Word's reader dropped the space between two coloured words of inline code: "return None" became "returnNone". */
    public function test_inline_code_keeps_its_spaces_in_word(): void
    {
        $word = CodeMarkup::forWord('<p>'.ExamMarkup::render('`return None` və `for i in range(0, 10, 1): print(i)`', 'python').'</p>');
        $text = html_entity_decode(strip_tags($word), ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString("return\u{00A0}None", $text);
        $this->assertStringContainsString("for\u{00A0}i\u{00A0}in\u{00A0}range(0,\u{00A0}10,\u{00A0}1)", $text);
    }
}
