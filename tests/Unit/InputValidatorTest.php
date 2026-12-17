<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Unit;

use MediaWikiMcp\Security\InputValidator;
use MediaWikiMcp\Tools\Schema;
use PHPUnit\Framework\TestCase;

final class InputValidatorTest extends TestCase
{
    private function check(array $schema, string $json): ?string
    {
        return InputValidator::validate($schema, json_decode($json, false));
    }

    public function testObjectRules(): void
    {
        $s = Schema::object(['title' => Schema::title(), 'limit' => Schema::limit(50)], ['title']);
        $this->assertNull($this->check($s, '{"title":"Caffè"}'));
        $this->assertNull($this->check($s, '{"title":"Caffè","limit":50}'));
        $this->assertNotNull($this->check($s, '{}'));
        $this->assertNotNull($this->check($s, '{"title":"A","extra":1}'));
        $this->assertNotNull($this->check($s, '{"title":"A","limit":51}'));
        $this->assertNotNull($this->check($s, '{"title":"A","limit":0}'));
        $this->assertNotNull($this->check($s, '{"title":"A","limit":"5"}'));
        $this->assertNotNull($this->check($s, '{"title":"A","limit":5.0}'));
        $this->assertNotNull($this->check($s, '[]'));
    }

    public function testTitleRules(): void
    {
        $s = Schema::object(['title' => Schema::title()], ['title']);
        foreach (['"A|B"', '"A#B"', '"A<B"', '"A[B"', '"A{B"', '"   "', '""', '"A\\u0000B"', '"A\\nB"', '"A\\u007fB"'] as $bad) {
            $this->assertNotNull($this->check($s, '{"title":' . $bad . '}'), $bad);
        }
        $this->assertNotNull($this->check($s, '{"title":"' . str_repeat('è', 256) . '"}'));
        $this->assertNull($this->check($s, '{"title":"' . str_repeat('è', 255) . '"}'), 'length counts code points');
    }

    public function testMultilineTextAllowsNewlinesOnly(): void
    {
        $s = Schema::object(['text' => Schema::text(100)], ['text']);
        $this->assertNull($this->check($s, '{"text":"a\\nb\\tc\\r\\n"}'));
        $this->assertNotNull($this->check($s, '{"text":"a\\u0001b"}'));
        $this->assertNotNull($this->check($s, '{"text":"a\\u0000b"}'));
        $empty = Schema::object(['text' => Schema::text(100, '', 0)], ['text']);
        $this->assertNull($this->check($empty, '{"text":""}'), 'minLength 0 allows empty replacement');
    }

    public function testConstEnumAndArrays(): void
    {
        $s = Schema::object([
            'confirmed' => Schema::confirmed(),
            'kind' => Schema::enum(['all', 'page']),
            'ns' => Schema::arrayOf(Schema::namespace(), 1, 2),
            'ticket' => Schema::ticket(),
        ]);
        $this->assertNull($this->check($s, '{"confirmed":true,"kind":"page","ns":[0,14]}'));
        $this->assertNotNull($this->check($s, '{"confirmed":false}'));
        $this->assertNotNull($this->check($s, '{"kind":"other"}'));
        $this->assertNotNull($this->check($s, '{"ns":[]}'));
        $this->assertNotNull($this->check($s, '{"ns":[0,1,2]}'));
        $this->assertNotNull($this->check($s, '{"ns":[0,0]}'), 'uniqueItems');
        $this->assertNotNull($this->check($s, '{"ns":[-1]}'));
        $this->assertNotNull($this->check($s, '{"ticket":"1234567890.' . str_repeat('A', 64) . '"}'));
        $this->assertNull($this->check($s, '{"ticket":"1234567890.' . str_repeat('a', 64) . '"}'));
    }

    public function testNestedObjectsInArrays(): void
    {
        $item = Schema::object(['title' => Schema::title(), 'operation' => Schema::enum(['append'])], ['title', 'operation']);
        $s = Schema::object(['edits' => Schema::arrayOf($item, 1, 3, false)], ['edits']);
        $this->assertNull($this->check($s, '{"edits":[{"title":"A","operation":"append"}]}'));
        $this->assertNotNull($this->check($s, '{"edits":[{"title":"A"}]}'));
        $this->assertNotNull($this->check($s, '{"edits":[{"title":"A","operation":"append","x":1}]}'));
    }

    public function testOutputModeAcceptsNullableTypes(): void
    {
        $s = Schema::listOut();
        $this->assertNull(InputValidator::validate($s, json_decode('{"items":[],"nextCursor":null}'), 'result', false));
        $this->assertNotNull(InputValidator::validate($s, json_decode('{"items":{},"nextCursor":null}'), 'result', false));
    }
}
