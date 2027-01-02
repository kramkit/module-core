# KramKit Central API v1

The Extensions client targets `https://kramkit.com` for the closed Magento store and inventory trial. The closed pilot for shared AI and support uses `https://api.kramkit.com`. The gateway operator guide is `docs/AI-GATEWAY.md` in the website project. Chat and support have independent permissions. The client reports the observed result of a request and uses locally stored public content where available.

## Store inventory and Extensions trial

Use **System → Tools → KramKit Extensions** with `KramKit_Core::extensions` to view local enabled modules, read assessments and fetch the public catalog. `KramKit_Core::inventory` grants management of the store connection and manual inventory refresh. All mutations require POST and a valid Magento Admin form key. Opening a page uses local inventory and cached responses. A persistent message within Extensions describes the optional connection. Scheduled public sync requires explicit `kramkit/central/public_sync` in deployment configuration. The scheduled job runs every six hours and sends inventory only when the current environment has a usable inventory grant.

Use `bin/magento kramkit:store:inventory status` to view the hostname, environment public key and fingerprint. The owner signs in to the KramKit workspace through Google, opens **Magento stores**, submits the HTTPS store URL, environment and public key and waits for verification. The portal records the business type, description and owner-approved environment. After verification the owner grants inventory consent and can issue a code valid for five minutes. Match the hostname and fingerprint in Magento before supplying the code through **Connect store**, **Replace authorization**, `connect` or `rotate`. The credential lasts 30 days. Browser and CLI flows require explicit local consent.

| Trial command | Request | Successful `data` |
| --- | --- | --- |
| `POST /v1/installation/connect` | `authorization_code`, deployment `public_key`, canonical `hostname` and `scopes: ["inventory"]`. | `customer_id`, `installation_id`, `token`, `public_key`, `hostname`, `expires_at` in Unix seconds and `scopes: ["inventory"]`. |
| `POST /v1/installation/inventory` | Canonical `hostname`, `modules` object mapping enabled KramKit Magento module names to exact versions or null, and `runtime`. | `received_at` in Unix seconds and `assessments`. |
| `POST /v1/installation/disconnect` | Empty object. | HTTP 204. |

Core derives the DNS hostname from the default storefront’s configured base URL. The store connection requires both the original hostname and the deployment signing key. Use a distinct deployment key and hostname for each clone. `runtime` contains `magento`, `php`, `extensions` as lowercase names, `theme` for the default storefront view, and `packages` for the relevant installed Composer dependencies and KramKit packages. Unverified versions use null. Core uses local release metadata for manually installed KramKit modules and reports those versions in `modules`. Composer versions come from Composer's installed metadata. The consent UI lists the approved fields.

Each assessment contains `module`, `package`, `installed`, `target`, `status`, `reasons` and `plan`. The server supplies the authorized target versions and evaluates the submitted environment. Status is `compatible`, `configuration_required`, `incompatible` or `unverified`. The plan includes `changes`, `risks`, `dependencies`, `database`, `configuration`, `maintenance`, `checks`, `rollback` and a list of `commands` for review. Magento displays the reviewed values as text. The recorded assessments and receipt time are stored encrypted alongside the grant. If the local inventory changes, request a fresh assessment. Renewal or local disconnection discards the earlier report. Local disconnection clears credentials before attempting remote revocation. If remote revocation is unconfirmed, revoke it from **Magento stores**.

Trial public catalog reads are unauthenticated. Use the schema 1 format below with an empty `delta_from` array. Product records can include `category` and a screenshot URL under `https://kramkit.com/assets/media/` ending in `.webp`. The Admin initiates that screenshot request on demand. Installation eligibility comes from an authenticated assessment or the KramKit workspace.

The synthetic wire fixture is `Test/Integration/inventory.php`. Set `KRAMKIT_TEST_AUTOLOAD` to an absolute Magento `vendor/autoload.php` path. The fixture writes its generated public key and synthetic hostname as the first JSON line. A local Django test driver prepares the approved installation and writes the `authorization_code`. The optional `expected_assessments` maps module names to the expected `target` and `status`. Relay each request line (`method`, `target`, `body`, `headers`) to the loopback Django service and return one line containing `status`, `body` and `headers`. The fixture exits successfully after `{"done":true}`. Use temporary synthetic credentials and keep the interchange in the local test process.

