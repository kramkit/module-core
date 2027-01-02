# Release notes

## 0.1.2 · 2027-01-02

Refresh public product guides for the installed module versions and review optional Magento diagnostics before submitting a support request.

Install alongside AI Assistant 0.1.2. The release checks covered the store connection, Magento Admin and scoped configuration apply, readback and revert across five product integrations. See [release verification](README.md#release-verification) for the tested Magento stack.

## 0.1.2-rc.2 · 2027-01-02

The integration test now checks signed proposals against the available Assistant profiles, including eight additional display settings. The Core runtime, database schema and consent requirements are unchanged from the previous candidate.

Install Core and AI Assistant 0.1.2-rc.2 together on staging. Confirm the enabled module versions in System → Tools → KramKit Extensions. Open Assistant → Settings on a supported product and review a proposal before applying it. For upgrades from 0.1.1, follow the catalog checks below.

## 0.1.2-rc.1

The Assistant now refreshes public product guides from the storefront catalog endpoint. The Extensions and Assistant caches remain separate. Signed chat and support calls continue to use the API endpoint and require existing installation permissions.

Support, bug, configuration help and Magento diagnostics tickets can now include reviewed reproduction steps, the expected result and a limited Magento environment summary. Core validates the evidence before sending it through the existing signed support connection.

Test in staging with Magento Open Source 2.4.9 and PHP 8.4. Update Core and AI Assistant together, rebuild dependency injection as required by your deployment and clean the configuration cache. Run `bin/magento kramkit:central:connection sync` twice. Confirm the first run loads or retains the current public version and the second reports no change. Upgrading from 0.1.1 requires no database changes or new consent.

## 0.1.1

Introduced the public store connection, installation inventory, update assessments and Extensions catalog.
