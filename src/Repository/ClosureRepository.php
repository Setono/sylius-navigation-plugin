<?php

declare(strict_types=1);

namespace Setono\SyliusNavigationPlugin\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Setono\SyliusNavigationPlugin\Model\ClosureInterface;
use Setono\SyliusNavigationPlugin\Model\ItemInterface;
use Setono\SyliusNavigationPlugin\Model\NavigationInterface;
use Setono\SyliusNavigationPlugin\Model\TaxonItemInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;
use Webmozart\Assert\Assert;

class ClosureRepository extends EntityRepository implements ClosureRepositoryInterface
{
    /**
     * @param class-string<ItemInterface> $itemClass
     * @param class-string<TaxonItemInterface> $taxonItemClass
     */
    public function __construct(
        EntityManagerInterface $entityManager,
        ClassMetadata $class,
        private readonly string $itemClass,
        private readonly string $taxonItemClass,
    ) {
        parent::__construct($entityManager, $class);
    }

    public function findAncestors(ItemInterface $item): array
    {
        $qb = $this->createQueryBuilder('c')
            ->where('c.descendant = :item')
            ->setParameter('item', $item)
            ->orderBy('c.depth', 'ASC');

        $objs = $qb->getQuery()->getResult();

        Assert::isArray($objs);
        Assert::isList($objs);
        Assert::allIsInstanceOf($objs, ClosureInterface::class);

        return $objs;
    }

    public function findGraph(ItemInterface $root): array
    {
        $qb = $this->createQueryBuilder('o')
            ->join($this->getClassName(), 'root', 'WITH', 'root.descendant = o.ancestor')
            ->andWhere('root.ancestor = :root')
            ->setParameter('root', $root)
        ;

        $objs = $qb->getQuery()->getResult();

        Assert::isArray($objs);
        Assert::isList($objs);
        Assert::allIsInstanceOf($objs, ClosureInterface::class);

        return $objs;
    }

    public function findByNavigation(NavigationInterface $navigation): array
    {
        // Fetch closures with descendant and ancestor items in a single query.
        // Without this, both GraphBuilder and rendering templates trigger
        // per-item lazy loads on getDescendant()/getAncestor() and the item's
        // associations, causing severe N+1 (thousands of queries for large menus).
        $qb = $this->createQueryBuilder('o')
            ->addSelect('item', 'ancestor')
            ->join('o.descendant', 'item')
            ->join('o.ancestor', 'ancestor')
            ->andWhere('item.navigation = :navigation')
            ->setParameter('navigation', $navigation)
        ;

        $objs = $qb->getQuery()->getResult();

        Assert::isArray($objs);
        Assert::isList($objs);
        Assert::allIsInstanceOf($objs, ClosureInterface::class);

        if ([] === $objs) {
            return $objs;
        }

        $itemIds = [];
        foreach ($objs as $closure) {
            $descendant = $closure->getDescendant();
            if (null !== $descendant) {
                $itemIds[(int) $descendant->getId()] = true;
            }
        }
        $itemIds = array_keys($itemIds);

        // Preload the item translations. Each preload runs as a separate query
        // to avoid a cartesian product with the closures × item.translations join.
        // The results attach to the already-hydrated Item instances via the
        // Doctrine identity map, so no return value is needed.
        $this->_em->createQueryBuilder()
            ->select('item', 'trans')
            ->from($this->itemClass, 'item')
            ->leftJoin('item.translations', 'trans')
            ->where('item.id IN (:ids)')
            ->setParameter('ids', $itemIds)
            ->getQuery()
            ->getResult()
        ;

        // Preload the channels collection.
        $this->_em->createQueryBuilder()
            ->select('item', 'ch')
            ->from($this->itemClass, 'item')
            ->leftJoin('item.channels', 'ch')
            ->where('item.id IN (:ids)')
            ->setParameter('ids', $itemIds)
            ->getQuery()
            ->getResult()
        ;

        // Preload the taxon and taxon translations for TaxonItem descendants.
        // Filtering on TaxonItemInterface restricts the result to the
        // discriminator subclass rows on the single-table inheritance.
        $this->_em->createQueryBuilder()
            ->select('taxonItem', 'taxon', 'taxonTrans')
            ->from($this->taxonItemClass, 'taxonItem')
            ->leftJoin('taxonItem.taxon', 'taxon')
            ->leftJoin('taxon.translations', 'taxonTrans')
            ->where('taxonItem.id IN (:ids)')
            ->setParameter('ids', $itemIds)
            ->getQuery()
            ->getResult()
        ;

        return $objs;
    }

    public function findRootItems(NavigationInterface $navigation): array
    {
        // Find items where depth = 0 (self-reference only) and they don't have any ancestors with depth > 0
        $qb = $this->_em->createQueryBuilder();
        $qb->select('DISTINCT item')
            ->from($this->itemClass, 'item')
            ->leftJoin($this->getClassName(), 'c', 'WITH', 'c.descendant = item AND c.depth > 0')
            ->where('item.navigation = :navigation')
            ->andWhere('c.id IS NULL')
            ->orderBy('item.position', 'ASC')
            ->setParameter('navigation', $navigation)
        ;

        $objs = $qb->getQuery()->getResult();

        Assert::isArray($objs);
        Assert::isList($objs);
        Assert::allIsInstanceOf($objs, ItemInterface::class);

        return $objs;
    }

    public function findDirectChildren(ItemInterface $item): array
    {
        $qb = $this->_em->createQueryBuilder();
        $qb->select('item')
            ->from($this->itemClass, 'item')
            ->join($this->getClassName(), 'c', 'WITH', 'c.descendant = item')
            ->where('c.ancestor = :parent')
            ->andWhere('c.depth = 1')
            ->orderBy('item.position', 'ASC')
            ->setParameter('parent', $item)
        ;

        $objs = $qb->getQuery()->getResult();

        Assert::isArray($objs);
        Assert::isList($objs);
        Assert::allIsInstanceOf($objs, ItemInterface::class);

        return $objs;
    }
}
