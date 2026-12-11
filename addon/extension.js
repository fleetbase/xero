import { MenuItem, ExtensionComponent } from '@fleetbase/ember-core/contracts';

const ENGINE = '@fleetbase/xero-engine';

export default {
    setupExtension(app, universe) {
        const registry = universe.getService('registry');
        const menu = universe.getService('menu');
        const intl = app.lookup('service:intl');

        // The card on Ledger's Accounting sync page. Ledger draws the card, the mapping and the
        // log itself; Xero adds its own button, its own options and its list of organisations.
        registry.register('ledger:accounting-sync', 'providers', 'xero', {
            key: 'xero',
            label: intl.t('xero.extension-name'),
            description: intl.t('xero.card.description'),
            // A plain invoice icon, not Xero's logo: its brand rules decide where that may appear.
            logo: '/engines-dist/images/xero-sync.svg',
            connectButton: new ExtensionComponent(ENGINE, 'xero/connect-button'),
            optionsForm: new ExtensionComponent(ENGINE, 'xero/options-form'),
            tenantPicker: new ExtensionComponent(ENGINE, 'xero/tenant-picker'),
        });

        // A self-hosted instance connects through its own Xero app. Its administrator enters
        // that app's client id and secret here, and copies the redirect URI to register in Xero.
        menu.registerAdminMenuPanel(
            intl.t('xero.extension-name'),
            [
                new MenuItem({
                    title: intl.t('xero.admin.menu-title'),
                    icon: 'key',
                    slug: 'xero-app',
                    component: new ExtensionComponent(ENGINE, 'xero/admin-settings'),
                }),
            ],
            { slug: 'xero' }
        );
    },
};
