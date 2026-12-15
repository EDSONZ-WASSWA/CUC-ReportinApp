/**
 * Recursive-descent parser — port of api/app/Forms/Formula/Parser.php.
 * Produces the same AST shapes as the PHP parser.
 */

import { tokenize, type Token } from './lexer';

export type AstNode =
  | { type: 'num'; value: number }
  | { type: 'str'; value: string }
  | { type: 'bool'; value: boolean }
  | { type: 'null' }
  | { type: 'field'; path: string[] }
  | { type: 'neg'; operand: AstNode }
  | { type: 'arith'; op: string; left: AstNode; right: AstNode }
  | { type: 'cmp'; op: string; left: AstNode; right: AstNode }
  | { type: 'and' | 'or'; left: AstNode; right: AstNode }
  | { type: 'not'; operand: AstNode }
  | { type: 'call'; name: string; args: AstNode[] };

const KNOWN_FUNCTIONS = new Set([
  'sum', 'sumcol', 'count', 'countif', 'min', 'max', 'round', 'abs',
  'if', 'pct', 'prev', 'church_count', 'blank', 'stats_metric',
  'countdistinct', 'monthly_sum', 'prev_year', 'church_stat_count', 'dept_reports_count',
]);

export function parse(expression: string): AstNode {
  if (expression.trim() === '') throw new Error('Empty expression');
  const parser = new Parser(tokenize(expression));
  const ast = parser.parseOr();
  if (!parser.atEnd()) throw new Error('Unexpected trailing input in expression');
  return ast;
}

class Parser {
  private pos = 0;
  constructor(private readonly tokens: Token[]) {}

  atEnd(): boolean {
    return this.pos === this.tokens.length;
  }

  parseOr(): AstNode {
    let left = this.parseAnd();
    while (this.isKeyword('or')) {
      this.pos++;
      left = { type: 'or', left, right: this.parseAnd() };
    }
    return left;
  }

  private parseAnd(): AstNode {
    let left = this.parseNot();
    while (this.isKeyword('and')) {
      this.pos++;
      left = { type: 'and', left, right: this.parseNot() };
    }
    return left;
  }

  private parseNot(): AstNode {
    if (this.isKeyword('not')) {
      this.pos++;
      return { type: 'not', operand: this.parseNot() };
    }
    return this.parseComparison();
  }

  private parseComparison(): AstNode {
    const left = this.parseAdditive();
    const token = this.peek();
    if (token?.type === 'op' && ['=', '==', '!=', '<', '<=', '>', '>='].includes(token.value)) {
      this.pos++;
      return { type: 'cmp', op: token.value === '==' ? '=' : token.value, left, right: this.parseAdditive() };
    }
    return left;
  }

  private parseAdditive(): AstNode {
    let left = this.parseMultiplicative();
    let token = this.peek();
    while (token?.type === 'op' && (token.value === '+' || token.value === '-')) {
      this.pos++;
      left = { type: 'arith', op: token.value, left, right: this.parseMultiplicative() };
      token = this.peek();
    }
    return left;
  }

  private parseMultiplicative(): AstNode {
    let left = this.parseUnary();
    let token = this.peek();
    while (token?.type === 'op' && (token.value === '*' || token.value === '/')) {
      this.pos++;
      left = { type: 'arith', op: token.value, left, right: this.parseUnary() };
      token = this.peek();
    }
    return left;
  }

  private parseUnary(): AstNode {
    const token = this.peek();
    if (token?.type === 'op' && token.value === '-') {
      this.pos++;
      return { type: 'neg', operand: this.parseUnary() };
    }
    return this.parsePrimary();
  }

  private parsePrimary(): AstNode {
    const token = this.peek();
    if (!token) throw new Error('Unexpected end of expression');

    if (token.type === 'num') {
      this.pos++;
      return { type: 'num', value: parseFloat(token.value) };
    }
    if (token.type === 'str') {
      this.pos++;
      return { type: 'str', value: token.value };
    }
    if (token.type === 'field') {
      this.pos++;
      return { type: 'field', path: splitPath(token.value) };
    }
    if (token.type === 'ident') {
      const lower = token.value.toLowerCase();
      if (lower === 'true' || lower === 'false') {
        this.pos++;
        return { type: 'bool', value: lower === 'true' };
      }
      if (lower === 'null') {
        this.pos++;
        return { type: 'null' };
      }
      const next = this.tokens[this.pos + 1];
      if (next?.type === 'punct' && next.value === '(') {
        return this.parseFunctionCall(lower);
      }
      throw new Error(`Unexpected identifier '${token.value}'`);
    }
    if (token.type === 'punct' && token.value === '(') {
      this.pos++;
      const inner = this.parseOr();
      this.expect(')');
      return inner;
    }

    throw new Error(`Unexpected token '${token.value}'`);
  }

  private parseFunctionCall(name: string): AstNode {
    if (!KNOWN_FUNCTIONS.has(name)) throw new Error(`Unknown function '${name}'`);
    this.pos += 2; // ident + '('
    const args: AstNode[] = [];
    let token = this.peek();
    if (!(token?.type === 'punct' && token.value === ')')) {
      args.push(this.parseOr());
      while ((token = this.peek()) !== undefined && token.type === 'punct' && token.value === ',') {
        this.pos++;
        args.push(this.parseOr());
      }
    }
    this.expect(')');
    return { type: 'call', name, args };
  }

  private expect(punct: string): void {
    const token = this.peek();
    if (!(token?.type === 'punct' && token.value === punct)) throw new Error(`Expected '${punct}'`);
    this.pos++;
  }

  private peek(): Token | undefined {
    return this.tokens[this.pos];
  }

  private isKeyword(word: string): boolean {
    const token = this.peek();
    return token?.type === 'ident' && token.value.toLowerCase() === word;
  }
}

function splitPath(raw: string): string[] {
  const cell = /^([a-zA-Z0-9_]+)\[([a-zA-Z0-9_]+)\]\.([a-zA-Z0-9_]+)$/.exec(raw);
  if (cell) return [cell[1], cell[2], cell[3]];
  const col = /^([a-zA-Z0-9_]+)\.([a-zA-Z0-9_]+)$/.exec(raw);
  if (col) return [col[1], col[2]];
  return [raw];
}
