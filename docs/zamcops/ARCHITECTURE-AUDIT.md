# ZAMCOPS Financial & Licensing System — Stage 1–3 Audit (draft for approval)

## Scope decision
- `zamcops-member-portal` (member portal, Next.js/Prisma + Django platform + goodfaith fork) is OUT OF SCOPE. Not read further, not changed.
- In scope: `zlicensing` repo (Node/Express + Prisma backend, Next.js frontend, PostgreSQL) as the existing licensing/financial system to be re-founded.
- Target foundation: SolidInvoice (MIT, v3.1.3). Public metadata: PHP >=8.4.28, symfony/framework-bundle ^8.1, doctrine/orm ^3.6, symfony/messenger, mpdf/mpdf, api-platform/core. This matches the brief's stack.

## Stage 1 — Existing zlicensing system
Models (Prisma): User, OfficerSignature, MediaFile, Client, Representative, Tariff, TariffRule, Quote, Invoice, License, Payment, Document, AuditLog, EmailTemplate, EmailLog, PdfTemplate, SystemSetting, ExpiryReminder.
Workflow present: Quote → Invoice → Payment → License, with Document (PDF) generation and expiry reminders.
Auth: JWT, helmet, role enum (ADMIN, CHIEF_LICENSING_OFFICER, OFFICER, ...). Frontend Next.js.

## Stage 2 — Gap analysis against brief
| Requirement | Current state | Verdict |
|---|---|---|
| Money as exact decimals | Invoice/Payment/License use Float; tariffEngine uses parseFloat | MUST REWRITE (Decimal/integer minor units) |
| Separate invoice/payment/allocation/receipt/reversal entities | Payment directly on Invoice; no allocation, receipt or reversal entity | MUST NEW |
| Multiple payments per invoice, one payment across invoices | Payment.invoiceId 1:N only | MUST NEW (allocation table) |
| Unallocated payments / credit | None | MUST NEW |
| Immutable confirmed history | Payment cascades on Invoice delete; License and Client hard-deleted (license.service.ts:432, client.service.ts:215) | MUST CHANGE (soft-void + reversal only) |
| Immutable audit log | AuditLog is plain mutable table | MUST CHANGE (append-only, hash chained) |
| Idempotent payment webhook | processPaymentWebhook records directly; no dedupe on provider txn id | MUST CHANGE |
| Webhook signature verification | Explicit TODO at payment.routes.ts:111 — NOT verified | MUST NEW (security gap) |
| Sequential unique receipt numbers | Plain strings, no sequence service | MUST NEW (DB sequence, locked) |
| Licensing approval independent of payment | Not modelled separately | MUST NEW |
| Configurable categories/tariffs/territories/conditions | Tariff + TariffRule exist (partial) | EXTEND |
| Document references + DB verification record | Document model exists, no verifiable reference | EXTEND |
| 2FA, separation of duties | Not present in zlicensing | MUST NEW |
| Private PDF storage | PDFs stored via filePath; access control unverified | VERIFY/EXTEND |
| Tests + migrations per module | 6 test files, Prisma migrations exist | EXTEND |

Reusable: tariff sync, PDF template logic (as reference only), client/representative data model, Next.js UI patterns (UI is not to be rebranded).

## Stage 3 — Proposed target
Foundation: SolidInvoice (PHP 8.4 / Symfony 8.1 / Doctrine 3.6 / Messenger / PostgreSQL / API Platform), forked as a new repository. Existing zlicensing is kept as a reference and data-migration source only.

Core entities (money as integer minor units + ISO currency; no floats):
- Customer (reuse SolidInvoice Client)
- Invoice(+lines), InvoiceStatus; balance derived, never stored as free text
- Payment (provider, provider_txn_id UNIQUE, amount_minor, currency, status: PENDING|VERIFIED|FAILED; only VERIFIED can allocate)
- PaymentAllocation (payment_id, invoice_id, amount_minor) — supports 1:N and N:1, partial amounts
- CustomerCredit / unallocated balance (derived from payments minus allocations)
- Receipt (number from DB sequence, unique; FULL or PARTIAL; references allocation set; never created for unverified payment)
- Reversal (references Payment or Allocation; negative entries, never update/delete)
- LedgerEntry (append-only, financial audit trail)
- AuditEvent (append-only, hash-chained, DB trigger blocks UPDATE/DELETE)
- LicenseApplication → Assessment → FeeCalculation → Invoice → Payment → Approval → License (validity, territory, conditions) → Renewal
- Document (unique reference, SHA-256, private storage, verification code)

DB rules: triggers forbidding UPDATE/DELETE on Payment(VERIFIED), PaymentAllocation, Receipt, LedgerEntry, AuditEvent; SERIALIZABLE/row-locked transactions for allocation and receipt numbering.

## Risks and compatibility
1. Stack mismatch: SolidInvoice is PHP; zlicensing is TypeScript. Migration is a rewrite of logic, not a port. Data migration requires a one-off ETL with reconciliation of Float amounts.
2. Licence: SolidInvoice is MIT (compatible). The goodfaith fork in zamcops-member-portal is AGPL-3.0 — do NOT import it into this project.
3. zlicensing money is Float: historical totals may not reconcile to cents. Needs a reconciliation report before cutover.
4. SolidInvoice's own invoice lifecycle and payment model must be audited (Stage 1 upstream read) before deciding which parts to extend vs. replace — this was only partially inspected (composer metadata, README).
5. Webhook verification requires the real payment provider contract (not yet chosen).
6. 2FA and separation of duties add UX and support load; need policy decisions.

## Development environment (proposed)
docker-compose: postgres:16, php:8.4-fpm + nginx, messenger worker, mailpit. Symfony 8.1 skeleton from upstream tag at fork time. Tests: PHPUnit + Doctrine migrations, run in CI.

## Decisions needed before Stage 4
A. Foundation: (1) new SolidInvoice fork, re-implement zlicensing logic (RECOMMENDED), or (2) keep zlicensing (TypeScript) and add modules.
B. Payment provider (for webhook contract).
C. Whether legacy zlicensing data must be migrated, and the cutover date.
D. Confirm the member portal stays a separate system (per your note).
