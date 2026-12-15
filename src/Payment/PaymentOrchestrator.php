<?php

declare(strict_types=1);

namespace HektaPay\Payment;

use HektaPay\Drivers\PesapalDriver;
use HektaPay\GooglePlay\GooglePlayFactory;
use HektaPay\GooglePlay\GooglePlayService;
use HektaPay\GooglePlay\InvoiceLifecycle;
use HektaPay\GooglePlay\PlayProductCatalog;
use HektaPay\Services\WebhookDispatcher;
use PDO;
use PDOException;
use RuntimeException;

final class PaymentOrchestrator implements InvoiceLifecycle
{
    private ?GooglePlayService $googlePlay = null;
    private $driverFactory;

    public function __construct(private PDO $db, private WebhookDispatcher $webhooks, ?callable $driverFactory = null)
    {
        $this->driverFactory = $driverFactory;
    }

    public function useGooglePlay(GooglePlayService $googlePlay): void
    {
        $this->googlePlay = $googlePlay;
    }

    public function googlePlay(): GooglePlayService
    {
        if ($this->googlePlay === null) {
            $this->googlePlay = GooglePlayFactory::service($this->db, $this);
        }
        return $this->googlePlay;
    }

    public function initialize(string $appId, array $data, ?string $idempotencyKey = null): array
    {
        $tenantId = trim((string) ($data['tenant_id'] ?? ''));
        $amount = (float) ($data['amount'] ?? 0);
        $currency = strtoupper(trim((string) ($data['currency'] ?? 'USD')));
        $gateway = strtolower(trim((string) ($data['gateway'] ?? 'pesapal')));
        $idempotencyKey = $this->normalizeIdempotencyKey($idempotencyKey);
        $environment = $this->normalizeEnvironment(
            (string) ($data['environment'] ?? getenv('APP_ENV') ?: 'test')
        );
        $this->assertGatewayAllowed($appId, $gateway);
        if ($gateway === 'google_play') {
            if ($idempotencyKey !== null) {
                throw new InvalidIdempotencyKeyException('Idempotency-Key is supported for Pesapal invoice initialization only.');
            }
            return $this->initializeGooglePlay($appId, $tenantId, $environment, $data);
        }
        if ($tenantId === '' || $amount <= 0 || !preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new RuntimeException('tenant_id, a positive amount, and a valid currency are required.');
        }
        if ($gateway !== 'pesapal') {
            throw new RuntimeException('Unsupported gateway: ' . $gateway);
        }

        $invoiceId = self::uuid();
        $metadata = isset($data['metadata']) ? json_encode($data['metadata'], JSON_THROW_ON_ERROR) : null;
        $invoiceType = $data['invoice_type'] ?? 'subscription';
        $billingPeriod = $data['billing_period'] ?? null;
        $subscriptionTermMonths = (int) ($data['subscription_term_months'] ?? 1);
        $dueDate = $data['due_date'] ?? null;
        $callbackUrl = $this->callbackUrl($environment, $data);
        $fingerprint = $idempotencyKey !== null
            ? $this->requestFingerprint($appId, $tenantId, $amount, $currency, $gateway, $environment, $data, $callbackUrl)
            : null;

        if ($idempotencyKey !== null) {
            $existing = $this->findInvoiceByIdempotencyKey($appId, $idempotencyKey);
            if ($existing !== null) {
                return $this->idempotentReplay($existing, $fingerprint);
            }
            try {
                $this->db->prepare('INSERT INTO hekta_invoices (id, app_id, tenant_id, amount, currency, status, gateway, environment, metadata, idempotency_key_hash, request_fingerprint, gateway_submission_status, invoice_type, billing_period, subscription_term_months, due_date) VALUES (?, ?, ?, ?, ?, "pending", ?, ?, ?, ?, ?, "submitting", ?, ?, ?, ?)')->execute([
                    $invoiceId,
                    $appId,
                    $tenantId,
                    $amount,
                    $currency,
                    $gateway,
                    $environment,
                    $metadata,
                    hash('sha256', $idempotencyKey),
                    $fingerprint,
                    $invoiceType,
                    $billingPeriod,
                    $subscriptionTermMonths,
                    $dueDate,
                ]);
            } catch (PDOException $error) {
                $existing = $this->findInvoiceByIdempotencyKey($appId, $idempotencyKey);
                if ($existing === null) {
                    throw $error;
                }
                return $this->idempotentReplay($existing, $fingerprint);
            }
        } else {
            $stmt = $this->db->prepare('INSERT INTO hekta_invoices (id, app_id, tenant_id, amount, currency, status, gateway, environment, metadata, invoice_type, billing_period, subscription_term_months, due_date) VALUES (?, ?, ?, ?, ?, "pending", ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$invoiceId, $appId, $tenantId, $amount, $currency, $gateway, $environment, $metadata, $invoiceType, $billingPeriod, $subscriptionTermMonths, $dueDate]);
        }

        $driver = $this->driver($gateway, $environment);
        try {
            $order = $driver->createOrder([
                'invoice_id' => $invoiceId,
                'amount' => $amount,
                'currency' => $currency,
                'description' => (string) ($data['description'] ?? 'Hekta payment'),
                'callback_url' => $callbackUrl,
                'customer_email' => $data['customer']['email'] ?? null,
                'billing_address' => $data['billing_address'] ?? null,
            ]);
            $this->db->prepare('UPDATE hekta_invoices SET status = "initiated", gateway_order_id = ?, payment_url = ?, gateway_submission_status = CASE WHEN idempotency_key_hash IS NULL THEN gateway_submission_status ELSE "submitted" END WHERE id = ?')->execute([$order['gateway_order_id'], $order['payment_url'], $invoiceId]);
        } catch (\Throwable $error) {
            if ($idempotencyKey !== null) {
                $this->db->prepare('UPDATE hekta_invoices SET gateway_submission_status = "unknown" WHERE id = ? AND status = "pending"')->execute([$invoiceId]);
            } else {
                $this->db->prepare('UPDATE hekta_invoices SET status = "failed" WHERE id = ?')->execute([$invoiceId]);
            }
            throw $error;
        }

        $createdInvoice = $this->findInvoice($appId, $invoiceId);
        $result = [
            'success' => true,
            'invoice' => $createdInvoice,
            'payment' => ['url' => $order['payment_url'], 'order_tracking_id' => $order['gateway_order_id']],
        ];
        if ($idempotencyKey !== null && $createdInvoice !== null) {
            $result['invoice'] = $this->publicIdempotentInvoice($createdInvoice);
            $result['idempotent_replay'] = false;
            $result['initiation_status'] = $this->initiationStatus($createdInvoice);
        }
        return $result;
    }

    public function lookupByReference(string $appId, string $reference): array
    {
        $reference = $this->normalizeIdempotencyKey($reference);
        if ($reference === null) {
            throw new InvalidIdempotencyKeyException('A valid invoice reference is required.');
        }
        $invoice = $this->findInvoiceByIdempotencyKey($appId, $reference);
        if ($invoice === null) {
            throw new InvoiceLookupNotFoundException('Invoice reference not found.');
        }
        return [
            'success' => true,
            'invoice' => $this->publicIdempotentInvoice($invoice),
            'payment' => [
                'url' => $invoice['payment_url'] ?? null,
                'order_tracking_id' => $invoice['gateway_order_id'] ?? null,
            ],
            'initiation_status' => $this->initiationStatus($invoice),
        ];
    }

    public function status(string $appId, string $invoiceId): array
    {
        $invoice = $this->findInvoice($appId, $invoiceId);
        if (!$invoice) {
            throw new RuntimeException('Invoice not found.');
        }
        if ($invoice['status'] === 'initiated' && !empty($invoice['gateway_order_id']) && $invoice['gateway'] !== 'google_play') {
            $driver = $this->driver($invoice['gateway'], (string) $invoice['environment']);
            $gatewayStatus = $driver->checkStatus($invoice['gateway_order_id']);
            $mapped = $this->mapStatusForInvoice($invoice, $driver, $gatewayStatus);
            if ($mapped !== 'pending') {
                $this->completeStatus($invoice, $mapped, $gatewayStatus);
                $invoice = $this->findInvoice($appId, $invoiceId);
            }
        }
        return ['success' => true, 'invoice' => $invoice];
    }

    public function listInvoices(string $appId, string $tenantId, ?string $status = null, int $limit = 50, int $offset = 0): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $countSql = 'SELECT COUNT(*) FROM hekta_invoices WHERE app_id = ? AND tenant_id = ?';
        $countParams = [$appId, $tenantId];
        if ($status !== null && $status !== '') {
            $countSql .= ' AND status = ?';
            $countParams[] = $status;
        }
        $countStmt = $this->db->prepare($countSql);
        $countStmt->execute($countParams);
        $total = (int) $countStmt->fetchColumn();

        $sql = 'SELECT * FROM hekta_invoices WHERE app_id = ? AND tenant_id = ?';
        $params = [$appId, $tenantId];
        if ($status !== null && $status !== '') {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY created_at DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return [
            'success' => true,
            'invoices' => $stmt->fetchAll(),
            'total' => $total,
            'has_more' => $offset + $limit < $total,
        ];
    }

    public function processIpn(string $gateway, array $data): array
    {
        $orderId = trim((string) ($data['OrderTrackingId'] ?? $data['order_tracking_id'] ?? ''));
        if ($orderId === '') {
            throw new RuntimeException('OrderTrackingId is required.');
        }
        $stmt = $this->db->prepare('SELECT * FROM hekta_invoices WHERE gateway = ? AND gateway_order_id = ? LIMIT 1');
        $stmt->execute([$gateway, $orderId]);
        $invoice = $stmt->fetch();
        if (!$invoice) {
            throw new RuntimeException('Invoice not found for gateway order.');
        }
        $driver = $this->driver($gateway, (string) $invoice['environment']);
        $gatewayStatus = $driver->checkStatus($orderId);
        $status = $this->mapStatusForInvoice($invoice, $driver, $gatewayStatus);
        $this->completeStatus($invoice, $status, $gatewayStatus);
        return ['success' => true, 'status' => $status];
    }

    public function listTransactions(string $appId, string $tenantId, int $limit = 50, int $offset = 0): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $countStmt = $this->db->prepare('SELECT COUNT(*) FROM hekta_transactions WHERE app_id = ? AND tenant_id = ?');
        $countStmt->execute([$appId, $tenantId]);
        $total = (int) $countStmt->fetchColumn();
        $stmt = $this->db->prepare('SELECT * FROM hekta_transactions WHERE app_id = ? AND tenant_id = ? ORDER BY created_at DESC LIMIT ' . $limit . ' OFFSET ' . $offset);
        $stmt->execute([$appId, $tenantId]);
        return [
            'success' => true,
            'transactions' => $stmt->fetchAll(),
            'total' => $total,
            'has_more' => $offset + $limit < $total,
        ];
    }

