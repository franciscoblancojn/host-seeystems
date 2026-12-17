<?php

/**
 * Regla del stock mínimo de los productos importados (ajuste min_stock).
 *
 * Única fuente de la regla: con min_stock unidades o menos, el producto queda con stock 0.
 * Se aplica al importar (HSY_IMPORTER) y cada vez que cambia el stock de un producto
 * importado (HSY_HOOK_STOCK): pedidos, edición en el admin, API…
 */
class HSY_STOCK
{
    /** Disponibilidad que se anota en un producto que el origen retiró del catálogo. */
    const MISSING_LABEL = 'FUERA DEL CATÁLOGO';

    /** Parte mínima del catálogo de referencia que debe traer una lectura para considerarla completa. */
    const COMPLETE_RATIO = 0.8;

    public static function min()
    {
        return max(0, (int) (new HSY_USE_DATA_CONFIG())->get()['min_stock']);
    }

    /**
     * Cantidad que debe quedar según la regla.
     */
    public static function apply($quantity, $min = null)
    {
        $min = null === $min ? self::min() : (int) $min;
        $quantity = (int) $quantity;
        return $min > 0 && $quantity <= $min ? 0 : max(0, $quantity);
    }

    /**
     * Pone en el producto el stock de su producto del catálogo, con la regla del mínimo, y guarda el stock
     * del origen en sus metas. No guarda el producto. Devuelve [antes, después] o null si el catálogo no
     * trae stock. Lo usan el importador y «Actualizar stock».
     */
    public static function set_from_item($product, $item, $min = null)
    {
        if (!isset($item['stock']) || null === $item['stock'] || '' === $item['stock']) {
            return null;
        }
        $before = $product->managing_stock() ? (int) $product->get_stock_quantity() : null;
        $after = self::apply($item['stock'], $min);
        $product->set_manage_stock(true);
        $product->set_stock_quantity($after);
        $product->update_meta_data('_hsy_stock_source', (int) $item['stock']);
        $product->update_meta_data('_hsy_availability', (string) ($item['availability'] ?? ''));
        return [$before, $after];
    }

    /**
     * Actualiza el stock de un lote de productos importados con el último catálogo leído.
     * Solo guarda los que cambian. Devuelve una fila por id del catálogo.
     */
    public static function sync($source_ids)
    {
        $catalog = new HSY_USE_DATA_CATALOG();
        $map = HSY_IMPORTER::imported_map();
        $min = self::min();
        $results = [];
        foreach ($source_ids as $source_id) {
            $item = $catalog->item($source_id);
            $product = !empty($map[$source_id]) ? wc_get_product($map[$source_id]) : null;
            if (!$item || !$product) {
                $results[] = ['source_id' => $source_id, 'ok' => false, 'message' => $item ? 'No está importado.' : 'No está en el catálogo cargado.'];
                continue;
            }
            $change = self::set_from_item($product, $item, $min);
            if (null === $change) {
                $results[] = ['source_id' => $source_id, 'product_id' => $product->get_id(), 'ok' => true, 'changed' => false, 'skipped' => true];
                continue;
            }
            $changed = $change[0] !== $change[1];
            $product->save(); // también guarda la disponibilidad y el stock del origen
            if ($changed) {
                HSY_LOG_SERVICE::add('stock_actualizado', ['product_id' => $product->get_id(), 'from' => $change[0], 'to' => $change[1]]);
            }
            $results[] = ['source_id' => $source_id, 'product_id' => $product->get_id(), 'ok' => true, 'changed' => $changed, 'from' => $change[0], 'to' => $change[1]];
        }
        return $results;
    }

    /**
     * Productos importados que ya no están en el último catálogo leído y todavía se pueden vender.
     * Si el origen cambió el id pero conserva la referencia (SKU), no cuenta como retirado.
     */
    public static function missing_ids()
    {
        $items = (new HSY_USE_DATA_CATALOG())->items();
        if (!$items) {
            return [];
        }
        $skus = self::catalog_skus($items);
        $ids = [];
        foreach (array_diff_key(HSY_IMPORTER::imported_map(), $items) as $product_id) {
            $product = wc_get_product($product_id);
            if (self::is_missing($product, $items, $skus) && self::is_sellable($product)) {
                $ids[] = (int) $product_id;
            }
        }
        return $ids;
    }

    /** Pone en 0 un lote de productos retirados del catálogo; cada uno se vuelve a comprobar. */
    public static function zero_missing($product_ids)
    {
        $items = (new HSY_USE_DATA_CATALOG())->items();
        $skus = self::catalog_skus($items);
        $results = [];
        foreach ($product_ids as $product_id) {
            $product = wc_get_product($product_id);
            if (!$items || !self::is_missing($product, $items, $skus) || !self::is_sellable($product)) {
                $results[] = ['product_id' => (int) $product_id, 'ok' => true, 'changed' => false];
                continue;
            }
            $before = $product->managing_stock() ? (int) $product->get_stock_quantity() : null;
            $product->set_manage_stock(true);
            $product->set_stock_quantity(0);
            $product->update_meta_data('_hsy_stock_source', 0);
            $product->update_meta_data('_hsy_availability', self::MISSING_LABEL);
            $product->save();
            HSY_LOG_SERVICE::add('stock_fuera_de_catalogo', ['product_id' => $product->get_id(), 'sku' => $product->get_sku(), 'from' => $before, 'to' => 0]);
            $results[] = ['product_id' => $product->get_id(), 'ok' => true, 'changed' => true, 'from' => $before, 'to' => 0];
        }
        return $results;
    }

    /**
     * Si una lectura del catálogo parece completa: al menos COMPLETE_RATIO de los productos de la referencia.
     * Evita agotar la tienda por una lectura parcial.
     */
    public static function is_complete($count, $reference)
    {
        return $count > 0 && $count >= self::COMPLETE_RATIO * (int) $reference;
    }

    private static function catalog_skus($items)
    {
        $skus = [];
        foreach ($items as $item) {
            $sku = strtoupper(trim((string) ($item['sku'] ?? '')));
            if ('' !== $sku) {
                $skus[$sku] = true;
            }
        }
        return $skus;
    }

    private static function is_missing($product, $items, $skus)
    {
        return self::is_imported($product)
            && !isset($items[(string) $product->get_meta(HSY_SOURCE_META)])
            && !isset($skus[strtoupper(trim((string) $product->get_sku()))]);
    }

    private static function is_sellable($product)
    {
        return $product->managing_stock() ? (int) $product->get_stock_quantity() > 0 : $product->is_in_stock();
    }

    public static function is_imported($product)
    {
        return $product instanceof WC_Product && 'yes' === $product->get_meta(HSY_IMPORTED_META);
    }
}
