<?php

namespace App\Forms\Formula;

/**
 * Recursive-descent parser per docs/formula-spec.md. Produces an AST of arrays:
 * ['type' => ..., ...]. Keeping nodes as plain arrays makes the grammar trivial
 * to port to TypeScript — the two parsers must produce the same shapes.
 */
final class Parser
{
    private const KNOWN_FUNCTIONS = [
        'sum', 'sumcol', 'count', 'countif', 'min', 'max', 'round', 'abs',
        'if', 'pct', 'prev', 'prev_year', 'church_count', 'blank', 'stats_metric',
        'countdistinct', 'monthly_sum', 'church_stat_count', 'dept_reports_count',
    ];

    /** @param list<array{type: string, value: string}> $tokens */
    public function __construct(
        private readonly array $tokens,
        private int $pos = 0,
    ) {}

    /** @return array<string, mixed> */
    public static function parse(string $expression): array
    {
        if (trim($expression) === '') {
            throw new FormulaException('Empty expression');
        }
        $parser = new self(Lexer::tokenize($expression));
        $ast = $parser->parseOr();
        if ($parser->pos !== count($parser->tokens)) {
            throw new FormulaException('Unexpected trailing input in expression');
        }

        return $ast;
    }

    /** @return array<string, mixed> */
    private function parseOr(): array
    {
        $left = $this->parseAnd();
        while ($this->isKeyword('or')) {
            $this->pos++;
            $left = ['type' => 'or', 'left' => $left, 'right' => $this->parseAnd()];
        }

        return $left;
    }

    /** @return array<string, mixed> */
    private function parseAnd(): array
    {
        $left = $this->parseNot();
        while ($this->isKeyword('and')) {
            $this->pos++;
            $left = ['type' => 'and', 'left' => $left, 'right' => $this->parseNot()];
        }

        return $left;
    }

    /** @return array<string, mixed> */
    private function parseNot(): array
    {
        if ($this->isKeyword('not')) {
            $this->pos++;

            return ['type' => 'not', 'operand' => $this->parseNot()];
        }

        return $this->parseComparison();
    }

    /** @return array<string, mixed> */
    private function parseComparison(): array
    {
        $left = $this->parseAdditive();
        $token = $this->peek();
        if ($token && $token['type'] === 'op' && in_array($token['value'], ['=', '==', '!=', '<', '<=', '>', '>='], true)) {
            $this->pos++;

            return ['type' => 'cmp', 'op' => $token['value'] === '==' ? '=' : $token['value'], 'left' => $left, 'right' => $this->parseAdditive()];
        }

        return $left;
    }

    /** @return array<string, mixed> */
    private function parseAdditive(): array
    {
        $left = $this->parseMultiplicative();
        while (($token = $this->peek()) && $token['type'] === 'op' && ($token['value'] === '+' || $token['value'] === '-')) {
            $this->pos++;
            $left = ['type' => 'arith', 'op' => $token['value'], 'left' => $left, 'right' => $this->parseMultiplicative()];
        }

        return $left;
    }

    /** @return array<string, mixed> */
    private function parseMultiplicative(): array
    {
        $left = $this->parseUnary();
        while (($token = $this->peek()) && $token['type'] === 'op' && ($token['value'] === '*' || $token['value'] === '/')) {
            $this->pos++;
            $left = ['type' => 'arith', 'op' => $token['value'], 'left' => $left, 'right' => $this->parseUnary()];
        }

        return $left;
    }

    /** @return array<string, mixed> */
    private function parseUnary(): array
    {
        $token = $this->peek();
        if ($token && $token['type'] === 'op' && $token['value'] === '-') {
            $this->pos++;

            return ['type' => 'neg', 'operand' => $this->parseUnary()];
        }

        return $this->parsePrimary();
    }

    /** @return array<string, mixed> */
    private function parsePrimary(): array
    {
        $token = $this->peek();
        if (! $token) {
            throw new FormulaException('Unexpected end of expression');
        }

        if ($token['type'] === 'num') {
            $this->pos++;

            return ['type' => 'num', 'value' => $token['value'] + 0];
        }
        if ($token['type'] === 'str') {
            $this->pos++;

            return ['type' => 'str', 'value' => $token['value']];
        }
        if ($token['type'] === 'field') {
            $this->pos++;

            return ['type' => 'field', 'path' => self::splitPath($token['value'])];
        }
        if ($token['type'] === 'ident') {
            $lower = strtolower($token['value']);
            if ($lower === 'true' || $lower === 'false') {
                $this->pos++;

                return ['type' => 'bool', 'value' => $lower === 'true'];
            }
            if ($lower === 'null') {
                $this->pos++;

                return ['type' => 'null'];
            }
            $next = $this->tokens[$this->pos + 1] ?? null;
            if ($next && $next['type'] === 'punct' && $next['value'] === '(') {
                return $this->parseFunctionCall($lower);
            }
            throw new FormulaException("Unexpected identifier '{$token['value']}'");
        }
        if ($token['type'] === 'punct' && $token['value'] === '(') {
            $this->pos++;
            $inner = $this->parseOr();
            $this->expect(')');

            return $inner;
        }

        throw new FormulaException("Unexpected token '{$token['value']}'");
    }

    /** @return array<string, mixed> */
    private function parseFunctionCall(string $name): array
    {
        if (! in_array($name, self::KNOWN_FUNCTIONS, true)) {
            throw new FormulaException("Unknown function '{$name}'");
        }
        $this->pos += 2; // ident + '('
        $args = [];
        $token = $this->peek();
        if (! ($token && $token['type'] === 'punct' && $token['value'] === ')')) {
            $args[] = $this->parseOr();
            while (($token = $this->peek()) && $token['type'] === 'punct' && $token['value'] === ',') {
                $this->pos++;
                $args[] = $this->parseOr();
            }
        }
        $this->expect(')');

        return ['type' => 'call', 'name' => $name, 'args' => $args];
    }

    private function expect(string $punct): void
    {
        $token = $this->peek();
        if (! ($token && $token['type'] === 'punct' && $token['value'] === $punct)) {
            throw new FormulaException("Expected '{$punct}'");
        }
        $this->pos++;
    }

    /** @return array{type: string, value: string}|null */
    private function peek(): ?array
    {
        return $this->tokens[$this->pos] ?? null;
    }

    private function isKeyword(string $word): bool
    {
        $token = $this->peek();

        return $token !== null && $token['type'] === 'ident' && strtolower($token['value']) === $word;
    }

    /**
     * Splits a raw field path into segments: 'a1' -> ['a1'], 't.v' -> ['t', 'v'],
     * 't[r2].v' -> ['t', 'r2', 'v'].
     *
     * @return list<string>
     */
    private static function splitPath(string $raw): array
    {
        if (preg_match('/^([a-zA-Z0-9_]+)\[([a-zA-Z0-9_]+)\]\.([a-zA-Z0-9_]+)$/', $raw, $m)) {
            return [$m[1], $m[2], $m[3]];
        }
        if (preg_match('/^([a-zA-Z0-9_]+)\.([a-zA-Z0-9_]+)$/', $raw, $m)) {
            return [$m[1], $m[2]];
        }

        return [$raw];
    }
}
