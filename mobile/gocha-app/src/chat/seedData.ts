/** Sticker packs and the emoji grid for the chat pickers. */
export const STICKER_PACKS = [
  {
    id: 'gotcha',
    name: 'Gocha',
    stickers: ['rocket', 'star', 'fire', 'party', 'heart', 'thumbs', 'wave', 'cool'],
  },
  {
    id: 'neon',
    name: 'Neon',
    stickers: ['bolt', 'moon', 'sun', 'ghost', 'cat', 'dog', 'coffee', 'pizza'],
  },
] as const;

export const STICKER_EMOJI: Record<string, string> = {
  rocket: '🚀',
  star: '⭐',
  fire: '🔥',
  party: '🎉',
  heart: '❤️',
  thumbs: '👍',
  wave: '👋',
  cool: '😎',
  bolt: '⚡',
  moon: '🌙',
  sun: '☀️',
  ghost: '👻',
  cat: '🐱',
  dog: '🐶',
  coffee: '☕',
  pizza: '🍕',
};

export const EMOJI_GRID = [
  '😀', '😂', '🥰', '😎', '🤔', '😴', '😭', '🤯',
  '👍', '👎', '🙏', '👋', '💪', '🤝', '✌️', '🫶',
  '❤️', '💙', '💜', '💚', '🔥', '⭐', '✨', '💯',
  '🎉', '🎊', '🏆', '🎯', '🚀', '⚡', '🌙', '☀️',
  '🍕', '☕', '🍺', '🌮', '🍣', '🍩', '🍦', '🥤',
  '🐶', '🐱', '🦊', '🐸', '🦄', '🐼', '🐧', '🦋',
];
