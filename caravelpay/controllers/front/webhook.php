<?php
/**
 * POST webhooks from Caravel Pay. Authenticated by the HMAC signature over the raw request, so no
 * login or token applies. Answers JSON; any 2xx marks the event delivered, anything else is retried.
 *
 * @author    Caravel Pay
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class CaravelPayWebhookModuleFrontController extends ModuleFrontController
{
    /** @var CaravelPay */
    public $module;
    public $ssl = true;
    public $auth = false;
    public $guestAllowed = true;
    public $ajax = true;

    public function postProcess()
    {
        $body = (string) file_get_contents('php://input');
        $method = isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';
        $response = $this->module->service()->processor()->handle($body, $_SERVER, $method);
        if (!headers_sent()) {
            http_response_code($response->status);
            foreach (CaravelPay\Connector\WebhookResponse::headers() as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        echo $response->json();
        exit;
    }
}
