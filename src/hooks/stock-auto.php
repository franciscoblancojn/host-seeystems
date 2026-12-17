<?php

/**
 * Actualización automática del stock de los productos importados (ajustes stock_auto y stock_auto_days).
 *
 * WP-Cron revisa cada hora (hsy_stock_auto). Cuando pasaron stock_auto_days días desde la última vez,
 * vuelve a leer el catálogo y deja en cola los productos importados que siguen en él. La cola se procesa
 * por tandas (HSY_STOCK::sync, el mismo que el botón «Actualizar stock») en eventos sueltos seguidos
 * (hsy_stock_auto_batch), para no pasar el tiempo máximo de una petición.
 * Al final, los importados que ya no están en el catálogo pasan a 0 (HSY_STOCK::zero_missing), salvo que la
 * lectura parezca incompleta frente a la última buena (reference).
 * Estado en la opción HSY_STOCK_AUTO: last (inicio de la última vuelta), queue, missing (por poner en 0),
 * reference (productos de la última lectura completa), stats, error, warning.
 */
class HSY_HOOK_STOCK_AUTO
{
    const OPTION = 'HSY_STOCK_AUTO';
    const HOOK = 'hsy_stock_auto';
    const BATCH_HOOK = 'hsy_stock_auto_batch';
    const LOCK = 'hsy_stock_auto_lock';
    const BATCH = 50;
    const MAX_SECONDS = 20; // por evento de cron

    public static function init()
    {
        add_action('init', [self::class, 'schedule']);
        add_action(self::HOOK, [self::class, 'tick']);
        add_action(self::BATCH_HOOK, [self::class, 'process']);
        register_deactivation_hook(HSY_FILE, [self::class, 'unschedule']);
    }

    public static function enabled($config = null)
    {
        $config = $config ?: (new HSY_USE_DATA_CONFIG())->get();
        return !empty($config['stock_auto']) && HSY_USE_DATA_CONFIG::is_connected_config($config);
    }

    /** Programa la revisión horaria si está activo; la quita si no. */
    public static function schedule()
    {
        $next = wp_next_scheduled(self::HOOK);
        if (self::enabled()) {
            if (!$next) {
                wp_schedule_event(time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK);
            }
        } elseif ($next) {
            self::unschedule();
        }
    }

    public static function unschedule()
    {
        wp_clear_scheduled_hook(self::HOOK);
        wp_clear_scheduled_hook(self::BATCH_HOOK);
    }

    public static function state()
    {
        return wp_parse_args((array) get_option(self::OPTION, []), ['last' => 0, 'finished' => 0, 'queue' => [], 'missing' => [], 'reference' => 0, 'stats' => [], 'error' => '', 'warning' => '']);
    }

    private static function save($state)
    {
        update_option(self::OPTION, $state, false);
    }

    /** Guarda la lectura actual como completa (la confirmó una persona con el botón «Actualizar stock»). */
    public static function accept_catalog()
    {
        $state = self::state();
        $state['reference'] = count((new HSY_USE_DATA_CATALOG())->items());
        $state['warning'] = '';
        self::save($state);
    }

    /** Siguiente actualización completa (timestamp) según la última y el intervalo. */
    public static function next_run($config = null)
    {
        $config = $config ?: (new HSY_USE_DATA_CONFIG())->get();
        $state = self::state();
        return $state['last'] ? $state['last'] + max(1, (int) $config['stock_auto_days']) * DAY_IN_SECONDS : time();
    }

    /** Revisión horaria: sigue una cola pendiente o, si ya toca, empieza una vuelta nueva. */
    public static function tick()
    {
        $config = (new HSY_USE_DATA_CONFIG())->get();
        if (!self::enabled($config)) {
            return;
        }
        $state = self::state();
        if ($state['queue'] || $state['missing']) {
            self::process();
            return;
        }
        if (time() < self::next_run($config)) {
            return;
        }
        if (get_transient(self::LOCK)) {
            return;
        }
        set_transient(self::LOCK, 1, 10 * MINUTE_IN_SECONDS);
        // Referencia: la última lectura completa o, la primera vez, el catálogo que ya estaba guardado.
        $reference = $state['reference'] ?: count((new HSY_USE_DATA_CATALOG())->items());
        $count = HSY_CATALOG_SERVICE::refresh();
        delete_transient(self::LOCK);
        if (is_wp_error($count)) {
            // Se reintenta en la próxima revisión (una hora).
            $state['error'] = $count->get_error_message();
            self::save($state);
            HSY_LOG_SERVICE::add('stock_auto_error', ['message' => $state['error']]);
            return;
        }
        $catalog = (new HSY_USE_DATA_CATALOG())->items();
        $complete = HSY_STOCK::is_complete($count, $reference);
        $state = [
            'last' => time(),
            'finished' => 0,
            'queue' => array_values(array_map('strval', array_keys(array_intersect_key(HSY_IMPORTER::imported_map(), $catalog)))),
            'missing' => $complete ? HSY_STOCK::missing_ids() : [],
            'reference' => $complete ? $count : $reference,
            'stats' => ['changed' => 0, 'same' => 0, 'skipped' => 0, 'errors' => 0, 'missing' => 0],
            'error' => '',
            'warning' => $complete ? '' : sprintf('El catálogo trajo %d productos y la última lectura completa tenía %d: no se puso en 0 ningún producto retirado.', $count, $reference),
        ];
        self::save($state);
        HSY_LOG_SERVICE::add('stock_auto_inicio', ['catalogo' => $count, 'importados' => count($state['queue']), 'retirados' => count($state['missing']), 'aviso' => $state['warning']]);
        self::process();
    }

    /** Procesa tandas de la cola durante MAX_SECONDS y, si queda, programa la siguiente. */
    public static function process()
    {
        if (get_transient(self::LOCK)) {
            return;
        }
        set_transient(self::LOCK, 1, 5 * MINUTE_IN_SECONDS);
        $start = time();
        $state = self::state();
        while ($state['queue'] && time() - $start < self::MAX_SECONDS) {
            $batch = array_splice($state['queue'], 0, self::BATCH);
            foreach (HSY_STOCK::sync($batch) as $r) {
                $key = !$r['ok'] ? 'errors' : (!empty($r['skipped']) ? 'skipped' : ($r['changed'] ? 'changed' : 'same'));
                $state['stats'][$key] = ($state['stats'][$key] ?? 0) + 1;
            }
            self::save($state); // si el proceso se corta, la cola sigue desde aquí
        }
        while (!$state['queue'] && $state['missing'] && time() - $start < self::MAX_SECONDS) {
            $batch = array_splice($state['missing'], 0, self::BATCH);
            foreach (HSY_STOCK::zero_missing($batch) as $r) {
                $state['stats']['missing'] = ($state['stats']['missing'] ?? 0) + ($r['changed'] ? 1 : 0);
            }
            self::save($state);
        }
        delete_transient(self::LOCK);
        if ($state['queue'] || $state['missing']) {
            if (!wp_next_scheduled(self::BATCH_HOOK)) {
                wp_schedule_single_event(time() + 30, self::BATCH_HOOK);
            }
            return;
        }
        $state['finished'] = time();
        self::save($state);
        HSY_LOG_SERVICE::add('stock_auto_fin', $state['stats']);
    }
}

HSY_HOOK_STOCK_AUTO::init();
