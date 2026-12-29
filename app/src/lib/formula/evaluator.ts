/**
 * Evaluator — port of api/app/Forms/Formula/Evaluator.php.
 * Null semantics per docs/formula-spec.md; both implementations run the shared
 * vectors in tests/formula-vectors.json.
 */

import { parse, type AstNode } from './parser';

export interface FormulaContext {
  resolve(path: string[]): unknown;
  prev(fieldKey: string): unknown;
  churchCount(type: string): number;
  statsMetric(fieldKey: string): unknown;
  monthlySum(fieldKey: string): unknown;
  prevYear(fieldKey: string): unknown;
  churchStatCount(): number;
  deptReportsCount(): number;
}

/** Reference implementation of FormulaContext over plain objects (same shape as ArrayContext in PHP). */
export function createArrayContext(
  values: Record<string, unknown>,
  prev: Record<string, unknown> = {},
  churchCounts: Record<string, number> = {},
  statsMetrics: Record<string, unknown> = {},
  monthlySums: Record<string, unknown> = {},
  blankAsZero = false,
): FormulaContext {
  return {
    resolve(path: string[]): unknown {
      // blank_as_zero: scalar leaf references resolve to 0 instead of null.
      if (path.length === 1) return values[path[0]] ?? (blankAsZero ? 0 : null);
      if (path.length === 2) {
        const rows = values[path[0]];
        if (!rows || typeof rows !== 'object' || Array.isArray(rows)) return null;
        return Object.entries(rows as Record<string, Record<string, unknown>>)
          .filter(([key]) => key !== '_totals')
          .map(([, row]) => (row && typeof row === 'object' ? (row[path[1]] ?? null) : null));
      }
      if (path.length === 3) {
        const rows = values[path[0]] as Record<string, Record<string, unknown>> | null;
        const row = rows && typeof rows === 'object' ? rows[path[1]] : null;
        return row && typeof row === 'object' ? (row[path[2]] ?? null) : null;
      }
      return null;
    },
    prev: (fieldKey) => prev[fieldKey] ?? null,
    churchCount: (type) => churchCounts[type] ?? 0,
    statsMetric: (fieldKey) => statsMetrics[fieldKey] ?? null,
    monthlySum: (fieldKey) => monthlySums[fieldKey] ?? null,
    // Client-side recalc has no cross-submission/system context — the server
    // re-evaluates these authoritatively on save; keep the draft responsive.
    prevYear: () => null,
    churchStatCount: () => 0,
    deptReportsCount: () => 0,
  };
}

export function evaluateString(expression: string, context: FormulaContext): unknown {
  return evaluate(parse(expression), context);
}

export function evaluate(node: AstNode, context: FormulaContext): unknown {
  switch (node.type) {
    case 'num':
    case 'str':
    case 'bool':
      return node.value;
    case 'null':
      return null;
    case 'field':
      return context.resolve(node.path);
    case 'neg': {
      const v = evaluate(node.operand, context);
      return v === null ? null : -num(v);
    }
    case 'arith':
      return evalArith(node, context);
    case 'cmp':
      return evalCmp(node, context);
    case 'and': {
      const l = evaluate(node.left, context);
      const r = evaluate(node.right, context);
      if (l === null || r === null) return null;
      return truthy(l) && truthy(r);
    }
    case 'or': {
      const l = evaluate(node.left, context);
      const r = evaluate(node.right, context);
      if (l === null || r === null) return null;
      return truthy(l) || truthy(r);
    }
    case 'not': {
      const v = evaluate(node.operand, context);
      return v === null ? null : !truthy(v);
    }
    case 'call':
      return evalCall(node, context);
  }
}

function evalArith(node: Extract<AstNode, { type: 'arith' }>, context: FormulaContext): number | null {
  const l = evaluate(node.left, context);
  const r = evaluate(node.right, context);
  if (l === null || r === null) return null;
  const ln = num(l);
  const rn = num(r);
  switch (node.op) {
    case '+':
      return ln + rn;
    case '-':
      return ln - rn;
    case '*':
      return ln * rn;
    case '/':
      return rn === 0 ? null : ln / rn;
    default:
      throw new Error(`Unknown operator '${node.op}'`);
  }
}