    public function reconcileWalletPayments(int $limit = 100, bool $apply = false): array
    {
        $limit = max(1, min(500, $limit));
        $stmt = $this->db->query(
            'SELECT * FROM hekta_invoices '
                . 'WHERE app_id = "hekta_wallet_topups" AND gateway = "pesapal" AND status = "completed" '
                . 'AND JSON_UNQUOTE(JSON_EXTRACT(metadata, "$.purpose")) = "wallet_topup" '
                . 'AND completed_at >= DATE_SUB(NOW(), INTERVAL 90 DAY) '
                . 'ORDER BY completed_at ASC LIMIT ' . $limit
        );
        $report = ['checked' => 0, 'refund_candidates' => 0, 'refunds_applied' => 0, 'items' => []];
        while ($invoice = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $report['checked']++;
            $driver = $this->driver('pesapal', (string) $invoice['environment']);
            $gatewayStatus = $driver->checkStatus((string) $invoice['gateway_order_id']);
            $mappedStatus = $this->mapStatusForInvoice($invoice, $driver, $gatewayStatus);
            if ($mappedStatus !== 'refunded') {
                continue;
            }
            $report['refund_candidates']++;
            $applied = false;
            if ($apply) {
                $this->completeStatus($invoice, 'refunded', $gatewayStatus);
                $fresh = $this->findInvoice((string) $invoice['app_id'], (string) $invoice['id']);
                $applied = $fresh !== null && $fresh['status'] === 'refunded';
                if ($applied) {
                    $report['refunds_applied']++;
                }
            }
            $report['items'][] = [
                'invoice_id' => $invoice['id'],
                'app_id' => $invoice['app_id'],
                'provider_status' => (string) $gatewayStatus['status'],
                'applied' => $applied,
            ];
        }
        return $report;
    }

