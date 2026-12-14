> v0.1.1 ~ "Logo, admin screen and placeholders"

---
## Fixes

- **The Xero logo shows on Ledger's Accounting sync card.** It was loaded from a path that does not exist when the engine comes from the registry, so the card showed a broken image. The logo is now part of the extension's boot code.
- **The admin screen looks like the rest of Admin.** Its two panels use the console's standard panel style and spacing.
- **Placeholders on the client ID and client secret fields.** A saved secret is still shown masked.

---
## Requirements

Fleetbase 0.9.6 or newer, with Ledger 0.1.2 or newer.
