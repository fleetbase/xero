import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

const REDIRECT_URI = 'https://api.example.test/ledger/accounting/xero/callback';
const MASK = '••••••••';
const CREDENTIALS_PATH = 'accounting/providers/xero/app-credentials';

module('Integration | Component | xero/admin-settings', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const calls = (this.calls = { requests: [], success: [], error: [], serverError: [] });
        const answers = (this.answers = {
            app: { redirect_uri: REDIRECT_URI, redirect_uri_allowed: true, configured: false, source: 'none' },
            credentials: { fields: [], values: {}, source: 'none' },
            test: { ok: true, message: 'Xero accepted the client ID and secret.' },
        });

        const answer = (method, path, data, options) => {
            calls.requests.push({ method, path, data, namespace: options.namespace });

            const value = path === 'app' ? answers.app : path === 'app/test' ? answers.test : answers.credentials;

            return value instanceof Error ? Promise.reject(value) : Promise.resolve(value);
        };

        this.owner.register(
            'service:fetch',
            class extends Service {
                get(path, query, options) {
                    return answer('GET', path, query, options);
                }
                put(path, data, options) {
                    return answer('PUT', path, data, options);
                }
                post(path, data, options) {
                    return answer('POST', path, data, options);
                }
            }
        );
        this.owner.register(
            'service:notifications',
            class extends Service {
                success(message) {
                    calls.success.push(message);
                }
                error(message) {
                    calls.error.push(message);
                }
                serverError(error) {
                    calls.serverError.push(error);
                }
            }
        );

        this.t = (key) => this.owner.lookup('service:intl').t(key);

        // The console's settings bar: its Save and Discard run the page's draft.
        this.draft = () => this.owner.lookup('service:settings-draft').sources.find((source) => source.args?.onSave);
        this.saveDraft = async () => {
            await this.draft().save();
            await settled();
        };
    });

    test('it loads the redirect URI from Xero and the credentials from Ledger', async function (assert) {
        await render(hbs`<Xero::AdminSettings />`);

        assert.deepEqual(this.calls.requests, [
            { method: 'GET', path: 'app', data: {}, namespace: 'xero/int/v1' },
            { method: 'GET', path: CREDENTIALS_PATH, data: {}, namespace: 'ledger/int/v1' },
        ]);
        assert.dom('[data-test-xero-redirect-uri]').hasText(REDIRECT_URI);
        assert.dom('[data-test-xero-redirect-refused]').doesNotExist();
        assert.dom('[data-test-xero-client-id]').hasValue('');
        assert.dom('[data-test-xero-client-secret]').hasValue('');
        assert.dom('[data-test-xero-client-id]').hasAttribute('placeholder', this.t('xero.admin.client-id-placeholder'));
        assert.dom('[data-test-xero-client-secret]').hasAttribute('placeholder', this.t('xero.admin.client-secret-placeholder'));
    });

    test('a stored secret is shown as its mask and never as a value', async function (assert) {
        this.answers.app = { ...this.answers.app, configured: true, source: 'saved' };
        this.answers.credentials = { fields: [], values: { client_id: 'saved-id', client_secret: MASK }, source: 'saved' };

        await render(hbs`<Xero::AdminSettings />`);

        assert.dom('[data-test-xero-client-id]').hasValue('saved-id');
        assert.dom('[data-test-xero-client-secret]').hasValue('');
        assert.dom('[data-test-xero-client-secret]').hasAttribute('placeholder', MASK);
    });

    test('saving sends the values to Ledger and reads the app again', async function (assert) {
        await render(hbs`<Xero::AdminSettings />`);

        await fillIn('[data-test-xero-client-id]', '  new-id ');
        await fillIn('[data-test-xero-client-secret]', 'new-secret');

        this.answers.app = { ...this.answers.app, configured: true, source: 'saved' };
        this.answers.credentials = { fields: [], values: { client_id: 'new-id', client_secret: MASK }, source: 'saved' };
        assert.deepEqual(this.draft().fields, [this.t('xero.admin.client-id'), this.t('xero.admin.client-secret')], 'the settings bar lists both');
        await this.saveDraft();

        assert.deepEqual(this.calls.requests.slice(2), [
            { method: 'PUT', path: CREDENTIALS_PATH, data: { values: { client_id: 'new-id', client_secret: 'new-secret' } }, namespace: 'ledger/int/v1' },
            { method: 'GET', path: 'app', data: {}, namespace: 'xero/int/v1' },
        ]);
        assert.deepEqual(this.calls.success, [this.t('xero.admin.saved')]);
        assert.dom('[data-test-xero-client-id]').hasValue('new-id');
        assert.dom('[data-test-xero-client-secret]').hasValue('', 'the secret typed is not kept on screen');
        assert.deepEqual(this.draft().fields, [], 'nothing is left unsaved');
    });

    test('discarding puts back what was saved', async function (assert) {
        this.answers.credentials = { fields: [], values: { client_id: 'saved-id', client_secret: MASK }, source: 'saved' };

        await render(hbs`<Xero::AdminSettings />`);
        await fillIn('[data-test-xero-client-id]', 'other-id');
        await fillIn('[data-test-xero-client-secret]', 'other-secret');

        this.draft().discard();
        await settled();

        assert.dom('[data-test-xero-client-id]').hasValue('saved-id');
        assert.dom('[data-test-xero-client-secret]').hasValue('');
        assert.deepEqual(this.draft().fields, []);
    });

    test('a refused save is reported and nothing is lost', async function (assert) {
        await render(hbs`<Xero::AdminSettings />`);
        await fillIn('[data-test-xero-client-id]', 'new-id');

        this.answers.credentials = new Error('Not allowed.');
        await this.saveDraft();

        assert.strictEqual(this.calls.serverError.length, 1);
        assert.deepEqual(this.calls.success, []);
        assert.dom('[data-test-xero-client-id]').hasValue('new-id');
    });

    test('the test button shows what Xero made of the saved credentials', async function (assert) {
        this.answers.app = { ...this.answers.app, configured: true, source: 'saved' };

        await render(hbs`<Xero::AdminSettings />`);
        await click('[data-test-xero-test]');

        assert.deepEqual(this.calls.requests.at(-1), { method: 'POST', path: 'app/test', data: {}, namespace: 'xero/int/v1' });
        assert.dom('[data-test-xero-test-result]').hasText('Xero accepted the client ID and secret.');
        assert.dom('[data-test-xero-test-result]').hasClass('is-success');

        this.answers.test = { ok: false, message: 'Xero does not recognise this client ID and secret.' };
        await click('[data-test-xero-test]');

        assert.dom('[data-test-xero-test-result]').hasText('Xero does not recognise this client ID and secret.');
        assert.dom('[data-test-xero-test-result]').hasClass('is-danger');

        this.answers.test = new Error('Network down.');
        await click('[data-test-xero-test]');

        assert.dom('[data-test-xero-test-result]').hasText('Network down.');
    });

    test('there is nothing to test before credentials exist', async function (assert) {
        await render(hbs`<Xero::AdminSettings />`);

        assert.dom('[data-test-xero-test]').isDisabled();
    });

    test('credentials from the environment hide the form but keep the redirect URI and the test', async function (assert) {
        this.answers.app = { ...this.answers.app, configured: true, source: 'env' };

        await render(hbs`<Xero::AdminSettings />`);

        assert.dom('[data-test-xero-from-environment]').exists();
        assert.dom('[data-test-xero-client-id]').doesNotExist();
        assert.dom('[data-test-xero-client-secret]').doesNotExist();
        assert.dom('[data-test-xero-draft]').doesNotExist('nothing to save');
        assert.dom('[data-test-xero-redirect-uri]').hasText(REDIRECT_URI);
        assert.dom('[data-test-xero-test]').isNotDisabled();
    });

    test('a redirect URI Xero would refuse carries a warning', async function (assert) {
        this.answers.app = { ...this.answers.app, redirect_uri: 'http://fleetbase.internal/ledger/accounting/xero/callback', redirect_uri_allowed: false };

        await render(hbs`<Xero::AdminSettings />`);

        assert.dom('[data-test-xero-redirect-refused]').exists();
    });

    test('a failed load says why', async function (assert) {
        this.answers.app = new Error('You are not an administrator.');

        await render(hbs`<Xero::AdminSettings />`);

        assert.dom('[data-test-xero-admin-error]').hasText('You are not an administrator.');
        assert.dom('[data-test-xero-redirect-uri]').doesNotExist();
    });

    test('the redirect URI can be copied', async function (assert) {
        const copied = [];
        const original = Object.getOwnPropertyDescriptor(navigator, 'clipboard');
        Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: (text) => (copied.push(text), Promise.resolve()) } });

        try {
            await render(hbs`<Xero::AdminSettings />`);
            await click('[data-test-xero-copy]');

            assert.deepEqual(copied, [REDIRECT_URI]);
            assert.deepEqual(this.calls.success, [this.t('xero.admin.redirect-uri-copied')]);

            Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: () => Promise.reject(new Error('denied')) } });
            await click('[data-test-xero-copy]');

            assert.deepEqual(this.calls.error, [this.t('xero.admin.redirect-uri-copy-failed')]);
        } finally {
            if (original) {
                Object.defineProperty(navigator, 'clipboard', original);
            } else {
                delete navigator.clipboard;
            }
        }
    });
});