## Client capabilities

`KramKit_Core` depends on `KramKit_AiAssistant`. Assistant alone uses an offline implementation of `KramKit\AiAssistant\Api\CentralInterface`. When Core is enabled, it supplies the same interface over local state and Central.

| Method | Behavior |
| --- | --- |
| `connected(): bool` | Checks local state for a current credential and the matching environment key. |
| `inventory(): array` | Reads enabled KramKit module names and verified package versions as a map. An unverified version is `null`. |
| `catalog(): array` | Returns locally stored public catalog sections with `version` and UTC `updated_at`. When unavailable, metadata is null and sections are empty. |
| `sync(): array` | Performs one public catalog refresh. Returns `status` and the usable local `version`. |
| `request(string $operation, array $payload = []): array` | Calls an allowlisted Central operation. The local response contains `status` and `data`. |

The client uses HTTPS with peer and hostname verification through the platform trust store. It requires TLS 1.2 or newer, disables redirects and proxies, and limits connections to two seconds. Requests have an eight-second total timeout, except for the exact `POST /v1/assistant/chat` on `https://api.kramkit.com`, which has a twenty-second total timeout. The transport does not retry requests. Targets are fixed under `/v1/` on the service origin. The request body is capped at 128 KiB and the decoded HTTP body received from the service at 2 MiB. Public catalog requests omit installation identity, signatures, credentials and inventory.

Use UTF-8 JSON objects for request and response envelopes. Successful JSON operations return HTTP 200 or 201 with `{"data":{...}}`. Inventory updates and disconnection may use HTTP 204. The client validates response fields needed for each caller and ignores unspecified fields. Errors have stable local status values. The chat client recognizes one fixed error code on HTTP 502. All error details and partial replies are discarded.

| HTTP | Local status |
| --- | --- |
| 400 or 422, or invalid required JSON fields | `invalid` |
| 401 | `unauthorized` |
| 402 | `quota_exhausted` |
| 403 | `forbidden` |
| 404 | `not_found` |
| 409 | `conflict` |
| 429 | `rate_limited` |
| 502 with JSON code `incomplete_reply` on chat | `incomplete_reply` |
| 504 on chat | `timeout` |
| Other status, TLS or transport failure | `unavailable` |

Local absence or expiration of a usable credential returns `offline`. Missing local consent returns `forbidden`. A public refresh may additionally return `updated`, `unchanged` or `busy`. An operator can explicitly retry an authenticated mutation. The next scheduled refresh or a separate operator action can retry public reads.

## Shared AI client enrollment and scope

Generate a different random 32-byte Ed25519 seed for each environment. Inject its standard padded base64 value into `KRAMKIT_CENTRAL_SIGNING_KEY` through the deployment secret store for the Magento PHP web, CLI and cron processes. Keep the seed out of the database, source, shared configuration and clone artifacts. Generate a fresh key for a new staging environment even when provisioning it from a production database. Keep the PHP system clock synchronized.

Magento shell operators manage connection state through the following commands.

```sh
bin/magento kramkit:central:connection status
bin/magento kramkit:central:connection connect --scope=chat
bin/magento kramkit:central:connection disconnect
bin/magento kramkit:central:connection sync
```

Use **System → Tools → KramKit Connection** with the `KramKit_Core::connection` permission or the CLI above. The deployment key authenticates Magento independently of the AI provider. Supply only the public key to the operator for independent workspace, environment and store-control verification. The public fingerprint shown on both screens is the first 16 lowercase hex digits of the key ID. The pilot admits one approved development environment.

The verified workspace owner signs in to the KramKit account, opens **My workspace → Shared AI for Magento**, checks the hostname, environment, region and fingerprint and selects chat, support or both. Select the same permissions locally. Feature counts require a separate workspace approval and an explicit choice on each feature request. Request the code within ten minutes of sign-in. Enter it once within five minutes in the masked Admin form or CLI. A successful connection replaces the previous grant for 30 days. Admin actions require a valid form key. Disconnect before dropping a previously approved permission. The form cannot replace a grant containing unrelated scopes. Revoke unused codes or active access from the workspace, including after an unconfirmed remote disconnect. Re-enroll after expiration or rotation.

The CLI status command displays the environment public key. The store inventory trial uses its own enrollment on the store origin. This pilot does not accept inventory on the API origin.

