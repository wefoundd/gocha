import { createJumpHold } from '../src/chat/jumpHold';

describe('jump hold (4-05 jump to message)', () => {
  it('does not hold before any jump', () => {
    expect(createJumpHold(1000).isHolding(0, 'm9')).toBe(false);
  });

  it('holds while the jump settles, even if a message arrives', () => {
    const hold = createJumpHold(1000);
    hold.start(0, 'm9');
    expect(hold.isHolding(500, 'm9')).toBe(true);
    expect(hold.isHolding(900, 'm10')).toBe(true);
  });

  it('keeps holding after it settled while no newer message arrives', () => {
    const hold = createJumpHold(1000);
    hold.start(0, 'm9');
    // Late row measurements: the jumped-to message stays in view.
    expect(hold.isHolding(5000, 'm9')).toBe(true);
  });

  it('ends for good when a newer message arrives after it settled', () => {
    const hold = createJumpHold(1000);
    hold.start(0, 'm9');
    expect(hold.isHolding(1500, 'm10')).toBe(false);
    // The newest is followed from now on, also for the next ones.
    expect(hold.isHolding(1600, 'm10')).toBe(false);
    expect(hold.isHolding(1700, 'm11')).toBe(false);
  });

  it('ends when the user scrolls or sends', () => {
    const hold = createJumpHold(1000);
    hold.start(0, 'm9');
    hold.release();
    expect(hold.isHolding(100, 'm9')).toBe(false);
  });

  it('a second jump holds again', () => {
    const hold = createJumpHold(1000);
    hold.start(0, 'm9');
    hold.release();
    hold.start(2000, 'm12');
    expect(hold.isHolding(2500, 'm13')).toBe(true);
    expect(hold.isHolding(3500, 'm12')).toBe(true);
    expect(hold.isHolding(3500, 'm13')).toBe(false);
  });
});
