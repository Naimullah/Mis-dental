<?php

namespace Tests\Unit;

use App\Support\SafeDocumentPattern;
use Tests\TestCase;

/** Table 092: the one contract for identity document format patterns (also read by the Vitest equivalence test). */
class SafeDocumentPatternTest extends TestCase
{
    /** @return array{safe: list<array{pattern: string, matches: list<string>, misses: list<string>}>, unsafe: list<string>} */
    private function fixture(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/fixtures/document-patterns.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_safe_patterns_are_accepted_and_always_match_the_whole_value(): void
    {
        foreach ($this->fixture()['safe'] as $case) {
            $this->assertNull(SafeDocumentPattern::problem($case['pattern']), $case['pattern']);
            foreach ($case['matches'] as $value) {
                $this->assertTrue(SafeDocumentPattern::matches($case['pattern'], $value), "{$case['pattern']} should match {$value}");
            }
            foreach ($case['misses'] as $value) {
                $this->assertFalse(SafeDocumentPattern::matches($case['pattern'], $value), "{$case['pattern']} should not match {$value}");
            }
        }
    }

    public function test_unsafe_or_unsupported_patterns_are_refused_with_a_message(): void
    {
        foreach ($this->fixture()['unsafe'] as $pattern) {
            $this->assertIsString(SafeDocumentPattern::problem($pattern), 'Pattern #'.md5($pattern));
            $this->assertFalse(SafeDocumentPattern::isSafe($pattern));
        }
    }

    public function test_length_limit_counts_characters_and_invalid_utf8_is_refused(): void
    {
        $this->assertNull(SafeDocumentPattern::problem(str_repeat('a', SafeDocumentPattern::MAX_LENGTH)));
        $this->assertNotNull(SafeDocumentPattern::problem(str_repeat('a', SafeDocumentPattern::MAX_LENGTH + 1)));
        $this->assertNull(SafeDocumentPattern::problem(str_repeat('ت', SafeDocumentPattern::MAX_LENGTH)), 'Characters, not bytes.');
        $this->assertNotNull(SafeDocumentPattern::problem("a\xC3\x28"));
    }

    public function test_a_hostile_long_input_finishes_quickly_against_every_safe_pattern(): void
    {
        $start = microtime(true);
        foreach ($this->fixture()['safe'] as $case) {
            foreach ([str_repeat('a', 5000).'!', str_repeat('1', 5000), str_repeat('aA1-', 1500)] as $input) {
                SafeDocumentPattern::matches($case['pattern'], $input);
            }
        }

        $this->assertLessThan(2.0, microtime(true) - $start);
    }
}
