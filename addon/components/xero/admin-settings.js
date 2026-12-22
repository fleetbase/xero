import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const XERO_NAMESPACE = 'xero/int/v1';
const LEDGER_NAMESPACE = 'ledger/int/v1';
const CREDENTIALS_PATH = 'accounting/providers/xero/app-credentials';

/**
 * Where a self-hosted instance's administrator sets up the Xero app the instance connects with:
 * System admin › Extensions › Xero › Xero app.
 *
 * Ledger keeps the client id and secret (encrypted) and serves them masked, for every accounting
 * provider alike. This extension's own API adds what is particular to Xero: the redirect URI to
 * register in the Xero app, and a test that asks Xero whether it accepts the credentials.
 *
 * When the server's environment provides the credentials, the form is not offered: what is
 * typed here would not be used.
 *
 * Edits are reported to the console's settings bar (`changes`), whose Save and Discard run
 * `save` and `discard`, as on the console's own admin pages.
 */
export default class XeroAdminSettingsComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;

    @tracked app = null;
    @tracked clientId = '';
    /** The client id as saved, to tell what changed. */
    @tracked savedClientId = '';
    @tracked clientSecret = '';
    /** The secret as Ledger shows it once one is stored: a mask, never the value. */
    @tracked secretMask = '';
    @tracked error = null;
    @tracked testResult = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get fromEnvironment() {
        return this.app?.source === 'env';
    }

    get redirectUri() {
        return this.app?.redirect_uri ?? '';
    }

    get redirectUriRefused() {
        return Boolean(this.app) && this.app.redirect_uri_allowed === false;
    }

    /** What the settings bar lists as unsaved: an edited client id, a newly typed secret. */
    get changes() {
        if (!this.app || this.fromEnvironment) {
            return [];
        }

        const changes = [];
        if (this.clientId.trim() !== this.savedClientId) {
            changes.push(this.intl.t('xero.admin.client-id'));
        }
        if (this.clientSecret.trim() !== '') {
            changes.push(this.intl.t('xero.admin.client-secret'));
        }

        return changes;
    }

    get canTest() {
        return Boolean(this.app?.configured) && this.test.isIdle;
    }

    @task *load() {
        try {
            const [app, credentials] = yield Promise.all([this.fetch.get('app', {}, { namespace: XERO_NAMESPACE }), this.fetch.get(CREDENTIALS_PATH, {}, { namespace: LEDGER_NAMESPACE })]);

            this.app = app;
            this.accept(credentials);
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? this.intl.t('xero.admin.load-failed');
        }
    }

    @task({ drop: true }) *save() {
        try {
            // An empty secret keeps the stored one; that is Ledger's rule for every provider.
            const credentials = yield this.fetch.put(
                CREDENTIALS_PATH,
                { values: { client_id: this.clientId.trim(), client_secret: this.clientSecret.trim() } },
                { namespace: LEDGER_NAMESPACE }
            );

            this.accept(credentials);
            this.app = yield this.fetch.get('app', {}, { namespace: XERO_NAMESPACE });
            this.testResult = null;
            this.notifications.success(this.intl.t('xero.admin.saved'));
        } catch (error) {
            // Reported through notifications, which is how the settings bar knows to keep the changes.
            this.notifications.serverError(error);
        }
    }

    @task *test() {
        try {
            this.testResult = yield this.fetch.post('app/test', {}, { namespace: XERO_NAMESPACE });
        } catch (error) {
            this.testResult = { ok: false, message: error?.message ?? this.intl.t('xero.admin.test-failed') };
        }
    }

    accept(credentials) {
        const values = credentials?.values ?? {};

        this.clientId = typeof values.client_id === 'string' ? values.client_id : '';
        this.savedClientId = this.clientId;
        this.secretMask = typeof values.client_secret === 'string' ? values.client_secret : '';
        this.clientSecret = '';
    }

    @action discard() {
        this.clientId = this.savedClientId;
        this.clientSecret = '';
    }

    /** A result was about the saved credentials: once they are edited, it no longer says anything about what is on screen. */
    @action setClientId(event) {
        this.clientId = event.target.value;
        this.testResult = null;
    }

    @action setClientSecret(event) {
        this.clientSecret = event.target.value;
        this.testResult = null;
    }

    @action async copyRedirectUri() {
        try {
            await navigator.clipboard.writeText(this.redirectUri);
            this.notifications.success(this.intl.t('xero.admin.redirect-uri-copied'));
        } catch (error) {
            this.notifications.error(this.intl.t('xero.admin.redirect-uri-copy-failed'));
        }
    }
}
