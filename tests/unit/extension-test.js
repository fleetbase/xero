import { module, test } from 'qunit';
import extension from '@fleetbase/xero-engine/extension';

module('Unit | extension', function (hooks) {
    hooks.beforeEach(function () {
        const calls = (this.calls = { services: [], registered: [], panels: [] });

        this.app = {
            lookup(name) {
                calls.services.push(name);
                // The key stands in for the text, so the test shows which key each string uses.
                return { t: (key) => key };
            },
        };
        this.universe = {
            getService(name) {
                calls.services.push(name);

                if (name === 'registry') {
                    return {
                        register(section, list, key, value) {
                            calls.registered.push({ section, list, key, value });
                        },
                    };
                }

                return {
                    registerAdminMenuPanel(title, items, options) {
                        calls.panels.push({ title, items, options });
                    },
                };
            },
        };
    });

    test("it registers Xero's card with Ledger's accounting sync", function (assert) {
        extension.setupExtension(this.app, this.universe);

        assert.deepEqual(this.calls.services, ['registry', 'menu', 'service:intl']);
        assert.strictEqual(this.calls.registered.length, 1);

        const [{ section, list, key, value }] = this.calls.registered;
        assert.strictEqual(section, 'ledger:accounting-sync');
        assert.strictEqual(list, 'providers');
        assert.strictEqual(key, 'xero');
        assert.strictEqual(value.key, 'xero');
        assert.strictEqual(value.label, 'xero.extension-name');
        assert.strictEqual(value.description, 'xero.card.description');
        assert.true(value.logo.startsWith('data:image/png;base64,'), 'the logo is inlined');

        for (const [slot, name] of [
            ['connectButton', 'xero/connect-button'],
            ['optionsForm', 'xero/options-form'],
            ['tenantPicker', 'xero/tenant-picker'],
        ]) {
            assert.strictEqual(value[slot].engine, '@fleetbase/xero-engine', `${slot} comes from this engine`);
            assert.strictEqual(value[slot].name, name);
        }
    });

    test('it adds the Xero app screen to the admin area', function (assert) {
        extension.setupExtension(this.app, this.universe);

        assert.strictEqual(this.calls.panels.length, 1);

        const [{ title, items, options }] = this.calls.panels;
        assert.strictEqual(title, 'xero.extension-name');
        assert.deepEqual(options, { slug: 'xero' });
        assert.strictEqual(items.length, 1);
        assert.strictEqual(items[0].title, 'xero.admin.menu-title');
        assert.strictEqual(items[0].slug, 'xero-app');
        assert.strictEqual(items[0].component.engine, '@fleetbase/xero-engine');
        assert.strictEqual(items[0].component.name, 'xero/admin-settings');
    });
});
