import { describe, expect, it } from 'vitest';

import { defaultPreviewPane, PANE_WEIGHTS, previewLayout, THREE_PANES_MIN } from '../src/features/builder/paneLayout';

describe('L166: preview panes follow the measured content width', () => {
  it('uses tabs at 1239 px and three panes at 1240 px', () => {
    expect(THREE_PANES_MIN).toBe(1240);
    expect(previewLayout(1239).three).toBe(false);
    expect(previewLayout(1240).three).toBe(true);
    expect(previewLayout(1000).three).toBe(false);
  });
  it('without the paper pane the panes start at 900 px', () => {
    expect(previewLayout(899, false).three).toBe(false);
    expect(previewLayout(900, false).three).toBe(true);
  });
  it('gives the paper the most room: phone 1, computer 1.2, paper 1.4', () => {
    expect(PANE_WEIGHTS).toEqual({ phone: 1, pc: 1.2, paper: 1.4 });
  });
  it('opens the owner review on Paper and the builder on Phone', () => {
    expect(defaultPreviewPane('review')).toBe('paper');
    expect(defaultPreviewPane('builder')).toBe('phone');
  });
});
