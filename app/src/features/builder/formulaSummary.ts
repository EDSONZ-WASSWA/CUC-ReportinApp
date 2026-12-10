/**
 * Plain-language summaries of formula ASTs (spec 9.8: "It shows a plain-language
 * summary of every formula"). Field references render as "<label> (key)" when a
 * label resolver is supplied.
 */
import type { AstNode } from '../../lib/formula/parser';
import { parse } from '../../lib/formula/parser';

type LabelOf = (key: string) => string | undefined;

const FUNCTION_NAMES: Record<string, string> = {
  sum: 'the sum of',
  sumcol: 'the sum of column',
  count: 'the count of',
  countif: 'the number of entries where',
  countdistinct: 'the number of distinct values in',
  min: 'the smallest of',
  max: 'the largest of',
  round: 'rounded',
  abs: 'the absolute value of',
  if: 'if',
  pct: 'the percentage of',
  prev: "last period's",
  church_count: 'the number of churches of type',
  blank: 'whether',
  stats_metric: 'the statistical figure for',
  monthly_sum: 'the monthly total of',
};

const OPS: Record<string, string> = {
  '+': ' plus ',
  '-': ' minus ',
  '*': ' times ',
  '/': ' divided by ',
};
const CMPS: Record<string, string> = {
  '=': ' equals ',
  '==': ' equals ',
  '!=': ' does not equal ',
  '<>': ' does not equal ',
  '<': ' is less than ',
  '<=': ' is at most ',
  '>': ' is greater than ',
  '>=': ' is at least ',
};

function fieldName(path: string[], labelOf: LabelOf): string {
  const label = labelOf(path.join('.'));
  const key = path.join('.');
  return label ? `${label} (${key})` : key;
}

export function summarizeAst(node: AstNode, labelOf: LabelOf = () => undefined): string {
  switch (node.type) {
    case 'num':
      return String(node.value);
    case 'str':
      return `"${node.value}"`;
    case 'bool':
      return node.value ? 'true' : 'false';
    case 'null':
      return 'blank';
    case 'field':
      return fieldName(node.path, labelOf);
    case 'neg':
      return `negative ${summarizeAst(node.operand, labelOf)}`;
    case 'arith':
      return `${summarizeAst(node.left, labelOf)}${OPS[node.op] ?? ` ${node.op} `}${summarizeAst(node.right, labelOf)}`;
    case 'cmp':
      return `${summarizeAst(node.left, labelOf)}${CMPS[node.op] ?? ` ${node.op} `}${summarizeAst(node.right, labelOf)}`;
    case 'and':
      return `${summarizeAst(node.left, labelOf)} and ${summarizeAst(node.right, labelOf)}`;
    case 'or':
      return `${summarizeAst(node.left, labelOf)} or ${summarizeAst(node.right, labelOf)}`;
    case 'not':
      return `not (${summarizeAst(node.operand, labelOf)})`;
    case 'call': {
      const name = FUNCTION_NAMES[node.name] ?? node.name;
      if (node.name === 'if' && node.args.length === 3) {
        return `if ${summarizeAst(node.args[0], labelOf)} then ${summarizeAst(node.args[1], labelOf)}, otherwise ${summarizeAst(node.args[2], labelOf)}`;
      }
      if (node.name === 'pct' && node.args.length === 2) {
        return `${summarizeAst(node.args[0], labelOf)} as a percentage of ${summarizeAst(node.args[1], labelOf)}`;
      }
      const inner = node.args.map((a) => summarizeAst(a, labelOf)).join(', ');
      if (node.name === 'blank') return `whether ${inner} is blank`;
      if (node.name === 'countif') return `${name} ${inner}`;
      return `${name} ${inner}`;
    }
    default:
      return '';
  }
}

/** "Sum: …" style summary of a formula string, or an error string when it does not parse. */
export function summarizeFormula(expr: string, labelOf?: LabelOf): { text: string; error: string | null } {
  try {
    return { text: summarizeAst(parse(expr), labelOf), error: null };
  } catch (e) {
    return { text: '', error: e instanceof Error ? e.message : String(e) };
  }
}
