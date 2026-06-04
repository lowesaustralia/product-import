<?php
declare(strict_types=1);

namespace BigBridge\ProductImport\Model\SharedCatalog;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Assigns imported products to a B2B Shared Catalogue via direct DB writes.
 *
 * Follows BigBridge's philosophy of bypassing slow Magento service layer
 * and writing directly to the database for maximum import speed.
 *
 * Tables involved:
 *   - shared_catalog                  Master list of shared catalogues
 *   - shared_catalog_product_item     Product SKU <-> shared catalogue link
 *   - shared_catalog_permissions      Category-level permissions per customer group
 *
 * Usage:
 *   $assigner->assignProducts(['SKU-001' => 123, 'SKU-002' => 456], 'Default (General)');
 */
class SharedCatalogAssigner
{
    /** @var int Number of rows per INSERT batch */
    private const BATCH_SIZE = 1000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly LoggerInterface    $logger
    ) {
    }

    /**
     * Assign products to a shared catalogue by name.
     *
     * @param  array<string, int> $skuToIdMap         SKU => product entity_id map
     * @param  string             $sharedCatalogName  Name of the target shared catalogue
     * @return int                Number of products assigned
     * @throws \RuntimeException  If shared catalogue not found
     */
    public function assignProducts(array $skuToIdMap, string $sharedCatalogName): int
    {
        if (empty($skuToIdMap)) {
            return 0;
        }

        $connection = $this->resourceConnection->getConnection();

        // ----- 1. Resolve shared catalogue -----
        $catalog = $this->resolveSharedCatalog($sharedCatalogName);
        $catalogId = (int) $catalog['entity_id'];
        $customerGroupId = (int) $catalog['customer_group_id'];

        $this->logger->info(
            "SharedCatalogAssigner: Assigning " . count($skuToIdMap) . " products to "
            . "'{$sharedCatalogName}' (ID: {$catalogId}, CustomerGroup: {$customerGroupId})"
        );

        // ----- 2. Bulk insert into shared_catalog_product_item -----
        $productItemTable = $this->resourceConnection->getTableName('shared_catalog_product_item');
        $assignedCount = 0;
        $batch = [];

        foreach ($skuToIdMap as $sku => $productId) {
            $batch[] = [
                'customer_group_id' => $customerGroupId,
                'sku'               => (string) $sku,
            ];

            if (count($batch) >= self::BATCH_SIZE) {
                $assignedCount += $this->insertBatch($connection, $productItemTable, $batch);
                $batch = [];
            }
        }

        // Flush remaining batch
        if (!empty($batch)) {
            $assignedCount += $this->insertBatch($connection, $productItemTable, $batch);
        }

        // ----- 3. Ensure category permissions for the customer group -----
        $this->ensureCategoryPermissions($connection, $customerGroupId, $skuToIdMap);

        $this->logger->info("SharedCatalogAssigner: {$assignedCount} products assigned to '{$sharedCatalogName}'");

        return $assignedCount;
    }

    /**
     * Resolve shared catalogue by name. Throws if not found.
     *
     * @return array{entity_id: string, customer_group_id: string, name: string}
     */
    private function resolveSharedCatalog(string $name): array
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('shared_catalog');

        $catalog = $connection->fetchRow(
            $connection->select()
                ->from($table, ['entity_id', 'customer_group_id', 'name'])
                ->where('name = ?', $name)
        );

        if (!$catalog) {
            $available = $this->getAvailableCatalogNames();
            throw new \RuntimeException(
                "Shared catalogue '{$name}' not found. Available: {$available}"
            );
        }

        return $catalog;
    }

    /**
     * Bulk INSERT IGNORE into shared_catalog_product_item.
     * Uses insertOnDuplicate to skip existing rows gracefully.
     */
    private function insertBatch($connection, string $table, array $batch): int
    {
        try {
            $connection->insertOnDuplicate(
                $table,
                $batch,
                ['sku'] // On duplicate: update SKU (effectively a no-op, prevents errors)
            );
            return count($batch);
        } catch (\Exception $e) {
            $this->logger->error("SharedCatalogAssigner batch insert failed: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * Ensure category-level permissions exist for the shared catalogue's customer group.
     *
     * Without these permissions, products won't be visible on the storefront
     * even if they are assigned to the shared catalogue.
     */
    private function ensureCategoryPermissions($connection, int $customerGroupId, array $skuToIdMap): void
    {
        $categoryProductTable = $this->resourceConnection->getTableName('catalog_category_product');
        $permissionsTable = $this->resourceConnection->getTableName('shared_catalog_permissions');

        // Get all category IDs that the imported products belong to
        $productIds = array_values($skuToIdMap);

        // Process in chunks to avoid oversized IN() clauses
        $categoryIds = [];
        foreach (array_chunk($productIds, 5000) as $chunk) {
            $ids = $connection->fetchCol(
                $connection->select()
                    ->from($categoryProductTable, ['category_id'])
                    ->where('product_id IN (?)', $chunk)
                    ->distinct()
            );
            $categoryIds = array_unique(array_merge($categoryIds, $ids));
        }

        if (empty($categoryIds)) {
            return;
        }

        // Find which categories already have permissions for this customer group
        $existingCategoryIds = $connection->fetchCol(
            $connection->select()
                ->from($permissionsTable, ['category_id'])
                ->where('customer_group_id = ?', $customerGroupId)
                ->where('category_id IN (?)', $categoryIds)
        );

        // Insert permissions for categories that don't have them yet
        $missingCategoryIds = array_diff($categoryIds, $existingCategoryIds);
        if (empty($missingCategoryIds)) {
            $this->logger->info("SharedCatalogAssigner: All category permissions already exist");
            return;
        }

        $permissionRows = [];
        foreach ($missingCategoryIds as $catId) {
            $permissionRows[] = [
                'customer_group_id' => $customerGroupId,
                'category_id'      => (int) $catId,
                'permission'       => 1, // PERMISSION_ALLOW
            ];
        }

        try {
            // Batch insert permissions
            foreach (array_chunk($permissionRows, self::BATCH_SIZE) as $chunk) {
                $connection->insertOnDuplicate($permissionsTable, $chunk, ['permission']);
            }
            $this->logger->info(
                "SharedCatalogAssigner: Added permissions for " . count($permissionRows) . " categories"
            );
        } catch (\Exception $e) {
            $this->logger->error("SharedCatalogAssigner category permissions failed: " . $e->getMessage());
        }
    }

    /**
     * Get comma-separated list of available shared catalogue names for error messaging.
     */
    private function getAvailableCatalogNames(): string
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('shared_catalog');
        $names = $connection->fetchCol(
            $connection->select()->from($table, ['name'])
        );
        return implode(', ', $names) ?: '(none found)';
    }
}