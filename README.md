<h1 align="center">Fleetbase Xero</h1>

<p align="center">
    Xero accounting sync for Fleetbase Ledger: invoices, their customers and their payments.
</p>

<p align="center">
    <a href="https://github.com/fleetbase/xero/blob/main/LICENSE.md"><img src="https://img.shields.io/badge/license-AGPL--3.0--or--later-blue.svg" alt="License: AGPL-3.0-or-later" /></a>
    <a href="https://github.com/fleetbase/xero/actions/workflows/server.yml"><img src="https://github.com/fleetbase/xero/actions/workflows/server.yml/badge.svg" alt="PHP CI" /></a>
    <a href="https://github.com/fleetbase/xero/actions/workflows/ember.yml"><img src="https://github.com/fleetbase/xero/actions/workflows/ember.yml/badge.svg" alt="Ember CI" /></a>
</p>

## Overview

Xero is an accounting sync extension for Fleetbase. It adds [Xero](https://www.xero.com) as a provider to the accounting sync built into Fleetbase Ledger. A company connects its Xero organisation from Ledger, and from then on each invoice it sends in Fleetbase arrives in Xero with its customer and its payments, and payments recorded in Xero come back.

Ledger owns everything that is the same for every accounting system: the connection and its tokens, the queue and its retries, and the mapping, options and log screens. This extension adds the part that talks to Xero, and a few console components. It ships as a Laravel package and an Ember engine, and uses no Xero SDK.

## Contents

- [What it does](#what-it-does)
- [What is not synced](#what-is-not-synced)
- [Requirements](#requirements)
- [Installation](#installation)
- [Setup on Fleetbase Cloud](#setup-on-fleetbase-cloud)
- [Setup on a self-hosted instance](#setup-on-a-self-hosted-instance)
- [Using it](#using-it)
- [Limits](#limits)
- [What is sent to Xero](#what-is-sent-to-xero)
- [Architecture](#architecture)
- [Configuration](#configuration)
- [Development](#development)
- [Contributing](#contributing)
- [Security](#security)
- [License](#license)

## What it does

| Record | Direction | When |
| --- | --- | --- |
| Customer, as a Xero contact | Fleetbase to Xero | Before the customer's first invoice. Linked to an existing contact when one matches, otherwise created. Not changed afterwards unless "Update contacts" is on. |
| Invoice, as a sales invoice | Fleetbase to Xero | When it is sent in Ledger, or when someone clicks Sync. Updated while Xero still allows it. Voided in Xero when voided in Ledger. |
| Payment recorded in Ledger | Fleetbase to Xero | When recorded, against the invoice in Xero, into the Xero account mapped to its payment method. |
| Payment recorded in Xero | Xero to Fleetbase | Read every 15 minutes and recorded on the Ledger invoice, which becomes part paid or paid. Never sent back. |
| Accounts, tax rates, currencies, organisation details | Xero to Fleetbase, read only | Cached for the mapping screens. Refreshed daily and on demand. |

### Contacts

- A customer already linked is left alone. With "Update contacts" on, its name, email, phone and address are sent again when they change.
- A customer not yet linked is looked for in Xero in this order: by contact number (the customer's Fleetbase ID, which this extension writes on contacts it creates), by email address, then by exact name. The last two can each be turned off in Options.
- When several Xero contacts match, nothing is guessed: the invoice fails in the log with the names of the contacts that matched, until the duplicates are merged in Xero.
- A match that is archived in Xero fails the same way, with a message saying so.

### Invoices

- Invoices are sent as sales invoices (`ACCREC`) with Ledger's invoice number, date, due date, currency, and one line per Ledger line with its amount, tax and the mapped sales account. Amounts are sent tax exclusive.
- New invoices arrive Approved (awaiting payment) by default, or as Draft if you choose that in Options.
- An invoice that was edited in Xero after the last sync is not overwritten. It is flagged in the log, where you choose whether Fleetbase's version should replace Xero's.
- An invoice that has payments or credit in Xero, or that falls in a locked period, cannot be updated there. It is marked out of sync with the reason.
- Voiding in Ledger voids the invoice in Xero, or deletes it there while it is still a draft. An invoice with payments in Xero is left for a person: Xero does not allow it to be voided until the payments are removed.
- A retry never creates a second invoice. Requests carry an idempotency key, and when Xero reports that the invoice number exists already the extension finds the invoice from the earlier attempt and links it.

### Payments

- A Ledger payment is sent only when its invoice is in Xero and approved. Xero takes no payments on a draft, so the payment is skipped with a note in the log: approve the invoice in Xero, then retry the payment.
- A payment larger than what is due in Xero, or on an invoice Xero already shows as paid, is skipped with the reason, never forced.
- Payments read from Xero are matched to Ledger invoices through the invoice link. Deleted payments are reported to Ledger as deleted.

### Errors

Every failure in the sync log carries what to do about it, and Xero's own words. Missing mappings block the record until the mapping is saved. Xero's rate limits pause the whole connection until Xero accepts calls again. A revoked or expired authorisation marks the connection as needing a reconnect and holds its records until then.

## What is not synced

- Credit notes and refunds. A refund on a synced invoice has to be entered in Xero by hand.
- Bills, expenses and purchase orders.
- Items and tracking categories. Every line goes to the one sales account you map.
- Invoice PDFs and other attachments.
- Changes made to invoices or contacts in Xero. Only payments come back.
- Invoices in currencies with three decimal places (for example BHD or KWD). Xero keeps two.
- More than one Xero organisation per Fleetbase company.

## Requirements

- Fleetbase with Ledger `0.1.2` or newer (the release that includes accounting sync)
- PHP `^8.2`, `fleetbase/core-api` `^2.0`
- A Xero organisation, and a Xero user who may connect apps to it (the Standard or Adviser role)
- On a self-hosted instance: an API address Xero can redirect a browser to over `https`
- The Ledger scheduler and queue running, as for any Fleetbase instance

## Installation

Install the extension from the Fleetbase extensions registry in the console, or add both packages to a Fleetbase installation:

```bash
composer require fleetbase/xero-api
```

```bash
pnpm install @fleetbase/xero-engine
```

The extension has no migrations and no scheduled commands of its own. Ledger stores the connection, the links, the mappings and the log, and runs the schedule.

## Setup on Fleetbase Cloud

There is nothing to configure. Open Ledger, then Settings, then Accounting sync, and click **Connect to Xero**. Continue with [Using it](#using-it).

## Setup on a self-hosted instance

A self-hosted instance connects through its own Xero app, which you create once. Xero then knows the instance by that app's client ID and secret.

1. Sign in at [developer.xero.com](https://developer.xero.com/app/manage) and create a new app. Choose **Web app** as the integration type. Give it a name and your company's web address.
2. In Fleetbase, open Admin, then Xero, then **Xero app**. Copy the **Redirect URI** shown there. It looks like `https://<your api host>/ledger/accounting/xero/callback`.
3. Paste it into the Xero app as a redirect URI and save. It has to match exactly, and Xero only accepts `https` addresses (or `http://localhost` for testing).
4. In the Xero app, under Configuration, copy the **Client ID** and generate a **Client secret**. Xero shows the secret once.
5. Enter both on the Xero app screen in Fleetbase and save. They are stored encrypted. Click **Test**: Xero is asked whether it accepts them.
6. Open Ledger, then Settings, then Accounting sync, and click **Connect to Xero**.

Instead of step 5 you can set `XERO_CLIENT_ID` and `XERO_CLIENT_SECRET` in the API's environment. The environment wins, and the screen then offers nothing to enter.

If the instance sits behind a proxy and builds the wrong address, set the public one: `OAUTH_REDIRECT_BASE` for every OAuth callback Ledger serves, or `XERO_REDIRECT_URI` for this one only.

How many organisations one Xero app may connect depends on the plan the app is on. See Xero's developer pricing before connecting more than a few companies through one app.

## Using it

1. **Connect.** Click Connect to Xero, sign in, and allow access to one organisation. If you allowed several, pick the one to use.
2. **Map.** On the Mapping tab choose the Xero sales account for invoice lines, a Xero account for each payment method you use (with a default), and a Xero tax rate for each tax percentage you charge. Sync does not start until these are saved.
3. **Options.** Choose whether invoices arrive Approved or Draft, how customers are matched to contacts, whether invoices sync when sent or only by hand, and a start date so older invoices are left alone.
4. **Send an invoice.** It appears in the Log, and on the invoice with its Xero status and a "View in Xero" link.

To send invoices from before the connection, use the backfill on the Accounting sync page. It shows a count first.

Disconnecting stops the sync and removes the connection in Xero. Links, mappings and the log are kept, so reconnecting the same organisation carries on where it stopped. Use Reset to connect a different organisation.

## Limits

- **Xero's call limits.** Xero allows each organisation 60 calls a minute, and 5,000 a day through an app on a paid developer plan or 1,000 through one on a free plan. An invoice with a new customer and a payment takes about seven calls. The extension reads what is left from every response and pauses the connection shortly before the limit, so nothing fails, but a large backfill can take more than a day.
- **Payments from Xero** arrive within 15 minutes, not at once. A single poll reads at most 10,000 changed payments.
- **One organisation per company.** A company's invoices all go to the organisation it connected.
- **Sixty days.** Xero ends an authorisation that is not used for 60 days. Ledger refreshes tokens daily so this does not happen while the instance is running.
- **Invoices Xero no longer lets anyone edit** (paid, part paid, credited, voided, or in a locked period) cannot be updated from Fleetbase either.

## What is sent to Xero

- For a customer: name, email address, phone number, address and the customer's Fleetbase ID.
- For an invoice: number, dates, currency, line descriptions, quantities, amounts and tax, and a link back to the invoice in Fleetbase.
- For a payment: amount, date and a reference.

Nothing else leaves Fleetbase, and nothing is sent anywhere but Xero. Access and refresh tokens are stored encrypted by Ledger and are never returned by the API.

## Architecture

| Package | Runtime | Description |
| --- | --- | --- |
| `fleetbase/xero-api` | Laravel / PHP | The Xero provider, its registration with Ledger, configuration, and two admin routes for the setup screen. |
| `@fleetbase/xero-engine` | Ember | The Connect to Xero button, Xero's options, the organisation picker and the admin setup screen. |

`Fleetbase\Xero\Providers\XeroServiceProvider` merges `server/config/xero.php` and registers `Fleetbase\Xero\XeroProvider` under the key `xero` with every `AccountingProviderRegistry` Ledger builds. On a Ledger without accounting sync it registers nothing and the instance runs as before.

| Class | Does |
| --- | --- |
| `XeroProvider` | Implements Ledger's `AccountingProvider` contract and hands each call to the class below that knows how. |
| `Auth\XeroOAuth`, `Auth\AppCredentials` | The authorisation code flow, token refresh, the list of organisations, and where the app's credentials come from. |
| `Client\XeroClient` | Every call to Xero's accounting API: the token and tenant headers, idempotency keys, and pausing ahead of the rate limits. |
| `Push\ContactPusher`, `Push\InvoicePusher`, `Push\PaymentPusher` | Matching and creating contacts; creating, updating and voiding invoices; recording payments. |
| `Mappers\*` | Ledger records to Xero payloads. |
| `Pull\PaymentPoller` | Payments changed in Xero since the last poll. |
| `Reference\ReferenceFetcher` | Accounts, tax rates, currencies and the organisation, for Ledger's mapping screens. |
| `Support\XeroErrorClassifier` | Turns Xero's errors into what Ledger's queue should do next and what the user should read. |

| Route | Authentication | Purpose |
| --- | --- | --- |
| `GET /xero/int/v1/app` | Instance administrator | The redirect URI to register in Xero, and where the app credentials come from. Never returns a secret. |
| `POST /xero/int/v1/app/test` | Instance administrator | Asks Xero whether it accepts the client ID and secret. |
| `GET /ledger/accounting/xero/callback` (Ledger) | Public, one-time state token | Where Xero sends the browser back after consent. |
| `/ledger/int/v1/accounting/*` (Ledger) | Fleetbase session | Everything else: connecting, mapping, options, the log. |

The engine mounts at the extension route `xero` and has no pages of its own. Its `addon/extension.js` registers the provider card with Ledger (`ledger:accounting-sync`, `providers`, `xero`) and the Xero app screen in the admin area. Ledger's side of the contract is described in Ledger's `docs/accounting-sync.md`.

## Configuration

Server settings in `server/config/xero.php`:

| Key | Environment variable | Default | Purpose |
| --- | --- | --- | --- |
| `xero.client_id` | `XERO_CLIENT_ID` | | The Xero app's client ID. Wins over what is saved in the console. |
| `xero.client_secret` | `XERO_CLIENT_SECRET` | | The Xero app's client secret. |
| `xero.redirect_uri` | `XERO_REDIRECT_URI` | Built by Ledger | The redirect URI, when the one Ledger builds is not the public one. |
| `xero.timeout` | `XERO_TIMEOUT` | `30` | Seconds to wait for Xero. |
| `xero.minute_reserve` | `XERO_MINUTE_RESERVE` | `10` | Pause for a minute when this many calls or fewer are left in Xero's minute. |
| `xero.daily_reserve` | `XERO_DAILY_RESERVE` | `20` | Pause until Xero's day resets when this many calls or fewer are left. |
| `xero.scopes` | | See the file | What the user is asked to allow: contacts, invoices, payments, and reading settings. |
| `xero.api.routing.prefix` | | `xero` | Prefix of the extension's routes. |

## Development

### Fleetbase workspace linking

When working on Xero inside a full Fleetbase checkout, use Fleetbase's package linker from the repository root:

```bash
flb-package-linker enable xero --install
```

See the [Fleetbase development setup guide](https://www.fleetbase.io/docs/platform/quickstart/development-setup) for Docker mounts, the local Ember dev server and unlinking.

### Package-level development

```bash
composer install
pnpm install
```

Frontend checks:

```bash
pnpm lint
pnpm test:ember
pnpm build
```

Backend checks:

```bash
composer test:lint
composer test:types
composer test:unit
composer audit
```

Coverage needs Xdebug or PCOV:

```bash
XDEBUG_MODE=coverage composer coverage:baseline
```

The PHP tests never call Xero: every request goes to a faked HTTP client that fails the test on a call it did not expect. They run against Ledger's real models and migrations on an in-memory SQLite database, without `laravel/framework`; `scripts/pest-bootstrap.php` provides the container, config, cache and router the extension uses. To run them against a Ledger checkout instead of the installed package, set `LEDGER_PATH` to it.

## Contributing

Contributions are welcome. Please read the [contributing guide](CONTRIBUTING.md) before opening a pull request.

## Security

Please do not report security issues in public GitHub issues. Contact Fleetbase at [hello@fleetbase.io](mailto:hello@fleetbase.io) with details so the team can coordinate a responsible fix.

## License

Fleetbase Xero is open-source software licensed under the [AGPL-3.0-or-later](LICENSE.md).

Xero is a trademark of Xero Limited. This extension is not made or endorsed by Xero.
