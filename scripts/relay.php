<?php

declare(strict_types=1);

/**
 * relay.php — локальный ретранслятор прокси без авторизации (механика — shared/WrfRelay.php).
 * Служебный скрипт: его запускает и останавливает fetch.php для способа chrome-proxy.
 *
 *   WRF_RELAY_UPSTREAM=https://user:pass@proxy-host:port php <skill-dir>/scripts/relay.php [--listen 127.0.0.1:0]
 *
 * Адрес upstream с учётными данными — только через env (аргументы видны в списке процессов).
 * stdout — одна строка JSON: {"ok":true,"listen":"127.0.0.1:PORT","pid":PID}; ошибки — в stderr. Код выхода 0/1.
 */
require_once dirname(__DIR__) . '/shared/WrfClient.php';
require_once dirname(__DIR__) . '/shared/WrfRelay.php';

exit(WrfRelay::main($argv));
