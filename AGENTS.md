# MageSuite_Discount

## Overview

- Module: `MageSuite_Discount`
- Namespace: `MageSuite\Discount`
- Package: `creativestyle/magesuite-discount`
- GitLab repo: `magesuite/discount`
- Project: reusable MageSuite module
- Depends on (none declared in `etc/module.xml` sequence):
  - `Magento_Catalog`, `Magento_ConfigurableProduct`, `Magento_GroupedProduct`, `Magento_Bundle`: price resolvers per product type
  - `Magento_CatalogRule`: `catalogrule_product_price` reads and the `Rule::getRulePrices()` plugin
  - `creativestyle/magesuite-performance-preload` (composer only): sets `origins_from_collection` on products loaded from a collection, which triggers the batch preload of configurable children
- Admin config: Stores > Configuration > Catalog > Catalog > Storefront (`catalog/frontend/*`), fields marked with the MageSuite logo
- Config reader: `Helper/Configuration.php`

## Summary

Calculates the sale percentage shown on discount badges for simple, virtual, configurable, bundle and grouped products, through `Helper/Discount.php` used by product tiles, PDP badges, daily deal, content constructor and `magesuite-frontend`. Configurable products support two calculation modes (cheapest special vs. most expensive regular, or the biggest discount within one variant), grouped products can show the biggest discount of their children, and a minimal percentage, rounding mode and a "special price only" mode are configurable. It also preloads configurable children with prices and catalog rule prices for a whole collection and shortcuts `FinalPriceBox::hasSpecialPrice()` to cut SQL queries on listings and PDPs.

## Features

### 1. Sale percentage calculation (HAAR-2456, IPET-3119, MOV-891)

- Entry: `Helper/Discount.php` (`isOnSale()`, `getSalePercentage()`, `getConfigurableDiscounts()`), used from `magesuite-product-tile`, `magesuite-frontend` `Helper/Product.php`, `magesuite-daily-deal`, `magesuite-content-constructor-frontend`, theme-creativeshop `badges/sale.phtml` and `fragments/badge.phtml`
- Config: `catalog/frontend/minimal_sale_percentage` (default `5`), `rounding_sale_percentage` (`1` = `PHP_ROUND_HALF_UP`; `0` truncates, `2` = half down), `sale_percentage_calculation_type` (`cheapest_simple_special_to_most_expensive_regular`), `show_biggest_discount_from_children_of_grouped_product` (`0`)
- Logic:
  - `Model/Command/GetSalePercentage.php`: prices come from `Service/ProductPriceResolver.php`, which picks a resolver from `Model/ProductPriceResolverPool.php` (`etc/di.xml`) by type; missing regular/final price falls back to `PriceInfo`; regular <= final gives `0`
  - configurable, default mode: regular = max child `price` (`Model/Command/GetMaxPriceForConfigurableProduct.php`), final = `min_price` or the price index; in `getConfigurableDiscounts()` every child's `price` is overwritten with that max before calculating
  - configurable, `biggest_difference_...` mode: max of per-child discounts; grouped with the flag on: max of children's discounts
  - minimal percentage is applied in `getSalePercentage()` only; `isOnSale()` returns true for any discount > 0
- Gotchas:
  - an explicit `$finalPrice` (e.g. a daily deal price, HAAR-4884) overrides the resolved final price; results are cached per SKU and final price in the helper instance for the request
  - rounding works on `(regular*100 - final*100) / regular`; MOV-891 asked for "always round down", which is option `0`, not the default `1`
  - unknown product types get an empty price container and fall back to `PriceInfo`

### 2. Special price resolver mode

- Config: `catalog/frontend/is_special_price_resolver_enabled`, default `0`
- Logic:
  - simple: no `special_price` means final = regular, so catalog rules and tier prices give no badge
  - configurable: final = lowest active child `special_price` within its from/to dates (`Model/Command/GetMinSpecialPriceForConfigurableProduct.php`, LOWA-256: no badge for plain price differences between sizes)
  - other types are not affected

### 3. Configurable children preload (MGS-5032, MGS-5261)