function evalCmp(node: Extract<AstNode, { type: 'cmp' }>, context: FormulaContext): boolean | null {
  const l = evaluate(node.left, context);
  const r = evaluate(node.right, context);
  if (l === null || r === null) return null;
  switch (node.op) {
    case '=':
      return looseEq(l, r);
    case '!=':
      return !looseEq(l, r);
    case '<':
      return compare(l, r) < 0;
    case '<=':
      return compare(l, r) <= 0;
    case '>':
      return compare(l, r) > 0;
    case '>=':
      return compare(l, r) >= 0;
    default:
      throw new Error(`Unknown comparison '${node.op}'`);
  }
}

function looseEq(a: unknown, b: unknown): boolean {
  if (typeof a === typeof b) return a === b;
  if (typeof a === 'number' || typeof b === 'number') {
    const na = typeof a === 'number' ? a : typeof a === 'string' && a.trim() !== '' ? Number(a) : NaN;
    const nb = typeof b === 'number' ? b : typeof b === 'string' && b.trim() !== '' ? Number(b) : NaN;
    return !Number.isNaN(na) && !Number.isNaN(nb) && na === nb;
  }
  return a === b;
}

function compare(a: unknown, b: unknown): number {
  if (typeof a === 'number' && typeof b === 'number') return a - b;
  return String(a) < String(b) ? -1 : String(a) > String(b) ? 1 : 0;
}

function evalCall(node: Extract<AstNode, { type: 'call' }>, context: FormulaContext): unknown {
  const { name, args } = node;

  if (name === 'prev' || name === 'prev_year') {
    const ref = args[0];
    if (!ref || ref.type !== 'field' || ref.path.length !== 1) {
      throw new Error(`${name}() takes one plain field reference`);
    }
    return name === 'prev' ? context.prev(ref.path[0]) : context.prevYear(ref.path[0]);
  }
  if (name === 'church_stat_count') return context.churchStatCount();
  if (name === 'dept_reports_count') return context.deptReportsCount();
  if (name === 'church_count') {
    const type = args[0] ? evaluate(args[0], context) : null;
    return context.churchCount(String(type ?? 'organised'));
  }
  if (name === 'stats_metric') {
    const key = args[0] ? evaluate(args[0], context) : null;
    return key === null ? null : context.statsMetric(String(key));
  }
  if (name === 'monthly_sum') {
    const key = args[0] ? evaluate(args[0], context) : null;
    return key === null ? null : context.monthlySum(String(key));
  }

  const values = args.map((a) => evaluate(a, context));

  switch (name) {
    case 'sum':
      return fnSum(values);
    case 'sumcol':
      return fnSum([values[0] ?? null]);
    case 'count':
      return fnCount(values[0] ?? null);
    case 'countif':
      return fnCountIf(values);
    case 'countdistinct':
      return fnCountDistinct(values[0] ?? null);
    case 'min':
      return fnMinMax(values, 'min');
    case 'max':
      return fnMinMax(values, 'max');
    case 'round':
      return fnRound(values);
    case 'abs':
      return values[0] == null ? null : Math.abs(num(values[0]));
    case 'if':
      return fnIf(values);
    case 'pct':
      return fnPct(values);
    case 'blank':
      return fnBlank(values[0] ?? null);
    default:
      throw new Error(`Unknown function '${name}'`);
  }
}

function flatten(value: unknown): unknown[] {
  if (Array.isArray(value)) return value.flatMap(flatten);
  return [value];
}

function fnSum(args: unknown[]): number | null {
  let total = 0;
  let seen = false;
  for (const arg of args) {
    for (const v of flatten(arg)) {
      if (v !== null && v !== undefined) {
        total += num(v);
        seen = true;
      }
    }
  }
  return seen ? total : null;
}

