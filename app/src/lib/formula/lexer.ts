/**
 * Tokeniser for the formula language — port of api/app/Forms/Formula/Lexer.php.
 * Must stay in lockstep with the PHP implementation (docs/formula-spec.md).
 */

export type Token = { type: 'num' | 'str' | 'ident' | 'field' | 'op' | 'punct'; value: string };

const OPERATORS = ['<=', '>=', '!=', '==', '=', '<', '>', '+', '-', '*', '/'];

const isDigit = (ch: string) => ch >= '0' && ch <= '9';
const isAlpha = (ch: string) => (ch >= 'a' && ch <= 'z') || (ch >= 'A' && ch <= 'Z') || ch === '_';
const isAlnum = (ch: string) => isDigit(ch) || isAlpha(ch);

export function tokenize(input: string): Token[] {
  const tokens: Token[] = [];
  let i = 0;

  while (i < input.length) {
    const ch = input[i];

    if (ch === ' ' || ch === '\t' || ch === '\n' || ch === '\r') {
      i++;
      continue;
    }
    if (ch === '(' || ch === ')' || ch === ',' || ch === '[' || ch === ']' || ch === '.') {
      tokens.push({ type: 'punct', value: ch });
      i++;
      continue;
    }
    if (ch === "'") {
      const end = input.indexOf("'", i + 1);
      if (end === -1) throw new Error('Unterminated string literal');
      tokens.push({ type: 'str', value: input.slice(i + 1, end) });
      i = end + 1;
      continue;
    }
    if (ch === '$') {
      const { path, next } = readFieldPath(input, i);
      tokens.push({ type: 'field', value: path });
      i = next;
      continue;
    }
    if (isDigit(ch) || (ch === '.' && i + 1 < input.length && isDigit(input[i + 1]))) {
      const start = i;
      while (i < input.length && (isDigit(input[i]) || input[i] === '.')) i++;
      tokens.push({ type: 'num', value: input.slice(start, i) });
      continue;
    }
    if (isAlpha(ch)) {
      const start = i;
      while (i < input.length && isAlnum(input[i])) i++;
      tokens.push({ type: 'ident', value: input.slice(start, i) });
      continue;
    }

    const op = OPERATORS.find((o) => input.startsWith(o, i));
    if (op) {
      tokens.push({ type: 'op', value: op });
      i += op.length;
      continue;
    }

    throw new Error(`Unexpected character '${ch}' at position ${i}`);
  }

  return tokens;
}

function readFieldPath(input: string, start: number): { path: string; next: number } {
  let i = start + 1; // consume '$'
  if (i >= input.length || !isAlnum(input[i])) {
    throw new Error(`Expected a field name after '$' at position ${i}`);
  }
  const nameStart = i;
  while (i < input.length && isAlnum(input[i])) i++;
  let path = input.slice(nameStart, i);

  while (i < input.length) {
    if (input[i] === '.') {
      let j = i + 1;
      const segStart = j;
      while (j < input.length && isAlnum(input[j])) j++;
      if (j === segStart) break;
      path += '.' + input.slice(segStart, j);
      i = j;
      continue;
    }
    if (input[i] === '[') {
      const end = input.indexOf(']', i + 1);
      if (end === -1) throw new Error('Unterminated row reference in field path');
      path += input.slice(i, end + 1);
      i = end + 1;
      continue;
    }
    break;
  }

  return { path, next: i };
}
