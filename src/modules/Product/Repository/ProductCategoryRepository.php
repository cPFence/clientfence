<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Product\Repository;

use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Entity\ProductCategory;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;

class ProductCategoryRepository extends EntityRepository
{
    /**
     * @return array<int, string|null>
     */
    public function getPairs(bool $excludeHidden = false): array
    {
        $query = $this->createQueryBuilder('c')->select('c.id, c.title');
        if ($excludeHidden) {
            $query->andWhere('c.hidden = false');
        }
        // ClientFence core patch (CF-419): in the categories' store order, then as before.
        $rows = $query
            ->orderBy('c.sortOrder', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $pairs = [];
        foreach ($rows as $row) {
            $pairs[(int) $row['id']] = $row['title'];
        }

        return $pairs;
    }

    /**
     * @param list<int>|null $visibleIds ClientFence core patch: only categories with one of these products (ClientFence\Site::visible())
     */
    public function getEnabledVisibleSearchQueryBuilder(?array $visibleIds = null, ?array $categoryIds = null, bool $excludeHidden = false): QueryBuilder
    {
        // Arbitrary joins are treated as additional roots by Doctrine's paginator, which adds
        // their identifiers to the SELECT and breaks this aggregate under ONLY_FULL_GROUP_BY.
        $productFilter = $this->applyEnabledVisibleProductFilters(
            $this->getEntityManager()->createQueryBuilder()
                ->select('1')
                ->from(Product::class, 'p'),
            'p',
            $visibleIds,
        );

        $maximumPriority = $this->applyEnabledVisibleProductFilters(
            $this->getEntityManager()->createQueryBuilder()
                ->select('MAX(priorityProduct.priority)')
                ->from(Product::class, 'priorityProduct'),
            'priorityProduct',
            $visibleIds,
        );

        $queryBuilder = $this->createQueryBuilder('c');
        // ClientFence core patch: hidden categories stay reachable by their direct links.
        if ($excludeHidden) {
            $queryBuilder->andWhere('c.hidden = false');
        }
        // ClientFence core patch: visibility(product_category) limits category pagination.
        if ($categoryIds !== null) {
            $queryBuilder->andWhere('c.id IN (:categoryIds)')->setParameter('categoryIds', $categoryIds ?: [0]);
        }
        if ($visibleIds !== null) {
            $queryBuilder->setParameter('visibleIds', $visibleIds ?: [0]);
        }

        return $queryBuilder
            ->andWhere($queryBuilder->expr()->exists($productFilter->getDQL()))
            ->setParameter('status', 'enabled')
            ->setParameter('hidden', false)
            ->setParameter('isAddon', false)
            ->addSelect(sprintf('(%s) AS HIDDEN maxPriority', $maximumPriority->getDQL()))
            // ClientFence core patch (CF-419): the order staff set on the categories first (all 0 keeps the order by products).
            ->orderBy('c.sortOrder', 'ASC')
            ->addOrderBy('maxPriority', 'ASC');
    }

    private function applyEnabledVisibleProductFilters(QueryBuilder $queryBuilder, string $alias, ?array $visibleIds = null): QueryBuilder
    {
        $queryBuilder
            ->andWhere(sprintf('%s.productCategoryId = c.id', $alias))
            ->andWhere(sprintf('%s.status = :status', $alias))
            ->andWhere(sprintf('%s.hidden = :hidden', $alias))
            ->andWhere(sprintf('%s.isAddon = :isAddon', $alias));

        // ClientFence core patch: the site's products only (ClientFence\Site::visible()).
        return $visibleIds === null ? $queryBuilder : $queryBuilder->andWhere(sprintf('%s.id IN (:visibleIds)', $alias));
    }

    public function findById(int $id): ?ProductCategory
    {
        return $this->find($id);
    }
}
