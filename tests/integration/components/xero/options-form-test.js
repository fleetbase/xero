import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, select, click, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

module('Integration | Component | xero/options-form', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.changes = [];
        this.onChange = (key, value) => this.changes.push([key, value]);
        this.options = {};
        this.disabled = false;
    });

    test('options nobody set show the defaults the server uses', async function (assert) {
        await render(hbs`<Xero::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-xero-invoice-status]').hasValue('AUTHORISED');
        assert.deepEqual(
            findAll('[data-test-xero-invoice-status] option').map((option) => option.value),
            ['AUTHORISED', 'DRAFT']
        );
        assert.dom('[data-test-xero-match-by-email]').hasAttribute('aria-checked', 'true');
        assert.dom('[data-test-xero-match-by-name]').hasAttribute('aria-checked', 'true');
        assert.deepEqual(this.changes, [], 'showing a default does not change anything');
    });

    test('it shows what was saved', async function (assert) {
        this.options = { invoice_status: 'draft', match_contacts_by_email: false, match_contacts_by_name: true };

        await render(hbs`<Xero::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-xero-invoice-status]').hasValue('DRAFT');
        assert.dom('[data-test-xero-match-by-email]').hasAttribute('aria-checked', 'false');
        assert.dom('[data-test-xero-match-by-name]').hasAttribute('aria-checked', 'true');
    });

    test('it reports each change to Ledger by key and value', async function (assert) {
        await render(hbs`<Xero::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        await select('[data-test-xero-invoice-status]', 'DRAFT');
        await select('[data-test-xero-invoice-status]', 'AUTHORISED');

        await click('[data-test-xero-match-by-email]');
        await click('[data-test-xero-match-by-name]');

        assert.deepEqual(this.changes, [
            ['invoice_status', 'DRAFT'],
            ['invoice_status', 'AUTHORISED'],
            ['match_contacts_by_email', false],
            ['match_contacts_by_name', false],
        ]);
    });

    test('a user who may not manage accounting sync cannot change anything', async function (assert) {
        this.disabled = true;

        await render(hbs`<Xero::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} @disabled={{this.disabled}} />`);

        assert.dom('[data-test-xero-invoice-status]').isDisabled();

        await click('[data-test-xero-match-by-email]');

        assert.deepEqual(this.changes, []);
    });
});
