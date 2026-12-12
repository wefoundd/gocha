import { useEffect, useRef, useState } from 'react';
import {
  Pressable,
  TextInput,
  View,
  StyleSheet,
} from 'react-native';
import { KeyboardSafeView } from '../../components/ui/KeyboardSafeView';

import { ApiError, fetchAppMeta, type AccountChannel, type OtpAuthMode } from '../../api/client';
import { confirmPhoneSms, sendPhoneSms } from '../../auth/phoneFirebase';
import { RecaptchaLegalNote } from '../../components/auth/RecaptchaLegalNote';
import { RecaptchaSlot } from '../../components/auth/RecaptchaSlot';
import { CtaButton } from '../../components/brand/CtaButton';
import { BrandText } from '../../components/brand/BrandText';
import { ScreenContainer } from '../../components/app/ScreenContainer';
import { useAuth } from '../../context/AuthContext';
import { detectSignupLocale } from '../../i18n/languages';
import { useGochaTheme } from '../../theme';

type Props = {
  email: string;
  channel?: AccountChannel;
  mode: OtpAuthMode;
  onBack: () => void;
};

export function OtpScreen({ email, channel = 'email', mode, onBack }: Props) {
  const { theme } = useGochaTheme();
  const { verifyWithOtp, requestAuthCode } = useAuth();
  const inputRef = useRef<TextInput>(null);
  const [code, setCode] = useState('');
  const [loading, setLoading] = useState(false);
  const [submitError, setSubmitError] = useState<string | null>(null);
  const [showFormatError, setShowFormatError] = useState(false);
  const [cooldown, setCooldown] = useState(60);

  useEffect(() => {
    inputRef.current?.focus();
  }, []);

  useEffect(() => {
    if (cooldown <= 0) {
      return;
    }
    const timer = setInterval(() => setCooldown((value) => value - 1), 1000);
    return () => clearInterval(timer);
  }, [cooldown]);

  async function verifyCode(digits: string) {
    if (digits.length !== 6) {
      return;
    }

    setLoading(true);
    setSubmitError(null);
    try {
      let firebaseIdToken: string | undefined;
      if (channel === 'phone') {
        firebaseIdToken = await confirmPhoneSms(digits);
      }
      const locale = mode === 'signup' ? detectSignupLocale() : null;
      await verifyWithOtp(email, digits, mode, {
        channel,
        firebaseIdToken,
        language: locale?.language,
        country: locale?.country,
      });
    } catch (err) {
      setSubmitError(
        err instanceof ApiError
          ? err.message
          : err instanceof Error
            ? err.message
            : 'Could not verify the code.',
      );
    } finally {
      setLoading(false);
    }
  }

  function handleVerifyPress() {
    const digits = code.replace(/\D/g, '');
    if (digits.length !== 6) {
      setShowFormatError(true);
      setSubmitError(null);
      return;
    }

    setShowFormatError(false);
    verifyCode(digits);
  }

  async function handleResend() {
    if (cooldown > 0) {
      return;
    }

    setSubmitError(null);
    setShowFormatError(false);
    try {
      const payload = await requestAuthCode(email, mode, { channel });
      if (channel === 'phone') {
        const meta = await fetchAppMeta();
        if (!meta.auth.firebase) {
          throw new Error('Phone sign-in is not configured yet.');
        }
        await sendPhoneSms(meta.auth.firebase, email);
      }
      setCooldown(payload.resendAvailableInSeconds || 60);
    } catch (err) {
      setSubmitError(
        err instanceof ApiError
          ? err.message
          : err instanceof Error
            ? err.message
            : 'Could not resend the code.',
      );
      if (err instanceof ApiError && err.body.code === 'RATE_LIMITED' && err.body.retryAfterSeconds) {
        setCooldown(err.body.retryAfterSeconds);
      }
    }
  }

  function handleCodeChange(value: string) {
    const digits = value.replace(/\D/g, '').slice(0, 6);
    setCode(digits);
    setSubmitError(null);
    setShowFormatError(false);

    if (digits.length === 6) {
      verifyCode(digits);
    }
  }

  const errorMessage = showFormatError
    ? 'Enter the 6-digit code.'
    : submitError;

  return (
    <ScreenContainer edges={['top', 'left', 'right', 'bottom']}>
      <KeyboardSafeView style={styles.flex}>
        <View style={styles.content}>
          <BrandText variant="title">Enter your code</BrandText>
          <BrandText muted>
            {mode === 'signup' || mode === 'link'
              ? `Verification code sent to ${email}`
              : `Sign-in code sent to ${email}`}
          </BrandText>

          <TextInput
            ref={inputRef}
            autoFocus
            autoComplete="one-time-code"
            keyboardType="number-pad"
            textContentType="oneTimeCode"
            value={code}
            onChangeText={handleCodeChange}
            maxLength={6}
            style={[
              styles.codeInput,
              {
                color: theme.colors.cardForeground,
                borderColor: theme.colors.border,
                fontFamily: theme.typography.mono,
              },
            ]}
          />

          {channel === 'phone' ? <RecaptchaSlot /> : null}

          {errorMessage ? (
            <BrandText style={{ color: theme.colors.destructive }}>
              {errorMessage}
            </BrandText>
          ) : null}

          <CtaButton label="Verify" loading={loading} onPress={handleVerifyPress} />

          <Pressable onPress={handleResend} disabled={cooldown > 0}>
            <BrandText
              style={{
                color: cooldown > 0 ? theme.colors.mutedForeground : theme.colors.primary,
                textAlign: 'center',
              }}>
              {cooldown > 0 ? `Resend code in ${cooldown}s` : 'Resend code'}
            </BrandText>
          </Pressable>

          <Pressable onPress={onBack}>
            <BrandText muted style={{ textAlign: 'center' }}>
              {channel === 'phone' ? 'Use a different phone' : 'Use a different email'}
            </BrandText>
          </Pressable>

          {channel === 'phone' ? <RecaptchaLegalNote /> : null}
        </View>
      </KeyboardSafeView>
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  content: {
    flex: 1,
    padding: 24,
    justifyContent: 'center',
    gap: 12,
  },
  codeInput: {
    borderWidth: 1,
    borderRadius: 12,
    fontSize: 28,
    letterSpacing: 12,
    textAlign: 'center',
    paddingVertical: 14,
    marginVertical: 8,
  },
});
