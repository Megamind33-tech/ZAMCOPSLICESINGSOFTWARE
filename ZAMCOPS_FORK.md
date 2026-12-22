# ZAMCOPS fork of SolidInvoice

Forked (source snapshot, history not preserved) from https://github.com/SolidInvoice/SolidInvoice
at commit `c0144af5b942b48c6a2a21d449be7e7f00643a40`.
Licence: **MIT** (see LICENSE). Upstream copyright notices are retained unchanged.

Purpose: ZAMCOPS financial and licensing management system. Approved plan:
`docs/zamcops/ARCHITECTURE-AUDIT.md`.

Out of scope: the ZAMCOPS member portal is a separate system, not part of this repository.
Do not import AGPL-licensed code (e.g. the Good Faith fork) into this repository.

## Fork change log
- Initial import of upstream. No upstream code modified.
- Rebrand: `APP_NAME`, logo, colours, sender address, texts; upstream's "Powered by", feedback, sponsor and referral
  links removed; telemetry off by default. Copyright notices and LICENSE unchanged.
- Fixed: the installer tried to create a PostgreSQL/MySQL database that already existed (`CreateDatabaseStep`).
- One office: the installation creates it, a second one is refused, upstream's company switchers and selling checklist
  items are hidden, licensing comes first in the menus and on the dashboard.
