<?php
require_once dirname(__DIR__) . DS . 'lib' . DS . 'bootstrap.php';

/**
 * POST {blesta}/plugin/nomirax/webhook/index/: what NomiraX sends (reply, close, reopen). No Blesta
 * login: the request is authenticated by its HMAC signature with the plugin's NomiraX API key
 * (same pattern as Blesta's own webhooks plugin, whose public controller extends AppController).
 */
class Webhook extends AppController
{
    public function index()
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->outputAsJson(['ok' => false, 'error' => 'POST only']);
            return false;
        }
        $body = (string) file_get_contents('php://input');
        [$status, $answer] = (new \NomiraX\Blesta\Inbound())->handle(
            $body,
            (string) ($_SERVER['HTTP_X_NOMIRAX_TIMESTAMP'] ?? ''),
            (string) ($_SERVER['HTTP_X_NOMIRAX_SIGNATURE'] ?? ''),
            (string) ($_SERVER['HTTP_X_NOMIRAX_DELIVERY'] ?? '')
        );
        http_response_code($status);
        $this->outputAsJson($answer);
        return false;
    }
}
