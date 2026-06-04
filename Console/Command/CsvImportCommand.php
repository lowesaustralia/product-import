<?php
declare(strict_types=1);

namespace BigBridge\ProductImport\Console\Command;

use BigBridge\ProductImport\Api\ImportConfig;
use BigBridge\ProductImport\Api\ImporterFactory;
use BigBridge\ProductImport\Model\Csv\CsvImporter;
use BigBridge\ProductImport\Model\SharedCatalog\SharedCatalogAssigner;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI command to import products from CSV using BigBridge direct DB writes.
 * Supports auto-creation of attribute options, categories, and B2B shared catalogue assignment.
 *
 * Usage:
 *   bin/magento bigbridge:import:csv --file=/path/to/products.csv [--shared-catalog="Default (General)"] [--dry-run]
 */
class CsvImportCommand extends Command
{
    private const OPT_FILE = 'file';
    private const OPT_SHARED_CATALOG = 'shared-catalog';
    private const OPT_DRY_RUN = 'dry-run';
    private const OPT_BATCH_SIZE = 'batch-size';
    private const OPT_AUTO_CREATE_OPTIONS = 'auto-create-option-attributes';

    public function __construct(
        private readonly ImporterFactory        $importerFactory,
        private readonly CsvImporter            $csvImporter,
        private readonly SharedCatalogAssigner  $sharedCatalogAssigner,
        private readonly State                  $appState,
        ?string                                 $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('bigbridge:import:csv')
            ->setDescription('Import products from CSV using BigBridge direct DB writes with B2B shared catalogue support')
            ->addOption(
                self::OPT_FILE,
                'f',
                InputOption::VALUE_REQUIRED,
                'Path to CSV file'
            )
            ->addOption(
                self::OPT_SHARED_CATALOG,
                's',
                InputOption::VALUE_OPTIONAL,
                'Shared catalogue name to assign imported products to (B2B)',
                ''
            )
            ->addOption(
                self::OPT_DRY_RUN,
                null,
                InputOption::VALUE_NONE,
                'Validate only — do not write to DB'
            )
            ->addOption(
                self::OPT_BATCH_SIZE,
                'b',
                InputOption::VALUE_OPTIONAL,
                'Number of products per batch',
                '500'
            )
            ->addOption(
                self::OPT_AUTO_CREATE_OPTIONS,
                'a',
                InputOption::VALUE_OPTIONAL,
                'Comma-separated list of select/multiselect attribute codes to auto-create options for',
                ''
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->appState->setAreaCode(\Magento\Framework\App\Area::AREA_ADMINHTML);
        } catch (\Exception $e) {
            // Area code already set — safe to ignore
        }

        // ----- Validate file -----
        $filePath = $input->getOption(self::OPT_FILE);
        if (!$filePath || !file_exists($filePath)) {
            $output->writeln('<error>CSV file not found: ' . ($filePath ?: '(none)') . '</error>');
            return Command::FAILURE;
        }

        $sharedCatalogName = $input->getOption(self::OPT_SHARED_CATALOG);
        $isDryRun = (bool) $input->getOption(self::OPT_DRY_RUN);
        $batchSize = (int) $input->getOption(self::OPT_BATCH_SIZE);
        $autoCreateAttrs = $input->getOption(self::OPT_AUTO_CREATE_OPTIONS);

        // ----- Configure BigBridge importer -----
        $config = new ImportConfig();
        $config->batchSize = $batchSize;
        $config->dryRun = $isDryRun;

        // Auto-create attribute options from CLI or default set
        if (!empty($autoCreateAttrs)) {
            $config->autoCreateOptionAttributes = array_map('trim', explode(',', $autoCreateAttrs));
        }

        // Track imported SKUs for shared catalogue assignment
        $importedSkus = [];
        $successCount = 0;
        $errorCount = 0;

        // Callback to track results
        $config->resultCallback = function ($product) use ($output, &$importedSkus, &$successCount, &$errorCount) {
            if ($product->isOk()) {
                $importedSkus[$product->getSku()] = $product->id;
                $successCount++;
                if ($successCount % 500 === 0) {
                    $output->writeln("<info>  ... imported {$successCount} products so far</info>");
                }
            } else {
                $errorCount++;
                $errors = implode('; ', $product->getErrors());
                $output->writeln("<error>  FAIL [SKU: {$product->getSku()}]: {$errors}</error>");
            }
        };

        // ----- Run CSV import -----
        $startTime = microtime(true);
        $output->writeln('<info>Starting CSV import: ' . $filePath . '</info>');
        $output->writeln('<info>Batch size: ' . $batchSize . ' | Dry run: ' . ($isDryRun ? 'YES' : 'NO') . '</info>');

        try {
            $importer = $this->importerFactory->createImporter($config);
            $this->csvImporter->import($filePath, $importer, $output);
            $importer->flush();
        } catch (\Exception $e) {
            $output->writeln('<error>Import failed: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $elapsed = round(microtime(true) - $startTime, 2);
        $output->writeln("<info>Import complete: {$successCount} success, {$errorCount} errors in {$elapsed}s</info>");

        // ----- Assign to B2B Shared Catalogue (post-import) -----
        if ($sharedCatalogName && !$isDryRun && !empty($importedSkus)) {
            $output->writeln("<info>Assigning {$successCount} products to shared catalogue: {$sharedCatalogName}</info>");
            try {
                $assigned = $this->sharedCatalogAssigner->assignProducts($importedSkus, $sharedCatalogName);
                $output->writeln("<info>Shared catalogue assignment complete: {$assigned} products assigned</info>");
            } catch (\Exception $e) {
                $output->writeln('<error>Shared catalogue assignment failed: ' . $e->getMessage() . '</error>');
                return Command::FAILURE;
            }
        }

        return Command::SUCCESS;
    }
}