<?php

namespace SilverStripe\View;

use ArrayAccess;
use SilverStripe\Core\Injector\Injectable;

/**
 * Renders field formatting strings, such as those of GridFieldDataColumns::setFieldFormatting().
 */
class FormatInterpolator
{
    use Injectable;

    private const string NAME = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*';

    private const string ESCAPE = '[nrtvef\\\\$"]|[0-7]{1,3}|x[0-9A-Fa-f]{1,2}';

    private const string LITERAL = '\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\$]|\\\\.)*"|-?[0-9]+';

    private const string CALL = '\(\s*(?:(?:' . FormatInterpolator::LITERAL . ')(?:\s*,\s*(?:'
        . FormatInterpolator::LITERAL . '))*)?\s*\)';

    private const string STEP = '->(?<member>' . FormatInterpolator::NAME . ')(?<memberCall>'
        . FormatInterpolator::CALL . ')?|\[(?<key>' . FormatInterpolator::LITERAL . ')\]';

    /**
     * Replaces $value and $FieldName in a format string without evaluating it as PHP.
     *
     * The format uses a subset of the syntax of a PHP double-quoted string:
     * - `$value` is the value to format, `$FieldName` is a field of `$item`. A simple `$name` takes no steps.
     * - `{$FieldName}` and `{$value}` can chain `->Property`, `->Method()`, `['key']` and `[0]`. A method call
     *   takes only literal arguments, such as `{$Link()}` or `{$Created->Format('dd/MM/y')}`. A literal is an
     *   integer, a single-quoted string (`\'` and `\\` are decoded) or a double-quoted string without `$`
     *   (the escapes below are decoded).
     *   A step on a missing object or key gives an empty string.
     * - The escapes `\n \r \t \v \e \f \\ \$ \"`, octal `\101` and hex `\x41` are decoded.
     *   Other text, including PHP expressions such as `{${...}}`, stays as is.
     */
    public function interpolate(string $format, mixed $value, object $item): string
    {
        $pattern = '/\\\\(?<escape>' . FormatInterpolator::ESCAPE . ')|(?<brace>\\\\\{)'
            . '|\{\$(?<field>' . FormatInterpolator::NAME . ')(?<fieldCall>' . FormatInterpolator::CALL . ')?'
            . '(?<chain>(?:' . FormatInterpolator::STEP . ')*)\}|\$(?<simple>' . FormatInterpolator::NAME . ')/';
        $callback = function (array $matches) use ($value, $item): string {
            if ($matches['escape'] !== null) {
                return $this->decodeEscape($matches['escape']);
            }
            if ($matches['brace'] !== null) {
                return $matches['brace'];
            }
            $field = $matches['field'] ?? $matches['simple'];
            if ($field === 'value') {
                $result = $matches['fieldCall'] === null ? $value : null;
            } else {
                $result = $this->readMember($item, $field, $matches['fieldCall']);
            }
            $chain = $matches['chain'] ?? '';
            preg_match_all('/' . FormatInterpolator::STEP . '/', $chain, $steps, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($steps as $step) {
                if ($step['member'] !== null) {
                    $result = $this->readMember($result, $step['member'], $step['memberCall']);
                } else {
                    $key = $this->parseLiteral($step['key']);
                    $isArray = is_array($result) || $result instanceof ArrayAccess;
                    $result = $isArray ? ($result[$key] ?? null) : null;
                }
            }
            return (string) $result;
        };
        return preg_replace_callback($pattern, $callback, $format, flags: PREG_UNMATCHED_AS_NULL);
    }

    private function readMember(mixed $target, string $member, ?string $call): mixed
    {
        if (!is_object($target)) {
            return null;
        }
        if ($call === null) {
            return $target->$member;
        }
        preg_match_all('/' . FormatInterpolator::LITERAL . '/', $call, $arguments);
        return $target->$member(...array_map($this->parseLiteral(...), $arguments[0]));
    }

    private function parseLiteral(string $literal): int|string
    {
        $quote = $literal[0];
        if ($quote === "'") {
            return preg_replace('/\\\\([\'\\\\])/', '$1', substr($literal, 1, -1));
        }
        if ($quote === '"') {
            return preg_replace_callback(
                '/\\\\(' . FormatInterpolator::ESCAPE . ')/',
                fn(array $matches) => $this->decodeEscape($matches[1]),
                substr($literal, 1, -1)
            );
        }
        return (int) $literal;
    }

    private function decodeEscape(string $escape): string
    {
        return $escape === 'e' ? "\e" : stripcslashes('\\' . $escape);
    }
}