| Scope | Approved data and purpose |
| --- | --- |
| `chat` | Selected chat messages and response schema for eligible shared AI requests. |
| `support` | Operator-reviewed ticket subject, body and limited module context, optional reproduction evidence for trouble reports, an opaque operator identifier, replies and unread status. |
| `inventory` | Enabled KramKit module names and verified versions for this environment's inventory. |

The client stores credentials and granted scopes together with the public key, consent time and last confirmed inventory sync time. It encrypts the record using Magento's encryptor. It checks both the current environment key and relevant consent before doing any authenticated network work. A copied database and Magento encryption key still require the original deployment-only signing seed to authorize a request. Canonical bytes are signed on every authenticated request. The server rejects requests without proof from the key registered to that credential. Local disconnection deletes the credential and consent before it attempts remote revocation. The portal must offer immediate revocation for remote revocation failures and atomic replacement when an authorized operator reconnects or rotates a credential. Replacing the Magento encryption key or environment signing seed may require enrollment again.

### Request signatures

Enrollment and all authenticated routes use the following headers.

| Header | Encoding |
| --- | --- |
| `X-KramKit-Key-Id` | Lowercase hex SHA-256 of the raw 32-byte Ed25519 public key. |
| `X-KramKit-Timestamp` | UTC Unix timestamp as ASCII decimal seconds. |
| `X-KramKit-Nonce` | 16 random bytes as lowercase hex. |
| `X-KramKit-Signature` | Standard padded base64 of the 64-byte detached Ed25519 signature. |
| `Authorization` | `Bearer <token>` on credential-authenticated routes. Enrollment omits it. |

Join these eight fields in order with one ASCII newline and no trailing newline.

1. The literal `kramkit-central-v1`.
2. The uppercase HTTP method.
3. The exact origin-form target, including the query string if present.
4. The timestamp header.
5. The nonce header.
6. The key ID header.
7. Lowercase hex SHA-256 of the raw bearer token or the empty byte string for enrollment.
8. Lowercase hex SHA-256 of the exact HTTP body bytes.

Verify the signature before accepting a request. Reject timestamps beyond a five-minute window and consume each nonce atomically for the entire time it can fall within that window. The server derives customer and installation identity from the verified grant, checks the active organization, environment, role and scope on every resource access, and rejects identifiers outside the verified tenant. Tokens, codes, raw signed messages and private content are excluded from logs and public caches. Server limits and retention require agreement before processing real merchant data.

| Operation | Request body | Successful `data` |
| --- | --- | --- |
| `POST /v1/installation/connect` | `authorization_code`, `public_key` and `scopes`. The key is standard padded base64. | `customer_id`, `installation_id`, `token`, `public_key`, `expires_at` as UTC Unix seconds, and the resulting subset of `scopes`. |
| `POST /v1/installation/disconnect` | Empty object. | Empty object or HTTP 204. |
| `POST /v1/installation/inventory` | `modules` object mapping enabled Magento module names to release strings or null. | Empty object or HTTP 204. |

Customer and installation identifiers are opaque. Authorization codes are 16–512 URL-safe ASCII characters. Bearer tokens are 32–2,048 characters. Allowed code and token characters are `A-Z a-z 0-9 . _ ~ -`. Other protocol identifiers are 1–128 characters from `A-Z a-z 0-9 _ -`. Public and private API permissions must remain separate from package access, billing, temporary service grants and Magento Admin ACL.

## Public catalog

All items are public English source material with version-qualified documentation. Extensions and Assistant both read the public catalog from `https://kramkit.com` and keep independent local snapshots. Signed chat and support requests stay on `https://api.kramkit.com`. Use `kramkit:store:inventory catalog` for the trial catalog and `kramkit:central:connection sync` for the shared AI reference catalog. Local reads use the cached data.

