<?php

declare(strict_types=1);

namespace App\Tests\CoreBundle\Utils;

use NetBS\CoreBundle\Utils\LargePost;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** PHP silently drops what comes after the 1000th form field: 1500 membres became 999 créances. */
final class LargePostTest extends TestCase
{
    /** @param list<array{string, string}> $fields */
    private function unpacked(array $fields): array
    {
        $request = new Request(request: ['_packed' => json_encode($fields)]);
        LargePost::unpack($request);

        return $request->request->all();
    }

    public function test_a_selection_of_any_size_is_read(): void
    {
        $ids = range(1, 5000);

        $this->assertSame($ids, LargePost::ids(new Request(request: ['selectedIds' => json_encode($ids)]), 'selectedIds'));
    }

    /** A list that mixes membres and familles has ids like these (AdressableLoader). */
    public function test_ids_with_a_prefix_are_kept(): void
    {
        $this->assertSame(['m12', 'f34'], LargePost::ids(new Request(request: ['selectedIds' => '["m12","f34"]']), 'selectedIds'));
    }

    /** A page opened before an update still sends one field per id. */
    public function test_separate_fields_are_read_too(): void
    {
        $this->assertSame(['3', '7'], LargePost::ids(new Request(request: ['selectedIds' => ['3', '7']]), 'selectedIds'));
    }

    /** @dataProvider nonsense */
    public function test_anything_else_selects_nothing(array $posted): void
    {
        $this->assertSame([], LargePost::ids(new Request(request: $posted), 'selectedIds'));
    }

    public static function nonsense(): iterable
    {
        yield 'missing' => [[]];
        yield 'empty' => [['selectedIds' => '']];
        yield 'not JSON' => [['selectedIds' => 'O:8:"stdClass":0:{}']];
        yield 'not a list' => [['selectedIds' => '5']];
        yield 'nested' => [['selectedIds' => '[[1],{"a":1},null]']];
    }

    public function test_a_packed_form_reads_like_a_normal_one(): void
    {
        $query = 'plain=a&form[items][0][nom]=b%20c&form[items][0][tags][]=x&form[items][0][tags][]=y&form[items][12][nom]=&form[_token]=t&plain=last';
        parse_str($query, $expected);
        $fields = array_map(fn (string $field) => array_map('urldecode', explode('=', $field)), explode('&', $query));

        $this->assertSame($expected, $this->unpacked($fields));
    }

    public function test_every_row_of_a_large_form_arrives(): void
    {
        $fields = [];
        for ($i = 0; $i < 1500; $i++) {
            $fields[] = ["form[items][$i][prenom]", "P$i"];
            $fields[] = ["form[items][$i][naissance]", '01.01.2012'];
        }
        $fields[] = ['form[_token]', 'last'];

        $form = $this->unpacked($fields)['form'];

        $this->assertCount(1500, $form['items']);
        $this->assertSame(['prenom' => 'P1499', 'naissance' => '01.01.2012'], $form['items'][1499]);
        $this->assertSame('last', $form['_token']);
    }

    public function test_a_normal_form_is_left_alone(): void
    {
        $request = new Request(request: ['form' => ['a' => 'b']]);

        LargePost::unpack($request);

        $this->assertSame(['form' => ['a' => 'b']], $request->request->all());
    }

    public function test_a_broken_packed_form_is_empty(): void
    {
        $request = new Request(request: ['_packed' => '{broken']);

        LargePost::unpack($request);

        $this->assertSame([], $request->request->all());
    }
}
