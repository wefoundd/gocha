# Payments go-live checklist (3-14)

Payments are built and switched off. Nothing here has been run against Stripe. Design and as-built notes: `docs/design/payments-stripe.md` (section 15).

## 1. Test mode first

1. The client creates the Stripe platform account and turns on Connect (design section 12).
2. Put the **test** values in Infisical for a non-production environment. Names only:
   - `STRIPE_SECRET_KEY`, `STRIPE_PUBLISHABLE_KEY`
   - `STRIPE_WEBHOOK_SECRET_CONNECT`, `STRIPE_WEBHOOK_SECRET_PLATFORM`
   - plain config, not secret: `GOCHA_PAYMENTS_ENABLED`, `STRIPE_ACCOUNT_API` (`v2` or `v1`), `APPLE_PAY_MERCHANT_ID`, `GOCHA_PAYMENTS_REFUNDS_PAUSED`
3. In Stripe, create two webhook endpoints with the API version pinned in `config/payments.php`:
   - "Connected accounts" → `https://<host>/api/webhooks/stripe/connect`: `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.canceled`, `charge.refunded`, `refund.created`, `refund.updated`, `refund.failed`, `charge.dispute.*`, `account.updated`, `account.application.deauthorized`, `payout.*`
   - "Your account" → `https://<host>/api/webhooks/stripe/platform`: `application_fee.created`, `application_fee.refunded`
4. Set `GOCHA_PAYMENTS_ENABLED=true` on that environment only. A queue worker and the scheduler cron must be running (refunds are queued; `gocha:orders-expire` and `gocha:payments-reconcile` are scheduled).
5. Work through design section 15.3 (eight checks). If account creation fails, set `STRIPE_ACCOUNT_API=v1` and repeat.
6. Run the money cases: pay; pay twice; pay after expiry; business cancel → refund; partial refund; refund from the Stripe Dashboard; fee change (new orders only); a dispute with Stripe's test card; a failed payout. After each, `php artisan gocha:payments-reconcile` must report no new issue.

## 2. Production

1. Live keys and live webhook secrets in Infisical `prod`. Never a test key in production: events whose `livemode` does not match the key are ignored.
2. Deploy with `GOCHA_PAYMENTS_ENABLED=false`, run the migration, check `GET /api/meta` shows `payments_enabled: false`.
3. Switch on. Onboard one real business, make one small real payment and refund it. Check the ledger rows and the next reconcile run.

## 3. Switching off

- `GOCHA_PAYMENTS_ENABLED=false` stops new paid orders and new onboarding at once. Webhooks, refunds and reconciliation keep running: do not remove the keys while any paid order is open.
- `GOCHA_PAYMENTS_REFUNDS_PAUSED=true` holds automatic refunds; they run when it is cleared.
- Open issues: table `payment_reconciliation_issues`; log lines start with `gocha.payments.`.
