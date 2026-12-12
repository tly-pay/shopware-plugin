<?php declare(strict_types=1);

namespace TlyPay\Core\Content\Event;

use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use TlyPay\Core\Content\Payment\PaymentDefinition;

class EventDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'tly_pay_event';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new FkField('payment_assoc_id', 'paymentAssocId', PaymentDefinition::class))->addFlags(new Required()),
            (new StringField('event_id', 'eventId'))->addFlags(new Required()),
            (new StringField('body_digest', 'bodyDigest'))->addFlags(new Required()),
            (new IntField('signed_version', 'signedVersion'))->addFlags(new Required()),
            (new StringField('signed_status', 'signedStatus'))->addFlags(new Required()),
            (new StringField('outcome', 'outcome'))->addFlags(new Required()),
            (new IntField('retry_count', 'retryCount'))->addFlags(new Required()),
            new DateTimeField('next_retry_at', 'nextRetryAt'),
            new StringField('diag_code', 'diagCode'),
            new CreatedAtField(),
            new UpdatedAtField(),
            new ManyToOneAssociationField('payment', 'payment_assoc_id', PaymentDefinition::class, 'id', false),
        ]);
    }
}
