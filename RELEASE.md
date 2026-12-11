> v0.1.0 ~ "Invoices and payments in Xero"

---
## Highlights

- **Xero joins Ledger's accounting sync.** Connect a Xero organisation from Ledger, then Settings, then Accounting sync. Each invoice sent in Fleetbase arrives in Xero with its line items, tax and due date.
- **Customers are matched, not duplicated.** A customer is linked to the Xero contact with the same email or name, and created only when nothing matches.
- **Payments both ways.** Payments recorded in Ledger are sent to Xero; payments recorded in Xero are read every 15 minutes and mark the Fleetbase invoice paid.
- **Draft or approved.** Choose how invoices arrive in Xero.
- **Self-hosted setup screen.** An instance administrator enters the instance's own Xero app credentials under Admin, then Xero, copies the redirect URI from there, and tests them.

---
## Requirements

Fleetbase with Ledger 0.1.2 or newer.

---
## Not in this release

Credit notes and refunds, bills, items and tracking categories, invoice PDFs, and webhooks from Xero.
