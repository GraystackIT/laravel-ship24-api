# Changelog

All notable changes to `graystackit/laravel-ship24-api` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.5.0] - 2026-12-03

### Second audit (2026-11-23), against the current OpenAPI spec and docs

#### Fixed
- **A Proof of Delivery webhook no longer wipes the stored status.** Ship24's Proof of Delivery
  add-on pushes topic `tracking/pod` messages in the same `trackings[]` envelope, carrying `data`
  (status, courier, file or text) instead of `shipment`/`events`, and its URL may point at the
  same endpoint as tracking webhooks. `Ship24TrackingService::syncFromWebhookPayload()` treated it
  as a tracking update with an empty shipment, so `applyResult()` set `status_code`,
  `status_category`, `status_milestone` and `raw_shipment` to empty (and the events, in history
  mode). Only items with `metadata.topic` = `tracking/events`, or no topic, are applied now. A
  `tracking/pod` item fires the new `Events\Ship24ProofOfDeliveryReceived` event (tracker,
  `status`, `courier`, `contentType`, `text`, `downloadUrl` and the matching records) and changes
  nothing. Items with any other topic are logged and skipped. New constants
  `Ship24TrackingService::TOPIC_TRACKING_EVENTS` and `TOPIC_PROOF_OF_DELIVERY`.
- `createTracker()` and `createAndTrack()` take `recipientPhone`, sent as `recipient.phone`
  (Ship24: "some couriers require it to return tracking data"). Trailing optional parameter on both
  methods and both request classes. The `updateTracker()` docblock and README said only
  `recipient.name` could be updated; `recipient.phone` can be as well.

#### Added
- `Ship24ApiException` carries Ship24's `errors` array (`code`, `message`), with `errorCodes()` and
  `hasErrorCode()`, and the `Retry-After` header as `retryAfter`, with `isRateLimited()`. Built by
  the new `Ship24ApiException::fromRequestException()`, which every client method now uses. The
  message and code are unchanged, and `new Ship24ApiException($message, $code, $previous)` still
  works.
- `Tracker::$recipientName` and `$recipientPhone`, from the `recipient` the update endpoint
  returns. Trailing optional constructor parameters.

#### Deprecated
- `Tracker::$activeUntilDatetime`: no longer part of Ship24's schema, always `null`.

#### Verified correct — no change needed
- Every integrated path and method, `searchBy` on the tracker endpoints, the `listTrackers()`
  `page`/`limit` (1–500) bounds, the 100-tracker bulk limit, the search/track request bodies, and
  every shipment, event, delivery and statistics field the DTOs read. Event `datetime`,
  `hasNoTime`, `utcOffset` and `delivery.signedBy` are still deprecated and still read only as
  fallbacks.

### First audit (2026-09-28)

Audited against Ship24's published OpenAPI 3.1 spec (`docs.ship24.com/assets/openapi/ship24-tracking-api.yaml`).

#### Fixed
- `GetTrackerRequest`, `UpdateTrackerRequest`, `GetTrackingResultsRequest`, and
  `GetTrackingByTrackingNumberRequest` now `rawurlencode()` the `trackerId`/`trackingNumber`
  path segment before building the endpoint. Ship24's own tracking-number pattern
  (`^[a-zA-Z0-9-_/.]*$`) explicitly allows `/` and `.` — an unencoded value containing `/`
  would corrupt the request path instead of being treated as a single path segment.
- Corrected the `config/ship24.php` webhook-secret comment and added a docblock to
  `Ship24WebhookController::signatureValid()`: Ship24's webhook auth is a plain
  `Authorization: Bearer {secret}` string comparison, not an HMAC-SHA256 signature as the
  comment previously claimed — the actual `hash_equals()` check was already correct.

#### Added
- `SearchTrackingRequest` / `Ship24Client::searchByTrackingNumber()`: new optional
  `originCountryCode`, `destinationCountryCode`, `destinationPostCode`, `shippingDate`,
  `courierCode` parameters — all documented as "recommended to improve tracking accuracy" for
  this endpoint and previously unavailable (only `trackingNumber` could be sent).
- `CreateAndTrackRequest` / `Ship24Client::createAndTrack()`: new optional `clientTrackerId`,
  `courierName`, `trackingUrl`, `orderNumber`, `title`, `recipientEmail`, `recipientName`,
  `restrictTrackingToCourierCode` parameters, bringing this endpoint to parity with
  `createTracker()` — Ship24's `/trackers/track` accepts the exact same request schema as
  `/trackers`. **Breaking for positional (non-named-argument) callers only:**
  `$clientTrackerId` was inserted right after `$shipmentReference`, matching `createTracker()`'s
  existing parameter order, shifting every parameter after it by one position.
- `Delivery::$aiPredictiveDeliveryFrom` / `$aiPredictiveDeliveryTo` — Ship24's AI Predictive
  Delivery Date add-on field, absent unless subscribed.

#### Changed
- `Ship24Client::updateTracker()`'s PHPDoc now lists the full set of updatable fields
  (`courierName`, `trackingUrl`, `recipient.name` were missing) and notes that `courierCode`,
  `originCountryCode`, `destinationCountryCode`, and `shippingDate` become read-only once a
  tracker has gathered shipment data. The code itself was never restricted to the old list —
  this is a documentation correction only.

### Initial version (2025-04-07)

#### Added
- Initial release
- `Ship24Client` with `createTracker()`, `getTrackingResults()`, and `searchByTrackingNumber()` methods
- `Tracker`, `Shipment`, `TrackingEvent`, and `TrackingResult` data objects
- Bearer token authentication via Ship24 API key
- Laravel service provider with auto-discovery
- Config validation: clear `RuntimeException` when `SHIP24_API_KEY` is missing
