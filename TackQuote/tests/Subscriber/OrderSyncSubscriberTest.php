<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpClient\MockHttpClient;
use TackQuote\TackQuote\Service\TackQuoteApiClient;
use TackQuote\TackQuote\Subscriber\OrderSyncSubscriber;

/**
 * Mutation targets (each must turn this file red, then be restored):
 *   O1  non-product line items no longer skipped              -> testPayload...
 *   O2  the OLDEST transaction's state sent instead of newest -> testPayload...
 *   O3  enabled() ignores a missing API key                   -> testOffWithoutAKey
 *   O4  the subscribed event names changed                    -> testSubscribesTo...
 */
#[CoversClass(OrderSyncSubscriber::class)]
class OrderSyncSubscriberTest extends TestCase
{
    /** @param array<string, mixed> $config */
    private function subscriber(array $config): OrderSyncSubscriber
    {
        $systemConfig = $this->createStub(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(
            static fn (string $key) => $config[str_replace('TackQuote.config.', '', $key)] ?? null
        );
        $client = new TackQuoteApiClient(new MockHttpClient(), $systemConfig);

        return new OrderSyncSubscriber($client, $systemConfig, $this->createStub(EntityRepository::class));
    }

    private static function state(string $name): StateMachineStateEntity
    {
        $s = new StateMachineStateEntity();
        $s->setId(md5($name));
        $s->setTechnicalName($name);

        return $s;
    }

    private static function order(): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId('0123456789abcdef0123456789abcdef');
        $order->setOrderNumber('10042');
        $order->setAmountTotal(119.0);
        $order->setSalesChannelId('fedcba9876543210fedcba9876543210');
        $order->setOrderDateTime(new \DateTimeImmutable('2026-12-20T10:00:00+00:00'));

        $currency = new CurrencyEntity();
        $currency->setId('c0000000000000000000000000000001');
        $currency->setIsoCode('EUR');
        $order->setCurrency($currency);

        $customer = new OrderCustomerEntity();
        $customer->setId('d0000000000000000000000000000001');
        $customer->setEmail('buyer@example.test');
        $customer->setFirstName('Ada');
        $customer->setLastName('Lovelace');
        $customer->setCompany('Acme');
        $order->setOrderCustomer($customer);

        $product = new OrderLineItemEntity();
        $product->setId('e0000000000000000000000000000001');
        $product->setType('product');
        $product->setLabel('Widget');
        $product->setQuantity(2);
        $product->setUnitPrice(50.0);
        $product->setTotalPrice(100.0);
        $product->setPayload(['productNumber' => 'W-1']);
        $product->setProductId('f0000000000000000000000000000001');
        $promo = new OrderLineItemEntity();
        $promo->setId('e0000000000000000000000000000002');
        $promo->setType('promotion');
        $promo->setLabel('10% off');
        $promo->setQuantity(1);
        $promo->setUnitPrice(-10.0);
        $promo->setTotalPrice(-10.0);
        $order->setLineItems(new OrderLineItemCollection([$product, $promo]));

        $old = new OrderTransactionEntity();
        $old->setId('a0000000000000000000000000000001');
        $old->setCreatedAt(new \DateTimeImmutable('2026-12-20T10:00:00+00:00'));
        $old->setStateMachineState(self::state('cancelled'));
        $new = new OrderTransactionEntity();
        $new->setId('a0000000000000000000000000000002');
        $new->setCreatedAt(new \DateTimeImmutable('2026-12-20T10:05:00+00:00'));
        $new->setStateMachineState(self::state('paid'));
        $order->setTransactions(new OrderTransactionCollection([$new, $old]));

        return $order;
    }

    public function testSubscribesToOrderPlacedAndPaymentPaid(): void
    {
        static::assertSame(
            [
                'Shopware\\Core\\Checkout\\Cart\\Event\\CheckoutOrderPlacedEvent' => 'onOrderEvent',
                'state_enter.order_transaction.state.paid' => 'onOrderEvent',
            ],
            OrderSyncSubscriber::getSubscribedEvents()
        );
    }

    public function testPayloadIsTheSharedOrderSyncBody(): void
    {
        $payload = $this->subscriber(['apiKey' => 'tk'])->payload(self::order());

        static::assertSame('0123456789abcdef0123456789abcdef', $payload['externalOrderId']);
        static::assertSame('10042', $payload['orderNumber']);
        static::assertSame(119.0, $payload['total']);
        static::assertSame('EUR', $payload['currency']);
        static::assertSame('paid', $payload['status'], 'the newest transaction decides');
        static::assertSame('buyer@example.test', $payload['buyerEmail']);
        static::assertSame('Ada Lovelace', $payload['buyerName']);
        static::assertSame('Acme', $payload['buyerCompany']);
        static::assertSame('2026-12-20T10:00:00+00:00', $payload['createdAt']);
        static::assertSame(
            [[
                'name' => 'Widget',
                'quantity' => 2,
                'unitPrice' => 50.0,
                'total' => 100.0,
                'sku' => 'W-1',
                'externalProductId' => 'f0000000000000000000000000000001',
            ]],
            $payload['lineItems'],
            'only product lines; a promotion is not a product line'
        );
    }

    public function testOffWithoutAKey(): void
    {
        static::assertFalse($this->subscriber([])->enabled(null));
        static::assertTrue($this->subscriber(['apiKey' => 'tk'])->enabled(null));
        static::assertFalse($this->subscriber(['apiKey' => 'tk', 'syncOrders' => false])->enabled(null));
    }
}
