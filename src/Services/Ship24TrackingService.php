<?php

declare(strict_types=1);

namespace GraystackIT\Ship24\Services;

use GraystackIT\Ship24\Data\TrackingResult;
use GraystackIT\Ship24\Events\Ship24ProofOfDeliveryReceived;
use GraystackIT\Ship24\Models\Ship24Tracking;
use GraystackIT\Ship24\Ship24Client;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/**
 * Synchronises Ship24 API tracking results with local Ship24Tracking records.
 */
class Ship24TrackingService
{
    /**
     * Webhook topic of a tracking update.
     */
    public const TOPIC_TRACKING_EVENTS = 'tracking/events';

    /**
     * Webhook topic of a proof of delivery (Proof of Delivery add-on).
     */
    public const TOPIC_PROOF_OF_DELIVERY = 'tracking/pod';

    /**
     * @param Ship24Client $client
     */
    public function __construct(private readonly Ship24Client $client) {}

    /**
     * Create or update a Ship24Tracking record for a given trackable model, then persist API results.
     *
     * @param  Model          $trackable
     * @param  string         $trackingNumber
     * @param  TrackingResult $result
     * @return Ship24Tracking
     */
    public function createOrUpdateFromResult(
        Model $trackable,
        string $trackingNumber,
        TrackingResult $result,
    ): Ship24Tracking {
        /** @var Ship24Tracking $tracking */
        $tracking = Ship24Tracking::firstOrNew([
            'trackable_id'    => $trackable->getKey(),
            'trackable_type'  => $trackable->getMorphClass(),
            'tracking_number' => $trackingNumber,
        ]);

        $this->applyResult($tracking, $result);

        return $tracking;
    }

    /**
     * Apply a TrackingResult to a Ship24Tracking record and persist it.
     * Respects config('ship24.tracking_mode'): 'latest' clears events, 'history' stores them.
     *
     * @param  Ship24Tracking $tracking
     * @param  TrackingResult $result
     * @return void
     */
    public function applyResult(Ship24Tracking $tracking, TrackingResult $result): void
    {
        $shipment = $result->shipment;
        $latest   = $result->latestEvent();

        $tracking->tracker_id = $result->tracker->trackerId;

        // Derive carrier from the latest event's courierCode, falling back to the tracker's own courierCode.
        $tracking->carrier_id   = $latest?->courierCode ?? ($result->tracker->courierCode[0] ?? null);
        $tracking->carrier_name = null;

        $tracking->status_code      = $shipment->statusCode;
        $tracking->status_category  = $shipment->statusCategory;
        $tracking->status_milestone = $shipment->statusMilestone;
        $tracking->raw_shipment     = $shipment->toArray();

        if ($latest !== null) {
            // occurrenceDatetime is the canonical field; datetime is deprecated but kept as fallback.
            $tracking->latest_event_at       = $latest->occurrenceDatetime ?? $latest->datetime;
            $tracking->latest_event_status   = $latest->status;
            $tracking->latest_event_location = $latest->location;
        }

        if (config('ship24.tracking_mode', 'latest') === 'history') {
            $tracking->events = array_map(
                static fn ($e) => $e->toArray(),
                $result->events,
            );
        } else {
            $tracking->events = null;
        }

        $tracking->save();
    }

    /**
     * Re-fetch tracking data from the Ship24 API and update the local record.
     *
     * @param  Ship24Tracking $tracking
     * @return Ship24Tracking
     *
     * @throws \GraystackIT\Ship24\Exceptions\Ship24ApiException
     */
    public function refresh(Ship24Tracking $tracking): Ship24Tracking
    {
        Log::info('Ship24: refreshing tracking record', [
            'id'             => $tracking->id,
            'trackingNumber' => $tracking->tracking_number,
        ]);

        $results = $this->client->getTrackingResultsByTrackingNumber($tracking->tracking_number);

        if (! empty($results)) {
            $this->applyResult($tracking, $results[0]);
        }

        return $tracking;
    }

