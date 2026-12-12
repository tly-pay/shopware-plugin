<?php declare(strict_types=1);

namespace TlyPay\Core\Content\Payment;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;

class PaymentDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'tly_pay_payment';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new FkField('order_id', 'orderId', OrderDefinition::class))->addFlags(new Required()),
            (new ReferenceVersionField(OrderDefinition::class))->addFlags(new Required()),
            (new FkField('order_transaction_id', 'orderTransactionId', OrderTransactionDefinition::class))->addFlags(new Required()),
            (new ReferenceVersionField(OrderTransactionDefinition::class))->addFlags(new Required()),
            (new FkField('sales_channel_id', 'salesChannelId', SalesChannelDefinition::class))->addFlags(new Required()),
            (new StringField('profile_ref', 'profileRef'))->addFlags(new Required()),
            (new StringField('tly_store_id', 'tlyStoreId'))->addFlags(new Required()),
            (new StringField('idempotency_key', 'idempotencyKey'))->addFlags(new Required()),
            (new StringField('request_hash', 'requestHash'))->addFlags(new Required()),
            (new StringField('source_amount', 'sourceAmount'))->addFlags(new Required()),
            (new StringField('source_currency', 'sourceCurrency'))->addFlags(new Required()),
            new IntField('source_decimals', 'sourceDecimals'),
            (new StringField('checkout_origin', 'checkoutOrigin'))->addFlags(new Required()),
            new StringField('client_ref', 'clientRef'),
            new StringField('payment_id', 'paymentId'),
            (new StringField('creation_state', 'creationState'))->addFlags(new Required()),
            new StringField('creation_err', 'creationErr'),
            new StringField('status', 'status'),
            new IntField('status_version', 'statusVersion'),
            (new StringField('settlement_state', 'settlementState'))->addFlags(new Required()),
            new StringField('launch_token_hash', 'launchTokenHash'),
            new DateTimeField('launch_expires_at', 'launchExpiresAt'),
            new JsonField('exception_markers', 'exceptionMarkers'),
            new CreatedAtField(),
            new UpdatedAtField(),
            new ManyToOneAssociationField('order', 'order_id', OrderDefinition::class, 'id', false),
            new ManyToOneAssociationField('orderTransaction', 'order_transaction_id', OrderTransactionDefinition::class, 'id', false),
            new ManyToOneAssociationField('salesChannel', 'sales_channel_id', SalesChannelDefinition::class, 'id', false),
        ]);
    }
}
