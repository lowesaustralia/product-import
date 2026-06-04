# CSV Import & B2B Shared Catalogue

This document describes the CSV file import tool and the B2B Shared Catalogue assignment feature added to the BigBridge Product Import library.

These features follow the same philosophy as the rest of the library: **speed through direct database queries**.

## Table of Contents

- [Overview](#overview)
- [Installation](#installation)
- [CSV Import Command](#csv-import-command)
  - [Basic Usage](#basic-usage)
  - [CLI Options](#cli-options)
- [CSV File Format](#csv-file-format)
  - [Known Columns](#known-columns)
  - [Custom Attributes](#custom-attributes)
  - [Multi-Value Columns](#multi-value-columns)
- [Sample CSV Files](#sample-csv-files)
  - [Simple Products](#simple-products)
  - [Configurable Products](#configurable-products)
  - [Full Example with B2B Shared Catalogue](#full-example-with-b2b-shared-catalogue)
- [B2B Shared Catalogue Assignment](#b2b-shared-catalogue-assignment)
  - [How It Works](#how-it-works)
  - [Database Tables](#database-tables)
  - [Category Permissions](#category-permissions)
- [Auto-Create Attribute Options](#auto-create-attribute-options)
- [Auto-Create Categories](#auto-create-categories)
- [Dry Run Mode](#dry-run-mode)
- [Performance](#performance)
  - [Batch Size Tuning](#batch-size-tuning)
  - [Tips](#tips)
- [Architecture](#architecture)
- [Troubleshooting](#troubleshooting)

---

## Overview

The CSV import tool allows you to import product data from a CSV file via a CLI command. It reads the CSV row by row, maps each column to the appropriate BigBridge product setter, and writes products to the database via direct SQL queries.

Additionally, the B2B Shared Catalogue assigner allows you to assign imported products to an Adobe Commerce B2B shared catalogue — also via direct database writes, bypassing the slow Magento service layer.

Key capabilities:

- Import all product types from CSV (simple, configurable, grouped, bundle, virtual, downloadable)
- Auto-create categories from full path names
- Auto-create select and multiselect attribute option values
- Assign products to B2B shared catalogues with category permissions
- Dry run mode for validation without database writes
- Configurable batch size for memory/speed tuning

---

## Installation

```bash
composer require bigbridge/product-import
bin/magento module:enable BigBridge_ProductImport
bin/magento setup:upgrade
```

---

## CSV Import Command

### Basic Usage

```bash
# Validate a CSV file without writing to the database
bin/magento bigbridge:import:csv --file=/var/import/products.csv --dry-run

# Import products from CSV
bin/magento bigbridge:import:csv --file=/var/import/products.csv

# Import with auto-create attribute options and shared catalogue assignment
bin/magento bigbridge:import:csv \
  --file=/var/import/products.csv \
  --auto-create-option-attributes="color,size,brand,gender,fit" \
  --shared-catalog="Default (General)" \
  --batch-size=1000
```

### CLI Options

| Option | Short | Required | Default | Description |
|--------|-------|----------|---------|-------------|
| `--file` | `-f` | **Yes** | — | Absolute path to the CSV file |
| `--shared-catalog` | `-s` | No | *(empty)* | Name of the B2B shared catalogue to assign products to |
| `--dry-run` | — | No | `false` | Validate only — no data is written to the database |
| `--batch-size` | `-b` | No | `500` | Number of products per import batch |
| `--auto-create-option-attributes` | `-a` | No | *(empty)* | Comma-separated list of select/multiselect attribute codes for which new option values should be created automatically |

---

## CSV File Format

The CSV file must be UTF-8 encoded with the first row containing column headers.

### Known Columns

These columns are handled explicitly by the importer. Column names are **case-insensitive** (normalised to lowercase on read).

| Column | Required | Description | Example |
|--------|----------|-------------|---------|
| `sku` | **Yes** | Product SKU (case-sensitive) | `POLO-NAV-L` |
| `name` | **Yes** (new products) | Product name | `Men's Classic Polo` |
| `price` | **Yes** (simple/virtual) | Base price | `49.95` |
| `product_type` | No | Product type: `simple`, `configurable`, `bundle`, `grouped`, `virtual`, `downloadable` | `simple` |
| `attribute_set` | No | Attribute set name | `Default` |
| `status` | No | 1 = Enabled, 2 = Disabled | `1` |
| `visibility` | No | 1 = Not Individually, 2 = Catalog, 3 = Search, 4 = Both | `4` |
| `description` | No | Full product description (HTML allowed) | `<p>Premium cotton polo...</p>` |
| `short_description` | No | Short description | `Classic fit polo` |
| `weight` | No | Product weight | `0.3` |
| `special_price` | No | Sale / special price | `39.95` |
| `tax_class_name` | No | Tax class name | `Taxable Goods` |
| `url_key` | No | URL key (auto-generated from name if empty) | `mens-classic-polo` |
| `categories` | No | Category paths, pipe-separated (auto-created if missing) | `Default Category/Men/Shirts\|Default Category/Sale` |
| `websites` | No | Website codes, pipe-separated | `base` |
| `qty` | No | Stock quantity (sets in-stock status automatically) | `150` |
| `configurable_attributes` | No | Super attribute codes for configurable products, pipe-separated | `color\|size` |
| `configurable_children` | No | Child SKUs for configurable products, pipe-separated | `POLO-NAV-L\|POLO-NAV-M` |
| `shared_catalog` | No | Informational only — actual assignment is done via the `--shared-catalog` CLI option | `Default (General)` |

### Custom Attributes

Any CSV column **not** in the known columns list above is automatically treated as a custom EAV attribute.

- **Text/varchar attributes**: The value is set directly via `setCustomAttribute()`.
- **Select attributes**: The value is matched by the admin option label. If `--auto-create-option-attributes` includes the attribute code, missing option values are created automatically.
- **Multiselect attributes**: Use pipe (`|`) to separate multiple values. See [Multi-Value Columns](#multi-value-columns).

Example CSV with custom attributes:

```csv
sku,name,price,color,size,brand,fabric
POLO-001,"Men's Polo",49.95,Navy,L,Lowes,Cotton
```

Here, `color`, `size`, `brand`, and `fabric` are treated as custom attributes.

### Multi-Value Columns

The pipe character (`|`) is used as a separator for columns that accept multiple values:

| Column | Pipe-separated values |
|--------|----------------------|
| `categories` | Multiple category paths |
| `websites` | Multiple website codes |
| `configurable_attributes` | Multiple super attribute codes |
| `configurable_children` | Multiple child SKUs |
| Any multiselect attribute | Multiple option labels |

---

## Sample CSV Files

### Simple Products

```csv
sku,name,price,status,visibility,categories,qty,attribute_set,product_type,color,size,brand
POLO-NAV-S,"Men's Classic Polo - Navy S",49.95,1,1,"Default Category/Men/Shirts",100,Default,simple,Navy,S,Lowes
POLO-NAV-M,"Men's Classic Polo - Navy M",49.95,1,1,"Default Category/Men/Shirts",200,Default,simple,Navy,M,Lowes
POLO-NAV-L,"Men's Classic Polo - Navy L",49.95,1,1,"Default Category/Men/Shirts",150,Default,simple,Navy,L,Lowes
POLO-RED-S,"Men's Classic Polo - Red S",49.95,1,1,"Default Category/Men/Shirts",80,Default,simple,Red,S,Lowes
POLO-RED-M,"Men's Classic Polo - Red M",49.95,1,1,"Default Category/Men/Shirts",120,Default,simple,Red,M,Lowes
POLO-RED-L,"Men's Classic Polo - Red L",49.95,1,1,"Default Category/Men/Shirts",90,Default,simple,Red,L,Lowes
```

### Configurable Products

Configurable products reference their children by SKU. Import the simple (child) products first, then the configurables.

```csv
sku,name,price,status,visibility,categories,qty,attribute_set,product_type,color,size,brand,configurable_attributes,configurable_children
POLO-NAV-S,"Men's Classic Polo - Navy S",49.95,1,1,"Default Category/Men/Shirts",100,Default,simple,Navy,S,Lowes,,
POLO-NAV-M,"Men's Classic Polo - Navy M",49.95,1,1,"Default Category/Men/Shirts",200,Default,simple,Navy,M,Lowes,,
POLO-NAV-L,"Men's Classic Polo - Navy L",49.95,1,1,"Default Category/Men/Shirts",150,Default,simple,Navy,L,Lowes,,
POLO-NAV,"Men's Classic Polo - Navy",49.95,1,4,"Default Category/Men/Shirts|Default Category/Sale",,Default,configurable,,,Lowes,"color|size","POLO-NAV-S|POLO-NAV-M|POLO-NAV-L"
```

### Full Example with B2B Shared Catalogue

```bash
bin/magento bigbridge:import:csv \
  --file=/var/import/products.csv \
  --auto-create-option-attributes="color,size,brand,gender,fit,fabric" \
  --shared-catalog="Default (General)" \
  --batch-size=1000
```

CSV file:

```csv
sku,name,price,special_price,status,visibility,description,short_description,weight,tax_class_name,categories,websites,qty,attribute_set,product_type,color,size,brand,gender,fit,configurable_attributes,configurable_children
CHINO-BLK-32,"Men's Chino - Black 32",59.95,49.95,1,1,"Stretch cotton chino pant","Classic chino",0.5,"Taxable Goods","Default Category/Men/Pants",base,200,Default,simple,Black,32,Lowes,Men,Regular,,
CHINO-BLK-34,"Men's Chino - Black 34",59.95,49.95,1,1,"Stretch cotton chino pant","Classic chino",0.5,"Taxable Goods","Default Category/Men/Pants",base,180,Default,simple,Black,34,Lowes,Men,Regular,,
CHINO-BLK,"Men's Chino - Black",59.95,,1,4,"Stretch cotton chino pant","Classic chino",0.5,"Taxable Goods","Default Category/Men/Pants|Default Category/New Arrivals",base,,Default,configurable,,,Lowes,Men,,"color|size","CHINO-BLK-32|CHINO-BLK-34"
```

---

## B2B Shared Catalogue Assignment

### How It Works

When you pass the `--shared-catalog` option, the importer performs a **post-import** step:

1. **Resolves the shared catalogue** by name from the `shared_catalog` table.
2. **Bulk inserts** all imported SKUs into `shared_catalog_product_item`, linked to the catalogue's `customer_group_id`.
3. **Ensures category permissions** exist for the catalogue's customer group across all categories that contain imported products.

All operations use `INSERT ... ON DUPLICATE KEY UPDATE` to safely handle re-imports without errors.

### Database Tables

| Table | Purpose |
|-------|---------|
| `shared_catalog` | Master list of shared catalogues (read-only) |
| `shared_catalog_product_item` | Links product SKU + customer_group_id (written to) |
| `shared_catalog_permissions` | Category-level display/cart permissions per customer group (written to) |

### Category Permissions

Without category permissions, products assigned to a shared catalogue will **not** be visible on the storefront. The assigner automatically:

1. Finds all categories that contain the imported products.
2. Checks which categories are missing permissions for the shared catalogue's customer group.
3. Inserts `PERMISSION_ALLOW` records for the missing categories.

This ensures products appear correctly on the storefront immediately after import + reindex.

---

## Auto-Create Attribute Options

Select and multiselect attributes require option values to exist in the database before a product can use them. The BigBridge importer can create these automatically.

To enable this, pass the attribute codes via the CLI option:

```bash
--auto-create-option-attributes="color,size,brand,gender,fit,fabric,sleeve_length"
```

For example, if your CSV contains `color=Burgundy` but there is no "Burgundy" option for the `color` attribute, the importer will create it automatically.

> **Note**: This only works for attributes listed in the `--auto-create-option-attributes` option. Unlisted attributes will produce a validation error if the option value does not exist.

---

## Auto-Create Categories

Categories are specified as full path names in the `categories` column:

```
Default Category/Men/Shirts/Casual
```

If any part of the path does not exist, the importer will create it automatically. This is a built-in BigBridge feature that works with both the PHP API and the CSV import.

Multiple categories are separated by pipes:

```
Default Category/Men/Shirts|Default Category/Sale/Clearance
```

---

## Dry Run Mode

Use `--dry-run` to validate your CSV file without writing anything to the database:

```bash
bin/magento bigbridge:import:csv --file=/var/import/products.csv --dry-run
```

The importer will:
- Parse every row
- Validate all attribute values, product types, and references
- Report errors via the console output
- **Not** write any data to the database
- **Not** assign products to shared catalogues

This is useful for pre-validating a feed before production import.

---

## Performance

### Batch Size Tuning

The `--batch-size` option controls how many products are collected in memory before being flushed to the database in a single batch of queries.

| Batch Size | Memory | Speed | Recommended For |
|------------|--------|-------|-----------------|
| 100 | Low | Slower | Small catalogues, debugging |
| 500 | Medium | Good | **Default — suitable for most imports** |
| 1000 | Higher | Faster | Large catalogues (10k+ products) |
| 2000+ | High | Fastest | Very large catalogues with adequate server memory |

```bash
bin/magento bigbridge:import:csv --file=products.csv --batch-size=1000
```

### Tips

- **Set indexers to "Update by Schedule"** before running large imports. This prevents indexers from running after every batch. Run `bin/magento indexer:reindex` once after the import completes.
- **Import only changed products** if possible. Computing a hash of each source row and comparing it to the previous import can drastically reduce the number of products that need processing.
- **Call flush() once** — the CSV importer handles this automatically at the end of the file. If you use the PHP API directly, ensure you call `$importer->flush()` only after all products have been added.
- **Disable non-essential observers and plugins** during large imports to reduce overhead.
- **Use `--dry-run` first** to catch errors before committing a large import.

---

## Architecture

The following files were added to the BigBridge Product Import library:

```
product-import/
├── Console/Command/
│   └── CsvImportCommand.php              # CLI command: bigbridge:import:csv
├── Model/
│   ├── Csv/
│   │   ├── CsvImporter.php               # Reads CSV, maps rows to BigBridge product objects
│   │   └── ColumnMapper.php              # Maps CSV headers to known columns vs custom attributes
│   └── SharedCatalog/
│       └── SharedCatalogAssigner.php      # Direct DB writes for B2B shared catalogue assignment
└── etc/
    └── di.xml                             # Updated — registers CsvImportCommand
```

### How the CSV Importer Works

1. **CsvImportCommand** reads CLI options and creates an `ImportConfig` object.
2. It passes the configured `Importer` instance to **CsvImporter**.
3. **CsvImporter** opens the CSV file, reads headers, and builds a column map via **ColumnMapper**.
4. For each row, it creates the appropriate product object (SimpleProduct, ConfigurableProduct, etc.) and applies attributes.
5. **ColumnMapper** identifies unknown columns as custom EAV attributes and applies them via `setCustomAttribute()` or `setMultipleSelectAttribute()`.
6. After all rows are processed, `$importer->flush()` writes the final batch to the database.
7. If `--shared-catalog` was specified, **SharedCatalogAssigner** bulk-inserts product-to-catalogue links and ensures category permissions.

---

## Troubleshooting

### "Shared catalogue 'X' not found"

The shared catalogue name must match exactly (case-sensitive). The error message will list all available catalogues. Use one of those names.

### "CSV is missing required column: 'sku'"

The CSV file must contain a column with the header `sku` (case-insensitive). Check that your file is valid UTF-8 encoded CSV and the first row contains headers.

### Products not visible on storefront after import

1. Run `bin/magento indexer:reindex` after import.
2. If using shared catalogues, ensure the `--shared-catalog` option was passed — otherwise products won't have the required `shared_catalog_product_item` entries.
3. Check that category permissions were created — the assigner does this automatically, but if categories were added *after* the import, you may need to re-run.

### Attribute option not created

Ensure the attribute code is listed in `--auto-create-option-attributes`. Only attributes explicitly listed will have new option values created.

### "Area code already set" warning

This is harmless and can be safely ignored. It occurs when another module has already set the area code before the import command runs.

### Large CSV file runs out of memory

Reduce `--batch-size` to a smaller value (e.g., 100 or 250). The CSV file itself is read row by row and does not consume significant memory — it is the batch of products held in memory that determines usage.

### Configurable product errors

- Ensure child (simple) products appear **before** the configurable parent in the CSV file.
- Ensure `configurable_attributes` lists valid attribute codes that are set as "Used in Configurable Products" in Magento.
- Ensure `configurable_children` lists valid SKUs that exist (or will exist after earlier rows are processed).

---

*Continue to read about all [importer features](importer.md), [XML file import](xml-import.md), [Web API import](xml-webapi-import.md), and [performance tips](tips.md).*
