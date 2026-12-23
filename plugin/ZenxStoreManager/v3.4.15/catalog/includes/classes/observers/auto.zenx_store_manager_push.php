<?php
/**
 * zenX Store Manager push observer: new-order Web Push to Mobile phones.
 * Fires after checkout sends the order email (order complete), and runs
 * a throttled catch-up sweep on storefront pages for POS/API/manual
 * orders. Never breaks checkout or a page — all failures are swallowed.
 * @license GNU General Public License v2.0
 */
class zcObserverZenxStoreManagerPush extends base
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_CHECKOUT_PROCESS_AFTER_SEND_ORDER_EMAIL',
            'NOTIFY_HTML_HEAD_END',
        ]);
    }

    private function manager(): ?ZenxStoreManager
    {
        try {
            if (!class_exists('ZenxStoreManager', false)) {
                $file = dirname(__DIR__) . '/ZenxStoreManager.php';
                if (!file_exists($file)) return null;
                require_once $file;
            }
            return new ZenxStoreManager();
        } catch (Throwable $e) {
            return null;
        }
    }

    public function updateNotifyCheckoutProcessAfterSendOrderEmail(&$class, $eventID, $paramsArray = [])
    {
        try {
            global $insert_id;
            $orderId = isset($insert_id) ? (int)$insert_id
                : (int)($_SESSION['order_number_created'] ?? 0);
            if ($orderId <= 0) return;
            $manager = $this->manager();
            if ($manager !== null) $manager->pushOrder($orderId);
        } catch (Throwable $e) {
            // A notification must never break checkout.
        }
    }

    public function updateNotifyHtmlHeadEnd(&$class, $eventID, $paramsArray = [])
    {
        try {
            if (($_GET['main_page'] ?? '') === 'zenx_store_manager_api') return;
            $manager = $this->manager();
            if ($manager !== null) $manager->pushSweep();
        } catch (Throwable $e) {
        }
    }
}