    public function initializeExisting(string $appId, string $invoiceId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM hekta_invoices WHERE app_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$appId, $invoiceId]);
        $invoice = $stmt->fetch();
        if (!$invoice) {
            throw new RuntimeException('Invoice not found.');
        }
        if (!in_array($invoice['status'], ['pending', 'initiated'], true)) {
            throw new RuntimeException('Only pending or initiated invoices can be paid.');
        }
        if ($invoice['gateway'] === 'google_play') {
            throw new RuntimeException('Google Play invoices are paid inside the Google Play purchase flow.');
        }
        $driver = $this->driver($invoice['gateway'], (string) $invoice['environment']);
        $prefix = (string) $invoice['environment'] === 'prod' ? 'PROD' : 'TEST';
        $order = $driver->createOrder([
            'invoice_id' => $invoice['id'],
            'amount' => (float) $invoice['amount'],
            'currency' => $invoice['currency'],
            'description' => 'Invoice payment',
            'callback_url' => getenv('PESAPAL_CALLBACK_URL_' . $prefix) ?: getenv('PESAPAL_CALLBACK_URL') ?: 'https://pay.sebuleni.com/payment-callback',
            'customer_email' => null,
            'billing_address' => null,
        ]);
        $this->db->prepare('UPDATE hekta_invoices SET status = "initiated", gateway_order_id = ?, payment_url = ? WHERE id = ?')->execute([$order['gateway_order_id'], $order['payment_url'], $invoice['id']]);
        return [
            'success' => true,
            'invoice' => $this->findInvoice($appId, $invoice['id']),
            'payment' => ['url' => $order['payment_url'], 'order_tracking_id' => $order['gateway_order_id']],
        ];
    }

    public function cancelInvoice(string $appId, string $invoiceId): array
    {
        $stmt = $this->db->prepare('UPDATE hekta_invoices SET status = "cancelled" WHERE app_id = ? AND id = ? AND status IN ("pending", "initiated")');
        $stmt->execute([$appId, $invoiceId]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('Invoice not found or cannot be cancelled.');
        }
        return ['success' => true, 'invoice' => $this->findInvoice($appId, $invoiceId)];
    }

    private function completeStatus(array $invoice, string $status, array $gatewayStatus): ?array
    {
        if ($status === 'refunded' && $invoice['status'] !== 'completed') {
            $status = 'cancelled';
        }
        $isRefund = $status === 'refunded' && $invoice['status'] === 'completed';
        if ($invoice['status'] === $status
            || (!$isRefund && in_array($invoice['status'], ['completed', 'failed', 'cancelled', 'refunded'], true))) {
            return null;
        }
        $this->db->beginTransaction();
        try {
            if ($isRefund) {
                $update = $this->db->prepare('UPDATE hekta_invoices SET status = "refunded", refunded_at = NOW(), payment_method = COALESCE(?, payment_method) WHERE id = ? AND status = "completed"');
                $update->execute([$gatewayStatus['payment_method'] ?? null, $invoice['id']]);
            } else {
                $update = $this->db->prepare('UPDATE hekta_invoices SET status = ?, payment_method = ?, completed_at = CASE WHEN ? = "completed" THEN NOW() ELSE completed_at END WHERE id = ? AND status NOT IN ("completed", "failed", "cancelled", "refunded")');
                $update->execute([$status, $gatewayStatus['payment_method'] ?? null, $status, $invoice['id']]);
            }
            $changed = $update->rowCount() > 0;
            if (!$changed) {
                $this->db->commit();
                return null;
            }
            if ($status === 'completed') {
                $this->db->prepare('INSERT IGNORE INTO hekta_transactions (id, invoice_id, app_id, tenant_id, amount, currency, gateway, gateway_transaction_id, payment_method, metadata, transaction_data) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([self::uuid(), $invoice['id'], $invoice['app_id'], $invoice['tenant_id'], $invoice['amount'], $invoice['currency'], $invoice['gateway'], $gatewayStatus['transaction_id'] ?? $invoice['gateway_order_id'], $gatewayStatus['payment_method'] ?? 'unknown', $invoice['metadata'], json_encode($gatewayStatus['raw'] ?? $gatewayStatus)]);
            }
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        if ($status === 'completed' || $status === 'failed' || $status === 'cancelled' || $status === 'refunded') {
            return $this->dispatchInvoiceEvent($invoice, 'payment.' . $status, $gatewayStatus);
        }
        return null;
    }

    public function dispatchInvoiceEvent(array $invoice, string $event, ?array $gatewayStatus = null): ?array
    {
        $credential = $this->credential($invoice['app_id']);
        $fresh = $this->findInvoice($invoice['app_id'], $invoice['id']);
        if ($fresh && $credential && !empty($credential['webhook_url']) && !empty($credential['webhook_secret'])) {
            return $this->webhooks->dispatch($fresh, $credential, $event, $gatewayStatus);
        }
        return null;
    }

    public function completeExternalInvoice(array $invoice, array $gatewayStatus): ?array
    {
        $orderId = (string) ($gatewayStatus['transaction_id'] ?? '');
        if ($orderId !== '') {
            $this->db->prepare('UPDATE hekta_invoices SET gateway_order_id = ? WHERE id = ? AND gateway_order_id IS NULL')->execute([$orderId, $invoice['id']]);
            $invoice = $this->findInvoice($invoice['app_id'], $invoice['id']) ?? $invoice;
        }
        return $this->completeStatus($invoice, 'completed', $gatewayStatus);
    }

    public function refundExternalInvoice(array $invoice): ?array
    {
        $stmt = $this->db->prepare('UPDATE hekta_invoices SET status = "refunded", refunded_at = NOW() WHERE id = ? AND status = "completed"');
        $stmt->execute([$invoice['id']]);
        if ($stmt->rowCount() === 0) {
            return null;
        }
        return $this->dispatchInvoiceEvent($invoice, 'payment.refunded');
    }

    public function verifyGooglePlayPurchase(string $appId, string $invoiceId, array $input): array
    {
        $invoice = $this->findInvoice($appId, $invoiceId);
        if (!$invoice) {
            throw new RuntimeException('Invoice not found.');
        }
        $result = $this->googlePlay()->verifyPurchase($invoice, (string) ($input['purchase_token'] ?? ''), (string) ($input['product_id'] ?? ''));
        $result['invoice'] = $this->findInvoice($appId, $invoiceId);
        return $result;
    }

    private function assertGatewayAllowed(string $appId, string $gateway): void
    {
        $credential = $this->credential($appId);
        $allowed = $credential && !empty($credential['allowed_gateways']) ? json_decode((string) $credential['allowed_gateways'], true) : null;
        if (!is_array($allowed)) {
            $allowed = ['pesapal'];
        }
        if (!in_array($gateway, $allowed, true)) {
            throw new RuntimeException('Gateway is not enabled for this app: ' . $gateway);
        }
    }

    private function initializeGooglePlay(string $appId, string $tenantId, string $environment, array $data): array
    {
        if ($tenantId === '') {
            throw new RuntimeException('tenant_id is required.');
        }
        $invoiceType = (string) ($data['invoice_type'] ?? 'upgrade');
        if (!in_array($invoiceType, ['subscription', 'upgrade', 'renewal'], true)) {
            throw new RuntimeException('invoice_type must be subscription, upgrade, or renewal.');
        }
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $productId = trim((string) ($metadata['product_id'] ?? ''));
        if ($productId === '') {
            throw new RuntimeException('metadata.product_id is required for Google Play payments.');
        }
        $product = (new PlayProductCatalog($this->db))->find($appId, $productId);
        if (!$product) {
            throw new RuntimeException('Unknown Google Play product.');
        }
        // The catalog, not the client, decides what a product grants.
        $metadata['product_id'] = $productId;
        $metadata['plan_id'] = (string) $product['plan_id'];
        if (isset($metadata['business_data']) && is_array($metadata['business_data'])) {
            $metadata['business_data']['plan_type'] = (string) $product['plan_id'];
            $metadata['business_data']['subscription_term_months'] = (int) $product['term_months'];
        }
        $metadata['invoice_type'] = $invoiceType;

        $invoiceId = self::uuid();
        $this->db->prepare('INSERT INTO hekta_invoices (id, app_id, tenant_id, amount, currency, status, gateway, environment, metadata, invoice_type, billing_period, subscription_term_months) VALUES (?, ?, ?, ?, ?, "initiated", "google_play", ?, ?, ?, ?, ?)')->execute([
            $invoiceId,
            $appId,
            $tenantId,
            $product['amount'],
            $product['currency'],
            $environment,
            json_encode($metadata, JSON_THROW_ON_ERROR),
            $invoiceType,
            $product['billing_period'],
            (int) $product['term_months'],
        ]);

        return [
            'success' => true,
            'invoice' => $this->findInvoice($appId, $invoiceId),
            'payment' => ['url' => null, 'order_tracking_id' => null, 'product_id' => $productId],
        ];
    }

    private function driver(string $gateway, string $environment): PaymentDriverInterface
    {
        if ($this->driverFactory !== null) {
            $driver = ($this->driverFactory)($gateway, $environment);
            if (!$driver instanceof PaymentDriverInterface) {
                throw new RuntimeException('The payment driver factory returned an invalid driver.');
            }
            return $driver;
        }
        if ($gateway !== 'pesapal') {
            throw new RuntimeException('Unsupported gateway: ' . $gateway);
        }
        $environment = $this->normalizeEnvironment($environment);
        $prefix = $environment === 'prod' ? 'PROD' : 'TEST';
        $consumerKey = getenv('PESAPAL_CONSUMER_KEY_' . $prefix) ?: getenv('PESAPAL_CONSUMER_KEY') ?: '';
        $consumerSecret = getenv('PESAPAL_CONSUMER_SECRET_' . $prefix) ?: getenv('PESAPAL_CONSUMER_SECRET') ?: '';
        $baseUrl = $this->normalizePesapalBaseUrl(getenv('PESAPAL_BASE_URL_' . $prefix) ?: ($prefix === 'PROD' ? 'https://pay.pesapal.com/v3' : 'https://cybqa.pesapal.com/pesapalv3/api/'));
        $ipnId = getenv('PESAPAL_IPN_ID_' . $prefix) ?: '';

        return new PesapalDriver($baseUrl, $consumerKey, $consumerSecret, $ipnId);
    }

    private function mapStatusForInvoice(array $invoice, PaymentDriverInterface $driver, array $gatewayStatus): string
    {
        $providerStatus = strtoupper(trim((string) ($gatewayStatus['status'] ?? '')));
        if ($invoice['app_id'] === 'hekta_wallet_topups'
            && $invoice['gateway'] === 'pesapal'
            && $invoice['status'] === 'completed'
            && $this->isWalletTopup($invoice)
            && in_array($providerStatus, ['REVERSED', 'REFUNDED'], true)) {
            return 'refunded';
        }
        return $driver->mapStatus($providerStatus);
    }

    private function isWalletTopup(array $invoice): bool
    {
        $metadata = $invoice['metadata'] ?? null;
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }
        return is_array($metadata) && ($metadata['purpose'] ?? null) === 'wallet_topup';
    }

    private function normalizeEnvironment(string $environment): string
    {
        return match (strtolower(trim($environment))) {
            'test', 'testing', 'sandbox' => 'test',
            'prod', 'production', 'live' => 'prod',
            default => throw new RuntimeException('Payment environment must be test or prod.'),
        };
    }

    private function normalizePesapalBaseUrl(string $baseUrl): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/') . '/';
        if (!preg_match('#/api/$#i', $baseUrl)) {
            $baseUrl .= 'api/';
        }
        return $baseUrl;
    }

    public function credential(string $appId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM hekta_app_credentials WHERE app_id = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$appId]);
        $credential = $stmt->fetch();
        return $credential ?: null;
    }

    public function callbackDetails(?string $orderTrackingId, ?string $merchantReference): ?array
    {
        $orderTrackingId = trim((string) $orderTrackingId);
        $merchantReference = trim((string) $merchantReference);
        if ($orderTrackingId === '' && $merchantReference === '') {
            return null;
        }

        $stmt = $this->db->prepare(
            'SELECT i.*, c.app_name FROM hekta_invoices i '
                . 'JOIN hekta_app_credentials c ON c.app_id = i.app_id '
                . 'WHERE (i.gateway_order_id = ? OR i.id = ?) LIMIT 1'
        );
        $stmt->execute([$orderTrackingId, $merchantReference]);
        $invoice = $stmt->fetch();
        if (!$invoice) {
            return null;
        }

        $metadata = is_string($invoice['metadata'])
            ? (json_decode($invoice['metadata'], true) ?: [])
            : (is_array($invoice['metadata']) ? $invoice['metadata'] : []);
        return [
            'invoice' => $invoice,
            'app_name' => (string) $invoice['app_name'],
            'return_url' => is_string($metadata['app_return_url'] ?? null)
                ? $metadata['app_return_url']
                : null,
        ];
    }

    public function findInvoice(string $appId, string $invoiceId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM hekta_invoices WHERE app_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$appId, $invoiceId]);
        $invoice = $stmt->fetch();
        return $invoice ?: null;
    }

    private function findInvoiceByIdempotencyKey(string $appId, string $idempotencyKey): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM hekta_invoices WHERE app_id = ? AND idempotency_key_hash = ? LIMIT 1');
        $stmt->execute([$appId, hash('sha256', $idempotencyKey)]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        return $invoice ?: null;
    }

    private function idempotentReplay(array $invoice, string $fingerprint): array
    {
        $storedFingerprint = (string) ($invoice['request_fingerprint'] ?? '');
        if ($storedFingerprint === '' || !hash_equals($storedFingerprint, $fingerprint)) {
            throw new IdempotencyConflictException('Idempotency-Key was already used with a different invoice request.');
        }
        return [
            'success' => true,
            'invoice' => $this->publicIdempotentInvoice($invoice),
            'payment' => [
                'url' => $invoice['payment_url'] ?? null,
                'order_tracking_id' => $invoice['gateway_order_id'] ?? null,
            ],
            'idempotent_replay' => true,
            'initiation_status' => $this->initiationStatus($invoice),
        ];
    }

    private function initiationStatus(array $invoice): ?string
    {
        return match ($invoice['gateway_submission_status'] ?? null) {
            'submitting', 'unknown' => 'unknown',
            'submitted' => 'submitted',
            default => null,
        };
    }

    private function publicIdempotentInvoice(array $invoice): array
    {
        unset($invoice['idempotency_key_hash'], $invoice['request_fingerprint'], $invoice['gateway_submission_status']);
        return $invoice;
    }

    private function normalizeIdempotencyKey(?string $key): ?string
    {
        if ($key === null) {
            return null;
        }
        $key = trim($key);
        if ($key === '' || strlen($key) > 128 || preg_match('/^[A-Za-z0-9._:-]+$/D', $key) !== 1) {
            throw new InvalidIdempotencyKeyException('Idempotency-Key must be 1-128 characters using letters, numbers, dot, underscore, colon, or hyphen.');
        }
        return $key;
    }

    private function requestFingerprint(
        string $appId,
        string $tenantId,
        float $amount,
        string $currency,
        string $gateway,
        string $environment,
        array $data,
        string $callbackUrl
    ): string {
        $request = [
            'app_id' => $appId,
            'tenant_id' => $tenantId,
            'amount' => number_format($amount, 4, '.', ''),
            'currency' => $currency,
            'gateway' => $gateway,
            'environment' => $environment,
            'description' => (string) ($data['description'] ?? 'Hekta payment'),
            'callback_url' => $callbackUrl,
            'customer_email' => $data['customer']['email'] ?? null,
            'billing_address' => $data['billing_address'] ?? null,
            'invoice_type' => $data['invoice_type'] ?? 'subscription',
            'billing_period' => $data['billing_period'] ?? null,
            'subscription_term_months' => (int) ($data['subscription_term_months'] ?? 1),
            'due_date' => $data['due_date'] ?? null,
            'metadata' => $data['metadata'] ?? null,
        ];
        $canonical = $this->canonicalize($request);
        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }
        if ($value !== [] && array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value);
        }
        return $value;
    }

    private function callbackUrl(string $environment, array $data): string
    {
        $prefix = $environment === 'prod' ? 'PROD' : 'TEST';
        return (string) ($data['callback_url']
            ?? getenv('PESAPAL_CALLBACK_URL_' . $prefix)
            ?: getenv('PESAPAL_CALLBACK_URL')
            ?: 'https://pay.sebuleni.com/payment-callback');
    }

    private static function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
