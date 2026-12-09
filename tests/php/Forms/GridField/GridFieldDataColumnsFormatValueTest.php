<?php

namespace SilverStripe\Forms\Tests\GridField;

use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\FieldType\DBField;

class GridFieldDataColumnsFormatValueTest extends SapphireTest
{
    public static function provideGetColumnContentWithStringFormat(): array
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
            'callable name string is treated as a format' => [
                'format' => 'trim',
                'expected' => 'trim',
            ],
        ];
    }

    #[DataProvider('provideGetColumnContentWithStringFormat')]
    public function testGetColumnContentWithStringFormat(string $format, string $expected): void
    {
        $record = new ArrayData([
            'ID' => 5,
            'Code' => 'abc',
            'Title' => 'My Item',
            'Parent' => new ArrayData(['Title' => 'Parent Title']),
            'Label' => DBField::create_field('Varchar', 'label'),
            'Codes' => ['x', 'y'],
            'Data' => new ArrayObject(['key' => 'v', -1 => 'neg', 'list' => ['m', 'n']]),
        ]);
        $gridField = new GridField('testfield', 'testfield', new ArrayList([$record]));
        $columns = $gridField->getConfig()->getComponentByType(GridFieldDataColumns::class);
        $columns->setDisplayFields(['Title' => 'Title']);
        $columns->setDisplayStatusFlags(false);
        $columns->setFieldFormatting(['Title' => $format]);
        $this->assertSame($expected, $columns->getColumnContent($gridField, $record, 'Title'));
    }
}
