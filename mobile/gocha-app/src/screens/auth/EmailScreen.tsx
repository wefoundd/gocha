import { useEffect, useState } from 'react';
import { Text } from 'react-native';

import { PHONE_SIGN_IN_SUPPORTED } from '../../auth/phoneSupport';
import {
  ApiError,
  fetchAppMeta,
  primeCsrfCookie,
  type AccountChannel,
  type OtpAuthMode,
} from '../../api/client';
import { normalizeIdentifier } from '../../auth/accountChannel';
import {
  DEFAULT_REVIEW_LOGIN_EMAIL,
  shouldShowReviewPasswordField,
} from '../../auth/reviewLogin';
import { clearPhoneSms, sendPhoneSms } from '../../auth/phoneFirebase';
import { RecaptchaLegalNote } from '../../components/auth/RecaptchaLegalNote';
import { RecaptchaSlot } from '../../components/auth/RecaptchaSlot';
import { AuthLayout } from '../../components/auth/AuthLayout';
import { Banner, Button, SegmentedControl, TextField } from '../../components/ui';
import { useAuth } from '../../context/AuthContext';
import { useAccounts } from '../../context/AccountsContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

type Props = {
  mode: OtpAuthMode;
  onCodeSent: (identifier: string, channel: AccountChannel) => void;
  onSwitchMode: () => void;
  onBack?: () => void;
};

