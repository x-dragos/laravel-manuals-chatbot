<?php

namespace ManualsChatbot\Services;

use InvalidArgumentException;

final class VectorValidator
{
    /** @param array<mixed> $vectors
     * @return list<list<float>>
     */
    public function validate(array $vectors, int $count, int $dimensions): array
    {
        if (! array_is_list($vectors) || count($vectors) !== $count) {
            throw new InvalidArgumentException('Embedding count does not match inputs.');
        }
        $validated = [];
        foreach ($vectors as $vector) {
            if (! is_array($vector) || ! array_is_list($vector) || count($vector) !== $dimensions) {
                throw new InvalidArgumentException('Embedding dimensions do not match the generation.');
            }
            $norm = 0.0;
            $values = [];
            foreach ($vector as $value) {
                if ((! is_float($value) && ! is_int($value)) || ! is_finite((float) $value) || abs((float) $value) > 3.4028234e38) {
                    throw new InvalidArgumentException('Embedding values must be finite real numbers.');
                }
                // pgvector stores float32. Validate the stored norm, including underflow.
                $stored = unpack('fvalue', pack('f', (float) $value));
                if ($stored === false || ! is_float($stored['value']) || ! is_finite($stored['value'])) {
                    throw new InvalidArgumentException('Embedding value cannot be represented by pgvector.');
                }
                $values[] = $stored['value'];
                $norm += $stored['value'] * $stored['value'];
            }
            if ($norm <= 0 || ! is_finite($norm)) {
                throw new InvalidArgumentException('Cosine embeddings must have a nonzero finite norm.');
            }
            $validated[] = $values;
        }

        return $validated;
    }
}
