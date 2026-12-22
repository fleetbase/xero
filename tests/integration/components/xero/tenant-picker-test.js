import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

const TENANTS = [
    { id: 'tenant-1', name: 'Acme Limited', country: 'NZ', currency: 'NZD' },
    { id: 'tenant-2', name: 'Acme Holdings' },
    // Nothing to select: left out.
    { name: 'No id' },
];

module('Integration | Component | xero/tenant-picker', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.tenants = TENANTS;
        this.selected = [];
        this.onSelect = (id) => {
            this.selected.push(id);
            return Promise.resolve();
        };
    });

    test('it lists the organisations with their country and currency', async function (assert) {
        await render(hbs`<Xero::TenantPicker @tenants={{this.tenants}} @onSelect={{this.onSelect}} />`);

        assert.dom('[data-test-xero-tenant]').exists({ count: 2 });
        assert.dom('[data-test-xero-tenant="tenant-1"] .xero-tenant-name').hasText('Acme Limited');
        assert.dom('[data-test-xero-tenant="tenant-1"] .xero-tenant-meta').hasText('NZ · NZD');
        assert.dom('[data-test-xero-tenant="tenant-2"] .xero-tenant-meta').doesNotExist();
    });

    test('choosing one hands its tenant id to Ledger', async function (assert) {
        await render(hbs`<Xero::TenantPicker @tenants={{this.tenants}} @onSelect={{this.onSelect}} />`);

        await click('[data-test-xero-tenant="tenant-2"] [data-test-xero-use-tenant]');

        assert.deepEqual(this.selected, ['tenant-2']);
    });

    test('a second click while Ledger is saving is ignored, and a failure frees the buttons', async function (assert) {
        let fail;
        this.onSelect = (id) => {
            this.selected.push(id);
            return new Promise((resolve, reject) => (fail = reject));
        };

        await render(hbs`<Xero::TenantPicker @tenants={{this.tenants}} @onSelect={{this.onSelect}} />`);

        // Not awaited: the click settles only when the promise does.
        click('[data-test-xero-tenant="tenant-1"] [data-test-xero-use-tenant]').catch(() => {});
        await new Promise((resolve) => setTimeout(resolve, 0));

        assert.dom('[data-test-xero-tenant="tenant-2"] [data-test-xero-use-tenant]').isDisabled();

        fail(new Error('Ledger said no'));
        await settled();

        assert.deepEqual(this.selected, ['tenant-1']);
        assert.dom('[data-test-xero-tenant="tenant-2"] [data-test-xero-use-tenant]').isNotDisabled();
    });

    test('nothing can be chosen while disabled', async function (assert) {
        await render(hbs`<Xero::TenantPicker @tenants={{this.tenants}} @onSelect={{this.onSelect}} @disabled={{true}} />`);

        assert.dom('[data-test-xero-tenant="tenant-1"] [data-test-xero-use-tenant]').isDisabled();
    });

    test('it says so when Xero returned no organisation', async function (assert) {
        this.tenants = [];

        await render(hbs`<Xero::TenantPicker @tenants={{this.tenants}} @onSelect={{this.onSelect}} />`);

        assert.dom('[data-test-xero-no-tenants]').exists();
        assert.dom('[data-test-xero-tenant]').doesNotExist();
    });
});
