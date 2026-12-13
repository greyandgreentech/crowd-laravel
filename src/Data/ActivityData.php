<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel\Data;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ActivityData
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public string $externalId,
        public int $timestamp,
        public array $metadata = [],
    ) {
        if (trim($externalId) === '' || strlen($externalId) > 512 || preg_match('//u', $externalId) !== 1) {
            throw new InvalidArgumentException('Invalid Crowd external identifier.');
        }

        self::validateMetadata($metadata);
        $json = json_encode($metadata, depth: 16);

        if ($json === false || strlen($json) > 4096) {
            throw new InvalidArgumentException('Invalid or oversized Crowd metadata.');
        }
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $payload = [
            'external_id' => $this->externalId,
            'recorded_at' => (new DateTimeImmutable('@'.$this->timestamp))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z'),
        ];

        if ($this->metadata !== []) {
            $payload['metadata'] = (object) $this->metadata;
        }

        return $payload;
    }

    /** @param array<array-key, mixed> $metadata */
    private static function validateMetadata(array $metadata, int $depth = 0): void
    {
        if ($depth >= 15) {
            throw new InvalidArgumentException('Crowd metadata is nested too deeply.');
        }

        foreach ($metadata as $value) {
            if (is_array($value)) {
                self::validateMetadata($value, $depth + 1);
            } elseif ($value !== null && ! is_scalar($value)) {
                throw new InvalidArgumentException('Crowd metadata accepts only arrays and JSON scalar values.');
            }
        }
    }
}