export function EmailScreen({ mode, onCodeSent, onSwitchMode, onBack }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { requestAuthCode, signInWithReviewPassword } = useAuth();
  const { isAddingAccount } = useAccounts();
  const [channel, setChannel] = useState<AccountChannel>('email');
  const [emailValue, setEmailValue] = useState('');
  const [phoneValue, setPhoneValue] = useState('');
  const [password, setPassword] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [retryAfterSeconds, setRetryAfterSeconds] = useState(0);
  const [phoneEnabled, setPhoneEnabled] = useState(PHONE_SIGN_IN_SUPPORTED);
  const [reviewLoginEmail, setReviewLoginEmail] = useState<string | null>(null);

  const isSignUp = mode === 'signup';
  const blocked = retryAfterSeconds > 0;
  const identifier = channel === 'email' ? emailValue : phoneValue;
  const normalizedIdentifier = normalizeIdentifier(channel, identifier);
  const configuredReviewEmail = (
    reviewLoginEmail ?? DEFAULT_REVIEW_LOGIN_EMAIL
  ).toLowerCase();
  const showPasswordField = shouldShowReviewPasswordField({
    channel,
    identifier: normalizedIdentifier,
    configuredReviewEmail,
  });
  const usesPasswordSignIn = showPasswordField && password.trim().length > 0;

  useEffect(() => {
    void primeCsrfCookie();
  }, []);

  useEffect(() => {
    void fetchAppMeta()
      .then((meta) => {
        setPhoneEnabled(
          PHONE_SIGN_IN_SUPPORTED &&
            (meta.account.phoneSignInEnabled || meta.auth.phoneSignInEnabled),
        );
        setReviewLoginEmail(meta.auth.reviewLoginEmail ?? null);
      })
      .catch(() => {
        setPhoneEnabled(PHONE_SIGN_IN_SUPPORTED);
        setReviewLoginEmail(null);
      });
  }, []);

  useEffect(() => {
    if (retryAfterSeconds <= 0) {
      return;
    }

    const timer = setInterval(() => {
      setRetryAfterSeconds((value) => Math.max(0, value - 1));
    }, 1000);

    return () => clearInterval(timer);
  }, [retryAfterSeconds]);

  async function handleContinue() {
    const normalized = normalizedIdentifier;
    if (!normalized) {
      setError(channel === 'email' ? t('auth.enterEmail') : t('auth.enterPhone'));
      return;
    }
    if (channel === 'email' && !normalized.includes('@')) {
      setError(t('auth.invalidEmail'));
      return;
    }

    if (blocked) {
      return;
    }

    setLoading(true);
    setError(null);
    try {
      if (usesPasswordSignIn) {
        await signInWithReviewPassword(normalized, password.trim());
        return;
      }

      if (channel === 'phone') {
        const meta = await fetchAppMeta();
        if (!meta.auth.firebase) {
          throw new Error(t('auth.phoneNotConfigured'));
        }
        await sendPhoneSms(meta.auth.firebase, normalized);
      }

      const payload = await requestAuthCode(normalized, mode, { channel });
      if (payload.resendAvailableInSeconds > 0) {
        setRetryAfterSeconds(payload.resendAvailableInSeconds);
      }
      onCodeSent(normalized, channel);
    } catch (err) {
      if (err instanceof ApiError) {
        setError(err.message);
        if (err.body.code === 'RATE_LIMITED' && err.body.retryAfterSeconds) {
          setRetryAfterSeconds(err.body.retryAfterSeconds);
        }
      } else {
        setError(err instanceof Error ? err.message : t('auth.sendCodeFailed'));
      }
    } finally {
      setLoading(false);
    }
  }

  function selectChannel(next: AccountChannel) {
    if (next === 'phone') {
      if (!phoneEnabled) {
        setError(t('auth.phoneNotConfigured'));
        return;
      }
      setChannel('phone');
      setError(null);
      return;
    }
    setChannel('email');
    setError(null);
    clearPhoneSms();
  }

  const title = isAddingAccount
    ? t('auth.linkAccountTitle')
    : isSignUp
      ? t('auth.createAccountTitle')
      : t('auth.signIn');
  const subtitle = showPasswordField
    ? t('auth.reviewSubtitle')
    : isSignUp
      ? PHONE_SIGN_IN_SUPPORTED
        ? t('auth.signUpSubtitlePhone')
        : t('auth.signUpSubtitle')
      : isAddingAccount
        ? t('auth.linkAccountSubtitle')
        : PHONE_SIGN_IN_SUPPORTED
          ? t('auth.signInSubtitlePhone')
          : t('auth.signInSubtitle');
  const identifierPlaceholder =
    channel === 'email' ? t('auth.emailPlaceholder') : t('auth.phonePlaceholder');

  return (
    <AuthLayout title={title} subtitle={subtitle} onBack={onBack}>
      {PHONE_SIGN_IN_SUPPORTED ? (
        <SegmentedControl
          accessibilityLabel={t('auth.channelLabel')}
          value={channel}
          onChange={selectChannel}
          options={[
            { value: 'email', label: t('auth.channelEmail') },
            { value: 'phone', label: t('auth.channelPhone') },
          ]}
        />
      ) : null}

      <TextField
        key={channel === 'email' ? 'email-identifier' : 'phone-identifier'}
        autoCapitalize="none"
        autoComplete={channel === 'email' ? 'email' : 'tel'}
        keyboardType={channel === 'email' ? 'email-address' : 'phone-pad'}
        placeholder={identifierPlaceholder}
        accessibilityLabel={identifierPlaceholder}
        value={identifier}
        onChangeText={channel === 'email' ? setEmailValue : setPhoneValue}
        onSubmitEditing={() => {
          void handleContinue();
        }}
        returnKeyType="go"
      />

      {showPasswordField ? (
        <TextField
          autoCapitalize="none"
          autoComplete="password"
          secureTextEntry
          placeholder={t('auth.passwordPlaceholder')}
          accessibilityLabel={t('auth.passwordPlaceholder')}
          value={password}
          onChangeText={setPassword}
          onSubmitEditing={() => {
            void handleContinue();
          }}
          returnKeyType="go"
        />
      ) : null}

      {channel === 'phone' ? <RecaptchaSlot /> : null}

      {error ? <Banner tone="error" message={error} /> : null}

      {blocked ? (
        <Text
          style={[
            theme.text.caption,
            { color: theme.colors.textSecondary, fontFamily: theme.typography.sans, textAlign: 'center' },
          ]}>
          {t('auth.retryIn').replace('{seconds}', String(retryAfterSeconds))}
        </Text>
      ) : null}

      <Button
        fullWidth
        label={
          usesPasswordSignIn
            ? t('auth.signInWithPassword')
            : isSignUp
              ? t('auth.sendVerificationCode')
              : t('auth.sendSignInCode')
        }
        loading={loading}
        disabled={blocked}
        onPress={() => {
          void handleContinue();
        }}
      />

      {channel === 'phone' ? <RecaptchaLegalNote /> : null}

      <Button
        fullWidth
        variant="ghost"
        label={isSignUp ? t('auth.haveAccount') : t('auth.newToGocha')}
        onPress={onSwitchMode}
      />
    </AuthLayout>
  );
}
