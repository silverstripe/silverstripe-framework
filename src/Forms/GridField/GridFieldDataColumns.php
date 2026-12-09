<?php

namespace SilverStripe\Forms\GridField;

use ArrayAccess;
use SilverStripe\Core\Convert;
use InvalidArgumentException;
use LogicException;
use SilverStripe\Model\ModelData;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\FieldType\DBGenerated;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\ORM\FieldType\DBHTMLVarchar;

/**
 * @see GridField
 */
class GridFieldDataColumns extends AbstractGridFieldComponent implements GridField_ColumnProvider
{
    /**
     * @var array
     */
    public $fieldCasting = [];

    /**
     * @var array
     */
    public $fieldFormatting = [];

    /**
     * This is the columns that will be visible
     *
     * @var array
     */
    protected $displayFields = [];

    private bool $displayStatusFlags = true;

    private array $columnsForStatusFlag = [
        'Title',
        'Name',
    ];

    private ?string $statusFlagColumn = null;

    private bool $doEscapeFields = true;

    /**
     * Modify the list of columns displayed in the table.
     * See {@link GridFieldDataColumns->getDisplayFields()} and {@link GridFieldDataColumns}.
     *
     * @param GridField $gridField
     * @param array $columns List reference of all column names. (by reference)
     */
    public function augmentColumns($gridField, &$columns)
    {
        $baseColumns = array_keys($this->getDisplayFields($gridField) ?? []);

        foreach ($baseColumns as $col) {
            $columns[] = $col;
            // Find the column to add status flags to
            if ($this->statusFlagColumn === null && in_array($col, $this->getColumnsForStatusFlag())) {
                $this->statusFlagColumn = $col;
            }
        }

        $columns = array_unique($columns ?? []);
    }

    /**
     * Names of all columns which are affected by this component.
     *
     * @param GridField $gridField
     * @return array
     */
    public function getColumnsHandled($gridField)
    {
        return array_keys($this->getDisplayFields($gridField) ?? []);
    }

    /**
     * Set whether status flags are displayed in this gridfield
     */
    public function setDisplayStatusFlags(bool $display): static
    {
        $this->displayStatusFlags = $display;
        return $this;
    }

    /**
     * Get whether status flags are displayed in this gridfield
     */
    public function getDisplayStatusFlags(): bool
    {
        return $this->displayStatusFlags;
    }

    /**
     * Set which columns can be used to display the status flags.
     * The first column from this list found in the gridfield will be used.
     */
    public function setColumnsForStatusFlag(array $columns): static
    {
        if (empty($columns)) {
            throw new InvalidArgumentException('Columns array must not be empty');
        }
        $this->columnsForStatusFlag = $columns;
        return $this;
    }

    /**
     * Get which columns can be used to display the status flags.
     * The first column from this list found in the gridfield will be used.
     */
    public function getColumnsForStatusFlag(): array
    {
        return $this->columnsForStatusFlag;
    }

    /**
     * Override the default behaviour of showing the models summaryFields with
     * these fields instead
     * Example: array( 'Name' => 'Members name', 'Email' => 'Email address')
     *
     * @param array $fields
     * @return $this
     */
    public function setDisplayFields($fields)
    {
        if (!is_array($fields)) {
            throw new InvalidArgumentException(
                'Arguments passed to GridFieldDataColumns::setDisplayFields() must be an array'
            );
        }
        $this->displayFields = $fields;
        return $this;
    }

    /**
     * Get the DisplayFields
     *
     * @param GridField $gridField
     * @return array
     * @see GridFieldDataColumns::setDisplayFields
     */
    public function getDisplayFields($gridField)
    {
        if (!$this->displayFields) {
            $modelClass = $gridField->getModelClass();
            $singleton = singleton($modelClass);
            if (!$singleton->hasMethod('summaryFields')) {
                throw new LogicException(
                    'Cannot dynamically determine columns. Pass the column names to setDisplayFields()'
                    . " or implement a summaryFields() method on $modelClass"
                );
            }
            return $singleton->summaryFields();
        }
        return $this->displayFields;
    }

    /**
     * Specify castings with fieldname as the key, and the desired casting as value.
     * Example: array("MyCustomDate"=>"Date","MyShortText"=>"Text->FirstSentence")
     *
     * @param array $casting
     * @return $this
     */
    public function setFieldCasting($casting)
    {
        $this->fieldCasting = $casting;
        return $this;
    }

