> v0.2.0 ~ "Xero in the window UI"

---
## New

- **Xero options in Ledger's settings.** The extension's options are settings rows in Ledger's **Xero options** section.
- **The Xero app admin page** (Admin) is made of settings sections saved from the console's settings bar, with **Test** in the credentials header.
- **Connect to Xero** is sized like the console's buttons.
- **Dark mode** follows the console's colours with no overrides of its own.
- The admin page is found by the admin search: it has a description, keywords and its settings listed.

---
## Fixed

- The Xero admin page keeps the settings column's spacing between sections; row descriptions fit on one line, with the full help in each label's tip; placeholders are shorter.
- The organisation picker shows an organisation's country and currency with a dot between them.

---
## Upgrading

- **Requires Fleetbase v0.10.0 or later** (console 0.10, `fleetbase/core-api` ^2.1, `@fleetbase/ember-core` and `@fleetbase/ember-ui` ^0.5.0) **with Ledger 0.2.0**, which draws the options section. `fleetbase/ledger-api` ^0.2.0 is now accepted alongside ^0.1.2.
- No migrations and no configuration changes: saved keys, the connected organisation and sync settings are kept. Update from the Extensions page, or with `flb update`.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
