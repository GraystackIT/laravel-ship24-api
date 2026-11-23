<?php

declare(strict_types=1);

use GraystackIT\Ship24\Events\Ship24ProofOfDeliveryReceived;
use GraystackIT\Ship24\Models\Ship24Tracking;
use GraystackIT\Ship24\Services\Ship24TrackingService;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    (require __DIR__.'/../../database/migrations/create_ship24_trackings_table.php')->up();

    $this->tracking = Ship24Tracking::create([
        'trackable_type'   => 'order',
        'trackable_id'     => 1,
        'tracking_number'  => '1Z999AA10123456784',
        'tracker_id'       => '26148317-7502-d3ac-44a9-546d240ac0dd',
        'status_code'      => 'delivery_delivered',
        'status_category'  => 'delivery',
        'status_milestone' => 'delivered',
        'raw_shipment'     => ['statusMilestone' => 'delivered'],
    ]);
});

/**
 * One webhook item, the way Ship24 sends it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function webhookItem(?string $topic, array $overrides = []): array
{
    $item = [
        'tracker' => [
            'trackerId'         => '26148317-7502-d3ac-44a9-546d240ac0dd',
            'trackingNumber'    => '1Z999AA10123456784',
            'shipmentReference' => 'c6e4fef4-a816-b68f-4024-3b7e4c5a9f81',
            'clientTrackerId'   => '3fa99515-3ca0-4901-85bb-056ee016799b',
            'isSubscribed'      => true,
            'createdAt'         => '2025-03-01T03:16:22.000Z',
        ],
        ...$overrides,
    ];

    if ($topic !== null) {
        $item = ['metadata' => ['generatedAt' => '2025-03-05T09:41:12.000Z', 'messageId' => 'm-1', 'topic' => $topic], ...$item];
    }

    return $item;
}

/**
 * The proof-of-delivery item of Ship24's documented example.
 *
 * @return array<string, mixed>
 */
function proofOfDeliveryItem(): array
{
    return webhookItem('tracking/pod', [
        'data' => [
            'status'  => 'found',
            'courier' => 'ups-tracking',
            'content' => ['type' => 'application/pdf', 'text' => null, 'downloadUrl' => 'https://files.ship24.com/pod.pdf'],
        ],
    ]);
}

it('leaves the stored status alone when a proof of delivery arrives', function (): void {
    Event::fake([Ship24ProofOfDeliveryReceived::class]);

    $updated = app(Ship24TrackingService::class)->syncFromWebhookPayload(['trackings' => [proofOfDeliveryItem()]]);

    $tracking = $this->tracking->fresh();

    expect($updated)->toBe(0)
        ->and($tracking->status_code)->toBe('delivery_delivered')
        ->and($tracking->status_category)->toBe('delivery')
        ->and($tracking->status_milestone)->toBe('delivered')
        ->and($tracking->raw_shipment)->toBe(['statusMilestone' => 'delivered']);
});

it('announces a proof of delivery with its content and the matching records', function (): void {
    Event::fake([Ship24ProofOfDeliveryReceived::class]);

    app(Ship24TrackingService::class)->syncFromWebhookPayload(['trackings' => [proofOfDeliveryItem()]]);

    Event::assertDispatched(Ship24ProofOfDeliveryReceived::class, function (Ship24ProofOfDeliveryReceived $event): bool {
        return $event->trackingNumber === '1Z999AA10123456784'
            && $event->clientTrackerId === '3fa99515-3ca0-4901-85bb-056ee016799b'
            && $event->isFound()
            && $event->isFile()
            && $event->courier === 'ups-tracking'
            && $event->contentType === 'application/pdf'
            && $event->downloadUrl === 'https://files.ship24.com/pod.pdf'
            && $event->trackings->pluck('id')->all() === [$this->tracking->id];
    });
});

it('announces a text proof and one for a shipment with no local record', function (): void {
    Event::fake([Ship24ProofOfDeliveryReceived::class]);

    $item = webhookItem('tracking/pod', [
        'data' => ['status' => 'found', 'courier' => 'dhl', 'content' => ['type' => 'text/plain', 'text' => 'J. DOE', 'downloadUrl' => null]],
    ]);
    $item['tracker']['trackingNumber'] = 'UNKNOWN-123';

    app(Ship24TrackingService::class)->syncFromWebhookPayload(['trackings' => [$item]]);

    Event::assertDispatched(Ship24ProofOfDeliveryReceived::class, fn (Ship24ProofOfDeliveryReceived $event): bool => $event->text === 'J. DOE'
        && ! $event->isFile()
        && $event->trackings->isEmpty());
});

it('still applies a tracking update, with or without a topic', function (?string $topic): void {
    $item = webhookItem($topic, [
        'shipment' => ['statusCode' => 'delivery_out_for_delivery', 'statusCategory' => 'delivery', 'statusMilestone' => 'out_for_delivery'],
        'events'   => [],
    ]);

    $updated = app(Ship24TrackingService::class)->syncFromWebhookPayload(['trackings' => [$item]]);

    expect($updated)->toBe(1)
        ->and($this->tracking->fresh()->status_milestone)->toBe('out_for_delivery');
})->with(['tracking/events' => 'tracking/events', 'no topic' => null]);

it('skips an item with a topic it does not know', function (): void {
    $item = webhookItem('tracking/something-new', ['shipment' => ['statusMilestone' => 'exception']]);

    $updated = app(Ship24TrackingService::class)->syncFromWebhookPayload(['trackings' => [$item]]);

    expect($updated)->toBe(0)
        ->and($this->tracking->fresh()->status_milestone)->toBe('delivered');
});

it('accepts a proof of delivery on the shared webhook endpoint', function (): void {
    Event::fake([Ship24ProofOfDeliveryReceived::class]);
    config(['ship24.webhook.secret' => 'test-secret']);

    $this->postJson('/ship24/webhook', ['trackings' => [proofOfDeliveryItem()]], ['Authorization' => 'Bearer test-secret'])
        ->assertOk()
        ->assertJson(['status' => 'ok', 'updated' => 0]);

    expect($this->tracking->fresh()->status_milestone)->toBe('delivered');
    Event::assertDispatched(Ship24ProofOfDeliveryReceived::class);
});
