/**
 * The structured card contract (task 2-02, docs/design/structured-card.md).
 * The server sends `message.card` already resolved for this viewer; this file
 * only reads it defensively and decides how to draw it. No type-specific
 * rules live here: a card is drawn from its slots alone.
 */
import type { IconName } from './internal';

/** The highest card contract version this build understands. */
export const SUPPORTED_CARD_VERSION = 1;

/** Card types this build can act on. Others get the read-only fallback. */
export const KNOWN_CARD_TYPES: readonly string[] = ['offer', 'poll', 'rsvp', 'ride', 'order', 'reservation'];

export type CardText = {
  /** i18n key the app resolves; null for user content. */
  labelKey: string | null;
  /** English text, params already filled in: used when the key is unknown. */
  label: string;
  params: Record<string, string | number>;
};

export type CardAction = {
  /** The `act` action, sent back unchanged. */
  id: string;
  choice: string | null;
  labelKey: string | null;
  label: string;
  enabled: boolean;
  style: 'primary' | 'secondary' | 'destructive';
};

export type CardRow = {
  icon: string;
  labelKey: string | null;
  label: string | null;
  text: string;
};

export type CardChoice = {
  id: string;
  action: string;
  labelKey: string | null;
  label: string;
  count: number;
  selected: boolean;
  enabled: boolean;
};

export type CardBadge = {
  key: string;
  labelKey: string | null;
  label: string;
  tone: 'neutral' | 'success' | 'warning' | 'danger' | 'info';
};

export type StructuredCardData = {
  version: number;
  type: string;
  media: { kind: 'image'; url: string } | null;
  title: string;
  body: string | null;
  rows: CardRow[];
  choices: CardChoice[];
  choiceMode: 'single' | 'multi';
  primaryAction: CardAction | null;
  secondaryAction: CardAction | null;
  statusBadge: CardBadge | null;
  footnote: CardText | null;
  compact: boolean;
  /** 3-11: more buttons after the two main ones, drawn as secondary buttons. */
  extraActions: CardAction[];
  /**
   * 3-11: what an order or reservation card is about (read by
   * `commerce/commerceCard.ts`). Null for group posts, whose buttons go to `act`.
   */
  subject: Record<string, unknown> | null;
};

/** `full` = interactive card, `compact` = one-line done state, `fallback` = read-only + "Update Gocha". */
export type CardMode = 'full' | 'compact' | 'fallback';

type Raw = Record<string, unknown>;

