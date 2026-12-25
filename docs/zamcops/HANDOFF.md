# ZAMCOPS Financial & Licensing System: agent handoff

Read this first, then `AGENTS.md` (repo conventions, source of truth) and `ZAMCOPS_FORK.md`.
Last updated in the second session (environment, full-suite baseline and fixes, issued documents and public verification).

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
- Entities: `LicenceType` (one of the ZAMCOPS tariffs with its rates, or a plain base fee + per-unit fee; validity months, `paymentRequiredBeforeIssue`),
  `LicenceApplication`, `Assessment` and `Decision` (immutable), `Licence`, `DocumentTemplate` (versioned).
- **Fees are never typed.** `Tariff/Tariff` holds the 27 tariffs of the previous system (questions and default rates),
  `TariffCalculator` turns the answers into a total and the lines that explain it: base with its minimum, then the price
  index, then doubled when music was already used without a licence (not for a new registration), then less 5% when staff
  give the discount (never by default, never carried into a renewal). Every question must be
  answered; nothing is guessed. Rates are stored per office (`LicenceType::$rates`, ngwee or hundredths of a percent) and
  edited under Licensing > Tariffs, Chief Licensing Officer only, with an audit event. `Tests/Fixtures/old_calculator.json` holds
  fees worked out by the previous system; the two agree. One case differs on purpose: a motel, lodge or guest house without
  bar and restaurant goes by its rooms (owner's decision). Those five rates start at 0, which means undecided: the fee is refused and the Tariffs page and
  dashboard say so until the Chief Licensing Officer sets them (owner's decision for every fee nobody is sure of).
- Tariffs the Chief Licensing Officer adds are a base fee plus a fee per unit. The same common questions are asked, and the
  price index, doubling and discount apply to them as well (owner's decision). A new one starts at the current index.
- The assessor confirms or corrects the applicant's answers; the assessment keeps the answers and the breakdown.
- `zamcops:tariffs:install` adds missing tariffs and never changes existing rates (migration `VersionZamcops1_5`).
- Quarterly public transport licences run 3 months, exhibition licences the days that were paid for.
- `LicensingWorkflow`: apply, submit, assess (fee snapshot), invoice (real upstream invoice, accepted so it can
  take payments), decide (approver != assessor; non-recommended cannot be approved), issue (`ZAM-LIC-%06d`,
  32-char verification code), renew (continues from old end date, old licence becomes Renewed), revoke, `expireDue()`.
  A licence can be renewed once: `issue` re-checks the old licence under a lock.
- **Document design** (Licensing > Document design, `Action/EditTemplate`, Administrator only): a full-screen designer that
  works like Canva (`assets/controllers/designer_controller.ts`, `assets/designer/`, plain HTML, no canvas library). Every
  part can be moved, resized, turned, locked, grouped or deleted; pictures can be dropped in and cropped; the page has a
  background colour and picture; ready-made tables can be split into separate texts and boxes.
  A design is JSON in the `design` setting of a template version, checked by `Design/Design.php` (nothing from the browser
  is trusted). Empty means `Design/OriginalDesign.php`, the old ZAMCOPS look as movable parts. "Save for later" makes a
  version that is not in use; publishing makes one that is. Publishing is refused only when the number, client, QR code or
  verification code, amount or expiry date, or the part-payment notice is missing. Fonts are shared with the PDF (`Design/Fonts.php`).
  The browser (`draw.ts`) and `DocumentRenderer` must draw a part the same way: change both together.
- Do not add decoration of our own to the documents. The owner objected to a drawn "OFFICIAL SEAL" and drawn background
  patterns; both are gone. The real seal or signature is uploaded as a picture.
- `DocumentTemplates` (publish new version, validate settings) and `DocumentRenderer` (A4 HTML for receipt,
  partial receipt, licence) and `DocumentPdf` (mPDF, zero margins).

### Documents
Rebuilt from the legacy designs (extracted from `zlicensing/backend/src/scripts/seed-templates.ts`, the August
2026 version): licence = navy `#0a1628` and gold `#c8993a` on cream, receipts = black `#0d0d0d` and orange `#ff4d00`.
Real ZAMCOPS address, TPIN and Stanbic bank details are the editable defaults (from the legacy
`backend/src/config/organization.ts`). Layouts use tables and mm units so browser and mPDF output match.
mPDF does not support flexbox, rounded corners reliably or complex gradients: keep to tables and solid blocks.

## Running things
- **Fresh container: run `scripts/zamcops-dev-setup.sh`** (about a minute). It installs PHP 8.4 and every locked
  dependency, PHPStan included, builds the frontend and warms the test cache. GitHub zip downloads are refused in
  the cloud containers but git fetches work, so the script fetches each locked commit into Composer's cache.
  `composer.json` and `composer.lock` stay unmodified; no temporary manifest is needed any more.
- **Run the full suite, not just our bundles**: `bin/paratest` (about a minute, 3,900+ tests). Our changes to
  payments and deletion reach upstream code.
- PHPStan reads the compiled test container, which the test bootstrap deletes. Do not run both at once, and run
  `bin/console cache:warmup -e test` before `bin/phpstan analyse -c phpstan.test.neon --memory-limit=6G`.
- Default test DB is SQLite, where row locks do nothing. For PostgreSQL: `service postgresql start`, give the
  `postgres` user a password, then run `bin/paratest --exclude-group=installation` with
  `SOLIDINVOICE_DATABASE_URL='postgresql://postgres:postgres@127.0.0.1:5432/zam_%app_mode%_%env(default:app_mode:TEST_TOKEN)%?serverVersion=16'`.
  Keep the `%app_mode%` part: with one shared database the hosted-mode tests fail on missing `saas_*` tables.
- A fresh install runs no migration. A migration with triggers implements `RunsOnFreshInstall`, or a new server never
  gets them. A server installed before this existed has none: run
  `docker compose exec app zamcops-entrypoint console doctrine:migrations:execute 'DoctrineMigrations\VersionZamcops1_1' --up`,
  then the same for `1_2` and `1_3`.
- After adding a migration run `composer dump-autoload`; otherwise one data provider fails and about 200 tests silently
  drop out of the total.
- GitHub's test workflows run on pull requests and on `3.1.x`/`3.2.x` only, so pushes to `main` are not tested.
- Migrations were verified on PG in the first session (apply, rollback, re-apply, schema in sync, triggers block
  UPDATE/DELETE).
- The upstream migration chain fails on a fresh SQLite DB (`app_config.company_id`): pre-existing, unrelated.
  Validate new migrations with `doctrine:migrations:execute 'DoctrineMigrations\VersionZamcopsX_Y' --up`.
- The platform adds `company_id` to unique indexes on tenant tables, but one-to-one join columns get Doctrine's
  generated `UNIQ_...` name on `(column)` alone. Check `doctrine:schema:update --dump-sql` shows no diff for your tables.
- QR codes use `endroid/qr-code`, which is installed transitively but **not declared** in `composer.json`.
  Declare it when the lock can be regenerated.

### Issued documents (migration `VersionZamcops1_3`)
- `DocumentIssuer` renders, files and registers the PDF **inside the issuing transaction**: `LicensingWorkflow::issue`
  calls it for licences, and the `ReceiptIssued` event (dispatched by `ReceiptIssuer`) triggers it for receipts. If the
  PDF fails, nothing is issued. A file left by a rolled-back issue is harmless: no record points to it.
- `IssuedDocument` is immutable (subscriber and DB triggers) and keeps the template version, SHA-256, verification
  code and the facts as printed. `DocumentStorage` refuses to serve a file whose hash no longer matches.
- Files live in `SOLIDINVOICE_DOCUMENT_DIR` (default `<config dir>/documents`). **Back this directory up with the
  database.** Running several app servers needs it on shared storage.
- Public page: `/verify/document/{code}` (QR target) and `/verify/document` (type the code). It shows the printed
  facts with the live status (valid, not yet valid, expired, suspended, revoked, payment reversed); no contact details.
- **Set `SOLIDINVOICE_APPLICATION_URL` to the final public address before issuing real documents**: the link is
  printed in the QR code and cannot be changed afterwards.
- Licences cover the *verified* units, and licence invoices get a number from the normal invoice sequence.

### Staff screens (sidebar: Licensing)
- Applications, Licences, Payments to confirm, Issued documents, Tariffs. Lists share one action
  (`ListRecords`); the grid, title and create button come from the route defaults.
- `ViewApplication` shows the history and only the next allowed step; `AdvanceApplication` handles the one-click steps.
  The rules live in `LicensingWorkflow`, never only in the page.
- Confirming a payment (`ConfirmPayment`) verifies it and issues the official receipt in one transaction. The page never
  offers `GatewayConfirmed`: only a gateway integration may record that.
- **Recording a payment on an invoice marks it paid, unconfirmed.** `issue()` therefore also refuses while any payment on
  the invoice is unconfirmed. An overpaid invoice has a negative balance and counts as paid.
- A client billed in another currency than the licence type is refused (the invoice would use the client's currency).
- `zamcops:licences:expire` (scheduled at midnight) marks past licences expired; the Messenger scheduler must run.
- Twig: inside `<twig:Ui:Card>` do not use a variable named `status` or `title` (component properties hide it), and a
  `class` attribute replaces `card`, so write `class="card mb-3"`.
- `CheckBoxExtension` returns checkboxes as '1' or '', not booleans.

### Staff roles (migration `VersionZamcops1_4`, sidebar: Licensing > Staff roles)
- `StaffRole` (administrator, general manager, chief licensing officer, assessor, approver, issuer, finance) is stored on `CompanyUser`, so it is per company and
  ends with the membership. `StaffRoleVoter` reads it from the database on every check; use `is_granted('STAFF_ISSUER')`.
- Administrator: roles and document design. General Manager: only the income report. Chief Licensing Officer: tariffs, fees, price index. Assessor: assess. Approver: approve/reject, decide on reversals, and revoke. Issuer: issue.
  Finance: create and change invoices, record and confirm payments, ask for reversals. Recording, renewing and withdrawing applications, and viewing, need no role.
- The first member of a company becomes administrator (`User::addCompany`); the migration gives it to the company owner,
  or else the longest-standing member. The last administrator cannot be removed. Every change is audited.
- Roles are checked in the actions, not in `LicensingWorkflow`: any new entry point (API, MCP) must check them too.
- Own clients (migration `VersionZamcops1_9`, `clients.officer_id`): in office mode everybody without `VIEW_INCOME` sees only
  the clients they look after and those clients' records. `OwnClients` switches the Doctrine filter `OwnClientsFilter` on
  for each request, right after the firewall, so pages, lists, exports, API and MCP all follow it. Commands and pages
  that are open to the public do not. A new entity that belongs to a client must be added to `OwnClientsFilter::RECORDS`.
- Approvers and issuers also see the clients that wait for their step, and those they decided on or issued for.
- `FinanceTransaction` and number generation work on complete records (`OwnClientsFilter::without()`).
- Whoever registers a client looks after them, unless they see all clients. Administrators and the Chief Licensing Officer
  hand clients over at Licensing > Officers and clients (audited). Collected amounts go with the client.
- Notifications about a client go to their officer and to those who see all clients.
- `user_company` is not covered by the tenant filter. Always name the company, as `StaffRoles` does.

### Who may change invoices and payments
- `BillingVoter::MANAGE` (`MANAGE_BILLING`): Finance with `SOLIDINVOICE_SINGLE_OFFICE`, everyone without it. Deleting a
  client and accepting a quote count too, as they delete or raise invoices. Clients pay on the public page without it.
- `BillingAccessListener` closes the pages, live forms and REST endpoints by route, component and resource name;
  `GraphQlBillingProcessor` the mutations; `McpScopeGuard::requireBilling()` the MCP tools; the lists leave out the actions
  (`ChecksBilling`). **A new way to change an invoice or payment has to be added there**, and to `BillingAccessTest`.

### Second step at sign-in
- `SecondStep::REQUIRED_FOR` names the roles that must use an authenticator app (Administrator, Chief
  Licensing Officer, Approver and Finance, with `SOLIDINVOICE_SINGLE_OFFICE`); others may. `SecondStepListener` sends them to `/profile/2fa` until it is set up. It reads the
  memberships itself, as `StaffRoleVoter` says no until a company is chosen, later in the first request.
- Codes by email are not offered: the password is reset through the same mailbox. API tokens are not covered.
- Lost phone: a backup code, another administrator (Staff roles), or `zamcops:staff:reset-phone-code`. Both are audited.
- Functional tests that act in one of these roles in office mode need a user with a `totpSecret`.

### Products, quotes and recurring invoices are off
- `OfficeFeatures` names what the office does not use (with `SOLIDINVOICE_SINGLE_OFFICE`). `UnusedFeatureListener` answers
  404 on their pages, live forms and REST endpoints; `OfficeFeatureGate`, `GraphQlBillingProcessor` and
  `McpScopeGuard::requireFeature()` cover the rest; templates ask `office_uses('quotes')`. The code and tables stay, as
  upstream code depends on them. `UnusedFeaturesTest` also reads the pages for the words.

### Correcting payments (migration `VersionZamcops1_7`)
- `ReversalDesk`: Finance asks on the payment page, with a reason; another person with the role Approver approves or refuses. A confirmed
  payment gets a numbered `Reversal`; one nobody confirmed is only cancelled (`ManualPaymentManager::void`, which refuses
  confirmed payments). Each part (one invoice, or the unused rest) is reversed as a whole.
- A payment with nothing left is `Refunded` and drops out of the income figures; partial reversals are subtracted
  (`PaymentRepository::withoutReversals`). It is refused when the client already spent the credit that the payment added.
- The licence stays valid after a reversal: its page warns that the invoice is unpaid, and an approver decides whether to revoke.
- Reversing sends no money. Paying a client back happens outside the system.
- `RecordPayment` records money without an invoice. After confirming, `AdvancePayment` uses it for invoices and issues an
  updated receipt. Until all of it is used it stays under Payments to confirm (`UnconfirmedPaymentsGrid::WAITING`).

### Mobile money sent to the office's number (migration `VersionZamcops1_8`)
- Staff record it with the offline method `mobile_money`, and Finance confirms it like a bank transfer. Payments through Lenco
  have their own method and confirm themselves. The income report keeps the two apart.

### Income report (sidebar: Licensing > Income report)
- `Report/IncomeReport` works it out, a year at a time; `IncomeReportFile` makes the spreadsheet (CSV) and the PDF. `IncomeVoter` says
  who sees it: Administrator, General Manager, Chief Licensing Officer and Finance.
  The same people alone see the office's totals on the dashboard, above the lists of invoices, payments and clients
  (`is_granted('VIEW_INCOME')`) and through MCP (`McpScopeGuard::requireIncome()`). Only they can export all data.
- Money counts when it was **confirmed** and a reversal when it was **approved**, so the income of a past month never changes.
  Invoices count by the date on them, unless they are drafts or cancelled: cancelling one does lower an earlier month.
- Payments from client credit are left out: that money counted when it came in. The dashboard's figures are upstream's, and
  include payments that nobody confirmed, so the two can differ.
- Months are Zambian (`TIME_ZONE`). The server runs in UTC, and must: `AuditEvent` keeps its times in UTC.

### Client statements (button on the client page)
- `ClientAccount` works out what a client was invoiced, paid and still owes, in the days chosen, with the balance before
  them. Nothing is stored. It counts like the income report: sent invoices by their date, payments on the day they were
  confirmed (Zambian time), reversals as lines of their own. Unconfirmed money is only mentioned.
- The page warns staff when the balance does not agree with the open invoices less the client's credit. Credit added by
  hand does that, because no payment is behind it.
- It is sent like an invoice or receipt (`SendToClient::STATEMENT`, with the days). The WhatsApp link is signed for one
  client and those days, and is good for 30 days. It is worked out when opened, so later corrections show.
- In Twig write `amount.isZero`, never `amount.zero`: that calls `BigInteger::zero()`, which is always true.

### WhatsApp
- The buttons open WhatsApp with the message and a link; a person still presses send there. The audit event
  `client.whatsapp_opened` therefore says that it was opened, never that it was sent.
- Links to receipts and licences are signed and work for 30 days (`DocumentLink`). Invoices use upstream's public page.

### One office
`SOLIDINVOICE_SINGLE_OFFICE` (on; off in the upstream tests): the installation creates the office and its tariffs
(`OfficeCreator`) with its address, email and phone (`SystemConfigProvider`). Nobody is ever asked to set one up:
`SingleOfficeVoter` closes the company creation page, `OpenOffice` makes a missing office when the first user signs in,
and upstream's setup checklist is off the dashboard. A user who is not a member sees "No access yet".

### Emails to clients
- `ClientMail` queues an invoice when it is raised, and a receipt or licence when it is issued (`SendToClient`, on the
  database queue: sent only if the transaction commits, retried by the worker). Documents go out as the stored PDF.
- How each attempt went is an audit event (`client.emailed`, `client.email_failed`), shown with an "Email again" button on
  the application, payment and licence pages. Recipients are all contacts of the client with an email address.
- `MailConnection` tells whether a mail account is connected. Without one the transport is `null://`, which "succeeds" and
  sends nothing, so never report an email as sent without asking it. Settings > Email has a test button.
- With `SOLIDINVOICE_SINGLE_OFFICE`, upstream's receipts for unconfirmed payments are off: `ReceiptManager` hands over to
  `OfficialReceipts`. The setting `payment/receipt/auto_send` decides whether receipts are emailed by themselves.

### Mobile money (Lenco, migration `VersionZamcops1_6`)
- The link in the invoice (`_payments_create`) leads to `/pay/{uuid}` when Lenco is the only public payment method. The
  client enters a number and approves on the phone; `/pay/status/{reference}` asks Lenco until it is settled.
- `MobileMoney` holds the rules. The payment is saved *before* Lenco is asked. A notification, the status page and
  `zamcops:mobile-money:check` (every 10 minutes) all do the same thing: ask Lenco, and count the money only if reference,
  amount and currency match. The content of a notification is never trusted. Then `PaymentVerifier`
  (`GatewayConfirmed`, evidence is Lenco's reference) and the receipt follow in one transaction.
- Money for an invoice that was settled meanwhile becomes client credit. A payment in Lenco's test system settles nothing.
- The API token is in the encrypted column `payment_methods.api_token`, readable only inside an office's tenant context.
- Notifications arrive at `/lenco/webhook` (`/webhook/...` belongs to Symfony). Only mobile money is built: no cards or
  bank transfer through Lenco. Tested against a stand-in only; try it with Lenco's test system before going live.

### Chain stores (migration `VersionZamcops1_10`: `clients.chain_id`, `clients.chain_billing`)
- Every shop is a client of its own, with its own manager (contact), application, assessment and licence. The chain is the client
  who is the head office. `Chains` holds the rules; the pages are at Licensing > Chain stores.
- `ChainBilling::Together`: the head office pays for all shops at once. `LicensingWorkflow::invoiceTogether()` raises one invoice
  per licence type for the chosen approved applications, so **an invoice can have several applications**, all of one type:
  use `findBy(['invoice' => ...])`, and distinct rows in reports. When it is paid in full, each shop gets its own licence, sent
  to the manager and to the head office. A part payment releases none of them. The receipt goes to the head office.
- `ChainBilling::Separately`: each shop gets its own invoice, receipt and licence, sent to its manager only.
- The tariff question whether a shop is part of a chain is answered by the system for chains and their shops. A chain pays the
  full fee of each shop: no lower price for paying together and never the 5% discount (owner's decision,
  `TariffCalculator::withChain()`).
- `ShopSheet` reads the shops of a chain from an Excel file (openspout, MIT), at most 200 a file. It adds all of them or, when
  a row is wrong, none. Shops of the chain that exist already are skipped, never changed. Its columns are the fields of `ShopType`.
- With `Together`, the shops have the officer of the chain (`ClientOfficers`). A shop that left the chain can have an invoice its
  officer may not see: use `LicenceApplicationRepository::findVisibleInvoice()` on pages.

### Licence after payment
- The licence is issued by itself once the application is approved and the invoice is paid in full with confirmed money (owner's
  decision). `LicenceAutomation` queues `IssueLicence` when a receipt is issued, an invoice is settled or an application is
  approved; `LicensingWorkflow::issueWhenReady()` decides. It runs after the payment is saved, so it can never undo one.
- The approver is named on such a licence; the audit event `licence.issued` has "System" as its actor. The role Issuer still
  issues by hand, for example for a type that may be issued before payment.
- `LicenceProgress` (`licence_next` in Twig) says what the client still has to do: pay the rest, wait for approval, or
  nothing. It is in the receipt email, the WhatsApp message of a part payment and the page after a mobile money payment.

### Bank transfer
- `BankDetails` is the one source of the account clients pay into: the template of the *receipt* (Licensing > Templates).
  It is on unpaid invoices (PDF, email, web page) and on `/pay/{uuid}?by=bank`, with the invoice number as reference.
- The page only tells; it records nothing. Finance records and confirms the transfer when the money is in the account.
- Switching off the payment method `bank_transfer` hides all of it, and also stops staff recording transfers.

### Company deletion
Refused (with a message, not an error page) once a company has a confirmed payment or any audit event, because
upstream's delete would otherwise cascade through payments. See `CompanyRepository::deleteCompany`.

## Branding
- The logo came from the owner's older portal repository. It lives in `src/CoreBundle/Resources/branding/` and is handed
  out by `BrandImage`. Every new company gets it as its company logo; the documents use it unless the template sets
  `logo_url`. The words in it are black, so keep it on a light background (that is why the sidebar is white).
- The logo's own orange (`#ff6600`) is too light for white text; the interface uses `#b84600`. See `DESIGN.md`.
- The organisation is the "Zambian Music Copyright Protection Society", confirmed by the owner (the portal's Deed of
  Assignment says "Zambia").
- The encryption key file is named after `APP_NAME`. Do not change that constant on a live system.

## Next work, in priority order
1. Have the owner check the rates (they are those of the previous system), and the Chief Licensing Officer set the room
   rates for a lodge without bar and restaurant.
2. Go live on a Contabo VPS (`GOING-ONLINE.md`, `deploy/contabo-setup.sh`); it needs the owner's server, domain and mail
   account. Then migration of legacy `zlicensing` data (needs owner input on cutover).

## Known gaps
- Rector (`bin/rector process --dry-run`, needs the dev cache warmed) still proposes style-only rewrites in the
  ZAMCOPS files, mostly constructor promotion and imports. Not applied.
- A refused licensing or finance operation rolls back the database but not the objects in memory. Do not flush the
  same EntityManager after a failure part-way through; the workflow checks its rules before changing state.
- The Payments > Receipts page lists every recorded payment; for an unconfirmed one it leads to the confirmation page.
- Settings and payment methods need the administrator role. Changing invoices and payments needs Finance. Adding and editing
  clients and inviting users are still open to every member.
- Payment verification has no separation of duties yet (the payment recorder is not tracked).
- Creating the first receipt/reversal sequence row for a company has a small race.
- Payment to Invoice FK is still upstream's CASCADE; the subscriber and triggers guard it.

## Open questions for the owner
Whether clients or ZAMCOPS bear Lenco's fee (now ZAMCOPS); legacy data migration and cutover; whether this repository should be private (it is public);
whether the tariff rates are current; whether receipts and licences should show a QR code (they currently do).

## Working agreement
Commit trailers: `Co-Authored-By` and `Claude-Session` lines as given by the session. Open PRs as drafts.
Never merge or force-push without the owner asking. Report test results faithfully.
