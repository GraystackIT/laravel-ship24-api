<?php

declare(strict_types=1);

use GraystackIT\Ship24\Connectors\Ship24Connector;
use GraystackIT\Ship24\Data\BulkCreateResult;
use GraystackIT\Ship24\Data\Delivery;
use GraystackIT\Ship24\Data\Tracker;
use GraystackIT\Ship24\Data\TrackingResult;
use GraystackIT\Ship24\Exceptions\Ship24ApiException;
use GraystackIT\Ship24\Requests\BulkCreateTrackersRequest;
use GraystackIT\Ship24\Requests\CreateAndTrackRequest;
use GraystackIT\Ship24\Requests\CreateTrackerRequest;
use GraystackIT\Ship24\Requests\GetTrackerRequest;
use GraystackIT\Ship24\Requests\GetTrackingByTrackingNumberRequest;
use GraystackIT\Ship24\Requests\GetTrackingResultsRequest;
use GraystackIT\Ship24\Requests\ListTrackersRequest;
use GraystackIT\Ship24\Requests\SearchTrackingRequest;
use GraystackIT\Ship24\Requests\UpdateTrackerRequest;
use GraystackIT\Ship24\Ship24Client;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

// ── helpers ──────────────────────────────────────────────────────────────────

function makeTracker(string $id = 'trk_abc123', string $number = '1Z999AA10123456784'): array
{
    return [
        'trackerId'           => $id,
        'trackingNumber'      => $number,
        'shipmentReference'   => null,
        'clientTrackerId'     => null,
        'courierCode'         => [],
        'createdAt'           => '2024-01-01T00:00:00Z',
        'isSubscribed'        => true,
        'isTracked'           => true,
        'activeUntilDatetime' => null,
    ];
}

function makeShipment(string $number = '1Z999AA10123456784'): array
{
    return [
        'shipmentId'             => 'shp_xyz',
        'statusCode'             => 'delivery_delivered',
        'statusCategory'         => 'Delivered',
        'statusMilestone'        => 'delivered',
        'originCountryCode'      => 'US',
        'destinationCountryCode' => 'DE',
        'trackingNumbers'        => [['tn' => $number]],
        'delivery'               => null,
        'recipient'              => null,
    ];
}

function makeTracking(string $trackerId = 'trk_abc123', string $number = '1Z999AA10123456784'): array
{
    return [
        'tracker'  => makeTracker($trackerId, $number),
        'shipment' => makeShipment($number),
        'events'   => [
            [
                'eventId'            => 'evt_1',
                'trackingNumber'     => $number,
                'occurrenceDatetime' => '2024-01-10T12:00:00Z',
                'datetime'           => '2024-01-10T12:00:00Z',
                'status'             => 'Delivered',
                'statusCode'         => 'delivery_delivered',
                'statusCategory'     => 'Delivered',
                'location'           => 'Berlin, DE',
            ],
        ],
    ];
}

// ── container resolution ─────────────────────────────────────────────────────

it('is resolved from the container', function () {
    expect(app(Ship24Client::class))->toBeInstanceOf(Ship24Client::class);
});

// ── createTracker ────────────────────────────────────────────────────────────

