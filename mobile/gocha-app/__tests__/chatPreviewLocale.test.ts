import { localizeChatDateLabel, localizeChatPreview } from '../src/chat/chatListPresentation';
import { translate, type StringKey } from '../src/i18n/strings';

const ar = (key: StringKey) => translate('ar', key);
const en = (key: StringKey) => translate('en', key);

describe('chat list preview in the app language', () => {
  it('translates the fixed English words from the server and the device', () => {
    expect(localizeChatPreview('You: Voice message', ar)).toBe('أنت: رسالة صوتية');
    expect(localizeChatPreview('Voice message (0:05)', ar)).toBe('رسالة صوتية (0:05)');
    expect(localizeChatPreview('You: Ride: Oak Ave → City Hall', ar)).toBe('أنت: توصيلة: Oak Ave → City Hall');
    expect(localizeChatPreview('Ask me anything. I am here to help.', ar)).toBe('اسألني أي شيء. أنا هنا للمساعدة.');
    expect(localizeChatDateLabel('Today', ar)).toBe('اليوم');
  });

  it('leaves what people wrote alone', () => {
    expect(localizeChatPreview('Thanks Priya, saved me a trip', ar)).toBe('Thanks Priya, saved me a trip');
    expect(localizeChatPreview('You: see you there', ar)).toBe('أنت: see you there');
    expect(localizeChatDateLabel('11:27 PM', ar)).toBe('11:27 PM');
  });

  it('is unchanged in English', () => {
    expect(localizeChatPreview('You: Voice message', en)).toBe('You: Voice message');
    expect(localizeChatPreview('Poll: Which day?', en)).toBe('Poll: Which day?');
  });
});
