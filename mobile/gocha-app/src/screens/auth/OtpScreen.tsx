import { useEffect, useRef, useState, type ComponentRef } from 'react';
import type { TextInput } from 'react-native';

import { ApiError, fetchAppMeta, type AccountChannel, type OtpAuthMode } from '../../api/client';
import { confirmPhoneSms, sendPhoneSms } from '../../auth/phoneFirebase';
import { RecaptchaLegalNote } from '../../components/auth/RecaptchaLegalNote';
import { RecaptchaSlot } from '../../components/auth/RecaptchaSlot';
import { AuthLayout } from '../../components/auth/AuthLayout';
import { Banner, Button, TextField } from '../../components/ui';
import { useAuth } from '../../context/AuthContext';
import { detectSignupLocale } from '../../i18n/languages';
import { useLanguage } from '../../i18n/LanguageContext';

type Props = {
  email: string;
  channel?: AccountChannel;
  mode: OtpAuthMode;
  onBack: () => void;
};

export function OtpScreen({ email, channel = 'email', mode, onBack }: Props) {
  const { t } = useLanguage();
  const { verifyWithOtp, requestAuthCode } = useAuth();
  const inputRef = useRef<ComponentRef<typeof TextInput>>(null);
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
            : t('auth.verifyFailed'),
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
          throw new Error(t('auth.phoneNotConfigured'));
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
            : t('auth.resendFailed'),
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

  const errorMessage = showFormatError ? t('auth.enterSixDigitCode') : submitError;
  const sentTo = (
    mode === 'signup' || mode === 'link' ? t('auth.verificationCodeSent') : t('auth.signInCodeSent')
  ).replace('{target}', email);

  return (
    <AuthLayout title={t('auth.enterCodeTitle')} subtitle={sentTo} onBack={onBack}>
      <TextField
        ref={inputRef}
        autoFocus
        autoComplete="one-time-code"
        keyboardType="number-pad"
        textContentType="oneTimeCode"
        textAlign="center"
        accessibilityLabel={t('auth.codeLabel')}
        placeholder={t('auth.codeLabel')}
        value={code}
        onChangeText={handleCodeChange}
        maxLength={6}
      />

      {channel === 'phone' ? <RecaptchaSlot /> : null}

      {errorMessage ? <Banner tone="error" message={errorMessage} /> : null}

      <Button fullWidth label={t('auth.verify')} loading={loading} onPress={handleVerifyPress} />

      <Button
        fullWidth
        variant="ghost"
        disabled={cooldown > 0}
        label={
          cooldown > 0
            ? t('auth.resendIn').replace('{seconds}', String(cooldown))
            : t('auth.resendCode')
        }
        onPress={() => {
          void handleResend();
        }}
      />

      <Button
        fullWidth
        variant="ghost"
        label={channel === 'phone' ? t('auth.differentPhone') : t('auth.differentEmail')}
        onPress={onBack}
      />

      {channel === 'phone' ? <RecaptchaLegalNote /> : null}
    </AuthLayout>
  );
}
