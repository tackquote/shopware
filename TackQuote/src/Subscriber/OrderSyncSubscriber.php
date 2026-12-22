<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Subscriber;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use TackQuote\TackQuote\Service\TackQuoteApiClient;

/**
 * Pushes Shopware orders to TackQuote (0.6.0): `POST /integrations/shopware/order-sync`.
 *
 * Two moments, both from Shopware's own events (developer.shopware.com, read 2026-12-23):
 *   - `CheckoutOrderPlacedEvent` (Shopware\Core\Checkout\Cart\Event), dispatched once an
 *     order is written at checkout;
 *   - `state_enter.order_transaction.state.paid`, the flow event Shopware dispatches when
 *     an order's payment enters the `paid` state (its payload names the order).
 *
 * The handlers take `object` and read the order id through `getOrderId()` / `getOrder()`,
 * because the concrete class of the state event has moved between 6.5 and 6.7. UNVERIFIED
 * against a live 6.5 install: that the paid flow event carries `getOrderId()` there (it
 * does on 6.6/6.7 per the trigger-event reference). An event without it is skipped, never
 * guessed.
 *
 * Off unless an API key is configured AND "Send orders to TackQuote" is on. A push never
 * throws: a TackQuote outage must not break a checkout or a payment change. The order is
 * re-read with the associations this needs, rather than trusting what the event loaded.
 *
 * The status sent is the technical name of the order's newest TRANSACTION state (open,
 * authorized, paid, paid_partially, ...): TackQuote settles a quote only on `paid`.
 *
 * NEEDS-OWNER: not yet run against a live Shopware 6 store.
 */
class OrderSyncSubscriber implements EventSubscriberInterface
{
    public const CHECKOUT_ORDER_PLACED = 'Shopware\\Core\\Checkout\\Cart\\Event\\CheckoutOrderPlacedEvent';
    public const TRANSACTION_PAID = 'state_enter.order_transaction.state.paid';

    public function __construct(
        private readonly TackQuoteApiClient $apiClient,
        private readonly SystemConfigService $systemConfig,
        private readonly EntityRepository $orderRepository,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            self::CHECKOUT_ORDER_PLACED => 'onOrderEvent',
            self::TRANSACTION_PAID => 'onOrderEvent',
        ];
    }

    public function onOrderEvent(object $event): void
    {
        try {
            $orderId = $this->orderIdOf($event);
            $context = method_exists($event, 'getContext') ? $event->getContext() : null;
            if ($orderId === null || !$context instanceof Context) {
                return;
            }
            $order = $this->loadOrder($orderId, $context);
            if ($order === null) {
                return;
            }
            $salesChannelId = $order->getSalesChannelId();
            if (!$this->enabled($salesChannelId)) {
                return;
            }
            $result = $this->apiClient->pushOrder($this->payload($order), $salesChannelId);
            if (!$result['ok']) {
                $this->logger?->warning('TackQuote order push failed', [
                    'orderNumber' => $order->getOrderNumber(),
                    'status' => $result['status'],
                    'error' => $result['error'] ?? null,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger?->error('TackQuote order push error', ['exception' => $e->getMessage()]);
        }
    }

    public function enabled(?string $salesChannelId): bool
    {
        if ($this->apiClient->getApiKey($salesChannelId) === null) {
            return false;
        }

        return (bool) ($this->systemConfig->get('TackQuote.config.syncOrders', $salesChannelId) ?? true);
    }

    /**
     * The storefront-plugin order-sync body TackQuote reads.
     *
     * @return array<string, mixed>
     */
    public function payload(OrderEntity $order): array
    {
        $body = [
            'externalOrderId' => $order->getId(),
            'orderNumber' => (string) $order->getOrderNumber(),
            'total' => max(0.0, (float) $order->getAmountTotal()),
            'source' => 'shopware_plugin',
        ];
        $state = $this->transactionState($order);
        if ($state !== null) {
            $body['status'] = $state;
        }
        $currency = $order->getCurrency()?->getIsoCode();
        if (\is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) === 1) {
            $body['currency'] = $currency;
        }
        $customer = $order->getOrderCustomer();
        if ($customer !== null) {
            $email = (string) $customer->getEmail();
            if ($email !== '') {
                $body['buyerEmail'] = $email;
            }
            $name = trim($customer->getFirstName() . ' ' . $customer->getLastName());
            if ($name !== '') {
                $body['buyerName'] = $name;
            }
            $company = trim((string) $customer->getCompany());
            if ($company !== '') {
                $body['buyerCompany'] = $company;
            }
        }
        $placed = $order->getOrderDateTime();
        $body['createdAt'] = $placed->format(\DATE_ATOM);

        $lines = [];
        foreach ($order->getLineItems() ?? [] as $item) {
            if (!$item instanceof OrderLineItemEntity || $item->getType() !== 'product') {
                continue;
            }
            $payload = $item->getPayload() ?? [];
            $line = [
                'name' => (string) $item->getLabel(),
                'quantity' => $item->getQuantity(),
                'unitPrice' => $item->getUnitPrice(),
                'total' => $item->getTotalPrice(),
            ];
            if (isset($payload['productNumber']) && $payload['productNumber'] !== '') {
                $line['sku'] = (string) $payload['productNumber'];
            }
            if ($item->getProductId() !== null) {
                $line['externalProductId'] = $item->getProductId();
            }
            $lines[] = $line;
        }
        $body['lineItems'] = $lines;

        return $body;
    }

    private function orderIdOf(object $event): ?string
    {
        if (method_exists($event, 'getOrderId')) {
            $id = $event->getOrderId();

            return \is_string($id) && $id !== '' ? $id : null;
        }
        if (method_exists($event, 'getOrder')) {
            $order = $event->getOrder();

            return $order instanceof OrderEntity ? $order->getId() : null;
        }

        return null;
    }

    private function loadOrder(string $orderId, Context $context): ?OrderEntity
    {
        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('currency');
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('orderCustomer');
        $criteria->addAssociation('transactions.stateMachineState');
        $order = $this->orderRepository->search($criteria, $context)->first();

        return $order instanceof OrderEntity ? $order : null;
    }

    /** The newest transaction's state technical name, or null when there is none. */
    private function transactionState(OrderEntity $order): ?string
    {
        $newest = null;
        foreach ($order->getTransactions() ?? [] as $transaction) {
            if (!$transaction instanceof OrderTransactionEntity) {
                continue;
            }
            if ($newest === null || $transaction->getCreatedAt() > $newest->getCreatedAt()) {
                $newest = $transaction;
            }
        }
        $name = $newest?->getStateMachineState()?->getTechnicalName();

        return \is_string($name) && $name !== '' ? $name : null;
    }
}
