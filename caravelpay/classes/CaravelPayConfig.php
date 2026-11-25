<?php
/**
 * Connector settings in PrestaShop's Configuration table (global, not per shop), as
 * CARAVELPAY_<KEY>. The secret is stored like other module credentials and never shown or logged.
 *
 * @author    Caravel Pay
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class CaravelPayConfig implements CaravelPay\Connector\KeyValue
{
    /**
     * @param string $key Connector key.
     * @return string
     */
    public static function name($key)
    {
        return 'CARAVELPAY_' . strtoupper(preg_replace('/[^a-z0-9_]/i', '_', (string) $key));
    }

    public function get($key, $default = '')
    {
        $value = Configuration::getGlobalValue(self::name($key));
        return is_string($value) && $value !== '' ? $value : $default;
    }

    public function set($key, $value, $secret = false)
    {
        Configuration::updateGlobalValue(self::name($key), (string) $value);
    }

    public function delete($key)
    {
        Configuration::deleteByName(self::name($key));
    }
}
