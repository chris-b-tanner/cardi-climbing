<?php

namespace App\Repository;

use App\Entity\SalesOrderRow;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SalesOrderRow>
 */
class SalesOrderRowRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SalesOrderRow::class);
    }

    /**
     * Rows for the sales report, newest order first. $query matches product name or SKU,
     * or the customer's name or email; $status filters on the order's status; $method keeps orders
     * with a successful payment by that method ('none' = orders with no successful payment).
     *
     * @return SalesOrderRow[]
     */
    public function searchForReport(string $query = '', string $status = '', ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null, string $method = ''): array
    {
        $qb = $this->createQueryBuilder('r')
            ->innerJoin('r.order', 'o')->addSelect('o')
            ->innerJoin('o.user', 'u')->addSelect('u')
            ->innerJoin('r.product', 'p')->addSelect('p')
            ->leftJoin('p.stockProduct', 'sp')->addSelect('sp')
            ->leftJoin('o.payments', 'pay', 'WITH', 'pay.succeededAt IS NOT NULL')->addSelect('pay')
            ->orderBy('o.createdAt', 'DESC')
            ->addOrderBy('r.id', 'ASC');

        if ($query !== '') {
            $qb->andWhere('p.name LIKE :q OR p.variantValue LIKE :q OR sp.sku LIKE :q'
                . ' OR u.firstName LIKE :q OR u.lastName LIKE :q OR CONCAT(u.firstName, \' \', u.lastName) LIKE :q OR u.email LIKE :q')
               ->setParameter('q', '%' . $query . '%');
        }
        if ($status !== '') {
            $qb->andWhere('o.status = :status')->setParameter('status', $status);
        }
        if ($method === 'none') {
            $qb->andWhere('NOT EXISTS (SELECT 1 FROM App\Entity\Payment pm WHERE pm.order = o AND pm.succeededAt IS NOT NULL)');
        } elseif ($method !== '') {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\Payment pm WHERE pm.order = o AND pm.succeededAt IS NOT NULL AND pm.method = :method)')
               ->setParameter('method', $method);
        }
        if ($from) {
            $qb->andWhere('o.createdAt >= :from')->setParameter('from', $from->setTime(0, 0));
        }
        if ($to) {
            $qb->andWhere('o.createdAt < :to')->setParameter('to', $to->setTime(0, 0)->modify('+1 day'));
        }

        return $qb->getQuery()->getResult();
    }
}