    /**
     * Parse a raw Ship24 webhook payload and update all matching local tracking records.
     *
     * Only tracking updates (`metadata.topic` = `tracking/events`, or no topic at
     * all) are applied. A proof of delivery (`tracking/pod`) carries no shipment
     * or events — applying it would blank the stored status — so it is announced
     * as {@see Ship24ProofOfDeliveryReceived} instead. Any other topic is skipped.
     *
     * @param  array<string, mixed> $payload
     * @return int Number of records updated
     */
    public function syncFromWebhookPayload(array $payload): int
    {
        $trackings = $payload['trackings'] ?? [];

        if (empty($trackings)) {
            return 0;
        }

        $totalUpdated = 0;

        foreach ($trackings as $item) {
            if (! is_array($item)) {
                continue;
            }

            $trackerData    = $item['tracker'] ?? [];
            $trackingNumber = $trackerData['trackingNumber'] ?? null;
            $trackerId      = $trackerData['trackerId'] ?? null;
            $topic          = $item['metadata']['topic'] ?? null;

            if (! $trackingNumber && ! $trackerId) {
                continue;
            }

            $records = Ship24Tracking::query()
                ->when($trackingNumber, fn ($q) => $q->where('tracking_number', $trackingNumber))
                ->when($trackerId && ! $trackingNumber, fn ($q) => $q->orWhere('tracker_id', $trackerId))
                ->get();

            if ($topic === self::TOPIC_PROOF_OF_DELIVERY) {
                $this->announceProofOfDelivery($item, $records);

                continue;
            }

            if ($topic !== null && $topic !== self::TOPIC_TRACKING_EVENTS) {
                Log::warning('Ship24: webhook item with an unknown topic skipped', [
                    'topic'          => $topic,
                    'trackingNumber' => $trackingNumber,
                ]);

                continue;
            }

            if ($records->isEmpty()) {
                continue;
            }

            $result = TrackingResult::fromArray([
                'tracker'    => array_merge(
                    [
                        'trackerId'      => $trackerId ?? '',
                        'trackingNumber' => $trackingNumber ?? '',
                        'createdAt'      => now()->toIso8601String(),
                        'isSubscribed'   => true,
                    ],
                    $trackerData,
                ),
                'shipment'   => $item['shipment'] ?? [],
                'events'     => $item['events'] ?? [],
                'statistics' => $item['statistics'] ?? null,
            ]);

            foreach ($records as $record) {
                $this->applyResult($record, $result);
            }

            Log::info('Ship24: webhook synced tracking records', [
                'trackingNumber' => $trackingNumber,
                'trackerId'      => $trackerId,
                'updated'        => $records->count(),
            ]);

            $totalUpdated += $records->count();
        }

        return $totalUpdated;
    }

    /**
     * Announce a proof-of-delivery webhook item without touching the tracking records.
     *
     * @param  array<string, mixed>  $item  The `trackings[]` item of topic `tracking/pod`.
     * @param  Collection<int, Ship24Tracking>  $records  The local tracking records of this shipment.
     * @return void
     */
    private function announceProofOfDelivery(array $item, Collection $records): void
    {
        $tracker = is_array($item['tracker'] ?? null) ? $item['tracker'] : [];
        $data    = is_array($item['data'] ?? null) ? $item['data'] : [];
        $content = is_array($data['content'] ?? null) ? $data['content'] : [];

        $nullableString = static fn (mixed $value): ?string => is_scalar($value) ? (string) $value : null;

        $event = new Ship24ProofOfDeliveryReceived(
            trackerId: (string) ($tracker['trackerId'] ?? ''),
            trackingNumber: (string) ($tracker['trackingNumber'] ?? ''),
            clientTrackerId: $nullableString($tracker['clientTrackerId'] ?? null),
            status: (string) ($data['status'] ?? 'unavailable'),
            courier: $nullableString($data['courier'] ?? null),
            contentType: $nullableString($content['type'] ?? null),
            text: $nullableString($content['text'] ?? null),
            downloadUrl: $nullableString($content['downloadUrl'] ?? null),
            trackings: $records,
            payload: $item,
        );

        Log::info('Ship24: proof of delivery received', [
            'trackingNumber' => $event->trackingNumber,
            'status'         => $event->status,
            'contentType'    => $event->contentType,
            'records'        => $records->count(),
        ]);

        Event::dispatch($event);
    }
}