1. Request `GET /v1/catalog/manifest` with the last accepted `If-None-Match` header, if available. HTTP 304 keeps the accepted snapshot. HTTP 200 returns a bounded ETag and the manifest body.
2. A manifest contains `schema: 1`, a positive monotonic integer `version` and `delta_from` listing up to 32 earlier versions for which a delta is available. Versions identify immutable content.
3. An initial refresh or unsupported base requests `GET /v1/catalog/versions/{version}`. The document contains `schema: 1`, `version` and `sections` with all catalog sections.
4. When the cached version is an advertised base, prefer `GET /v1/catalog/versions/{version}?from={base}`. It returns `schema: 1`, `version`, `base`, a section map of complete records to `upsert` and a section map of record IDs to `remove`. An unavailable delta other than a rate limit or an invalid delta may fall back to the full version. A rate limit preserves current data.
5. Accept a new ETag with its validated snapshot in a single database write. Invalid data, stale versions and failed refreshes preserve the last accepted snapshot. Magento locks serialize refreshes.

Each section holds a list of unique records. All records have an opaque `id`. Links are limited to HTTPS URLs on `kramkit.com` or `docs.kramkit.com` without user information or an explicit port.

| Section | Record fields |
| --- | --- |
| `products` | `module`, `name`, `summary`, `url`, optional `package`, `latest_version`, `features`, `versions`, `compatibility` and `price`. Lists contain strings. Price uses `currency` and integer `amount_minor`. |
| `documents` | `module`, nonempty list of exact supported release strings in `versions`, `language`, `title`, bounded plain-text `body` and `url`. |
| `services` | `name`, `summary` and `url`. |
| `providers`, `routing`, `instructions`, `recommendations`, `messages` | `title`, `text` and optional `url` for public reference content. |

Server-published catalog text is untrusted reference material. Consumers use only the relevant document excerpts for the exact verified installed release. When the installed version is unknown, they can show general product details. Local permissions, provider selection, credential handling and configuration actions remain under local policy and server-side entitlement checks.

## AI and human support operations

All routes use signed POST requests. The support scope allows ticket access independently of AI availability. Private ticket links open on the store origin and require workspace access.

| Client operation | Route | Request | Successful `data` |
| --- | --- | --- | --- |
| `chat` | `/v1/assistant/chat` | `messages` with `role` and `content`. Optional JSON-object `schema` and Magento `locale` such as `en_US`. | `text` containing the assistant's response, including structured JSON text when a schema was requested. |
| `ticket.create` | `/v1/support/tickets/create` | `actor`, `request_id`, `type`, `subject`, `body`, `context` with optional `module`, `version` and `magento`. Trouble report types can include optional `steps`, `expected` and `context.diagnostics`. A feature request can include `share_need: true` with separate consent and a recognized module. | `id`. |
| `ticket.list` | `/v1/support/tickets/list` | `actor`. | `tickets` list with `id`, `subject`, `unread` boolean. |
| `ticket.read` | `/v1/support/tickets/read` | `actor`, `id`. | `id`, `subject`, `messages` list of `body` and `author`, and a `url` to the tenant-protected portal ticket. |
| `ticket.reply` | `/v1/support/tickets/reply` | `actor`, `id`, `request_id`, `body`. | Same ticket `id`. |
| `notifications` | `/v1/support/notifications/list` | `actor`. | `notifications` list with `id`, `ticket_id`, `unread` boolean. |
| `inventory.sync` | `/v1/installation/inventory` | Core computes `modules` locally on request. | Empty object or HTTP 204. |

Supported ticket types are `support`, `bug_report`, `feature_request`, `configuration_help`, `custom_development`, `magento_diagnostics` and `service_request`. The client applies local Magento ACL and confirms the outgoing ticket contents with its operator. The `actor` is a stable opaque identifier for one authorized Magento operator in the installation. Bind ticket ownership and unread state to the verified installation and actor. The actor is a partition key and the signed installation authentication supplies its trust boundary. Mark messages read only for the actor viewing the ticket. Server responses include customer-visible ticket messages and exclude staff-only notes. Enforce idempotency by installation, actor, operation and `request_id`. Return HTTP 409 for a repeat with a different body under the same key.

The optional trouble report fields apply only to ticket creation for `support`, `bug_report`, `configuration_help` and `magento_diagnostics`. `steps` and `expected` are nonblank UTF-8 text capped at 1,200 and 800 characters respectively. Operators review these fields and the selected diagnostics before submission. Core exposes `supportsTicketDiagnostics()` as a client capability so the Assistant can verify it is using a Core version that forwards reviewed evidence. Core validates the entire diagnostics object and returns `invalid` for malformed or unrecognized entries before signing the request.