function fnCount(value: unknown): number | null {
  if (value === null || value === undefined) return null;
  if (!Array.isArray(value)) return 1;
  return flatten(value).filter((v) => v !== null && v !== undefined).length;
}

function fnCountIf(args: unknown[]): number | null {
  const collection = args[0] ?? null;
  if (collection === null) return null;
  let count = 0;
  for (const v of flatten(collection)) {
    if (v === null || v === undefined) continue;
    if (args.length === 2) {
      if (looseEq(v, args[1])) count++;
    } else {
      const op = String(args[1] ?? '=');
      const target = args[2] ?? null;
      const hit =
        op === '=' ? looseEq(v, target)
        : op === '!=' ? !looseEq(v, target)
        : op === '<' ? compare(v, target) < 0
        : op === '<=' ? compare(v, target) <= 0
        : op === '>' ? compare(v, target) > 0
        : op === '>=' ? compare(v, target) >= 0
        : (() => { throw new Error(`Unknown countif comparison '${op}'`); })();
      if (hit) count++;
    }
  }
  return count;
}

function fnCountDistinct(value: unknown): number | null {
  if (value === null || value === undefined) return null;
  if (!Array.isArray(value)) return 1;
  const seen: unknown[] = [];
  for (const v of flatten(value)) {
    if (v === null || v === undefined || seen.some((s) => sameEntry(s, v))) continue;
    seen.push(v);
  }
  return seen.length;
}

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);

/** L322.1: a record, such as a giver, is one entry: by its `id` when both have one, else by all its keys and values. */
function sameEntry(a: unknown, b: unknown): boolean {
  if (!isRecord(a) || !isRecord(b)) return looseEq(a, b);
  if (a.id != null && b.id != null) return looseEq(a.id, b.id);
  return same(a, b);
}

/** All keys and values equal, whatever their order. */
function same(a: unknown, b: unknown): boolean {
  if (typeof a !== 'object' || typeof b !== 'object' || a === null || b === null) return a === b;
  const keys = Object.keys(a);
  return keys.length === Object.keys(b).length
    && keys.every((k) => Object.hasOwn(b, k) && same((a as Record<string, unknown>)[k], (b as Record<string, unknown>)[k]));
}

function fnMinMax(args: unknown[], which: 'min' | 'max'): number | null {
  const values: number[] = [];
  for (const arg of args) {
    for (const v of flatten(arg)) {
      if (v !== null && v !== undefined) values.push(num(v));
    }
  }
  if (!values.length) return null;
  return which === 'min' ? Math.min(...values) : Math.max(...values);
}

function fnRound(args: unknown[]): number | null {
  const value = args[0] ?? null;
  if (value === null) return null;
  const digits = Number(args[1] ?? 0);
  // Half away from zero (Math.round in JS rounds half toward +Infinity).
  const factor = 10 ** digits;
  const v = num(value) * factor;
  return (v < 0 ? -Math.round(-v) : Math.round(v)) / factor;
}

function fnIf(args: unknown[]): unknown {
  const cond = args[0] ?? null;
  if (cond === null) return null;
  return truthy(cond) ? args[1] ?? null : args[2] ?? null;
}

function fnPct(args: unknown[]): number | null {
  const a = args[0] ?? null;
  const b = args[1] ?? null;
  if (a === null || b === null || num(b) === 0) return null;
  return (num(a) / num(b)) * 100;
}

function fnBlank(value: unknown): boolean {
  return value === null || value === undefined || value === '' || (Array.isArray(value) && value.length === 0);
}

function num(value: unknown): number {
  if (typeof value === 'number') return value;
  if (typeof value === 'boolean') return value ? 1 : 0;
  if (typeof value === 'string' && value.trim() !== '' && !Number.isNaN(Number(value))) return Number(value);
  throw new Error(`Expected a number, got ${typeof value}`);
}

function truthy(value: unknown): boolean {
  if (value === null || value === undefined || value === false || value === '') return false;
  if (Array.isArray(value) && value.length === 0) return false;
  return Boolean(value);
}