    /**
     * @return array
     */
    public function getFieldCasting()
    {
        return $this->fieldCasting;
    }

    /**
     * Specify custom formatting for fields, e.g. to render a link instead of pure text.
     *
     * Caution: Make sure to escape special php-characters like in a normal php-statement.
     * Example:    "myFieldName" => '<a href=\"custom-admin/$ID\">$ID</a>'.
     *
     * Alternatively, pass a anonymous function, which takes two parameters:
     * The value and the original list item.
     *
     * Formatting is applied after field casting, so if you're modifying the string
     * to include further data through custom formatting, ensure it's correctly escaped.
     *
     * @param array $formatting
     * @return $this
     */
    public function setFieldFormatting($formatting)
    {
        $this->fieldFormatting = $formatting;
        return $this;
    }

    /**
     * @return array
     */
    public function getFieldFormatting()
    {
        return $this->fieldFormatting;
    }

    /**
     * Determines whether this component escapes strings returned from getColumnContent().
     *
     * This is useful because by default strings are escaped for use in HTML. This
     * means there are some circumstances in which the escaping done here can result
     * in double escaping those values further down the line, such as use with
     * GridFieldPrintButton which temporarily sets this to false.
     */
    public function setDoEscapeFields(bool $doEscapeFields): static
    {
        $this->doEscapeFields = $doEscapeFields;
        return $this;
    }

    /**
     * Get whether this component escapes strings returned from getColumnContent().
     */
    public function getDoEscapeFields(): bool
    {
        return $this->doEscapeFields;
    }

    /**
     * HTML for the column, content of the <td> element.
     *
     * @param GridField $gridField
     * @param ModelData $record Record displayed in this row
     * @param string $columnName
     * @return string HTML for the column. Return NULL to skip.
     */
    public function getColumnContent($gridField, $record, $columnName)
    {
        // Find the data column for the given named column
        $columns = $this->getDisplayFields($gridField);
        $columnInfo = array_key_exists($columnName, $columns ?? []) ? $columns[$columnName] : null;

        // Allow callbacks
        if (is_array($columnInfo) && isset($columnInfo['callback'])) {
            $method = $columnInfo['callback'];
            $value = $method($record, $columnName, $gridField);

        // This supports simple FieldName syntax
        } else {
            $value = $gridField->getDataFieldValue($record, $columnName);
        }

        // Turn $value, whatever it is, into a HTML embeddable string
        $value = $this->castValue($gridField, $columnName, $value);
        // Make any formatting tweaks
        $value = $this->formatValue($gridField, $record, $columnName, $value);
        // Do any final escaping
        $value = $this->escapeValue($gridField, $value);

        // Add on status flags
        if ($this->getDisplayStatusFlags() && $columnName === $this->statusFlagColumn) {
            $value .= $record->getStatusFlagMarkup('ss-gridfield-badge');
        }

        return $value;
    }

    /**
     * Attributes for the element containing the content returned by {@link getColumnContent()}.
     *
     * @param  GridField $gridField
     * @param  ModelData $record displayed in this row
     * @param  string $columnName
     * @return array
     */
    public function getColumnAttributes($gridField, $record, $columnName)
    {
        return ['class' => 'col-' . preg_replace('/[^\w]/', '-', $columnName ?? '')];
    }

    /**
     * Additional metadata about the column which can be used by other components,
     * e.g. to set a title for a search column header.
     *
     * @param GridField $gridField
     * @param string $column
     * @return array Map of arbitrary metadata identifiers to their values.
     */
    public function getColumnMetadata($gridField, $column)
    {
        $columns = $this->getDisplayFields($gridField);

        $title = null;
        if (is_string($columns[$column])) {
            $title = $columns[$column];
        } elseif (is_array($columns[$column]) && isset($columns[$column]['title'])) {
            $title = $columns[$column]['title'];
        }

        return [
            'title' => $title,
        ];
    }

