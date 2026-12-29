<?php

namespace App\Forms\Formula;

/**
 * Tokenises a formula expression. Tokens: num, str, ident, field, op, punct.
 * Field references are emitted as one token carrying their raw path text
 * (e.g. "$t[r2].v") which the Parser splits into segments.
 */
final class Lexer
{
    private const OPERATORS = ['<=', '>=', '!=', '==', '=', '<', '>', '+', '-', '*', '/'];

    /** @return list<array{type: string, value: string}> */
    public static function tokenize(string $input): array
    {
        $tokens = [];
        $i = 0;
        $len = strlen($input);

        while ($i < $len) {
            $ch = $input[$i];

            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                $i++;

                continue;
            }

            if ($ch === '(' || $ch === ')' || $ch === ',' || $ch === '[' || $ch === ']') {
                $tokens[] = ['type' => 'punct', 'value' => $ch];
                $i++;

                continue;
            }

            if ($ch === '.') {
                $tokens[] = ['type' => 'punct', 'value' => '.'];
                $i++;

                continue;
            }

            if ($ch === "'") {
                $end = strpos($input, "'", $i + 1);
                if ($end === false) {
                    throw new FormulaException('Unterminated string literal');
                }
                $tokens[] = ['type' => 'str', 'value' => substr($input, $i + 1, $end - $i - 1)];
                $i = $end + 1;

                continue;
            }

            if ($ch === '$') {
                $tokens[] = ['type' => 'field', 'value' => self::readFieldPath($input, $i)];

                continue;
            }

            if (ctype_digit($ch) || ($ch === '.' && $i + 1 < $len && ctype_digit($input[$i + 1]))) {
                $start = $i;
                while ($i < $len && (ctype_digit($input[$i]) || $input[$i] === '.')) {
                    $i++;
                }
                $tokens[] = ['type' => 'num', 'value' => substr($input, $start, $i - $start)];

                continue;
            }

            if (ctype_alpha($ch) || $ch === '_') {
                $start = $i;
                while ($i < $len && (ctype_alnum($input[$i]) || $input[$i] === '_')) {
                    $i++;
                }
                $tokens[] = ['type' => 'ident', 'value' => substr($input, $start, $i - $start)];

                continue;
            }

            $matched = false;
            foreach (self::OPERATORS as $op) {
                if (substr($input, $i, strlen($op)) === $op) {
                    $tokens[] = ['type' => 'op', 'value' => $op];
                    $i += strlen($op);
                    $matched = true;
                    break;
                }
            }
            if ($matched) {
                continue;
            }

            throw new FormulaException("Unexpected character '{$ch}' at position {$i}");
        }

        return $tokens;
    }

    /**
     * Reads a field path starting at the '$' at position $i (advanced by reference).
     * Path: ident, optionally followed by any mix of ".ident" and "[ident]".
     */
    private static function readFieldPath(string $input, int &$i): string
    {
        $len = strlen($input);
        $i++; // consume '$'
        $start = $i;
        if ($i >= $len || ! (ctype_alpha($input[$i]) || ctype_digit($input[$i]) || $input[$i] === '_')) {
            throw new FormulaException("Expected a field name after '$' at position {$i}");
        }
        while ($i < $len && (ctype_alnum($input[$i]) || $input[$i] === '_')) {
            $i++;
        }
        $path = substr($input, $start, $i - $start);

        while ($i < $len) {
            if ($input[$i] === '.') {
                $j = $i + 1;
                $segStart = $j;
                while ($j < $len && (ctype_alnum($input[$j]) || $input[$j] === '_')) {
                    $j++;
                }
                if ($j === $segStart) {
                    break; // trailing dot — let the parser complain about the stray token
                }
                $path .= '.'.substr($input, $segStart, $j - $segStart);
                $i = $j;

                continue;
            }
            if ($input[$i] === '[') {
                $end = strpos($input, ']', $i + 1);
                if ($end === false) {
                    throw new FormulaException('Unterminated row reference in field path');
                }
                $path .= substr($input, $i, $end - $i + 1);
                $i = $end + 1;

                continue;
            }
            break;
        }

        return $path;
    }
}
