<?php declare(strict_types=1);

namespace TlyPay\Connection;

use InvalidArgumentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;

/** Resolves the selected domain and default currency from Shopware's Sales Channel records. */
final readonly class SalesChannelScope
{
    public function __construct(private EntityRepository $salesChannels)
    {
    }

    /** @return array{url: string, currency: string} */
    public function resolve(string $salesChannelId, string $domainId, Context $context): array
    {
        if (!Uuid::isValid($salesChannelId) || !Uuid::isValid($domainId)) {
            throw new InvalidArgumentException('Invalid Sales Channel or domain ID');
        }

        $criteria = new Criteria([$salesChannelId]);
        $criteria->addAssociation('domains.currency');
        $channel = $this->salesChannels->search($criteria, $context)->getEntities()->first();
        if (!$channel instanceof SalesChannelEntity) {
            throw new InvalidArgumentException('Sales Channel is unavailable');
        }
        $domain = $channel->getDomains()?->get($domainId);
        $currency = $domain?->getCurrency();
        if (!$domain instanceof SalesChannelDomainEntity || $currency === null) {
            throw new InvalidArgumentException('Sales Channel domain or currency is unavailable');
        }

        return ['url' => $domain->getUrl(), 'currency' => $currency->getIsoCode()];
    }
}
