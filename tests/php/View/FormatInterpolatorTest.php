<?php

namespace SilverStripe\View\Tests;

use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Model\ArrayData;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\View\FormatInterpolator;

class FormatInterpolatorTest extends SapphireTest
{
    public static function provideInterpolate(): array
    {
        return [
            'value and field' => [
                'format' => '$value ($ID)',
                'expected' => 'My Item (5)',
            ],
            'field in braces' => [
                'format' => '{$Code}s',
                'expected' => 'abcs',
            ],
            'field followed by a hyphen' => [
                'format' => '$Code-$ID',
                'expected' => 'abc-5',
            ],
            'escaped quote, backslash and dollar' => [
                'format' => '\"$ID\" \\\\ \$ID',
                'expected' => '"5" \\ $ID',
            ],
            'newline, octal and hex escapes' => [
                'format' => '$ID\n\101\x42',
                'expected' => "5\nAB",
            ],
            'unknown escape is kept' => [
                'format' => '\q$ID',
                'expected' => '\q5',
            ],
            'dollar without a name is kept' => [
                'format' => '$ $1 ${Code}',
                'expected' => '$ $1 ${Code}',
            ],
            'missing field is empty' => [
                'format' => '[$Missing]',
                'expected' => '[]',
            ],
            'escaped brace is kept' => [
                'format' => '\{$ID}',
                'expected' => '\{5}',
            ],
            'property chain in braces' => [
                'format' => '$value in {$Parent->Title}',
                'expected' => 'My Item in Parent Title',
            ],
            'method call in braces' => [
                'format' => '{$Label->UpperCase()}',
                'expected' => 'LABEL',
            ],
            'method call on the item in braces' => [
                'format' => "{\$getField('Code')}",
                'expected' => 'abc',
            ],
            'method call with literal arguments in braces' => [
                'format' => "{\$Label->LimitCharacters(3, '!')}",
                'expected' => 'lab!',
            ],
            'method call with a variable argument is not evaluated' => [
                'format' => '{$getField($ID)}',
                'expected' => '{(5)}',
            ],
            'value called as a function is empty' => [
                'format' => '[{$value()}]',
                'expected' => '[]',
            ],
            'array keys in braces' => [
                'format' => "{\$Codes[1]}{\$Data['key']}",
                'expected' => 'yv',
            ],
            'php expression is not evaluated' => [
                'format' => '{${phpversion()}}`id`',
                'expected' => '{${phpversion()}}`id`',
            ],
            'carriage return, tab, vertical tab, escape and form feed escapes' => [
                'format' => '\r\t\v\e\f',
                'expected' => "\r\t\v\e\f",
            ],
            'octal escapes of one, two and three digits' => [
                'format' => '\7|\60|\1012',
                'expected' => "\x07|0|A2",
            ],
            'hex escapes of one and two digits' => [
                'format' => '\x4|\x4G|\x414|\xZ',
                'expected' => "\x04|\x04G|A4|\\xZ",
            ],
            'negative int key in braces' => [
                'format' => '{$Data[-1]}',
                'expected' => 'neg',
            ],
            'missing negative int key is empty' => [
                'format' => '[{$Codes[-1]}]',
                'expected' => '[]',
            ],
            'chained array keys in braces' => [
                'format' => "{\$Data['list'][1]}",
                'expected' => 'n',
            ],
            'property on a non-object is empty' => [
                'format' => '[{$Code->Title}]',
                'expected' => '[]',
            ],
            'method on a non-object is empty' => [
                'format' => '[{$Code->Foo()}]',
                'expected' => '[]',
            ],
            'array key on a non-array is empty' => [
                'format' => '[{$Code[0]}]',
                'expected' => '[]',
            ],
            'missing int key is empty' => [
                'format' => '[{$Codes[5]}]',
                'expected' => '[]',
            ],
            'missing string key is empty' => [
                'format' => "[{\$Data['nope']}]",
                'expected' => '[]',
            ],
            'chain on a missing field is empty' => [
                'format' => '[{$Missing->Title}]',
                'expected' => '[]',
            ],
            'value in braces' => [
                'format' => '{$value}!',
                'expected' => 'My Item!',
            ],
            'simple value stops before a bracket' => [
                'format' => '$value[0]',
                'expected' => 'My Item[0]',
            ],
            'simple field stops before an arrow' => [
                'format' => '$Code->Title',
                'expected' => 'abc->Title',
            ],
            'brace with an invalid chain is kept' => [
                'format' => '{$Code->}',
                'expected' => '{abc->}',
            ],
            'method call with a double-quoted argument' => [
                'format' => '{$Label->LimitCharacters(3, "!")}',
                'expected' => 'lab!',
            ],
            'single-quoted argument keeps an unknown backslash escape' => [
                'format' => '{$Label->LimitCharacters(3, \'a\Tb\')}',
                'expected' => 'laba\Tb',
            ],
            'single-quoted argument decodes an escaped quote and backslash' => [
                'format' => '{$Label->LimitCharacters(3, \'it\\\'s \\\\ ok\')}',
                'expected' => 'labit\'s \\ ok',
            ],
            'double-quoted argument decodes PHP escapes' => [
                'format' => '{$Label->LimitCharacters(3, "a\"b\\\\c\$d\te\T")}',
                'expected' => "laba\"b\\c\$d\te\\T",
            ],
            'date format with a double-quoted argument' => [
                'format' => '{$Created->Format("dd/MM/y")}',
                'expected' => '02/01/2024',
            ],
            'unterminated quoted argument is not a literal' => [
                'format' => '{$Label->LimitCharacters(3, \'x)}',
                'expected' => '{label->LimitCharacters(3, \'x)}',
            ],
        ];
    }

    #[DataProvider('provideInterpolate')]
    public function testInterpolate(string $format, string $expected): void
    {
        $record = new ArrayData([
            'ID' => 5,
            'Code' => 'abc',
            'Title' => 'My Item',
            'Parent' => new ArrayData(['Title' => 'Parent Title']),
            'Label' => DBField::create_field('Varchar', 'label'),
            'Created' => DBField::create_field('Datetime', '2024-01-02 10:00:00'),
            'Codes' => ['x', 'y'],
            'Data' => new ArrayObject(['key' => 'v', -1 => 'neg', 'list' => ['m', 'n']]),
        ]);
        $this->assertSame($expected, (new FormatInterpolator())->interpolate($format, 'My Item', $record));
    }
}
