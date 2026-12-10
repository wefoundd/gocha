import { MessageStore } from '../src/chat/messageStore';
import type { ChatMessage } from '../src/chat/types';

const CHAT = '7';

function msg(id: string, sequence: number | undefined, extra: Partial<ChatMessage> = {}): ChatMessage {
  return {
    id,
    ...(sequence !== undefined ? { sequence } : {}),
    type: 'text',
    text: `m${id}`,
    sentAt: '10:00',
    isOutgoing: false,
    status: 'sent',
    ...extra,
  };
}

function ids(store: MessageStore): string[] {
  return store.get(CHAT).map((message) => message.id);
}

describe('MessageStore', () => {
  it('keeps one copy per message id', () => {
    const store = new MessageStore();
    expect(store.upsert(CHAT, [msg('1', 1), msg('2', 2)])).toHaveLength(2);
    // The same message again (socket event, then a fetch): nothing is added.
    expect(store.upsert(CHAT, [msg('2', 2)])).toHaveLength(0);
    expect(store.upsert(CHAT, [msg('2', 2), msg('3', 3)])).toHaveLength(1);
    expect(ids(store)).toEqual(['1', '2', '3']);
  });

  it('does not notify or replace the list when a fetch changes nothing', () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('1', 1), msg('2', 2)]);
    const before = store.get(CHAT);
    const listener = jest.fn();
    store.subscribe(CHAT, listener);

    store.upsert(CHAT, [msg('1', 1), msg('2', 2)]);

    expect(store.get(CHAT)).toBe(before);
    expect(listener).not.toHaveBeenCalled();
  });

  it('only notifies the chat that changed', () => {
    const store = new MessageStore();
    const here = jest.fn();
    const elsewhere = jest.fn();
    store.subscribe(CHAT, here);
    store.subscribe('8', elsewhere);

    store.upsert(CHAT, [msg('1', 1)]);

    expect(here).toHaveBeenCalledTimes(1);
    expect(elsewhere).not.toHaveBeenCalled();
  });

  it('orders by sequence and takes the sequence from the latest copy', () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('1', 1), msg('2', 2), msg('3', 3)]);
    // After a server repair message 1 moved up, past message 3.
    store.upsert(CHAT, [msg('1', 5)]);

    expect(ids(store)).toEqual(['2', '3', '1']);
    expect(store.get(CHAT)[2].sequence).toBe(5);
    expect(store.highestSequence(CHAT)).toBe(5);
  });

  it('keeps messages that only exist on this device after the numbered ones', () => {
    const store = new MessageStore();
    store.addOptimistic(CHAT, msg('pending-1', undefined, { isOutgoing: true }));
    store.upsert(CHAT, [msg('4', 4), msg('3', 3)]);
    expect(ids(store)).toEqual(['3', '4', 'pending-1']);
  });

  it('swaps an optimistic message for the server copy from the send answer', () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('1', 1)]);
    store.addOptimistic(CHAT, msg('pending-1', undefined, { isOutgoing: true, replyToId: '1' }));

    store.resolveOptimistic(CHAT, 'pending-1', msg('2', 2, { isOutgoing: true }));

    expect(ids(store)).toEqual(['1', '2']);
    // What only this device knew about the message survives the swap.
    expect(store.get(CHAT)[1].replyToId).toBe('1');
  });

  it('does not show a message twice when the socket echo beats the send answer', () => {
    const store = new MessageStore();
    store.addOptimistic(CHAT, msg('pending-1', undefined, { isOutgoing: true }));

    // The echo of our own message arrives while the POST is still unanswered.
    expect(store.upsert(CHAT, [msg('2', 2, { isOutgoing: true })], { echo: true })).toHaveLength(0);
    expect(ids(store)).toEqual(['pending-1']);

    store.resolveOptimistic(CHAT, 'pending-1', msg('2', 2, { isOutgoing: true }));
    expect(ids(store)).toEqual(['2']);
  });

  it('shows an echo that was held once the send is answered, even when it failed', () => {
    const store = new MessageStore();
    store.addOptimistic(CHAT, msg('pending-1', undefined, { isOutgoing: true }));
    // Sent from this account's other device, or saved although our request timed out.
    store.upsert(CHAT, [msg('9', 9, { isOutgoing: true })], { echo: true });
    // Incoming messages are never held.
    store.upsert(CHAT, [msg('8', 8)], { echo: true });
    expect(ids(store)).toEqual(['8', 'pending-1']);

    store.removeWhere(CHAT, (message) => message.id === 'pending-1');
    store.endSend(CHAT, 'pending-1');

    expect(ids(store)).toEqual(['8', '9']);
  });

  it('never brings back a message deleted on this device', () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('1', 1), msg('2', 2)]);
    store.remove(CHAT, '2');

    store.upsert(CHAT, [msg('1', 1), msg('2', 2)]);
    store.reconcilePage(CHAT, { messages: [msg('1', 1), msg('2', 2)], hasMore: false, oldestSequence: 1 }, store.heldIds(CHAT));
    expect(ids(store)).toEqual(['1']);

    // The server refused the delete: the next copy may come back.
    store.allowAgain('2');
    store.upsert(CHAT, [msg('2', 2)]);
    expect(ids(store)).toEqual(['1', '2']);
  });

  it('applies receipts to own messages up to the sequence, and never backwards', () => {
    const store = new MessageStore();
    store.upsert(CHAT, [
      msg('1', 1, { isOutgoing: true }),
      msg('2', 2),
      msg('3', 3, { isOutgoing: true }),
      msg('4', 4, { isOutgoing: true }),
    ]);

    store.applyReceipt(CHAT, 'read', 3);
    store.applyReceipt(CHAT, 'delivered', 4);

    expect(store.get(CHAT).map((message) => message.status)).toEqual([
      'read',
      'sent', // someone else's message has no receipt
      'read', // a later "delivered" does not undo "read"
      'delivered',
    ]);
  });

  it('holds only echoes that could be the pending send, so a long upload hides nothing else', () => {
    const store = new MessageStore();
    // A voice note is uploading on this device.
    store.addOptimistic(CHAT, msg('pending-voice', undefined, { isOutgoing: true, type: 'voice' }));

    // A text sent from this account's other device: not the upload, shown at once.
    expect(store.upsert(CHAT, [msg('5', 5, { isOutgoing: true })], { echo: true })).toHaveLength(1);
    // The upload's own echo is held until its answer names it.
    expect(
      store.upsert(CHAT, [msg('6', 6, { isOutgoing: true, type: 'voice' })], { echo: true }),
    ).toHaveLength(0);
    expect(ids(store)).toEqual(['5', 'pending-voice']);

    store.resolveOptimistic(CHAT, 'pending-voice', msg('6', 6, { isOutgoing: true, type: 'voice' }));
    expect(ids(store)).toEqual(['5', '6']);
  });
});
