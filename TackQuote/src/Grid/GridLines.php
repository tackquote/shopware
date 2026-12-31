<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Grid;

/** Typed quantities as the browser posts them: `[{"id": "<product id>", "quantity": 3}]`. */
class GridLines
{
    private const MAX_LENGTH = 65536;
    private const MAX_QUANTITY = 100000;

    /**
     * @return array<string, int>|null Product id => units, the same id added up; null when it cannot be read.
     */
    public static function parse(string $json): ?array
    {
        $rows = \strlen($json) <= self::MAX_LENGTH ? json_decode($json, true, 4) : null;
        if (!\is_array($rows)) {
            return null;
        }
        $lines = [];
        foreach ($rows as $row) {
            $id = \is_array($row) ? ($row['id'] ?? null) : null;
            $quantity = \is_array($row) ? ($row['quantity'] ?? null) : null;
            if (!\is_string($id) || !preg_match('/^[0-9a-f]{32}$/i', $id) || !\is_int($quantity) || $quantity < 1) {
                return null;
            }
            $id = strtolower($id);
            $lines[$id] = min(self::MAX_QUANTITY, ($lines[$id] ?? 0) + $quantity);
        }

        return $lines;
    }
}
