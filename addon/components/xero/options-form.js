import Component from '@glimmer/component';
import { action } from '@ember/object';

export const INVOICE_STATUS_APPROVED = 'AUTHORISED';
export const INVOICE_STATUS_DRAFT = 'DRAFT';

/**
 * Xero's own options, drawn under Ledger's on the Options tab and saved by that tab's button.
 *
 * Nothing is kept here: each change is reported to Ledger with `@onChange(key, value)`, and
 * what is shown is read back from `@providerOptions`. An option nobody set yet shows its
 * default, which is the same default the server uses.
 */
export default class XeroOptionsFormComponent extends Component {
    get invoiceStatus() {
        return String(this.args.providerOptions?.invoice_status ?? '').toUpperCase() === INVOICE_STATUS_DRAFT ? INVOICE_STATUS_DRAFT : INVOICE_STATUS_APPROVED;
    }

    get invoiceStatuses() {
        return [
            { value: INVOICE_STATUS_APPROVED, labelKey: 'xero.options.invoice-status-approved' },
            { value: INVOICE_STATUS_DRAFT, labelKey: 'xero.options.invoice-status-draft' },
        ];
    }

    get matchByEmail() {
        return this.args.providerOptions?.match_contacts_by_email !== false;
    }

    get matchByName() {
        return this.args.providerOptions?.match_contacts_by_name !== false;
    }

    change(key, value) {
        if (this.args.disabled || typeof this.args.onChange !== 'function') {
            return;
        }

        this.args.onChange(key, value);
    }

    @action setInvoiceStatus(event) {
        this.change('invoice_status', event.target.value === INVOICE_STATUS_DRAFT ? INVOICE_STATUS_DRAFT : INVOICE_STATUS_APPROVED);
    }

    @action setMatchByEmail(value) {
        this.change('match_contacts_by_email', Boolean(value));
    }

    @action setMatchByName(value) {
        this.change('match_contacts_by_name', Boolean(value));
    }
}
