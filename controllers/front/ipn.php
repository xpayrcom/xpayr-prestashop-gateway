<?php

class XpayrIpnModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        @ob_clean();

        if (!$this->module->active) {
            $this->respond(503, ['ok' => false, 'error' => 'module_inactive']);
            return;
        }

        $raw = file_get_contents('php://input');
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            $this->respond(400, ['ok' => false, 'error' => 'invalid_json']);
            return;
        }

        $secret = trim((string) Configuration::get('XPAYR_WEBHOOK_SECRET'));
        if ($secret === '') {
            // Fail closed: never accept an unsigned webhook.
            $this->respond(503, ['ok' => false, 'error' => 'webhook_secret_not_configured']);
            return;
        }
        require_once dirname(__FILE__) . '/../../classes/XpayrWebhookGuard.php';

        $headerSig = isset($_SERVER['HTTP_X_XPAYR_SIGNATURE']) ? (string) $_SERVER['HTTP_X_XPAYR_SIGNATURE'] : '';
        if (!XpayrWebhookGuard::verifySignature($raw, $headerSig, $secret)) {
            $this->module->debug('ipn: invalid signature');
            $this->respond(401, ['ok' => false, 'error' => 'invalid_signature']);
            return;
        }

        $eventData = XpayrWebhookGuard::parseEvent($raw);
        if ($eventData === null) {
            $this->respond(400, ['ok' => false, 'error' => 'invalid_json']);
            return;
        }

        $event = $eventData['type'];
        $orderId = (int) ($eventData['metadata']['prestashop_order_id'] ?? 0);
        if ($orderId <= 0 || $eventData['session_id'] === '') {
            $this->respond(400, ['ok' => false, 'error' => 'missing_order_id']);
            return;
        }
        if (!in_array($event, ['payment.completed', 'payment.failed', 'payment.expired'], true)) {
            $this->respond(200, ['ok' => true, 'ignored' => true]);
            return;
        }

        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            $this->respond(404, ['ok' => false, 'error' => 'order_not_found']);
            return;
        }

        // A valid signature is not enough: ask the XPayr API about this session and make sure
        // it belongs to this order, is live, and covers the order total.
        $apiSecret = trim((string) Configuration::get('XPAYR_SECRET_KEY'));
        $api = XpayrWebhookGuard::fetchSession((string) Configuration::get('XPAYR_API_BASE_URL'), $apiSecret, $eventData['session_id']);
        if (empty($api['ok'])) {
            $this->module->debug('ipn: XPayr API could not confirm session ' . $eventData['session_id']);
            $this->respond(503, ['ok' => false, 'error' => 'api_unavailable']);
            return;
        }

        $verdict = XpayrWebhookGuard::evaluate($eventData, $api, [
            'order_ref' => (string) $orderId,
            'ref_keys' => ['prestashop_order_id'],
            'order_total' => (float) $order->total_paid,
            'currency' => (string) Configuration::get('XPAYR_CURRENCY'),
            'secret_key' => $apiSecret,
            'stored_session' => '',
            'require_paid' => $event === 'payment.completed',
        ]);
        if (empty($verdict['ok'])) {
            $this->module->debug('ipn: rejected order=' . $orderId . ' reason=' . $verdict['reason']);
            $this->addPrivateMessage($order, 'XPayr webhook rejected: ' . $verdict['reason']);
            $this->respond(409, ['ok' => false, 'error' => 'rejected', 'reason' => $verdict['reason']]);
            return;
        }

        $pendingStatus = (int) Configuration::get('XPAYR_STATUS_PENDING');
        if ($pendingStatus <= 0) {
            $pendingStatus = (int) Configuration::get('PS_OS_PREPARATION');
        }
        $currentStatus = (int) $order->getCurrentState();
        $targetStatus = $this->resolveStatusFromEvent($event);

        if ($targetStatus > 0 && $currentStatus === $targetStatus) {
            $this->respond(200, ['ok' => true, 'already' => true]);
            return;
        }
        if ($currentStatus !== $pendingStatus) {
            // Paid, cancelled, shipped or refunded orders are never changed by a webhook.
            $this->respond(200, ['ok' => true, 'ignored' => 'order_not_awaiting_payment']);
            return;
        }

        if ($targetStatus > 0) {
            $history = new OrderHistory();
            $history->id_order = (int) $order->id;
            $history->changeIdOrderState($targetStatus, (int) $order->id);
            $history->add();
        }

        $note = 'XPayr webhook event=' . $event . ' session=' . $eventData['session_id'];
        if ($eventData['tx_hash'] !== '') {
            $note .= ' tx=' . preg_replace('/[^A-Za-z0-9]/', '', $eventData['tx_hash']);
        }
        $this->addPrivateMessage($order, $note);

        $this->respond(200, ['ok' => true]);
    }

    private function resolveStatusFromEvent($event)
    {
        if ($event === 'payment.completed') {
            $status = (int) Configuration::get('XPAYR_STATUS_PAID');
            if ($status <= 0) {
                $status = (int) Configuration::get('PS_OS_PAYMENT');
            }
            return $status;
        }

        if ($event === 'payment.failed') {
            return (int) Configuration::get('PS_OS_ERROR');
        }

        if ($event === 'payment.expired') {
            return (int) Configuration::get('PS_OS_CANCELED');
        }

        return 0;
    }

    private function addPrivateMessage(Order $order, $message)
    {
        $msg = new Message();
        $msg->id_order = (int) $order->id;
        $msg->private = 1;
        $msg->message = pSQL($message, true);
        $msg->add();
    }

    private function respond($status, array $payload)
    {
        http_response_code((int) $status);
        header('Content-Type: application/json');
        echo json_encode($payload);
        exit;
    }
}
