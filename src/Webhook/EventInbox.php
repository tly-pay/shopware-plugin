<?php declare(strict_types=1);

namespace TlyPay\Webhook;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use TlyPay\Connection\ClientRef;
use TlyPay\Connection\StoreView;
use TlyPay\Payment\PaymentIntentRepository;

/**
 * Stores a verified Event only after matching its frozen Sales Channel Payment.
 * TLY Pay sends every Store Event to every Store Endpoint, so `client_ref` and the local Payment
 * association decide ownership; an Event of another installation is acknowledged and not stored. An
 * Event of this installation with an unknown Payment first replays the creating intent of its
 * OrderTransaction, so a Payment whose creation response was lost is bound and then stored. An Event
 * of a known Payment is checked against its frozen OrderTransaction (TLY Store, order number, source
 * currency, amount and precision); one that permanently differs from it is stored once with the
 * `manual_review` outcome and `payment_association_mismatch` diagnostic and logged as an error, because
 * retrying it can never succeed; Messenger and Event recovery never process that outcome. An Event ID
 * already stored with other content keeps the stored Event, is logged as an error and acknowledged.
 */
final readonly class EventInbox
{
    public const ASSOCIATION_MISMATCH = 'payment_association_mismatch';

    public function __construct(private Connection $db, private PaymentIntentRepository $intents,
        private ClientRef $clientRef, private LoggerInterface $logger)
    {
    }

    /**
     * @param array<string, mixed> $event
     * @param callable(string, string): bool $recover Replays the creating intents of an order
     *   reference; true once one is bound to the Payment ID, throws while the outcome is unknown.
     * @return array<string, mixed>|null null when the Event does not belong to this Sales Channel, was
     *   stored for manual review, or reuses a stored Event ID with other content
     */
    public function receive(string $salesChannelId, StoreView $store, array $event, string $raw,
        callable $recover): ?array
    {
        if (!Uuid::isValid($salesChannelId) || $raw === '' || strlen($raw) > SignedEvent::MAX_BODY_BYTES
            || !is_string($event['event_id'] ?? null)
            || preg_match('/\Ae[a-z0-9]{20}v\z/D', $event['event_id']) !== 1) {
            throw new InvalidArgumentException('Invalid verified Webhook Event');
        }
        try {
            if (json_decode($raw, true, 16, JSON_THROW_ON_ERROR) !== $event) {
                throw new InvalidArgumentException('Verified Webhook body changed');
            }
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Verified Webhook body is invalid', 0, $e);
        }
        $data = $event['data'] ?? null;
        if (!is_array($data) || !is_string($data['payment_id'] ?? null)
            || preg_match('/\Ac[a-z0-9]{20}o\z/D', $data['payment_id']) !== 1
            || !is_int($data['status_version'] ?? null) || $data['status_version'] < 1) {
            throw new InvalidArgumentException('Invalid verified Webhook Payment');
        }
        $clientRef = $data['client_ref'] ?? null;
        $own = is_string($clientRef) && $clientRef === $this->clientRef->current();
        if (is_string($clientRef) && !$own) {
            return null;
        }
        $association = $this->association($salesChannelId, $data['payment_id']);
        if ($association === false && $own && is_string($data['order_ref'] ?? null)) {
            $recover($data['order_ref'], $data['payment_id']);
            // Another worker may have bound it between the first lookup and our replay.
            $association = $this->association($salesChannelId, $data['payment_id']);
        }
        if ($association === false) {
            if ($own) {
                $this->logger->info('TLY Pay Webhook Payment of this installation has no local Payment', [
                    'sales_channel_id' => $salesChannelId,
                    'payment_id' => $data['payment_id'],
                ]);
            }
            return null;
        }
        SignedEvent::payment($event);
        $saved = $this->intents->getByTransaction($association['tx_id'], $association['tx_version_id']);
        $source = $data['source_amount'];
        if ($saved === null || $saved['sales_channel_id'] !== $salesChannelId
            || $saved['payment_id'] !== $data['payment_id']) {
            throw new RuntimeException('Webhook Payment association is unavailable');
        }
        // The frozen intent decides, not the Store's current currency: a Store may change its pricing
        // currency, and its earlier Payments keep the currency they were created with.
        $matches = $saved['tly_store_id'] === $store->storeId
            && $data['order_ref'] === $saved['order_ref']
            && $source['currency'] === $saved['source_currency']
            && $source['amount_raw'] === $saved['source_amount']
            && $source['decimals'] === $saved['source_decimals'];

        $digest = hash('sha256', $raw);
        $now = gmdate('Y-m-d H:i:s');
        $inserted = false;
        try {
            $this->db->insert('tly_pay_event', [
                'id' => Uuid::fromHexToBytes(Uuid::randomHex()),
                'payment_assoc_id' => Uuid::fromHexToBytes($association['id']),
                'event_id' => $event['event_id'],
                'body_digest' => $digest,
                'signed_version' => $data['status_version'],
                'signed_status' => $data['status'],
                'retry_count' => 0,
                'created_at' => $now,
            ] + ($matches ? ['outcome' => 'pending'] : [
                'outcome' => 'manual_review', 'diag_code' => self::ASSOCIATION_MISMATCH, 'updated_at' => $now,
            ]));
            $inserted = true;
        } catch (UniqueConstraintViolationException) {
            // The Event ID winner must still match this exact signed body and Payment.
        }
        $received = $this->db->fetchAssociative('SELECT LOWER(HEX(`id`)) AS `id`, '
            . 'LOWER(HEX(`payment_assoc_id`)) AS `assoc_id`, '
            . '`event_id`, `body_digest`, `signed_status`, `signed_version`, `outcome` '
            . 'FROM `tly_pay_event` WHERE `event_id` = ?', [$event['event_id']]);
        if ($received === false || !Uuid::isValid($received['id']) || !in_array($received['outcome'], [
            'pending', 'processing', 'synchronized', 'manual_review', 'stale', 'failed',
        ], true)) {
            throw new RuntimeException('Webhook Event is unavailable');
        }
        if ($received['assoc_id'] !== $association['id'] || $received['body_digest'] !== $digest
            || $received['signed_status'] !== $data['status']
            || (int) $received['signed_version'] !== $data['status_version']) {
            // An Event ID reused with other content never matches on retry; the stored Event stays.
            $this->logger->error('TLY Pay Webhook Event ID was already stored with other content', [
                'sales_channel_id' => $salesChannelId,
                'event_id' => $event['event_id'],
                'payment_id' => $data['payment_id'],
            ]);
            return null;
        }
        if ($matches) {
            return $received;
        }
        if ($inserted) {
            $this->logger->error('TLY Pay Webhook Payment differs from its frozen OrderTransaction', [
                'sales_channel_id' => $salesChannelId,
                'event_id' => $event['event_id'],
                'payment_id' => $data['payment_id'],
            ]);
        }
        return null;
    }

    /** @return array{id: string, tx_id: string, tx_version_id: string}|false */
    private function association(string $salesChannelId, string $paymentId): array|false
    {
        return $this->db->fetchAssociative('SELECT LOWER(HEX(`id`)) AS `id`, '
            . 'LOWER(HEX(`order_transaction_id`)) AS `tx_id`, '
            . 'LOWER(HEX(`order_transaction_version_id`)) AS `tx_version_id` '
            . 'FROM `tly_pay_payment` WHERE `sales_channel_id` = ? AND `payment_id` = ?', [
                Uuid::fromHexToBytes($salesChannelId), $paymentId,
            ]);
    }
}
