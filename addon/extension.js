import { MenuItem, ExtensionComponent } from '@fleetbase/ember-core/contracts';

const ENGINE = '@fleetbase/xero-engine';

// The card's logo, inlined as a 96 px PNG. A path under /engines-dist does not exist when the engine is
// loaded from the registry at runtime (its files are served from the API), and extension.js may import
// nothing from the engine, so the image travels in this module.
const LOGO =
    'data:image/png;base64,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';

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
            logo: LOGO,
            connectButton: new ExtensionComponent(ENGINE, 'xero/connect-button'),
            optionsForm: new ExtensionComponent(ENGINE, 'xero/options-form'),
            tenantPicker: new ExtensionComponent(ENGINE, 'xero/tenant-picker'),
        });

        // A self-hosted instance connects through its own Xero app. Its administrator enters
        // that app's client id and secret here, and copies the redirect URI to register in Xero.
        // System admin lists it under Extensions › Xero; description, keywords and settings feed
        // the admin search.
        menu.registerAdminMenuPanel(
            intl.t('xero.extension-name'),
            [
                new MenuItem({
                    title: intl.t('xero.admin.menu-title'),
                    icon: 'key',
                    slug: 'xero-app',
                    priority: 10,
                    description: intl.t('xero.admin.menu-description'),
                    keywords: ['xero', 'accounting', 'oauth', 'client id', 'client secret', 'redirect uri', 'callback'],
                    settings: [
                        { label: intl.t('xero.admin.redirect-uri-label'), section: intl.t('xero.admin.redirect-uri-title'), keywords: ['callback', 'redirect'] },
                        { label: intl.t('xero.admin.client-id'), section: intl.t('xero.admin.credentials-title') },
                        { label: intl.t('xero.admin.client-secret'), section: intl.t('xero.admin.credentials-title') },
                    ],
                    component: new ExtensionComponent(ENGINE, 'xero/admin-settings'),
                }),
            ],
            { slug: 'xero' }
        );
    },
};
