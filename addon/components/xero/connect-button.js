import Component from '@glimmer/component';
import { action } from '@ember/object';

/**
 * The button that sends a user to Xero to connect, or to reconnect, an organisation.
 *
 * Xero asks apps to word this button "Connect to Xero". Ledger does the work: `@onConnect`
 * asks the API for the consent address and sends the browser there.
 */
export default class XeroConnectButtonComponent extends Component {
    /** A connection that exists already is being connected again. */
    get isReconnect() {
        return ['needs_reconnect', 'disconnected'].includes(this.args.connection?.status);
    }

    get isDisabled() {
        return Boolean(this.args.disabled || this.args.isLoading);
    }

    @action connect() {
        if (this.isDisabled || typeof this.args.onConnect !== 'function') {
            return;
        }

        return this.args.onConnect();
    }
}
