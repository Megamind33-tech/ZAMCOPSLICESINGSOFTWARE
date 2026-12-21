# ZAMCOPS Financial & Licensing System: agent handoff

Read this first, then `AGENTS.md` (repo conventions, source of truth) and `ZAMCOPS_FORK.md`.
Last updated at the end of the first build session.

## What this is
An independent fork of SolidInvoice (MIT, upstream commit in `ZAMCOPS_FORK.md`) being turned into the
ZAMCOPS (Zambia Collective Organizations Performing Society) financial and licensing system.
It replaces the legacy Node/Prisma app `Megamind33-tech/zlicensing`, which stays **reference only**.

**Do not touch `zamcops-member-portal`.** It is a separate product and the owner said so explicitly.
Never import AGPL code from it.

## Decisions already made by the owner (do not re-litigate)
- Fork SolidInvoice and build on it. Do not extend the TypeScript `zlicensing`.
- Payment provider is **Lenco**.
- Receipts and licences must be customisable by staff **in the browser**. The old Fabric.js canvas editor
  crashed, so no canvas. The owner rejected hand-made generic designs: documents must match the old
  ZAMCOPS look (see "Documents").
- Approval is independent of payment. A licence is issued **only** when approved and, if the licence
  type requires it, the invoice is **fully paid** (balance zero). Part payment never releases a licence.

## Brief (hard rules)
Money is integer minor units (`BigInteger`), never floats. DB transactions everywhere. Never edit or delete
confirmed financial records; correct with reversals. Never issue a final receipt for an unverified payment.
Never fabricate gateway confirmations. Unique sequential receipt numbers. Idempotent payments.
Separation of duties. Immutable audit history. Migrations and tests for every module.

## What exists (all on `main`)
Both bundles follow the upstream bundle conventions and are registered in `config/bundles.php`.

### `src/FinanceBundle` (migration `VersionZamcops1_1`)
- `PaymentVerifier` (idempotent; only Captured payments; evidence required; unallocated money becomes upstream `Credit`).
- `PaymentAllocator` (idempotency key; same client and currency; amount <= unallocated and <= outstanding).
- `ReceiptIssuer` (`ZAM-RCT-%06d`; Full vs Partial decided by allocation state; idempotent).
- `ReversalService` (`ZAM-REV-%06d`; two people required; reverses allocations or unallocated credit).
- `AuditTrail` (per-company SHA-256 hash chain, `verifyChain()`), `SequenceGenerator` (gapless, row-locked).
- Immutability in three layers: `Doctrine/ImmutableRecordSubscriber`, DB triggers (PostgreSQL and SQLite, in the
  migration), RESTRICT foreign keys.
- Upstream change: `PaymentRepository::getTotalPaidForInvoice` now adds allocated amounts (otherwise upstream's
  `TotalCalculator` overwrites balances).

### `src/LicensingBundle` (migration `VersionZamcops1_2`)
- Entities: `LicenceType` (tariff: base fee + per-unit fee, validity months, `paymentRequiredBeforeIssue`),
  `LicenceApplication`, `Assessment` and `Decision` (immutable), `Licence`, `DocumentTemplate` (versioned).
- `LicensingWorkflow`: apply, submit, assess (fee snapshot), invoice (real upstream invoice, accepted so it can
  take payments), decide (approver != assessor; non-recommended cannot be approved), issue (`ZAM-LIC-%06d`,
  32-char verification code), renew (continues from old end date, old licence becomes Renewed), revoke, `expireDue()`.
- `DocumentTemplates` (publish new version, validate settings) and `DocumentRenderer` (A4 HTML for receipt,
  partial receipt, licence) and `DocumentPdf` (mPDF, zero margins).

### Documents
Rebuilt from the legacy designs (extracted from `zlicensing/backend/src/scripts/seed-templates.ts`, the August
2026 version): licence = navy `#0a1628` and gold `#c8993a` on cream, receipts = black `#0d0d0d` and orange `#ff4d00`.
Real ZAMCOPS address, TPIN and Stanbic bank details are the editable defaults (from the legacy
`backend/src/config/organization.ts`). Layouts use tables and mm units so browser and mPDF output match.
mPDF does not support flexbox, rounded corners reliably or complex gradients: keep to tables and solid blocks.

