<?php

declare(strict_types=1);

namespace GraystackIT\Ship24\Events;

use GraystackIT\Ship24\Models\Ship24Tracking;
use Illuminate\Support\Collection;

/**
 * Ship24 pushed the proof of delivery of a shipment (webhook topic `tracking/pod`).
 *
 * Requires Ship24's Proof of Delivery add-on and a Proof of Delivery Webhook URL.
 * A text proof (signatory name or delivery note) arrives in `$text`; a file
 * (PDF, PNG or JPEG) behind `$downloadUrl`, which Ship24 keeps valid for
 * 7 days only — a listener that wants the file must download and store it.
 */
class Ship24ProofOfDeliveryReceived
{
    /**
     * @param  string  $trackerId  Ship24's tracker ID.
     * @param  string  $trackingNumber  The shipment's tracking number.
     * @param  string|null  $clientTrackerId  The caller's own tracker ID, if one was set.
     * @param  string  $status  `found` when a proof was retrieved, `unavailable` when the courier had none.
     * @param  string|null  $courier  The source the proof came from, e.g. `ups-tracking`.
     * @param  string|null  $contentType  `text/plain`, `text/html`, `application/pdf`, `image/png` or `image/jpeg`.
     * @param  string|null  $text  The signatory name or delivery note, for text types.
     * @param  string|null  $downloadUrl  The proof file, for file types; valid for 7 days.
     * @param  Collection<int, Ship24Tracking>  $trackings  The local tracking records of this shipment.
     * @param  array<string, mixed>  $payload  The raw `trackings[]` item.
     */
    public function __construct(
        public readonly string $trackerId,
        public readonly string $trackingNumber,
        public readonly ?string $clientTrackerId,
        public readonly string $status,
        public readonly ?string $courier,
        public readonly ?string $contentType,
        public readonly ?string $text,
        public readonly ?string $downloadUrl,
        public readonly Collection $trackings,
        public readonly array $payload,
    ) {}

    /**
     * Whether the courier supplied a proof of delivery.
     *
     * @return bool
     */
    public function isFound(): bool
    {
        return $this->status === 'found';
    }

    /**
     * Whether the proof is a file to download rather than text.
     *
     * @return bool
     */
    public function isFile(): bool
    {
        return $this->downloadUrl !== null && $this->downloadUrl !== '';
    }
}
