/**
 * Hands a started payment from `startOrderPayment` (a plain function called
 * by the card) to the one payment sheet the app renders (3-15,
 * `PaymentSheetHost`), and its result back. One sheet at a time; with no host
 * mounted (native today) nothing opens.
 */
import type { PaymentSession } from './paymentFlow';

export type PaymentSheetResult = 'submitted' | 'cancelled';

export type PaymentSheetRequest = {
  session: PaymentSession;
  /** The chat the card is in, so a redirect check returns there. */
  chatId: string | null;
  finish: (result: PaymentSheetResult) => void;
};

let current: PaymentSheetRequest | null = null;
let hosts = 0;
const listeners = new Set<() => void>();

function emit() {
  listeners.forEach((listener) => listener());
}

export function getPaymentSheetRequest(): PaymentSheetRequest | null {
  return current;
}

export function subscribePaymentSheet(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** The host says it is mounted; the returned function says it is gone (an open sheet counts as closed). */
export function registerPaymentSheetHost(): () => void {
  hosts += 1;
  return () => {
    hosts -= 1;
    if (hosts === 0) current?.finish('cancelled');
  };
}

export function hasPaymentSheetHost(): boolean {
  return hosts > 0;
}

/** Opens the sheet and resolves when it closes. A second request while one is open is refused (`cancelled`). */
export function openPaymentSheet(session: PaymentSession, chatId: string | null): Promise<PaymentSheetResult> {
  if (hosts === 0 || current) {
    return Promise.resolve('cancelled');
  }
  return new Promise<PaymentSheetResult>((resolve) => {
    const request: PaymentSheetRequest = {
      session,
      chatId,
      finish: (result) => {
        if (current !== request) return;
        current = null;
        emit();
        resolve(result);
      },
    };
    current = request;
    emit();
  });
}