    /**
     * Casts a field to a string which is safe to insert into HTML
     *
     * @param GridField $gridField
     * @param string $fieldName
     * @param string $value
     * @return string
     */
    protected function castValue($gridField, $fieldName, $value)
    {
        // If a fieldCasting is specified, we assume the result is safe
        if (array_key_exists($fieldName, $this->fieldCasting ?? [])) {
            $value = $gridField->getCastedValue($value, $this->fieldCasting[$fieldName]);
        } elseif (is_object($value)) {
            // If the value is an object, we do one of two things
            if (method_exists($value, 'Nice')) {
                // If it has a "Nice" method, call that & make sure the result is safe
                $value = $value->Nice();
                if ($this->getDoEscapeFields()) {
                    $value = nl2br(Convert::raw2xml($value));
                }
            } else {
                if (!$this->getDoEscapeFields()
                    && is_a($value, DBField::class, false)
                    && !$this->fieldIsHtml($value)
                ) {
                    // For DBFields other than HTML variants, if we're not escaping values, get the raw value.
                    $value = $value->RAW();
                } else {
                    // Otherwise, check forTemplate() which is assumed to be safe.
                    $value = $value->forTemplate();
                }
            }
        } elseif ($this->getDoEscapeFields()) {
            // Otherwise, just treat as a text string & make sure the result is safe
            $value = nl2br(Convert::raw2xml($value) ?? '');
        }

        return $value;
    }

    /**
     *
     * @param GridField $gridField
     * @param ModelData $item
     * @param string $fieldName
     * @param string $value
     * @return string
     */
    protected function formatValue($gridField, $item, $fieldName, $value)
    {
        if (!array_key_exists($fieldName, $this->fieldFormatting ?? [])) {
            return $value;
        }

        $spec = $this->fieldFormatting[$fieldName];
        if (!is_string($spec) && is_callable($spec)) {
            return $spec($value, $item);
        } else {
            return $this->interpolateFormat($spec ?? '', $value, $item);
        }
    }

    /**
     * Replaces $value and $FieldName in a format string without evaluating it as PHP.
     */
    private function interpolateFormat(string $format, mixed $value, mixed $item): string
    {
        $name = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*';
        $step = '->(' . $name . ')(\(\))?|\[(?:\'([^\'\\\\]*)\'|(-?[0-9]+))\]';
        $chain = '(?:->' . $name . '(?:\(\))?|\[(?:\'[^\'\\\\]*\'|-?[0-9]+)\])*';
        $pattern = '/\\\\([nrtvef\\\\$"]|[0-7]{1,3}|x[0-9A-Fa-f]{1,2})|(\\\\\{)|\{\$(' . $name . ')(' . $chain
            . ')\}|\$(' . $name . ')/';
        $callback = function (array $matches) use ($value, $item, $step): string {
            if ($matches[1] !== null) {
                return $matches[1] === 'e' ? "\e" : stripcslashes('\\' . $matches[1]);
            }
            if ($matches[2] !== null) {
                return $matches[2];
            }
            $field = $matches[3] ?? $matches[5];
            $result = $field === 'value' ? $value : $item->$field;
            preg_match_all('/' . $step . '/', $matches[4] ?? '', $steps, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($steps as $part) {
                if ($part[1] !== null) {
                    $member = $part[1];
                    if (!is_object($result)) {
                        $result = null;
                    } elseif ($part[2] !== null) {
                        $result = $result->$member();
                    } else {
                        $result = $result->$member;
                    }
                } else {
                    $key = $part[4] !== null ? (int) $part[4] : $part[3];
                    $isArray = is_array($result) || $result instanceof ArrayAccess;
                    $result = $isArray ? ($result[$key] ?? null) : null;
                }
            }
            return (string) $result;
        };
        return preg_replace_callback($pattern, $callback, $format, flags: PREG_UNMATCHED_AS_NULL);
    }

    /**
     * Remove values from a value using FieldEscape setter
     *
     * @param GridField $gridField
     * @param string $value
     * @return string
     */
    protected function escapeValue($gridField, $value)
    {
        if (!$escape = $gridField->FieldEscape) {
            return $value;
        }

        foreach ($escape as $search => $replace) {
            $value = str_replace($search ?? '', $replace ?? '', $value ?? '');
        }
        return $value;
    }

    private function fieldIsHtml(DBField $field): bool
    {
        if ($field instanceof DBGenerated) {
            $field = $field->getChildField();
        }
        return is_a($field, DBHTMLText::class) || is_a($field, DBHTMLVarchar::class);
    }
}