function isObject(value: unknown): value is Raw {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function str(value: unknown): string | null {
  return typeof value === 'string' ? value : null;
}

function num(value: unknown): number {
  return typeof value === 'number' && Number.isFinite(value) ? value : 0;
}

function params(value: unknown): Record<string, string | number> {
  if (!isObject(value)) return {};
  const out: Record<string, string | number> = {};
  for (const [key, item] of Object.entries(value)) {
    if (typeof item === 'string' || typeof item === 'number') out[key] = item;
  }
  return out;
}

function action(value: unknown): CardAction | null {
  if (!isObject(value)) return null;
  const id = str(value.id);
  if (!id) return null;
  const style = value.style === 'secondary' || value.style === 'destructive' ? value.style : 'primary';
  return {
    id,
    choice: str(value.choice),
    labelKey: str(value.labelKey),
    label: str(value.label) ?? id,
    enabled: value.enabled !== false,
    style,
  };
}

function text(value: unknown): CardText | null {
  if (!isObject(value)) return null;
  const label = str(value.label);
  if (label === null) return null;
  return { labelKey: str(value.labelKey), label, params: params(value.params) };
}

function badge(value: unknown): CardBadge | null {
  if (!isObject(value)) return null;
  const label = str(value.label);
  if (label === null) return null;
  const tones = ['neutral', 'success', 'warning', 'danger', 'info'] as const;
  const tone = tones.find((item) => item === value.tone) ?? 'neutral';
  return { key: str(value.key) ?? '', labelKey: str(value.labelKey), label, tone };
}

/**
 * Reads `message.card` from the server. Anything malformed is dropped, never
 * thrown: null means "no card" and the message falls back to its old drawing.
 */
export function parseStructuredCard(raw: unknown): StructuredCardData | null {
  if (!isObject(raw)) return null;
  const type = str(raw.type);
  const title = str(raw.title);
  if (!type || title === null) return null;

  const rows: CardRow[] = Array.isArray(raw.rows)
    ? raw.rows.filter(isObject).slice(0, 4).map((row) => ({
        icon: str(row.icon) ?? 'info',
        labelKey: str(row.labelKey),
        label: str(row.label),
        text: str(row.text) ?? '',
      }))
    : [];

  const choices: CardChoice[] = Array.isArray(raw.choices)
    ? raw.choices.filter(isObject).flatMap((choice) => {
        const id = str(choice.id);
        if (!id) return [];
        return [{
          id,
          action: str(choice.action) ?? 'vote',
          labelKey: str(choice.labelKey),
          label: str(choice.label) ?? id,
          count: num(choice.count),
          selected: choice.selected === true,
          enabled: choice.enabled !== false,
        }];
      })
    : [];

  const media = isObject(raw.media) && raw.media.kind === 'image' && str(raw.media.url)
    ? { kind: 'image' as const, url: str(raw.media.url) as string }
    : null;

  return {
    version: typeof raw.version === 'number' ? raw.version : 1,
    type,
    media,
    title,
    body: str(raw.body),
    rows,
    choices,
    choiceMode: raw.choiceMode === 'multi' ? 'multi' : 'single',
    primaryAction: action(raw.primaryAction),
    secondaryAction: action(raw.secondaryAction),
    statusBadge: badge(raw.statusBadge),
    footnote: text(raw.footnote),
    compact: raw.compact === true,
    extraActions: Array.isArray(raw.extraActions)
      ? raw.extraActions.map(action).filter((item): item is CardAction => item !== null).slice(0, 3)
      : [],
    subject: isObject(raw.subject) ? raw.subject : null,
  };
}

/** How this build draws the card. */
export function cardMode(
  card: StructuredCardData,
  supportedVersion: number = SUPPORTED_CARD_VERSION,
  knownTypes: readonly string[] = KNOWN_CARD_TYPES,
): CardMode {
  if (card.version > supportedVersion || !knownTypes.includes(card.type)) {
    return 'fallback';
  }
  return card.compact ? 'compact' : 'full';
}

/** Fills `{name}` placeholders. */
export function fillParams(template: string, values: Record<string, string | number>): string {
  return template.replace(/\{(\w+)\}/g, (match, key: string) =>
    key in values ? String(values[key]) : match,
  );
}

/**
 * The words to show: the app's translation of `labelKey` when it has one,
 * otherwise the server's English `label`.
 */
export function resolveCardLabel(
  labelKey: string | null,
  label: string,
  values: Record<string, string | number>,
  lookup: (key: string) => string | null,
): string {
  const template = labelKey ? lookup(labelKey) : null;
  return template ? fillParams(template, values) : label;
}

/** A row's line: "Pickup · Woodmere", or just one of the two. */
/**
 * Wraps user content (a title, a place, a poll option) in a Unicode
 * first-strong isolate, so it keeps its own direction inside a card laid out
 * in the app's direction: "Picnic day?" stays as typed in an Arabic card, and
 * an Arabic title reads correctly in an English one.
 */
export function isolate(value: string): string {
  return value ? `⁨${value}⁩` : value;
}

export function rowLine(prefix: string | null, value: string): string {
  if (prefix && value) return `${prefix} · ${value}`;
  return prefix || value;
}

const ROW_ICONS: Record<string, IconName> = {
  location: 'location-outline',
  time: 'time-outline',
  calendar: 'calendar-outline',
  people: 'people-outline',
  price: 'pricetag-outline',
  route: 'navigate-outline',
  info: 'information-circle-outline',
};

/** Server icon names are platform-neutral; unknown ones get the info glyph. */
export function rowIcon(name: string): IconName {
  return ROW_ICONS[name] ?? 'information-circle-outline';
}

/**
 * What a tap sends to `POST .../act` (2-05). Buttons send their `id` and
 * `choice` unchanged. A choice (poll option, RSVP answer) also sends
 * `selected`, the state the viewer asked for: the opposite of what the card
 * showed. The server then never does the reverse of the tap when the card was
 * stale (a vote made on another device a moment ago).
 */
export type CardActRequest = {
  action: string;
  choice?: string;
  selected?: boolean;
};

export function actionRequest(action: CardAction): CardActRequest {
  return action.choice ? { action: action.id, choice: action.choice } : { action: action.id };
}

export function choiceRequest(choice: CardChoice): CardActRequest {
  return { action: choice.action, choice: choice.id, selected: !choice.selected };
}

/** Identifies the pressed control while its request is in flight. */
export function requestKey(request: CardActRequest): string {
  return `${request.action}:${request.choice ?? ''}`;
}

/** Share of the leading choice, 0..1, for the result bar. */
export function choiceShare(count: number, choices: CardChoice[]): number {
  const max = Math.max(0, ...choices.map((choice) => choice.count));
  return max > 0 ? Math.min(1, count / max) : 0;
}
