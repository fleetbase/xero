import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

/**
 * The list of Xero organisations a user allowed, when there is more than one to choose from.
 *
 * A Xero user can tick several organisations on the consent screen; Ledger syncs one per
 * company, so the user picks it here. `@onSelect` takes the organisation's Xero tenant id.
 */
export default class XeroTenantPickerComponent extends Component {
    /** The organisation whose button was clicked, so the others can be locked while Ledger saves. */
    @tracked selecting = null;

    get tenants() {
        return (this.args.tenants ?? []).filter((tenant) => tenant?.id);
    }

    @action async select(tenant) {
        if (this.args.disabled || this.selecting || typeof this.args.onSelect !== 'function') {
            return;
        }

        this.selecting = tenant.id;

        try {
            await this.args.onSelect(tenant.id);
        } catch (error) {
            // Ledger tells the user what went wrong. A save that was cancelled because the
            // page moved on rejects too, and is not an error.
        } finally {
            // Ledger replaces this list with the connected card when it worked. When it did
            // not, the buttons must work again.
            if (!this.isDestroying && !this.isDestroyed) {
                this.selecting = null;
            }
        }
    }
}
