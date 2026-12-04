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

    public static function is_imported($product)
    {
        return $product instanceof WC_Product && 'yes' === $product->get_meta(HSY_IMPORTED_META);
    }
}
