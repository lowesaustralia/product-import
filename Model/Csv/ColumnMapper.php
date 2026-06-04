<?php
declare(strict_types=1);

namespace BigBridge\ProductImport\Model\Csv;

use BigBridge\ProductImport\Api\Data\Product;

/**
 * Maps CSV column headers to BigBridge product setters.
 *
 * Known columns are handled explicitly by CsvImporter.
 * Any unknown column is treated as a custom EAV attribute and applied
 * via setCustomAttribute() or setMultipleSelectAttribute().
 */
class ColumnMapper
{
    /**
     * Known CSV column names (lowercase).
     * These are handled explicitly in CsvImporter and should NOT be treated as custom attributes.
     */
    private const KNOWN_COLUMNS = [
        'sku',
        'name',
        'price',
        'special_price',
        'status',
        'visibility',
        'description',
        'short_description',
        'weight',
        'tax_class_name',
        'url_key',
        'categories',
        'websites',
        'qty',
        'attribute_set',
        'product_type',
        'configurable_attributes',
        'configurable_children',
        'shared_catalog',
    ];

    /**
     * Build a header-name => column-index map.
     *
     * @param  array<string> $headers  Normalised (lowercase, trimmed) CSV headers
     * @return array<string, int>      Map of column_name => column_index
     */
    public function buildMap(array $headers): array
    {
        $map = [];
        foreach ($headers as $index => $header) {
            $map[$header] = $index;
        }
        return $map;
    }

    /**
     * Apply any CSV columns NOT in the known list as custom EAV attributes.
     *
     * - Pipe-separated values are treated as multiselect: "Red|Blue|Green"
     * - Single values are applied via setCustomAttribute() (works for select and text types)
     *
     * @param Product       $product  BigBridge product object
     * @param array<string> $headers  Normalised CSV headers
     * @param array<string> $row      Current CSV row values
     * @param array<string, int> $map Header-to-index map
     */
    public function applyCustomAttributes(Product $product, array $headers, array $row, array $map): void
    {
        $global = $product->global();

        foreach ($headers as $index => $header) {
            // Skip known columns — handled explicitly by CsvImporter
            if (in_array($header, self::KNOWN_COLUMNS, true)) {
                continue;
            }

            $value = trim($row[$index] ?? '');
            if ($value === '') {
                continue;
            }

            // Pipe-separated values → multiselect attribute
            if (str_contains($value, '|')) {
                $options = array_map('trim', explode('|', $value));
                $global->setMultipleSelectAttribute($header, $options);
            } else {
                // Single value → select or text attribute (BigBridge resolves automatically)
                $global->setCustomAttribute($header, $value);
            }
        }
    }
}