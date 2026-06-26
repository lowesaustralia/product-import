<?php
declare(strict_types=1);

namespace BigBridge\ProductImport\Model\Csv;

use BigBridge\ProductImport\Api\Data\SimpleProduct;
use BigBridge\ProductImport\Api\Data\ConfigurableProduct;
use BigBridge\ProductImport\Api\Data\BundleProduct;
use BigBridge\ProductImport\Api\Data\GroupedProduct;
use BigBridge\ProductImport\Api\Data\VirtualProduct;
use BigBridge\ProductImport\Api\Data\DownloadableProduct;
use BigBridge\ProductImport\Api\Data\ProductStoreView;
use BigBridge\ProductImport\Api\Importer;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reads a CSV file row-by-row and feeds each product to the BigBridge importer.
 *
 * Supports all product types: simple, configurable, bundle, grouped, virtual, downloadable.
 * Unknown CSV columns are treated as custom EAV attributes (select, multiselect, or text).
 * Categories are auto-created via BigBridge's addCategoriesByGlobalName().
 */
class CsvImporter
{
    public function __construct(
        private readonly ColumnMapper $columnMapper
    ) {
    }

    /**
     * Parse CSV and import each row via BigBridge importer.
     *
     * @param string          $filePath  Absolute path to CSV file
     * @param Importer        $importer  BigBridge importer instance (already configured)
     * @param OutputInterface $output    Console output for progress/error logging
     */
    public function import(string $filePath, Importer $importer, OutputInterface $output): void
    {
        $handle = fopen($filePath, 'r');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open CSV file: {$filePath}");
        }

        // First row = headers
        $headers = fgetcsv($handle, separator: ',', enclosure: '"', escape: '\\');
        if ($headers === false) {
            fclose($handle);
            throw new \RuntimeException("CSV file is empty or invalid: {$filePath}");
        }

        // Normalise headers: trim whitespace, lowercase
        $headers = array_map(fn($h) => strtolower(trim($h)), $headers);
        $output->writeln('<info>CSV columns (' . count($headers) . '): ' . implode(', ', $headers) . '</info>');

        // Build column index map
        $map = $this->columnMapper->buildMap($headers);

        // Validate required columns
        if (!isset($map['sku'])) {
            fclose($handle);
            throw new \RuntimeException("CSV is missing required column: 'sku'");
        }

        $lineNumber = 1; // Line 0 = header
        while (($row = fgetcsv($handle, separator: ',', enclosure: '"', escape: '\\')) !== false) {
            $lineNumber++;

            // Skip empty rows
            if (empty(array_filter($row))) {
                continue;
            }

            $sku = trim($row[$map['sku']] ?? '');
            if ($sku === '') {
                $output->writeln("<comment>  Line {$lineNumber}: SKU is empty, skipping</comment>");
                continue;
            }

            // Determine product type (default: simple)
            $productType = strtolower(trim($row[$map['product_type'] ?? -1] ?? 'simple'));

            try {
                $product = $this->createProduct($sku, $productType);

                // Apply core attributes
                $this->applyCoreAttributes($product, $row, $map);

                // Apply categories
                $this->applyCategories($product, $row, $map);

                // Apply websites
                $this->applyWebsites($product, $row, $map);

                // Apply stock/inventory
                $this->applyStock($product, $row, $map);

                // Apply custom EAV attributes (any column not in the known list)
                $this->columnMapper->applyCustomAttributes($product, $headers, $row, $map);

                // Apply configurable-specific fields
                if ($product instanceof ConfigurableProduct) {
                    $this->applyConfigurableData($product, $row, $map);
                }

                // Feed to BigBridge importer by product type
                $this->importProduct($importer, $product, $productType);

            } catch (\Exception $e) {
                $output->writeln("<error>  Line {$lineNumber} [SKU: {$sku}]: {$e->getMessage()}</error>");
            }
        }

