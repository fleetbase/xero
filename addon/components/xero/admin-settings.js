import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const XERO_NAMESPACE = 'xero/int/v1';
const LEDGER_NAMESPACE = 'ledger/int/v1';
const CREDENTIALS_PATH = 'accounting/providers/xero/app-credentials';

/**
 * Where a self-hosted instance's administrator sets up the Xero app the instance connects with.
 *
 * Ledger keeps the client id and secret (encrypted) and serves them masked, for every accounting
 * provider alike. This extension's own API adds what is particular to Xero: the redirect URI to
 * register in the Xero app, and a test that asks Xero whether it accepts the credentials.
 *
 * When the server's environment provides the credentials, the form is not offered: what is
 * typed here would not be used.
 */
export default class XeroAdminSettingsComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;

    @tracked app = null;
    @tracked clientId = '';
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

    @task *save() {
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
        this.secretMask = typeof values.client_secret === 'string' ? values.client_secret : '';
        this.clientSecret = '';
    }

    @action setClientId(event) {
        this.clientId = event.target.value;
    }

    @action setClientSecret(event) {
        this.clientSecret = event.target.value;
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
