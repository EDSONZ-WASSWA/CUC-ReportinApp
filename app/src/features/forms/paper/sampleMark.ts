/**
 * The "Sample" watermark (L151, design 4.1): a paper drawn from sample figures by the builder's preview is
 * never a report, so every page of it, on screen and in print, carries a diagonal mark. The mark is part of
 * the page, so Print and Ctrl+P cannot leave it out.
 */
export type SampleMark = { text: string; angleDeg: number };

export function sampleMark(paper: { sample?: boolean | null }, word: string): SampleMark | null {
  return paper.sample ? { text: word.toUpperCase(), angleDeg: -30 } : null;
}