        fclose($handle);
    }

    /**
     * Create the appropriate BigBridge product object based on type.
     */
    private function createProduct(string $sku, string $type): SimpleProduct|ConfigurableProduct|BundleProduct|GroupedProduct|VirtualProduct|DownloadableProduct
    {
        return match ($type) {
            'configurable' => new ConfigurableProduct($sku),
            'bundle'       => new BundleProduct($sku),
            'grouped'      => new GroupedProduct($sku),
            'virtual'      => new VirtualProduct($sku),
            'downloadable' => new DownloadableProduct($sku),
            default        => new SimpleProduct($sku),
        };
    }

    /**
     * Apply core product attributes from CSV row.
     */
    private function applyCoreAttributes($product, array $row, array $map): void
    {
        $global = $product->global();

        // Attribute set
        $this->applyIfPresent($row, $map, 'attribute_set', fn($v) => $product->setAttributeSetByName($v));

        // Name
        $this->applyIfPresent($row, $map, 'name', fn($v) => $global->setName($v));

        // Price
        $this->applyIfPresent($row, $map, 'price', fn($v) => $global->setPrice($v));

        // Special price
        $this->applyIfPresent($row, $map, 'special_price', fn($v) => $global->setSpecialPrice($v));

        // Status
        $this->applyIfPresent($row, $map, 'status', fn($v) =>
        $global->setStatus(
            (int) $v === 1
                ? ProductStoreView::STATUS_ENABLED
                : ProductStoreView::STATUS_DISABLED
        )
        );

        // Visibility
        $this->applyIfPresent($row, $map, 'visibility', fn($v) => $global->setVisibility((int) $v));

        // Description
        $this->applyIfPresent($row, $map, 'description', fn($v) => $global->setDescription($v));

        // Short description
        $this->applyIfPresent($row, $map, 'short_description', fn($v) => $global->setShortDescription($v));

        // Weight
        $this->applyIfPresent($row, $map, 'weight', fn($v) => $global->setWeight($v));

        // Tax class
        $this->applyIfPresent($row, $map, 'tax_class_name', fn($v) => $global->setTaxClassName($v));

        // URL key — auto-generate if not provided
        $urlKey = $this->getValue($row, $map, 'url_key');
        if ($urlKey !== '') {
            $global->setUrlKey($urlKey);
        } else {
            $global->generateUrlKey();
        }
    }

    /**
     * Apply categories from pipe-separated full paths.
     * e.g. "Default Category/Men/Shirts|Default Category/Sale/Clearance"
     */
    private function applyCategories($product, array $row, array $map): void
    {
        $categories = $this->getValue($row, $map, 'categories');
        if ($categories !== '') {
            $categoryPaths = array_map('trim', explode('|', $categories));
            $product->addCategoriesByGlobalName($categoryPaths);
        }
    }

    /**
     * Apply website assignments. Pipe-separated website codes.
     */
    private function applyWebsites($product, array $row, array $map): void
    {
        $websites = $this->getValue($row, $map, 'websites');
        if ($websites !== '') {
            $product->setWebsitesByCode(array_map('trim', explode('|', $websites)));
        } else {
            $product->setWebsitesByCode(['base']);
        }
    }

    /**
     * Apply stock/inventory data.
     */
    private function applyStock($product, array $row, array $map): void
    {
        $qty = $this->getValue($row, $map, 'qty');
        if ($qty !== '') {
            $product->defaultStockItem()->setQty($qty);
            $product->defaultStockItem()->setIsInStock((float) $qty > 0);
        }
    }

    /**
     * Apply configurable product-specific data: super attributes and child SKUs.
     */
    private function applyConfigurableData(ConfigurableProduct $product, array $row, array $map): void
    {
        // Super attributes (pipe-separated attribute codes)
        $superAttrs = $this->getValue($row, $map, 'configurable_attributes');
        if ($superAttrs !== '') {
            $attrCodes = array_map('trim', explode('|', $superAttrs));
            $product->setConfigurableSuperAttributeCodes($attrCodes);
        }

        // Child SKUs (pipe-separated)
        $children = $this->getValue($row, $map, 'configurable_children');
        if ($children !== '') {
            $childSkus = array_map('trim', explode('|', $children));
            $product->setConfigurableVariationSkus($childSkus);
        }
    }

    /**
     * Import product via the appropriate BigBridge importer method.
     */
    private function importProduct(Importer $importer, $product, string $type): void
    {
        match ($type) {
            'configurable' => $importer->importConfigurableProduct($product),
            'bundle'       => $importer->importBundleProduct($product),
            'grouped'      => $importer->importGroupedProduct($product),
            'virtual'      => $importer->importVirtualProduct($product),
            'downloadable' => $importer->importDownloadableProduct($product),
            default        => $importer->importSimpleProduct($product),
        };
    }

    /**
     * Get a trimmed value from the CSV row, or empty string if column doesn't exist.
     */
    private function getValue(array $row, array $map, string $column): string
    {
        $index = $map[$column] ?? -1;
        if ($index < 0 || !isset($row[$index])) {
            return '';
        }
        return trim($row[$index]);
    }

    /**
     * Apply a setter callback only if the CSV column exists and has a non-empty value.
     */
    private function applyIfPresent(array $row, array $map, string $column, callable $setter): void
    {
        $value = $this->getValue($row, $map, $column);
        if ($value !== '') {
            $setter($value);
        }
    }
}
