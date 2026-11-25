<?php
/**
 * Connector log lines in Advanced Parameters › Logs (object type "CaravelPay").
 *
 * @author    Caravel Pay
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class CaravelPayLogger implements CaravelPay\Connector\Logger
{
    public function info($message)
    {
        $this->add($message, 1);
    }

    public function warning($message)
    {
        $this->add($message, 2);
    }

    public function error($message)
    {
        $this->add($message, 3);
    }

    /**
     * @param string $message  Line.
     * @param int    $severity 1 info, 2 warning, 3 error.
     */
    private function add($message, $severity)
    {
        if (class_exists('PrestaShopLogger')) {
            PrestaShopLogger::addLog('Caravel Pay: ' . substr((string) $message, 0, 900), $severity, null, 'CaravelPay', 0, true);
        }
    }
}