- Entry: `Model/AddChildrenWithPricesToLoadedItems.php`, called lazily by the helper and commands when a product has `origins_from_collection`; attributes to select in `etc/di.xml`
- Logic:
  - one query on `catalog_product_super_link` for all configurables of the collection (children with `required_options = 0`), one product collection with `addPriceData()`; result stored as `children_with_prices` on each parent
  - collection flag `children_with_prices_preloaded` prevents running twice and infinite recursion through the child collection
  - single products without a collection get the same preload via `addChildrenWithPricesToProducts()`; without results the helper falls back to enabled `getUsedProducts()` (HAAR-5461)
- Gotchas:
  - `addPriceData()` inner-joins the price index, so children missing there (e.g. disabled) are silently left out
  - the child collection is filtered by the link field with entity ids from `catalog_product_super_link.product_id`; on Adobe Commerce (`row_id`) this matches nothing and configurables lose their children. MGS-5889 describes switching it to `entity_id`, but only the bundle part of that ticket was merged

### 4. Catalog rule price container

- Entry: `Plugin/CatalogRule/Model/ResourceModel/Rule/GetDataFromContainer.php`, around `Magento\CatalogRule\Model\ResourceModel\Rule::getRulePrices()`, `etc/frontend/di.xml`, sortOrder 100
- DB: reads `catalogrule_product_price` (`Model/ResourceModel/GetRulePrices.php`)
- Logic:
  - `Model/Container/ProductPriceData.php` is filled only by `Helper/Discount::getConfigurableDiscounts()` with all children at once; the plugin serves ids from it and calls the original only for the rest
  - products without any rule price are stored as `false` for every date, website and group
- Gotchas: shared instance, never cleared during the request; data loaded before a rule change in the same process stays

### 5. Listing and price box optimisations (MGS-4004)

- Entry: `Plugin/Catalog/Block/Product/ListProduct/AddPriceDataToCollection.php` (after `getLoadedProductCollection`, frontend, sortOrder 10) adds `addPriceData()` when the collection does not use the price index yet
- Entry: `Plugin/Catalog/Pricing/Render/FinalPriceBox/OptimizeHasSpecialPriceMethod.php` (around `hasSpecialPrice`, frontend, sortOrder 10): with loaded `price` and `final_price` answers `final_price < price` without the pricing models; with the special price mode on and no `special_price`, defers to the original

### 6. Bundle resolver (MGS-5212, MGS-5889)

- Entry: `Model/ProductPriceResolver/Bundle.php`
- Logic:
  - dynamic price type: regular and final from loaded data or `PriceInfo`
  - fixed price type: regular = `getPrice()`, final = `getFinalPrice()`; a fixed bundle's special price is a percentage, which is why it must not be compared like a simple product
  - a caller's `$finalPrice` wins in both branches

## Dead code

- `ViewModel/DiscountPercentage.php` (IPET-394): no caller found; checked PHP, XML and PHTML in `vendor/creativestyle` and `app/code` (other packages have their own `DiscountPercentage` classes)
- `Api/ProductPriceResolverInterface::getPrices()` docblock says it returns an array; it returns `ProductPricesInterface`

## Known inaccuracies

- `etc/module.xml` declares no sequence although the module uses Catalog, ConfigurableProduct, GroupedProduct, Bundle and CatalogRule classes
- `etc/changelog.xml` holds only two entries (1.4.5 DOG-1897, 1.5.4 MOV-891) and lists them under type FEAT though DOG-1897 is a fix
- `Model/AddChildrenWithPricesToLoadedItems.php` and `Model/ResourceModel/GetRulePrices.php` use the adapter's `getTableName()`, which does not add a table prefix

## Tests

- `Test/Integration/Helper/DiscountHelperTest.php`: configurable (both modes, out of stock, special price with dates), bundle, tax, catalog rule, grouped, special price resolver
- `Test/Integration/Plugin/...`: children preload, `hasSpecialPrice` HTML; `Test/Integration/Model/Container/ProductPriceDataTest.php`
- `Test/Integration/Model/Command/GetSalePercentage.php` (rounding modes) lacks the `Test` suffix, so PHPUnit does not pick it up
- `vendor/bin/phing tests:integration -Dfolder=vendor/creativestyle/magesuite-discount/Test/Integration/` (run as in `mgs-cli`)
- Not covered: Adobe Commerce `row_id` behaviour of the children preload
