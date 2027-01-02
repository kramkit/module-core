# KramKit Core

> [Guide](https://kramkit.com/extensions/#KramKit_Core) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/)

## 0.1.2 · Stable release

Refresh public product guides from the store and check optional Magento diagnostics before sending a reviewed support request. Update AI Assistant and Core together.

Install both packages from the Magento project root so Composer uses the matching releases.

```sh
composer require kramkit/module-core:0.1.2 kramkit/module-ai-assistant:^0.1.3 --with-dependencies
```

Test on a staging copy before production use. Run the normal Magento upgrade, rebuild generated classes and static assets, and clear the affected caches.

Core is the free store connection, update assessment and public catalog client for Magento. It installs `kramkit/module-ai-assistant:^0.1` as a separate package. Product code remains local during an outage. Registration is optional. See the [0.1.2 release notes](CHANGELOG.md) for catalog refresh and upgrade instructions.

Open **System → Tools → KramKit Extensions** to inspect enabled modules and their locally verified versions. **Updates** shows the latest KramKit assessment for the connected environment. **Discover** uses public content cached by a manual or authorized scheduled refresh. Product screenshots are retrieved when an administrator opens the preview.

For the closed store trial, open **Connect store** from Extensions. A workspace owner signs in with Google and submits the HTTPS store URL, environment type and public key in **My workspace → Magento stores**. After approval, compare the fingerprint, request a one-time code and confirm inventory sharing in Magento. Disconnection clears the local grant and assessment. The workspace owner can revoke access remotely.

Use `bin/magento kramkit:store:inventory status` to view the configured store hostname and public key offline. The `connect` and `rotate` actions prompt for explicit consent and a masked one-time code. `refresh`, `catalog` and `disconnect` perform their corresponding Admin actions.

Follow the [Central API contract](docs/CENTRAL-API.md) for the installation key, one-time enrollment code, consent scopes, disconnect procedure, public catalog refresh, request envelopes and service acceptance criteria. Use `bin/magento kramkit:central:connection status` to check local state without contacting the service.

After the service is activated and your environment is verified, open **System → Tools → KramKit Connection** with the connection permission. Match the public fingerprint in **KramKit account → My workspace → Shared AI for Magento**, obtain a one-time code and confirm chat access in Magento. The store needs its own deployment signing identity. The shared route requires no merchant AI provider key. The account owner can revoke access even if the store is offline.

Scheduled public refresh requires explicit deployment configuration. Inventory transfer needs a verified connection with inventory consent and has its own store-scoped state. A staging clone requires a distinct deployment key and hostname. Shared AI chat, support and package distribution follow their respective release and activation workflows. The client reports whether each operation was confirmed.

For development install one copy of each base package, run the site's reviewed Magento setup, compile DI and deploy the required locales including `en_US`. Keep private configuration and credentials outside packages. Disconnect before moving an installation to a different owner or environment.

## Release verification

Release checks used a fresh Magento Open Source 2.4.8-p5 installation with Adobe patches, `magento/magento-jwt-framework` 2.0.3, PHP 8.4, MySQL 8.4, OpenSearch 3.10.1 and Composer 2.11.4. The checks used Magento Admin and Luma on an isolated store with seven KramKit modules. The checks covered the store connection, the Admin experience and scoped configuration changes across five product integrations. Each applied change was read back from Magento and reverted.

Composer blocked dependency resolution on a clean Magento Open Source 2.4.9 installation under its security policy for `predis/predis`. Composer security enforcement stayed enabled.
