/**
 * Web twin of `useKeyboardInset`: browsers move or resize their own viewport
 * for the on-screen keyboard, so nothing is added under the content.
 */
export function useKeyboardInset(): number {
  return 0;
}