## Running things (this container's quirks)
- PHP 8.4 is installed from `ppa:ondrej/php`. GitHub zip/dist downloads are blocked, so Composer installs from
  source. `phpstan` is dist-only and blocked, so dev dependencies were installed with a temp manifest
  (`composer.tmp.json`, git-excluded). The real `composer.json` and `composer.lock` are unmodified. A fresh
  environment with normal GitHub access can simply `composer install`.
- Tests: `APP_ENV=test bin/phpunit src/FinanceBundle/Tests src/LicensingBundle/Tests src/InvoiceBundle/Tests src/PaymentBundle/Tests`
  (764 passing). `src/CoreBundle/Tests/PHPStan` needs phpstan and fails to load without it (environmental).
- Default test DB is SQLite. For PostgreSQL: start PG16 and set
  `SOLIDINVOICE_DATABASE_URL='postgresql://postgres:postgres@127.0.0.1:5432/zam_fin?serverVersion=16'`.
  Migrations were verified on PG (apply, rollback, re-apply, schema in sync, triggers block UPDATE/DELETE).
- The upstream migration chain fails on a fresh SQLite DB (`app_config.company_id`): pre-existing, unrelated.
  Validate new migrations with `doctrine:migrations:execute 'DoctrineMigrations\VersionZamcopsX_Y' --up`.
- The platform adds `company_id` to unique indexes on tenant tables, but one-to-one join columns get Doctrine's
  generated `UNIQ_...` name on `(column)` alone. Check `doctrine:schema:update --dump-sql` shows no diff for your tables.
- QR codes use `endroid/qr-code`, which is installed transitively but **not declared** in `composer.json`.
  Declare it when the lock can be regenerated.

## Next work, in priority order
1. **Lenco integration** (not started). Webhook endpoint with signature verification, idempotent handling
   (replayed notification must not create a second payment), and a rule that a Lenco confirmation creates a
   Captured payment that still goes through `PaymentVerifier` (method `GatewayConfirmed`). Never mark anything
   verified without evidence from Lenco. Ask the owner which flows (mobile money, card, bank transfer) and
   for Lenco's webhook docs and test credentials.
2. **Browser template editor** (form on the left, live HTML preview on the right, publish creates a new
   `DocumentTemplate` version; ordinary Twig/Stimulus pages, no canvas). Needs an owner decision confirmed:
   the owner asked for something "Canva-like within the browser"; the recommendation (in-system editor) was
   proposed and not yet explicitly answered.
3. **Wire documents into issuance**: generate and store the receipt/licence PDF privately when a receipt or
   licence is issued, record which template version was used, public verification page for the QR/verification code.
4. Licence type admin UI and real licence types (owner must supply names, fees, validity, units). Only test types exist.
5. Roles/permissions (assessor, approver, issuer, finance), 2FA (upstream has scheb/2fa), API Platform endpoints, reports and statements.
6. Docker Compose/Nginx/Messenger production setup, migration of legacy `zlicensing` data (needs owner input on cutover).

## Known gaps
- Payment verification has no separation of duties yet (the payment recorder is not tracked).
- Creating the first receipt/reversal sequence row for a company has a small race.
- Payment to Invoice FK is still upstream's CASCADE; the subscriber and triggers guard it.
- No sample/seed licence types. Tariffs are per-unit only (no tiers).

## Open questions for the owner
Which Lenco flows; legacy data migration and cutover; whether this repository should be private (it is public);
the real licence types and fees; whether receipts and licences should show a QR code (they currently do).

## Working agreement
Commit trailers: `Co-Authored-By` and `Claude-Session` lines as given by the session. Open PRs as drafts.
Never merge or force-push without the owner asking. Report test results faithfully.