it('creates a tracker and returns a Tracker object', function () {
    $mockClient = new MockClient([
        CreateTrackerRequest::class => MockResponse::make([
            'data' => ['tracker' => array_merge(makeTracker('trk_abc123', '1Z999AA10123456784'), ['shipmentReference' => 'ORDER-001'])],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $tracker = (new Ship24Client($connector))->createTracker('1Z999AA10123456784', 'ORDER-001');

    expect($tracker)->toBeInstanceOf(Tracker::class)
        ->and($tracker->trackerId)->toBe('trk_abc123')
        ->and($tracker->trackingNumber)->toBe('1Z999AA10123456784')
        ->and($tracker->isSubscribed)->toBeTrue()
        ->and($tracker->isTracked)->toBeTrue();
});

it('creates a tracker with all optional parameters', function () {
    $trackerData = array_merge(makeTracker('trk_full', 'FULLNUM'), [
        'clientTrackerId' => 'my-ref-001',
        'courierCode'     => ['ups'],
    ]);

    $mockClient = new MockClient([
        CreateTrackerRequest::class => MockResponse::make([
            'data' => ['tracker' => $trackerData],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $tracker = (new Ship24Client($connector))->createTracker(
        trackingNumber: 'FULLNUM',
        clientTrackerId: 'my-ref-001',
        originCountryCode: 'US',
        destinationCountryCode: 'DE',
        courierCode: ['ups'],
        recipientName: 'John Doe',
    );

    expect($tracker)->toBeInstanceOf(Tracker::class)
        ->and($tracker->clientTrackerId)->toBe('my-ref-001')
        ->and($tracker->courierCode)->toBe(['ups']);
});

it('throws Ship24ApiException on 401 for createTracker', function () {
    $mockClient = new MockClient([
        CreateTrackerRequest::class => MockResponse::make(['error' => 'Unauthorized'], 401),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    expect(fn () => (new Ship24Client($connector))->createTracker('INVALID'))
        ->toThrow(Ship24ApiException::class);
});

// ── getTracker ────────────────────────────────────────────────────────────────

it('fetches a single tracker by ID', function () {
    $mockClient = new MockClient([
        GetTrackerRequest::class => MockResponse::make([
            'data' => ['tracker' => makeTracker('trk_abc123')],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $tracker = (new Ship24Client($connector))->getTracker('trk_abc123');

    expect($tracker)->toBeInstanceOf(Tracker::class)
        ->and($tracker->trackerId)->toBe('trk_abc123')
        ->and($tracker->trackingNumber)->toBe('1Z999AA10123456784');
});

it('fetches a tracker by clientTrackerId when searchBy is set', function () {
    $mockClient = new MockClient([
        GetTrackerRequest::class => MockResponse::make([
            'data' => ['tracker' => array_merge(makeTracker('trk_abc123'), ['clientTrackerId' => 'my-ref-001'])],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $tracker = (new Ship24Client($connector))->getTracker('my-ref-001', 'clientTrackerId');

    expect($tracker)->toBeInstanceOf(Tracker::class)
        ->and($tracker->clientTrackerId)->toBe('my-ref-001');
});

it('throws Ship24ApiException on 404 for getTracker', function () {
    $mockClient = new MockClient([
        GetTrackerRequest::class => MockResponse::make(['error' => 'Not Found'], 404),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    expect(fn () => (new Ship24Client($connector))->getTracker('trk_missing'))
        ->toThrow(Ship24ApiException::class);
});

it('URL-encodes a trackerId containing special characters', function () {
    $request = new GetTrackerRequest('has/slash and space');

    $reflection = new ReflectionMethod($request, 'resolveEndpoint');

    expect($reflection->invoke($request))->toBe('/trackers/has%2Fslash%20and%20space');
});

it('URL-encodes a tracking number containing a slash for getTrackingResultsByTrackingNumber', function () {
    $request = new GetTrackingByTrackingNumberRequest('AB/12 34');

    $reflection = new ReflectionMethod($request, 'resolveEndpoint');

    expect($reflection->invoke($request))->toBe('/trackers/search/AB%2F12%2034/results');
});

// ── listTrackers ─────────────────────────────────────────────────────────────

it('lists trackers with pagination', function () {
    $mockClient = new MockClient([
        ListTrackersRequest::class => MockResponse::make([
            'data' => [
                'trackers'   => [makeTracker('trk_1'), makeTracker('trk_2')],
                'pagination' => ['total' => 50],
            ],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $result = (new Ship24Client($connector))->listTrackers(page: 1, limit: 2);

    expect($result['trackers'])->toHaveCount(2)
        ->and($result['trackers'][0])->toBeInstanceOf(Tracker::class)
        ->and($result['trackers'][0]->trackerId)->toBe('trk_1')
        ->and($result['total'])->toBe(50)
        ->and($result['page'])->toBe(1)
        ->and($result['limit'])->toBe(2);
});

it('returns empty trackers list when data is absent', function () {
    $mockClient = new MockClient([
        ListTrackersRequest::class => MockResponse::make(['data' => []], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $result = (new Ship24Client($connector))->listTrackers();

    expect($result['trackers'])->toBe([])
        ->and($result['total'])->toBeNull();
});

it('throws Ship24ApiException on 401 for listTrackers', function () {
    $mockClient = new MockClient([
        ListTrackersRequest::class => MockResponse::make(['error' => 'Unauthorized'], 401),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    expect(fn () => (new Ship24Client($connector))->listTrackers())
        ->toThrow(Ship24ApiException::class);
});

// ── bulkCreateTrackers ───────────────────────────────────────────────────────

it('bulk creates trackers and returns BulkCreateResult', function () {
    $mockClient = new MockClient([
        BulkCreateTrackersRequest::class => MockResponse::make([
            'status'  => 'success',
            'summary' => ['totalInputs' => 2, 'totalCreated' => 2, 'totalExisting' => 0, 'totalErrors' => 0],
            'data'    => [
                ['itemStatus' => 'created', 'tracker' => makeTracker('trk_1', 'NUM1'), 'errors' => []],
                ['itemStatus' => 'created', 'tracker' => makeTracker('trk_2', 'NUM2'), 'errors' => []],
            ],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $result = (new Ship24Client($connector))->bulkCreateTrackers([
        ['trackingNumber' => 'NUM1'],
        ['trackingNumber' => 'NUM2'],
    ]);

    expect($result)->toBeInstanceOf(BulkCreateResult::class)
        ->and($result->status)->toBe('success')
        ->and($result->requested)->toBe(2)
        ->and($result->successCount)->toBe(2)
        ->and($result->existingCount)->toBe(0)
        ->and($result->errorCount)->toBe(0)
        ->and($result->items)->toHaveCount(2)
        ->and($result->items[0]->success)->toBeTrue()
        ->and($result->items[0]->tracker)->toBeInstanceOf(Tracker::class)
        ->and($result->items[0]->tracker->trackerId)->toBe('trk_1');
});

it('handles partial bulk create with errors', function () {
    $mockClient = new MockClient([
        BulkCreateTrackersRequest::class => MockResponse::make([
            'status'  => 'partial',
            'summary' => ['totalInputs' => 2, 'totalCreated' => 1, 'totalExisting' => 0, 'totalErrors' => 1],
            'data'    => [
                ['itemStatus' => 'created', 'tracker' => makeTracker('trk_1', 'NUM1'), 'errors' => []],
                ['itemStatus' => 'error', 'tracker' => null, 'errors' => [['code' => '400', 'message' => 'Invalid tracking number']]],
            ],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $result = (new Ship24Client($connector))->bulkCreateTrackers([
        ['trackingNumber' => 'NUM1'],
        ['trackingNumber' => 'BAD'],
    ]);

    expect($result->status)->toBe('partial')
        ->and($result->successCount)->toBe(1)
        ->and($result->errorCount)->toBe(1)
        ->and($result->items[1]->success)->toBeFalse()
        ->and($result->items[1]->tracker)->toBeNull()
        ->and($result->items[1]->errorMessage)->toBe('Invalid tracking number');
});

it('reports existing trackers in bulk create result', function () {
    $mockClient = new MockClient([
        BulkCreateTrackersRequest::class => MockResponse::make([
            'status'  => 'success',
            'summary' => ['totalInputs' => 2, 'totalCreated' => 1, 'totalExisting' => 1, 'totalErrors' => 0],
            'data'    => [
                ['itemStatus' => 'created', 'tracker' => makeTracker('trk_1', 'NUM1'), 'errors' => []],
                ['itemStatus' => 'existing', 'tracker' => makeTracker('trk_2', 'NUM2'), 'errors' => []],
            ],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $result = (new Ship24Client($connector))->bulkCreateTrackers([
        ['trackingNumber' => 'NUM1'],
        ['trackingNumber' => 'NUM2'],
    ]);

    expect($result->existingCount)->toBe(1)
        ->and($result->successCount)->toBe(1);
});

it('throws InvalidArgumentException when bulk create receives empty array', function () {
    $connector = app(Ship24Connector::class);

    expect(fn () => (new Ship24Client($connector))->bulkCreateTrackers([]))
        ->toThrow(\InvalidArgumentException::class);
});

it('throws InvalidArgumentException when bulk create exceeds 100 trackers', function () {
    $connector = app(Ship24Connector::class);

    $trackers = array_fill(0, 101, ['trackingNumber' => 'NUM']);

    expect(fn () => (new Ship24Client($connector))->bulkCreateTrackers($trackers))
        ->toThrow(\InvalidArgumentException::class);
});

it('throws Ship24ApiException on 400 for bulkCreateTrackers', function () {
    $mockClient = new MockClient([
        BulkCreateTrackersRequest::class => MockResponse::make(['error' => 'Bad Request'], 400),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    expect(fn () => (new Ship24Client($connector))->bulkCreateTrackers([['trackingNumber' => 'NUM1']]))
        ->toThrow(Ship24ApiException::class);
});

// ── createAndTrack ────────────────────────────────────────────────────────────

it('creates tracker and returns tracking result', function () {
    $mockClient = new MockClient([
        CreateAndTrackRequest::class => MockResponse::make([
            'data' => ['trackings' => [makeTracking('trk_ct1', '1Z999AA10123456784')]],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $result = (new Ship24Client($connector))->createAndTrack('1Z999AA10123456784', 'ORDER-042');

    expect($result)->toBeInstanceOf(TrackingResult::class)
        ->and($result->tracker->trackerId)->toBe('trk_ct1')
        ->and($result->shipment->statusMilestone)->toBe('delivered')
        ->and($result->events)->toHaveCount(1)
        ->and($result->latestEvent()->status)->toBe('Delivered');
});

it('createAndTrack result carries statistics when present', function () {
    $mockClient = new MockClient([
        CreateAndTrackRequest::class => MockResponse::make([
            'data' => [
                'trackings' => [array_merge(makeTracking(), ['statistics' => ['transitDays' => 5]])],
            ],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $result = (new Ship24Client($connector))->createAndTrack('1Z999AA10123456784');

    expect($result->statistics)->toBe(['transitDays' => 5]);
});

it('sends the full set of optional fields for createAndTrack', function () {
    $mockClient = new MockClient([
        CreateAndTrackRequest::class => MockResponse::make([
            'data' => ['trackings' => [makeTracking('trk_ct2', 'FULLNUM')]],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    (new Ship24Client($connector))->createAndTrack(
        trackingNumber: 'FULLNUM',
        clientTrackerId: 'my-ref-002',
        courierName: 'USPS Standard',
        trackingUrl: 'https://example.com/track',
        orderNumber: 'ORDER-042',
        title: 'Nike shoes for Marc',
        recipientEmail: 'recipient@email.com',
        recipientName: 'Marc',
        restrictTrackingToCourierCode: true,
    );

    $lastRequest = $mockClient->getLastRequest();
    expect($lastRequest)->toBeInstanceOf(CreateAndTrackRequest::class);

    $reflection = new ReflectionMethod($lastRequest, 'defaultBody');
    $body       = $reflection->invoke($lastRequest);

    expect($body['clientTrackerId'])->toBe('my-ref-002')
        ->and($body['courierName'])->toBe('USPS Standard')
        ->and($body['trackingUrl'])->toBe('https://example.com/track')
        ->and($body['orderNumber'])->toBe('ORDER-042')
        ->and($body['title'])->toBe('Nike shoes for Marc')
        ->and($body['recipient'])->toBe(['email' => 'recipient@email.com', 'name' => 'Marc'])
        ->and($body['settings'])->toBe(['restrictTrackingToCourierCode' => true]);
});

it('throws Ship24ApiException on 404 for createAndTrack', function () {
    $mockClient = new MockClient([
        CreateAndTrackRequest::class => MockResponse::make(['error' => 'Not Found'], 404),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    expect(fn () => (new Ship24Client($connector))->createAndTrack('INVALID'))
        ->toThrow(Ship24ApiException::class);
});

// ── updateTracker ─────────────────────────────────────────────────────────────

it('updates tracker and returns updated Tracker', function () {
    $updated = array_merge(makeTracker(), ['isSubscribed' => false]);

    $mockClient = new MockClient([
        UpdateTrackerRequest::class => MockResponse::make([
            'data' => ['tracker' => $updated],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $tracker = (new Ship24Client($connector))->updateTracker('trk_abc123', ['isSubscribed' => false]);

    expect($tracker)->toBeInstanceOf(Tracker::class)
        ->and($tracker->trackerId)->toBe('trk_abc123')
        ->and($tracker->isSubscribed)->toBeFalse();
});

it('updates tracker by clientTrackerId when searchBy is set', function () {
    $updated = array_merge(makeTracker(), ['clientTrackerId' => 'my-ref-001', 'isSubscribed' => false]);

    $mockClient = new MockClient([
        UpdateTrackerRequest::class => MockResponse::make([
            'data' => ['tracker' => $updated],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $tracker = (new Ship24Client($connector))->updateTracker('my-ref-001', ['isSubscribed' => false], 'clientTrackerId');

    expect($tracker)->toBeInstanceOf(Tracker::class)
        ->and($tracker->isSubscribed)->toBeFalse();
});

it('throws InvalidArgumentException when updateTracker receives empty updates', function () {
    $connector = app(Ship24Connector::class);

    expect(fn () => (new Ship24Client($connector))->updateTracker('trk_abc123', []))
        ->toThrow(\InvalidArgumentException::class);
});

it('throws Ship24ApiException on 404 for updateTracker', function () {
    $mockClient = new MockClient([
        UpdateTrackerRequest::class => MockResponse::make(['error' => 'Not Found'], 404),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    expect(fn () => (new Ship24Client($connector))->updateTracker('trk_missing', ['isSubscribed' => true]))
        ->toThrow(Ship24ApiException::class);
});

// ── getTrackingResultsByTrackingNumber ────────────────────────────────────────

it('returns TrackingResult array for getTrackingResultsByTrackingNumber', function () {
    $mockClient = new MockClient([
        GetTrackingByTrackingNumberRequest::class => MockResponse::make([
            'data' => ['trackings' => [makeTracking('trk_abc123', '1Z999AA10123456784')]],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $results = (new Ship24Client($connector))->getTrackingResultsByTrackingNumber('1Z999AA10123456784');

    expect($results)->toHaveCount(1)
        ->and($results[0])->toBeInstanceOf(TrackingResult::class)
        ->and($results[0]->tracker->trackingNumber)->toBe('1Z999AA10123456784')
        ->and($results[0]->shipment->statusCategory)->toBe('Delivered');
});

it('returns empty array when trackings absent for getTrackingResultsByTrackingNumber', function () {
    $mockClient = new MockClient([
        GetTrackingByTrackingNumberRequest::class => MockResponse::make(['data' => []], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $results = (new Ship24Client($connector))->getTrackingResultsByTrackingNumber('1Z999AA10123456784');

    expect($results)->toBe([]);
});

it('throws Ship24ApiException on 404 for getTrackingResultsByTrackingNumber', function () {
    $mockClient = new MockClient([
        GetTrackingByTrackingNumberRequest::class => MockResponse::make(['error' => 'Not Found'], 404),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    expect(fn () => (new Ship24Client($connector))->getTrackingResultsByTrackingNumber('NOTFOUND'))
        ->toThrow(Ship24ApiException::class);
});

// ── getTrackingResults ───────────────────────────────────────────────────────

it('returns TrackingResult array for getTrackingResults', function () {
    $mockClient = new MockClient([
        GetTrackingResultsRequest::class => MockResponse::make([
            'data' => ['trackings' => [makeTracking()]],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $results = (new Ship24Client($connector))->getTrackingResults('trk_abc123');

    expect($results)->toHaveCount(1)
        ->and($results[0])->toBeInstanceOf(TrackingResult::class)
        ->and($results[0]->tracker->trackerId)->toBe('trk_abc123')
        ->and($results[0]->shipment->statusCategory)->toBe('Delivered')
        ->and($results[0]->events)->toHaveCount(1)
        ->and($results[0]->latestEvent()->status)->toBe('Delivered');
});

it('returns tracking results using occurrenceDatetime as the primary timestamp', function () {
    $tracking = makeTracking();
    $tracking['events'][0]['occurrenceDatetime'] = '2024-01-10T14:30:00Z';

    $mockClient = new MockClient([
        GetTrackingResultsRequest::class => MockResponse::make([
            'data' => ['trackings' => [$tracking]],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $results = (new Ship24Client($connector))->getTrackingResults('trk_abc123');

    expect($results[0]->latestEvent()->occurrenceDatetime)->toBe('2024-01-10T14:30:00Z');
});

it('returns tracking results by clientTrackerId when searchBy is set', function () {
    $mockClient = new MockClient([
        GetTrackingResultsRequest::class => MockResponse::make([
            'data' => ['trackings' => [makeTracking()]],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $results = (new Ship24Client($connector))->getTrackingResults('my-ref-001', 'clientTrackerId');

    expect($results)->toHaveCount(1)
        ->and($results[0])->toBeInstanceOf(TrackingResult::class);
});

it('returns empty array when trackings key is absent for getTrackingResults', function () {
    $mockClient = new MockClient([
        GetTrackingResultsRequest::class => MockResponse::make(['data' => []], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $results = (new Ship24Client($connector))->getTrackingResults('trk_abc123');

    expect($results)->toBe([]);
});

it('throws Ship24ApiException on 404 for getTrackingResults', function () {
    $mockClient = new MockClient([
        GetTrackingResultsRequest::class => MockResponse::make(['error' => 'Not Found'], 404),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    expect(fn () => (new Ship24Client($connector))->getTrackingResults('trk_missing'))
        ->toThrow(Ship24ApiException::class);
});

// ── searchByTrackingNumber ───────────────────────────────────────────────────

it('returns TrackingResult array for searchByTrackingNumber', function () {
    $mockClient = new MockClient([
        SearchTrackingRequest::class => MockResponse::make([
            'data' => [
                'trackings' => [
                    [
                        'tracker'  => makeTracker('trk_search1', 'JD014600006228974097'),
                        'shipment' => [
                            'shipmentId'      => 'shp_s1',
                            'statusMilestone' => 'in_transit',
                            'statusCategory'  => 'InTransit',
                            'statusCode'      => 'in_transit',
                            'trackingNumbers' => [['tn' => 'JD014600006228974097']],
                            'delivery'        => null,
                            'recipient'       => null,
                        ],
                        'events'   => [],
                    ],
                ],
            ],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $results = (new Ship24Client($connector))->searchByTrackingNumber('JD014600006228974097');

    expect($results)->toHaveCount(1)
        ->and($results[0])->toBeInstanceOf(TrackingResult::class)
        ->and($results[0]->shipment->statusMilestone)->toBe('in_transit')
        ->and($results[0]->latestEvent())->toBeNull();
});

it('sends optional accuracy fields for searchByTrackingNumber', function () {
    $mockClient = new MockClient([
        SearchTrackingRequest::class => MockResponse::make(['data' => ['trackings' => []]], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    (new Ship24Client($connector))->searchByTrackingNumber(
        trackingNumber: 'JD014600006228974097',
        originCountryCode: 'CN',
        destinationCountryCode: 'US',
        destinationPostCode: '94901',
        shippingDate: '2021-03-01T11:09:00.000Z',
        courierCode: ['us-post'],
    );

    $lastRequest = $mockClient->getLastRequest();
    expect($lastRequest)->toBeInstanceOf(SearchTrackingRequest::class);

    $reflection = new ReflectionMethod($lastRequest, 'defaultBody');
    $body       = $reflection->invoke($lastRequest);

    expect($body['originCountryCode'])->toBe('CN')
        ->and($body['destinationCountryCode'])->toBe('US')
        ->and($body['destinationPostCode'])->toBe('94901')
        ->and($body['shippingDate'])->toBe('2021-03-01T11:09:00.000Z')
        ->and($body['courierCode'])->toBe(['us-post']);
});

it('omits optional accuracy fields for searchByTrackingNumber when not provided', function () {
    $mockClient = new MockClient([
        SearchTrackingRequest::class => MockResponse::make(['data' => ['trackings' => []]], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    (new Ship24Client($connector))->searchByTrackingNumber('JD014600006228974097');

    $lastRequest = $mockClient->getLastRequest();
    $reflection  = new ReflectionMethod($lastRequest, 'defaultBody');
    $body        = $reflection->invoke($lastRequest);

    expect($body)->toBe(['trackingNumber' => 'JD014600006228974097']);
});

it('throws Ship24ApiException on 429 for searchByTrackingNumber', function () {
    $mockClient = new MockClient([
        SearchTrackingRequest::class => MockResponse::make(['error' => 'Too Many Requests'], 429),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    expect(fn () => (new Ship24Client($connector))->searchByTrackingNumber('SOMENUM'))
        ->toThrow(Ship24ApiException::class);
});

// ── Delivery::fromArray ──────────────────────────────────────────────────────

it('parses the aiPredictiveDeliveryDate add-on field when present', function () {
    $delivery = Delivery::fromArray([
        'estimatedDeliveryDate' => '2021-03-04T18:00:00',
        'aiPredictiveDeliveryDate' => [
            'from' => '2021-03-04T17:00:00+01:00',
            'to'   => '2021-03-04T18:00:00+01:00',
        ],
    ]);

    expect($delivery->aiPredictiveDeliveryFrom)->toBe('2021-03-04T17:00:00+01:00')
        ->and($delivery->aiPredictiveDeliveryTo)->toBe('2021-03-04T18:00:00+01:00');
});

it('defaults aiPredictiveDeliveryDate to null when the add-on is not subscribed', function () {
    $delivery = Delivery::fromArray([
        'estimatedDeliveryDate' => '2021-03-04T18:00:00',
    ]);

    expect($delivery->aiPredictiveDeliveryFrom)->toBeNull()
        ->and($delivery->aiPredictiveDeliveryTo)->toBeNull();
});

// ── Recipient phone and error details (2026-11-23) ─────────────────────────────

it('sends the recipient phone when creating a tracker', function () {
    $mockClient = new MockClient([
        CreateTrackerRequest::class => MockResponse::make(['data' => ['tracker' => makeTracker()]], 201),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    (new Ship24Client($connector))->createTracker('1Z999AA10123456784', recipientName: 'Marc', recipientPhone: '+8612345678910');

    $body = $mockClient->getLastRequest()->body()->all();

    expect($body['recipient'])->toBe(['name' => 'Marc', 'phone' => '+8612345678910']);
});

it('sends the recipient phone for createAndTrack', function () {
    $mockClient = new MockClient([
        CreateAndTrackRequest::class => MockResponse::make(['data' => ['trackings' => [makeTracking()]]], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    (new Ship24Client($connector))->createAndTrack('1Z999AA10123456784', recipientPhone: '+491701234567');

    expect($mockClient->getLastRequest()->body()->all()['recipient'])->toBe(['phone' => '+491701234567']);
});

it('reads the recipient the update endpoint returns', function () {
    $mockClient = new MockClient([
        UpdateTrackerRequest::class => MockResponse::make([
            'data' => ['tracker' => array_merge(makeTracker(), ['recipient' => ['name' => 'Marc', 'phone' => '+8612345678910']])],
        ], 200),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    $tracker = (new Ship24Client($connector))->updateTracker('trk_abc123', ['recipient' => ['phone' => '+8612345678910']]);

    expect($tracker->recipientName)->toBe('Marc')
        ->and($tracker->recipientPhone)->toBe('+8612345678910');
});

it('carries the error codes Ship24 answered with', function () {
    $mockClient = new MockClient([
        UpdateTrackerRequest::class => MockResponse::make([
            'errors' => [['code' => 'tracker_not_updatable', 'message' => 'The Tracker can not be updated.']],
            'data'   => null,
        ], 400),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    try {
        (new Ship24Client($connector))->updateTracker('trk_abc123', ['courierCode' => ['fedex']]);
        $this->fail('No exception was thrown.');
    } catch (Ship24ApiException $e) {
        expect($e->getCode())->toBe(400)
            ->and($e->getMessage())->toBe('Ship24 API returned HTTP 400 for updateTracker: trk_abc123')
            ->and($e->errorCodes())->toBe(['tracker_not_updatable'])
            ->and($e->hasErrorCode('tracker_not_updatable'))->toBeTrue()
            ->and($e->errors[0]['message'])->toBe('The Tracker can not be updated.')
            ->and($e->isRateLimited())->toBeFalse();
    }
});

it('carries Retry-After on a 429', function () {
    $mockClient = new MockClient([
        SearchTrackingRequest::class => MockResponse::make(['errors' => [], 'data' => null], 429, ['Retry-After' => '1']),
    ]);

    $connector = app(Ship24Connector::class);
    $connector->withMockClient($mockClient);

    try {
        (new Ship24Client($connector))->searchByTrackingNumber('1Z999AA10123456784');
        $this->fail('No exception was thrown.');
    } catch (Ship24ApiException $e) {
        expect($e->isRateLimited())->toBeTrue()
            ->and($e->retryAfter)->toBe(1)
            ->and($e->errors)->toBe([]);
    }
});

it('still builds the exception the way callers construct it directly', function () {
    $e = new Ship24ApiException('failed', 500);

    expect($e->errors)->toBe([])
        ->and($e->retryAfter)->toBeNull()
        ->and($e->errorCodes())->toBe([]);
});