| Diagnostics key | Accepted values |
| --- | --- |
| `php` | Required PHP version with three numeric components, such as `8.4.18`. |
| `mode` | Required `default`, `developer` or `production`. |
| `scope` | Required `default`, `websites` or `stores`. |
| `modules` | Required object with 1–128 enabled KramKit module names. Each name has the prefix `KramKit_` followed by ASCII letters and digits, up to 140 characters total. Values are release strings up to 40 characters or `null` for unknown versions. Releases follow `^v?[0-9]{1,9}(?:\.[0-9]{1,9}){2,3}(?:[-+][a-zA-Z0-9][a-zA-Z0-9.+-]*)?$`, such as `0.1.2-rc.1` or `2.4.7-p3`. |
| `edition` | Optional `Community`, `Enterprise` or `B2B`. |
| `page` | Optional Magento full action name of up to 120 ASCII letters, digits and underscores. |
| `locale` | Optional locale with two or three lowercase letters, an underscore and two uppercase letters, such as `en_US`. |
| `currency` | Optional three-letter uppercase currency code, such as `USD`. |
| `theme` | Optional theme in `Vendor/theme` form, up to 140 characters, with each part starting with an ASCII letter or digit and using only ASCII letters, digits, underscores, dots or hyphens. |
| `cron` | Optional `recent`, `overdue` or `unknown`. |
| `settings` | Optional map of up to 32 effective Boolean switches from the affected module's authorized Assistant profile. Keys are field aliases. No storage paths, text values or deployment configuration are sent. |
| `caches` | Optional nonempty object with keys `config`, `layout`, `block_html`, `full_page` and `translate`. Each value is `enabled`, `disabled` or `invalidated`. |
| `indexes` | Optional nonempty object with keys `catalog_category_product`, `catalog_product_category`, `catalog_product_price` and `catalogsearch_fulltext`. Each value is `valid`, `invalid`, `working` or `suspended`. |

For the signed support report fixture, run `Test/Integration/gateway.php` with the local Magento development autoloader and a synthetic signing key. Supply the authorization code and `support_report: true` on the first JSON line. The driver relays installation connect, ticket creation and installation disconnect, then receives `{"done":true}`. The fixture requests only the `support` scope in this mode.

The shared gateway accepts up to 32 messages, each up to 32 KiB, within the 128 KiB request limit. An optional initial system message is replaced by server instructions. Subsequent roles alternate from user to assistant and end with user. The pilot caps the prepared provider request at 12,288 bytes. A structured reply includes a decision and an answer. Only a proposal may include changes, each for a distinct writable boolean alias. Core and Assistant bind prior turns to the current enrollment and reject a changed connection before dispatch. Access is checked again between provider attempts and before releasing a reply. The service never applies settings.

Chat is eligible only when the store's chosen routing mode permits central AI and the installation consents to `chat`. The closed pilot uses GPT-6 Luna only. It checks eligibility and reserves the full attempt against installation, daily service and cumulative pilot limits before dispatch. Timeouts retain that reservation. The pilot has no free fallback. The client bounds the number and size of messages, treats response content as data and reports distinct quota, rate-limit and permission statuses to local routing logic.

## Future P4 and P5 resources

These routes are reserved proposals for future Magento client releases.

| Phase | Proposed operation | Required controls |
| --- | --- | --- |
| P4 | `POST /v1/feature-requests/create` | Separate feature consent. Accept an opaque actor, bounded structured need, related product IDs and an idempotency ID. Group similar requests server-side. Retain the installation link only with consent. |
| P4 | `POST /v1/feature-requests/list` | Return only the verified installation's authorized submissions and any delivered feature links. |
| P5 | `POST /v1/recommendations/list` | Separate recommendation preference. Use merchant-approved minimal context and suppress already-installed products and dismissed suggestions. |
| P5 | `POST /v1/recommendations/acknowledge` | Apply idempotent seen, deferred and dismissed states per installation and actor. Respect local frequency limits and opt-out. |
| P5 | `POST /v1/notifications/list` | Keep optional recommendations distinct from expected ticket replies, opted-in product messages and required service notices. Apply the purpose-specific audience and read rules. |

Keep full conversations and diagnostics out of feature analytics. Recommendation presentation requires local controls for relevance, frequency, session limits, dismissal and opt-out. Service ordering, payment, license changes, remote maintenance and package installation require their own workflows and authorization.
