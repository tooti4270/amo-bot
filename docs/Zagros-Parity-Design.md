[فارسی](fa/Zagros-Parity-Design.md)

# Parity design for the Zagros sales rules (trial ledger built in 0.13.0; the rest a draft)

This page is a **design**. Its trial part (the device ledger) is built as of
0.13.0 — `trial_device_ledger` and `trial_device_attempts`, claimed inside
`TestAccounts::issue()`'s transaction, `test_device_required` off by default —
but it is not proven on a real phone, AmoBot verifies no attestation itself
(the channel reports it), and until `test_device_required` is on there is no
parity and none may be claimed. The other two parts do not exist in the code
yet, and none of the three may be called parity until proven on a real phone. The full text — audit table, schema, code hooks, migration plan, tests
and effort — is the Persian page linked above; this page is its summary.

The rules it designs for: sign-up by Gmail with a system-assigned username; a
free trial once per phone, for ever, small and configurable; invite commission
tiered from 10 to 18 percent by the number of buying referrals, on the first
purchase and renewals only, held for a settlement period before it becomes
balance; and a server-brained app with encrypted config delivery and in-app
differential updates.

What the audit of this repository (0.12.1) found:

- **Trial** is a per-account quota in each shop (one for ever by default,
  configurable), with per-server terms. No device identity is recorded, so a
  fresh Telegram or Gmail account on the same phone takes another trial, and
  an agent's shop has a quota of its own. A Telegram bot and its mini app
  cannot prove a device at all; only the mobile app can (device id plus
  attestation). The design adds an installation-wide, append-only device
  ledger (`trial_device_ledger`, HMAC-hashed device id, operator exceptions,
  rejected attempts recorded), hooked into the existing claim transaction in
  `TestAccounts::issue()`, with a `test_device_required` setting that refuses
  device-less channels. Until that setting is on, there is no parity and none
  may be claimed. Estimated at one to two working days in this repository,
  plus the app side.
- **Commission** already exists and is not gift-only: a flat percent (10 by
  default, renewals at their own rate) credited to the referrer's wallet the
  moment a payment settles, on every kind of money in — purchases, renewals,
  extras, wallet top-ups, agent traffic. The design keeps that skeleton (one
  `referral_commissions` row per payment, rate snapshotted) and adds
  configurable tiers by buying-referral count, a settlement hold (`pending`
  to `released`, a scheduled task crediting the wallet, refunds reversing a
  pending commission without touching the wallet), and an eligible-order-types
  setting — paired, because removing top-ups while wallet purchases earn
  nothing would make charge-then-buy earn no commission at all. Estimated at
  two to three working days including both settings surfaces and the
  pending/released figures everywhere they are shown.
- **The app backend** does not exist here: the Store API hands a signed-in
  customer readable subscription links and configs, sessions are website
  sessions, and the `Updates` module updates AmoBot itself. The design is
  coexistence — AmoBot as the Telegram storefront, the current sales backend
  staying the app's brain, both selling on one shared Zagros service, identity
  linked only by proving both accounts (never guessed from an email or phone
  number), one trial ledger owned by the app backend, and wallets deliberately
  separate per channel. Retiring the current sales backend needs, in order: a
  fixed system username, the device trial ledger, device-bound rotating app
  sessions, encrypted config delivery, tiered commission with settlement,
  differential-update hosting proven on a phone, and a reversible migration of
  customers, balances and orders. Coexistence is days of work; full retirement
  is weeks, gated on app update and money migration.

Open decisions before any of it is built: the exact tier thresholds and rates
(the spec gives only the 10–18 percent range) and whether tiers apply to
renewals; the settlement length (7 days proposed, unconfirmed) and the refund
rule after release; whether the trial stays in the bot without device proof or
moves into the app only, and whether the device ledger spans the whole
installation (proposed) or each shop; and whether the two channels' wallets
stay separate during coexistence (proposed).

Nothing here was implemented in the round that wrote it: that machine had no
PHP runtime or `vendor/`, so no test could run, and untested changes to money
and trial-quota paths would break the prove-it-on-a-real-client rule.
