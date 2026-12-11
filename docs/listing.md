Xero adds [Xero](https://www.xero.com) to the accounting sync in Fleetbase Ledger. Connect your Xero organisation once, and each invoice you send in Fleetbase arrives in Xero with its customer and its payments. Payments recorded in Xero come back, so an invoice paid in Xero is paid in Fleetbase.

## What syncs

| Record | Direction | When |
| --- | --- | --- |
| Customer, as a Xero contact | Fleetbase to Xero | Before the customer's first invoice. Linked to your existing contact when one matches, otherwise created. |
| Invoice | Fleetbase to Xero | When you send it, or when you click Sync. Updated while Xero still allows it, and voided there when you void it here. |
| Payment recorded in Fleetbase | Fleetbase to Xero | When recorded, into the Xero account you mapped to its payment method. |
| Payment recorded in Xero | Xero to Fleetbase | Within 15 minutes. The Fleetbase invoice becomes part paid or paid. |
| Accounts, tax rates, currencies | Xero to Fleetbase, read only | For the mapping screen. Refreshed daily and on demand. |

- **No duplicates.** Customers are matched to your Xero contacts by email and by name before anything is created. A retry never creates a second invoice.
- **Your edits in Xero are safe.** An invoice changed in Xero after the last sync is flagged, not overwritten. You decide which version wins.
- **A reason for every failure.** The sync log says what went wrong in plain words, with what Xero said, and a retry button.
- **Draft or approved.** Invoices arrive in Xero approved, or as drafts for your accountant to approve.

## What does not sync yet

- Credit notes and refunds
- Bills, expenses and purchase orders
- Items and tracking categories (every line goes to the one sales account you map)
- Invoice PDFs
- Changes made to invoices or contacts in Xero (only payments come back)
- Currencies with three decimal places

## What you need

- Fleetbase Ledger with accounting sync
- A Xero organisation
- A Xero user who may connect apps to it (the Standard or Adviser role)

## Self-hosted setup

A self-hosted instance connects through its own Xero app:

1. Create a web app at developer.xero.com.
2. In Fleetbase, open Admin, then Xero, and copy the redirect URI shown there into the Xero app.
3. Enter the app's client ID and client secret on the same screen, and click Test.

On Fleetbase Cloud there is nothing to set up.

## What is sent to Xero

- Customers: name, email address, phone number, address and Fleetbase customer ID
- Invoices: number, dates, currency, lines, amounts and tax, and a link back to the invoice
- Payments: amount, date and a reference

Nothing is sent anywhere but Xero. Xero's access tokens are stored encrypted.

## Limits

- Xero allows each organisation 60 calls a minute, and 1,000 or 5,000 a day depending on the plan of the Xero app. Sync pauses by itself before the limit and carries on afterwards, so a large backfill can take more than a day.
- One Xero organisation per Fleetbase company.
- Invoices that Xero no longer lets anyone edit (paid, credited, or in a locked period) cannot be updated from Fleetbase either.

## Disconnecting

Disconnect from Ledger's Accounting sync page. Sync stops and the connection is removed in Xero. Nothing is deleted in Xero. In Fleetbase the links, mappings and log are kept, so connecting the same organisation again carries on where it stopped.

Xero is a trademark of Xero Limited. This extension is not made or endorsed by Xero.
